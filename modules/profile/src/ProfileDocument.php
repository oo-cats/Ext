<?php

declare(strict_types=1);

namespace Local\Ext\Profile;

use Local\Ext\Common\Input;
use Local\Ext\Style\ShowcaseColors;
use Local\Ext\Wiki\Collection;

final class ProfileDocument
{
    public const PALETTES = ['forum', 'forest', 'ocean', 'sakura', 'amber', 'custom'];
    public const LIMIT = 12;
    public const TAB_LIMIT = 8;
    public const BACKGROUND_MAX_BYTES = 1048576;
    public const PRESETS = ['classic', 'editorial', 'sidebar'];
    public const RATIOS = ['single', 'equal', 'leading', 'trailing'];

    private const PUBLIC_LINKS = ['posts', 'discussions'];
    private const PUBLIC_PAGES = ['posts', 'discussions', 'likes', 'mentions'];
    private const OWNER_PAGES = ['settings', 'security'];
    private const DEFAULT_FRAME = ['kind' => 'flarum', 'publicLinks' => self::PUBLIC_LINKS];
    private const ARTWORK = ['coast', 'stars'];

    public static function defaults(): array
    {
        return ['visibility' => 'public', 'palette' => 'forum', 'cover' => null, 'frame' => self::DEFAULT_FRAME, 'cards' => [[
            'id' => '561fdcc8-6cb8-4362-9559-c9e73dd7ba21', 'type' => 'recent', 'title' => '近期发帖',
            'width' => 'full', 'visibility' => 'public', 'palette' => 'forum', 'config' => ['count' => 4],
        ]]];
    }

    public static function stored(?string $value): array
    {
        return $value === null ? self::defaults() : Input::decode($value) + ['frame' => self::DEFAULT_FRAME];
    }

