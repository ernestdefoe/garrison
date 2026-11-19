<?php

namespace ErnestDefoe\Garrison\Notification;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use Flarum\Queue\AbstractJob;
use Psr\Log\LoggerInterface;

/**
 * Posts one incident to the operator's webhook, on the queue.
 *
 * 🚨 Queued, so an unreachable Discord never holds up the scheduler tick that
 * is trying to FIX the server. One try with short timeouts: a webhook is a
 * courtesy, and the alert and email already went out through Flarum.
 */
class PostWebhookJob extends AbstractJob
{
    public int $tries = 1;

    /**
     * @param array<string, mixed> $body
     */
    public function __construct(
        public readonly string $url,
        public readonly array $body
    ) {
    }

    public function handle(Client $http, LoggerInterface $log): void
    {
        try {
            $response = $http->request('POST', $this->url, [
                RequestOptions::JSON => $this->body,
                RequestOptions::TIMEOUT => 5,
                RequestOptions::CONNECT_TIMEOUT => 3,
                RequestOptions::ALLOW_REDIRECTS => false,
                RequestOptions::HTTP_ERRORS => false,
                RequestOptions::HEADERS => ['User-Agent' => 'Garrison/1.0'],
            ]);

            if ($response->getStatusCode() >= 300) {
                $log->info('garrison: webhook post was refused', ['status' => $response->getStatusCode()]);
            }
        } catch (GuzzleException $e) {
            // Logged, not thrown: nothing about a failed courtesy post should
            // retry into a Discord rate limit.
            $log->info('garrison: webhook post failed', ['error' => $e->getMessage()]);
        }
    }
}
