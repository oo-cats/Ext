<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Illuminate\Contracts\Filesystem\Factory;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Psr\Http\Message\UploadedFileInterface;

final readonly class SiteFonts
{
    public const FORMATS = ['woff2' => 'wOF2', 'woff' => 'wOFF', 'ttf' => "\x00\x01\x00\x00", 'otf' => 'OTTO'];

    public function __construct(private Factory $files) {}

    public static function validName(mixed $name): bool
    {
        return is_string($name) && preg_match('/^[a-f0-9]{64}\.([a-z0-9]+)$/D', $name, $parts)
            && isset(self::FORMATS[$parts[1]]);
    }

    public function filename(UploadedFileInterface $file): string
    {
        if (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            Input::bad('fonts', 'font_too_large');
        }
        if ($file->getError() !== UPLOAD_ERR_OK) Input::bad('fonts', 'font_upload_failed');

        $stream = $file->getStream();
        $header = $stream->read(48);
        $format = array_search(substr($header, 0, 4), self::FORMATS, true);
        if (!$format || strlen($header) < 48) Input::bad('fonts', 'font_file_invalid');

        // WOFF declares the full file length. A raw OpenType font starts with a table directory.
        if ($format === 'woff2' || $format === 'woff') {
            if (unpack('N', $header, 8)[1] !== $file->getSize()) Input::bad('fonts', 'font_file_invalid');
        } else {
            $tables = unpack('n', $header, 4)[1];
            if (!$tables || 12 + 16 * $tables >= $file->getSize()) Input::bad('fonts', 'font_file_invalid');
        }

        $hash = hash_init('sha256');
        hash_update($hash, $header);
        while (!$stream->eof()) hash_update($hash, $stream->read(65536));
        $stream->rewind();
        return hash_final($hash).'.'.$format;
    }

    public function publish(string $filename, UploadedFileInterface $file): void
    {
        $disk = $this->files->disk('flarum-assets');
        $path = "ext-fonts/$filename";
        if (!$disk->exists($path) && !$disk->put($path, $file->getStream(), 'public')) {
            throw new ApiError('font_upload_failed', 500);
        }
    }

    public function url(string $filename): string
    {
        return $this->files->disk('flarum-assets')->url("ext-fonts/$filename");
    }
}
