<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\Http\RequestUtil;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Attachments\FileBody;
use Local\Ext\Common\ApiError;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class Download implements RequestHandlerInterface
{
    public function __construct(private Editions $editions, private ChapterFiles $chapters, private IssuePublication $issues) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $route = $request->getAttribute('routeParameters');
        if (!isset($route['edition'])) $actor->assertRegistered();
        $actor->assertCan('viewForum');
        try {
            [$title, $stream] = match (true) {
                isset($route['proof']) => $this->issues->open($actor, (int) $route['manuscript'], $route['proof']),
                isset($route['chapter']) => $this->chapters->open($actor, $route['edition'], $route['chapter']),
                default => $this->editions->open($actor, $route['edition']),
            };
            $disposition = ($request->getQueryParams()['inline'] ?? '') === '1' ? 'inline' : 'attachment';
            return new Response(new FileBody($stream), 200, ['Content-Type' => 'application/pdf',
                'Content-Length' => (string) fstat($stream)['size'], 'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff', 'Content-Disposition' => $disposition."; filename=\"export.pdf\"; filename*=UTF-8''".rawurlencode($title.'.pdf')]);
        } catch (ApiError $e) {
            return new JsonResponse(['errors' => [['code' => $e->reason]]], $e->status, ['Cache-Control' => 'private, no-store']);
        }
    }
}
