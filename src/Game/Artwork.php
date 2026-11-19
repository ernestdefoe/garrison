<?php

namespace ErnestDefoe\Garrison\Game;

use Carbon\Carbon;
use ErnestDefoe\Garrison\Model\Server;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\RequestOptions;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Queue\Queue;
use Psr\Log\LoggerInterface;

/**
 * Gets a server its game's real logo, and keeps a copy.
 *
 * 🚨 This runs AUTOMATICALLY, because every other game panel shows the logo
 * and an operator should not have to go and find a button to get the normal
 * thing. A server that reports a known game gets its artwork queued on the
 * next scheduler tick without anybody asking.
 *
 * 🚨 Every download runs in a QUEUED job (FetchArtworkJob), never in a web
 * request or inline in the scheduler tick: a slow third-party host must not
 * hold a PHP worker, or delay the tick that is trying to fix a server.
 *
 * 🚨 Downloaded and STORED, never hotlinked. A hotlinked image is somebody
 * else's server deciding when your forum breaks — and when it does, months
 * later, nobody connects a missing picture to a URL they have not looked at
 * since.
 *
 * 🚨 And Garrison ships none of these files. Bundling a game's trade mark
 * inside a commercial extension puts the risk on the listing and on every
 * forum that installs it; a forum fetching artwork for its own page is the
 * ordinary thing, and it is the operator's site doing it.
 */
class Artwork
{
    /**
     * Give up after this many failed attempts at one game's artwork.
     *
     * 🚨 Bounded, because this is a scheduled job hitting a third party. A
     * game whose artwork 404s must not become a request every minute for ever
     * — that is how an extension gets a forum's IP rate-limited by somebody
     * else, for a decoration.
     */
    public const MAX_ATTEMPTS = 3;

    /**
     * At most this many fetches queued per scheduler tick, so a forum that
     * just paired a host with forty servers does not fire forty downloads at
     * once.
     */
    public const PER_TICK = 3;

    /** How long a queued fetch blocks another for the same server. */
    protected const PENDING_SECONDS = 600;

    /** The largest image kept. Read no further than this. */
    protected const MAX_BYTES = 2 * 1024 * 1024;

    public function __construct(
        protected Factory $filesystem,
        // A client of our own, never a container-wide ClientInterface
        // binding, which would change it for every extension.
        protected Client $http,
        protected Queue $queue,
        protected Repository $cache,
        protected LoggerInterface $log
    ) {
    }

    /**
     * Queue artwork for servers that should have some and do not.
     *
     * @return int how many fetches were queued
     */
    public function backfill(): int
    {
        $queued = 0;

        $servers = Server::query()
            ->whereNull('icon_url')
            ->whereNotNull('game')
            ->where('icon_attempts', '<', self::MAX_ATTEMPTS)
            ->orderBy('id')
            ->limit(self::PER_TICK * 4)
            ->get();

        foreach ($servers as $server) {
            if ($queued >= self::PER_TICK) {
                break;
            }

            if ($this->queueFetch($server)) {
                $queued++;
            }
        }

        return $queued;
    }

    /**
     * Queue a fetch for one server: the catalogue's artwork, or $url when the
     * operator gave one (already vetted by the caller with RemoteImage).
     *
     * 🚨 One pending fetch per server. Without the marker, a queue with a
     * backlog would collect a duplicate every scheduler minute.
     *
     * @return bool false when one is already pending
     */
    public function queueFetch(Server $server, ?string $url = null): bool
    {
        if (! $this->cache->add($this->pendingKey($server->id), 1, self::PENDING_SECONDS)) {
            return false;
        }

        $this->queue->push(new FetchArtworkJob($server->id, $url));

        return true;
    }

    /** Called by the job when it finishes, so the next fetch can be queued. */
    public function release(int $serverId): void
    {
        $this->cache->forget($this->pendingKey($serverId));
    }

    protected function pendingKey(int $serverId): string
    {
        return 'garrison.artwork.pending.'.$serverId;
    }

    /**
     * Fetch one server's artwork. Returns the stored URL, or null.
     */
    public function fetch(Server $server): ?string
    {
        $candidates = Catalog::artworkCandidates($server->game);

        if ($candidates === []) {
            // Nothing to try is not a failure to retry — record it as spent so
            // the backfill stops considering this server every minute.
            $server->icon_attempts = self::MAX_ATTEMPTS;
            $server->save();

            return null;
        }

        foreach ($candidates as $url) {
            $bytes = $this->download($url);

            if ($bytes !== null) {
                $stored = $this->keep($server, $bytes[0], $bytes[1]);
                $server->icon_attempts = 0;
                $server->save();

                return $stored;
            }
        }

        $server->icon_attempts = (int) $server->icon_attempts + 1;
        $server->save();

        return null;
    }

