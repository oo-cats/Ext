<?php

declare(strict_types=1);

namespace Local\Ext\Profile;

use Local\Ext\Common\Input;

final class CustomPalette
{
    private const MODES = ['light', 'dark'];
    private const CARD_ROLES = ['surface', 'header', 'heading', 'text', 'muted', 'link', 'border'];
    private const BACKGROUNDS = ['pageText' => 'page', 'heading' => 'header', 'text' => 'surface', 'muted' => 'surface', 'link' => 'surface'];

    public static function normalize(mixed $value, string $field, bool $page): array
    {
        $palette = Input::object($value, $field);
        $keys = ['primary', 'version', ...self::MODES];
        Input::fields($palette, $keys, $keys);
        $result = ['primary' => self::hex($palette['primary'], $field.'/primary'),
            'version' => Input::integer($palette['version'], $field.'/version', 1, 1)];
        $roles = $page ? ['page', 'pageText', ...self::CARD_ROLES] : self::CARD_ROLES;
        foreach (self::MODES as $mode) {
            $path = $field.'/'.$mode;
            $variant = Input::object($palette[$mode], $path);
            Input::fields($variant, ['colors', 'locked'], ['colors', 'locked']);
            $colors = Input::object($variant['colors'], $path.'/colors');
            Input::fields($colors, $roles, $roles);
            $locked = [];
            foreach (Input::list($variant['locked'], $path.'/locked', count($roles)) as $role) {
                $locked[] = Input::option($role, $path.'/locked', $roles);
            }
            $normalized = [];
            foreach ($roles as $role) {
                $normalized[$role] = self::hex($colors[$role], $path.'/colors/'.$role);
            }
            $result[$mode] = ['colors' => $normalized, 'locked' => array_values(array_intersect($roles, $locked))];
        }

        return $result;
    }

    public static function firstContrastIssue(array $palette, array $additionalBackgrounds = []): ?array
    {
        foreach (self::MODES as $mode) {
            $colors = $palette[$mode]['colors'];
            foreach (self::BACKGROUNDS as $role => $background) {
                if (!isset($colors[$role])) {
                    continue;
                }
                $text = self::luminance($colors[$role]);
                foreach ([$background, ...($additionalBackgrounds[$role] ?? [])] as $surface) {
                    $base = self::luminance($colors[$surface]);
                    $ratio = (max($text, $base) + .05) / (min($text, $base) + .05);
                    if ($ratio < 4.5) {
                        return ['mode' => $mode, 'role' => $role, 'background' => $surface, 'ratio' => $ratio];
                    }
                }
            }
        }

        return null;
    }

    public static function hex(mixed $value, string $field): string
    {
        if (!is_string($value) || !preg_match('/^#[0-9a-f]{6}$/iD', $value)) {
            Input::bad($field);
        }

        return strtolower($value);
    }

    private static function luminance(string $color): float
    {
        [$r, $g, $b] = array_map(static function (string $part): float {
            $channel = hexdec($part) / 255;
            return $channel <= .04045 ? $channel / 12.92 : (($channel + .055) / 1.055) ** 2.4;
        }, str_split(substr($color, 1), 2));

        return .2126 * $r + .7152 * $g + .0722 * $b;
    }
}