    public static function normalize(mixed $value): array
    {
        $input = Input::object($value, 'profile');
        $fields = ['visibility', 'palette', 'cover', 'cards'];
        Input::fields($input, [...$fields, 'customPalette', 'layout', 'appearance', 'frame', 'tabs', 'navigation'], $fields);
        $cards = [];
        foreach (Input::list($input['cards'], 'cards', self::LIMIT) as $index => $value) {
            $field = 'cards/'.$index;
            $card = Input::object($value, $field);
            $keys = ['id', 'type', 'title', 'width', 'visibility', 'palette'];
            Input::fields($card, [...$keys, 'config', 'content', 'customPalette', 'templateKey', 'templateVersion', 'styleVersionId', 'styleAppearance'],
                ($card['type'] ?? null) === Templates::CUSTOM_TYPE ? $keys : [...$keys, 'config']);
            $id = Input::requestId($card['id']);
            if (isset($cards[$id])) {
                Input::bad($field.'/id', 'duplicate_showcase');
            }
            $type = Input::option($card['type'], $field.'/type', array_keys(Templates::cardTypes()));
            $config = array_key_exists('config', $card) ? $card['config'] : [];
            $cards[$id] = [
                'id' => $id, 'type' => $type,
                'title' => trim(Input::text($card['title'], $field.'/title', 64)),
                'width' => Input::option($card['width'], $field.'/width', ['half', 'full']),
                'visibility' => Input::option($card['visibility'], $field.'/visibility', ['public', 'private']),
                'palette' => Input::option($card['palette'], $field.'/palette', self::PALETTES),
                'config' => self::config($type, Input::object($config, $field.'/config'), $field.'/config'),
                'templateKey' => Templates::checked($type, $card['templateKey'] ?? null, $field.'/templateKey'),
                'styleVersionId' => isset($card['styleVersionId']) ? Input::id($card['styleVersionId'], $field.'/styleVersionId') : null,
            ];
            if (isset($card['templateVersion'])) {
                $version = Input::integer($card['templateVersion'], $field.'/templateVersion');
                if ($cards[$id]['templateKey'] !== Templates::defaultKey($type)) {
                    $cards[$id]['templateVersion'] = $version;
                } elseif ($version !== Templates::VERSION) {
                    Input::bad($field.'/templateVersion');
                }
            }
            if (array_key_exists('content', $card)) {
                $content = ShowcaseContent::normalize($card['content'], $field.'/content');
                if ($content !== []) {
                    $cards[$id]['content'] = $content;
                }
            }
            if ($cards[$id]['palette'] === 'custom') {
                $cards[$id]['customPalette'] = CustomPalette::normalize($card['customPalette'] ?? null, $field.'/customPalette', false);
            }
            if (isset($card['styleAppearance'])) {
                $path = $field.'/styleAppearance';
                if ($cards[$id]['styleVersionId'] === null) {
                    Input::bad($path, 'style_color_unavailable');
                }
                $appearance = self::styleAppearance($card['styleAppearance'], $path);
                if ($appearance !== []) {
                    $cards[$id]['styleAppearance'] = $appearance;
                }
            }
        }

        $profile = [
            'visibility' => Input::option($input['visibility'], 'visibility', ['public', 'private']),
            'palette' => Input::option($input['palette'], 'palette', self::PALETTES),
            'cover' => $input['cover'] === null ? null : self::file($input['cover'], 'cover'),
            'cards' => array_values($cards),
            'frame' => array_key_exists('frame', $input) ? self::frame($input['frame']) : self::DEFAULT_FRAME,
        ];
        if ($profile['palette'] === 'custom') {
            $profile['customPalette'] = CustomPalette::normalize($input['customPalette'] ?? null, 'customPalette', true);
        }
        $placed = $tabs = [];
        $tabList = Input::list($input['tabs'] ?? [], 'tabs', self::TAB_LIMIT);
        if ($tabList !== [] || isset($input['layout'])) {
            $profile['layout'] = self::layout($input['layout'] ?? null, $cards, $placed, 'layout');
        }
        foreach ($tabList as $index => $value) {
            $path = 'tabs/'.$index;
            $tab = Input::object($value, $path);
            $keys = ['id', 'title', 'visibility', 'layout'];
            Input::fields($tab, $keys, $keys);
            $id = Input::requestId($tab['id']);
            if (isset($tabs[$id])) {
                Input::bad($path.'/id');
            }
            $tabs[$id] = ['id' => $id, 'title' => trim(Input::text($tab['title'], $path.'/title', 32)),
                'visibility' => Input::option($tab['visibility'], $path.'/visibility', ['public', 'private']),
                'layout' => self::layout($tab['layout'], $cards, $placed, $path.'/layout')];
        }
        if (isset($profile['layout']) && count($placed) !== count($cards)) {
            Input::bad('layout/sections');
        }
        if ($tabs !== []) {
            $profile['tabs'] = array_values($tabs);
        }
        if (array_key_exists('navigation', $input)) {
            $profile['navigation'] = self::normalizeNavigation($input['navigation'], $tabs);
            unset($profile['frame']['publicLinks']);
        }
        if (isset($input['appearance'])) {
            $appearance = Input::object($input['appearance'], 'appearance');
            Input::fields($appearance, ['radius', 'gap', 'hero', 'background', 'coverArt']);
            $profile['appearance'] = [];
            if (array_key_exists('radius', $appearance)) {
                $profile['appearance']['radius'] = Input::integer($appearance['radius'], 'appearance/radius', 0, 24);
            }
            if (array_key_exists('gap', $appearance)) {
                $profile['appearance']['gap'] = Input::integer($appearance['gap'], 'appearance/gap', 8, 32);
            }
            if (isset($appearance['hero'])) {
                $profile['appearance']['hero'] = self::hero($appearance['hero']);
            }
            if (isset($appearance['coverArt'])) {
                if ($profile['cover'] !== null) {
                    Input::bad('appearance/coverArt');
                }
                $profile['appearance']['coverArt'] = Input::option($appearance['coverArt'], 'appearance/coverArt', self::ARTWORK);
            }
            if (array_key_exists('background', $appearance)) {
                $path = 'appearance/background';
                $background = Input::object($appearance['background'], $path);
                if (array_key_exists('art', $background)) {
                    Input::fields($background, ['art']);
                    $profile['appearance']['background'] = ['art' => Input::option($background['art'], $path.'/art', self::ARTWORK)];
                } else {
                    Input::fields($background, ['imageId'], ['imageId']);
                    $profile['appearance']['background'] = ['imageId' => self::file($background['imageId'], $path.'/imageId')];
                }
            }
        }

        return $profile;
    }

