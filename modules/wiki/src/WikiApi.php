<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Discussion\Discussion;
use Flarum\Extension\ExtensionManager;
use Flarum\User\Guest;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;
use Local\Ext\Common\Tokens;

final class WikiApi extends Api
{
    private const CARD_SUMMARY_LIMIT = 240;

    public function __construct(private readonly Registry $registry, private readonly WikiTypes $types,
        private readonly EntryFields $fields, private readonly EntryRatings $ratings,
        private readonly Tokens $tokens, private readonly ExtensionManager $extensions, private readonly ConnectionInterface $db,
        private readonly SearchTerms $terms, private readonly WikiTags $tags, private readonly WikiImages $images, private readonly WikiRevisions $revisions) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        if (isset($route['search'])) {
            $actor->assertCan('viewForum');
            if ($route['search'] === 'tag-suggestions') {
                Input::fields($query, ['q', 'categoryTagId', 'entryQuery', 'tags', 'cursor']);
                $prefix = KeywordTags::prefix($query['q'] ?? '');
                $filters = ['q' => $query['entryQuery'] ?? '', 'categoryTagId' => $query['categoryTagId'] ?? '',
                    'tags' => $query['tags'] ?? []];
                $visible = WikiPost::browsableDiscussions($actor);
                $this->filter($visible, $actor, $filters);
                $purpose = 'wiki-tags:'.$actor->id.':'.hash('sha256', Input::json([$prefix, $filters]));
                $after = !isset($query['cursor']) ? '' : $this->tokens
                    ->unpack($purpose, $query['cursor'], 'cursor', 'invalid_cursor')['key'];
                $items = $this->terms->tagPage($visible, $prefix, $after, $filters['tags']);
                $page = array_slice($items, 0, 20);

                return $this->response($page, meta: ['nextCursor' => count($items) > 20
                    ? $this->tokens->pack($purpose, ['key' => $page[19]['key']]) : null]);
            }
            Input::fields($query, ['q', 'scope'], ['q']);
            $term = Input::text($query['q'], 'q', 200);
            $scope = Input::option($query['scope'] ?? 'viewer', 'scope', ['viewer', 'public']);
            $viewer = $scope === 'public' ? new Guest() : $actor;
            if ($viewer->isGuest() && !$viewer->can('viewForum')) {
                return $this->response([]);
            }

            $items = $this->terms->suggest($viewer, $term);
            $categories = $this->tags->forEntries($viewer, array_column($items, 'id'));

            return $this->response(array_map(static fn (array $item) => $item + [
                'category' => $categories[$item['id']] ?? null,
            ], $items));
        }
        if (isset($route['resource'])) {
            return $this->response($this->tags->directory($actor));
        }
        if (!isset($route['id'])) {
            return $this->entries($actor, $query);
        }
        $id = Input::id($route['id'], 'id');
        $operation = $route['action'] ?? null;
        $viewer = $actor;
        if ($operation === 'headings') {
            Input::fields($query, ['scope']);
            if (Input::option($query['scope'] ?? 'viewer', 'scope', ['viewer', 'public']) === 'public') {
                $viewer = new Guest();
                $viewer->assertCan('viewForum');
            }
        }
        $entry = ($operation === 'edit' ? WikiPost::collaborativeDiscussions($viewer) : WikiPost::browsableDiscussions($viewer))
            ->findOrFail($id);
        if ($operation === 'headings') {
            return $this->response(\Local\Ext\Posts\Documents\DocumentLinks::headings(Metadata::body($entry->firstPost->content, WikiPost::isDiscussion($entry))));
        }
        if ($operation === 'rating') {
            self::authorize($actor);
            Input::fields($body, ['score'], ['score']);
            if ($body['score'] !== null) {
                Input::integer($body['score'], 'score', 1, 10);
            }

            return $this->response($this->db->transaction(function () use ($actor, $id, $body): array {
                $locked = WikiPost::browsableDiscussions($actor)->whereKey($id)->sharedLock()->firstOrFail();
                $this->ratings->save($locked, $actor, $body);

                return $this->ratings->summaries([(int) $id])[$id] + $this->ratings->viewerState($locked, $actor);
            }, 3));
        }
        if ($operation === 'content') {
            return $this->response($this->components($entry, $actor, $query));
        }
        $type = WikiPost::isDiscussion($entry) ? $this->types->definition($entry) : null;
        $first = $entry->firstPost;
        $category = $this->tags->forEntries($actor, [$id])[$id] ?? null;
        if ($operation === 'edit') {
            self::authorize($actor);
            $actor->assertCan('edit', $first);
            $tags = !$this->extensions->isEnabled('flarum-tags') ? [] : $entry->tags()->whereVisibleTo($actor)->pluck('tags.id')->map('strval')->all();

            $head = (int) $entry->ext_wiki_head_commit_id;
            $references = $head ? array_intersect_key($this->revisions->published($entry, $actor, $head)['snapshot'],
                array_flip(Bibliography::FIELDS)) : [];
            return $this->response($references + ['id' => $id, 'firstPostId' => (string) $first->id, 'title' => $entry->title,
                'typeKey' => $entry->ext_document_type, 'typeVersion' => (int) $entry->ext_document_version, 'category' => $category,
                'revision' => (int) $entry->ext_wiki_revision, 'baseRevisionId' => $entry->ext_wiki_head_commit_id === null ? null : (int) $entry->ext_wiki_head_commit_id,
                'content' => $first->content, 'fields' => $type ? $this->fieldView($entry, $actor, $type) : [],
                'fieldSchema' => $type['fieldSchema'] ?? null, 'tagIds' => $tags, 'canChangeType' => false]);
        }

