<?php

namespace ErnestDefoe\Garrison\Search;

use ErnestDefoe\Garrison\Model\Server;
use Flarum\Search\Database\DatabaseSearchState;
use Flarum\Search\Filter\FilterInterface;
use Flarum\Search\SearchState;
use Flarum\Search\ValidateFilterTrait;

/**
 * `filter[server]=<id>`: one server's console. Narrows the searcher's query,
 * which already holds the visibility rule.
 *
 * @implements FilterInterface<DatabaseSearchState>
 */
class ConsoleServerFilter implements FilterInterface
{
    use ValidateFilterTrait;

    public function getFilterKey(): string
    {
        return 'server';
    }

    public function filter(SearchState $state, string|array $value, bool $negate): void
    {
        $server = Server::query()->find($this->asInt($value));
        $query = $state->getQuery();

        if ($server === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $method = $negate ? 'whereNot' : 'where';
        $query->$method(fn ($q) => $q->where('agent_id', $server->agent_id)->where('server_ref', $server->ref));
    }
}