    private static function hero(mixed $value): array
    {
        $path = 'appearance/hero';
        $hero = Input::object($value, $path);
        if (($hero['mode'] ?? null) === 'art') {
            Input::fields($hero, ['mode', 'art'], ['art']);
            return ['mode' => 'art', 'art' => Input::option($hero['art'], $path.'/art', self::ARTWORK)];
        }
        Input::fields($hero, ['mode', 'color', 'imageId', 'focus'], ['mode']);
        $mode = Input::option($hero['mode'], $path.'/mode', ['palette', 'color', 'image']);
        $result = ['mode' => $mode];
        if ($mode === 'color') {
            $result['color'] = CustomPalette::hex($hero['color'] ?? null, $path.'/color');
        }
        if ($mode === 'image') {
            $result['imageId'] = self::file($hero['imageId'] ?? null, $path.'/imageId');
            $focus = Input::object($hero['focus'] ?? [], $path.'/focus');
            Input::fields($focus, ['x', 'y']);
            $result['focus'] = [
                'x' => Input::integer($focus['x'] ?? 50, $path.'/focus/x', 0, 100),
                'y' => Input::integer($focus['y'] ?? 50, $path.'/focus/y', 0, 100),
            ];
        }

        return $result;
    }

    private static function styleAppearance(mixed $value, string $field): array
    {
        $input = Input::object($value, $field);
        Input::fields($input, ['scheme', 'colors']);
        $scheme = Input::option($input['scheme'] ?? 'home', $field.'/scheme', ['home', 'original']);
        $colors = Input::object($input['colors'] ?? [], $field.'/colors');
        if (count($colors) > ShowcaseColors::LIMIT) {
            Input::bad($field.'/colors');
        }
        foreach ($colors as $id => &$color) {
            $path = $field.'/colors/'.$id;
            ShowcaseColors::id($id, $path);
            $color = CustomPalette::hex($color, $path);
        }
        unset($color);
        ksort($colors);

        return ($scheme === 'original' ? ['scheme' => $scheme] : []) + ($colors === [] ? [] : ['colors' => $colors]);
    }

    private static function frame(mixed $value): array
    {
        $input = Input::object($value, 'frame');
        $fields = ['kind', 'publicLinks'];
        Input::fields($input, $fields, ['kind']);
        $kind = Input::option($input['kind'], 'frame/kind', ['flarum', 'showcase']);
        if (!array_key_exists('publicLinks', $input)) {
            return ['kind' => $kind];
        }
        $links = Input::list($input['publicLinks'], 'frame/publicLinks', count(self::PUBLIC_LINKS));
        foreach ($links as $index => $link) {
            Input::option($link, 'frame/publicLinks/'.$index, self::PUBLIC_LINKS);
        }

        return ['kind' => $kind, 'publicLinks' => array_values(array_intersect(self::PUBLIC_LINKS, $links))];
    }

    private static function normalizeNavigation(mixed $value, array $tabs): array
    {
        $input = Input::object($value, 'navigation');
        Input::fields($input, ['items'], ['items']);
        $allowed = array_fill_keys([...self::PUBLIC_PAGES, ...self::OWNER_PAGES], true);
        foreach (array_keys($tabs) as $id) {
            $allowed['tab:'.$id] = true;
        }
        $items = [];
        foreach (Input::list($input['items'], 'navigation/items', count($allowed)) as $index => $key) {
            if (!is_string($key) || !isset($allowed[$key]) || isset($items[$key])) {
                Input::bad('navigation/items/'.$index);
            }
            $items[$key] = true;
        }

        return ['items' => array_keys($items)];
    }

    public static function navigation(array $profile, bool $owner): array
    {
        $tabKeys = [];
        foreach ($profile['tabs'] ?? [] as $tab) {
            if ($owner || $tab['visibility'] === 'public') {
                $tabKeys[] = 'tab:'.$tab['id'];
            }
        }
        $allowed = [...self::PUBLIC_PAGES, ...$tabKeys, ...($owner ? self::OWNER_PAGES : [])];
        $items = $profile['navigation']['items'] ?? [
            ...($profile['frame']['publicLinks'] ?? self::PUBLIC_LINKS), 'likes', 'mentions', ...$tabKeys, ...self::OWNER_PAGES,
        ];

        return ['items' => array_values(array_intersect($items, $allowed))];
    }

    public static function visible(array $profile, bool $owner): ?array
    {
        if (!$owner && $profile['visibility'] !== 'public') {
            return null;
        }
        $profile['navigation'] = self::navigation($profile, $owner);
        if ($owner) {
            return $profile;
        }
        $private = [];
        if (isset($profile['tabs'])) {
            $profile['tabs'] = array_values(array_filter($profile['tabs'], static function (array $tab) use (&$private): bool {
                if ($tab['visibility'] === 'public') {
                    return true;
                }
                $private += self::cardIds($tab['layout']);

                return false;
            }));
        }
        $profile['cards'] = array_values(array_filter($profile['cards'], static fn (array $card): bool =>
            $card['visibility'] === 'public' && !isset($private[$card['id']])));
        $visible = array_fill_keys(array_column($profile['cards'], 'id'), true);
        if (isset($profile['layout'])) {
            $profile['layout'] = self::filterLayout($profile['layout'], $visible);
            foreach ($profile['tabs'] ?? [] as $index => $tab) {
                $profile['tabs'][$index]['layout'] = self::filterLayout($tab['layout'], $visible);
            }
        }

        return $profile;
    }

