<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\Tags\Tag;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

/** Tag placement grants neither access to a book nor permission to publish it. */
final readonly class TagDocuments
{
    private const SETTINGS = 'ext_wiki_tag_settings';
    private const LINKS = 'ext_wiki_tag_catalogues';
    private const MANAGERS = 'ext_wiki_tag_managers';

    public function __construct(private ConnectionInterface $db, private ExportJobs $jobs, private ChapterFiles $chapters, private CatalogueGrants $grants) {}

    private static function visible(User $actor, array $ids): array
    {
        return Tag::query()->whereVisibleTo($actor)->whereIntegerInRaw('tags.id', $ids)->pluck('tags.id')->all();
    }

    private function manager(User $actor, int $tag): bool
    {
        if (!self::visible($actor, [$tag])) throw new ApiError('tag_unavailable', 404);
        return $actor->isAdmin() || (!$actor->isGuest() &&
            $this->db->table(self::MANAGERS)->where(['tag_id' => $tag, 'user_id' => $actor->id])->exists());
    }

    public function append(User $actor, int $tag, int $id): void
    {
        if (!$this->manager($actor,$tag)) throw new ApiError('permission_denied',403);
        $this->db->table(self::SETTINGS)->insertOrIgnore(['tag_id'=>$tag]);
        $settings = $this->db->table(self::SETTINGS)->where('tag_id',$tag);
        (clone $settings)->lockForUpdate()->first();
        $count = $this->db->table(self::LINKS)->where('tag_id',$tag)->count();
        if ($count >= 100) Input::bad('tagId');
        $this->db->table(self::LINKS)->insert(['tag_id'=>$tag,'catalogue_id'=>$id,'position'=>$count]);
        $settings->increment('version');
    }

    /** The optional filter applies to the publication date, never a draft label. */
    public function editions(?string $period = null)
    {
        $query = Editions::released($this->db)->whereColumn('i.current_id','e.id');
        if ($period === null) return $query->whereColumn('c.current_id','e.id');
        if ($period !== '') {
            $start = new \DateTimeImmutable($period.'-01 UTC');
            $query->where('i.issue_date','>=',$period.'-01')->where('i.issue_date','<',$start->modify('+1 month')->format('Y-m-d'));
        }
        return $query;
    }

    private function links(?string $period=null)
    {
        return $this->editions($period)->join(self::LINKS.' as t', 't.catalogue_id', '=', 'c.id')
            ->addSelect('t.tag_id', 't.position');
    }

    public function readable(User $actor, iterable $rows, bool $fallback = true): array
    {
        $scopes = $items = [];
        foreach ($rows as $row) $scopes[$row->id] ??= Input::decode($row->access_scope);
        $allowed = $this->jobs->permitted($actor, $scopes);
        // The most recent issue may be restricted. Look for earlier public issues only for those catalogues.
        $pending = $earlier = [];
        if ($fallback) foreach ($rows as $row) {
            if (!isset($allowed[$row->id])) $pending[$row->catalogue_id] = $row;
        }
        while ($pending) {
            $older = $this->editions('')->where(function ($q) use ($pending): void {
                foreach ($pending as $book=>$before) {
                    $q->orWhere(fn ($q)=>$q->where('i.catalogue_id',$book)->where(fn ($q)=>$q
                        ->where('i.issue_date','<',$before->issue_date)
                        ->orWhere(fn ($q)=>$q->where('i.issue_date',$before->issue_date)->where('i.id','<',$before->manuscript_id))));
                }
            })->orderByDesc('i.issue_date')->orderByDesc('i.id')->limit(24)->get();
            if ($older->isEmpty()) break;
            $available = $this->jobs->permitted($actor,$older->mapWithKeys(fn ($e)=>[$e->id=>Input::decode($e->access_scope)])->all());
            foreach ($older as $item) {
                $book = $item->catalogue_id;
                if (!isset($pending[$book])) continue;
                if (isset($available[$item->id])) {
                    $earlier[$book] = $item;
                    unset($pending[$book]);
                } else $pending[$book] = $item;
            }
            if (count($older)<24) break;
        }
        foreach ($rows as $row) {
            $placement = $row;
            if (!isset($allowed[$row->id])) {
                $row = $earlier[$row->catalogue_id] ?? null;
                if (!$row) continue;
            }
            $items[] = Editions::presentation($row) + ['tagId' => isset($placement->tag_id) ? (string) $placement->tag_id : null, 'catalogueId' => (string) $row->catalogue_id,
                'chapterFiles' => (bool) $row->chapter_files, 'editionId' => $row->id, 'title' => $row->title, 'number' => (int) $row->number,
                'publishedAt' => Input::iso($row->published_at)];
        }
        return $items;
    }

    public function summaries(User $actor, array $ids): array
    {
        $tags = self::visible($actor, $ids);
        if (!$tags) return [];
        return $this->readable($actor, $this->links()->whereIntegerInRaw('t.tag_id', $tags)->where('t.position', 0)->get());
    }

    public function documents(User $actor, int $tag, ?int $book, int $after, ?string $period=null): array
    {
        $manage = $this->manager($actor, $tag);
        $mode = $this->db->table(self::SETTINGS)->where('tag_id', $tag)->value('mode') ?? 'discussions';
        $query = $this->links()->where('t.tag_id', $tag);
        $next = $after;
        do {
            $rows = (clone $query)->where('t.position', '>=', (int) $next)->orderBy('t.position')->limit(21)->get();
            $next = $rows->count() > 20 ? (string) $rows[20]->position : null;
            $items = $this->readable($actor, $rows->take(20));
        } while (!$items && $next !== null && !$book);
        if ($after) return compact('items','next');
        $chosen = $items[0] ?? null;
        if ($book) {
            $chosen = array_column($items, null, 'catalogueId')[$book] ?? null;
            if (!$chosen && !$rows->take(20)->contains('catalogue_id', $book)) {
                $chosen = $this->readable($actor, $query->where('t.catalogue_id', $book)->get())[0] ?? null;
            }
        }
        if ($period && $book) {
            $chosen = $this->readable($actor,$this->links($period)->where(['t.tag_id'=>$tag,'t.catalogue_id'=>$book])->orderByDesc('i.issue_date')->orderByDesc('i.id')->get(),false)[0] ?? null;
        }
        $outline = $chosen ? $this->outline($chosen['editionId']) : [];
        if ($chosen) {
            $access = $this->grants->access($actor, (int)$chosen['catalogueId']);
            $chosen['canManage'] = $access['edit'] || $access['publish'] || (bool)$access['chapters'];
        }
        if ($chosen && $chosen['chapterFiles']) {
            $ready = $this->chapters->ready($chosen['editionId']);
            foreach ($outline as $i => $section) $outline[$i]['ready'] = isset($ready[$section['id']]);
        }
        return compact('mode', 'manage', 'items', 'next', 'chosen', 'outline') + ['admin' => $actor->isAdmin()];
    }

    public function outline(string $id): array
    {
        $raw = $this->db->table('ext_wiki_editions')->where('id', $id)->value('outline');
        $positions = $this->db->table('ext_wiki_pdf_positions')->where('edition_id', $id)->pluck('positions', 'discussion_id');
        $out = $path = [];
        foreach (Input::decode($raw) as $i => $chapter) {
            $path = array_slice($path, 0, $chapter['depth']);
            $path[] = $i;
            $out[$i] = array_intersect_key($chapter, array_flip(['id', 'title', 'depth'])) + ['items' => []];
            foreach ($chapter['items'] as $item) {
                $entry = $item['id'];
                $page = Input::decode($positions[$entry] ?? null)['doc-'.$entry] ?? null;
                if ($page) foreach ($path as $ancestor) $out[$ancestor]['page'] ??= $page;
                $out[$i]['items'][] = ['id' => $entry, 'title' => $item['title'], 'page' => $page];
            }
        }
        return $out;
    }

    private function available(User $actor, ?array $ids, ?int $before = null): array
    {
        if ($ids === []) return [];
        $query = $actor->isAdmin() ? $this->db->table('ext_wiki_catalogues as c')->select(['c.id as catalogue_id','c.title']) : $this->editions();
        if ($ids !== null) $query->whereIntegerInRaw('c.id', $ids);
        if ($before) $query->where('c.id', '<', $before);
        $rows = $query->orderByDesc('c.id')->limit($ids === null ? 21 : count($ids))->get();
        if ($ids === null) return [$rows->count() > 20 ? (string) $rows[19]->catalogue_id : null, $this->titles($actor, $rows->take(20))];
        return $this->titles($actor, $rows);
    }

    private function titles(User $actor, $rows): array
    {
        if ($actor->isAdmin()) return $rows->pluck('title', 'catalogue_id')->all();
        return array_column($this->readable($actor, $rows), 'title', 'catalogueId');
    }

    public function settings(User $actor, int $tag, ?int $before = null): array
    {
        if (!$this->manager($actor, $tag)) throw new ApiError('permission_denied', 403);
        $row = $this->db->table(self::SETTINGS)->where('tag_id', $tag)->first();
        $ids = $this->db->table(self::LINKS)->where('tag_id', $tag)->orderBy('position')->pluck('catalogue_id')->all();
        $titles = $this->available($actor, $ids);
        $books = [];
        foreach ($ids as $id) if (isset($titles[$id])) $books[] = ['id' => (string) $id, 'title' => $titles[$id]];
        [$next, $available] = $this->available($actor, null, $before);
        $managers = $actor->isAdmin() ? $this->db->table(self::MANAGERS)->where('tag_id', $tag)->pluck('user_id')->map(static fn ($v) => (string) $v)->all() : [];
        return compact('books', 'available', 'next', 'managers') + ['mode' => $row->mode ?? 'discussions', 'version' => (int) ($row->version ?? 0)];
    }

    public function update(User $actor, int $tag, array $body): array
    {
        $fields = ['expectedVersion', 'mode', 'books'];
        Input::fields($body, $actor->isAdmin() ? [...$fields,'managers'] : $fields, $fields);
        $ids = array_map(static fn ($v) => (int) Input::id($v, 'books'), Input::list($body['books'], 'books', 100));
        if (!in_array($body['mode'], ['documents','discussions','mixed'], true)) Input::bad('mode');
        if (!$this->manager($actor, $tag)) throw new ApiError('permission_denied', 403);
        return $this->db->transaction(function () use ($actor, $tag, $body, $ids): array {
            $this->db->table(self::SETTINGS)->insertOrIgnore(['tag_id' => $tag]);
            $settings = $this->db->table(self::SETTINGS)->where('tag_id', $tag);
            $version = (int) (clone $settings)->lockForUpdate()->value('version');
            if ($version !== $body['expectedVersion']) throw new ApiError('tag_settings_conflict', 409, meta: compact('version'));
            if (!$this->manager($actor, $tag)) throw new ApiError('permission_denied', 403);
            $links = $this->db->table(self::LINKS)->where('tag_id', $tag);
            $old = (clone $links)->orderBy('position')->pluck('catalogue_id')->all();
            $allowed = $this->available($actor, array_unique([...$old, ...$ids]));
            if (count(array_intersect_key($allowed, array_flip($ids))) !== count($ids)) Input::bad('books');
            // Keep hidden bindings in place when a delegate reorders their visible subset.
            $bindings = $order = [];
            $i = 0;
            foreach ($old as $id) {
                if (!isset($allowed[$id])) $order[] = $id;
                elseif (isset($ids[$i])) $order[] = $ids[$i++];
            }
            $order = array_merge($order, array_slice($ids, $i));
            if (count($order) > 100) Input::bad('books');
            $links->delete();
            foreach ($order as $position => $book) $bindings[] = ['tag_id' => $tag, 'catalogue_id' => $book, 'position' => $position];
            if ($order) $this->db->table(self::LINKS)->insert($bindings);
            if (isset($body['managers'])) {
                $users = array_unique(array_map(static fn ($v) => (int) Input::id($v, 'managers'), Input::list($body['managers'], 'managers', 50)));
                if (User::query()->whereKey($users)->count() !== count($users)) Input::bad('managers');
                $this->db->table(self::MANAGERS)->where('tag_id', $tag)->delete();
                if ($users) $this->db->table(self::MANAGERS)->insert(array_map(static fn ($user) =>
                    ['tag_id' => $tag, 'user_id' => $user], array_values($users)));
            }
            $settings->update(['mode' => $body['mode'], 'version' => ++$version]);
            return compact('version');
        }, 3);
    }
}
