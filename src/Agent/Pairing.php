<?php

namespace ErnestDefoe\Garrison\Agent;

use Carbon\Carbon;
use ErnestDefoe\Garrison\Edition;
use ErnestDefoe\Garrison\Game\Artwork;
use ErnestDefoe\Garrison\Model\GarrisonAgent;
use ErnestDefoe\Garrison\Model\Server;
use Flarum\Foundation\ValidationException;
use Flarum\Locale\TranslatorInterface;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\ConnectionInterface;

/**
 * Pairing and unpairing hosts: the one place either happens, for the admin
 * panel and the `garrison:pair` command alike.
 *
 * 🚨 One door, so the free edition's host cap cannot be enforced on one and
 * missed on the other. The cap is the revenue boundary, and a limit only the
 * CLI checked would be "the panel does not offer it" in practice.
 */
class Pairing
{
    public function __construct(
        protected ConnectionInterface $db,
        protected TranslatorInterface $translator,
        protected Repository $cache,
        protected Artwork $artwork
    ) {
    }

    /**
     * Create the agent and mint its token.
     *
     * 🚨 The plaintext token is returned EXACTLY ONCE, here, and stored
     * nowhere; only its hash is kept.
     *
     * @return array{0: GarrisonAgent, 1: string} the agent and its plaintext token
     *
     * @throws ValidationException when the name is empty or the host cap is reached
     */
    public function pair(string $name): array
    {
        $name = trim($name);

        if ($name === '') {
            throw new ValidationException([
                'name' => $this->translator->trans('ernestdefoe-garrison.api.errors.name_required'),
            ]);
        }

        /*
         * 🚨 The cap is counted and the host created under one lock, or two
         * pairings at the same moment could both see room for one more. `get()`,
         * never `block()`: the other pairing finishes in milliseconds, and this
         * request says "try again" rather than holding a worker to wait.
         */
        $store = $this->cache->getStore();
        $create = fn () => $this->create($name);

        $paired = $store instanceof LockProvider
            ? $store->lock('garrison.pairing', 10)->get($create)
            : $create();

        if ($paired === false) {
            throw new ValidationException([
                'name' => $this->translator->trans('ernestdefoe-garrison.api.errors.busy'),
            ]);
        }

        return $paired;
    }

    /**
     * @return array{0: GarrisonAgent, 1: string}
     */
    protected function create(string $name): array
    {
        $max = Edition::maxHosts();

        if ($max !== null && GarrisonAgent::query()->count() >= $max) {
            throw new ValidationException([
                'name' => $this->translator->trans('ernestdefoe-garrison.api.errors.host_limit', ['max' => $max]),
            ]);
        }

        return $this->db->transaction(function () use ($name) {
            $agent = new GarrisonAgent();
            $agent->name = mb_substr($name, 0, 255);
            $agent->token_hash = '';
            $agent->created_at = Carbon::now();
            $agent->save();

            // The token embeds the row id, so it cannot be minted until the row
            // exists. Saving twice is the honest cost; guessing the next id
            // would race anybody else pairing at the same moment.
            [$plaintext, $hash] = TokenGuard::mint($agent->id);
            $agent->token_hash = $hash;
            $agent->save();

            return [$agent, $plaintext];
        });
    }

    /**
     * 🚨 Unpairing removes everything that belonged to the host, in one
     * transaction: its servers and their incidents, schedules, linked
     * identities and play sessions, and its commands and console lines.
     * Leaving them would show an operator servers that can never update again
     * and that no button can affect. Their stored images go too, after the
     * rows. The foreign keys cascade the same way; the deletes here make it
     * explicit, and complete on any database.
     */
    public function unpair(GarrisonAgent $agent): void
    {
        $icons = Server::query()->where('agent_id', $agent->id)->whereNotNull('icon_url')->pluck('icon_url')->all();

        $this->db->transaction(function () use ($agent) {
            $serverIds = Server::query()->where('agent_id', $agent->id)->pluck('id')->all();

            foreach (['garrison_incidents', 'garrison_schedules', 'garrison_identities', 'garrison_sessions'] as $table) {
                $this->db->table($table)->whereIn('server_id', $serverIds)->delete();
            }

            foreach (['garrison_commands', 'garrison_console'] as $table) {
                $this->db->table($table)->where('agent_id', $agent->id)->delete();
            }

            Server::query()->where('agent_id', $agent->id)->delete();
            $agent->delete();
        });

        // Their stored images too, once the rows are gone.
        foreach ($icons as $icon) {
            $this->artwork->discard($icon);
        }
    }
}
