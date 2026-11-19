<?php

namespace ErnestDefoe\Garrison\Api\Controller;

use ErnestDefoe\Garrison\Model\ConsoleLine;
use ErnestDefoe\Garrison\Model\Server;
use Flarum\Http\RequestUtil;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Reads a server's console.
 *
 * 🚨 Behind `garrison.console`, NOT `garrison.view`.
 *
 * A game console is not a status display. It carries chat, player names and
 * IPs, admin commands, mod errors with file paths, and whatever a plugin
 * decided to print. Showing it to everyone who can see that a server exists
 * would leak far more than the person granting "can view servers" intended.
 */
class ConsoleController implements RequestHandlerInterface
{
    public const MAX_LINES = 500;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $params = $request->getQueryParams();

        /** @var Server $server */
        $server = Server::query()->entitled()->findOrFail((int) ($params['id'] ?? 0));

        // A server the actor cannot see is "not found", not "forbidden".
        if (! $actor->can('view', $server)) {
            throw new ModelNotFoundException();
        }

        $actor->assertCan('console', $server);

        return new JsonResponse([
            'lines' => $this->lines($server, (int) ($params['since'] ?? 0), (int) ($params['limit'] ?? 200))
                ->map(fn (ConsoleLine $line) => [
                    'id' => $line->id,
                    'at' => $line->at->toIso8601String(),
                    'text' => $line->text,
                    'stderr' => $line->stderr,
                ])->all(),
            'canSend' => $actor->can('console', $server),
        ]);
    }

    /**
     * 🚨 `since` is an id, not a timestamp: two lines can share a second, and
     * paging by time either repeats them or drops them. The first read (no
     * `since`) wants the MOST RECENT lines, shown oldest first.
     *
     * @return \Illuminate\Support\Collection<int, ConsoleLine>
     */
    protected function lines(Server $server, int $since, int $limit)
    {
        $query = ConsoleLine::query()
            ->where('agent_id', $server->agent_id)
            ->where('server_ref', $server->ref)
            ->limit(min(self::MAX_LINES, max(1, $limit)));

        return $since > 0
            ? $query->where('id', '>', $since)->orderBy('id')->get()->toBase()
            : $query->orderByDesc('id')->get()->reverse()->values()->toBase();
    }
}
