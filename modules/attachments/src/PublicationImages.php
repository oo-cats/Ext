<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Stream;
use Local\Ext\Common\ApiError;

/** Site-generated images share the ordinary blob store, but never a member's ownership or access rules. */
final readonly class PublicationImages
{
    public function __construct(private ConnectionInterface $db, private BlobStore $blobs,
        private Attachments $files, private References $refs) {}

    public function ownedSize(User $actor, string $id): array
    {
        if (!$this->refs->canUseImage($id, (int) $actor->id, null)) throw new ApiError('cover_unavailable', 404);
        [, $stream] = $this->files->open(Kind::Image, $id, $actor);
        try {
            $data = stream_get_contents($stream, Kind::Image->limit() + 1);
        } finally {
            fclose($stream);
        }
        $size = is_string($data) ? @getimagesizefromstring($data) : false;
        if (!$size || $size[0] * $size[1] > RasterImage::MAX_PIXELS || strlen($data) > Kind::Image->limit()) {
            throw new ApiError('cover_unavailable', 422);
        }
        return [(int) $size[0], (int) $size[1]];
    }

    /** Only called with a composited PNG from a trusted site service. Do I/O before the business transaction. */
    public function prepare(string $path, int $width, int $height): array
    {
        $data = @file_get_contents($path, false, null, 0, Kind::Image->limit() + 1);
        if ($data === false) throw new ApiError('renderer_pending');
        $size = @getimagesizefromstring($data);
        if (!$size || $size[2] !== IMAGETYPE_PNG || $size[0] !== $width || $size[1] !== $height || !RasterImage::readable($data)) {
            throw new ApiError('cover_image_invalid', 422);
        }
        $hash = hash('sha256', $data);
        $this->blobs->register($hash, strlen($data));
        return compact('hash', 'data');
    }

    /** Caller holds the publication transaction and must add an attachment reference before committing. */
    public function store(array $png): string
    {
        if (!$this->db->transactionLevel()) throw new \LogicException('A publication transaction is required.');
        $blob = $this->blobs->query()->where('sha256', $png['hash'])->lockForUpdate()->first();
        if (!$blob || (int) $blob->bytes !== strlen($png['data'])) throw new ApiError('attachment_retry', 503);
        $stream = new Stream('php://temp', 'w+b');
        try {
            $stream->write($png['data']);
            $this->blobs->publish($blob, $stream);
        } finally {
            $stream->close();
        }
        $this->blobs->query()->where('id', $blob->id)->update(['collect_after' => null,
            'image_validation' => max((int) $blob->image_validation, RasterImage::VALIDATION_VERSION)]);
        $id = bin2hex(random_bytes(16));
        $this->db->table('ext_attachments')->insert(['id' => $id, 'user_id' => null, 'kind' => Kind::Image->value,
            'mime' => 'image/png', 'bytes' => $blob->bytes, 'filename' => 'canvas.png', 'blob_id' => $blob->id,
            'uploaded_at' => gmdate('Y-m-d H:i:s')]);
        return $id;
    }

    /** Metadata for revocation checks only. Never infer reader access from the presence of a row. */
    public function active(array $ids): array
    {
        $active = [];
        foreach (array_chunk(array_unique($ids), 1000) as $batch) {
            $rows = $this->db->table('ext_attachments as a')->join('ext_file_blobs as b', 'a.blob_id', '=', 'b.id')
                ->whereIn('a.id', $batch)->where('a.kind', Kind::Image->value)
                ->whereNull('a.trashed_at')->whereNull('a.restricted_at')
                ->get(['a.id','a.user_id','a.mime','a.bytes','b.sha256']);
            foreach ($rows as $row) $active[$row->id] = $row;
        }
        return $active;
    }

    /** Caller verifies the exact edition or the editor's authority before opening this reference. */
    public function open(string $scope, string $subject, string $id, bool $thumb): array
    {
        $file = $this->db->table('ext_attachment_refs')->where(['scope' => $scope, 'subject_id' => $subject,
            'ext_attachment_refs.kind' => Kind::Image->value, 'attachment_id' => $id])
            ->join('ext_attachments as a', 'a.id', '=', 'ext_attachment_refs.attachment_id')
            ->join('ext_file_blobs as b', 'a.blob_id', '=', 'b.id')
            ->whereNull('a.trashed_at')->whereNull('a.restricted_at')
            ->first(['a.mime','a.bytes','b.sha256','b.storage_key']);
        if (!$file) throw new ApiError('cover_unavailable', 404);
        [$stream, $webp] = $thumb ? $this->blobs->openThumbnail($file) : [$this->blobs->open($file->storage_key), false];
        if (!is_resource($stream)) throw new ApiError('cover_unavailable', 404);
        if ($webp) {
            $file->mime = 'image/webp';
            $file->bytes = fstat($stream)['size'];
        }
        unset($file->storage_key);
        return [$file, $stream];
    }
}
