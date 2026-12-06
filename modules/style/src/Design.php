<?php

declare(strict_types=1);

namespace Local\Ext\Style;

use Local\Ext\Common\Input;
use Local\Ext\Profile\CustomPalette;
use Local\Ext\Profile\ShowcaseTemplates;
use Local\Ext\Posts\PostThemeTarget;

final class Design
{
    public const FIELDS = ['name', 'targetKey', 'rules', 'palette', 'imageId', 'colorOptions', 'followPalette', 'cssSource',
        'assets', 'layers', 'variants', 'targetVersion', 'templateOptions'];

    public static function normalize(array $input, ?array $target = null): array
    {
        $key = Input::typeKey($input['targetKey'] ?? null, 'targetKey');
        $target ??= StyleTargets::builtin($key) ?? Input::bad('targetKey');
        $image = $input['imageId'] ?? null;
        if ($image !== null && (!is_string($image) || !preg_match('/^[0-9a-f]{32}$/D', $image))) {
            Input::bad('imageId');
        }

        $name = trim(Input::text($input['name'] ?? null, 'name', 80));
        if ($name === '') {
            Input::bad('name', 'required_field');
        }

        $postTheme = $key === PostThemeTarget::KEY;
        if (array_key_exists('cssSource', $input)) {
            if (!$postTheme) {
                Input::bad('cssSource');
            }

            return PostThemeSource::normalize($input, $name);
        }
        Input::fields($input, array_diff([...self::FIELDS, 'revision'], ['assets', 'layers', 'variants']));
        $options = [];
        if (isset($target['optionsSchema'])) {
            $options['targetVersion'] = $target['version'];
            $options['templateOptions'] = Input::schema(Input::object($input['templateOptions'] ?? [], 'templateOptions'),
                $target['optionsSchema'], 'templateOptions');
        } elseif (array_key_exists('templateOptions', $input)) {
            Input::bad('templateOptions');
        }
        $colors = ShowcaseColors::options($input['colorOptions'] ?? []);
        if ($postTheme && $colors !== []) {
            Input::bad('colorOptions');
        }
        $follow = array_key_exists('followPalette', $input) ? Input::flag($input['followPalette'], 'followPalette') : true;
        if ($colors !== []) {
            $options['colorOptions'] = array_values($colors);
        }
        if (!$follow && $colors !== []) {
            $options['followPalette'] = false;
        }

        return ['name' => $name, 'targetKey' => $key,
            'rules' => StyleSheet::normalize($input['rules'] ?? [], $target['parts'], $target['properties'] ?? null,
                $postTheme ? PostThemeTarget::acceptsValue(...) : null, $colors),
            'palette' => isset($input['palette']) ? CustomPalette::normalize($input['palette'], 'palette', false) : null,
            'imageId' => $image] + $options;
    }

    public static function openDraft(array $draft): array
    {
        if (isset($draft['cssSource'])) {
            $draft['assets'] = (object) $draft['assets'];
            foreach ($draft['variants'] ?? [] as $key => $variant) {
                $draft['variants'][$key]['assets'] = (object) $variant['assets'];
            }

            return $draft;
        }
        if (isset($draft['rules'])) {
            if ($draft['targetKey'] === PostThemeTarget::KEY) {
                $draft['rules'] = array_values(array_filter($draft['rules'], static fn (array $rule) => PostThemeTarget::supports($rule['part'])));
            }
            return $draft;
        }

        // Older drafts predate the rule editor. Published versions already
        // contain immutable CSS and do not need a conversion.
        $rules = [];
        $visual = ['radius' => 'border-radius', 'padding' => 'padding', 'borderWidth' => 'border-width',
            'fontSize' => 'font-size', 'align' => 'text-align'];
        foreach ($draft['parts'] ?? [] as $part => $values) {
            foreach ($values as $name => $value) {
                $rules[$part][$visual[$name]] = $value.($name === 'align' ? '' : 'px');
            }
        }
        foreach ($draft['css'] ?? [] as $part => $text) {
            foreach (explode(';', $text) as $declaration) {
                if ($declaration !== '') {
                    [$property, $value] = explode(':', $declaration, 2);
                    $rules[$part][$property] = $value;
                }
            }
        }
        unset($draft['parts'], $draft['css']);
        $draft['rules'] = [];
        foreach ($rules as $part => $style) {
            $draft['rules'][] = ['part' => $part, 'device' => 'base', 'mode' => 'all', 'state' => '', 'style' => $style];
        }

        return self::normalize($draft);
    }

    public static function preview(array $design, ?array $target): array
    {
        if (isset($design['cssSource'])) {
            $variants = array_map(static fn (array $scope) => ['layers' => $scope['layers']], $design['variants'] ?? []);

            return ['name' => $design['name'], 'targetKey' => PostThemeTarget::KEY,
                'targetVersion' => PostThemeTarget::VERSION, 'layers' => $design['layers']]
                + ($variants === [] ? [] : ['variants' => $variants]);
        }
        $target ??= Input::bad('targetKey');

        $colors = ShowcaseColors::publishedOptions($design['colorOptions'] ?? [], $design['rules']);
        $fixedPalette = ($design['followPalette'] ?? true) === false && isset($design['palette']);

        return array_intersect_key($design, array_flip(['name', 'targetKey', 'palette', 'imageId']))
            + ['targetVersion' => $design['targetKey'] === PostThemeTarget::KEY ? PostThemeTarget::RULES_VERSION : $target['version']]
            + (isset($target['optionsSchema'])
                ? ['templateOptions' => (object) ShowcaseTemplates::options($target, $design['templateOptions'] ?? [])] : [])
            + ($colors === [] ? [] : ['colorOptions' => $colors])
            + ($fixedPalette && in_array(true, array_column($colors, 'followHome'), true) ? ['followPalette' => false] : []);
    }

    public static function compile(array $design, string $id, ?string $imageUrl, array $imageUrls = []): string
    {
        if (isset($design['cssSource'])) {
            return PostThemeSource::compile($design, $id, $imageUrls);
        }
        if ($design['targetKey'] === PostThemeTarget::KEY) {
            return PostThemeTarget::compile($design, $id, $imageUrl);
        }
        $host = '.ExtProfile-card[data-style-version="'.$id.'"]';
        $background = $imageUrl === null ? '' : '.ExtProfile '.$host.'{--ext-showcase-image:url('
            .json_encode($imageUrl, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
            .');background-image:var(--ext-showcase-image);background-size:cover}'."\n";

        $rules = empty($design['colorOptions']) ? $design['rules'] : ShowcaseColors::paintRules($design['rules']);
        return $background.StyleSheet::compile($rules, $host);
    }
}
