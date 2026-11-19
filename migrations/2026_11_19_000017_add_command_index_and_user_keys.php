<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/*
 * - An index for the scheduler's once-a-minute "delivered and never answered"
 *   scan, which otherwise reads the whole command history.
 * - Foreign keys to users: a linked identity goes with its account; a command
 *   keeps its audit row and forgets who queued it.
 *
 * Rows already orphaned by deleted accounts are cleaned up first, because a
 * foreign key cannot be added over rows that break it.
 */
return [
    'up' => function (Builder $schema) {
        $db = $schema->getConnection();
        $users = $db->table('users')->select('id');

        $db->table('garrison_identities')->whereNotIn('user_id', $users)->delete();
        $db->table('garrison_commands')->whereNotNull('actor_id')->whereNotIn('actor_id', $users)->update(['actor_id' => null]);

        $schema->table('garrison_commands', function (Blueprint $table) {
            $table->index(['status', 'delivered_at']);
            $table->foreign('actor_id')->references('id')->on('users')->nullOnDelete();
        });

        $schema->table('garrison_identities', function (Blueprint $table) {
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    },

    'down' => function (Builder $schema) {
        $schema->table('garrison_identities', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
        });

        $schema->table('garrison_commands', function (Blueprint $table) {
            $table->dropForeign(['actor_id']);
            $table->dropIndex(['status', 'delivered_at']);
        });
    },
];
