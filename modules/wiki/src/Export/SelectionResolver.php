<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

/** Resolve editorial placement before projecting the chapters an editor can see. */
final class SelectionResolver
{
    /** @var array<int, string> Discussion IDs reserved by manual or locked entries. */
    private array $reserved = [];
    private array $locked = [];
    private array $automatic = [];
    private array $suggested = [];
    private array $tags = [];

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly ExportPlan $sources,
        private readonly User $actor,
        private readonly object $issue,
        private readonly array $selection,
        array $lockedAuto,
    ) {
        foreach ($selection['chapters'] as $chapter) {
            foreach ($chapter['entries'] as $item) {
                $this->reserved[$item['id']] = $chapter['id'];
            }
        }

        foreach ($selection['chapters'] as $chapter) {
            if (!isset($chapter['rule'])) continue;
            $key = $chapter['id'];
            $rule = $chapter['rule'];
            if ($rule['collect'] === 'suggest') {
                $this->suggested[$key] = $rule;
            } elseif (!isset($lockedAuto[$key])) {
                $this->automatic[$key] = $rule;
            } else {
                // An explicitly empty lock must not re-run the rule.
                $exclude = array_flip($rule['exclude']);
                foreach ($lockedAuto[$key] as $id) {
                    if (isset($this->reserved[$id]) || isset($exclude[$id])) continue;
                    $this->reserved[$id] = $key;
                    $this->locked[$key][] = $id;
                }
            }
        }
    }

    /** Ownership checks read IDs only. Titles must come from the actor's printable set. */
    private function matches(array $rule, bool $withTitles): ?Builder
    {
        $query = $withTitles
            ? $this->sources->printable($this->actor)->toBase()->select('discussions.id', 'discussions.title')
            : $this->db->table('discussions')->select('discussions.id');
        if ($rule['window'] === 'period') {
            if (empty($this->issue->starts_at) || empty($this->issue->cutoff_at)) return null;
            $query->where('discussions.created_at', '>=', $this->issue->starts_at)
                ->where('discussions.created_at', '<', $this->issue->cutoff_at);
        }
        $tags = $rule['tagIds'];
        if ($tags) {
            $links = $this->db->table('discussion_tag')->select('discussion_id');
            if ($withTitles) {
                $key = Input::json([$tags, $rule['children']]);
                $tags = $this->tags[$key] ??= $this->sources->tagged($this->actor, $tags, $rule['children']);
                $links->whereIntegerInRaw('tag_id', $tags);
            } else {
                // Other chapters only participate in ownership. Never resolve their private tag names.
                $links->whereIntegerInRaw('tag_id', $tags);
                if ($rule['children']) {
                    $links->orWhereIn('tag_id', $this->db->table('tags')->select('id')->whereIntegerInRaw('parent_id', $tags));
                }
            }
            $query->whereIn('discussions.id', $links);
        }
        if ($types = $rule['types']) {
            $query->where(static function (Builder $q) use ($types): void {
                $q->whereIn('discussions.ext_document_type', array_diff($types, ['post']));
                if (in_array('post', $types, true)) $q->orWhereNull('discussions.ext_document_type');
            });
        }
        return $query->whereIntegerNotInRaw('discussions.id', $rule['exclude']);
    }

    /** For the few IDs a command touches. Never fetch unrelated articles or let a suggestion reserve a place. */
    public function owners(array $ids): array
    {
        $remaining = array_fill_keys($ids, true);
        $owners = array_intersect_key($this->reserved, $remaining);
        $remaining = array_diff_key($remaining, $owners);
        foreach ($this->automatic as $key => $rule) {
            if (!$remaining) break;
            $query = $this->matches($rule, false);
            if (!$query) continue;
            foreach ($query->whereIntegerInRaw('discussions.id', array_keys($remaining))->pluck('discussions.id') as $id) {
                $owners[$id] = (string) $key;
                unset($remaining[$id]);
            }
        }
        return $owners;
    }

    /** Called under the manuscript lock. Dormant picks can be removed but never expanded or reordered. */
    public function validateChanges(self $original, array $rights): void
    {
        $before = array_column($original->selection['chapters'], null, 'id');
        $newManual = $edits = [];
        foreach ($this->selection['chapters'] as $chapter) {
            $key = $chapter['id'];
            $old = $before[$key] ?? [];
            if ($old === $chapter) continue;
            if (!$rights['edit']) {
                $added = array_diff(array_column($chapter['entries'], 'id'), array_column($old['entries'] ?? [], 'id'));
                foreach ($added as $id) $newManual[$id] = true;
            }
            foreach ($chapter['replies'] ?? [] as $id => $ids) {
                $former = $old['replies'][$id] ?? [];
                if ($former === $ids || array_values(array_intersect($former, $ids)) === $ids) continue;
                if (isset($edits[$id])) throw new ApiError('issue_conflict', 409);
                $edits[$id] = [$key, $ids];
            }
        }
        if ($newManual) {
            foreach ($original->owners(array_keys($newManual)) as $owner) {
                if (!in_array($owner, $rights['chapters'], true)) throw new ApiError('issue_conflict', 409);
            }
        }
        if (!$edits) return;

        $targets = array_keys($edits);
        $first = $this->sources->printable($this->actor)->whereIntegerInRaw('discussions.id', $targets)
            ->pluck('discussions.first_post_id', 'discussions.id')->all();
        $owners = $this->owners($targets);
        $expected = [];
        foreach ($edits as $discussion => [$key, $posts]) {
            if (!isset($first[$discussion]) || ($owners[$discussion] ?? null) !== $key) {
                throw new ApiError('issue_conflict', 409);
            }
            foreach ($posts as $post) {
                if (isset($expected[$post]) || $post === (string) $first[$discussion]) Input::bad('replies');
                $expected[$post] = $discussion;
            }
        }
        foreach (array_chunk(array_keys($expected), 1000) as $chunk) {
            $actual = PostSources::visible($this->actor)->whereIntegerInRaw('posts.id', $chunk)
                ->toBase()->pluck('posts.discussion_id', 'posts.id');
            foreach ($chunk as $post) {
                if ((int) $actual->get($post) !== $expected[$post]) throw new ApiError('export_access_changed', 403);
            }
        }
    }

    public function resolve(?array $access = null): array
    {
        $selection = $access ? IssueDesk::restrict($this->selection, $access) : $this->selection;
        $indices = array_flip(array_column($selection['chapters'], 'id'));
        $remaining = ExportPlan::MAX_ENTRIES - count(BookOutline::ids($selection));
        $origins = $suggestions = $occupied = [];
        $seen = $this->reserved;
        $overflow = $more = $needsWindow = false;

        foreach ($this->locked as $chapter => $ids) {
            if (!isset($indices[$chapter])) continue;
            foreach ($ids as $id) {
                if (!$remaining) {
                    $overflow = $more = true;
                    break;
                }
                $origins[$id] = (string) $chapter;
                --$remaining;
            }
        }

        foreach ([$this->automatic, $this->suggested] as $rules) {
            foreach ($rules as $chapter => $rule) {
                $auto = $rule['collect'] === 'auto';
                if (!isset($indices[$chapter])) {
                    if ($auto && ($prior = $this->matches($rule, false))) $occupied[] = $prior;
                    continue;
                }
                $query = $this->matches($rule, true);
                if (!$query) {
                    $needsWindow = true;
                    continue;
                }
                $query->whereIntegerNotInRaw('discussions.id', array_keys($seen));
                foreach ($occupied as $prior) $query->whereNotIn('discussions.id', $prior);
                $limit = $auto ? $remaining : ExportPlan::MAX_ENTRIES - count($suggestions);
                $rows = $query->orderBy($rule['order'] === 'title' ? 'discussions.title' : 'discussions.created_at')
                    ->orderBy('discussions.id')->limit($limit + 1)->get();
                if ($rows->count() > $limit) {
                    $more = true;
                    if ($auto) $overflow = true;
                }
                foreach ($rows->take($limit) as $row) {
                    $seen[$row->id] = (string) $chapter;
                    if ($auto) {
                        $origins[$row->id] = (string) $chapter;
                        --$remaining;
                    } else {
                        $suggestions[] = ['id' => (string) $row->id, 'title' => $row->title, 'chapter' => (string) $chapter];
                    }
                }
            }
        }

        foreach ($origins as $id => $chapter) {
            $selection['chapters'][$indices[$chapter]]['entries'][] = ['id' => (string) $id, 'title' => '', 'numbered' => true];
        }
        foreach ($selection['chapters'] as &$chapter) {
            unset($chapter['rule']);
            if (!isset($chapter['replies'])) continue;
            $valid = array_flip(array_column($chapter['entries'], 'id'));
            $chapter['replies'] = array_intersect_key($chapter['replies'], $valid);
            if (!$chapter['replies']) unset($chapter['replies']);
        }
        unset($chapter);

        $ids = BookOutline::ids($selection);
        $titles = $firstPostIds = [];
        if ($ids) {
            $rows = $this->sources->printable($this->actor)->whereIntegerInRaw('discussions.id', $ids)
                ->get(['discussions.id', 'discussions.title', 'discussions.first_post_id']);
            foreach ($rows as $row) {
                $titles[$row->id] = $row->title;
                $firstPostIds[$row->id] = (string) $row->first_post_id;
            }
        }

        return compact('selection', 'titles', 'origins', 'firstPostIds', 'suggestions', 'overflow', 'more', 'needsWindow')
            + ['total' => count($ids)];
    }
}
