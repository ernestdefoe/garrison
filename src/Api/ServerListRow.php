<?php

namespace ErnestDefoe\Garrison\Api;

use ErnestDefoe\Garrison\Game\Catalog;
use ErnestDefoe\Garrison\Game\Marks;
use ErnestDefoe\Garrison\Model\Identity;
use ErnestDefoe\Garrison\Model\Server;
use Flarum\User\User;

/**
 * One row of the forum's server list, shaped for the actor reading it.
 *
 * 🚨 Every field whose visibility depends on who is asking is decided here,
 * through ServerPolicy, and absent from the row (never merely hidden by the
 * page) when the actor may not have it.
 */
class ServerListRow
{
    /**
     * @return array<string, mixed>
     */
    public static function for(Server $server, User $actor, ?Identity $identity): array
    {
        return self::status($server)
            + self::stats($server)
            + ($actor->can('viewDetail', $server) ? self::staffDetail($server) : [])
            + ($server->joinDetailsVisibleTo($actor) ? self::joinDetails($server) : [])
            + self::abilities($server, $actor)
            + ($actor->isGuest() ? [] : self::identity($server, $identity));
    }

    /**
     * Public, like the player count: health is a separate field from state
     * because "running" and "players can get in" are different facts. The
     * player NAMES are public too (a name somebody chose to show in a shared
     * game is not a secret); null where the server does not report them.
     *
     * @return array<string, mixed>
     */
    protected static function status(Server $server): array
    {
        return [
            'id' => $server->id,
            'name' => $server->name,
            'driver' => $server->driver,
            'state' => $server->state,
            'detail' => $server->state_detail,
            'stale' => $server->isStale(),
            'playersOnline' => $server->players_online,
            'playersNames' => $server->playersOnline(),
            'playersMax' => $server->players_max,
            'runningSince' => $server->running_since?->toIso8601String(),
            'lastStatusAt' => $server->last_status_at?->toIso8601String(),
            'agentLate' => $server->agent?->isLate() ?? true,
            'health' => $server->health_state,
            'healthSummary' => $server->healthSummaryText(),
            'needsAttention' => (bool) $server->needs_attention,
            'autoRemediate' => (bool) $server->auto_remediate,
            'game' => $server->game,
            'gameName' => Catalog::name($server->game),
            // The usual port for this GAME, shown only as "usually port N"
            // where the operator set no join address.
            'defaultPort' => Catalog::port($server->game),
            // Resolved once here, so every surface draws the same picture.
            'iconUrl' => $server->icon_url,
            'mark' => Marks::forGame($server->game) ?? Marks::FALLBACK,
            'monogram' => Marks::monogram($server->name),
        ];
    }

    /**
     * 🚨 Only where the source is the kernel's own accounting is a figure
     * presented as exact; `ps` double-counts shared pages and is labelled
     * approximate.
     *
     * @return array<string, mixed>
     */
    protected static function stats(Server $server): array
    {
        if ($server->cpu_percent === null) {
            return [];
        }

        return [
            'cpuPercent' => round($server->cpu_percent, 2),
            'memoryBytes' => $server->memory_bytes,
            'memoryLimit' => $server->memory_limit,
            'statsSource' => $server->stats_source,
            'statsApproximate' => $server->stats_source === 'ps',
        ];
    }

    /**
     * 🚨 Staff only. Probe detail names ports, log patterns and addresses;
     * backup names say how often a server is backed up; off-site state is the
     * OUTCOME only (never a key or an endpoint, which the forum does not hold).
     *
     * @return array<string, mixed>
     */
    protected static function staffDetail(Server $server): array
    {
        return [
            'healthChecks' => $server->failingChecks(),
            // Rides along with every report, so "is there anything to
            // restore?" is answered at once, even with the host offline.
            'backups' => $server->backupList(),
            'offsite' => [
                'configured' => (bool) $server->offsite_configured,
                'bucket' => $server->offsite_bucket,
                'lastAt' => $server->offsite_last_at?->toIso8601String(),
                'lastOk' => (bool) $server->offsite_last_ok,
                'lastError' => $server->offsite_last_error,
            ],
        ];
    }

    /** @return array<string, mixed> */
    protected static function joinDetails(Server $server): array
    {
        return [
            'joinAddress' => $server->join_address,
            'joinPassword' => $server->join_password,
            'joinCode' => $server->join_code,
        ];
    }

    /**
     * What the page should DRAW. Not what is allowed: the Dispatcher decides
     * that on every queue, server-side, whatever these said.
     *
     * @return array<string, bool>
     */
    protected static function abilities(Server $server, User $actor): array
    {
        return [
            'canControl' => $actor->can('control', $server),
            'canConsole' => $actor->can('console', $server),
            'canManage' => $actor->can('manage', $server),
            'canConfig' => $actor->can('config', $server),
        ];
    }

    /**
     * 🚨 The actor's OWN identity on this server, and only ever their own:
     * anybody else's would map forum accounts to in-game names. `canLink` is
     * false where the server cannot whisper a code to one player.
     *
     * @return array<string, mixed>
     */
    protected static function identity(Server $server, ?Identity $identity): array
    {
        return [
            'identity' => $identity === null ? null : [
                'player' => $identity->player,
                'verified' => $identity->isVerified(),
                'awaitingCode' => ! $identity->isVerified() && $identity->codeIsLive(),
            ],
            'canLink' => $server->canVerifyPlayers(),
        ];
    }
}
