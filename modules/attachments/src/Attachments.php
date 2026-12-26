<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Flarum\Foundation\ValidationException;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Local\Ext\Common\ApiError;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;

final readonly class Attachments
{
    public function __construct(
        private ConnectionInterface $db,
        private BlobStore $blobs,
        private Quota $quota,
        private References $references,
        private FolderTree $tree,
    ) {}

    public function owned(int $owner, ?Kind $kind = null): Builder
    {
        $query = $this->db->table('ext_attachments')->where('ext_attachments.user_id', $owner);

        return $kind === null ? $query : $query->where('ext_attachments.kind', $kind->value);
    }

    public function reusable(int $owner, Kind $kind, array $shared): Builder
    {
        return $this->db->table('ext_attachments')->where('kind', $kind->value)->whereNull('trashed_at')->whereNull('restricted_at')
            ->where(static fn (Builder $query) => $query->where('user_id', $owner)->orWhereIn('id', $shared));
    }

    public function imageNames(int $owner, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->owned($owner, Kind::Image)
            ->leftJoin('ext_attachment_entries as entry', 'entry.attachment_id', '=', 'ext_attachments.id')
            ->whereIn('ext_attachments.id', $ids)->whereNull('ext_attachments.trashed_at')->whereNull('ext_attachments.restricted_at')
            ->get(['ext_attachments.id', 'ext_attachments.filename', 'entry.name'])
            ->mapWithKeys(static fn ($row) => [$row->id => $row->name ?? $row->filename ?? '图片'])->all();
    }

    public function upload(mixed $file, int $owner, Kind $kind, string $folder = FolderTree::ROOT): array
    {
        if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK
            || ($file->getSize() ?? 0) > $kind->limit()) {
            throw self::invalidUpload($kind);
        }

        return $this->store($file->getStream(), $owner, $kind, AttachmentName::sanitize($file->getClientFilename()), $folder);
    }

    private static function invalidUpload(Kind $kind): ValidationException
    {
        return new ValidationException([$kind->value => '请选择该类别支持的文件，单文件上限 '.($kind->limit() / 1048576).' MiB。']);
    }

    /** A provider supplies the image bytes. The destination and extension are resolved locally. */
    public function importImage(StreamInterface $stream, int $owner, string $title, string $directory): array
    {
        return $this->store($stream, $owner, Kind::Image, $title, FolderTree::ROOT, $directory);
    }

    private function store(StreamInterface $stream, int $owner, Kind $kind, ?string $filename, string $folder,
        ?string $directory = null): array
    {
        if (!$stream->isSeekable() || ($stream->getSize() ?? 0) > $kind->limit()) {
            throw self::invalidUpload($kind);
        }
        $stream->rewind();
        $mime = $kind->mime($stream, $filename ?? '');
        if ($mime === null) {
            throw self::invalidUpload($kind);
        }
        if ($directory !== null) {
            $extension = $mime === 'image/jpeg' ? 'jpg' : substr($mime, strlen('image/'));
            $filename = AttachmentName::initial(mb_substr($filename, 0, 254 - strlen($extension)).'.'.$extension, $kind, '');
        }

        $stream->rewind();
        $hasher = hash_init('sha256');
        $bytes = 0;
        while (!$stream->eof()) {
            $chunk = $stream->read(65536);
            $bytes += strlen($chunk);
            if ($bytes > $kind->limit() || ($chunk === '' && !$stream->eof())) {
                throw self::invalidUpload($kind);
            }
            hash_update($hasher, $chunk);
        }
        if ($bytes === 0) {
            throw self::invalidUpload($kind);
        }
        $sha256 = hash_final($hasher);

        // A worker can finish collecting an unused original just before this upload locks it.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->blobs->register($sha256, $bytes);
            $result = $this->db->transaction(function () use ($owner, $kind, $bytes, $sha256, $stream, $filename, $mime, $folder, $directory): ?array {
                $blob = $this->blobs->query()->where('sha256', $sha256)->lockForUpdate()->first();
                if ($blob === null) {
                    return null;
                }
                if ((int) $blob->bytes !== $bytes) {
                    throw new RuntimeException('Attachment original size differs for the same digest.');
                }
                if ($kind === Kind::Image && (int) $blob->image_validation < RasterImage::VALIDATION_VERSION) {
                    $stream->rewind();
                    if (!RasterImage::readable($stream->read($bytes + 1))) {
                        throw new ValidationException(['image' => ($filename ?? '图片').' 无法解码或超过 800 万像素。']);
                    }
                    $this->blobs->query()->where('id', $blob->id)->update(['image_validation' => RasterImage::VALIDATION_VERSION]);
                }
                $usage = $this->quota->lock($owner);
                $this->tree->assertFolder($owner, $folder);
                $previous = $this->owned($owner, $kind)->where('blob_id', $blob->id)
                    ->orderByRaw('CASE WHEN trashed_at IS NULL THEN 0 ELSE 1 END')->orderBy('id')->lockForUpdate()->first();
                if ($previous?->restricted_at !== null) {
                    throw new ValidationException([$kind->value => '此附件已被暂停使用。']);
                }
                if ($previous === null) {
                    $this->quota->check($usage, $kind, $bytes);
                    if ($directory !== null) {
                        $folder = $this->tree->importDirectory($owner, $directory);
                    }
                }
                $this->blobs->publish($blob, $stream);
                if ($blob->collect_after !== null) {
                    $this->blobs->query()->where('id', $blob->id)->update(['collect_after' => null]);
                }

                if ($previous !== null) {
                    $restored = $previous->trashed_at !== null;
                    if ($restored) {
                        $this->owned($owner, $kind)->where('id', $previous->id)->update(['trashed_at' => null]);
                    }

                    return ['id' => $previous->id, 'filename' => $previous->filename, 'mime' => $previous->mime,
                        'bytes' => $bytes, 'reused' => true, 'restored' => $restored] + $this->tree->location($owner, $previous->id);
                }

                $attachment = ['id' => bin2hex(random_bytes(16)), 'filename' => $filename, 'mime' => $mime, 'bytes' => $bytes];
                $this->db->table('ext_attachments')->insert($attachment + [
                    'kind' => $kind->value, 'user_id' => $owner, 'blob_id' => $blob->id, 'uploaded_at' => gmdate('Y-m-d H:i:s'),
                ]);
                $location = $this->tree->place($owner, $folder, $attachment['id'], $filename, $kind);
                $this->quota->adjust($usage, $kind, $bytes);

                return $attachment + $location + ['reused' => false, 'restored' => false];
            }, 3);
            if ($result !== null) {
                return $result;
            }
        }

        throw new ApiError('attachment_retry', 503);
    }

    /** @return array{object, resource} */
    public function open(Kind $kind, string $id, User $actor, bool $thumbnail = false): array
    {
        $file = $this->db->table('ext_attachments as attachment')
            ->join('ext_file_blobs as blob', 'blob.id', '=', 'attachment.blob_id')
            ->where(['attachment.id' => $id, 'attachment.kind' => $kind->value])->whereNull('attachment.trashed_at')->whereNull('attachment.restricted_at')
            ->first(['attachment.user_id', 'attachment.filename', 'attachment.mime', 'attachment.bytes', 'blob.storage_key']);
        $owner = $file !== null && !$actor->isGuest() && (int) $file->user_id === (int) $actor->id;
        if ($file === null || (!$owner && !$this->references->allowed($actor, $id))) {
            throw (new ModelNotFoundException())->setModel('attachment', [$id]);
        }
        if ($thumbnail && $kind === Kind::Image) {
            [$stream, $webp] = $this->blobs->openThumbnail($file);
            if ($webp) {
                $file->mime = 'image/webp';
                $file->bytes = fstat($stream)['size'];
            }
        } else {
            $stream = $this->blobs->open($file->storage_key);
        }
        if (!is_resource($stream)) {
            throw (new ModelNotFoundException())->setModel('attachment', [$id]);
        }

        unset($file->storage_key, $file->user_id);

        return [$file, $stream];
    }

    /** Call only after the owning domain has authorized this exact registered reference. */
    public function openReference(Kind $kind, string $scope, string $subject, string $id): array
    {
        $file = $this->db->table('ext_attachment_refs')->where(['ext_attachment_refs.scope' => $scope,
            'ext_attachment_refs.subject_id' => $subject, 'ext_attachment_refs.kind' => $kind->value,
            'ext_attachment_refs.attachment_id' => $id])
            ->join('ext_attachments as attachment', 'attachment.id', '=', 'ext_attachment_refs.attachment_id')
            ->join('ext_file_blobs as blob', 'blob.id', '=', 'attachment.blob_id')
            ->whereNull('attachment.trashed_at')->whereNull('attachment.restricted_at')->first(['attachment.mime', 'attachment.filename', 'blob.sha256', 'blob.storage_key']);
        if ($file === null || !is_resource($stream = $this->blobs->open($file->storage_key))) {
            throw (new ModelNotFoundException())->setModel('attachment', [$id]);
        }
        unset($file->storage_key);
        return [$file, $stream];
    }

}
