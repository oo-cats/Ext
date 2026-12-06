<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Local\Ext\Common\Input;

final class AttachmentName
{
    // Slashes separate path components and brackets delimit editor references.
    private const RESERVED = '~[\p{Cc}/\\\\\[\]|`]~u';

    public static function sanitize(?string $name): ?string
    {
        $basename = basename(str_replace('\\', '/', $name ?? ''));
        $filename = trim(preg_replace('/[\x00-\x1f\x7f]/', '', mb_scrub($basename, 'UTF-8')));

        return $filename === '' ? null : mb_substr($filename, 0, 255, 'UTF-8');
    }

    public static function entry(mixed $value, string $field = 'name'): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match(self::RESERVED, $value)) {
            Input::bad($field);
        }
        $name = trim($value);
        if (in_array($name, ['', '.', '..'], true) || mb_strlen($name) > 255) {
            Input::bad($field);
        }

        return $name;
    }

    public static function initial(?string $filename, Kind $kind, string $id): string
    {
        $name = trim(preg_replace(self::RESERVED, '_', $filename ?? ''));

        return !in_array($name, ['', '.', '..'], true) ? $name : $kind->value.'-'.substr($id, 0, 8);
    }

    public static function suffix(string $name, string $suffix): string
    {
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $ending = $extension !== '' && mb_strlen($extension) <= 12 && $name !== '.'.$extension ? '.'.$extension : '';
        $stem = $ending === '' ? $name : substr($name, 0, -strlen($ending));
        $tail = '-'.$suffix.$ending;

        return mb_substr($stem, 0, 255 - mb_strlen($tail)).$tail;
    }

    public static function pattern(string $value, bool $prefix = false): string
    {
        return ($prefix ? '' : '%').strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }
}
