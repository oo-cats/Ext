<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use GdImage;

final class ImageThumbnail
{
    private const EDGE = 640;
    private const PIXELS = 8000000;

    /** @param resource $original @return resource|null */
    public static function encode($original, string $mime)
    {
        if (!function_exists('imagewebp')) {
            return null;
        }
        $bytes = stream_get_contents($original, Kind::Image->limit() + 1);
        $size = is_string($bytes) && strlen($bytes) <= Kind::Image->limit() ? @getimagesizefromstring($bytes) : false;
        if ($size === false || $size[0] * $size[1] > self::PIXELS) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return null;
        }

        $scale = min(1, self::EDGE / max($size[0], $size[1]));
        $width = max(1, (int) round($size[0] * $scale));
        $height = max(1, (int) round($size[1] * $scale));
        $thumbnail = imagecreatetruecolor($width, $height);
        imagealphablending($thumbnail, false);
        imagesavealpha($thumbnail, true);
        imagecopyresampled($thumbnail, $image, 0, 0, 0, 0, $width, $height, $size[0], $size[1]);
        unset($image, $bytes);

        if ($mime === 'image/jpeg' && function_exists('exif_read_data')) {
            rewind($original);
            $thumbnail = self::orient($thumbnail, (int) (@exif_read_data($original, 'IFD0')['Orientation'] ?? 1));
        }
        $encoded = fopen('php://temp', 'w+b');
        if (!imagewebp($thumbnail, $encoded, 82) || ftell($encoded) === 0) {
            fclose($encoded);

            return null;
        }
        rewind($encoded);

        return $encoded;
    }

    private static function orient(GdImage $image, int $orientation): GdImage
    {
        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }
        $angle = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => -90,
            default => 0,
        };
        $rotated = $angle === 0 ? false : imagerotate($image, $angle, imagecolorallocatealpha($image, 0, 0, 0, 127));
        if ($rotated !== false) {
            imagesavealpha($rotated, true);
        }

        return $rotated ?: $image;
    }
}
