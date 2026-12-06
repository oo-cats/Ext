<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Local\Ext\Common\Input;

final readonly class SearchTerms
{
    public function __construct(private ConnectionInterface $db) {}

    public function replace(int $id, ?string $title, array $aliases = []): void
    {
        $terms = $this->db->table('ext_wiki_terms');
        $current = (clone $terms)->where('discussion_id', $id)->where('kind', 'name');
        $before = (clone $current)->pluck('term')->all();
        $names = $title === null ? [] : array_unique(array_map(self::normalize(...), [$title, ...$aliases]));
        $removed = array_diff($before, $names);
        $added = array_diff($names, $before);
        if ($removed !== []) {
            $current->whereIn('term', $removed)->delete();
        }
        if ($added !== []) {
            $terms->insert(array_map(static fn (string $name) => ['kind' => 'name', 'term' => $name, 'discussion_id' => $id], array_values($added)));
        }
    }

    /** @param list<array{key: string, label: string}> $items */
    public function replaceTags(int $id, array $items): void
    {
        $terms = $this->db->table('ext_wiki_terms');
        $current = (clone $terms)->where('discussion_id', $id)->where('kind', 'tag');
        $before = (clone $current)->pluck('label', 'term')->all();
        $wanted = array_column($items, 'label', 'key');
        $removed = array_keys(array_diff_key($before, $wanted));
        if ($removed !== []) {
            $current->whereIn('term', array_map('strval', $removed))->delete();
        }
        $changed = array_filter($items, static fn (array $item) => ($before[$item['key']] ?? null) !== $item['label']);
        if ($changed !== []) {
            $terms->upsert(array_map(static fn (array $item) => [
                'kind' => 'tag', 'term' => $item['key'], 'discussion_id' => $id, 'label' => $item['label'],
            ], array_values($changed)), ['kind', 'term', 'discussion_id'], ['label']);
        }
    }

    /** @param list<string> $keys */
    public function filterTags(Builder $entries, array $keys): void
    {
        foreach ($keys as $key) {
            $entries->whereIn('discussions.id', $this->db->table('ext_wiki_terms')->where('kind', 'tag')
                ->where('term', $key)->select('discussion_id'));
        }
    }

    public function tagPage(Builder $visible, string $prefix, string $after, array $except, int $limit = 21): array
    {
        $matches = $this->matchingTagRows($visible)->where('term', '>', $after)->whereNotIn('term', $except);
        if ($prefix !== '') {
            $matches->whereRaw("term LIKE ? ESCAPE '!'", [self::prefixPattern($prefix)]);
        }

        return $this->tagLabels($matches, $limit);
    }

    public function existingTags(Builder $visible, array $keys): array
    {
        return $keys === [] ? [] : array_column($this->tagLabels(
            $this->matchingTagRows($visible)->whereIn('term', $keys), count($keys)), 'label', 'key');
    }

    private function matchingTagRows(Builder $visible): \Illuminate\Database\Query\Builder
    {
        $visibility = (clone $visible)->whereColumn('discussions.id', 'ext_wiki_terms.discussion_id')->selectRaw('1')->toBase();

        return $this->db->table('ext_wiki_terms')->where('kind', 'tag')->whereExists($visibility);
    }

    private function tagLabels(\Illuminate\Database\Query\Builder $matches, int $limit): array
    {
        $matches->selectRaw('STRAIGHT_JOIN term, MIN(discussion_id) AS first_discussion_id')
            ->groupBy('term')->orderBy('term')->limit($limit);

        return $this->db->table('ext_wiki_terms as tag_label')->joinSub($matches, 'match_tag', static function ($join): void {
            $join->on('match_tag.term', '=', 'tag_label.term')->on('match_tag.first_discussion_id', '=', 'tag_label.discussion_id');
        })->where('tag_label.kind', 'tag')->orderBy('tag_label.term')
            ->get(['tag_label.term', 'tag_label.label'])->map(static fn ($row) => ['key' => $row->term, 'label' => $row->label])->all();
    }

    public function suggest(User $actor, string $query): array
    {
        $query = self::normalize($query);
        if ($query === '') {
            return [];
        }
        if (!mb_check_encoding($query, 'UTF-8')) {
            Input::bad('q');
        }
        $visible = WikiPost::browsableDiscussions($actor)->select('discussions.id');
        $matches = $this->db->table('ext_wiki_terms')->where('kind', 'name')->whereIn('discussion_id', $visible)
            ->whereRaw("term LIKE ? ESCAPE '!'", [self::prefixPattern($query)])
            ->select('discussion_id')->selectRaw('MAX(term = ?) AS exact_match, MIN(term) AS best_term', [$query])
            ->groupBy('discussion_id')->orderByDesc('exact_match')->orderBy('best_term')->orderBy('discussion_id')->limit(8);

        return $this->db->table('discussions')->joinSub($matches, 'match_term', 'match_term.discussion_id', '=', 'discussions.id')
            ->orderByDesc('match_term.exact_match')->orderBy('match_term.best_term')->orderBy('discussions.id')
            ->get(['discussions.id', 'discussions.title'])->map(static fn ($row) => [
                'id' => (string) $row->id, 'title' => $row->title,
            ])->all();
    }

    private static function normalize(string $name): string
    {
        return mb_strtolower(trim($name), 'UTF-8');
    }

    private static function prefixPattern(string $query): string
    {
        return strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }
}
