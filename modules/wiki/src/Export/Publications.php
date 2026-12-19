<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\Tags\Tag;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;
use Local\Ext\Common\Tokens;

/** Reader catalogue. Never return a draft title, unpublished proof or unfiltered tag association. */
final class Publications extends Api
{
    private const PAGE = 20;
    private const BATCH = 24;
    private const MAX_BATCHES = 6;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TagDocuments $books,
        private readonly Editions $editions,
        private readonly CatalogueGrants $grants,
        private readonly ChapterFiles $files,
        private readonly Tokens $tokens
    ) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        $actor->assertCan('viewForum');
        if (isset($route['edition'])) {
            Input::fields($query, []);
            $row = $this->editions->load($actor, $route['edition']);
            $outline = $this->books->outline($row->id);
            if ($row->chapter_files) {
                $ready = $this->files->ready($row->id);
                foreach ($outline as $i => $chapter) $outline[$i]['ready'] = isset($ready[$chapter['id']]);
            }
            return $this->response($outline);
        }
        return $this->response($this->listing($actor, $query));
    }

    /** A period is a date range, not an identity. Two issues in one month are independent rows. */
    private static function scan($query, ?array $cursor)
    {
        return (clone $query)->when($cursor, fn ($q)=>$q->where(fn ($q)=>$q
            ->where('i.issue_date','<',$cursor['date'])
            ->orWhere(fn ($q)=>$q->where('i.issue_date',$cursor['date'])->where('i.id','<',$cursor['id']))))
            ->orderByDesc('i.issue_date')->orderByDesc('i.id')->limit(self::BATCH)->get();
    }

    private static function position(object $row): array
    {
        return ['date'=>$row->issue_date,'id'=>(string)$row->manuscript_id];
    }

    private function previous(User $actor, ?int $book, string $before): ?string
    {
        $query = $this->books->editions('')->where('i.issue_date','<',$before.'-01')
            ->when($book, fn ($q)=>$q->where('i.catalogue_id',$book));
        $cursor = null;
        for ($i=0; $i<self::MAX_BATCHES; $i++) {
            $rows = self::scan($query, $cursor);
            $visible = $this->books->readable($actor, $rows, false);
            if ($visible) return substr($visible[0]['issueDate'],0,7);
            if ($rows->count() < self::BATCH) break;
            $cursor = self::position($rows->last());
        }
        return null;
    }

    public function listing(User $actor, array $query): array
    {
        Input::fields($query, ['view','period','catalogueId','tagId','entry','cursor']);
        $view = Input::option($query['view'] ?? 'latest', 'view', ['latest','monthly','books','tags']);
        $book = isset($query['catalogueId']) ? (int) Input::id($query['catalogueId'], 'catalogueId') : null;
        $tag = isset($query['tagId']) ? (int) Input::id($query['tagId'], 'tagId') : null;
        $entry = isset($query['entry']) ? (int) Input::id($query['entry'], 'entry') : null;
        $monthly = $view === 'monthly';
        $period = $query['period'] ?? null;
        if ($period !== null && (!$monthly || !is_string($period) || !preg_match('/^20\d{2}-(0[1-9]|1[0-2])$/D', $period))) Input::bad('period');
        if ($tag && $view !== 'tags') Input::bad('tagId');
        $scope = 'publications:'.Input::json([$actor->id, $view, $book, $tag, $entry]);
        $cursor = isset($query['cursor']) ? $this->tokens->unpack($scope, $query['cursor'], 'cursor', 'invalid_cursor') : null;
        if ($cursor && $cursor['period'] !== $period) Input::bad('cursor');
        $latest = $view === 'latest' && !$entry;
        $base = $this->books->editions($latest ? null : ($period ?? ''))
            ->when($book, fn ($q)=>$q->where('i.catalogue_id',$book));
        if ($entry) {
            $base->join('ext_wiki_edition_pages as p', 'p.edition_id', '=', 'e.id')->where('p.discussion_id',$entry);
        }
        $tags = $titles = $items = [];
        $next = null;
        for ($i=0; $i<self::MAX_BATCHES; ++$i) {
            $batch = self::scan($base, $cursor);
            $visible = $this->books->readable($actor, $batch, $latest);
            if ($view === 'tags' && $visible) $visible = $this->byTag($actor, $visible, $tag, $tags);
            // Fallback under a restricted current issue is local to a catalogue. Use the
            // scanned coordinates for pagination and expose only authorized snapshots.
            $byId = array_column($visible, null, $latest ? 'catalogueId' : 'editionId');
            foreach ($batch as $row) {
                $item = $byId[$latest ? $row->catalogue_id : $row->id] ?? null;
                if ($monthly) {
                    $month = substr($row->issue_date,0,7);
                    if ($period === null && $item) $period = $month;
                    if ($period !== null && $month !== $period) break 2;
                }
                if ($item) {
                    if (count($items) === self::PAGE) {
                        $next = $cursor;
                        break 2;
                    }
                    $items[] = $item;
                    if ($monthly) $titles[$item['catalogueId']] = $item['title'];
                }
                $cursor = self::position($row);
            }
            if ($batch->count() < self::BATCH) break;
            if ($i === self::MAX_BATCHES-1) $next = $cursor;
        }
        if ($items && !$entry) $this->guides($items);
        $result = [
            'canManage'=>$this->grants->hasAny($actor), 'period'=>$period, 'items'=>$items,
            'next'=>$next ? $this->tokens->pack($scope, $next + ['period'=>$period]) : null,
        ];
        if ($book && $view === 'books') {
            $result['subscribed'] = !$actor->isGuest() && $this->db->table('ext_wiki_subscriptions')
                ->where(['user_id'=>$actor->id,'catalogue_id'=>$book])->exists();
        }
        if ($view === 'tags') {
            uasort($tags, fn ($a,$b)=>strnatcasecmp($a['name'], $b['name']));
            $result['tags'] = array_values($tags);
        }
        if ($monthly) {
            $result['titles'] = (object)$titles;
            $result['previous'] = !$items && !$next && $period && !isset($query['cursor']) ? $this->previous($actor,$book,$period) : null;
        }
        return $result;
    }

    /** One bounded read after visibility filtering. Never fetch manuscripts, page HTML or PDF jobs for cards. */
    private function guides(array &$items): void
    {
        $outlines = $this->db->table('ext_wiki_editions')->whereIn('id', array_column($items,'editionId'))
            ->pluck('outline','id');
        foreach ($items as &$item) {
            $outline = Input::decode($outlines[$item['editionId']] ?? null);
            $featured = array_fill_keys($item['featured'] ?? [], true);
            $match = array_fill_keys($item['chapters'] ?? [], true);
            $first = $picks = [];
            $depth = null;
            $count = 0;
            foreach ($outline as $chapter) {
                if ($depth !== null && $chapter['depth'] <= $depth) $depth = null;
                if ($depth === null && isset($match[$chapter['id']])) $depth = $chapter['depth'];
                foreach ($chapter['items'] as $article) {
                    ++$count;
                    if ($match && $depth === null) continue;
                    $row = ['id'=>$article['id'], 'title'=>$article['title']];
                    if (count($first) < 2) $first[] = $row;
                    if (isset($featured[$article['id']])) $picks[] = $row;
                }
            }
            $item['chapterCount'] = count($outline);
            $item['articleCount'] = $count;
            $item['highlights'] = $picks ?: $first;
            if ($match && $first) $item['relatedEntry'] = $first[0]['id'];
        }
        unset($item);
    }

    private function byTag(User $actor, array $items, ?int $selected, array &$tags): array
    {
        $chapters = $this->db->table('ext_wiki_chapter_tags')
            ->whereIn('edition_id', array_column($items, 'editionId'))->get();
        $links = $this->db->table('ext_wiki_tag_catalogues')
            ->whereIntegerInRaw('catalogue_id', array_column($items, 'catalogueId'))->get();
        $ids = $chapters->pluck('tag_id')->merge($links->pluck('tag_id'))->unique()->all();
        if (!$ids) return [];
        foreach (Tag::query()->whereVisibleTo($actor)->whereIntegerInRaw('tags.id', $ids)->get(['tags.id','tags.name','tags.slug']) as $t) {
            $tags[$t->id] = ['id'=>(string) $t->id, 'name'=>$t->name, 'slug'=>$t->slug];
        }
        if (!$selected || !isset($tags[$selected])) return [];
        $books = $matches = [];
        foreach ($links as $link) if ((int) $link->tag_id === $selected) $books[$link->catalogue_id] = true;
        foreach ($chapters as $row) if ((int) $row->tag_id === $selected) $matches[$row->edition_id][] = $row->chapter_id;
        $out = [];
        foreach ($items as $item) {
            $ids = $matches[$item['editionId']] ?? [];
            if ($ids || isset($books[$item['catalogueId']])) $out[] = $item + ['chapters'=>$ids];
        }
        return $out;
    }
}
