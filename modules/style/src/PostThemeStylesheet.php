<?php

declare(strict_types=1);

namespace Local\Ext\Style;

use Flarum\Http\RequestUtil;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Response\EmptyResponse;
use Laminas\Diactoros\Response\TextResponse;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Posts\PostThemeTarget;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class PostThemeStylesheet implements RequestHandlerInterface
{
    public function __construct(private ConnectionInterface $db) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        RequestUtil::getActor($request)->assertCan('viewForum');
        $id = $request->getAttribute('routeParameters', [])['id'] ?? '';
        if ((string) (int) $id !== $id) {
            return new EmptyResponse(404, ['Cache-Control' => 'private, no-store']);
        }
        $variant = $request->getQueryParams()['variant'] ?? null;
        if ($variant !== null) {
            try {
                $variant = Input::typeKey($variant, 'variant');
            } catch (ApiError) {
                return new EmptyResponse(404, ['Cache-Control' => 'private, no-store']);
            }
        }
        $version = $this->db->table('ext_style_versions')->where([
            'id' => $id, 'target_key' => PostThemeTarget::KEY, 'enabled' => true,
        ])->whereIn('target_version', PostThemeTarget::SUPPORTED_VERSIONS);
        // A published version has immutable CSS. Revalidation only needs its current availability.
        $etag = '"post-theme-'.$id.($variant === null ? '' : ':'.$variant).'"';
        $headers = [
            'Content-Type' => 'text/css; charset=utf-8',
            'Cache-Control' => 'private, no-cache',
            'ETag' => $etag,
            'X-Content-Type-Options' => 'nosniff',
        ];
        if (in_array($etag, array_map('trim', explode(',', $request->getHeaderLine('If-None-Match'))), true)) {
            if ($variant !== null) {
                $version->whereRaw("JSON_CONTAINS_PATH(variant_css, 'one', ?)", ['$."'.$variant.'"']);
            }

            return $version->exists() ? new EmptyResponse(304, $headers) : new EmptyResponse(404, ['Cache-Control' => 'private, no-store']);
        }
        if ($variant !== null) {
            $version->selectRaw('JSON_UNQUOTE(JSON_EXTRACT(variant_css, ?)) as css', ['$."'.$variant.'"']);
        }
        $css = $version->value('css');

        return $css === null ? new EmptyResponse(404, ['Cache-Control' => 'private, no-store']) : new TextResponse($css, 200, $headers);
    }
}
