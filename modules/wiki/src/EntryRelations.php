<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Discussion\Discussion;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;

final readonly class EntryRelations
{
    private const PAGE_SIZE = 20;

    public function __construct(private ConnectionInterface $db, private WikiImages $images) {}

    public function related(Discussion $entry, User $actor, int $before): array
    {
        $incoming = $this->db->table('ext_wiki_links')->where('target_id', $entry->id)->where('kind', 'manual')->select('source_post_id');
        $relatedIds = $this->db->table('ext_wiki_links')->where('source_post_id', $entry->first_post_id)->where('kind', 'manual')
            ->when($before, static fn ($links) => $links->where('target_id', '<', $before))->select('target_id')
            ->union(Discussion::query()->whereIn('first_post_id', $incoming)
                ->when($before, static fn (Builder $query) => $query->where('id', '<', $before))->select('id')->toBase());
        $items = WikiPost::browsableDiscussions($actor)->where('id', '<>', $entry->id)
            ->whereIn('id', $relatedIds)
            ->orderByDesc('id')->limit(self::PAGE_SIZE + 1)->get(['id', 'title', 'first_post_id']);
        return $this->relatedPage($items, $actor);
    }

    public static function additions(User $actor, array $related, array $stored): array
    {
        $added = array_diff($related, $stored);
        if ($added && WikiPost::browsableDiscussions($actor)->whereIntegerInRaw('id', $added)->count() !== count($added)) {
            throw new \Flarum\Foundation\ValidationException(['related' => '有无法访问的关联条目。']);
        }
        return $added;
    }

    public function draft(?Discussion $entry, User $actor, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ($entry && in_array((int) $entry->id, $ids, true)) {
            throw new \Flarum\Foundation\ValidationException(['relatedIds' => '关联条目不能包含当前条目。']);
        }
        if (!$entry && !$ids) return ['items' => [], 'next' => null];
        $visible = WikiPost::browsableDiscussions($actor);
        $existing = $entry && $ids ? $this->db->table('ext_wiki_links')->where('source_post_id', $entry->first_post_id)
            ->where('kind', 'manual')->pluck('target_id')->all() : [];
        self::additions($actor, $ids, $existing);
        $items = $visible->where(function ($q) use ($entry, $ids) {
            $q->whereIntegerInRaw('id', $ids);
            if ($entry) {
                $q->orWhereIn('first_post_id', $this->db->table('ext_wiki_links')->where('target_id', $entry->id)
                    ->where('kind', 'manual')->select('source_post_id'));
            }
        })->orderByDesc('id')->limit(self::PAGE_SIZE + 1)->get(['id', 'title', 'first_post_id']);
        return $this->relatedPage($items, $actor);
    }

    private function relatedPage(\Illuminate\Support\Collection $items, User $actor): array
    {
        $images = $this->images->forPosts($actor, $items->pluck('first_post_id')->all());

        return $this->page($items->all(), static fn (Discussion $item) => [
            'id' => (int) $item->id, 'title' => $item->title, 'type' => WikiDocument::TYPE, 'image' => $images[$item->first_post_id] ?? null,
        ]);
    }

    public function backlinks(Discussion $entry, User $actor, int $before): array
    {
        $visiblePosts = WikiPost::publishedPosts($actor)->whereColumn('posts.id', 'source_post.id')->selectRaw('1')->toBase();
        $visibleDiscussions = Discussion::query()->whereVisibleTo($actor)->whereNull('discussions.hidden_at')
            ->whereColumn('discussions.id', 'source_discussion.id')->selectRaw('1')->toBase();
        $direct = $this->db->table('ext_wiki_links')->forceIndex('ext_wiki_links_incoming')
            ->where('target_id', $entry->id)->where('kind', 'citation');
        $stable = $this->db->table('ext_wiki_references as r')
            ->join('ext_wiki_reference_uses as u', 'u.code', '=', 'r.code')
            ->where('r.discussion_id', $entry->id)->whereNotNull('r.anchor')->distinct();

        // Bound both ordered ranges before merging. One source may cite several positions.
        $visible = static function ($query, string $source) use ($visiblePosts, $visibleDiscussions, $entry, $before) {
            $columns = $query->getGrammar()->columnize(['source_post.id', 'source_post.discussion_id', 'source_post.number', 'source_discussion.title']);
            return $query->join('posts as source_post', 'source_post.id', '=', $source)
                ->join('discussions as source_discussion', 'source_discussion.id', '=', 'source_post.discussion_id')
                ->whereExists($visiblePosts)->whereExists($visibleDiscussions)
                ->where($source, '<>', $entry->first_post_id)
                ->when($before, static fn ($q) => $q->where($source, '<', $before))
                ->selectRaw('STRAIGHT_JOIN '.$columns)->orderByDesc('source_post.id')->limit(self::PAGE_SIZE + 1);
        };
        $posts = $visible($direct, 'ext_wiki_links.source_post_id')
            ->union($visible($stable, 'u.source_post_id'))->orderByDesc('id')->limit(self::PAGE_SIZE + 1)->get();

        return $this->page($posts->all(), static fn (\stdClass $post) => [
            'id' => (string) $post->id,
            'discussionId' => (string) $post->discussion_id,
            'number' => (int) $post->number,
            'title' => $post->title,
        ]);
    }

    private function page(array $rows, callable $project): array
    {
        $items = array_map($project, array_slice($rows, 0, self::PAGE_SIZE));

        return ['items' => $items, 'next' => count($rows) > self::PAGE_SIZE ? (int) end($items)['id'] : null];
    }
}
