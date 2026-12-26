<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Local\Ext\Common\Input;
use Local\Ext\Posts\Documents\DocumentLinks;

/** The catalogue belongs to one revision. Only structured data needs explicit links. */
final class Bibliography
{
    public const FIELDS = ['bibliography', 'fieldCitations'];
    private const TEXT = ['title' => 300, 'author' => 300, 'date' => 40, 'publication' => 300,
        'url' => 2048, 'accessed' => 40, 'bangumi' => 20];

    private static function key(mixed $key): string
    {
        if (!is_string($key) || !preg_match('~^'.DocumentLinks::ANCHOR.'$~D', $key)) Input::bad('bibliography/key');
        return $key;
    }

    public static function read(array $data): array
    {
        $result = [];
        $seen = $objects = [];
        if (array_key_exists('bibliography', $data)) {
            $result['bibliography'] = [];
            foreach (Input::list($data['bibliography'], 'bibliography', 512) as $item) {
                $item = Input::object($item, 'bibliography');
                Input::fields($item, ['key', ...array_keys(self::TEXT)], ['key', 'title']);
                $key = self::key($item['key']);
                if (isset($seen[$key])) Input::bad('bibliography/key', 'duplicate_citation_key');
                $seen[$key] = true;
                $clean = ['key' => $key];
                foreach (self::TEXT as $field => $max) {
                    if (!array_key_exists($field, $item)) continue;
                    $text = trim(Input::text($item[$field], 'bibliography/'.$field, $max, $field !== 'title'));
                    if (preg_match('/[\x00-\x1f\x7f]/', $text)) Input::bad('bibliography/'.$field);
                    if ($text !== '') $clean[$field] = $text;
                }
                if (isset($clean['bangumi'])) {
                    $id = $clean['bangumi'];
                    if (!preg_match('~^(subject|character):([1-9][0-9]{0,9})$~D', $id, $m)
                        || (int) $m[2] > 4294967295 || isset($objects[$id])) Input::bad('bibliography/bangumi');
                    $objects[$id] = true;
                    $clean['url'] = 'https://bgm.tv/'.$m[1].'/'.$m[2];
                }
                if (isset($clean['url']) && (!preg_match('~^https?://~i', $clean['url'])
                    || !filter_var($clean['url'], FILTER_VALIDATE_URL) || parse_url($clean['url'], PHP_URL_USER) !== null)) {
                    Input::bad('bibliography/url');
                }
                $result['bibliography'][] = $clean;
            }
        }
        if (array_key_exists('fieldCitations', $data)) {
            $links = [];
            foreach (Input::list($data['fieldCitations'], 'fieldCitations', 512) as $row) {
                $row = Input::object($row, 'fieldCitations');
                Input::fields($row, ['key', 'target', 'value'], ['key', 'target', 'value']);
                $key = self::key($row['key']);
                $target = Input::text($row['target'], 'target', 90);
                if (!preg_match('/^(?:title|image|aliases|tags|extra\.[a-zA-Z][a-zA-Z0-9_-]{0,79})$/D', $target)) Input::bad('target');
                if ($target === 'image') Metadata::image(['image' => $row['value']]);
                $value = $row['value'];
                if (is_array($value)) {
                    foreach (Input::list($value, 'value', 32) as $part) Input::text($part, 'value', 300);
                } elseif (!is_int($value)) {
                    Input::text($value, 'value', 300);
                }
                $links[Input::json([$key, $target, $value])] = compact('key', 'target', 'value');
            }
            $result['fieldCitations'] = array_values($links);
        }
        if (strlen(Input::json($result)) > 262144) Input::bad('bibliography', 'bibliography_too_large');
        return $result;
    }

    /** Keyed by target and typed value so list reordering never transfers a citation. */
    public static function targets(string $title, array $values, array $type): array
    {
        $items = [];
        $add = static function (string $target, mixed $value, string $label) use (&$items): void {
            if ($value !== '' && $value !== null && $value !== []) {
                $items[Input::json([$target, $value])] = compact('target', 'value', 'label');
            }
        };
        $add('title', $title, '标题');
        $add('image', $values['image'] ?? null, '封面');
        foreach (EntryFields::strings($values, 'aliases') as $alias) $add('aliases', $alias, '别名「'.$alias.'」');
        foreach (KeywordTags::read($values) as $tag) $add('tags', $tag['label'], '关键词「'.$tag['label'].'」');
        foreach ($type['publicFields'] as $key) {
            $add('extra.'.$key, $values['extra'][$key] ?? null, $type['fieldSchema']['properties'][$key]['title'] ?? $key);
        }
        return $items;
    }

    public static function links(array $targets, array $links, bool $editing = false): array
    {
        $result = [];
        foreach ($links as $link) {
            $item = $targets[Input::json([$link['target'], $link['value']])] ?? null;
            if ($editing) {
                $result[] = $link + ['active' => $item !== null, 'label' => $item['label'] ?? $link['target']];
            } elseif ($item) {
                $result[] = ['key' => $link['key'], 'target' => $link['target'], 'label' => $item['label']];
            }
        }
        return $result;
    }

    public static function published(array $snapshot, ?array $type): array
    {
        $links = [];
        if ($type && !empty($snapshot['fieldCitations'])) {
            $values = Metadata::read($snapshot['content']) ?? [];
            $links = self::links(self::targets($snapshot['title'], $values, $type), $snapshot['fieldCitations']);
        }
        $used = array_fill_keys([...($snapshot['citedKeys'] ?? []), ...array_column($links, 'key')], true);
        $items = array_filter($snapshot['bibliography'] ?? [], static fn ($item) => isset($used[$item['key']]));
        return ['bibliography' => array_values($items), 'fieldCitations' => $links];
    }

    /** Three-way merge by citation key and individual field association, never by display number. */
    public static function merge(array $base, array $mine, array $head, callable $choose, array &$conflicts): array
    {
        $result = [];
        foreach (self::FIELDS as $field) {
            if (!isset($base[$field]) && !isset($mine[$field]) && !isset($head[$field])) continue;
            $maps = [];
            foreach ([$base, $mine, $head] as $snapshot) {
                $map = [];
                foreach ($snapshot[$field] ?? [] as $row) {
                    $index = $field === 'bibliography' ? $row['key'] : Input::json([$row['target'], $row['value'], $row['key']]);
                    $map[$index] = $row;
                }
                $maps[] = $map;
            }
            [$old, $left, $right] = $maps;
            $result[$field] = [];
            $objects = [];
            foreach ($old + $right + $left as $k => $row) {
                $name = $field.'.'.$row['key'];
                $value = $choose($name, $old[$k] ?? null, $left[$k] ?? null, $right[$k] ?? null);
                if ($value === null) continue;
                if (isset($value['bangumi'])) {
                    if (isset($objects[$value['bangumi']])) $conflicts[] = $name;
                    $objects[$value['bangumi']] = true;
                }
                $result[$field][] = $value;
            }
        }
        return $result;
    }
}
