<?php

namespace ErnestDefoe\Garrison\Api\Controller;

use ErnestDefoe\Garrison\Game\Artwork;
use ErnestDefoe\Garrison\Game\Catalog;
use ErnestDefoe\Garrison\Game\RemoteImage;
use ErnestDefoe\Garrison\Model\Server;
use Flarum\Foundation\ValidationException;
use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Fetch a server's logo: the game's own (from the catalogue), or from an
 * address the operator pasted (every game the catalogue lacks, Minecraft
 * included). Downloaded and kept, never hotlinked.
 *
 * 🚨 QUEUED, answered 202. The download is somebody else's server and can take
 * seconds; it must not hold this PHP worker. A pasted address is vetted here
 * first, so a bad one is refused at once with a reason, and again by the job.
 */
class FetchIconController implements RequestHandlerInterface
{
    public function __construct(
        protected Artwork $artwork,
        protected TranslatorInterface $translator
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);

        /** @var Server $server */
        $server = Server::query()->findOrFail((int) ($request->getQueryParams()['id'] ?? 0));
        $actor->assertCan('manage', $server);

        $given = trim((string) (((array) $request->getParsedBody())['url'] ?? ''));
        $reason = $given !== ''
            ? RemoteImage::reject($given)
            : (Catalog::artworkCandidates($server->game) === [] ? 'fetch_failed' : null);

        if ($reason !== null) {
            throw new ValidationException([
                'icon' => $this->translator->trans('ernestdefoe-garrison.api.errors.'.$reason),
            ]);
        }

        // A manual fetch clears the attempt count: the operator is explicitly
        // asking, and refusing because an automatic attempt failed yesterday
        // would be a button that does nothing.
        $server->icon_attempts = 0;
        $server->save();

        $this->artwork->queueFetch($server, $given !== '' ? $given : null);

        return new JsonResponse(['queued' => true], 202);
    }
}
