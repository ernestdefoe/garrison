<?php

namespace ErnestDefoe\Garrison\Api\Controller;

use ErnestDefoe\Garrison\Game\Artwork;
use ErnestDefoe\Garrison\Model\Server;
use Flarum\Foundation\ValidationException;
use Flarum\Http\RequestUtil;
use Flarum\Locale\TranslatorInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Upload an image for a server, kept on this forum's own disk.
 *
 * 🚨 The type is taken from the FILE, never from the client's Content-Type or
 * the filename: both are attacker-supplied strings, and a real image survives
 * getimagesize where a disguised script does not.
 */
class UploadIconController implements RequestHandlerInterface
{
    public const MAX_BYTES = 512 * 1024;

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

        /** @var UploadedFileInterface|null $file */
        $file = $request->getUploadedFiles()['icon'] ?? null;

        if ($file === null || $file->getError() !== UPLOAD_ERR_OK) {
            $this->refuse('upload_failed');
        }

        if ($file->getSize() > self::MAX_BYTES) {
            $this->refuse('too_large');
        }

        $bytes = $file->getStream()->getContents();
        $extension = Artwork::imageExtension($bytes) ?? $this->refuse('not_an_image');

        return new JsonResponse(['iconUrl' => $this->artwork->keep($server, $bytes, $extension)]);
    }

    protected function refuse(string $reason): never
    {
        throw new ValidationException([
            'icon' => $this->translator->trans('ernestdefoe-garrison.api.errors.'.$reason),
        ]);
    }
}
