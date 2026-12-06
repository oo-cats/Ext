<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Psr\Http\Message\StreamInterface;

enum Kind: string
{
    case Image = 'image';
    case Audio = 'audio';
    case Document = 'document';

    public function segment(): string
    {
        return match ($this) {
            self::Image => 'images',
            self::Audio => 'audio',
            self::Document => 'documents',
        };
    }

    public function limit(): int
    {
        return 1048576 * match ($this) {
            self::Image => 8,
            self::Audio => 24,
            self::Document => 32,
        };
    }

    public function mime(StreamInterface $stream, string $filename): ?string
    {
        if ($this === self::Image) {
            $path = $stream->getMetadata('uri');
            $info = is_string($path) && is_file($path)
                ? @getimagesize($path) : @getimagesizefromstring($stream->read($this->limit() + 1));

            return match ($info[2] ?? null) {
                IMAGETYPE_JPEG => 'image/jpeg',
                IMAGETYPE_PNG => 'image/png',
                IMAGETYPE_GIF => 'image/gif',
                IMAGETYPE_WEBP => 'image/webp',
                default => null,
            };
        }

        $prefix = $stream->read(65536);
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($prefix);
        if ($this === self::Document) {
            return match (strtolower(pathinfo($filename, PATHINFO_EXTENSION))) {
                'pdf' => $mime === 'application/pdf' && str_starts_with($prefix, '%PDF-') ? 'application/pdf' : null,
                'txt' => $mime === 'text/plain' ? 'text/plain' : null,
                default => null,
            };
        }

        return match ($mime) {
            'audio/mpeg' => 'audio/mpeg',
            'audio/flac', 'audio/x-flac' => 'audio/flac',
            'audio/wav', 'audio/x-wav' => 'audio/wav',
            'audio/ogg' => 'audio/ogg',
            'audio/mp4', 'audio/x-m4a' => 'audio/mp4',
            default => null,
        };
    }
}
