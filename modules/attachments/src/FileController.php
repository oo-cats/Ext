<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Flarum\Http\RequestUtil;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class FileController implements RequestHandlerInterface
{
    public function __construct(private Attachments $files) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertCan('viewForum');
        $route = $request->getAttribute('routeParameters');
        $kind = ($route['kind'] ?? '') === 'documents' ? Kind::Document : Kind::Image;
        if ($request->getMethod() === 'POST') {
            $actor->assertRegistered();
            if (!$actor->hasPermission('local-ext.attachments.upload'.$kind->name)) {
                throw new \Flarum\User\Exception\PermissionDeniedException();
            }
            $folder = FolderTree::id($request->getQueryParams()['folderId'] ?? FolderTree::ROOT);
            $file = $this->files->upload($request->getUploadedFiles()[$kind->value] ?? null, (int) $actor->id, $kind, $folder);
            if ($kind === Kind::Image) {
                $file['src'] = 'attachment:'.$file['id'];
            }

            return new JsonResponse($file, $file['reused'] ? 200 : 201, ['Cache-Control' => 'private, no-store']);
        }
        [$file, $stream] = $this->files->open($kind, $route['id'], $actor, isset($route['thumbnail']));
        $headers = [
            'Content-Type' => $file->mime,
            'Content-Length' => (string) $file->bytes,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];
        if ($kind === Kind::Document) {
            $ascii = $file->mime === 'application/pdf' ? 'download.pdf' : 'download.txt';
            $filename = rawurlencode($file->filename ?: $ascii);
            $headers['Content-Disposition'] = "attachment; filename=\"$ascii\"; filename*=UTF-8''$filename";
        }

        if ($request->getMethod() === 'HEAD') {
            fclose($stream);

            return new Response('php://memory', 200, $headers);
        }

        return new Response(new FileBody($stream), 200, $headers);
    }
}
