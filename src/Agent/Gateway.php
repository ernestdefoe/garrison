<?php

namespace ErnestDefoe\Garrison\Agent;

use Carbon\Carbon;
use ErnestDefoe\Garrison\Model\Command;
use ErnestDefoe\Garrison\Model\ConsoleLine;
use ErnestDefoe\Garrison\Model\GarrisonAgent;
use ErnestDefoe\Garrison\Model\Server;
use ErnestDefoe\Garrison\Players\Tracker;
use ErnestDefoe\Garrison\Support\Time;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\ConnectionInterface;

/**
 * The forum half of the agent link.
 *
 * 🚨 THE TRANSPORT DECISION, and everything about installing Garrison follows
 * from it.
 *
 * The agent holds a long-lived connection, which PHP cannot do — a request
 * handler is not a daemon. The tempting answer is to ship a small Go gateway
 * that runs on the forum host alongside Flarum and holds the sockets. It would
 * be technically nicer and it is the wrong trade: it means Garrison cannot be
 * installed by `composer require`, it will not run on shared hosting at all,
 * and every support thread starts with "is the gateway running?".
 *
 * So the agent LONG-POLLS over ordinary HTTPS instead. It asks for work, the
 * forum holds the request open for a few seconds, and answers the moment
 * something is queued. Measured on the dev host: `max_execution_time=0` under
 * FPM and `fastcgi_read_timeout 900`, so holding a request for 25 seconds is
 * comfortable. A host that cuts requests shorter makes the poll fail, and the
 * agent retries with a back-off (see the README's Installing section).
 *
 * What this keeps: the agent still dials OUT, so a game host needs no inbound
 * port. What it costs: console output is near-real-time rather than instant,
 * and each connected agent occupies one PHP worker for its poll window. The
 * README's Installing section tells operators to size `pm.max_children` for
 * that.
 * A gateway can be added later as an OPTIONAL upgrade for people who want
 * sub-second streaming; it must never be the only way in.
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
     * Record the agent's answer to one command.
     */
    public function recordResult(GarrisonAgent $agent, int $commandId, bool $ok, ?array $data, ?string $errorCode, ?string $errorMessage): void
    {
        /** @var Command|null $command */
        $command = Command::query()
            ->where('id', $commandId)
            ->where('agent_id', $agent->id) // an agent may only answer its own
            ->first();

        if ($command === null) {
            return;
        }

        // A result for a command already completed is a duplicate delivery,
        // not new information. Dropping it keeps the audit log honest about
        // when something actually happened.
        if (in_array($command->status, ['done', 'failed'], true)) {
            return;
        }

        $command->status = $ok ? 'done' : 'failed';
        $command->result = $data === null ? null : json_encode($data);
        $command->error_code = $errorCode;
        $command->error_message = $errorMessage;
        $command->completed_at = Carbon::now();
        $command->save();
    }

    /**
     * Fold a status report into the cached server row.
     *
     * 🚨 Keyed on (agent_id, ref) and NOT on anything the agent chose
     * freely. An agent cannot introduce a server under another agent's
     * id, and it cannot rename its way into a row that is not its own.
     */
    public function recordStatus(GarrisonAgent $agent, array $report): void
    {
        $ref = (string) self::clip($report['server'] ?? '', 128);

        if ($ref === '') {
            return;
        }

        /**
         * 🚨 Looked up and assigned field by field, never firstOrNew() with an
         * array. Flarum's AbstractModel guards mass assignment, so the array
         * form throws MassAssignmentException — but the better reason is that
         * this data comes from a REMOTE agent. Assigning explicitly means the
         * set of columns an agent can influence is visible in this method and
         * cannot widen by someone adding a field to the payload later.
         */
        $server = Server::query()
            ->where('agent_id', $agent->id)
            ->where('ref', $ref)
            ->first();

        if ($server === null) {
            $server = new Server();
            $server->agent_id = $agent->id;
            $server->ref = $ref;
            $server->name = (string) (self::clip($report['name'] ?? null, 255) ?? $ref);
            $server->created_at = Carbon::now();
        }

        $server->driver = self::clip($report['driver'] ?? null, 32) ?? $server->driver ?? 'unknown';

        // The agent knows what game it is running because its own config says
        // so. The forum never guesses from an image name — a guess that is
        // wrong once is worse than an honest "unknown".
        if (! empty($report['game'])) {
            $server->game = self::clip($report['game'], 64);
        }
        $server->state = self::clip($report['state'] ?? null, 32) ?? 'unknown';
        $server->state_detail = self::clip($report['detail'] ?? null, 255);
        $server->pid = isset($report['pid']) ? (int) $report['pid'] : null;

        /**
         * 🚨 Guarded at the boundary as well as at the source. Go's zero time
         * marshals as "0001-01-01T00:00:00Z", which is non-empty and parses
         * cleanly — the status page cheerfully showed "Started Dec 31, 0000".
         * The agent no longer sends it, and this refuses it anyway: data from
         * a remote process is checked here, not trusted to have been checked
         * over there.
         */
        $server->running_since = Time::fromAgent($report['since'] ?? null);

        if (isset($report['stats']) && is_array($report['stats'])) {
            $stats = $report['stats'];
            $server->cpu_percent = isset($stats['cpuPercent']) ? (float) $stats['cpuPercent'] : null;
            $server->memory_bytes = isset($stats['memoryBytes']) ? (int) $stats['memoryBytes'] : null;
            $server->memory_limit = ! empty($stats['memoryLimit']) ? (int) $stats['memoryLimit'] : null;
            // Kept because it is the difference between a number the forum can
            // present as exact and one it should label approximate: cgroup2
            // and docker are the kernel's own accounting, ps is an estimate.
            $server->stats_source = self::clip($stats['source'] ?? null, 16);
        }

        /**
         * 🚨 Stored as the agent reported it, and NOT interpreted here.
         * Deciding what to do about it is the ladder's job, on a schedule,
         * with the history in front of it — a poll handler that also restarts
         * servers would act on one reading, which is the single worst thing
         * this feature could do.
         */
        if (isset($report['health']) && is_array($report['health'])) {
            $health = $report['health'];
            $server->health_state = self::clip($health['state'] ?? null, 16) ?? 'unknown';
            $server->health_summary = self::clip($health['summary'] ?? null, 255);

            /*
             * Protocol 2: the summary as an ID and params, so it can be
             * translated. Absent from an older agent, and then both are
             * cleared — a stale ID from before a downgrade must not outlive
             * the English it described.
             */
            $summaryId = $health['summaryId'] ?? null;
            $summaryParams = $health['summaryParams'] ?? null;
            $server->health_summary_id = is_string($summaryId) && preg_match('/^[a-z0-9_]{1,64}$/', $summaryId)
                ? $summaryId
                : null;
            $server->health_summary_params = $server->health_summary_id !== null && is_array($summaryParams) && $summaryParams !== []
                ? json_encode($summaryParams)
                : null;
            $server->health_checks = isset($health['results'])
                ? json_encode($health['results'])
                : null;
        }

        /**
         * 🚨 Validated here, not trusted. The agent generates these ids and
         * refuses anything that does not match the pattern it generates — but
         * this row is what the forum will later hand BACK as the id to restore
         * or delete, so the forum checks the shape too.
         *
         * Not because the agent's check is doubted: because the two checks
         * fail differently. A malformed id that gets stored here becomes a
         * button in somebody's browser that can only ever error, and the
         * operator reading "restore failed" has no way to tell a broken
         * archive from a broken panel. Refusing it at the door means the
         * button is never drawn.
         *
         * `is_array` on the whole field first: a report without backups (every
         * server that has none configured, which is most of them) must not
         * overwrite anything, and `[]` is a real answer meaning "none left"
         * that MUST overwrite — somebody just deleted the last one.
         */
        if (isset($report['backups']) && is_array($report['backups'])) {
            $server->backups = json_encode($this->validBackups($report['backups']));
        }

        /**
         * 🚨 An ABSENT `offsite` clears the flags; it does not leave them
         * standing.
         *
         * An operator who removes the bucket keys from the agent's config has
         * turned off-site copies OFF, and the panel must stop claiming
         * otherwise. Treating absence as "no news" would leave a server showing
         * "copies are going to b2" months after they stopped — the most
         * dangerous kind of stale, because it is a reassurance.
         */
        $offsite = $report['offsite'] ?? null;

        if (is_array($offsite) && ! empty($offsite['configured'])) {
            $server->offsite_configured = true;
            $server->offsite_bucket = self::clip($offsite['bucket'] ?? null, 255);
            $server->offsite_last_ok = ! empty($offsite['lastOk']);
            $server->offsite_last_error = empty($offsite['lastError']) ? null : (string) $offsite['lastError'];

            $server->offsite_last_at = Time::fromAgent($offsite['lastAt'] ?? null);
        } else {
            $server->offsite_configured = false;
            $server->offsite_bucket = null;
            $server->offsite_last_at = null;
            $server->offsite_last_ok = false;
            $server->offsite_last_error = null;
        }

        /**
         * 🚨 Who is playing, and the difference between "nobody" and "this
         * server does not say".
         *
         * They look identical in an empty list and mean opposite things on a
         * panel: one is an empty game, the other is a feature nobody turned on.
         * Showing "0 players" for the second is a quiet lie that makes an
         * operator think their server is dead.
         */
        $known = ! empty($report['playersKnown']);
        $online = $known ? array_values((array) ($report['players'] ?? [])) : null;

        $server->players_known = $known;
        $server->players_online_names = $known ? json_encode($online) : null;

        // Whether linking can be offered here. Absent from an agent too old
        // to report it, which is stored as null rather than guessed.
        $server->players_can_verify = $known && array_key_exists('canVerify', $report)
            ? (bool) $report['canVerify']
            : null;

        $server->last_status_at = Carbon::now();
        $server->updated_at = Carbon::now();
        $server->save();

        /*
         * 🚨 Sessions are reconciled AFTER the save, and outside it.
         *
         * The tracker writes its own rows, and doing that before the server
         * row is saved would leave a session pointing at a server whose state
         * the forum has not yet recorded — the two would disagree for the
         * length of one request, which is exactly long enough for a page load
         * to catch it.
         *
         * 🚨 And under the agent's lock. Two overlapping polls for one agent would
         * otherwise both see a player as new and open two sessions for them.
         * The poll that loses simply skips this; the next report reconciles.
         */
        $this->exclusively($agent, 'players', fn () => $this->tracker->sync($server, $online));
    }

    /**
     * 🚨 The same pattern the agent generates, repeated on this side.
     *
     * Kept in step with internal/backup/backup.go by intent rather than by
     * machinery — there is no way for PHP to import a Go constant. The pattern
     * is deliberately strict: it is what stands between a backup id and an
     * arbitrary path, on both halves of this product.
     */
    protected const BACKUP_ID = '/^[a-z0-9][a-z0-9_-]{0,63}-\d{8}-\d{6}-[a-z0-9]{4}(-safety)?\.tar\.gz$/';

    /**
     * @param array<int, mixed> $reported
     * @return array<int, array{id: string, size: int, at: string, safety: bool}>
     */
    protected function validBackups(array $reported): array
    {
        $out = [];

        foreach ($reported as $b) {
            if (! is_array($b) || ! isset($b['id']) || ! is_string($b['id'])) {
                continue;
            }

            if (! preg_match(self::BACKUP_ID, $b['id'])) {
                continue;
            }

            $out[] = [
                'id' => $b['id'],
                'size' => (int) ($b['size'] ?? 0),
                'at' => (string) ($b['at'] ?? ''),
                'safety' => ! empty($b['safety']),
            ];
        }

        return $out;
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
                'server_ref' => (string) self::clip($line['server'], 128),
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
            $agent->version = self::clip($info['version'] ?? null, 64) ?? $agent->version;
            $agent->os = self::clip($info['os'] ?? null, 32) ?? $agent->os;
            $agent->arch = self::clip($info['arch'] ?? null, 32) ?? $agent->arch;

            if (isset($info['drivers']) && is_array($info['drivers'])) {
                $agent->drivers = json_encode(array_values($info['drivers']));
            }
        }

        $agent->updated_at = Carbon::now();
        $agent->save();
    }

    /**
     * 🚨 An agent's string, cut to the width of the column it goes into.
     *
     * The agent is a remote process and may send anything. MySQL in strict
     * mode and PostgreSQL REJECT an over-long value rather than truncating it,
     * so one long state detail would fail that agent's every poll with a 500,
     * and it would never receive a command again. Non-strings become null.
     */
    private static function clip(mixed $value, int $max): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
