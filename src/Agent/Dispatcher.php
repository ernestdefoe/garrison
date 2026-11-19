<?php

namespace ErnestDefoe\Garrison\Agent;

use Carbon\Carbon;
use ErnestDefoe\Garrison\Edition;
use ErnestDefoe\Garrison\Entitled;
use ErnestDefoe\Garrison\Model\Command;
use ErnestDefoe\Garrison\Model\Server;
use Flarum\Foundation\ValidationException;
use Flarum\User\Exception\PermissionDeniedException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Flarum\Locale\TranslatorInterface;
use Flarum\User\User;

/**
 * Queues a command for an agent, having first decided whether it may be asked
 * for at all.
 *
 * 🚨 This class is the forum's half of the security boundary and it repeats
 * the agent's verb set on purpose.
 *
 * The agent refuses anything outside its closed set no matter what reaches it —
 * that is the guarantee, and it does not depend on this file being correct.
 * But a forum that will happily queue `shell.exec` and let the agent reject it
 * has already lost something worth keeping: the audit log fills with attempts
 * nobody can distinguish from bugs, and the UI can offer controls that cannot
 * work. Refusing here too means the two halves agree, and a disagreement
 * between them is a signal rather than noise.
 */
class Dispatcher
{
    /**
     * Every verb the forum may queue (agent.ping and agent.info are the agent's
     * own housekeeping, not things a person clicks): the CATALOGUE, not the
     * permission.
     *
     * 🚨 Which of these a given install may actually queue is `Edition::verbs()`,
     * because half of them belong to garrison-pro. This list stays complete so
     * that an unknown verb and an unlicensed one give different answers: one is
     * a typo, the other is an upgrade, and telling a customer "unknown verb"
     * when they have hit the edge of their tier is a support ticket about
     * nothing.
     *
     * `EditionTest` asserts that FREE_VERBS and PRO_VERBS partition this list
     * exactly, so a verb added here can never quietly belong to neither tier.
     */
    public const QUEUEABLE = [
        'server.status',
        'server.start',
        'server.stop',
        'server.restart',
        'server.stats',
        'console.tail',
        'console.send',
        'backup.create',
        'backup.list',
        'backup.restore',
        'backup.delete',
        'config.list',
        'config.get',
        'config.set',
        'player.verify',
        'provision.templates',
        'provision.install',
    ];

    /**
     * Verbs that change the world, as opposed to reading it. They need a
     * heavier permission and they are the ones the audit log exists for.
     */
    public const MUTATING = [
        'server.start',
        'server.stop',
        'server.restart',
        'console.send',
        'backup.create',
        'config.set',
        'provision.install',
    ];

    /**
     * Verbs that can destroy data, and need `garrison.manage`.
     *
     * 🚨 Separated from MUTATING deliberately. Restarting a server inconveniences
     * people for a minute; restoring the wrong backup or deleting the right one
     * loses work that cannot be recovered. Somebody trusted to keep a server
     * running is not automatically somebody trusted to overwrite its world, and
     * folding the two together is a decision an operator could never undo
     * through configuration.
     */
    public const DESTRUCTIVE = [
        'backup.restore',
        'backup.delete',
    ];

    /**
     * The one source allowed to queue `player.verify` — the identity Linker in
     * garrison-pro. See assertPermitted for why nobody else may.
     */
    public const SOURCE_IDENTITY = 'identity';

    /**
     * The most scrollback one `console.tail` may ask for. The same ceiling the
     * console page reads with, so the generic endpoint is never a way round it.
     */
    public const TAIL_HISTORY_MAX = 500;

    /** How long finished commands stay in the audit log. */
    public const AUDIT_DAYS = 90;

    public function __construct(
        protected TranslatorInterface $translator,
        protected Entitled $entitled
    ) {
    }

    /**
     * Queue one command on behalf of a person, or throw.
     */
    public function queue(User $actor, Server $server, string $verb, array $params = [], string $source = 'user'): Command
    {
        /*
         * 🚨 Visibility FIRST. A server the actor cannot see answers 404, the
         * same as one that does not exist, before any other answer (even "this
         * needs Pro") can confirm that it is there.
         */
        if (! $actor->can('view', $server)) {
            throw new ModelNotFoundException();
        }

        $this->assertQueueable($server, $verb);
        $this->assertPermitted($actor, $server, $verb, $source);

        return $this->store($server, $verb, $this->constrain($verb, $params), $source, $actor->id);
    }

    /**
     * Queue one command on Garrison's own behalf (the health ladder, a
     * schedule): no person asked, so no person is recorded and no person's
     * permissions apply. The audit log shows `actor_id` null and the source.
     */
    public function queueAsSystem(Server $server, string $verb, array $params, string $source): Command
    {
        $this->assertQueueable($server, $verb);

        return $this->store($server, $verb, $this->constrain($verb, $params), $source, null);
    }

