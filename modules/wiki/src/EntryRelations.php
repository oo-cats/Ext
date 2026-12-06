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
        $links = $this->db->table('ext_wiki_links')->forceIndex('ext_wiki_links_incoming')
            ->join('posts as source_post', 'source_post.id', '=', 'ext_wiki_links.source_post_id')
            ->join('discussions as source_discussion', 'source_discussion.id', '=', 'source_post.discussion_id')
            ->whereExists($visiblePosts)->whereExists($visibleDiscussions)
            ->where('ext_wiki_links.target_id', $entry->id)->where('ext_wiki_links.kind', 'citation')
            ->where('ext_wiki_links.source_post_id', '<>', $entry->first_post_id)
            ->when($before, static fn ($query) => $query->where('ext_wiki_links.source_post_id', '<', $before))
            ->orderByDesc('ext_wiki_links.source_post_id')->limit(self::PAGE_SIZE + 1);

        // Start at the target's ordered citation range so the limit can stop the scan after 21 visible posts.
        $columns = $links->getGrammar()->columnize(['source_post.id', 'source_post.discussion_id', 'source_post.number', 'source_discussion.title']);
        $posts = $links->selectRaw('STRAIGHT_JOIN '.$columns)->get();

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
