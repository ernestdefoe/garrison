<?php

namespace ErnestDefoe\Garrison\Api\Controller;

use ErnestDefoe\Garrison\Agent\Dispatcher;
use ErnestDefoe\Garrison\Model\Server;
use Flarum\Http\RequestUtil;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Queue one command against one server.
 *
 * 🚨 The only HTTP endpoint that queues a command, and like every other caller
 * (the health ladder, garrison-pro's schedules and identity links) it goes
 * through Dispatcher, which holds the one permission check.
 */
class QueueCommandController implements RequestHandlerInterface
{
    public function __construct(
        protected Dispatcher $dispatcher
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertRegistered();

        $id = (int) ($request->getQueryParams()['id'] ?? 0);
        $body = (array) ($request->getParsedBody() ?? []);

        /*
         * A missing server and one the actor cannot see both answer 404 (the
         * Dispatcher checks visibility first), so this endpoint cannot be used
         * to discover private servers.
         */
        /** @var Server $server */
        $server = Server::query()->findOrFail($id);

        $command = $this->dispatcher->queue(
            $actor,
            $server,
            (string) ($body['verb'] ?? ''),
            is_array($body['params'] ?? null) ? $body['params'] : []
        );

        // 202, not 200. The command is queued, not done — the agent has up to
        // a poll window to pick it up, and telling the UI "accepted" lets it
        // show that honestly instead of pretending the server already
        // restarted.
        return new JsonResponse([
            'data' => ['id' => $command->id, 'status' => $command->status],
        ], 202);
    }
}
