<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Local\Ext\Common\ApiError;

final class RasterImage
{
    public const VALIDATION_VERSION = 1;
    public const MAX_PIXELS = 8000000;

    public static function readable(string $bytes): bool
    {
        if (strlen($bytes) > Kind::Image->limit()) return false;
        $size = @getimagesizefromstring($bytes);
        if (!$size || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > self::MAX_PIXELS) return false;
        $format = match ($size[2]) {
            IMAGETYPE_JPEG => 'JPEG Support', IMAGETYPE_PNG => 'PNG Support',
            IMAGETYPE_GIF => 'GIF Read Support', IMAGETYPE_WEBP => 'WebP Support',
            default => null,
        };
        if ($format === null) return false;
        if (!function_exists('gd_info') || empty(gd_info()[$format])) throw new ApiError('image_decoder_unavailable', 503);
        return @imagecreatefromstring($bytes) !== false;
    }
}
