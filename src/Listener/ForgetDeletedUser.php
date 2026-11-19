<?php

namespace ErnestDefoe\Garrison\Listener;

use ErnestDefoe\Garrison\Model\Command;
use ErnestDefoe\Garrison\Model\Identity;
use Flarum\User\Event\Deleted;

/**
 * When an account is deleted, its linked characters go with it, and the
 * commands it queued keep their audit rows but no longer name anybody.
 *
 * The foreign keys do the same on MySQL and PostgreSQL; this makes it hold on
 * SQLite too, which does not enforce them unless told to.
 */
class ForgetDeletedUser
{
    public function handle(Deleted $event): void
    {
        $id = $event->user->id;

        Identity::query()->where('user_id', $id)->delete();
        Command::query()->where('actor_id', $id)->update(['actor_id' => null]);
    }
}
