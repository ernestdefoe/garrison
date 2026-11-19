<?php

namespace ErnestDefoe\Garrison\Game;

use ErnestDefoe\Garrison\Model\Server;
use Flarum\Queue\AbstractJob;

/**
 * Downloads one server's logo off the request path.
 *
 * Only ids and the URL are serialised; Artwork comes from the container when
 * the job runs (a queued job is serialised between push and run, and a live
 * service inside a Redis payload is a stale one).
 */
class FetchArtworkJob extends AbstractJob
{
    /** One try: Artwork counts failures itself and gives up after MAX_ATTEMPTS. */
    public int $tries = 1;

    public function __construct(
        public readonly int $serverId,
        public readonly ?string $url = null
    ) {
    }

    public function handle(Artwork $artwork): void
    {
        try {
            $server = Server::query()->find($this->serverId);

            if ($server === null) {
                return;
            }

            $this->url === null
                ? $artwork->fetch($server)
                : $artwork->fetchFrom($server, $this->url);
        } finally {
            $artwork->release($this->serverId);
        }
    }
}
