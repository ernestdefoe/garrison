<?php

namespace ErnestDefoe\Garrison\Search;

use ErnestDefoe\Garrison\Access\ServerPolicy;
use ErnestDefoe\Garrison\Model\ConsoleLine;
use ErnestDefoe\Garrison\Model\Server;
use Flarum\Search\Database\AbstractSearcher;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Console lines the actor may read: only `garrison.console` holders, only on
 * servers they can see and this edition covers. A game console carries chat,
 * IPs and admin commands, so it is not shown to everyone who can see a server.
 */
class ConsoleLineSearcher extends AbstractSearcher
{
    public function getQuery(User $actor): Builder
    {
        $query = ConsoleLine::query();

        if (! ServerPolicy::allows($actor, 'console')) {
            return $query->whereRaw('1 = 0');
        }

        $servers = Server::query()->entitled();

        if (! ServerPolicy::allows($actor, 'viewDetail')) {
            $servers->where('is_public', true);
        }

        $visible = $servers->get(['id', 'agent_id', 'ref']);

        if ($visible->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        // Lines are keyed by the agent and its own server ref (they can
        // arrive before the forum has recorded the server).
        return $query->where(function (Builder $q) use ($visible) {
            foreach ($visible as $server) {
                $q->orWhere(fn (Builder $w) => $w->where('agent_id', $server->agent_id)->where('server_ref', $server->ref));
            }
        });
    }
}