    /**
     * 🚨 A verb this forum does not queue, a verb this edition does not have,
     * and a server this edition does not cover are three different answers:
     * a typo, an upgrade, and the free tier's server cap. The cap is checked
     * here, before any permission, because an administrator on the free tier
     * holds every permission and would otherwise skip it.
     */
    protected function assertQueueable(Server $server, string $verb): void
    {
        $reason = match (true) {
            ! in_array($verb, self::QUEUEABLE, true) => 'unknown_verb',
            ! in_array($verb, Edition::verbs(), true) => 'needs_pro',
            ! $this->entitled->allowsServer((int) $server->id) => 'needs_pro',
            default => null,
        };

        if ($reason !== null) {
            throw new ValidationException([
                'verb' => $this->translator->trans('ernestdefoe-garrison.api.errors.'.$reason),
            ]);
        }
    }

    protected function store(Server $server, string $verb, array $params, string $source, ?int $actorId): Command
    {
        $command = new Command();
        $command->agent_id = $server->agent_id;
        $command->server_ref = $server->ref;
        $command->verb = $verb;
        $command->params = $params === [] ? null : json_encode($params);
        $command->status = 'queued';
        $command->actor_id = $actorId;
        $command->source = $source;
        $command->created_at = Carbon::now();
        $command->save();

        return $command;
    }

    /**
     * The abilities (ServerPolicy) a verb needs, all of them.
     *
     * - Destroying data and provisioning need `manage`: there is deliberately
     *   no lesser permission for restoring a world or installing a server.
     * - Reading the console is console access, not viewing: console.tail
     *   returns the same chat, IPs and admin commands as the console page.
     * - Sending a console line needs both control and console; a moderator
     *   trusted to restart is not automatically trusted to op somebody.
     * - Configuration has its own gate, for reading as well as writing.
     *
     * @return array<int, string>
     */
    public static function abilitiesFor(string $verb): array
    {
        if (in_array($verb, self::DESTRUCTIVE, true) || str_starts_with($verb, 'provision.')) {
            return ['manage'];
        }

        $base = in_array($verb, self::MUTATING, true) ? 'control' : 'viewDetail';

        return match (true) {
            str_starts_with($verb, 'console.') => [$base, 'console'],
            str_starts_with($verb, 'config.') => [$base, 'config'],
            default => [$base],
        };
    }

    /**
     * 🚨 Written as one method, called from one place, so there is no surface
     * that can queue a command without passing through it. A server the actor
     * can see but may not act on answers 403.
     */
    protected function assertPermitted(User $actor, Server $server, string $verb, string $source = 'user'): void
    {
        /*
         * 🚨 player.verify is the ONE verb ordinary members may queue, and only
         * through garrison-pro's identity Linker, which generates the code
         * itself. The generic endpoint passes whatever params the browser
         * sent, so through it a member could aim a server-attributed message
         * of their own wording at any online player. It is safe through the
         * Linker because the agent renders the whisper from the OPERATOR's
         * template and refuses a player it cannot see in the game.
         */
        if ($verb === 'player.verify') {
            if ($source !== self::SOURCE_IDENTITY) {
                throw new PermissionDeniedException();
            }

            $actor->assertRegistered();

            return;
        }

        foreach (self::abilitiesFor($verb) as $ability) {
            $actor->assertCan($ability, $server);
        }
    }

    /**
     * Bound what a permitted verb may ask for.
     *
     * 🚨 console.tail is answered once and never FOLLOWS from here. A follow
     * opens a `journalctl -f` / `docker logs -f` on the game host that nothing
     * on the forum ever closes, so every click would leave another process
     * running for ever. The console page does not need it — the agent already
     * ships console lines with every poll — and history is capped at the same
     * ceiling the console page reads with.
     */
    protected function constrain(string $verb, array $params): array
    {
        if ($verb !== 'console.tail') {
            return $params;
        }

        if (! empty($params['follow'])) {
            throw new ValidationException([
                'verb' => $this->translator->trans('ernestdefoe-garrison.api.errors.no_follow'),
            ]);
        }

        $history = (int) ($params['history'] ?? 200);

        return ['history' => max(1, min(self::TAIL_HISTORY_MAX, $history))];
    }

    /**
     * Commands that were delivered but never answered.
     *
     * An agent that takes a command and then dies leaves a row that would
     * otherwise say "delivered" for ever, which reads as "in progress" on a
     * dashboard and makes an operator wait for something that will never
     * happen. Called from the scheduler.
     */
    public function expireStale(int $olderThanSeconds = 300): int
    {
        return Command::query()
            ->where('status', 'delivered')
            ->where('delivered_at', '<', Carbon::now()->subSeconds($olderThanSeconds))
            ->update([
                'status' => 'expired',
                'error_code' => 'timeout',
                'completed_at' => Carbon::now(),
            ]);
    }

    /**
     * Forget finished commands older than the audit window. The table is the
     * command queue AND the audit log, so it grows with every click and every
     * scheduled restart; a quarter of history answers "who restarted my
     * server" without keeping every row for ever.
     */
    public function pruneFinished(int $keepDays = self::AUDIT_DAYS): int
    {
        return Command::query()
            ->whereIn('status', ['done', 'failed', 'expired'])
            ->where('created_at', '<', Carbon::now()->subDays($keepDays))
            ->delete();
    }
}
