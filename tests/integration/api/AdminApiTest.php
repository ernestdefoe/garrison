<?php

namespace ErnestDefoe\Garrison\Tests\integration\api;

use Carbon\Carbon;
use ErnestDefoe\Garrison\Agent\TokenGuard;
use ErnestDefoe\Garrison\Console\HealthCommand;
use ErnestDefoe\Garrison\Edition;
use ErnestDefoe\Garrison\Health\Heartbeat;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The admin panel's JSON:API resources and the robustness fixes of 1.7.
 * Users: 1 admin, 2 a member. One agent with a public server (1) and a
 * private one (2).
 */
class AdminApiTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('ernestdefoe-garrison');
        Edition::resetForTesting();

        [$this->token, $hash] = TokenGuard::mint(1);
        $now = Carbon::now();
        $server = fn (int $id, bool $public) => [
            'id' => $id, 'agent_id' => 1, 'ref' => "srv$id", 'name' => "Server $id", 'driver' => 'process',
            'state' => 'running', 'is_public' => $public, 'join_address' => "play$id:1", 'created_at' => $now,
        ];

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
            'garrison_agents' => [['id' => 1, 'name' => 'Box', 'token_hash' => $hash, 'last_seen_at' => $now, 'created_at' => $now]],
            'garrison_servers' => [$server(1, true), $server(2, false)],
            'garrison_commands' => [['id' => 1, 'agent_id' => 1, 'server_ref' => 'srv1', 'verb' => 'server.status', 'status' => 'done', 'created_at' => $now]],
            'garrison_console' => [['id' => 1, 'agent_id' => 1, 'server_ref' => 'srv1', 'at' => $now, 'text' => 'hi', 'stderr' => false]],
            'garrison_incidents' => [['id' => 1, 'server_id' => 1, 'started_at' => $now, 'cause' => 'x', 'status' => 'open', 'restarts' => 0]],
            'garrison_sessions' => [['id' => 1, 'server_id' => 1, 'player' => 'alice', 'started_at' => $now]],
        ]);
    }

    protected function tearDown(): void
    {
        Edition::resetForTesting();
        parent::tearDown();
    }

    private function call(string $method, string $path, ?int $actor, array $body = [], array $headers = []): array
    {
        $request = $this->request($method, $path, ($actor ? ['authenticatedAs' => $actor] : []) + ($body ? ['json' => $body] : []));
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        $response = $this->send($request);

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true), $response];
    }

    private function pair(string $name): array
    {
        return $this->call('POST', '/api/garrison-agents', 1, ['data' => ['type' => 'garrison-agents', 'attributes' => ['name' => $name]]]);
    }

    #[Test]
    public function the_free_host_cap_holds_in_the_panel_too()
    {
        [$status, $body] = $this->pair('Second box');
        $this->assertSame(422, $status, 'The free edition covers one host');
        $this->assertStringContainsString('host_limit', json_encode($body));
        $this->assertSame(1, $this->database()->table('garrison_agents')->count());

        Edition::enablePro();
        [$status, $body] = $this->pair('Second box');
        $this->assertSame(201, $status);
        $token = $body['data']['attributes']['token'] ?? null;
        $this->assertMatchesRegularExpression('/^\d+\./', (string) $token, 'The token, once');

        [, $list] = $this->call('GET', '/api/garrison-agents', 1);
        $this->assertStringNotContainsString((string) $token, json_encode($list), 'and never again');
        $this->assertStringNotContainsString('token_hash', json_encode($list));
    }

    #[Test]
    public function unpairing_removes_everything_the_host_had()
    {
        [$status] = $this->call('DELETE', '/api/garrison-agents/1', 1);
        $this->assertSame(204, $status);

        foreach (['garrison_agents', 'garrison_servers', 'garrison_commands', 'garrison_console', 'garrison_incidents', 'garrison_sessions'] as $table) {
            $this->assertSame(0, $this->database()->table($table)->count(), $table);
        }
    }

    #[Test]
    public function a_manager_edits_only_what_an_operator_owns()
    {
        $this->database()->table('garrison_servers')->where('id', 1)->update(['needs_attention' => true, 'unready_polls' => 4]);

        [$status, $body] = $this->call('PATCH', '/api/garrison-servers/1', 1, ['data' => ['type' => 'garrison-servers', 'id' => '1', 'attributes' => [
            'name' => 'Valheim', 'joinAddress' => '  ', 'joinCode' => 'abc', 'backupEveryHours' => 6, 'clearAttention' => true,
        ]]]);
        $this->assertSame(200, $status, json_encode($body));

        $row = $this->database()->table('garrison_servers')->where('id', 1)->first();
        $this->assertSame('Valheim', $row->name);
        $this->assertNull($row->join_address, 'Empty means not set');
        $this->assertSame('abc', $row->join_code);
        $this->assertSame(6, (int) $row->backup_every_hours);
        $this->assertFalse((bool) $row->needs_attention);
        $this->assertSame(0, (int) $row->unready_polls);
        $this->assertArrayNotHasKey('clearAttention', $body['data']['attributes'], 'Write-only');

        [$status] = $this->call('PATCH', '/api/garrison-servers/1', 1, ['data' => ['type' => 'garrison-servers', 'id' => '1', 'attributes' => ['backupEveryHours' => 100000]]]);
        $this->assertSame(422, $status, 'Clamped by validation');
    }

    #[Test]
    public function join_details_and_machinery_are_for_managers_only()
    {
        [, $forum] = $this->call('GET', '/api', 1);
        $this->assertArrayHasKey('garrisonMachinery', $forum['data']['attributes']);

        [, $forum] = $this->call('GET', '/api', 2);
        $this->assertArrayNotHasKey('garrisonMachinery', $forum['data']['attributes']);

        [, $servers] = $this->call('GET', '/api/garrison-servers', 1);
        $this->assertSame('play1:1', $servers['data'][0]['attributes']['joinAddress']);
    }

    #[Test]
    public function a_guest_list_is_cached_and_says_so()
    {
        [$status, $body, $response] = $this->call('GET', '/api/garrison/servers', null);
        $this->assertSame(200, $status);
        $this->assertSame('public, max-age=10', $response->getHeaderLine('Cache-Control'));
        $this->assertSame(['Server 1'], array_column($body['data'], 'name'), 'Public only');
        $this->assertArrayNotHasKey('joinAddress', $body['data'][0]);

        [, , $response] = $this->call('GET', '/api/garrison/servers', 2);
        $this->assertSame('private, no-store', $response->getHeaderLine('Cache-Control'));
    }

    #[Test]
    public function an_agents_overlong_strings_are_cut_to_their_columns()
    {
        $long = str_repeat('x', 5000);
        // Queued work, so the poll answers at once instead of holding.
        $this->database()->table('garrison_commands')->insert(['id' => 2, 'agent_id' => 1, 'server_ref' => 'srv1', 'verb' => 'server.status', 'status' => 'queued', 'created_at' => Carbon::now()]);

        [$status] = $this->call('POST', '/api/garrison/agent/poll', null, [
            'info' => ['version' => $long, 'os' => $long],
            'servers' => [['server' => 'srv1', 'state' => $long, 'detail' => $long, 'health' => ['state' => $long, 'summary' => $long]]],
        ], ['Authorization' => 'Bearer '.$this->token]);

        $this->assertSame(200, $status);
        $row = $this->database()->table('garrison_servers')->where('id', 1)->first();
        $this->assertSame(32, strlen($row->state));
        $this->assertSame(255, strlen($row->state_detail));
        $this->assertSame(16, strlen($row->health_state));
        $this->assertSame(64, strlen($this->database()->table('garrison_agents')->value('version')));
    }

    #[Test]
    public function the_ladder_skips_servers_outside_the_edition_and_one_failure_stops_nothing()
    {
        // Both unhealthy. Server 2 is outside the free tier's one-server cap,
        // and on the shipped code its restart threw needs_pro and ended the
        // tick before the heartbeat.
        $this->database()->table('garrison_servers')->update(['health_state' => 'unready', 'auto_remediate' => true]);

        $command = $this->app()->getContainer()->make(HealthCommand::class);
        $tester = new CommandTester($command);

        for ($tick = 0; $tick < 4; $tick++) {
            $this->assertSame(0, $tester->execute([]));
        }

        $this->assertNotNull($this->database()->table('settings')->where('key', Heartbeat::PUSHED)->value('value'), 'The heartbeat ran');
        $this->assertSame(0, $this->database()->table('garrison_incidents')->where('server_id', 2)->count(), 'Server 2 is not the ladder\'s');
        $restarts = $this->database()->table('garrison_commands')->where('verb', 'server.restart')->get();
        $this->assertCount(1, $restarts, 'Server 1 restarted once');
        $this->assertNull($restarts[0]->actor_id, 'By Garrison, not by user 1');
        $this->assertSame('health', $restarts[0]->source);
    }
}