    public static function tabSummaries(array $profile, bool $owner): array
    {
        $summaries = [];
        foreach ($profile['tabs'] ?? [] as $tab) {
            if ($owner || $tab['visibility'] === 'public') {
                $summaries[] = ['id' => $tab['id'], 'title' => $tab['title']];
            }
        }

        return $summaries;
    }

    public static function page(array $profile, ?string $tabId): ?array
    {
        $tabs = $profile['tabs'] ?? [];
        if ($tabId !== null) {
            $tab = array_column($tabs, null, 'id')[$tabId] ?? null;
            if ($tab === null) {
                return null;
            }
            $profile['layout'] = $tab['layout'];
            $profile['tab'] = ['id' => $tab['id'], 'title' => $tab['title']];
        }
        if (isset($profile['layout'], $profile['tabs'])) {
            $ids = self::cardIds($profile['layout']);
            $profile['cards'] = array_values(array_filter($profile['cards'], static fn (array $card): bool => isset($ids[$card['id']])));
        }
        if ($tabs !== []) {
            $profile['tabs'] = self::tabSummaries($profile, true);
        } else {
            unset($profile['tabs']);
        }

        return self::renderedFrame($profile);
    }

    public static function renderedFrame(array $profile): array
    {
        if ($profile['frame']['kind'] === 'flarum') {
            $profile['cover'] = null;
            unset($profile['appearance']['coverArt']);
        } else {
            unset($profile['appearance']['hero']);
        }

        return $profile;
    }

    private static function cardIds(array $layout): array
    {
        $ids = [];
        foreach ($layout['sections'] as $section) {
            foreach ($section['columns'] as $column) {
                $ids += array_fill_keys($column, true);
            }
        }

        return $ids;
    }

    private static function filterLayout(array $layout, array $visible): array
    {
        foreach ($layout['sections'] as &$section) {
            $section['columns'] = array_map(static fn (array $column): array => array_values(array_filter(
                $column, static fn (string $id): bool => isset($visible[$id])
            )), $section['columns']);
        }

        return $layout;
    }

    private static function layout(mixed $value, array $cards, array &$placed, string $field): array
    {
        $layout = Input::object($value, $field);
        Input::fields($layout, ['preset', 'sections'], ['preset', 'sections']);
        $preset = Input::option($layout['preset'], $field.'/preset', self::PRESETS);
        $sections = [];
        foreach (Input::list($layout['sections'], $field.'/sections', self::LIMIT) as $index => $value) {
            $path = $field.'/sections/'.$index;
            $section = Input::object($value, $path);
            Input::fields($section, ['id', 'ratio', 'columns'], ['id', 'ratio', 'columns']);
            $id = Input::requestId($section['id']);
            if (isset($sections[$id])) {
                Input::bad($path.'/id');
            }
            $ratio = Input::option($section['ratio'], $path.'/ratio', self::RATIOS);
            $columns = Input::list($section['columns'], $path.'/columns', 2);
            if (count($columns) !== ($ratio === 'single' ? 1 : 2)) {
                Input::bad($path.'/columns');
            }
            foreach ($columns as $column => &$ids) {
                $columnPath = $path.'/columns/'.$column;
                $ids = Input::list($ids, $columnPath, self::LIMIT);
                foreach ($ids as &$cardId) {
                    $cardId = Input::requestId($cardId);
                    if (!isset($cards[$cardId]) || isset($placed[$cardId])) {
                        Input::bad($columnPath);
                    }
                    $placed[$cardId] = true;
                }
                unset($cardId);
            }
            unset($ids);
            $sections[$id] = compact('id', 'ratio', 'columns');
        }
        if ($sections === []) {
            Input::bad($field.'/sections');
        }

        return ['preset' => $preset, 'sections' => array_values($sections)];
    }

