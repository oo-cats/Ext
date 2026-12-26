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
    public const CONTEXT = ['tagIds', 'entryId', 'proposalId', 'expectedCandidateId', 'fromRevision'];

    public function __construct(private readonly WikiImages $images, private readonly WikiTags $tags,
        private readonly WikiTypes $types, private readonly Registry $registry, private readonly Rules $rules,
        private readonly Templates $templates, private readonly EntryRelations $relations) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        Input::fields($query, []);
        Input::fields($body, [...self::CONTEXT, 'content', 'title', 'draftPatch', 'fieldCitations'], ['content']);
        $context = $this->context($actor, $body);
        ['entry' => $entry, 'category' => $category, 'type' => $type] = $context;
        $source = Input::text($body['content'], 'content', 63000, true);
        $patch = array_key_exists('draftPatch', $body) ? Input::object($body['draftPatch'], 'draftPatch') : null;
        $values = Metadata::read($source) ?? [];
        Input::fields($values, Metadata::FIELDS);
        $title = isset($body['title']) ? Input::text($body['title'], 'title', 200, true) : ($entry->title ?? 'Wiki');
        $merged = $patch === null ? $values : self::merge($values, $patch, $type['fieldSchema'], $title);
        $related = Metadata::related($merged);
        $tagItems = KeywordTags::read($merged);
        $imageId = Metadata::image($merged);
        $image = $this->image($actor, $context, $imageId);
        $fields = self::fields($merged, $type, $source, $tagItems);
        $result = ['infobox' => CoreComponent::info($title, $category, $type, $fields, $image), 'image' => $image, 'tags' => $tagItems];
        if (str_contains($source, '{{related}}')) {
            $result['related'] = $this->relations->draft($entry, $actor, $related);
        }
        if (isset($body['fieldCitations']) || $patch !== null) {
            $targets = Bibliography::targets($title, $fields, $type);
            $links = Bibliography::read(['fieldCitations' => $body['fieldCitations'] ?? []]);
            $result['current'] = array_values($targets);
            $result['linked'] = Bibliography::links($targets, $links['fieldCitations'], true);
        }
        if ($patch !== null) {
            $result += self::draft($source, $values, $merged, $type, $title, $targets);
        }

        return $this->response($result);
    }

    public static function draft(string $source, array $values, array $merged, array $type, string $beforeTitle, array $targets): array
    {
        $before = Bibliography::targets($beforeTitle, $values, $type);
        $content = $merged === $values ? $source : Metadata::replaceDraft($source, $merged);

        return [
            'source' => Input::text($content, 'content', 63000, true),
            'addedFields' => array_values(array_diff_key($targets, $before)),
        ];
    }

    /** Reuse media only from the template or revision authorized in context(). */
    public function image(User $actor, array $context, ?string $imageId): ?array
    {
        if ($imageId === null) return null;
        ['entry' => $entry, 'type' => $type, 'ids' => $tags, 'proposal' => $proposal, 'revision' => $revision] = $context;
        $shared = $tags === [] ? [] : $this->templates->mediaFor($tags, Types::token(WikiDocument::TYPE, $type['typeVersion']));
        if ($proposal !== null || $revision !== null) {
            $shared = resolve(WikiRevisionMedia::class)->reusable($entry, $proposal, $revision, $shared);
        }

        return $this->images->preview($actor, $entry, $imageId, $shared['image'] ?? []);
    }

    public static function fields(array $values, array $type, string $source, array $tags): array
    {
        $schema = $type['fieldSchema'];
        unset($schema['required']);
        return [
            'summary' => trim(EntryFields::summary($values)),
            'image' => $values['image'] ?? null,
            'aliases' => EntryFields::strings($values, 'aliases'),
            'tags' => array_column($tags, 'label'),
            'extra' => array_intersect_key(Metadata::extra($values, $schema, $source), array_flip($type['publicFields'])),
        ];
    }

    public function context(User $actor, array $body): array
    {
        self::authorize($actor);
        $actor->assertCan('viewForum');
        $entry = null;
        $ids = [];
        $proposal = $body['proposalId'] ?? null;
        $revision = $body['fromRevision'] ?? null;
        if ($revision !== null && (!isset($body['entryId']) || $proposal !== null)) Input::bad('fromRevision');
        $candidate = $proposal === null ? null : resolve(WikiProposals::class)->previewCandidate($actor, $body);
        if (isset($body['entryId'])) {
            $id = Input::id($body['entryId'], 'entryId');
            $entry = WikiPost::browsableDiscussions($actor)->with('firstPost')->findOrFail($id);
            $actor->assertCan('edit', $entry->firstPost);
            if ($revision !== null) {
                $revision = Input::integer($revision, 'fromRevision', 1, PHP_INT_MAX);
                resolve(WikiRevisions::class)->published($entry, $actor, $revision);
            }
            $type = $this->types->definition($entry);
            $selected = isset($body['tagIds']) ? Rules::tagIds($body['tagIds'], limit: 30) : null;
            if ($selected !== null && $selected !== ($stored = WikiRevisions::tagIds($entry))) {
                $this->tags->proposalType($actor, $selected, $stored, WikiDocument::TYPE);
                $category = self::category($this->tags->directory($actor), $selected);
            } else {
                $category = $this->tags->forEntries($actor, [$id])[$id] ?? null;
            }
        } else {
            $ids = Rules::tagIds($body['tagIds'] ?? [], limit: 30);
            $directory = $this->tags->directory($actor);
            if ($candidate !== null) {
                if (($candidate['documentType'] ?? null) !== WikiDocument::TYPE || !isset($candidate['documentVersion'])) {
                    throw new ApiError('wiki_preview_forbidden', 403);
                }
                if ($ids !== $candidate['tagIds']) $this->tags->proposalType($actor, $ids, retainedType: WikiDocument::TYPE);
                $version = $candidate['documentVersion'];
            } else {
                $active = array_filter($directory['roots'], static fn ($root) => $root['canCreate']);
                if (!array_intersect(array_column($active, 'id'), $ids)) throw new ApiError('wiki_preview_forbidden', 403);
                $tags = Tag::query()->whereVisibleTo($actor)->whereIntegerInRaw('tags.id', $ids)->get();
                if ($tags->count() !== count($ids) || $tags->contains(fn (Tag $tag) => !$actor->can('startDiscussion', $tag))) {
                    throw new ApiError('wiki_preview_forbidden', 403);
                }
                $resolved = $this->rules->resolve($ids);
                if (($resolved['typeKey'] ?? null) !== WikiDocument::TYPE) throw new ApiError('wiki_preview_forbidden', 403);
                $this->tags->validateSelection($ids, true, true, $tags->pluck('parent_id')->all());
                $version = $resolved['typeVersion'];
            }
            $category = self::category($directory, $ids);
            $type = $this->registry->find('types', WikiDocument::TYPE, $version)['definition'] ?? null;
        }
        if ($type === null) {
            throw new ApiError('provider_unavailable');
        }

        return compact('entry', 'category', 'type', 'ids', 'proposal', 'revision');
    }

    private static function category(array $directory, array $ids): ?array
    {
        foreach ($directory['items'] as $item) {
            if (in_array($item['id'], $ids, true)) return $item;
        }
        return null;
    }

    public static function merge(array $values, array $patch, array $schema, string $title): array
    {
        Input::fields($patch, ['aliases', 'extra', 'replaceExtra', 'image', 'tags', 'addTags']);
        if (isset($patch['image'])) {
            $values['image'] = $patch['image'];
        }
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
                $values['aliases'] = [...($values['aliases'] ?? []), ...array_slice($aliases, count($before))];
                // A list containing duplicated entries can exceed the storage limit before normalization.
                if (count($values['aliases']) > 32) $values['aliases'] = $aliases;
            }
        }
        if (isset($patch['extra'])) {
            $existing = Input::object($values['extra'] ?? [], 'extra');
            $incoming = array_intersect_key(Input::object($patch['extra'], 'extra'), $schema['properties'] ?? []);
            $replace = Input::list($patch['replaceExtra'] ?? [], 'replaceExtra', count($incoming));
            foreach ($incoming as $key => $value) {
                if (in_array($existing[$key] ?? null, [null, '', []], true) || in_array($key, $replace, true)) {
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
                $appended = [...($values['tags'] ?? []), ...array_values(array_diff_key($labels, $before))];
                $values['tags'] = !isset($patch['tags']) && count($appended) <= 32 ? $appended : array_values($labels);
            }
        }

        return $values;
    }
}
