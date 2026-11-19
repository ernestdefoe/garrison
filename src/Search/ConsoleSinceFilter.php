<?php

namespace ErnestDefoe\Garrison\Search;

use Flarum\Search\Database\DatabaseSearchState;
use Flarum\Search\Filter\FilterInterface;
use Flarum\Search\SearchState;
use Flarum\Search\ValidateFilterTrait;

/**
 * `filter[since]=<line id>`: only lines after one the reader already has.
 * An id rather than a time, because two lines can share a second and paging
 * by time repeats or drops them.
 *
 * @implements FilterInterface<DatabaseSearchState>
 */
class ConsoleSinceFilter implements FilterInterface
{
    use ValidateFilterTrait;

    public function getFilterKey(): string
    {
        return 'since';
    }

    public function filter(SearchState $state, string|array $value, bool $negate): void
    {
        $state->getQuery()->where('id', $negate ? '<=' : '>', $this->asInt($value));
    }
}
