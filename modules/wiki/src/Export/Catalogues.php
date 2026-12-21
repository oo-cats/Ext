<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\Http\UrlGenerator;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Contracts\Cache\Repository;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\RevisionHistory;

/** A catalogue revision fixes the selection. Each publication freezes its actual contents. */
final readonly class Catalogues
{
    public const KIND = 'wiki.catalogue';

    public function __construct(private ConnectionInterface $db, private RevisionHistory $history,
        private ExportJobs $jobs, private UrlGenerator $urls, private PublicationPresets $presets, private Manuscripts $manuscripts, private EditorialRequests $requests,
        private CatalogueGrants $grants, private PdfTemplates $templates, private Repository $cache, private TagDocuments $tags) {}

    private function catalogue(int $id, bool $lock = false): object
    {
        return $this->db->table('ext_wiki_catalogues')->where('id', $id)
            ->when($lock, static fn ($q) => $q->lockForUpdate())->first() ?? throw new ApiError('catalogue_missing', 404);
    }

    public function listing(User $actor, ?int $before): array
    {
        $query = $this->db->table('ext_wiki_catalogues');
        $this->grants->restrict($query,$actor);
        $rows = $query->when($before,fn ($q)=>$q->where('id','<',$before))->orderByDesc('id')->limit(25)
            ->get(['id','title','head_id']);
        $admin = $actor->isAdmin();
        $members = $admin ? [] : $this->db->table(CatalogueGrants::TABLE)->where('user_id',$actor->id)
            ->whereIn('catalogue_id',$rows->pluck('id'))->get()->keyBy('catalogue_id');
        $rights = $items = [];
        foreach ($rows->take(24) as $row) $rights[$row->id] = CatalogueGrants::rights($admin,$members[$row->id] ?? null);
        $drafts = $this->manuscripts->summaries($rights);
        $scheduled = $this->scheduled(array_keys($rights));
        foreach ($rows->take(24) as $row) {
            $items[] = ['id'=>(string)$row->id,'title'=>$row->title,'access'=>$rights[$row->id],
                'revisionId'=>(int)$row->head_id,'canOpenNext'=>isset($scheduled[$row->id]),'manuscripts'=>$drafts[$row->id] ?? []];
        }
        return compact('items','admin') + ['next'=>count($rows)>24 ? (string)$rows[23]->id : null]
            + ($before ? [] : ['tasks'=>$this->manuscripts->taskCounts($actor)]);
    }

    private function scheduled(array $ids): array
    {
        return $this->db->table(PublicationPlans::TABLE)->whereIn('catalogue_id',$ids)
            ->where('state','active')->pluck('schedule','catalogue_id')
            ->filter(static fn ($json)=>Input::decode($json)['target'] === 'new')->all();
    }

    public function draft(User $actor, int $id): array
    {
        $access = $this->grants->requireDraft($actor, $id);
        $row = $this->catalogue($id);
        $snapshot = $this->history->get(self::KIND,(string)$id,$row->head_id)['snapshot'];
        if (!$access['edit'] && !$access['publish']) {
            $snapshot = ['selection'=>IssueDesk::restrict($snapshot['selection'],$access),'policy'=>[]];
        }
        return $snapshot + ['id'=>(string)$id,'title'=>$row->title,'revisionId'=>(int)$row->head_id,
            'access'=>$access,'canOpenNext'=>isset($this->scheduled([$id])[$id]),'manuscripts'=>$this->manuscripts->summaries([$id=>$access],null,24)[$id] ?? []];
    }

    public function selection(User $actor, object $row): array
    {
        return $this->history->get(self::KIND,(string)$row->id,(int)$row->head_id)['snapshot']['selection'];
    }

    public function create(User $actor, array $body): array
    {
        if (!$actor->isAdmin()) throw new ApiError('permission_denied',403);
        Input::fields($body, ['title','preset','tagId','tagBindings','requestId'], ['title','requestId']);
        return $this->requests->once($actor, 'create', $body, function () use ($actor, $body): array {
            $title = trim(Input::text($body['title'], 'title', 200));
            $snapshot = $this->presets->initial($actor, $title, $body);
            $id = $this->db->table('ext_wiki_catalogues')->insertGetId(compact('title'));
            if (isset($body['tagId'])) {
                $this->tags->append($actor, (int) Input::id($body['tagId'], 'tagId'), $id);
            }
            $head = $this->history->publish(self::KIND,(string)$id,$snapshot,$actor->id);
            $this->db->table('ext_wiki_catalogues')->where('id',$id)->update(['head_id'=>$head]);
            $manuscript = $this->manuscripts->create($actor,$this->catalogue($id));
            return ['id'=>(string)$id,'manuscriptId'=>(string)$manuscript->id];
        });
    }

    public function settings(User $actor, int $id, array $body): array
    {
        Input::fields($body,['selection','policy','revisionId'],['selection','revisionId']);
        $this->db->transaction(function () use ($actor,$id,$body): void {
            $row = $this->catalogue($id,true);
            if (!$this->grants->access($actor,$id,true)['edit']) throw new ApiError('permission_denied',403);
            if ((int)$row->head_id !== $body['revisionId']) throw new ApiError('catalogue_conflict',409);
            $prior = $this->history->get(self::KIND,(string)$id,$row->head_id)['snapshot'];
            $selection = BookOutline::normalize(Input::object($body['selection'],'selection'));
            $this->templates->freeze($selection['template']);
            $this->grants->checkChanges($actor,$id,$prior['selection'],$selection);
            $next = PublicationPresets::defaults($selection,Input::object($body['policy'] ?? $prior['policy'],'policy'));
            $head = $this->history->publish(self::KIND,(string)$id,$next,$actor->id);
            $this->db->table('ext_wiki_catalogues')->where('id',$id)->update(['head_id'=>$head,'title'=>$selection['title']]);
        },3);
        return $this->draft($actor,$id);
    }

    public static function describe(array $manifest): array
    {
        $snapshot = $manifest;
        unset($snapshot['at']);
        $signature = hash('sha256', Input::json($snapshot));
        $basis = PublicationContent::basis($manifest);
        $outline = [];
        $credits = 0;
        $warnings = $targets = [];
        foreach ($manifest['pages'] as $source => $page) {
            $targets[$source] = array_fill_keys(array_column($page['headings'], 'anchor'), true) + $page['bylines'];
        }
        foreach ($manifest['chapters'] as $chapter) {
            $items = [];
            foreach ($chapter['ids'] as $id) {
                $page = $manifest['pages'][$id];
                $item = ['id' => (string) $id, 'title' => $page['title'], 'revisionId' => $page['head'],
                    'digest' => hash('sha256', Input::json(PublicationContent::article($page)))];
                if (isset($basis['replies'][$id])) $item['replyDigests'] = $basis['replies'][$id];
                $items[] = $item;
                foreach ($page['bylines'] as $credit) {
                    if ($credit['names'] || $credit['source'] !== '') $credits++;
                }
                self::checkReferences($page, $page['title'], $manifest, $targets, $warnings);
                foreach ($page['replies'] as $reply) {
                    self::checkReferences($reply, $page['title'].' · 第 '.$reply['number'].' 楼', $manifest, $targets, $warnings);
                }
                foreach ($page['assetIds'] as $asset) {
                    if (!isset($manifest['assets'][$asset])) throw new ApiError('export_access_changed', 403);
                }
            }
            $outline[] = ['id' => $chapter['id'], 'depth' => $chapter['depth'], 'title' => $chapter['title'], 'items' => $items];
        }
        return compact('signature', 'outline', 'credits', 'manifest', 'basis') + [
            'warnings' => array_keys($warnings),
            'introduction' => $manifest['introduction'],
            'replyCount' => array_sum(array_map('count', $basis['replies'])),
            'review' => array_keys($basis['review']),
        ];
    }

    private static function checkReferences(array $source, string $label, array $manifest, array $targets, array &$warnings): void
    {
        if (!empty($source['missingReference'])) $warnings[$label.' → 长期引用不可用'] = true;
        $anchors = null;
        foreach ($source['refs'] as $ref) {
            $id = $ref['id'];
            $anchor = $ref['anchor'] ?? '';
            if (!empty($ref['local'])) {
                $anchors ??= array_fill_keys(array_column($source['headings'], 'anchor'), true) + $source['bylines'];
                if (!isset($anchors[$anchor])) $warnings[$label.' → #'.$anchor] = true;
            } elseif (isset($manifest['pages'][$id])) {
                if ($anchor !== '' && !isset($targets[$id][$anchor])) {
                    $warnings[$label.' → '.$manifest['pages'][$id]['title'].' #'.$anchor] = true;
                }
            } elseif (!isset($manifest['titles'][$id])) {
                $warnings[$label.' → 目标不可用'] = true;
            }
        }
    }

    public function preview(User $actor, object $row, array $selection, array $body, callable $snapshot): array
    {
        Input::fields($body,['revisionId','entry','signature'],['revisionId']);
        if ((int)$row->head_id !== $body['revisionId']) throw new ApiError('catalogue_conflict',409);
        $entry = isset($body['entry']) ? (int) Input::id($body['entry'],'entry') : null;
        if ($entry && !in_array($entry,BookOutline::ids($selection),true)) Input::bad('entry');
        // One short-lived preview per editor and manuscript. Preserve book-wide numbering and links.
        $cacheKey = 'local-ext:preview:'.$actor->id.':'.$row->id;
        if ($entry) {
            $signature = Input::text($body['signature'] ?? null,'signature',64);
            $cached = $this->cache->get($cacheKey);
            if ($cached && hash_equals($cached['signature'],$signature)
                && $cached['selection'] === hash('sha256', Input::json($selection))) {
                $this->jobs->authorizeManifest($actor,$cached['manifest']);
                return ['sample'=>$this->document($cached['manifest'])->pageHtml($entry)];
            }
        }
        $manifest = $snapshot();
        $manifest['number'] = (int)$row->last_number + 1;
        $summary = self::describe($manifest);
        if ($entry) {
            if (!hash_equals($summary['signature'],$signature)) throw new ApiError('export_preview_changed',409);
            return ['sample'=>$this->document($manifest)->pageHtml($entry)];
        }
        $summary['changes'] = $this->changes($actor, $row->current_id, $summary['outline'], $summary['introduction']);
        $document = $this->document($manifest);
        $ids = array_keys($manifest['pages']);
        $summary['sample'] = $document->pageHtml((int)$ids[0]);
        $remaining = 98304 - strlen($summary['sample']);
        $summary['samples'] = [];
        foreach (array_slice($ids,1,7) as $next) {
            if ($remaining <= 0) break;
            $html = $document->pageHtml((int)$next);
            $remaining -= strlen($html);
            if ($remaining < 0) break;
            $summary['samples'][$next] = $html;
        }
        if (count($ids) > 1 + count($summary['samples'])) {
            $this->cache->put($cacheKey,['selection'=>hash('sha256', Input::json($selection)),
                'signature'=>$summary['signature'],'manifest'=>$manifest],600);
        }
        $summary['outline'] = Editions::contents($summary['outline']);
        unset($summary['manifest'], $summary['basis']);
        return $summary + ['title'=>$row->title,'number'=>$row->last_number+1];
    }

    private function document(array $manifest): PrintDocument
    {
        $files = [];
        foreach ($manifest['assets'] as $file => $_) $files[$file] = $this->urls->to('api')->path('ext/attachments/images/'.$file);
        return new PrintDocument($manifest, $files);
    }

    public function changes(User $actor, ?string $current, array $outline, string $introduction): array
    {
        if (!$current) return [];
        $edition = $this->db->table('ext_wiki_editions')->find($current, ['outline', 'design', 'access_scope']);
        if (!$edition || !$this->jobs->permitted($actor, [Input::decode($edition->access_scope)])) return [];

        $index = static fn (array $outline) => array_column(array_merge(...array_column($outline, 'items')), null, 'id');
        $old = $index(Input::decode($edition->outline));
        $new = $index($outline);
        $design = Input::decode($edition->design);
        $changed = $replies = [];
        foreach (array_intersect_key($new, $old) as $id => $item) {
            if ($old[$id]['digest'] !== $item['digest']) $changed[] = $item['title'];
            $before = array_column($old[$id]['replyDigests'] ?? [], 1, 0);
            $after = array_column($item['replyDigests'] ?? [], 1, 0);
            if ($after === $before) continue;
            $common = array_intersect_key($after, $before);
            $replies[] = [
                'id' => (string) $id,
                'title' => $item['title'],
                'added' => count($after) - count($common),
                'removed' => count($before) - count($common),
                'changed' => count(array_diff_assoc($common, $before)),
                'reordered' => array_keys($common) !== array_keys(array_intersect_key($before, $after)),
            ];
        }
        return compact('changed', 'replies') + [
            'introduction' => $design['introduction'] !== $introduction,
            'added' => array_column(array_diff_key($new, $old), 'title'),
            'removed' => count(array_diff_key($old, $new)),
            'reordered' => array_keys(array_intersect_key($old, $new)) !== array_keys(array_intersect_key($new, $old)),
        ];
    }

    /** Called with the catalogue locked. Staging HTML and search runs later on the PDF worker. */
    public function enqueue(User $actor, object $row, array $prepared, string $key, string $hash, ?object $plan = null): array
    {
        $manifest = $prepared['manifest'];
        $this->jobs->enqueue($actor, $key, $hash, $manifest['title'], $manifest);
        // The public card may only describe content frozen for this edition.
        $intro = trim($manifest['introduction'] ?? '');
        $featured = [];
        foreach ($manifest['pages'] as $entry => $page) {
            if (trim($page['recommendation'] ?? '') === '') continue;
            $featured[] = (string)$entry;
            if (count($featured) === 2) break;
        }
        $this->db->table('ext_wiki_editions')->insert([
            'id' => $key, 'catalogue_id' => $row->catalogue_id, 'revision_id' => $manifest['catalogueRevision'], 'number' => $manifest['number'],
            'manuscript_id'=>$row->id,'note'=>$prepared['note'] ?? null,
            'design'=>Input::json(['web'=>$manifest['web'] ?? 'reader','issueLabel'=>$row->label,'issueDate'=>$row->issue_date,
                'introduction' => $intro, 'replyCount' => $prepared['replyCount'],
                'intro'=>mb_strimwidth($intro, 0, 200, '…'), 'featured'=>$featured,
                'style'=>$manifest['style'] ?? [],'cover'=>array_intersect_key($manifest['cover'] ?? [], array_flip(['source','layout','x','y','alt','credit']))]),
            'access_scope' => Input::json(ExportJobs::scope($manifest)), 'outline' => Input::json($prepared['outline']),
            'manifest_hash' => hash('sha256', Input::json($manifest)),
            'chapter_files' => !empty($manifest['chapterFiles']), 'plan_generation' => $plan?->generation, 'slot_utc' => $plan?->slot_utc,
        ] + ($prepared['hashes'] ?? PublicationContent::hashes($manifest)));
        // Discovery belongs to the frozen edition. Never expose private tag IDs in its public outline.
        $placements = [];
        foreach ($manifest['chapters'] as $chapter) {
            foreach ($chapter['displayTags'] ?? [] as $tag) {
                $placements[] = ['edition_id'=>$key, 'chapter_id'=>$chapter['id'], 'tag_id'=>$tag];
            }
        }
        if ($placements) {
            $ids = array_unique(array_column($placements, 'tag_id'));
            if (\Flarum\Tags\Tag::query()->whereVisibleTo($actor)->whereIntegerInRaw('tags.id', $ids)->count() !== count($ids)) {
                throw new ApiError('tag_unavailable', 403);
            }
            $this->db->table('ext_wiki_chapter_tags')->insert($placements);
        }
        return ['id' => $key];
    }

    public function stage(object $job, array $manifest): void
    {
        $edition = $this->db->table('ext_wiki_editions')->where('id', $job->id)->first(['outline']);
        if (!$edition) throw new ApiError('edition_unavailable', 409);
        $document = $this->document($manifest);
        $pages = [];
        foreach ($manifest['pages'] as $discussion => $page) {
            $pages[] = ['edition_id' => $job->id, 'discussion_id' => $discussion, 'html' => $document->pageHtml((int) $discussion),
                'bylines' => Input::json($page['bylines'])];
        }
        $this->db->transaction(function () use ($job, $edition, $pages): void {
            $token = $this->db->table('ext_document_exports')->where(['id' => $job->id, 'status' => 'rendering'])
                ->lockForUpdate()->value('worker_token');
            if ($token !== $job->worker_token) throw new ApiError('edition_unavailable', 409);
            if ($this->db->table('ext_wiki_edition_pages')->where('edition_id', $job->id)->exists()) return;
            foreach (array_chunk($pages, 20) as $chunk) $this->db->table('ext_wiki_edition_pages')->insert($chunk);
            ReaderIndex::store($this->db, $pages, Input::decode($edition->outline));
        }, 3);
    }
}
