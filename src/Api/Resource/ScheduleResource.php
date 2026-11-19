<?php

namespace ErnestDefoe\Garrison\Api\Resource;

use ErnestDefoe\Garrison\Model\Schedule;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Schema;
use Flarum\Api\Sort\SortColumn;

/**
 * Scheduled work, for the admin panel.
 *
 * 🚨 Listed by the free package too. Creating and editing schedules lives in
 * garrison-pro, but the rows belong to the operator: removing pro leaves them
 * visible and plainly paused rather than vanished.
 *
 * @extends AbstractDatabaseResource<Schedule>
 */
class ScheduleResource extends AbstractDatabaseResource
{
    public function type(): string
    {
        return 'garrison-schedules';
    }

    public function model(): string
    {
        return Schedule::class;
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Index::make()
                ->authenticated()
                ->can('garrison.manage')
                ->defaultSort('serverId,atMinute')
                ->paginate(200, 500),
        ];
    }

    public function fields(): array
    {
        return [
            Schema\Integer::make('serverId'),
            Schema\Str::make('kind'),
            Schema\Integer::make('atMinute'),
            Schema\Str::make('days'),
            Schema\Str::make('timezone'),
            Schema\Str::make('payload')->nullable(),
            Schema\Integer::make('warnMinutes'),
            Schema\Str::make('warnPayload')->nullable(),
            Schema\Boolean::make('enabled'),
            Schema\DateTime::make('lastRunAt')->nullable(),
        ];
    }

    public function sorts(): array
    {
        return [SortColumn::make('serverId'), SortColumn::make('atMinute')];
    }
}
