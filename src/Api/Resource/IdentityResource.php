<?php

namespace ErnestDefoe\Garrison\Api\Resource;

use ErnestDefoe\Garrison\Model\Identity;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Schema;
use Flarum\Api\Sort\SortColumn;

/**
 * Who is linked to which character, for the admin panel, so an operator can
 * undo a link a member cannot (somebody who left, a link made in error).
 * Unverified claims are included and marked: pending, not wrong.
 *
 * @extends AbstractDatabaseResource<Identity>
 */
class IdentityResource extends AbstractDatabaseResource
{
    public function type(): string
    {
        return 'garrison-identities';
    }

    public function model(): string
    {
        return Identity::class;
    }

    public function endpoints(): array
    {
        return [
            Endpoint\Index::make()
                ->authenticated()
                ->can('garrison.manage')
                ->eagerLoad('user')
                ->defaultSort('serverId')
                ->paginate(200, 500),
        ];
    }

    public function fields(): array
    {
        return [
            Schema\Integer::make('serverId'),
            Schema\Str::make('player'),
            Schema\Boolean::make('verified')->get(fn (Identity $identity) => $identity->isVerified()),
            Schema\Integer::make('userId')->nullable(),
            Schema\Str::make('username')->get(fn (Identity $identity) => $identity->user?->username)->nullable(),
            Schema\Str::make('displayName')->get(fn (Identity $identity) => $identity->user?->display_name)->nullable(),
            Schema\DateTime::make('since')->property('verified_at')->nullable(),
        ];
    }

    public function sorts(): array
    {
        return [SortColumn::make('serverId')];
    }
}
