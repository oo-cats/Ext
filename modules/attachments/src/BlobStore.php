<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use League\Flysystem\FilesystemException;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

final readonly class BlobStore
{
    private const THUMBNAIL = '.thumb-640-v1.webp';

    public function __construct(private ConnectionInterface $db, private Factory $files) {}

    public function query(): Builder
    {
        return $this->db->table('ext_file_blobs');
    }

    /** The row outlives a failed publishing transaction so the worker can collect its files. */
    public function register(string $sha256, int $bytes): void
    {
        if ($this->db->transactionLevel() > 0) {
            throw new RuntimeException('Register the original before starting a business transaction.');
        }
        $this->query()->insertOrIgnore([
            'sha256' => $sha256,
            'bytes' => $bytes,
            'storage_key' => 'ext-files/'.substr($sha256, 0, 2).'/'.$sha256,
            'collect_after' => gmdate('Y-m-d H:i:s', time() + 3600),
        ]);
    }

    /** Caller holds the original's database row lock. */
    public function publish(object $blob, StreamInterface $source): void
    {
        $disk = $this->files->disk('ext-files');
        $key = $blob->storage_key;
        if ($disk->fileExists($key) && $disk->size($key) === (int) $blob->bytes) {
            return;
        }
        $partial = $key.'.partial';
        try {
            $source->rewind();
            if (!$disk->put($partial, $source) || !$disk->move($partial, $key)) {
                throw new RuntimeException('Could not publish attachment original.');
            }
        } finally {
            if ($disk->fileExists($partial)) {
                $disk->delete($partial);
            }
        }
    }

    /** @return resource|false */
    public function open(string $key)
    {
        return $this->files->disk('ext-files')->readStream($key) ?: false;
    }

    /** @return array{resource|false, bool} */
    public function openThumbnail(object $file): array
    {
        if ($file->bytes <= 16384) {
            return [$this->open($file->storage_key), false];
        }
        $disk = $this->files->disk('ext-files');
        $key = $file->storage_key.self::THUMBNAIL;
        $cached = $disk->fileExists($key) ? $this->open($key) : false;
        if ($cached !== false) {
            return [$cached, true];
        }
        $original = $this->open($file->storage_key);
        if ($original === false) {
            return [false, false];
        }
        $thumbnail = ImageThumbnail::encode($original, $file->mime);
        if ($thumbnail === null || fstat($thumbnail)['size'] >= $file->bytes) {
            if ($thumbnail !== null) {
                fclose($thumbnail);
            }
            rewind($original);

            return [$original, false];
        }
        fclose($original);

        $partial = $key.'.'.bin2hex(random_bytes(8)).'.partial';
        try {
            if ($disk->put($partial, $thumbnail) && $disk->fileExists($file->storage_key)) {
                $disk->move($partial, $key);
                if (!$disk->fileExists($file->storage_key)) {
                    $disk->delete($key);
                }
            }
        } catch (FilesystemException) {
            // A generated thumbnail can still be delivered if its cache cannot be written.
        } finally {
            if ($disk->fileExists($partial)) {
                $disk->delete($partial);
            }
        }
        rewind($thumbnail);

        return [$thumbnail, true];
    }

    /** Caller holds the row lock and has checked for live attachment records. */
    public function remove(object $blob): bool
    {
        $key = $blob->storage_key;

        return $this->files->disk('ext-files')->delete([$key, $key.'.partial', $key.self::THUMBNAIL]);
    }
}
