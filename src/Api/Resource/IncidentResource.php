<?php

namespace ErnestDefoe\Garrison\Api\Resource;

use ErnestDefoe\Garrison\Model\Incident;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Schema;
use Flarum\Api\Sort\SortColumn;

/**
 * The health ladder's incidents, newest first, for the admin panel.
 *
 * @extends AbstractDatabaseResource<Incident>
 */
class IncidentResource extends AbstractDatabaseResource
{
    public function type(): string
    {
        return 'garrison-incidents';
    }

    public function model(): string
    {
        return Incident::class;
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Index::make()
                ->authenticated()
                ->can('garrison.manage')
                ->defaultSort('-id')
                ->paginate(25, 100),
        ];
    }

    public function fields(): array
    {
        return [
            Schema\Integer::make('serverId'),
            Schema\Str::make('status'),
            Schema\Str::make('cause'),
            Schema\Integer::make('restarts'),
            Schema\DateTime::make('startedAt'),
            Schema\DateTime::make('resolvedAt')->nullable(),
            Schema\Arr::make('actions')->get(fn (Incident $incident) => $incident->actionList()),
        ];
    }

    public function sorts(): array
    {
        return [SortColumn::make('id')];
    }
}
