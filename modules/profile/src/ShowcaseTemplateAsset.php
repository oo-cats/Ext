<?php

declare(strict_types=1);

namespace Local\Ext\Profile;

use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\Response\TextResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class ShowcaseTemplateAsset implements RequestHandlerInterface
{
    public function __construct(private ShowcaseTemplates $templates) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $hash = $request->getAttribute('routeParameters', [])['hash'] ?? '';
        if (!preg_match('/^[0-9a-f]{64}$/D', $hash)) {
            return new EmptyResponse(404, ['Cache-Control' => 'no-store']);
        }
        $asset = $this->templates->asset($hash);
        $etag = '"'.$hash.'"';
        $headers = [
            'Content-Type' => 'text/javascript; charset=utf-8',
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'ETag' => $etag,
            'X-Content-Type-Options' => 'nosniff',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ];
        if (in_array($etag, array_map('trim', explode(',', $request->getHeaderLine('If-None-Match'))), true)) {
            return $asset->exists() ? new EmptyResponse(304, $headers) : new EmptyResponse(404, ['Cache-Control' => 'no-store']);
        }
        $source = $asset->value('source');

        return $source === null ? new EmptyResponse(404, ['Cache-Control' => 'no-store']) : new TextResponse($source, 200, $headers);
    }
}
