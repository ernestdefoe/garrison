<?php

namespace ErnestDefoe\Garrison\Api\Resource;

use ErnestDefoe\Garrison\Model\ConsoleLine;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Schema;
use Flarum\Api\Sort\SortColumn;

/**
 * A server's console, read with `filter[server]` and `filter[since]`.
 * Who may read which lines is ConsoleLineSearcher's rule. Kept 48 hours.
 *
 * @extends AbstractDatabaseResource<ConsoleLine>
 */
class ConsoleLineResource extends AbstractDatabaseResource
{
    public const MAX_LINES = 500;

    public function type(): string
    {
        return 'garrison-console-lines';
    }

    public function model(): string
    {
        return ConsoleLine::class;
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Index::make()
                ->authenticated()
                ->defaultSort('-id')
                ->paginate(200, self::MAX_LINES),
        ];
    }

    public function fields(): array
    {
        return [
            Schema\DateTime::make('at'),
            Schema\Str::make('text'),
            Schema\Boolean::make('stderr'),
        ];
    }

    public function sorts(): array
    {
        return [SortColumn::make('id')];
    }
}
