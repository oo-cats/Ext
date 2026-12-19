<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Tags\Tag;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

final readonly class WikiRevisionIndex
{
    public function __construct(private ConnectionInterface $db) {}

    public function record(int $id, array $snapshot): void
    {
        $this->db->table('ext_wiki_revision_headers')->insert(['commit_id' => $id, 'title' => $snapshot['title']]);
        $tags = array_map(static fn ($tag) => ['commit_id' => $id, 'tag_id' => (int) $tag], $snapshot['tagIds']);
        if ($tags !== []) $this->db->table('ext_wiki_revision_tags')->insert($tags);
    }

    /** Missing/deleted historical tags and unindexed commits are invisible. Apply before pagination. */
    public static function visible(Builder $commits, User $actor, string $id = 'ext_revision_commits.id'): void
    {
        $commits->whereExists(static fn ($q) => $q->selectRaw('1')->from('ext_wiki_revision_headers as header')
            ->whereColumn('header.commit_id', $id))
            ->whereNotExists(static fn ($q) => $q->selectRaw('1')->from('ext_wiki_revision_tags as historical')
                ->whereColumn('historical.commit_id', $id)
                ->whereNotIn('historical.tag_id', Tag::query()->whereVisibleTo($actor)->select('tags.id')));
    }
}