    public static function images(?array $profile): array
    {
        if ($profile === null) {
            return [];
        }
        $images = $profile['cover'] === null ? [] : [$profile['cover']];
        foreach (['hero', 'background'] as $slot) {
            if (isset($profile['appearance'][$slot]['imageId'])) {
                $images[] = $profile['appearance'][$slot]['imageId'];
            }
        }
        foreach ($profile['cards'] as $card) {
            if ($card['type'] === 'gallery') {
                array_push($images, ...$card['config']['images']);
            }
        }

        return array_values(array_unique($images));
    }

    private static function config(string $type, array $config, string $field): array
    {
        if ($type === Templates::CUSTOM_TYPE) {
            Input::fields($config, []);

            return [];
        }
        if ($type === Templates::WIKI_COLLECTION) {
            Input::fields($config, ['scope', 'count']);

            return [
                'scope' => Input::option($config['scope'] ?? Collection::FAVORITES, $field.'/scope', Collection::SHOWCASE_SCOPES),
                'count' => Input::integer($config['count'] ?? Templates::COLLECTION_COUNT, $field.'/count', 1, Templates::COLLECTION_LIMIT),
            ];
        }
        if ($type === Templates::ANIME_GRID) {
            Input::fields($config, ['slots']);
            $slots = [];
            foreach (Input::list($config['slots'] ?? [], $field.'/slots', count(Templates::ANIME_GRID_LABELS)) as $index => $value) {
                $path = $field.'/slots/'.$index;
                $slot = Input::object($value, $path);
                Input::fields($slot, ['id', 'label']);
                $slots[] = [
                    'id' => isset($slot['id']) ? Input::id($slot['id'], $path.'/id') : null,
                    'label' => isset($slot['label']) ? trim(Input::text($slot['label'], $path.'/label', Templates::ANIME_GRID_LABEL_LIMIT, true)) : null,
                ];
            }

            return ['slots' => $slots];
        }
        if ($type === 'bio') {
            Input::fields($config, ['text', 'links', 'fields'], ['text']);
            $links = [];
            foreach (Input::list($config['links'] ?? [], $field.'/links', 8) as $link) {
                $link = Input::object($link, $field.'/links');
                Input::fields($link, ['label', 'url'], ['label', 'url']);
                $url = Input::text($link['url'], $field.'/links/url', 300);
                if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
                    Input::bad($field.'/links/url');
                }
                $links[] = ['label' => Input::text($link['label'], $field.'/links/label', 64), 'url' => $url];
            }
            $fields = [];
            foreach (Input::list($config['fields'] ?? [], $field.'/fields', 8) as $row) {
                $row = Input::object($row, $field.'/fields');
                Input::fields($row, ['label', 'value'], ['label', 'value']);
                $fields[] = ['label' => Input::text($row['label'], $field.'/fields/label', 48),
                    'value' => Input::text($row['value'], $field.'/fields/value', 160)];
            }
            return ['text' => trim(Input::text($config['text'], $field.'/text', 2000, true)), 'links' => $links, 'fields' => $fields];
        }
        if ($type === 'gallery') {
            Input::fields($config, ['images', 'captions'], ['images']);
            $images = array_values(array_unique(array_map(static fn ($id) => self::file($id, $field.'/images'),
                Input::list($config['images'], $field.'/images', 9))));
            $captions = Input::object($config['captions'] ?? [], $field.'/captions');
            Input::fields($captions, $images);
            return ['images' => $images, 'captions' => (object) array_map(static fn ($text) => Input::text($text, $field.'/captions', 160, true), $captions)];
        }
        $fixed = in_array($type, ['wiki', 'music'], true);
        Input::fields($config, $fixed ? ['ids'] : ['source', 'ids', 'count', ...($type === 'recent' ? ['scope'] : [])]);
        $source = $fixed ? 'selected' : Input::option($config['source'] ?? 'recent', $field.'/source', ['recent', 'selected']);
        $ids = array_values(array_unique(array_map(static fn ($id) => Input::id($id, $field.'/ids'),
            Input::list($config['ids'] ?? [], $field.'/ids', 12))));
        return $fixed ? ['ids' => $ids] : ['source' => $source, 'ids' => $ids,
            'count' => Input::integer($config['count'] ?? 4, $field.'/count', 1, 8),
            ...($type === 'recent' ? ['scope' => Input::option($config['scope'] ?? 'all', $field.'/scope', ['all', 'topics', 'replies'])] : [])];
    }

    private static function file(mixed $id, string $field): string
    {
        if (!is_string($id) || !preg_match('/^[0-9a-f]{32}$/D', $id)) {
            Input::bad($field);
        }

        return $id;
    }
}
