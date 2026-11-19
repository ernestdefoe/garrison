<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/*
 * Foreign keys, so a host's rows go with it.
 *
 * Rows already orphaned by an earlier unpair are removed first: a foreign key
 * cannot be added over rows that break it. Names are left to Laravel, which
 * prefixes them per install (two forums sharing one database must not collide).
 */
$keys = [
    // child table => [column, parent table]
    'garrison_servers' => ['agent_id', 'garrison_agents'],
    'garrison_commands' => ['agent_id', 'garrison_agents'],
    'garrison_console' => ['agent_id', 'garrison_agents'],
    'garrison_incidents' => ['server_id', 'garrison_servers'],
    'garrison_schedules' => ['server_id', 'garrison_servers'],
    'garrison_identities' => ['server_id', 'garrison_servers'],
    'garrison_sessions' => ['server_id', 'garrison_servers'],
];

return [
    'up' => function (Builder $schema) use ($keys) {
        $db = $schema->getConnection();

        foreach ($keys as $child => [$column, $parent]) {
            $db->table($child)->whereNotIn($column, $db->table($parent)->select('id'))->delete();

            $schema->table($child, function (Blueprint $table) use ($column, $parent) {
                $table->foreign($column)->references('id')->on($parent)->cascadeOnDelete();
            });
        }
    },

    'down' => function (Builder $schema) use ($keys) {
        foreach ($keys as $child => [$column]) {
            $schema->table($child, function (Blueprint $table) use ($column) {
                $table->dropForeign([$column]);
            });
        }
    },
];
