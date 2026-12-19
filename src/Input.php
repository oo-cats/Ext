<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Local\Ext\Lua\Failure;
use Local\Ext\Lua\Schema;

final class Input
{
    public static function bad(string $field, string $code = 'invalid_field'): never
    {
        throw new ApiError($code, 422, '/'.ltrim($field, '/'));
    }

    public static function fields(array $input, array $allowed, array $required = []): void
    {
        foreach (array_diff(array_keys($input), $allowed) as $name) {
            self::bad((string) $name, 'unknown_field');
        }
        foreach (array_diff($required, array_keys($input)) as $name) {
            self::bad($name, 'required_field');
        }
    }

    public static function object(mixed $value, string $field): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            self::bad($field);
        }

        return $value;
    }

    public static function list(mixed $value, string $field, int $max): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > $max) {
            self::bad($field);
        }

        return $value;
    }

    public static function text(mixed $value, string $field, int $max, bool $empty = false): string
    {
        if (!is_string($value) || mb_strlen($value) > $max || (!$empty && trim($value) === '')) {
            self::bad($field);
        }

        return $value;
    }

    public static function id(mixed $value, string $field): string
    {
        if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,18}$/D', $value) || (string) (int) $value !== $value) {
            self::bad($field);
        }

        return $value;
    }

    /** @return non-empty-list<string> */
    public static function ids(mixed $value, string $field, int $max): array
    {
        $ids = self::list($value, $field, $max);
        if (!$ids) {
            self::bad($field);
        }
        $seen = [];
        foreach ($ids as $index => $id) {
            $key = self::id($id, $field.'/'.$index);
            if (isset($seen[$key])) {
                self::bad($field.'/'.$index);
            }
            $seen[$key] = true;
        }

        return $ids;
    }

    public static function requestId(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $value)) {
            self::bad('requestId');
        }

        return strtolower($value);
    }

    public static function typeKey(mixed $value, string $field = 'typeKey'): string
    {
        if (!is_string($value) || strlen($value) > 96 || !preg_match('/^[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)*$/D', $value)) {
            self::bad($field);
        }

        return $value;
    }

    public static function integer(mixed $value, string $field, int $min = 1, int $max = 2147483647): int
    {
        if (!is_int($value) || $value < $min || $value > $max) {
            self::bad($field);
        }

        return $value;
    }

    public static function amount(mixed $value, string $field, bool $zero = false): int
    {
        if ($zero && $value === '0') {
            return 0;
        }

        return (int) self::id($value, $field);
    }

    public static function flag(mixed $value, string $field): bool
    {
        if (!is_bool($value)) {
            self::bad($field);
        }

        return $value;
    }

    public static function option(mixed $value, string $field, array $options): string
    {
        if (!in_array($value, $options, true)) {
            self::bad($field);
        }

        return $value;
    }

    public static function schema(array $value, array $schema, string $field): array
    {
        foreach ($schema['properties'] ?? [] as $name => $property) {
            if (!array_key_exists($name, $value) && array_key_exists('default', $property)) {
                $value[$name] = $property['default'];
            }
        }
        try {
            Schema::check($value, $schema);
        } catch (Failure) {
            self::bad($field);
        }

        return $value;
    }

    public static function time(mixed $value, string $field): ?string
    {
        if ($value === null) {
            return null;
        }
        $time = is_string($value) && !str_contains($value, "\0")
            ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new \DateTimeZone('UTC')) : false;
        if (!$time || $time->format('Y-m-d\TH:i:s\Z') !== $value) {
            self::bad($field);
        }

        return $value;
    }

    public static function iso(?string $time): ?string
    {
        return $time === null ? null : str_replace(' ', 'T', $time).'Z';
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function decode(?string $value): array
    {
        return $value === null ? [] : json_decode($value, true, 32, JSON_THROW_ON_ERROR);
    }
}
