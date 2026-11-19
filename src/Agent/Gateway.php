<?php

namespace ErnestDefoe\Garrison\Agent;

use Carbon\Carbon;
use ErnestDefoe\Garrison\Model\Command;
use ErnestDefoe\Garrison\Model\ConsoleLine;
use ErnestDefoe\Garrison\Model\GarrisonAgent;
use ErnestDefoe\Garrison\Model\Server;
use ErnestDefoe\Garrison\Players\Tracker;
use ErnestDefoe\Garrison\Support\AgentInput;
use ErnestDefoe\Garrison\Support\Time;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\ConnectionInterface;

/**
 * The forum half of the agent link.
 *
 * 🚨 The agent LONG-POLLS over ordinary HTTPS: it asks for work, and the forum
 * holds the request up to POLL_SECONDS and answers the moment something is
 * queued. A separate gateway daemon would stream faster, but then Garrison
 * could not be installed with `composer require` or run on shared hosting.
 * The agent still dials OUT, so a game host needs no inbound port.
 *
 * The cost is one PHP worker per connected agent for its poll window; the
 * README's Installing section tells operators to size `pm.max_children` (and
 * their request timeouts) for it.
 */
class Gateway
{
    /**
     * How long a poll may be held open. Shorter than any plausible proxy
     * timeout, so an idle poll always ends as a clean empty answer rather than
     * a 504 the agent has to interpret.
     */
    public const POLL_SECONDS = 25;

    /**
     * 🚨 Sleep between queue checks. Long enough that a parked agent is not a
     * database query every millisecond — with a dozen agents that is the whole
     * connection pool — and short enough that a button press feels immediate.
     */
    public const POLL_TICK_MS = 400;

    public function __construct(
        protected ConnectionInterface $db,
        protected Tracker $tracker,
        protected Repository $cache
    ) {
    }

    /**
     * Hold the request until this agent has work, or the window closes.
     *
     * @return array<int, Command>
     */
    public function awaitCommands(GarrisonAgent $agent, int $seconds = self::POLL_SECONDS): array
    {
        $deadline = microtime(true) + $seconds;

        do {
            $commands = $this->takeQueued($agent);

            if ($commands !== []) {
                return $commands;
            }

            usleep(self::POLL_TICK_MS * 1000);
        } while (microtime(true) < $deadline);

        return [];
    }

    /**
     * Claim every queued command for this agent, marking them delivered.
     *
     * 🚨 Claimed under a per-agent cache lock, and marked delivered in the
     * same transaction that reads them. Two polls can overlap — a slow network
     * leaves the previous request still running when the agent gives up and
     * redials — and without this both would be handed the same restart.
     * `lockForUpdate()` alone is not enough: SQLite ignores it, so the cache
     * lock is what makes the claim exclusive on every database.
     *
     * 🚨 `get()`, never `block()`: if the other poll holds the lock it is
     * already claiming this agent's commands, so this one simply finds none
     * on this tick instead of waiting.
     *
     * 🚨 A cheap `exists()` first. This runs every tick of a parked poll, and
     * almost every tick has nothing queued; taking a lock and a transaction to
     * learn that would be most of the poll's cost.
     *
     * @return array<int, Command>
     */
    public function takeQueued(GarrisonAgent $agent): array
    {
        $queued = Command::query()
            ->where('agent_id', $agent->id)
            ->where('status', 'queued');

        if (! $queued->exists()) {
            return [];
        }

        $claim = fn () => $this->db->transaction(function () use ($agent) {
            $commands = Command::query()
                ->where('agent_id', $agent->id)
                ->where('status', 'queued')
                ->orderBy('id')
                ->limit(50)
                ->lockForUpdate()
                ->get();

            if ($commands->isEmpty()) {
                return [];
            }

            Command::query()
                ->whereIn('id', $commands->pluck('id'))
                ->update(['status' => 'delivered', 'delivered_at' => Carbon::now()]);

            return $commands->all();
        });

        return $this->exclusively($agent, 'claim', $claim) ?? [];
    }