        return $this->response([...$this->entry($entry, $category, $this->images->forPosts($actor, [$first->id])[$first->id] ?? null), 'revision' => (int) $entry->ext_wiki_revision,
            'fields' => $this->fieldView($entry, null, $type), 'canEdit' => $actor->can('edit', $first),
            'canRate' => !$actor->isGuest() && $this->ratings->enabled($entry)]);
    }

    public function showcaseCards(User $actor, ?array $ids, string $search = '', bool $animeGrid = false,
        int $limit = 25, int $offset = 0): array
    {
        $entries = WikiPost::browsableDiscussions($actor);
        if ($animeGrid) {
            $entries->whereNotNull('discussions.ext_wiki_collection_mode');
        }
        if ($ids !== null) {
            $entries->whereIntegerInRaw('discussions.id', $ids);
        } else {
            $entries->when($search !== '', static fn ($query) =>
                $query->where('discussions.title', 'like', '%'.addcslashes($search, '\\%_').'%'))
                ->orderByDesc('discussions.id')->offset($offset)->limit($limit);
        }
        $columns = ['discussions.id', 'discussions.title', 'discussions.first_post_id', 'discussions.ext_wiki_collection_mode'];
        if ($ids !== null) {
            $columns[] = 'discussions.ext_wiki_fields';
        }
        $rows = $entries->get($columns);
        $categories = $this->tags->forEntries($actor, $rows->modelKeys());
        $images = $this->images->forPosts($actor, $rows->pluck('first_post_id')->all());

        return $rows->map(function (Discussion $entry) use ($categories, $images, $ids): array {
            $category = $categories[$entry->id] ?? null;
            $image = $images[$entry->first_post_id] ?? null;
            return ['id' => (string) $entry->id, 'title' => $entry->title,
                'meta' => $category['name'] ?? null, 'categoryId' => $category['id'] ?? null,
                'animeGrid' => $entry->ext_wiki_collection_mode !== null, 'image' => $image['src'] ?? null]
                + ($ids === null ? [] : ['description' => $this->card($entry, $category, $image, compact: true)['summary']]);
        })->all();
    }

    private function entries(User $actor, array $params): JsonResponse
    {
        $entries = WikiPost::browsableDiscussions($actor);
        if (isset($params['ids'])) {
            Input::fields($params, ['ids', 'cardIds']);
            $ids = $this->referenceIds($params['ids'], 'ids');
            $cardIds = array_key_exists('cardIds', $params) ? $this->referenceIds($params['cardIds'], 'cardIds') : [];
            if (array_diff_key($cardIds, $ids) !== []) {
                Input::bad('cardIds');
            }
            $linkIds = array_diff_key($ids, $cardIds);
            $rows = $linkIds === [] ? null : (clone $entries)->whereIntegerInRaw('discussions.id', $linkIds)
                ->get(['discussions.id', 'discussions.title'])->keyBy('id');
            $cards = $cardIds === [] ? null : $entries
                ->whereIntegerInRaw('discussions.id', $cardIds)
                ->get(['discussions.id', 'discussions.title', 'discussions.first_post_id', 'discussions.ext_wiki_fields'])->keyBy('id');
            $categories = $cards === null ? [] : $this->tags->forEntries($actor, $cards->modelKeys());
            $images = $cards === null ? [] : $this->images->forPosts($actor, $cards->pluck('first_post_id')->all());
            $result = [];
            foreach ($ids as $id) {
                if ($card = $cards?->get($id)) {
                    $result[] = $this->reference($card) + ['card' =>
                        $this->card($card, $categories[$id] ?? null, $images[$card->first_post_id] ?? null, compact: true)];
                } elseif ($row = $rows?->get($id)) {
                    $result[] = $this->reference($row);
                }
            }

            return $this->response($result);
        }
        Input::fields($params, ['q', 'categoryTagId', 'tags', 'limit', 'cursor', 'view']);
        $directory = isset($params['view']);
        $covers = ($params['view'] ?? null) === 'covers';
        if ($directory && !$covers && $params['view'] !== 'directory') {
            Input::bad('view');
        }
        $this->filter($entries, $actor, $params);
        if ($directory) {
            // Keep the ordered discussion scan so MySQL can stop once it has a page of visible matches.
            $id = $this->db->getQueryGrammar()->wrap('discussions.id');
            $entries->selectRaw('STRAIGHT_JOIN '.$id)->addSelect('discussions.title', 'discussions.ext_wiki_fields');
            if ($covers) {
                $entries->addSelect('discussions.first_post_id');
            }
        }
        [$rows, $next] = $this->tokens->page($entries, $params, 'wiki-entries:'.$actor->id, column: 'discussions.id');
        $categories = $this->tags->forEntries($actor, $rows->modelKeys());

        if ($directory) {
            $counts = [];
            $labels = [];
            $firstPage = !isset($params['cursor']);
            $images = $covers ? $this->images->forPosts($actor, $rows->pluck('first_post_id')->all()) : null;
            $items = $rows->map(function (Discussion $entry) use ($categories, $images, $firstPage, &$counts, &$labels): array {
                $tags = KeywordTags::read($this->fields->read($entry));
                if ($firstPage) {
                    foreach ($tags as $tag) {
                        $key = $tag['key'];
                        $labels[$key] ??= $tag['label'];
                        $counts[$key] = ($counts[$key] ?? 0) + 1;
                    }
                }

                return $this->reference($entry) + ['category' => $categories[$entry->id] ?? null, 'tags' => array_slice($tags, 0, 2)]
                    + ($images === null ? [] : ['image' => $images[$entry->first_post_id] ?? null]);
            })->all();
            $meta = ['nextCursor' => $next];
            if ($firstPage) {
                $selected = array_intersect_key($labels, array_fill_keys($params['tags'], true));
                $counts = array_diff_key($counts, array_fill_keys($params['tags'], true));
                $keys = array_keys($counts);
                usort($keys, static fn ($a, $b) => ($counts[$b] <=> $counts[$a]) ?: strcmp((string) $a, (string) $b));
                $meta['suggestedTags'] = array_map(static fn ($key) => ['key' => (string) $key, 'label' => $labels[$key]],
                    array_slice($keys, 0, 6));
                $meta['selectedLabels'] = (object) $selected;
            }

            return $this->response($items, meta: $meta);
        }

        $images = $this->images->forPosts($actor, $rows->pluck('first_post_id')->all());

        return $this->response($rows->map(fn (Discussion $entry) =>
            $this->entry($entry, $categories[$entry->id] ?? null, $images[$entry->first_post_id] ?? null))->all(),
            meta: ['nextCursor' => $next]);
    }

    private function filter(\Illuminate\Database\Eloquent\Builder $entries, User $actor, array &$params): void
    {
        $search = isset($params['q']) ? trim(Input::text($params['q'], 'q', 80, true)) : '';
        if ($search !== '') {
            $term = '%'.addcslashes($search, '\\%_').'%';
            $entries->where(static fn ($q) => $q->where('discussions.title', 'like', $term)->orWhere('ext_wiki_fields->aliases', 'like', $term));
        }
        if (isset($params['categoryTagId']) && $params['categoryTagId'] !== '') {
            $this->tags->filter($entries, $actor, Input::id($params['categoryTagId'], 'categoryTagId'));
        }
        $keys = array_column(KeywordTags::read($params, KeywordTags::MAX_FILTERS), 'key');
        sort($keys, SORT_STRING);
        $this->terms->filterTags($entries, $keys);
        $params['q'] = $search;
        $params['categoryTagId'] ??= '';
        $params['tags'] = $keys;
    }

    private function referenceIds(mixed $input, string $field): array
    {
        $ids = explode(',', Input::text($input, $field, 550));
        Input::list($ids, $field, 50);

        $set = [];
        foreach ($ids as $id) {
            $id = Input::id($id, $field);
            if ((int) $id > Markup::MAX_ENTRY_ID) {
                Input::bad($field);
            }
            $set[$id] = $id;
        }

        return $set;
    }

    private function reference(Discussion $row): array
    {
        return ['id' => (string) $row->id, 'title' => $row->title, 'url' => '/d/'.$row->id];
    }

    private function card(Discussion $row, ?array $category, ?array $image, bool $compact = false): array
    {
        $summary = $this->fields->read($row)['summary'];
        if ($compact && mb_strlen($summary) > self::CARD_SUMMARY_LIMIT) {
            $summary = mb_substr($summary, 0, self::CARD_SUMMARY_LIMIT - 1).'…';
        }

        return ['category' => $category, 'summary' => $summary, 'image' => $image];
    }

    private function entry(Discussion $row, ?array $category, ?array $image): array
    {
        return $this->reference($row) + ['firstPostId' => (string) $row->first_post_id, 'typeKey' => WikiDocument::TYPE]
            + $this->card($row, $category, $image);
    }

    private function fieldView(Discussion $row, ?User $editor, ?array $type): array
    {
        $values = $this->fields->read($row, $editor, $type);

        return ['summary' => $values['summary'], 'aliases' => $values['aliases'], 'tags' => $values['tags'],
            ...($editor === null ? [] : ['relatedIds' => array_map('strval', $values['related']), 'image' => $values['image']]),
            'extra' => (object) ($values['extra'] ?? [])];
    }

    private function components(Discussion $entry, User $actor, array $query): array
    {
        Input::fields($query, ['blocks', 'cursor'], ['blocks']);
        try {
            $blocks = Input::decode(Input::text($query['blocks'], 'blocks', 4096));
        } catch (\JsonException | \TypeError) {
            Input::bad('blocks');
        }
        Input::list($blocks, 'blocks', 12);
        if ($blocks === [] || (isset($query['cursor']) && count($blocks) !== 1)) {
            Input::bad('blocks');
        }
        $type = $this->types->definition($entry);
        $allowed = $type['components'] ?? Registry::COMMON_COMPONENTS;
        $ids = [];
        $items = [];
        $providers = [];
        $requests = [];
        foreach ($blocks as $block) {
            $block = Input::object($block, 'blocks');
            Input::fields($block, ['key', 'params'], ['key']);
            $key = Input::typeKey($block['key'], 'blocks/key');
            $version = $allowed[$key] ?? null;
            $component = $version === null ? null : $this->registry->find('components', $key, $version);
            $params = Input::object($block['params'] ?? [], 'blocks/params');
            if ($component !== null) {
                $params = Input::schema($params, $component['definition']['paramsSchema'], 'blocks/params');
            }
            ksort($params);
            $hash = hash('sha256', Input::json([$key, $version, $params]));
            $ids[] = $hash;
            if (isset($items[$hash])) {
                continue;
            }
            $items[$hash] = ['key' => $key, 'params' => (object) $params, 'status' => 'unavailable',
                'rendererKey' => $component['definition']['rendererKey'] ?? null, 'data' => null, 'nextCursor' => null,
                'reasonCode' => 'component_unavailable'];
            if ($component !== null) {
                $scope = 'wiki-component:'.$actor->id.':'.$entry->id.':'.$hash;
                $cursor = isset($query['cursor']) ? $this->tokens->unpack($scope, $query['cursor'], 'cursor', 'invalid_cursor')['position'] : 0;
                $providers[$key] = $component['provider'];
                $requests[$key][] = ['requestKey' => $hash, 'entry' => $entry, 'params' => $params, 'cursor' => $cursor, 'scope' => $scope];
            }
        }
        if (isset($requests['infobox']) || isset($requests['cover'])) {
            $image = $this->images->forPosts($actor, [$entry->first_post_id])[$entry->first_post_id] ?? null;
            foreach (['infobox', 'cover'] as $key) {
                foreach ($requests[$key] ?? [] as $index => $request) {
                    $requests[$key][$index]['image'] = $image;
                }
            }
        }
        foreach ($requests as $key => $batch) {
            $results = $providers[$key]->readMany($actor, $batch);
            foreach ($batch as $request) {
                $item = &$items[$request['requestKey']];
                $result = $results[$request['requestKey']] ?? [];
                if (($result['data'] ?? null) !== null) {
                    $item['data'] = $result['data'];
                    $item['status'] = 'ok';
                    $item['reasonCode'] = null;
                }
                if (isset($result['cursor'])) {
                    $item['nextCursor'] = $this->tokens->pack($request['scope'], ['position' => $result['cursor']]);
                }
                unset($item);
            }
        }

        if (isset($requests['ratings'])) {
            $state = $this->ratings->viewerState($entry, $actor);
            foreach ($requests['ratings'] as $request) {
                $items[$request['requestKey']]['viewer'] = $state;
            }
        }

        return ['entryId' => (string) $entry->id, 'revision' => (int) $entry->ext_wiki_revision,
            'components' => array_map(static fn ($id) => $items[$id], $ids)];
    }
}
