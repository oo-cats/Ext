<?php

declare(strict_types=1);

namespace Local\Ext\Style;

use Local\Ext\Common\Input;
use Local\Ext\Profile\CustomPalette;

final class ShowcaseColors
{
    public const LIMIT = 6;
    public const EFFECTS = [
        'line' => ['property' => 'border-color', 'parts' => ['frame', 'header']],
        'wash' => ['property' => 'background-color', 'parts' => ['header']],
        'stripes' => ['property' => 'background-image', 'parts' => ['frame', 'header']],
        'dots' => ['property' => 'background-image', 'parts' => ['frame', 'header']],
    ];

    public static function options(mixed $input): array
    {
        $options = $names = [];
        foreach (Input::list($input, 'colorOptions', self::LIMIT) as $index => $value) {
            $field = 'colorOptions/'.$index;
            $row = Input::object($value, $field);
            $fields = ['id', 'label', 'light', 'dark', 'followHome', 'editable'];
            Input::fields($row, $fields, $fields);
            $id = self::id($row['id'], $field.'/id');
            $label = trim(Input::text($row['label'], $field.'/label', 24));
            if (isset($options[$id]) || isset($names[$label])) {
                Input::bad($field.'/label', 'style_color_duplicate');
            }
            $names[$label] = true;
            $options[$id] = ['id' => $id, 'label' => $label,
                'light' => CustomPalette::hex($row['light'], $field.'/light'),
                'dark' => CustomPalette::hex($row['dark'], $field.'/dark'),
                'followHome' => Input::flag($row['followHome'], $field.'/followHome'),
                'editable' => Input::flag($row['editable'], $field.'/editable')];
        }

        return $options;
    }

    public static function id(mixed $value, string $field): string
    {
        if (!is_string($value) || !preg_match('/^c[0-9a-f]{8}$/D', $value)) {
            Input::bad($field);
        }

        return $value;
    }

    public static function binding(string $value): ?array
    {
        if (!preg_match('/^var\(--ext-showcase-(line|wash|stripes|dots)-(c[0-9a-f]{8})\)$/D', $value, $match)) {
            return null;
        }

        return [$match[1], $match[2]];
    }

    public static function publishedOptions(array $options, array $rules): array
    {
        if ($options === []) {
            return [];
        }
        $used = [];
        foreach ($rules as $rule) {
            foreach ($rule['style'] as $value) {
                if ($binding = self::binding($value)) {
                    $used[$binding[1]] = true;
                }
            }
        }

        return array_values(array_filter($options, static fn ($option) => isset($used[$option['id']])));
    }

    public static function paintRules(array $rules): array
    {
        foreach ($rules as &$rule) {
            foreach ($rule['style'] as $property => $value) {
                if (!($binding = self::binding($value))) {
                    continue;
                }
                [$effect, $id] = $binding;
                $color = 'var(--ext-showcase-color-'.$id.')';
                $tint = 'color-mix(in srgb, '.$color.' 12%, transparent)';
                $image = $rule['part'] === 'frame' ? ',var(--ext-showcase-image,none)' : '';
                $rule['style'][$property] = match ($effect) {
                    'line' => $color,
                    'wash' => 'color-mix(in srgb, '.$color.' 14%, light-dark(#fbfcfe,#1b212b))',
                    'stripes' => 'repeating-linear-gradient(135deg,transparent 0 5px,'.$tint.' 5px 6px)'.$image,
                    'dots' => 'radial-gradient(circle at 2px 2px,'.$tint.' 1px,transparent 1.5px)'.$image,
                };
                if ($effect === 'wash') {
                    $rule['style']['color'] ??= 'light-dark(#202732,#f2f5fa)';
                } elseif ($effect === 'dots') {
                    $rule['style']['background-size'] ??= '6px 6px'.($image === '' ? '' : ',cover');
                } elseif ($effect === 'stripes') {
                    $rule['style']['background-size'] ??= $image === '' ? 'auto' : 'auto,cover';
                }
            }
        }
        unset($rule);

        return $rules;
    }
}
