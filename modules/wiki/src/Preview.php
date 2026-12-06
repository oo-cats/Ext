<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Tags\Tag;
use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Posts\Documents\Rules;
use Local\Ext\Posts\Documents\Templates;
use Local\Ext\Posts\Documents\Types;

final class Preview extends Api
{
    public function __construct(private readonly WikiImages $images, private readonly WikiTags $tags,
        private readonly WikiTypes $types, private readonly Registry $registry, private readonly Rules $rules,
        private readonly Templates $templates) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        Input::fields($query, []);
        Input::fields($body, ['content', 'title', 'tagIds', 'entryId', 'draftPatch'], ['content']);
        [$entry, $category, $type, $tags] = $this->context($actor, $body);
        $source = Input::text($body['content'], 'content', 63000, true);
        $patch = array_key_exists('draftPatch', $body) ? Input::object($body['draftPatch'], 'draftPatch') : null;
        $values = Metadata::read($source) ?? [];
        Input::fields($values, Metadata::FIELDS);
        $title = isset($body['title']) ? Input::text($body['title'], 'title', 200, true) : ($entry->title ?? 'Wiki');
        $merged = $patch === null ? $values : self::merge($values, $patch, $type['fieldSchema'], $title);
        Metadata::related($merged);
        $tagItems = KeywordTags::read($merged);
        $schema = $type['fieldSchema'];
        unset($schema['required']);
        $imageId = Metadata::image($merged);
        $templateImages = $imageId === null || $tags === [] ? [] : $this->templates->mediaFor(
            $tags, Types::token(WikiDocument::TYPE, $type['typeVersion']),
        )['image'] ?? [];
        $image = $this->images->preview($actor, $entry, $imageId, $templateImages);
        $fields = [
            'summary' => trim(EntryFields::summary($merged)),
            'aliases' => EntryFields::strings($merged, 'aliases'),
            'tags' => array_column($tagItems, 'label'),
            'extra' => array_intersect_key(Metadata::extra($merged, $schema), array_flip($type['publicFields'])),
        ];
        $result = ['infobox' => CoreComponent::info($title, $category, $type, $fields, $image), 'image' => $image, 'tags' => $tagItems];
        if ($patch !== null) {
            $result['source'] = Input::text($merged === $values ? $source : Metadata::replaceDraft($source, $merged), 'content', 63000, true);
        }

        return $this->response($result);
    }

    public function context(User $actor, array $body): array
    {
        self::authorize($actor);
        $actor->assertCan('viewForum');
        $entry = null;
        $ids = [];
        if (isset($body['entryId'])) {
            $id = Input::id($body['entryId'], 'entryId');
            $entry = WikiPost::browsableDiscussions($actor)->with('firstPost')->findOrFail($id);
            $actor->assertCan('edit', $entry->firstPost);
            $category = $this->tags->forEntries($actor, [$id])[$id] ?? null;
            $type = $this->types->definition($entry);
        } else {
            $directory = $this->tags->directory($actor);
            $ids = array_unique(array_map(static fn ($id) => Input::id($id, 'tagIds'),
                Input::list($body['tagIds'] ?? [], 'tagIds', 30)));
            if (!$directory['canCreate'] || !in_array($directory['rootTagId'], $ids, true)) {
                throw new ApiError('wiki_preview_forbidden', 403);
            }
            $tags = Tag::query()->whereVisibleTo($actor)->whereIntegerInRaw('tags.id', $ids)->get();
            if ($tags->count() !== count($ids) || $tags->contains(fn (Tag $tag) => !$actor->can('startDiscussion', $tag))) {
                throw new ApiError('wiki_preview_forbidden', 403);
            }
            $categories = array_values(array_filter($directory['items'], static fn (array $item) => in_array($item['id'], $ids, true)));
            if (count($categories) > 1) {
                Input::bad('tagIds');
            }
            $category = $categories[0] ?? null;
            $resolved = $this->rules->resolve($ids);
            if (($resolved['typeKey'] ?? null) !== WikiDocument::TYPE) {
                throw new ApiError('wiki_preview_forbidden', 403);
            }
            $type = $this->registry->find('types', WikiDocument::TYPE, $resolved['typeVersion'])['definition'] ?? null;
        }
        if ($type === null) {
            throw new ApiError('provider_unavailable');
        }

        return [$entry, $category, $type, $ids];
    }

    public static function merge(array $values, array $patch, array $schema, string $title): array
    {
        Input::fields($patch, ['aliases', 'extra', 'tags', 'addTags']);
        if (isset($patch['aliases'])) {
            $before = EntryFields::strings($values, 'aliases');
            $aliases = $before;
            $key = static fn (string $value): string => mb_convert_case(
                \Normalizer::normalize($value, \Normalizer::FORM_KC) ?: $value, MB_CASE_FOLD, 'UTF-8');
            $seen = array_fill_keys(array_map($key, [$title, ...$aliases]), true);
            foreach (EntryFields::strings($patch, 'aliases') as $alias) {
                $normalized = $key($alias);
                if (count($aliases) < 32 && !isset($seen[$normalized])) {
                    $aliases[] = $alias;
                    $seen[$normalized] = true;
                }
            }
            if ($aliases !== $before) {
                $values['aliases'] = $aliases;
            }
        }
        if (isset($patch['extra'])) {
            $existing = Input::object($values['extra'] ?? [], 'extra');
            $incoming = array_intersect_key(Input::object($patch['extra'], 'extra'), $schema['properties'] ?? []);
            foreach ($incoming as $key => $value) {
                if (in_array($existing[$key] ?? null, [null, '', []], true)) {
                    $values['extra'][$key] = $value;
                }
            }
        }
        if (isset($patch['tags']) || isset($patch['addTags'])) {
            $tags = KeywordTags::read(isset($patch['tags']) ? $patch : $values);
            $added = KeywordTags::read(['tags' => $patch['addTags'] ?? []]);
            $before = array_column($tags, 'label', 'key');
            $labels = $before + array_column($added, 'label', 'key');
            if (count($labels) > 32) {
                Input::bad('tags', 'wiki_tag_limit');
            }
            if ($labels !== $before || (isset($patch['tags']) && array_values($labels) !== ($values['tags'] ?? []))) {
                $values['tags'] = array_values($labels);
            }
        }

        return $values;
    }
}
