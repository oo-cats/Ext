<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\Discussion\Discussion;
use Flarum\Formatter\Formatter;
use Flarum\Http\UrlGenerator;
use Flarum\Post\CommentPost;
use Flarum\Tags\Tag;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Posts\Documents\DocumentLinks;
use Local\Ext\Posts\Documents\PrintableDocument;
use Local\Ext\Posts\Documents\Types;
use Local\Ext\Wiki\Bylines;
use Local\Ext\Wiki\BylineFields;
use Local\Ext\Wiki\CoreComponent;
use Local\Ext\Wiki\EntryFields;
use Local\Ext\Wiki\Markup;
use Local\Ext\Wiki\Metadata;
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

    public function __construct(private ConnectionInterface $db, private UrlGenerator $urls, private Formatter $formatter,
        private EntryFields $fields, private WikiTypes $types, private WikiTags $categories,
        private WikiImages $images, private Types $documents, private PrintComponents $components, private PdfTemplates $templates,
        private Bylines $bylines, private StableReferences $stable) {}

    public static function documents(User $actor)
    {
        return Discussion::query()->whereVisibleTo($actor)->whereNull('discussions.hidden_at')
            ->whereIn('first_post_id', WikiPost::publishedPosts($actor)->select('posts.id'));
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
                if (!$entry || !$entry->firstPost instanceof CommentPost) {
                    continue;
                }
                $post = $entry->firstPost;
                $sourceBytes += strlen($post->parsed_content);
                if (count($docs) >= self::MAX_ENTRIES || $sourceBytes > self::MAX_SOURCE_BYTES) {
                    throw new ApiError('export_scope_too_large', 422);
                }
                [$refs, $stable] = $expanded[$id];
                foreach ($refs as $ref) {
                    $target = $ref['id'];
                    $references[$target] = true;
                    if (!isset($seen[$target])) {
                        $next[$target] = true;
                    }
                }
                if (count($references) > self::MAX_REFERENCES) {
                    throw new ApiError('export_scope_too_large', 422);
                }
                $docs[$id] = ['entry' => $entry, 'refs' => $refs, 'stable' => $stable];
            }
            $queue = array_keys(array_diff_key($next, $seen));
        }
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
    private function tagged(User $actor, array $ids, bool $children): array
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

    /** Reserve all manual positions, then all automatic positions, before suggesting any duplicates. */
    public function issueSelection(User $actor, array $selection, object $issue, array $lockedAuto = []): array
    {
        $seen = array_fill_keys(BookOutline::ids($selection), true);
        $suggestions = $origins = $byTag = $rules = [];
        $overflow = $more = $needsWindow = false;
        foreach ($selection['chapters'] as $i=>$chapter) {
            unset($selection['chapters'][$i]['rule']);
            if (isset($chapter['rule'])) $rules[$chapter['rule']['collect']][$i] = $chapter['rule'];
        }
        $remaining = self::MAX_ENTRIES - count($seen);
        // Reserve frozen articles before evaluating any explicitly changed rules.
        // An empty list means that the column was empty when the edition was locked.
        foreach ($rules['auto'] ?? [] as $i=>$rule) {
            $chapter = $selection['chapters'][$i]['id'];
            if (!isset($lockedAuto[$chapter])) continue;
            unset($rules['auto'][$i]);
            $exclude = array_fill_keys($rule['exclude'], true);
            foreach ($lockedAuto[$chapter] as $id) {
                if (isset($seen[$id]) || isset($exclude[$id])) continue;
                if (!$remaining) {
                    $overflow = $more = true;
                    break;
                }
                $selection['chapters'][$i]['entries'][] = ['id'=>(string)$id,'title'=>'','numbered'=>true];
                $seen[$id] = true;
                $origins[$id] = $chapter;
                --$remaining;
            }
        }
        foreach (['auto','suggest'] as $mode) {
            foreach ($rules[$mode] ?? [] as $i=>$rule) {
                $chapter = $selection['chapters'][$i]['id'];
                $period = $rule['window'] === 'period';
                if ($period && (empty($issue->starts_at) || empty($issue->cutoff_at))) {
                    $needsWindow = true;
                    continue;
                }
                $tagKey = Input::json([$rule['tagIds'],$rule['children']]);
                $tags = $byTag[$tagKey] ??= $rule['tagIds'] ? $this->tagged($actor,$rule['tagIds'],$rule['children']) : [];
                $query = $this->candidates($actor,$tags,'all');
                $types = $rule['types'];
                if ($types) {
                    $query->where(static function ($q) use ($types): void {
                        $q->whereIn('discussions.ext_document_type',array_diff($types,['post']));
                        if (in_array('post',$types,true)) $q->orWhereNull('discussions.ext_document_type');
                    });
                }
                if ($period) {
                    $query->where('discussions.created_at','>=',$issue->starts_at)->where('discussions.created_at','<',$issue->cutoff_at);
                }
                $limit = $mode === 'auto' ? $remaining : self::MAX_ENTRIES - count($suggestions);
                $rows = $query->whereIntegerNotInRaw('discussions.id',[...array_keys($seen),...$rule['exclude']])
                    ->orderBy($rule['order'] === 'title' ? 'discussions.title' : 'discussions.created_at')
                    ->orderBy('discussions.id')->limit($limit+1)->get(['discussions.id','discussions.title']);
                if ($rows->count() > $limit) {
                    $more = true;
                    if ($mode === 'auto') $overflow = true;
                }
                foreach ($rows->take($limit) as $row) {
                    $seen[$row->id] = true;
                    if ($mode === 'auto') {
                        $selection['chapters'][$i]['entries'][] = ['id'=>(string)$row->id,'title'=>'','numbered'=>true];
                        $origins[$row->id] = $chapter;
                        --$remaining;
                    } else {
                        $suggestions[] = ['id'=>(string)$row->id,'title'=>$row->title,'chapter'=>$chapter];
                    }
                }
            }
        }
        $ids = BookOutline::ids($selection);
        $titles = $this->visibleTitles($actor,$ids);
        return compact('selection','titles','origins','suggestions','overflow','more','needsWindow') + ['total'=>count($ids)];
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

    public function freeze(User $actor, array $request, array &$excluded = []): array
    {
        $chapterTagIds = array_map('intval', $request['accessTags'] ?? []);
        $ids = BookOutline::ids($request);
        if (!$ids) Input::bad('chapters', 'export_scope_required');
        ['docs' => $docs, 'base' => $base] = $this->collect($actor, [], $ids);
        if (count($docs) !== count($ids)) throw new ApiError('export_access_changed', 403);
        [$chapters, $titles] = BookOutline::compose($request, $docs);
        $entries = [];
        foreach ($request['chapters'] as $section) {
            foreach ($section['entries'] as $item) $entries[$item['id']] = $item;
        }
        $userIds = array_column($entries, 'editorId');
        foreach ($ids as $id) {
            $entry = $docs[$id]['entry'];
            if (!WikiPost::isCollaborative($entry) && $entry->firstPost->user_id) $userIds[] = $entry->firstPost->user_id;
        }
        $names = $userIds ? User::query()->whereVisibleTo($actor)->whereIntegerInRaw('users.id', array_unique($userIds))
            ->get()->mapWithKeys(static fn (User $user)=>[$user->id=>$user->display_name])->all() : [];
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
        $authors = [];
        $pages = $targets = $assets = $componentSources = [];
        $requests = [];
        $relations = [];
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
            // Freeze only cited, visible records. A bibliographic key is not a discussion edge.
            $sources = $bibliographies[$id] ?? [];
            $fields = [];
            foreach ($sources['fieldCitations'] ?? [] as $field) {
                $fields[$field['key']][$field['label']] = true;
            }
            $cited = $fields;
            $assetRefs = [];
            $xml = new \DOMDocument();
            if ($xml->loadXML($post->parsed_content, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) && !$xml->doctype) {
                $xpath = new \DOMXPath($xml);
                if ($isWiki) {
                    foreach ($xpath->query(Markup::COMPONENTS) as $attr) {
                        $this->components->collect($requests, $entry, $type, $attr->value);
                    }
                }
                foreach ($xpath->query('//EXTDOCREF[not(ancestor::CODE or ancestor::CODEBLOCK)]/@anchor') as $anchor) {
                    $refs[] = ['id' => (int) $id, 'anchor' => $anchor->value];
                }
                foreach ($xpath->query('//EXTCITE[not(ancestor::CODE or ancestor::CODEBLOCK)]/@keys') as $keys) {
                    foreach (explode(',', $keys->value) as $key) $cited[trim($key)] = true;
                }
                foreach ($xpath->query('//IMG[@extattachment]') as $img) {
                    $assetRefs[] = $img->getAttribute('extattachment');
                }
            }
            if ($picture = $info['image']['src'] ?? null) {
                $assetRefs[] = basename(parse_url($picture, PHP_URL_PATH));
            }
            foreach ($assetRefs as $file) {
                if (preg_match('/^[0-9a-f]{32}$/D', $file)) $assets[$file] = true;
            }
            $related = $isWiki ? array_keys($relations[$id] ?? []) : [];
            sort($related, SORT_NUMERIC);
            foreach ([...array_column($refs, 'id'), ...$related] as $target) $targets[$target] = true;
            $html = $this->formatter->render($printSources[$id] ?? $post->parsed_content, $post);
            $credits = $bylines[$id] ?? [];
            $articleAuthors = [];
            if ($credits) {
                $html = Bylines::decorate($html, $credits);
                // First appearance by account, before the public projection drops IDs.
                foreach ($credits as $credit) {
                    foreach ($credit['users'] as $i => $user) {
                        $authors[$user] = true;
                        $articleAuthors[$user] = $credit['names'][$i];
                    }
                    if (!$credit['users'] && $credit['names']) $articleAuthors['anonymous'] = $credit['names'][0];
                }
            }
            $missing = false;
            $html = StableReferences::freeze($html, $docs[$id]['stable'], $missing);
            $author = WikiPost::isCollaborative($entry) ? null : $post->user_id;
            $editor = $entries[$id]['editorId'] ?? null;
            foreach ([$author,$editor] as $person) if (isset($names[$person])) $authors[$person] = true;
            $pages[$id] = ['author'=>$names[$author] ?? '', 'editor'=>$names[$editor] ?? '',
                'recommendation'=>$entries[$id]['recommendation'] ?? '', 'title' => $titles[$id] ?? $entry->title, 'originalTitle' => $entry->title, 'head' => WikiPost::isCollaborative($entry) ? $entry->ext_wiki_head_commit_id : null,
                'post' => (int) $post->id, 'html' => $html, 'bylines' => BylineFields::expose($credits),
                'headings' => DocumentLinks::headings(Metadata::body($post->content, $isWiki)), 'assetIds' => array_values(array_unique($assetRefs)),
                'info' => $info, 'related' => $related, 'refs' => $refs];
            if ($articleAuthors) $pages[$id]['bylineAuthors'] = array_values($articleAuthors);
            if ($cited) {
                $pages[$id]['bibliography'] = array_intersect_key(array_column($sources['bibliography'] ?? [], null, 'key'), $cited);
                $pages[$id]['fieldCitations'] = array_map('array_keys', $fields);
            }
            if ($missing) $pages[$id]['missingReference'] = true;
        }
        $this->components->freeze($actor, $requests, $pages, $assets, $componentSources);
        $targets += $componentSources;
        if (count($targets) > self::MAX_REFERENCES) throw new ApiError('export_scope_too_large', 422);
        $links = $targets ? self::documents($actor)->whereIntegerInRaw('discussions.id', array_keys($targets))->pluck('title', 'id')->all() : [];
        ksort($links);
        if (array_diff_key($componentSources, $pages + $links)) throw new ApiError('export_access_changed', 403);
        // Entries outside the volume may still contribute a title. Preserve their original access scope too.
        $scopeIds = array_keys($pages + $links);
        $tags = $this->db->getSchemaBuilder()->hasTable('discussion_tag')
            ? $this->db->table('discussion_tag')->whereIntegerInRaw('discussion_id', $scopeIds)->distinct()
                ->pluck('tag_id')->map(static fn ($value) => (int) $value)->all() : [];
        $scopeTags = array_values(array_unique([...$chapterTagIds, ...$tags]));
        sort($scopeTags, SORT_NUMERIC);
        if ($scopeTags && Tag::query()->whereVisibleTo($actor)->whereIntegerInRaw('tags.id', $scopeTags)->count() !== count($scopeTags)) {
            throw new ApiError('export_access_changed', 403);
        }
        return (!empty($request['chapterFiles']) ? ['chapterFiles' => true] : []) + ['template' => $request['approvedTemplate'] ?? $this->templates->freeze($request['template'] ?? self::TEMPLATE),
            'web' => $request['web'] ?? 'reader', 'introduction' => $request['introduction'] ?? '',
            'style' => PdfTemplates::style($request['style'] ?? []), 'forum' => $base, 'at' => gmdate('Y-m-d H:i:s').' UTC',
            'blockTypes' => \Local\Ext\Posts\Documents\DocumentBlocks::definitions(),
            'numberHeadings' => $request['numberHeadings'] ?? false, 'numberBlocks' => $request['numberBlocks'] ?? false,
            'chapters' => $chapters, 'pages' => $pages, 'titles' => $links, 'scopeTags' => $scopeTags,
            'authors' => array_keys($authors), 'assetIds' => array_keys($assets)];
    }
}
