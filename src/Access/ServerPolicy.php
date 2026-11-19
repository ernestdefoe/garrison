<?php

namespace ErnestDefoe\Garrison\Access;

use ErnestDefoe\Garrison\Model\Server;
use Flarum\User\Access\AbstractPolicy;
use Flarum\User\User;

/**
 * Who may do what to a game server: the one place the permissions are read.
 *
 * - `view`: see that the server exists. Public servers are seen by everybody,
 *   guests included; the rest need `garrison.view`.
 * - `viewDetail`: operational detail (failing probes, backups, off-site state).
 * - `control`, `console`, `config`: restart and friends, the game console, and
 *   configuration files. Separate on purpose: sending a console line is in-game
 *   authority (ban, op, give) that restarting a server is not.
 * - `manage`: everything, including destroying data and provisioning.
 *
 * `garrison.manage` implies every other ability.
 */
class ServerPolicy extends AbstractPolicy
{
    public const PERMISSIONS = [
        'viewDetail' => 'garrison.view',
        'control' => 'garrison.control',
        'console' => 'garrison.console',
        'config' => 'garrison.config',
        'manage' => 'garrison.manage',
    ];

    public function view(User $actor, Server $server): ?string
    {
        return $server->is_public || self::allows($actor, 'viewDetail') ? $this->allow() : $this->deny();
    }

    public function viewDetail(User $actor, Server $server): ?string
    {
        return $this->decide($actor, 'viewDetail');
    }

    public function control(User $actor, Server $server): ?string
    {
        return $this->decide($actor, 'control');
    }

    public function console(User $actor, Server $server): ?string
    {
        return $this->decide($actor, 'console');
    }

    public function config(User $actor, Server $server): ?string
    {
        return $this->decide($actor, 'config');
    }

    public function manage(User $actor, Server $server): ?string
    {
        return $this->decide($actor, 'manage');
    }

    /** Whether $actor holds the permission behind $ability, or `garrison.manage`. */
    public static function allows(User $actor, string $ability): bool
    {
        return $actor->hasPermission('garrison.manage')
            || (isset(self::PERMISSIONS[$ability]) && $actor->hasPermission(self::PERMISSIONS[$ability]));
    }

    private function decide(User $actor, string $ability): string
    {
        return self::allows($actor, $ability) ? $this->allow() : $this->deny();
    }
}
