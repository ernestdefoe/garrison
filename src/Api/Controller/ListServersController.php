<?php

namespace ErnestDefoe\Garrison\Api\Controller;

use ErnestDefoe\Garrison\Access\ServerPolicy;
use ErnestDefoe\Garrison\Api\ServerListRow;
use ErnestDefoe\Garrison\Model\Identity;
use ErnestDefoe\Garrison\Model\Server;
use Flarum\Http\RequestUtil;
use Flarum\User\User;
use Illuminate\Contracts\Cache\Repository;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The one endpoint every surface reads: the status page, the sidebar widget,
 * a Bespoke or FoF widget. One request and a fixed number of queries for the
 * whole page, whatever is on it, shaped per actor (see ServerListRow).
 *
 * 🚨 Not a JSON:API index, on purpose: what a row contains depends on who is
 * reading it (join details for the chosen group, probe detail for staff), and
 * every widget host on the page shares this one payload.
 */
class ListServersController implements RequestHandlerInterface
{
    /**
     * 🚨 Every visitor on the discussion list polls this while the sidebar
     * widget shows, guests included. A guest's payload is the same for every
     * guest, so it is built once per window and the browser may reuse it.
     */
    public const GUEST_CACHE_SECONDS = 10;

    public function __construct(
        protected Repository $cache
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);

        if ($actor->isGuest()) {
            $data = $this->cache->remember('garrison.servers.guest', self::GUEST_CACHE_SECONDS, fn () => $this->rows($actor));

            return new JsonResponse(['data' => $data], 200, ['Cache-Control' => 'public, max-age='.self::GUEST_CACHE_SECONDS]);
        }

        return new JsonResponse(['data' => $this->rows($actor)], 200, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * 🚨 `is_public` alone decides whether a server can be seen to exist;
     * `garrison.view` adds the ones that are not. Filtered in the QUERY, so a
     * private server is never in the payload for a template bug to leak.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function rows(User $actor): array
    {
        $query = Server::query()->entitled()->with('agent')->orderBy('name');

        if (! ServerPolicy::allows($actor, 'viewDetail')) {
            $query->where('is_public', true);
        }

        // One query for the actor's identities, not one per server.
        $identities = $actor->isGuest()
            ? collect()
            : Identity::query()->where('user_id', $actor->id)->get()->keyBy('server_id');

        return $query->get()
            ->map(fn (Server $server) => ServerListRow::for($server, $actor, $identities->get($server->id)))
            ->values()
            ->all();
    }
}
