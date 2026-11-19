<?php

namespace ErnestDefoe\Garrison\Agent;

use Carbon\Carbon;
use ErnestDefoe\Garrison\Model\Server;
use ErnestDefoe\Garrison\Support\AgentInput;
use ErnestDefoe\Garrison\Support\Time;

/**
 * Folds one agent status report into a server row.
 *
 * 🚨 Field by field, never a mass assignment: the data comes from a REMOTE
 * agent, so the set of columns it can influence is exactly what is written
 * here, and cannot widen because somebody adds a field to the payload. Every
 * string is cut to its column (AgentInput::clip) and every time refuses Go's
 * zero time (Time::fromAgent).
 *
 * 🚨 Stored as reported, NOT interpreted. Deciding what to do about a health
 * report is the ladder's job, on a schedule, with the history in front of it;
 * a poll handler that also restarted servers would act on one reading.
 */
final class StatusReport
{
    /**
     * 🚨 The same pattern the agent generates (internal/backup/backup.go),
     * repeated here by intent: it stands between a backup id and an
     * arbitrary path, and a malformed id stored here would be a Restore
     * button that can only ever fail.
     */
    public const BACKUP_ID = '/^[a-z0-9][a-z0-9_-]{0,63}-\d{8}-\d{6}-[a-z0-9]{4}(-safety)?\.tar\.gz$/';

    /**
     * @param array<string, mixed> $report
     * @return array<int, mixed>|null who is online, or null when the server does not say
     */
    public static function apply(Server $server, array $report): ?array
    {
        self::state($server, $report);

        if (isset($report['stats']) && is_array($report['stats'])) {
            self::stats($server, $report['stats']);
        }

        if (isset($report['health']) && is_array($report['health'])) {
            self::health($server, $report['health']);
        }

        // Absent means "not reported, leave it"; [] means "none left" and
        // must overwrite (somebody just deleted the last one).
        if (isset($report['backups']) && is_array($report['backups'])) {
            $server->backups = json_encode(self::validBackups($report['backups']));
        }

        self::offsite($server, is_array($report['offsite'] ?? null) ? $report['offsite'] : []);

        $server->last_status_at = Carbon::now();
        $server->updated_at = Carbon::now();

        return self::players($server, $report);
    }

    /** @param array<string, mixed> $report */
    private static function state(Server $server, array $report): void
    {
        $server->driver = AgentInput::clip($report['driver'] ?? null, 32) ?? $server->driver ?? 'unknown';

        // The agent's own config says what game it is; the forum never guesses
        // from an image name.
        if (! empty($report['game'])) {
            $server->game = AgentInput::clip($report['game'], 64);
        }

        $server->state = AgentInput::clip($report['state'] ?? null, 32) ?? 'unknown';
        $server->state_detail = AgentInput::clip($report['detail'] ?? null, 255);
        $server->pid = isset($report['pid']) ? (int) $report['pid'] : null;
        $server->running_since = Time::fromAgent($report['since'] ?? null);
    }

    /**
     * `source` is kept because it decides whether a figure may be presented as
     * exact (cgroup2, docker) or labelled approximate (ps).
     *
     * @param array<string, mixed> $stats
     */
    private static function stats(Server $server, array $stats): void
    {
        $server->cpu_percent = isset($stats['cpuPercent']) ? (float) $stats['cpuPercent'] : null;
        $server->memory_bytes = isset($stats['memoryBytes']) ? (int) $stats['memoryBytes'] : null;
        $server->memory_limit = ! empty($stats['memoryLimit']) ? (int) $stats['memoryLimit'] : null;
        $server->stats_source = AgentInput::clip($stats['source'] ?? null, 16);
    }

    /**
     * Protocol 2 sends the summary as an ID and params as well, so it can be
     * translated. From an older agent both are cleared: a stale ID from before
     * a downgrade must not outlive the English it described.
     *
     * @param array<string, mixed> $health
     */
    private static function health(Server $server, array $health): void
    {
        $server->health_state = AgentInput::clip($health['state'] ?? null, 16) ?? 'unknown';
        $server->health_summary = AgentInput::clip($health['summary'] ?? null, 255);

        $id = $health['summaryId'] ?? null;
        $params = $health['summaryParams'] ?? null;

        $server->health_summary_id = is_string($id) && preg_match('/^[a-z0-9_]{1,64}$/', $id) ? $id : null;
        $server->health_summary_params = $server->health_summary_id !== null && is_array($params) && $params !== []
            ? json_encode($params)
            : null;
        $server->health_checks = isset($health['results']) ? json_encode($health['results']) : null;
    }

    /**
     * 🚨 An ABSENT `offsite` clears the flags rather than leaving them: an
     * operator who removed the bucket keys turned copies OFF, and a panel
     * still saying "copies are going to b2" would be a false reassurance.
     *
     * @param array<string, mixed> $offsite
     */
    private static function offsite(Server $server, array $offsite): void
    {
        $on = ! empty($offsite['configured']);

        $server->offsite_configured = $on;
        $server->offsite_bucket = $on ? AgentInput::clip($offsite['bucket'] ?? null, 255) : null;
        $server->offsite_last_ok = $on && ! empty($offsite['lastOk']);
        $server->offsite_last_error = $on ? AgentInput::clip($offsite['lastError'] ?? null, 2000) : null;
        $server->offsite_last_at = $on ? Time::fromAgent($offsite['lastAt'] ?? null) : null;
    }

    /**
     * 🚨 "Nobody is playing" and "this server does not say" look the same in
     * an empty list and mean opposite things: one is an empty game, the other
     * a feature nobody turned on. So `playersKnown` is stored, and the names
     * only when it is set. Whether linking works (`canVerify`) is null from an
     * agent too old to say, rather than guessed.
     *
     * @param array<string, mixed> $report
     * @return array<int, mixed>|null
     */
    private static function players(Server $server, array $report): ?array
    {
        $known = ! empty($report['playersKnown']);
        $online = $known ? array_values((array) ($report['players'] ?? [])) : null;

        $server->players_known = $known;
        $server->players_online_names = $known ? json_encode($online) : null;
        $server->players_can_verify = $known && array_key_exists('canVerify', $report) ? (bool) $report['canVerify'] : null;

        return $online;
    }

    /**
     * @param array<int, mixed> $reported
     * @return array<int, array{id: string, size: int, at: string, safety: bool}>
     */
    private static function validBackups(array $reported): array
    {
        $out = [];

        foreach ($reported as $b) {
            if (is_array($b) && is_string($b['id'] ?? null) && preg_match(self::BACKUP_ID, $b['id'])) {
                $out[] = [
                    'id' => $b['id'],
                    'size' => (int) ($b['size'] ?? 0),
                    'at' => (string) ($b['at'] ?? ''),
                    'safety' => ! empty($b['safety']),
                ];
            }
        }

        return $out;
    }
}