    /**
     * Fetch from a URL the operator supplied.
     *
     * 🚨 Guarded by RemoteImage again here, in the job, even though the
     * request that queued it checked too: DNS can change in between. And the
     * connection is PINNED to the address that was vetted, so a name that
     * resolves somewhere public for the check and to 127.0.0.1 for the fetch
     * (DNS rebinding) still cannot reach inside the network.
     *
     * @return string|null the stored URL, or null
     */
    public function fetchFrom(Server $server, string $url): ?string
    {
        $address = null;

        if (RemoteImage::reject($url, $address) !== null) {
            return null;
        }

        $bytes = $this->download($url, $address);

        if ($bytes === null) {
            return null;
        }

        $stored = $this->keep($server, $bytes[0], $bytes[1]);
        $server->icon_attempts = 0;
        $server->save();

        return $stored;
    }

    /**
     * @return array{0: string, 1: string}|null [bytes, extension]
     */
    protected function download(string $url, ?string $pinnedAddress = null): ?array
    {
        $options = $this->requestOptions($url, $pinnedAddress);

        try {
            $response = $this->http->request('GET', $url, $options);

            if ($response->getStatusCode() !== 200) {
                return null;
            }

            $bytes = Utils::copyToString($response->getBody(), self::MAX_BYTES);
        } catch (GuzzleException|\RuntimeException $e) {
            $this->log->info('garrison: artwork fetch failed', ['url' => $url, 'error' => $e->getMessage()]);

            return null;
        }

        if (strlen($bytes) < 100) {
            return null;
        }

        $extension = self::imageExtension($bytes);

        return $extension === null ? null : [$bytes, $extension];
    }

    /**
     * @return array<string, mixed>
     */
    protected function requestOptions(string $url, ?string $pinnedAddress): array
    {
        $options = [
            RequestOptions::TIMEOUT => 10,
            RequestOptions::CONNECT_TIMEOUT => 5,
            // 🚨 No redirects. A redirect lands somewhere other than the
            // origin that was vetted, and following one turns a known
            // source into an arbitrary one.
            RequestOptions::ALLOW_REDIRECTS => false,
            RequestOptions::HTTP_ERRORS => false,
            RequestOptions::HEADERS => ['User-Agent' => 'Garrison/1.0 (Flarum extension)'],

            // 🚨 Bounded download. An unbounded fetch from a host that is not
            // ours is one oversized response away from filling the worker's
            // memory or disk. Aborted as soon as it passes the cap, whatever
            // Content-Length claimed. (Not `stream => true`: Guzzle then
            // switches to its stream handler, which ignores the pin below.)
            RequestOptions::PROGRESS => function ($total, $downloaded): void {
                if ($total > self::MAX_BYTES || $downloaded > self::MAX_BYTES) {
                    throw new \RuntimeException('garrison: image larger than '.self::MAX_BYTES.' bytes');
                }
            },
        ];

        if ($pinnedAddress !== null) {
            $parts = parse_url($url);
            $port = $parts['port'] ?? (strtolower($parts['scheme'] ?? '') === 'https' ? 443 : 80);
            $ip = str_contains($pinnedAddress, ':') ? '['.$pinnedAddress.']' : $pinnedAddress;
            // A fresh connection: a reused one would skip the pinned address.
            $options['curl'] = [
                CURLOPT_RESOLVE => [$parts['host'].':'.$port.':'.$ip],
                CURLOPT_FRESH_CONNECT => true,
                CURLOPT_FORBID_REUSE => true,
            ];
        }

        return $options;
    }

    /**
     * 🚨 What kind of image these bytes are, from the BYTES: not a URL's
     * extension, a filename, or a header somebody else chose to send. Null for
     * anything that is not PNG, JPEG, GIF or WebP.
     */
    public static function imageExtension(string $bytes): ?string
    {
        // Too short to hold any image header (getimagesize warns on these).
        $info = strlen($bytes) < 16 ? false : getimagesizefromstring($bytes);

        return match ($info === false ? null : $info[2]) {
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_GIF => 'gif',
            IMAGETYPE_WEBP => 'webp',
            default => null,
        };
    }

    /**
     * Write the image, point the server at it, and remove the previous one.
     */
    public function keep(Server $server, string $bytes, string $extension): string
    {
        $disk = $this->filesystem->disk('flarum-assets');
        $path = 'garrison/'.$server->id.'-'.substr(bin2hex(random_bytes(8)), 0, 12).'.'.$extension;

        // The old icon goes only AFTER the new one is safely written, so a
        // failure never leaves a server with no image at all.
        $previous = $server->icon_url;

        $disk->put($path, $bytes);
        $server->icon_url = $disk->url($path);
        $server->updated_at = Carbon::now();
        $server->save();

        $this->discard($previous);

        return $server->icon_url;
    }

    /**
     * Delete an image Garrison stored, by its URL. Only ever a file under
     * garrison/ on the assets disk: the name is reduced to its basename, so a
     * URL can never point the delete anywhere else.
     */
    public function discard(?string $iconUrl): void
    {
        $name = basename((string) parse_url((string) $iconUrl, PHP_URL_PATH));

        if ($name === '' || $name === '.' || $name === '..') {
            return;
        }

        $disk = $this->filesystem->disk('flarum-assets');

        if ($disk->exists('garrison/'.$name)) {
            $disk->delete('garrison/'.$name);
        }
    }
}
