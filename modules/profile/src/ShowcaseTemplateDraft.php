<?php

declare(strict_types=1);

namespace Local\Ext\Profile;

use Local\Ext\Common\Input;

final class ShowcaseTemplateDraft
{
    public const FIELDS = ['type', 'name', 'source', 'parts', 'optionsSchema', 'contentFields', 'storageKeys', 'availability', 'customHeader'];
    public const MAX_CONTENT_FIELDS = 6;
    public const MAX_CONTENT_ITEMS = 12;
    private const MAX_STORAGE_KEYS = 16;

    public static function normalize(array $input, string $type): array
    {
        $source = $input['source'] ?? null;
        if (!is_string($source) || trim($source) === '' || strlen($source) > 262144 || !mb_check_encoding($source, 'UTF-8')) {
            Input::bad('source');
        }
        $parts = Input::object($input['parts'] ?? [], 'parts');
        if (count($parts) > 24) {
            Input::bad('parts');
        }
        foreach ($parts as $part => $label) {
            if (!is_string($part) || !preg_match('/^[a-z][a-z0-9-]{0,39}$/D', $part)
                || isset(Templates::COMMON_PARTS[$part]) || in_array($part, ['constructor', 'prototype'], true)) {
                Input::bad('parts');
            }
            $parts[$part] = trim(Input::text($label, 'parts/'.$part, 60));
        }

        return [
            'type' => Input::option($input['type'] ?? $type, 'type', array_keys(Templates::cardTypes())),
            'name' => trim(Input::text($input['name'] ?? null, 'name', 80)),
            'source' => $source,
            'parts' => $parts,
            'optionsSchema' => self::optionsSchema($input['optionsSchema'] ?? []),
            'contentFields' => self::contentFields($input['contentFields'] ?? []),
            'storageKeys' => self::storageKeys(($input + ['storageKeys' => []])['storageKeys']),
            'availability' => Input::option($input['availability'] ?? 'style', 'availability', ['direct', 'style']),
            'customHeader' => Input::flag($input['customHeader'] ?? false, 'customHeader'),
        ];
    }

    public static function compatible(array $definition, array $published): bool
    {
        foreach (['type', 'availability', 'customHeader'] as $field) {
            if ($definition[$field] !== $published[$field]) {
                return false;
            }
        }
        if (array_diff_key($published['parts'], $definition['parts']) !== []) {
            return false;
        }
        $properties = $definition['optionsSchema']['properties'] ?? [];
        foreach ($published['optionsSchema']['properties'] ?? [] as $name => $previous) {
            if (!isset($properties[$name])
                || self::optionContract($properties[$name]) !== self::optionContract($previous)) {
                return false;
            }
        }

        $fields = $definition['contentFields'];
        foreach ($published['contentFields'] as $id => $previous) {
            $current = $fields[$id] ?? null;
            if ($current === null || $current['type'] !== $previous['type'] || $current['maxItems'] < $previous['maxItems']) {
                return false;
            }
            if ($current['type'] === 'images' && $previous['captions'] && !$current['captions']) {
                return false;
            }
            if ($current['type'] === 'ownPosts' && $current['scope'] !== $previous['scope'] && $current['scope'] !== 'all') {
                return false;
            }
        }
        foreach ($published['storageKeys'] ?? [] as $key => $previous) {
            if (($definition['storageKeys'][$key] ?? null) !== $previous) {
                return false;
            }
        }

        return true;
    }

    private static function optionContract(array $property): array
    {
        unset($property['title'], $property['default']);
        if (isset($property['enum'])) {
            sort($property['enum']);
        }
        ksort($property);

        return $property;
    }

    private static function contentFields(mixed $input): array
    {
        $fields = Input::object($input, 'contentFields');
        if (count($fields) > self::MAX_CONTENT_FIELDS) {
            Input::bad('contentFields');
        }
        foreach ($fields as $id => $field) {
            if (!is_string($id) || !preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,39}$/D', $id)
                || in_array($id, ['constructor', 'prototype'], true)) {
                Input::bad('contentFields');
            }
            $path = 'contentFields/'.$id;
            $field = Input::object($field, $path);
            $type = Input::option($field['type'] ?? null, "$path/type", ['images', 'ownPosts']);
            Input::fields($field, ['type', 'label', 'maxItems', $type === 'images' ? 'captions' : 'scope']);
            $fields[$id] = [
                'type' => $type,
                'label' => trim(Input::text($field['label'] ?? $id, "$path/label", 60)),
                'maxItems' => Input::integer($field['maxItems'] ?? 4, "$path/maxItems", 1, self::MAX_CONTENT_ITEMS),
            ] + ($type === 'images'
                ? ['captions' => Input::flag($field['captions'] ?? false, "$path/captions")]
                : ['scope' => Input::option($field['scope'] ?? 'all', "$path/scope", ['all', 'topics', 'replies'])]);
        }

