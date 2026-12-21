<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\Discussion\Discussion;
use Flarum\Http\UrlGenerator;
use Flarum\Post\CommentPost;
use Flarum\Tags\Tag;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Posts\Documents\PrintableDocument;
use Local\Ext\Posts\Documents\Types;
use Local\Ext\Wiki\Bylines;
use Local\Ext\Wiki\CoreComponent;
use Local\Ext\Wiki\EntryFields;
use Local\Ext\Wiki\WikiImages;
use Local\Ext\Wiki\WikiPost;
use Local\Ext\Wiki\WikiTags;
use Local\Ext\Wiki\WikiTypes;

final readonly class ExportPlan
{
    public const MAX_ENTRIES = 150;
    public const MAX_REFERENCES = 2500;
    public const MAX_SOURCE_BYTES = 3000000;
    public const TEMPLATE = 'v1';

    public function __construct(private ConnectionInterface $db, private UrlGenerator $urls, private PostSource $source,
        private EntryFields $fields, private WikiTypes $types, private WikiTags $categories,
        private WikiImages $images, private Types $documents, private PrintComponents $components, private PdfTemplates $templates,
        private Bylines $bylines, private StableReferences $stable) {}

    public static function documents(User $actor)
    {
        return Discussion::query()->whereVisibleTo($actor)->whereNull('discussions.hidden_at')
            ->whereIn('first_post_id', PostSources::visible($actor)->select('posts.id'));
    }

    public function printable(User $actor)
    {
        return self::documents($actor)->where(function ($query): void {
            $query->whereNull('discussions.ext_document_type');
            foreach ($this->documents->definitions('documents') as $type) {
                if ($type['printable'] ?? false) {
                    $query->orWhere(['discussions.ext_document_type' => $type['typeKey'], 'discussions.ext_document_version' => $type['typeVersion']]);
                }
            }
        });
    }

    public function preview(User $actor, array $request): array
    {
        return $this->db->transaction(fn () => $this->collect($actor, $request)['preview']);
    }

    private function collect(User $actor, array $request, array $selected = []): array
    {
        $tagIds = array_values(array_unique(array_map(static fn ($id) => (string) Input::id($id, 'tagIds'),
            Input::list($request['tagIds'] ?? [], 'tagIds', 50))));
        $entryId = isset($request['entryId']) ? (int) Input::id($request['entryId'], 'entryId') : null;
        $depth = Input::integer($request['depth'] ?? 0, 'depth', 0, self::MAX_ENTRIES);
        if (!$selected && $tagIds === [] && $entryId === null) {
            Input::bad('entryId', 'export_scope_required');
        }
        $tagNames = $tagIds ? Tag::query()->whereVisibleTo($actor)->whereIntegerInRaw('tags.id', $tagIds)->pluck('name', 'id')->all() : [];
        if (count($tagNames) !== count($tagIds)) {
            throw new ApiError('export_scope_unavailable', 404);
        }
        $seeds = $tagIds ? $this->printable($actor)->whereIn('discussions.id', $this->db->table('discussion_tag')
            ->whereIntegerInRaw('tag_id', $tagIds)->select('discussion_id'))->orderBy('title')->orderBy('id')
            ->limit(self::MAX_ENTRIES + 1)->pluck('id')->all() : $selected;
        if ($entryId !== null) {
            $this->printable($actor)->findOrFail($entryId);
            array_unshift($seeds, $entryId);
        }
        $queue = array_values(array_unique($seeds));
        $seen = $docs = $references = [];
        $sourceBytes = 0;
        $base = rtrim($this->urls->to('forum')->base(), '/');
        for ($level = 0; $queue !== [] && $level <= $depth; $level++) {
            if (count($queue) > self::MAX_REFERENCES || ($level === 0 && count($queue) > self::MAX_ENTRIES)) {
                throw new ApiError('export_scope_too_large', 422);
            }
            $batch = $this->printable($actor)->with('firstPost')->whereIntegerInRaw('discussions.id', $queue)
                ->limit(self::MAX_ENTRIES + 1)->get()->keyBy('id');
            $expanded = $this->stable->expand($actor, $batch, $base);
            $next = [];
            foreach ($queue as $id) {
                $seen[$id] = true;
                $entry = $batch->get($id);
                if (!$entry || !$entry->firstPost instanceof CommentPost || (int) $entry->firstPost->discussion_id !== (int) $id) {
                    if ($selected) throw new ApiError('export_access_changed', 403);
                    continue;
                }
                $post = $entry->firstPost;
                $sourceBytes = PostSources::countBytes($sourceBytes, $post);
                [$refs, $stable] = $expanded[$id];
                foreach ($refs as $ref) {
                    $target = $ref['id'];
                    $references[$target] = true;
                    if (!isset($seen[$target])) {
                        $next[$target] = true;
                    }
                }
                if (count($docs) >= self::MAX_ENTRIES || count($references) > self::MAX_REFERENCES) {
                    throw new ApiError('export_scope_too_large', 422, meta: [
                        'discussionId' => (string) $id, 'postId' => (string) $post->id,
                    ]);
                }
                $docs[$id] = ['entry' => $entry, 'refs' => $refs, 'stable' => $stable];
            }
            $queue = array_keys(array_diff_key($next, $seen));
        }
        if ($selected) return compact('docs', 'sourceBytes');
        $memberships = [];
        if ($tagIds && $docs) {
            foreach ($this->db->table('discussion_tag')->whereIntegerInRaw('discussion_id', array_keys($docs))
                ->whereIntegerInRaw('tag_id', $tagIds)->get(['discussion_id', 'tag_id']) as $row) {
                $memberships[$row->discussion_id][$row->tag_id] = true;
            }
        }
        $chapters = [];
        foreach ($tagIds as $tag) {
            $chapters['tag-'.$tag] = ['key' => 'tag-'.$tag, 'title' => $tagNames[$tag], 'items' => []];
        }
        foreach ($docs as $id => ['entry' => $entry]) {
            $key = $entryId === $id ? 'selected' : 'references';
            foreach ($tagIds as $tag) {
                if (isset($memberships[$id][$tag])) {
                    $key = 'tag-'.$tag;
                    break;
                }
            }
            $chapters[$key] ??= ['key' => $key, 'title' => $key === 'selected' ? '所选帖子' : '引用的帖子', 'items' => []];
            $head = $entry->ext_wiki_head_commit_id;
            $chapters[$key]['items'][] = ['id' => (string) $id, 'title' => $entry->title,
                'version' => $head === null ? 'source:'.hash('sha256', $entry->firstPost->parsed_content) : 'revision:'.$head];
        }
        $chapters = array_values($chapters);
        $preview = ['templates' => $this->templates->catalogue(), 'chapters' => $chapters, 'signature' => hash('sha256', Input::json($chapters))];
        return compact('preview', 'docs', 'base');
    }

    private function printSources(User $actor, array $docs, array $ids): array
    {
        $groups = [];
        foreach ($ids as $id) {
            $entry = $docs[$id]['entry'];
            $groups[Types::selection($entry)][$id] = $entry->firstPost->parsed_content;
        }
        $printed = [];
        foreach ($this->documents->definitions('documents') as $type) {
            $sources = $groups[Types::token($type['typeKey'], $type['typeVersion'])] ?? [];
            if (!$sources || !($type['printable'] ?? false) || !is_subclass_of($type['provider'], PrintableDocument::class)) continue;
            $result = $this->documents->provider($type)->printSources($actor, $sources);
            if (array_diff_key($sources, $result)) throw new ApiError('export_access_changed', 403);
            $printed += array_intersect_key($result, $sources);
        }

        return $printed;
    }

    /** Search returns visible titles only. The publication preview rechecks every selected source. */
    public function tagged(User $actor, array $ids, bool $children): array
    {
        $visible = Tag::query()->whereVisibleTo($actor)->where(static function ($q) use ($ids, $children) {
            $q->whereIntegerInRaw('tags.id', $ids);
            if ($children) $q->orWhereIntegerInRaw('tags.parent_id', $ids);
        })->pluck('tags.id')->all();
        if (array_diff($ids, $visible)) throw new ApiError('export_access_changed', 403);
        return $visible;
    }

    private function candidates(User $actor, array $tags, string $type)
    {
        $query = $this->printable($actor);
        if ($tags) $query->whereIn('discussions.id', $this->db->table('discussion_tag')->whereIntegerInRaw('tag_id', $tags)->select('discussion_id'));
        if ($type === 'post') return $query->whereNull('discussions.ext_document_type');
        if ($type === 'playlist') return $query->where('discussions.ext_document_type', 'music.playlist');
        if ($type !== 'all') $query->whereIn('discussions.ext_document_type', $type === 'collaborative' ? WikiPost::COLLABORATIVE_TYPES : [$type])
            ->whereNotNull('discussions.ext_wiki_head_commit_id');
        return $query;
    }

    public function find(User $actor, string $q): array
    {
        return $this->search($actor, $q)['items'];
    }

    public function search(User $actor, string $q, array $tags = [], bool $children = false, string $type = 'all', ?int $before = null): array
    {
        $query = $this->candidates($actor, $tags ? $this->tagged($actor, $tags, $children) : [], $type);
        if (preg_match('~^(?:.*/d/|#)?([1-9][0-9]{0,9})(?:-.*)?$~D', $q, $match)) {
            $query->where('discussions.id', (int) $match[1]);
        } elseif ($q !== '') {
            $query->where('discussions.title', 'like', '%'.addcslashes($q, '%_\\').'%');
        }
        if ($before) $query->where('discussions.id', '<', $before);
        $rows = $query->orderByDesc('discussions.id')->limit(25)->get(['discussions.id','discussions.title','discussions.ext_document_type']);
        return ['items' => $rows->take(24)->map(static fn ($row) => ['id' => (string) $row->id, 'title' => $row->title,
            'type' => $row->ext_document_type])->all(), 'next' => $rows->count() > 24 ? (string) $rows[23]->id : null];
    }

    /** Only the scope used by automatic rules needs a publisher's approval. */
    public function issueScope(User $actor, array $base): string
    {
        $types = ['post'=>1];
        foreach ($this->documents->definitions('documents') as $type) {
            if ($type['printable'] ?? false) $types[$type['typeKey']] = $type['typeVersion'];
        }
        ksort($types);
        $scope = [];
        foreach ($base['chapters'] as $chapter) {
            $rule = $chapter['rule'] ?? null;
            if (!$rule || $rule['collect'] !== 'auto') continue;
            $tags = $rule['tagIds'] ? $this->tagged($actor, $rule['tagIds'], $rule['children']) : [];
            sort($tags);
            $scope[$chapter['id']] = [$tags, $rule['types'] ? array_intersect_key($types, array_flip($rule['types'])) : $types];
        }
        return hash('sha256', Input::json($scope));
    }

    public function placements(User $actor, object $issue, array $draft): SelectionResolver
    {
        return new SelectionResolver($this->db, $this, $actor, $issue, $draft['selection'], $draft['lockedAuto'] ?? []);
    }

    public function issueSelection(User $actor, array $selection, object $issue, array $lockedAuto = []): array
    {
        return $this->placements($actor, $issue, compact('selection', 'lockedAuto'))->resolve();
    }

    public function editorSelection(User $actor, array $draft, object $issue, array $access): array
    {
        return $this->placements($actor, $issue, $draft)->resolve($access);
    }

    /** Called after normalizing the revision, while the manuscript is locked. */
    public function validateChanges(User $actor, object $issue, array $oldDraft, array $draft, array $meta, array $rights): void
    {
        $original = $this->placements($actor, $issue, $oldDraft);
        $updated = $this->placements($actor, (object) ($meta + (array) $issue), $draft);
        $updated->validateChanges($original, $rights);
    }

    public function visibleTitles(User $actor, array $ids): array
    {
        return $ids ? $this->printable($actor)->whereIntegerInRaw('discussions.id',$ids)->pluck('title','id')->all() : [];
    }

    public function titles(User $actor, array $book): array
    {
        $ids = BookOutline::ids($book);
        if (!$ids) return [];
        $titles = $this->printable($actor)->whereIntegerInRaw('discussions.id', $ids)->pluck('title', 'id')->all();
        if (count($titles) !== count($ids)) throw new ApiError('export_access_changed', 403);
        return $titles;
    }

    /** Load only the subjects without a reusable frozen first post. */
    private function articles(User $actor, array $docs, array $names): array
    {
        if (!$docs) return [];
        $ids = array_keys($docs);
        $printSources = $this->printSources($actor, $docs, $ids);
        $postIds = array_map(static fn ($id) => $docs[$id]['entry']->first_post_id, $ids);
        $categories = $this->categories->forEntries($actor, $ids);
        $images = $this->images->forPosts($actor, $postIds);
        $heads = [];
        foreach ($ids as $id) {
            $head = $docs[$id]['entry']->ext_wiki_head_commit_id;
            if ($head !== null) $heads[$id] = (int) $head;
        }
        $bibliographies = [];
        $bylines = $this->bylines->forEntries($heads, $bibliographies);
        $pages = $requests = $relations = [];
        $edges = $this->db->table('ext_wiki_links as link')->join('posts as src', 'src.id', '=', 'link.source_post_id')
            ->where('link.kind', 'manual')->where(static fn ($q) => $q->whereIntegerInRaw('link.source_post_id', $postIds)
                ->orWhereIntegerInRaw('link.target_id', $ids))->limit(self::MAX_REFERENCES + 1)
            ->get(['src.discussion_id as source', 'link.target_id as target']);
        if ($edges->count() > self::MAX_REFERENCES) throw new ApiError('export_scope_too_large', 422);
        foreach ($edges as $edge) {
            $relations[$edge->source][$edge->target] = true;
            $relations[$edge->target][$edge->source] = true;
        }
        foreach ($ids as $id) {
            ['entry' => $entry, 'refs' => $refs] = $docs[$id];
            $post = $entry->firstPost;
            $post->setRelation('discussion', $entry);
            $isWiki = WikiPost::isDiscussion($entry);
            $type = $isWiki ? $this->types->definition($entry) : null;
            $info = $isWiki ? CoreComponent::info($entry->title, $categories[$id] ?? null, $type,
                $this->fields->read($entry, publicType: $type), $images[$post->id] ?? null) : [];
            $collaborative = WikiPost::isCollaborative($entry);
            $page = $this->source->capture(
                $post, $refs, $docs[$id]['stable'], $names, $requests,
                printContent: $printSources[$id] ?? null,
                wikiType: $type,
                credits: $bylines[$id] ?? [],
                bibliography: $bibliographies[$id] ?? [],
                collaborative: $collaborative,
            );
            if ($picture = $info['image']['src'] ?? null) {
                $page['assetIds'][] = basename(parse_url($picture, PHP_URL_PATH));
            }
            $related = $isWiki ? array_keys($relations[$id] ?? []) : [];
            sort($related, SORT_NUMERIC);
            $pages[$id] = $page + [
                'originalTitle' => $entry->title,
                'head' => $collaborative ? $entry->ext_wiki_head_commit_id : null,
                'info' => $info,
                'related' => $related,
            ];
        }
        $this->components->freeze($actor, $requests, $pages);
        return $pages;
    }

    private function replies(User $actor, array $posts, array $names, string $base): array
    {
        if (!$posts) return [];
        $contents = array_map(static fn ($post) => $post->parsed_content, $posts);
        $expanded = $this->stable->expandContent($actor, $contents, $base);
        $replies = $requests = [];
        foreach ($posts as $id => $post) {
            [$refs, $stable] = $expanded[$id];
            $replies[$id] = $this->source->capture($post, $refs, $stable, $names, $requests) + [
                'number' => (int) $post->number,
                'date' => $post->created_at->format('Y-m-d'),
                'parentId' => (int) $post->ext_parent_post_id,
            ];
        }
        return $replies;
    }

    public function freeze(User $actor, array $request, array $baseline = [], array $refreshPostIds = []): array
    {
        $sources = PostSources::resolve($request, $baseline, $refreshPostIds);
        if (!$sources->order) Input::bad('chapters', 'export_scope_required');
        $base = rtrim($this->urls->to('forum')->base(), '/');
        $docs = [];
        $sourceBytes = 0;
        if ($sources->loadEntries) {
            ['docs' => $docs, 'sourceBytes' => $sourceBytes] = $this->collect($actor, [], $sources->loadEntries);
        }
        $posts = $sources->replies($actor, $sourceBytes);
        $entries = [];
        foreach ($request['chapters'] as $section) {
            foreach ($section['entries'] as $entry) $entries[$entry['id']] = $entry;
        }
        $userIds = array_column($entries, 'editorId');
        foreach ($docs as $doc) {
            if (!WikiPost::isCollaborative($doc['entry'])) $userIds[] = $doc['entry']->firstPost->user_id;
        }
        foreach ($posts as $post) $userIds[] = $post->user_id;
        $userIds = array_unique(array_filter($userIds));
        $names = $userIds ? User::query()->whereVisibleTo($actor)->whereIntegerInRaw('users.id', $userIds)
            ->get()->mapWithKeys(static fn (User $user) => [$user->id => $user->display_name])->all() : [];

        $main = $sources->retained + $this->articles($actor, $docs, $names);
        $replies = $sources->retainedReplies + $this->replies($actor, $posts, $names, $base);
        unset($docs, $doc, $posts, $post);
        [$chapters, $titles] = BookOutline::compose($request, array_map(static fn ($source) => $source['originalTitle'], $main));
        $pages = $authors = $assets = [];
        foreach ($sources->order as $id => $order) {
            $page = $main[$id];
            $editor = $entries[$id]['editorId'] ?? null;
            $page['title'] = $titles[$id];
            $page['recommendation'] = $entries[$id]['recommendation'] ?? '';
            $page['editor'] = $names[$editor] ?? '';
            if (isset($names[$editor])) $authors[$editor] = true;
            $authors += array_fill_keys($page['authorIds'], true);
            $page['mainAssetIds'] = array_values(array_unique($page['assetIds']));
            $files = array_fill_keys($page['mainAssetIds'], true);
            $selected = array_fill_keys($order, true);
            $page['replies'] = [];
            foreach ($order as $postId) {
                $reply = $replies[$postId];
                $reply['parent'] = isset($selected[$reply['parentId']]) ? $reply['parentId'] : null;
                $page['replies'][] = $reply;
                $authors += array_fill_keys($reply['authorIds'], true);
                $files += array_fill_keys($reply['assetIds'], true);
            }
            $page['assetIds'] = array_keys($files);
            $assets += $files;
            $pages[$id] = $page;
        }
        [$links, $scopeTags] = $this->dependencies($actor, $pages, $request['accessTags'] ?? [], $baseline);
        $retainedAssets = [];
        foreach ([$sources->retained, $sources->retainedReplies] as $group) {
            foreach ($group as $source) $retainedAssets += array_fill_keys($source['assetIds'], true);
        }
        return (!empty($request['chapterFiles']) ? ['chapterFiles' => true] : []) + ['template' => $request['approvedTemplate'] ?? $this->templates->freeze($request['template'] ?? self::TEMPLATE),
            'web' => $request['web'] ?? 'reader', 'introduction' => $request['introduction'] ?? '',
            'style' => PdfTemplates::style($request['style'] ?? []), 'forum' => $base, 'at' => gmdate('Y-m-d H:i:s').' UTC',
            'blockTypes' => \Local\Ext\Posts\Documents\DocumentBlocks::definitions(),
            'numberHeadings' => $request['numberHeadings'] ?? false, 'numberBlocks' => $request['numberBlocks'] ?? false,
            'chapters' => $chapters, 'pages' => $pages, 'titles' => $links, 'scopeTags' => $scopeTags,
            'authors' => array_keys($authors), 'assetIds' => array_keys($assets), 'retainedAssets' => $retainedAssets];
    }

    /** Track tag constraints by referenced discussion, including links outside this volume. */
    private function dependencies(User $actor, array &$pages, array $accessTags, array $baseline): array
    {
        $targets = $required = [];
        foreach ($pages as $page) {
            $required += array_fill_keys($page['componentSources'] ?? [], true);
            $targets += array_fill_keys($page['related'], true);
            $targets += array_fill_keys(array_column($page['refs'], 'id'), true);
            foreach ($page['replies'] as $reply) {
                $targets += array_fill_keys(array_column($reply['refs'], 'id'), true);
            }
        }
        $targets += $required;
        if (count($targets) > self::MAX_REFERENCES) throw new ApiError('export_scope_too_large', 422);
        $links = $targets ? self::documents($actor)->whereIntegerInRaw('discussions.id', array_keys($targets))
            ->pluck('title', 'id')->all() : [];
        if (array_diff_key($required, $pages + $links)) throw new ApiError('export_access_changed', 403);
        ksort($links);
        $tags = [];
        if ($this->db->getSchemaBuilder()->hasTable('discussion_tag')) {
            $rows = $this->db->table('discussion_tag')->whereIntegerInRaw('discussion_id', array_keys($pages + $links))
                ->get(['discussion_id', 'tag_id']);
            foreach ($rows as $row) $tags[$row->discussion_id][$row->tag_id] = true;
        }
        $scopeTags = array_fill_keys(array_map('intval', $accessTags), true);
        foreach ($pages as $id => &$page) {
            $scopeTags += self::sourceScope($page, $id, $links, $tags, $baseline);
            foreach ($page['replies'] as &$reply) {
                $scopeTags += self::sourceScope($reply, $id, $links, $tags, $baseline);
            }
            unset($reply);
        }
        unset($page);
        $ids = array_keys($scopeTags);
        sort($ids, SORT_NUMERIC);
        if ($ids && Tag::query()->whereVisibleTo($actor)->whereIntegerInRaw('tags.id', $ids)->count() !== count($ids)) {
            throw new ApiError('export_access_changed', 403);
        }
        return [$links, $ids];
    }

    /** An unchanged source keeps the restrictions of the links it originally exposed. */
    private static function sourceScope(array &$source, int $discussion, array &$links, array $tags, array $baseline): array
    {
        if (isset($source['sourceTags'])) {
            foreach ($source['linkedIds'] as $id) {
                if (!isset($links[$id])) throw new ApiError('export_access_changed', 403);
                $links[$id] = $baseline['titles'][$id];
            }
            return array_fill_keys($source['sourceTags'], true);
        }

        $ids = [...array_column($source['refs'], 'id'), ...($source['related'] ?? []), ...($source['componentSources'] ?? [])];
        $constraints = $tags[$discussion] ?? [];
        $linked = [];
        foreach ($ids as $target) {
            if (!isset($links[$target])) continue;
            $linked[(int) $target] = true;
            $constraints += $tags[$target] ?? [];
        }
        $source['linkedIds'] = array_keys($linked);
        $source['sourceTags'] = array_keys($constraints);
        sort($source['sourceTags'], SORT_NUMERIC);
        return $constraints;
    }
}
