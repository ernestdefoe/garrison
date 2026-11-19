<?php

namespace ErnestDefoe\Garrison\Api\Resource;

use ErnestDefoe\Garrison\Agent\Pairing;
use ErnestDefoe\Garrison\Model\GarrisonAgent;
use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Schema;
use Flarum\Api\Sort\SortColumn;
use Illuminate\Database\Eloquent\Builder;
use Tobyz\JsonApiServer\Context as BaseContext;

/**
 * Paired game hosts, for the admin panel. Managers only.
 *
 * Create IS pairing and Delete IS unpairing, both through the Pairing service,
 * so the free edition's host cap and the unpair cleanup hold here exactly as
 * they do for `php flarum garrison:pair`.
 *
 * @extends AbstractDatabaseResource<GarrisonAgent>
 */
class AgentResource extends AbstractDatabaseResource
{
    public function __construct(
        protected Pairing $pairing
    ) {
    }

    public function type(): string
    {
        return 'garrison-agents';
    }

    public function model(): string
    {
        return GarrisonAgent::class;
    }

    public function scope(Builder $query, BaseContext $context): void
    {
        // The server totals in the same query, not one count per host.
        $query->withCount('servers');
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Index::make()
                ->authenticated()
                ->can('garrison.manage')
                ->defaultSort('name')
                ->paginate(100, 200),
            Endpoint\Create::make()
                ->authenticated()
                ->can('garrison.manage'),
            Endpoint\Delete::make()
                ->authenticated()
                ->can('garrison.manage'),
        ];
    }

    public function fields(): array
    {
        return [
            Schema\Str::make('name')
                ->writableOnCreate()
                ->requiredOnCreate()
                ->maxLength(255),

            /*
             * 🚨 The plaintext token, in the Create response ONLY. It is
             * stored nowhere (the row keeps a hash), so this is the one time
             * anybody can see it.
             */
            Schema\Str::make('token')
                ->visible(fn (GarrisonAgent $agent) => $agent->plainToken !== null)
                ->get(fn (GarrisonAgent $agent) => $agent->plainToken),

            Schema\Str::make('version')->nullable(),
            Schema\Str::make('os')->nullable(),
            Schema\Str::make('arch')->nullable(),
            Schema\Arr::make('drivers')->get(fn (GarrisonAgent $agent) => $agent->driverList()),
            Schema\DateTime::make('lastSeenAt')->nullable(),
            Schema\Boolean::make('late')->get(fn (GarrisonAgent $agent) => $agent->isLate()),
            Schema\Integer::make('serverCount')->get(fn (GarrisonAgent $agent) => (int) ($agent->servers_count ?? 0)),
        ];
    }

    public function sorts(): array
    {
        return [SortColumn::make('name')];
    }

    /**
     * @param GarrisonAgent $model
     * @param Context $context
     */
    public function create(object $model, BaseContext $context): object
    {
        [$agent, $token] = $this->pairing->pair((string) $model->name);
        $agent->plainToken = $token;

        return $agent;
    }

    /**
     * @param GarrisonAgent $model
     * @param Context $context
     */
    public function delete(object $model, BaseContext $context): void
    {
        $this->pairing->unpair($model);
    }
}
