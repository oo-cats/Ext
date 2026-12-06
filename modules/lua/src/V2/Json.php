<?php

declare(strict_types=1);

namespace Local\Ext\Lua\V2;

use Local\Ext\Lua\Runner;

final class Json
{
    public static function decode(?string $json): mixed
    {
        return $json === null ? null : json_decode($json, false, 24, JSON_THROW_ON_ERROR);
    }

    public static function digest(mixed $value): string
    {
        return hash('sha256', Runner::encode(self::ordered($value)));
    }

    private static function ordered(mixed $value): mixed
    {
        if (is_object($value) || (is_array($value) && !array_is_list($value))) {
            $fields = (array) $value;
            ksort($fields, SORT_STRING);

            return (object) array_map(self::ordered(...), $fields);
        }

        return is_array($value) ? array_map(self::ordered(...), $value) : $value;
    }
}
