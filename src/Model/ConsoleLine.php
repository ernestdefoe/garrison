<?php

namespace ErnestDefoe\Garrison\Model;

use Flarum\Database\AbstractModel;

/**
 * One line of a server's console, as the agent shipped it. Kept 48 hours.
 *
 * Keyed by agent and the agent's own server ref, not a server id: lines can
 * arrive for a server the forum has not recorded yet (an install in progress).
 *
 * @property int $id
 * @property int $agent_id
 * @property string $server_ref
 * @property \Carbon\Carbon $at
 * @property string $text
 * @property bool $stderr
 */
class ConsoleLine extends AbstractModel
{
    protected $table = 'garrison_console';

    public $timestamps = false;

    protected $casts = [
        'at' => 'datetime',
        'stderr' => 'boolean',
    ];
}