        return $fields;
    }

    private static function storageKeys(mixed $input): array
    {
        $keys = Input::object($input, 'storageKeys');
        if (count($keys) > self::MAX_STORAGE_KEYS) {
            Input::bad('storageKeys');
        }
        foreach ($keys as $key => $spec) {
            if (!is_string($key) || !preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,39}$/D', $key)
                || in_array($key, ['constructor', 'prototype'], true)) {
                Input::bad('storageKeys');
            }
            $path = 'storageKeys/'.$key;
            $spec = Input::object($spec, $path);
            if (array_diff_key($spec, ['publish' => true]) !== []) {
                Input::bad($path);
            }
            $spec += ['publish' => false];
            $keys[$key] = ['publish' => Input::flag($spec['publish'], "$path/publish")];
        }

        return $keys;
    }

    private static function optionsSchema(mixed $input): array
    {
        $schema = Input::object($input, 'optionsSchema');
        Input::fields($schema, ['type', 'properties', 'required', 'additionalProperties']);
        Input::option($schema['type'] ?? 'object', 'optionsSchema/type', ['object']);
        if (($schema['additionalProperties'] ?? false) !== false) {
            Input::bad('optionsSchema/additionalProperties');
        }
        $properties = Input::object($schema['properties'] ?? [], 'optionsSchema/properties');
        if (count($properties) > 16) {
            Input::bad('optionsSchema/properties');
        }
        foreach ($properties as $name => $property) {
            $field = 'optionsSchema/properties/'.$name;
            if (!is_string($name) || !preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,39}$/D', $name)
                || in_array($name, ['constructor', 'prototype'], true)) {
                Input::bad($field);
            }
            $properties[$name] = self::property(Input::object($property, $field), $field, $name);
        }
        foreach (Input::list($schema['required'] ?? [], 'optionsSchema/required', 16) as $name) {
            if (!is_string($name) || !isset($properties[$name])) {
                Input::bad('optionsSchema/required');
            }
        }

        return ['type' => 'object', 'additionalProperties' => false] + ($properties === [] ? [] : ['properties' => $properties]);
    }

    private static function property(array $property, string $field, string $name): array
    {
        $type = Input::option($property['type'] ?? null, "$field/type", ['boolean', 'integer', 'string']);
        $bounds = match ($type) {
            'integer' => ['minimum', 'maximum'],
            'string' => ['minLength', 'maxLength', 'enum'],
            default => [],
        };
        Input::fields($property, ['type', 'title', 'default', ...$bounds]);
        $result = ['type' => $type, 'title' => trim(Input::text($property['title'] ?? $name, "$field/title", 60))];
        $default = $property['default'] ?? null;
        if ($type === 'boolean') {
            return $result + ['default' => Input::flag($default, "$field/default")];
        }
        if ($type === 'integer') {
            $minimum = Input::integer($property['minimum'] ?? -1000000, "$field/minimum", -1000000, 1000000);
            $maximum = Input::integer($property['maximum'] ?? 1000000, "$field/maximum", $minimum, 1000000);

            return $result + ['minimum' => $minimum, 'maximum' => $maximum,
                'default' => Input::integer($default, "$field/default", $minimum, $maximum)];
        }

        $min = Input::integer($property['minLength'] ?? 0, "$field/minLength", 0, 240);
        $max = Input::integer($property['maxLength'] ?? 80, "$field/maxLength", $min, 240);
        $text = Input::text($default, "$field/default", $max, true);
        if (mb_strlen($text) < $min) {
            Input::bad("$field/default");
        }
        if (array_key_exists('enum', $property)) {
            $enum = Input::list($property['enum'], "$field/enum", 24);
            foreach ($enum as $value) {
                if (mb_strlen(Input::text($value, "$field/enum", $max, true)) < $min) {
                    Input::bad("$field/enum");
                }
            }
            if (count(array_unique($enum, SORT_STRING)) !== count($enum) || !in_array($text, $enum, true)) {
                Input::bad("$field/enum");
            }
            $result['enum'] = $enum;
        }

        return $result + ['minLength' => $min, 'maxLength' => $max, 'default' => $text];
    }
}