    /**
     * Run $work under a per-agent cache lock, or skip it (null) when another
     * request for the same agent holds it. `get()`, never `block()`, so a
     * request never waits on another.
     *
     * Every cache store Flarum ships (file, redis, database, array) provides
     * locks; on a custom one that does not, $work runs unlocked, and the claim
     * still has its row lock.
     *
     * @template T
     * @param callable(): T $work
     * @return T|null
     */
    protected function exclusively(GarrisonAgent $agent, string $what, callable $work): mixed
    {
        $store = $this->cache->getStore();

        if (! $store instanceof LockProvider) {
            return $work();
        }

        $result = $store->lock('garrison.agent.'.$agent->id.'.'.$what, 10)->get($work);

        return $result === false ? null : $result;
    }

    /**
     * Record the agent's answers to the commands it ran: one query for all of
     * them, then one write per answer.
     *
     * @param array<int, mixed> $results
     */
    public function recordResults(GarrisonAgent $agent, array $results): void
    {
        $byId = [];

        foreach ($results as $result) {
            if (is_array($result) && isset($result['id'])) {
                $byId[(int) $result['id']] = $result;
            }
        }

        if ($byId === []) {
            return;
        }

        $commands = Command::query()
            ->where('agent_id', $agent->id) // an agent may only answer its own
            ->whereIn('id', array_keys($byId))
            ->get();

        foreach ($commands as $command) {
            $this->recordResult($command, $byId[$command->id]);
        }
    }

    /**
     * @param array<string, mixed> $result
     */
    protected function recordResult(Command $command, array $result): void
    {
        // A result for a command already completed is a duplicate delivery,
        // not new information. Dropping it keeps the audit log honest about
        // when something actually happened.
        if (in_array($command->status, ['done', 'failed'], true)) {
            return;
        }

        $command->status = ! empty($result['ok']) ? 'done' : 'failed';
        $command->result = is_array($result['data'] ?? null) ? json_encode($result['data']) : null;
        $command->error_code = AgentInput::clip($result['errorCode'] ?? null, 64);
        $command->error_message = AgentInput::clip($result['errorMessage'] ?? null, 4000);
        $command->completed_at = Carbon::now();
        $command->save();
    }

    /**
     * Fold every server report of one poll in: the servers it names are
     * loaded in one query, not one per report.
     *
     * @param array<int, mixed> $reports
     */
    public function recordStatuses(GarrisonAgent $agent, array $reports): void
    {
        $byRef = [];

        foreach ($reports as $report) {
            $ref = is_array($report) ? AgentInput::clip($report['server'] ?? null, 128) : null;

            if ($ref !== null) {
                $byRef[$ref] = $report;
            }
        }

        if ($byRef === []) {
            return;
        }

        /*
         * 🚨 Under the agent's lock. Two overlapping polls (a slow network, a
         * redial) would otherwise both create a server reported for the first
         * time, one failing on the unique (agent_id, ref) key, and both open a
         * play session for the same new player. The poll that loses skips its
         * report; the next one, seconds later, says the same thing.
         */
        $this->exclusively($agent, 'report', function () use ($agent, $byRef) {
            $known = Server::query()
                ->where('agent_id', $agent->id)
                ->whereIn('ref', array_keys($byRef))
                ->get()
                ->keyBy('ref');

            foreach ($byRef as $ref => $report) {
                $this->recordStatus($agent, (string) $ref, $report, $known->get($ref));
            }
        });
    }

    /**
     * Fold a status report into the cached server row, then reconcile who is
     * playing.
     *
     * 🚨 Keyed on (agent_id, ref) and NOT on anything the agent chose freely:
     * an agent cannot introduce a server under another agent's id, or rename
     * its way into a row that is not its own.
     *
     * 🚨 Sessions are reconciled AFTER the save, so a session never points at
     * a server whose state the forum has not recorded.
     *
     * @param array<string, mixed> $report
     */
    protected function recordStatus(GarrisonAgent $agent, string $ref, array $report, ?Server $server): void
    {
        if ($server === null) {
            $server = new Server();
            $server->agent_id = $agent->id;
            $server->ref = $ref;
            $server->name = AgentInput::clip($report['name'] ?? null, 255) ?? $ref;
            $server->created_at = Carbon::now();
        }

        $online = StatusReport::apply($server, $report);
        $server->save();

        $this->tracker->sync($server, $online);
    }

