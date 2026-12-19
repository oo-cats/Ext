<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Flarum\Http\RequestUtil;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class AudioController implements RequestHandlerInterface
{
    public function __construct(private Audio $audio) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertCan('viewForum');
        $id = $request->getAttribute('routeParameters')['id'] ?? null;
        if ($id === null) {
            $actor->assertRegistered();
            if (!$actor->hasPermission('local-ext.attachments.upload'.Kind::Audio->name)) {
                throw new \Flarum\User\Exception\PermissionDeniedException();
            }
            $folder = FolderTree::id($request->getQueryParams()['folderId'] ?? FolderTree::ROOT);
            $file = $this->audio->upload($request->getUploadedFiles()['audio'] ?? null, (int) $actor->id, $folder);

            return new JsonResponse($file, $file['reused'] ? 200 : 201, ['Cache-Control' => 'private, no-store']);
        }

        [$mime, $size, $file] = $this->audio->open($id, $actor);
        $headers = [
            'Content-Type' => $mime,
            'Content-Length' => (string) $size,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Accept-Ranges' => 'bytes',
        ];
        $range = $request->getHeaderLine('Range');
        $status = 200;
        if ($request->getMethod() === 'GET' && !$request->hasHeader('If-Range')
            && preg_match('/^bytes=(\d*)-(\d*)$/iD', $range, $parts) && ($parts[1].$parts[2] !== '')) {
            $first = $parts[1] === '' ? max(0, $size - (int) $parts[2]) : (int) $parts[1];
            $last = $parts[1] === '' || $parts[2] === '' ? $size - 1 : min($size - 1, (int) $parts[2]);
            if ($first > $last) {
                fclose($file);

                return new Response('php://memory', 416, array_replace($headers, [
                    'Content-Range' => 'bytes */'.$size, 'Content-Length' => '0',
                ]));
            }
            $status = 206;
            $headers['Content-Range'] = "bytes $first-$last/$size";
            $headers['Content-Length'] = (string) ($last - $first + 1);
        }
        if ($request->getMethod() === 'HEAD') {
            fclose($file);

            return new Response('php://memory', $status, $headers);
        }

        return new Response(new FileBody($file), $status, $headers);
    }
}
