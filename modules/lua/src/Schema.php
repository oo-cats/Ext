<?php

declare(strict_types=1);

namespace Local\Ext\Lua;

final class Schema
{
    public static function check(mixed $value, array $schema, int $depth = 0, bool $typed = false): void
    {
        if ($depth > 12 || (isset($schema['enum']) && !in_array($value, $schema['enum'], true))) {
            throw new Failure('invalid_schema_value');
        }

        $type = $schema['type'] ?? 'any';
        $valid = match ($type) {
            'any' => true,
            'object' => $value instanceof \stdClass || (!$typed && is_array($value) && ($value === [] || !array_is_list($value))),
            'array' => is_array($value) && array_is_list($value),
            'string' => is_string($value) && mb_strlen($value) <= ($schema['maxLength'] ?? 8192)
                && mb_strlen($value) >= ($schema['minLength'] ?? 0),
            'integer' => is_int($value) && $value >= ($schema['minimum'] ?? -9007199254740991)
                && $value <= ($schema['maximum'] ?? 9007199254740991),
            'number' => (is_float($value) || is_int($value)) && is_finite($value),
            'boolean' => is_bool($value),
            'null' => $value === null,
            default => false,
        };
        if (!$valid) {
            throw new Failure('invalid_schema_value');
        }

        if ($type === 'array') {
            if (count($value) > ($schema['maxItems'] ?? 250) || count($value) < ($schema['minItems'] ?? 0)) {
                throw new Failure('invalid_schema_value');
            }
            foreach ($value as $item) {
                self::check($item, $schema['items'] ?? [], $depth + 1, $typed);
            }
        }

        if ($type === 'object') {
            $value = (array) $value;
            $properties = $schema['properties'] ?? [];
            foreach ($schema['required'] ?? [] as $key) {
                if (!array_key_exists($key, $value)) {
                    throw new Failure('invalid_schema_value');
                }
            }
            foreach ($value as $key => $item) {
                if (isset($properties[$key])) {
                    self::check($item, $properties[$key], $depth + 1, $typed);
                } elseif (($schema['additionalProperties'] ?? true) === false) {
                    throw new Failure('invalid_schema_value');
                }
            }
        }
    }

    public static function definition(array $schema, int $depth = 0): void
    {
        $type = $schema['type'] ?? 'any';
        if ($depth > 8 || !in_array($type, ['any', 'object', 'array', 'string', 'integer', 'number', 'boolean', 'null'], true)) {
            throw new Failure('invalid_schema');
        }
        foreach (['enum', 'required'] as $key) {
            if (isset($schema[$key]) && (!is_array($schema[$key]) || !array_is_list($schema[$key]) || count($schema[$key]) > 50)) {
                throw new Failure('invalid_schema');
            }
        }
        foreach (['minLength', 'maxLength', 'minItems', 'maxItems', 'minimum', 'maximum'] as $key) {
            if (isset($schema[$key]) && !is_int($schema[$key])) {
                throw new Failure('invalid_schema');
            }
        }
        foreach (['items', 'properties'] as $key) {
            if (isset($schema[$key]) && !is_array($schema[$key])) {
                throw new Failure('invalid_schema');
            }
        }
        if (isset($schema['additionalProperties']) && !is_bool($schema['additionalProperties'])) {
            throw new Failure('invalid_schema');
        }
        if (isset($schema['items'])) {
            self::definition($schema['items'], $depth + 1);
        }
        $properties = $schema['properties'] ?? [];
        if (count($properties) > 50) {
            throw new Failure('invalid_schema');
        }
        foreach ($properties as $name => $property) {
            if (!is_string($name) || !is_array($property)) {
                throw new Failure('invalid_schema');
            }
            self::definition($property, $depth + 1);
        }
        foreach ($schema['required'] ?? [] as $name) {
            if (!is_string($name) || !isset($properties[$name])) {
                throw new Failure('invalid_schema');
            }
        }
    }
}
