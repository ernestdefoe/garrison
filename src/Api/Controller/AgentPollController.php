<?php

namespace ErnestDefoe\Garrison\Api\Controller;

use ErnestDefoe\Garrison\Agent\Gateway;
use ErnestDefoe\Garrison\Agent\TokenGuard;
use ErnestDefoe\Garrison\Model\Command;
use ErnestDefoe\Garrison\Model\GarrisonAgent;
use ErnestDefoe\Garrison\Support\AgentInput;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The endpoint an agent long-polls.
 *
 * 🚨 Deliberately NOT a Flarum API resource and not behind Flarum's session
 * middleware. An agent is not a user: it has no session, no CSRF token and no
 * cookie, and routing it through the machinery built for browsers would mean
 * either weakening that machinery or teaching the agent to pretend. It
 * authenticates with a bearer token, on its own route, and that is all.
 */
class AgentPollController implements RequestHandlerInterface
{
    public function __construct(
        protected TokenGuard $guard,
        protected Gateway $gateway
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $agent = $this->guard->authenticate($request);

        if ($agent === null) {
            // 🚨 No detail: "unknown agent" and "wrong secret" must look the
            // same, or the response says which agent ids exist.
            return new JsonResponse(['error' => 'unauthorised'], 401);
        }

        $this->ingest($agent, (array) ($request->getParsedBody() ?? []));

        // Only now hold the connection, so a restart is recorded even if a
        // proxy cuts the poll window short.
        $commands = $this->gateway->awaitCommands($agent);

        return new JsonResponse([
            'commands' => array_map(static fn (Command $c) => [
                'id' => $c->id,
                'verb' => $c->verb,
                'server' => $c->server_ref,
                // 🚨 (object): PHP encodes an empty array as `[]`, and the
                // agent unmarshals params into a struct, which fails on a JSON
                // array. Every parameterless command came back bad_request.
                'params' => (object) $c->paramsArray(),
            ], $commands),
            'pollSeconds' => Gateway::POLL_SECONDS,
        ]);
    }

    /**
     * The poll carries the agent's own report, so one round trip is liveness,
     * status, console output, events and command results together.
     *
     * `events` is how an install running long after its command was answered
     * says "downloading", "failed: …" or "installed". Until 1.2.2 nothing read
     * it, so a failed install looked exactly like a successful one.
     *
     * @param array<string, mixed> $body
     */
    protected function ingest(GarrisonAgent $agent, array $body): void
    {
        $this->gateway->touch($agent, (array) ($body['info'] ?? []));

        foreach ((array) ($body['servers'] ?? []) as $report) {
            if (is_array($report)) {
                $this->gateway->recordStatus($agent, $report);
            }
        }

        $this->gateway->recordConsole($agent, (array) ($body['console'] ?? []));
        $this->gateway->recordEvents($agent, (array) ($body['events'] ?? []));

        foreach ((array) ($body['results'] ?? []) as $result) {
            if (is_array($result) && isset($result['id'])) {
                $this->gateway->recordResult(
                    $agent,
                    (int) $result['id'],
                    (bool) ($result['ok'] ?? false),
                    is_array($result['data'] ?? null) ? $result['data'] : null,
                    AgentInput::clip($result['errorCode'] ?? null, 64),
                    AgentInput::clip($result['errorMessage'] ?? null, 4000)
                );
            }
        }
    }
}
