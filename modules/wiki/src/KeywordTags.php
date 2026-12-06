<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Local\Ext\Common\Input;
use Normalizer;

final class KeywordTags
{
    private const MAX_LENGTH = 80;
    public const MAX_FILTERS = 5;

    /** @return list<array{key: string, label: string}> */
    public static function read(array $metadata, int $maximum = 32): array
    {
        $labels = array_key_exists('tags', $metadata) ? $metadata['tags'] : [];
        $items = [];
        foreach (Input::list($labels, 'tags', $maximum) as $index => $value) {
            $field = 'tags/'.$index;
            $label = self::label($value, $field);
            $key = self::normalize($label, $field);
            $items[$key] ??= ['key' => $key, 'label' => $label];
        }

        return array_values($items);
    }

    public static function prefix(mixed $value): string
    {
        return self::normalize(self::label($value, 'q'), 'q', allowEmpty: true);
    }

    private static function label(mixed $value, string $field): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > self::MAX_LENGTH
            || preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]/u', $value)) {
            Input::bad($field);
        }

        return preg_replace('/^\p{Zs}+|\p{Zs}+$/u', '', $value);
    }

    private static function normalize(string $label, string $field, bool $allowEmpty = false): string
    {
        $normalized = Normalizer::normalize($label, Normalizer::FORM_KC);
        if ($normalized === false) {
            Input::bad($field);
        }
        $key = Normalizer::normalize(mb_convert_case($normalized, MB_CASE_FOLD, 'UTF-8'), Normalizer::FORM_KC);
        if ($key === false) {
            Input::bad($field);
        }
        $key = trim(preg_replace('/\p{Zs}+/u', ' ', $key));
        if ((!$allowEmpty && $key === '') || mb_strlen($key, 'UTF-8') > self::MAX_LENGTH) {
            Input::bad($field);
        }

        return $key;
    }
}
