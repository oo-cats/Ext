<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Flarum\Foundation\ValidationException;
use Flarum\Http\RequestUtil;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Laminas\Diactoros\Response;
use Local\Ext\Common\Operations;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class InspectionController implements RequestHandlerInterface
{
    public function __construct(private ConnectionInterface $db, private BlobStore $blobs) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertRegistered();
        $actor->assertCan('viewForum');
        if (!$actor->hasPermission('local-ext.attachments.inspect') || !$actor->hasPermission('local-ext.attachments.restrict')) {
            throw new \Flarum\User\Exception\PermissionDeniedException();
        }
        $reason = $request->getParsedBody()['reason'] ?? null;
        if (!is_string($reason) || trim($reason) === '' || mb_strlen($reason) > 500) {
            throw new ValidationException(['reason' => '请填写查阅原因，最多 500 字。']);
        }
        $id = $request->getAttribute('routeParameters')['id'];
        [$file, $stream] = $this->db->transaction(function () use ($id, $actor, $reason): array {
            $file = $this->db->table('ext_attachments as file')->join('ext_file_blobs as blob', 'file.blob_id', '=', 'blob.id')
                ->where('file.id', $id)->whereNull('file.trashed_at')->sharedLock()
                ->first(['file.user_id', 'file.filename', 'file.mime', 'file.bytes', 'blob.storage_key']);
            if ($file === null || !is_resource($stream = $this->blobs->open($file->storage_key))) {
                throw (new ModelNotFoundException())->setModel('attachment', [$id]);
            }
            $inspection = $this->db->table('ext_attachment_inspections')->insertGetId([
                'actor_id' => $actor->id, 'attachment_id' => $id, 'reason' => trim($reason), 'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            Operations::record($this->db, $actor, 'attachments.inspect', 'attachment.inspect', 'attachment', $id,
                'success', $file->user_id === null ? null : (string) $file->user_id, (string) $inspection);

            return [$file, $stream];
        });

        return new Response(new FileBody($stream), 200, [
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Type' => $file->mime,
            'Content-Length' => (string) $file->bytes,
            'Content-Disposition' => "attachment; filename*=UTF-8''".rawurlencode($file->filename ?? 'attachment'),
        ]);
    }
}
