<?php

namespace ErnestDefoe\Garrison\Tests\integration\api;

use Carbon\Carbon;
use ErnestDefoe\Garrison\Agent\Gateway;
use ErnestDefoe\Garrison\Agent\TokenGuard;
use ErnestDefoe\Garrison\Game\Artwork;
use ErnestDefoe\Garrison\Game\FetchArtworkJob;
use ErnestDefoe\Garrison\Model\GarrisonAgent;
use ErnestDefoe\Garrison\Model\Server;
use ErnestDefoe\Garrison\Notification\PostWebhookJob;
use ErnestDefoe\Garrison\Notification\Webhooks;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\NullQueue;
use PHPUnit\Framework\Attributes\Test;

/**
 * The Floxum round (1.6.6): outbound work goes on the queue, the admin state
 * does not grow a query per agent, and a command is claimed exactly once even
 * where the database ignores row locks.
 */
class QueuedWorkTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private RecordingQueue $queue;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('ernestdefoe-garrison');

        [, $hash] = TokenGuard::mint(1);
        $now = Carbon::now();

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
            'garrison_agents' => [['id' => 1, 'name' => 'Box', 'token_hash' => $hash, 'last_seen_at' => $now, 'created_at' => $now]],
            'garrison_servers' => [
                ['id' => 1, 'agent_id' => 1, 'ref' => 'srv1', 'name' => 'Valheim', 'driver' => 'process', 'state' => 'running', 'game' => 'valheim', 'created_at' => $now],
            ],
        ]);
    }

    /** Boot the app, then swap the queue so nothing reaches the network. */
    private function recordQueue(): RecordingQueue
    {
        $container = $this->app()->getContainer();
        $this->queue = new RecordingQueue();
        $container->instance(Queue::class, $this->queue);

        foreach ([Artwork::class, Webhooks::class] as $class) {
            $container->forgetInstance($class);
        }

        return $this->queue;
    }

    private function call(string $method, string $path, ?int $actor, array $body = []): array
    {
        $response = $this->send($this->request($method, $path, ($actor ? ['authenticatedAs' => $actor] : []) + ($body ? ['json' => $body] : [])));

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    #[Test]
    public function fetching_a_logo_is_queued_and_never_downloaded_in_the_request()
    {
        $queue = $this->recordQueue();

        [$status, $body] = $this->call('POST', '/api/garrison/admin/servers/1/fetch-icon', 1);
        $this->assertSame(202, $status);
        $this->assertSame(['queued' => true], $body);
        $this->assertCount(1, $queue->jobs);
        $this->assertInstanceOf(FetchArtworkJob::class, $queue->jobs[0]);
        $this->assertSame(1, $queue->jobs[0]->serverId);
        $this->assertNull($queue->jobs[0]->url, 'The catalogue path');

        // Asking again while one is pending does not pile up a second.
        $this->assertSame(202, $this->call('POST', '/api/garrison/admin/servers/1/fetch-icon', 1)[0]);
        $this->assertCount(1, $queue->jobs);
    }

    #[Test]
    public function an_address_inside_the_network_is_refused_at_once()
    {
        $queue = $this->recordQueue();

        [$status, $body] = $this->call('POST', '/api/garrison/admin/servers/1/fetch-icon', 1, ['url' => 'http://127.0.0.1:6379/logo.png']);
        $this->assertSame(422, $status);
        $this->assertStringContainsString('private_address', json_encode($body));
        $this->assertSame([], $queue->jobs);

        $this->assertSame(403, $this->call('POST', '/api/garrison/admin/servers/1/fetch-icon', 2)[0], 'Managers only');
    }

    #[Test]
    public function the_scheduler_queues_a_few_logos_per_tick_and_never_the_same_twice()
    {
        $queue = $this->recordQueue();

        for ($id = 2; $id <= 6; $id++) {
            Server::query()->insert(['id' => $id, 'agent_id' => 1, 'ref' => "srv$id", 'name' => "S$id", 'driver' => 'process', 'state' => 'running', 'game' => 'valheim', 'created_at' => Carbon::now()]);
        }

        $artwork = $this->app()->getContainer()->make(Artwork::class);

        $this->assertSame(Artwork::PER_TICK, $artwork->backfill());
        $this->assertSame(3, $artwork->backfill(), 'The next tick takes the next three, not the pending ones');
        $this->assertSame(0, $artwork->backfill());
        $this->assertCount(6, $queue->jobs);
        $this->assertSame([1, 2, 3, 4, 5, 6], array_map(fn ($j) => $j->serverId, $queue->jobs));
    }

    #[Test]
    public function a_webhook_is_posted_from_the_queue()
    {
        $this->setting('ernestdefoe-garrison.webhook_url', 'https://discord.com/api/webhooks/1/abc');
        $queue = $this->recordQueue();

        $this->app()->getContainer()->make(Webhooks::class)->serverIncident(Server::query()->find(1), 'down', 'UDP 2457 stuck');

        $this->assertCount(1, $queue->jobs);
        $this->assertInstanceOf(PostWebhookJob::class, $queue->jobs[0]);
        $this->assertSame('https://discord.com/api/webhooks/1/abc', $queue->jobs[0]->url);
        $this->assertArrayHasKey('content', $queue->jobs[0]->body, "Discord's own shape");
    }

    #[Test]
    public function the_host_list_does_not_grow_a_query_per_agent()
    {
        $db = $this->database();
        $count = function () use ($db) {
            $db->flushQueryLog();
            $db->enableQueryLog();
            [$status, $body] = $this->call('GET', '/api/garrison-agents', 1);
            $db->disableQueryLog();
            $this->assertSame(200, $status);

            // Garrison's own queries; core's per-request ones (last_seen_at,
            // asset revisions) vary between requests for reasons of its own.
            $ours = array_filter(array_column($db->getQueryLog(), 'query'), fn ($q) => str_contains($q, 'garrison_'));

            return [count($ours), $body];
        };

        [$one] = $count();

        for ($id = 2; $id <= 4; $id++) {
            $db->table('garrison_agents')->insert(['id' => $id, 'name' => "Box $id", 'token_hash' => 'x', 'created_at' => Carbon::now()]);
            $db->table('garrison_servers')->insert(['id' => 10 + $id, 'agent_id' => $id, 'ref' => 'a', 'name' => "On $id", 'driver' => 'process', 'state' => 'running', 'created_at' => Carbon::now()]);
        }
        $db->table('garrison_servers')->insert(['id' => 20, 'agent_id' => 4, 'ref' => 'b', 'name' => 'Second', 'driver' => 'process', 'state' => 'running', 'created_at' => Carbon::now()]);

        [$four, $body] = $count();

        $this->assertSame($one, $four, 'Four agents cost the same queries as one');
        $this->assertSame([1, 1, 1, 2], array_map(fn ($a) => $a['attributes']['serverCount'], $body['data']));
    }

    #[Test]
    public function a_command_is_claimed_once_even_while_another_poll_holds_the_claim()
    {
        $db = $this->database();
        $db->table('garrison_commands')->insert(['id' => 7, 'agent_id' => 1, 'server_ref' => 'srv1', 'verb' => 'server.restart', 'status' => 'queued', 'created_at' => Carbon::now()]);

        $container = $this->app()->getContainer();
        $gateway = $container->make(Gateway::class);
        $agent = GarrisonAgent::query()->find(1);

        $lock = $container->make(Repository::class)->getStore()->lock('garrison.agent.1.claim', 10);
        $this->assertTrue($lock->get(), 'The other poll holds the claim');

        $this->assertSame([], $gateway->takeQueued($agent), 'No waiting, and no second copy');
        $this->assertSame('queued', $db->table('garrison_commands')->where('id', 7)->value('status'));

        $lock->release();

        $this->assertSame([7], array_map(fn ($c) => $c->id, $gateway->takeQueued($agent)));
        $this->assertSame('delivered', $db->table('garrison_commands')->where('id', 7)->value('status'));
        $this->assertSame([], $gateway->takeQueued($agent));
    }
}

/** A queue that keeps what it is given, so no test reaches the network. */
class RecordingQueue extends NullQueue
{
    /** @var array<int, object> */
    public array $jobs = [];

    public function push($job, $data = '', $queue = null)
    {
        $this->jobs[] = $job;

        return null;
    }
}