    /**
     * Fold the agent's event stream into the console.
     *
     * 🚨 Events are NOT console lines, and the difference is why they were
     * missed. Console output is shipped continuously from log files the agent
     * is already reading; an event is the agent itself speaking — an installer
     * reporting progress, a background job reporting that it failed. They
     * arrive in the same poll under a different key, and until 1.2.2 nothing
     * read that key at all.
     *
     * 🚨 Recorded as console output rather than given a channel of their own.
     * The console is where somebody installing a game server already is, and a
     * second stream would be a second thing to build, poll and think to look
     * at. That was always the intent — see the agent's runInstall, which says
     * exactly this — it just never arrived.
     *
     * @param array<int, mixed> $events
     */
    public function recordEvents(GarrisonAgent $agent, array $events): void
    {
        if ($events === []) {
            return;
        }

        $lines = [];

        foreach ($events as $event) {
            if (! is_array($event) || ($event['kind'] ?? null) !== 'console') {
                // Only console-kind events have a home today. Anything else is
                // dropped deliberately and visibly, rather than by omission.
                continue;
            }

            $data = $event['data'] ?? null;

            /*
             * 🚨 `data` is a JSON document nested inside the payload, because
             * an Event carries an opaque body whose shape depends on its kind.
             * It arrives already decoded when the agent sends an object, and as
             * a string when it does not — both are accepted rather than one
             * being assumed.
             */
            if (is_string($data)) {
                // Malformed JSON decodes to null and is skipped just below.
                $data = json_decode($data, true);
            }

            if (! is_array($data) || ! isset($data['server'], $data['text'])) {
                continue;
            }

            if (empty($data['at']) && ! empty($event['at'])) {
                $data['at'] = $event['at'];
            }

            $lines[] = $data;
        }

        // Reuses recordConsole so there is ONE place that decides how a line is
        // timestamped, truncated and written. Two writers would drift.
        $this->recordConsole($agent, $lines);
    }

    /**
     * Store console output the agent shipped.
     *
     * @param array<int, mixed> $lines
     */
    public function recordConsole(GarrisonAgent $agent, array $lines): void
    {
        if ($lines === []) {
            return;
        }

        $rows = [];

        foreach ($lines as $line) {
            if (! is_array($line) || ! isset($line['server'], $line['text'])) {
                continue;
            }

            // Keep the line even when its time is unreadable: output with an
            // approximate time beats no output.
            $at = Time::fromAgent($line['at'] ?? null) ?? Carbon::now();

            $rows[] = [
                'agent_id' => $agent->id,
                'server_ref' => (string) AgentInput::clip($line['server'], 128),
                'at' => $at,
                // 🚨 Truncated, not rejected. A single enormous line — a stack
                // trace, a base64 blob a mod decided to log — must not fail the
                // whole insert and lose every other line in the batch with it.
                'text' => mb_substr((string) $line['text'], 0, 4000),
                'stderr' => ! empty($line['stderr']),
            ];
        }

        if ($rows === []) {
            return;
        }

        // One insert for the batch: a row-at-a-time loop turns a chatty server
        // into hundreds of queries per poll.
        ConsoleLine::query()->insert($rows);
    }

    /**
     * Drop console output older than the retention window.
     *
     * 🚨 Pruned on a schedule, because this table grows forever otherwise. A
     * busy server producing a few hundred lines a minute is tens of millions
     * of rows a year — a table that eventually makes the forum's own backups
     * fail, for output nobody will ever read.
     */
    public function pruneConsole(int $keepHours = 48): int
    {
        return ConsoleLine::query()
            ->where('at', '<', Carbon::now()->subHours($keepHours))
            ->delete();
    }

    /**
     * Mark the agent alive and record what it says it can do.
     */
    public function touch(GarrisonAgent $agent, array $info = []): void
    {
        $agent->last_seen_at = Carbon::now();

        if ($info !== []) {
            $agent->version = AgentInput::clip($info['version'] ?? null, 64) ?? $agent->version;
            $agent->os = AgentInput::clip($info['os'] ?? null, 32) ?? $agent->os;
            $agent->arch = AgentInput::clip($info['arch'] ?? null, 32) ?? $agent->arch;

            if (isset($info['drivers']) && is_array($info['drivers'])) {
                $agent->drivers = json_encode(array_values($info['drivers']));
            }
        }

        $agent->updated_at = Carbon::now();
        $agent->save();
    }
}
