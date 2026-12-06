<?php

declare(strict_types=1);

namespace Local\Ext\Profile;

use Flarum\Http\UrlGenerator;
use Flarum\User\User;
use Local\Ext\Attachments\Attachments;
use Local\Ext\Common\Input;

final readonly class ShowcaseContent
{
    public function __construct(private Attachments $files, private Showcases $showcases, private UrlGenerator $url) {}

    public static function normalize(mixed $value, string $field): array
    {
        $content = Input::object($value, $field);
        if (count($content) > ShowcaseTemplateDraft::MAX_CONTENT_FIELDS) {
            Input::bad($field);
        }
        $normalized = [];
        foreach ($content as $key => $value) {
            $path = $field.'/'.$key;
            if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,39}$/D', (string) $key)
                || in_array($key, ['constructor', 'prototype'], true)) {
                Input::bad($path);
            }
            $items = [];
            foreach (Input::list($value, $path, ShowcaseTemplateDraft::MAX_CONTENT_ITEMS) as $index => $item) {
                $itemPath = $path.'/'.$index;
                if (is_array($item)) {
                    Input::fields($item, ['id', 'caption'], ['id']);
                    $id = $item['id'];
                    if (!is_string($id) || !preg_match('/^[0-9a-f]{32}$/D', $id)) {
                        Input::bad($itemPath.'/id');
                    }
                    $caption = trim(Input::text($item['caption'] ?? '', $itemPath.'/caption', 100, true));
                    $entry = ['id' => $id, 'caption' => $caption];
                } else {
                    $id = Input::id($item, $itemPath);
                    $entry = $id;
                }
                if (isset($items[$id])) {
                    Input::bad($itemPath, 'duplicate_showcase_selection');
                }
                $items[$id] = $entry;
            }
            $normalized[$key] = array_values($items);
        }

        return $normalized;
    }

    public function check(User $owner, array $cards, array $targets, array $previous): void
    {
        $images = $posts = [];
        foreach ($cards as $index => $card) {
            $old = $previous[$card['id']] ?? [];
            $sameTemplate = $old !== [] && Templates::identity($old) === Templates::identity($card);
            $fields = $targets[$index]['contentFields'] ?? [];
            foreach ($card['content'] ?? [] as $key => $items) {
                $path = 'cards/'.$index.'/content/'.$key;
                $oldItems = $sameTemplate ? ($old['content'][$key] ?? []) : [];
                if (!isset($fields[$key])) {
                    if ($sameTemplate && isset($old['content'][$key]) && $items === $oldItems) {
                        continue;
                    }
                    Input::bad($path, 'showcase_content_field_unavailable');
                }
                $field = $fields[$key];
                if (count($items) > $field['maxItems']) {
                    Input::bad($path, 'showcase_content_limit');
                }
                $retained = array_fill_keys(array_map(self::id(...), $oldItems), true);
                foreach ($items as $position => $item) {
                    $itemPath = $path.'/'.$position;
                    if ($field['type'] === 'images') {
                        if (!is_array($item) || (!$field['captions'] && $item['caption'] !== '')) {
                            Input::bad($itemPath);
                        }
                        if (!isset($retained[$item['id']])) {
                            $images[$item['id']] ??= $itemPath;
                        }
                    } else {
                        if (!is_string($item)) {
                            Input::bad($itemPath);
                        }
                        if (!isset($retained[$item])) {
                            $posts[] = [$item, $field['scope'], $itemPath];
                        }
                    }
                }
            }
        }

        $availableImages = $this->images((int) $owner->id, array_keys($images));
        foreach ($images as $id => $path) {
            if (!isset($availableImages[$id])) {
                Input::bad($path, 'showcase_image_unavailable');
            }
        }
        $availablePosts = $this->showcases->ownPostChoices($owner, (int) $owner->id, array_unique(array_column($posts, 0)));
        foreach ($posts as [$id, $scope, $path]) {
            if (!isset($availablePosts[$id]) || !self::postInScope((int) $availablePosts[$id], $scope)) {
                Input::bad($path, 'showcase_post_unavailable');
            }
        }
    }

    public function project(array $cards, array $targets, User $viewer, int $owner): array
    {
        $content = [];
        foreach ($cards as $index => $card) {
            foreach ($targets[$index]['contentFields'] ?? [] as $key => $field) {
                $content[$index][$key] = array_values(array_filter($card['content'][$key] ?? [],
                    static fn ($item) => is_array($item) === ($field['type'] === 'images')));
            }
        }
        [$imageIds, $postIds] = self::selectionIds($content);
        $images = $this->images($owner, $imageIds);
        $posts = $this->showcases->ownPostChoices($viewer, $owner, $postIds);
        foreach ($content as $index => &$fields) {
            foreach ($fields as $key => &$items) {
                $field = $targets[$index]['contentFields'][$key];
                if ($field['type'] === 'images') {
                    $visible = [];
                    foreach ($items as $item) {
                        if (isset($images[$item['id']])) {
                            $visible[] = $item + ['url' => $images[$item['id']]['url']];
                        }
                    }
                    $items = $visible;
                } else {
                    $items = array_values(array_filter($items, static fn ($id) =>
                        isset($posts[$id]) && self::postInScope((int) $posts[$id], $field['scope'])));
                }
            }
            unset($items);
        }
        unset($fields);

        return $content;
    }

    public function choices(User $owner, array $cards): array
    {
        [$images, $posts] = self::selectionIds(array_column($cards, 'content'));
        return ['images' => (object) $this->images((int) $owner->id, $images),
            'ownPosts' => (object) $this->showcases->ownPostChoices($owner, (int) $owner->id, $posts, titles: true)];
    }

    public static function imageIds(?array $profile): array
    {
        return self::selectionIds(array_column($profile['cards'] ?? [], 'content'))[0];
    }

    private function images(int $owner, array $ids): array
    {
        $images = [];
        foreach ($this->files->imageNames($owner, $ids) as $id => $name) {
            $images[$id] = ['id' => (string) $id, 'name' => $name,
                'url' => $this->url->to('api')->path('ext/attachments/images/'.$id)];
        }

        return $images;
    }

    private static function selectionIds(array $content): array
    {
        $images = $posts = [];
        foreach ($content as $fields) {
            foreach ($fields as $items) {
                foreach ($items as $item) {
                    if (is_array($item)) {
                        $images[$item['id']] = $item['id'];
                    } else {
                        $posts[$item] = $item;
                    }
                }
            }
        }

        return [array_values($images), array_values($posts)];
    }

    private static function id(array|string $item): string
    {
        return is_array($item) ? $item['id'] : $item;
    }

    private static function postInScope(int $number, string $scope): bool
    {
        return match ($scope) {
            'topics' => $number === 1,
            'replies' => $number > 1,
            default => true,
        };
    }
}
