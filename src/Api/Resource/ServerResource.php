<?php

namespace ErnestDefoe\Garrison\Api\Resource;

use Carbon\Carbon;
use ErnestDefoe\Garrison\Access\ServerPolicy;
use ErnestDefoe\Garrison\Game\Catalog;
use ErnestDefoe\Garrison\Model\Server;
use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Schema;
use Flarum\Api\Sort\SortColumn;
use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\Builder;
use Tobyz\JsonApiServer\Context as BaseContext;

/**
 * Servers as a JSON:API type: the admin panel's list and settings, and the
 * subject of Garrison's notifications.
 *
 * 🚨 Registered even on a forum that never opens the admin panel: without a
 * resource for the notification subject model, /api/notifications returns 500
 * for EVERY user the moment a notification exists (core maps each subject model
 * to a type, and a model with none becomes a null type).
 *
 * Readers see the public face only (name, game, state, health). The join
 * details and settings are visible to, and writable by, `garrison.manage`.
 * The forum's own status page reads /api/garrison/servers instead, which shapes
 * each row for the actor (join details for the chosen group, probe detail for
 * staff) in one request for every widget on the page.
 *
 * @extends AbstractDatabaseResource<Server>
 */
class ServerResource extends AbstractDatabaseResource
{
    public function type(): string
    {
        return 'garrison-servers';
    }

    public function model(): string
    {
        return Server::class;
    }

    /**
     * The same rule as the status page (ServerPolicy::view): public servers
     * for everybody, the rest for `garrison.view`. Including a notification's
     * subject is a way to read a row, so it answers to the same gate.
     */
    public function scope(Builder $query, BaseContext $context): void
    {
        if (! ServerPolicy::allows($context->getActor(), 'viewDetail')) {
            $query->where('is_public', true);
        }
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Index::make()
                ->authenticated()
                ->can('garrison.manage')
                ->defaultSort('name')
                ->paginate(100, 500),
            Endpoint\Show::make()
                ->authenticated()
                ->can('manage'),
            Endpoint\Update::make()
                ->authenticated()
                ->can('manage'),
        ];
    }

    public function fields(): array
    {
        return [
            Schema\Str::make('name')->writable($this->managing(...))->minLength(1)->maxLength(255),
            Schema\Str::make('ref'),
            Schema\Str::make('game')->nullable(),
            Schema\Str::make('state')->nullable(),
            Schema\Str::make('health')->property('health_state')->nullable(),
            Schema\Str::make('iconUrl')->property('icon_url')->nullable(),
            Schema\Boolean::make('isPublic')->writable($this->managing(...)),
            ...$this->managerFields(),
        ];
    }

    /**
     * 🚨 What only `garrison.manage` sees and sets. An allow-list: `state`,
     * `health`, `ref` and the agent are the agent's to report, and an admin
     * writing them would put the forum out of step with the host.
     *
     * @return array<int, \Tobyz\JsonApiServer\Schema\Field\Field>
     */
    protected function managerFields(): array
    {
        $fields = [
            Schema\Integer::make('agentId'),
            Schema\Str::make('driver')->nullable(),
            Schema\Boolean::make('needsAttention'),
            Schema\Str::make('gameName')->get(fn (Server $s) => Catalog::name($s->game))->nullable(),
            Schema\Boolean::make('canFetchLogo')->get(fn (Server $s) => Catalog::artworkCandidates($s->game) !== []),
            Schema\Boolean::make('autoRemediate')->writable(),
            // Clamped: a typo must not mean a backup every few seconds.
            Schema\Integer::make('backupEveryHours')->writable()->min(0)->max(24 * 30),
            Schema\Integer::make('joinGroupId')->writable()->nullable(),
            $this->optionalText('joinAddress', 255),
            $this->optionalText('joinPassword', 255),
            $this->optionalText('joinCode', 64),

            /*
             * 🚨 Write-only, and the only way needs_attention is ever cleared.
             * The ladder never re-arms itself: it gave up because restarting
             * did not help, and a person has to say "I have looked".
             */
            Schema\Boolean::make('clearAttention')
                ->writable()
                ->visible(false)
                ->set(function (Server $server, mixed $value) {
                    if ($value) {
                        $server->needs_attention = false;
                        $server->unready_polls = 0;
                        $server->unready_since = null;
                        $server->last_remediation_at = null;
                    }
                }),
        ];

        foreach ($fields as $field) {
            if ($field->name !== 'clearAttention') {
                $field->visible($this->managing(...));
            }
        }

        return $fields;
    }

    /** A text setting where an empty value means "not set". */
    protected function optionalText(string $name, int $max): Schema\Str
    {
        return Schema\Str::make($name)
            ->writable()
            ->nullable()
            ->maxLength($max)
            ->set(function (Server $server, ?string $value) use ($name) {
                $value = $value === null ? '' : trim($value);
                $server->{Str::snake($name)} = $value === '' ? null : $value;
            });
    }

    /** Called as ($model, $context), or ($context) where there is no model. */
    protected function managing(mixed $modelOrContext, ?Context $context = null): bool
    {
        $context ??= $modelOrContext;

        return $context instanceof Context && ServerPolicy::allows($context->getActor(), 'manage');
    }

    public function sorts(): array
    {
        return [SortColumn::make('name')];
    }

    /**
     * @param Server $model
     * @param Context $context
     */
    public function update(object $model, BaseContext $context): object
    {
        $model->updated_at = Carbon::now();

        return parent::update($model, $context);
    }
}
