<?php

namespace ErnestDefoe\Garrison\Api\Resource;

use ErnestDefoe\Garrison\Access\ServerPolicy;
use ErnestDefoe\Garrison\Model\Command;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Schema;
use Illuminate\Database\Eloquent\Builder;
use Tobyz\JsonApiServer\Context;

/**
 * A queued command's outcome, so the page can say how it went: a 202 is not
 * an outcome, and a restore that only ever said "queued" would leave the
 * operator guessing whether their world came back.
 *
 * 🚨 Readable by whoever queued it, or by `garrison.manage`. A result can
 * carry more than its verb suggests (a failed console.send echoes the line),
 * so it is not for everyone who can see the server. Anybody else gets 404.
 *
 * @extends AbstractDatabaseResource<Command>
 */
class CommandResource extends AbstractDatabaseResource
{
    public function type(): string
    {
        return 'garrison-commands';
    }

    public function model(): string
    {
        return Command::class;
    }

    public function scope(Builder $query, Context $context): void
    {
        $actor = $context->getActor();

        if (! ServerPolicy::allows($actor, 'manage')) {
            $query->where('actor_id', $actor->id);
        }
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Show::make()->authenticated(),
        ];
    }

    public function fields(): array
    {
        return [
            Schema\Str::make('verb'),
            Schema\Str::make('status'),
            Schema\Str::make('errorCode')->nullable(),
            // The host's own words ("no such backup"), shown as detail under a
            // translated headline, never as the whole message.
            Schema\Str::make('errorMessage')->nullable(),
            Schema\Arr::make('result')
                ->get(fn (Command $command) => $command->result === null ? null : (array) json_decode($command->result, true))
                ->nullable(),
            Schema\DateTime::make('completedAt')->nullable(),
        ];
    }
}
