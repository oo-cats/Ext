<?php

declare(strict_types=1);

namespace Local\Ext\Style;

use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Posts\PostThemeParts;
use Local\Ext\Posts\PostThemeTarget;

final class PostThemeSource
{
    private const DEFAULTS = <<<'CSS'
        :where(.Post-main) { color: var(--ext-palette-text, var(--text-color)); }
        :where(.Post-body) { background-color: var(--ext-palette-surface, transparent); }
        :where(.Post-header) { background-color: var(--ext-palette-header, transparent); }
        :where(.PostUser-name a) { color: var(--ext-palette-heading, var(--text-color)); }
        :where(.PostMeta > .Button, .PostEdited) { color: var(--ext-palette-heading, var(--muted-color)); }
        :where(.Post-body > :is(h1,h2,h3,h4,h5,h6)) { color: var(--ext-palette-heading, var(--heading-color, var(--text-color))); }
        :where(.Post-body a:not(.Button,.ExtWiki-card,.ExtAttachments-postDocument)) { color: var(--ext-palette-link, var(--link-color)); }
        :where(.Post-footer) { color: var(--ext-palette-muted, var(--muted-color)); }
        CSS;

    public static function normalize(array $input, string $name): array
    {
        Input::fields($input, ['name', 'targetKey', 'cssSource', 'assets', 'layers', 'variants', 'revision']);
        $variants = Input::object($input['variants'] ?? [], 'variants');
        foreach ($variants as $key => &$scope) {
            Input::typeKey($key, 'variants/'.$key);
            if (!PostThemeTarget::supportsVariant($key)) {
                Input::bad('variants/'.$key);
            }
            try {
                $scope = Input::object($scope, 'design');
                Input::fields($scope, ['cssSource', 'assets', 'layers'], ['cssSource']);
                $scope = self::normalizeScope($scope);
            } catch (ApiError $error) {
                throw self::variantError($key, $error);
            }
        }
        unset($scope);

        return ['name' => $name, 'targetKey' => PostThemeTarget::KEY] + self::normalizeScope($input)
            + ($variants === [] ? [] : ['variants' => $variants]);
    }

    private static function normalizeScope(array $input): array
    {
        $source = $input['cssSource'] ?? null;
        if (!is_string($source) || !mb_check_encoding($source, 'UTF-8')) {
            Input::bad('cssSource');
        }
        if (strlen($source) > ThemeCss::MAX_BYTES) {
            Input::bad('cssSource', 'style_sheet_too_large');
        }

        $assets = Input::object($input['assets'] ?? [], 'assets');
        if (count($assets) > 24) {
            Input::bad('assets');
        }
        foreach ($assets as $alias => $id) {
            self::key($alias, 'assets');
            if (!is_string($id) || !preg_match('/^[0-9a-f]{32}$/D', $id)) {
                Input::bad('assets/'.$alias);
            }
        }

        $layers = Input::list($input['layers'] ?? [], 'layers', 16);
        $keys = [];
        foreach ($layers as $index => &$layer) {
            $field = 'layers/'.$index;
            $layer = Input::object($layer, $field);
            Input::fields($layer, ['key', 'part'], ['key', 'part']);
            $key = self::key($layer['key'], $field.'/key');
            if (isset($keys[$key])) {
                Input::bad($field.'/key');
            }
            $keys[$key] = true;
            $layer = ['key' => $key, 'part' => Input::option($layer['part'], $field.'/part', PostThemeParts::LAYERS)];
        }
        unset($layer);

        return ['cssSource' => $source, 'assets' => (object) $assets, 'layers' => $layers];
    }

    public static function compile(array $design, string $id, array $imageUrls, ?string $variant = null): string
    {
        try {
            $css = ThemeCss::compile($design['cssSource'], $id, $imageUrls, self::DEFAULTS, $variant,
                $id !== 'preview' && !empty($design['variants']));
            if (strlen($css) > 60000) {
                Input::bad('cssSource', 'style_sheet_too_large');
            }
        } catch (ApiError $error) {
            throw $variant === null ? $error : self::variantError($variant, $error);
        }

        return $css;
    }

    private static function variantError(string $variant, ApiError $error): ApiError
    {
        $pointer = $error->pointer === '/design' ? '' : $error->pointer;

        return new ApiError($error->reason, $error->status, '/variants/'.$variant.$pointer,
            $error->meta + ['variant' => $variant]);
    }

    private static function key(mixed $value, string $field): string
    {
        if (!is_string($value) || !preg_match('/^[a-z][a-z0-9-]{0,31}$/D', $value)) {
            Input::bad($field);
        }

        return $value;
    }
}
