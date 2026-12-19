<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\Http\RequestUtil;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Attachments\FileBody;
use Local\Ext\Attachments\PublicationImages;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class CoverImage implements RequestHandlerInterface
{
    public function __construct(private CoverSources $covers, private Editions $editions, private PublicationImages $images) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertCan('viewForum');
        $route = $request->getAttribute('routeParameters');
        $query = $request->getQueryParams();
        $thumb = ($query['thumb'] ?? null) === '1';
        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        try {
            if (isset($route['edition'])) {
                $edition = $this->editions->load($actor, $route['edition']);
                $cover = Input::decode($edition->access_scope)['cover'] ?? throw new ApiError('cover_unavailable', 404);
                [$file, $stream] = $this->images->open('document.export', $edition->id, $cover['id'], $thumb);
            } else {
                $catalogue = isset($query['catalogueId']) ? (int) Input::id($query['catalogueId'], 'catalogueId') : null;
                [$file, $stream] = $this->covers->open($actor, $route['asset'], $catalogue, $thumb);
            }
            return new Response(new FileBody($stream), 200, $headers + ['Content-Type' => $file->mime,
                'Content-Length' => (string) $file->bytes]);
        } catch (ApiError $error) {
            return new JsonResponse(['errors' => [['code' => $error->reason]]], $error->status, $headers);
        }
    }
}
