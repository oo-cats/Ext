<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Invitations\GraduatedCount;
use Local\Ext\Wiki\WikiPost;

final readonly class Dependencies
{
    private const DEFINITIONS = ['task', 'achievement', GraduatedCount::DEPENDENCY];

    public function __construct(private ConnectionInterface $db, private \Local\Ext\Canvas\Board $canvas, private Registry $registry) {}

    public function lock(): void
    {
        $this->db->table('ext_task_graph_control')->where('id', 1)->lockForUpdate()->first();
    }

    public function publish(User $actor, string $id, int $revision, array $draft, string $effectiveAt): void
    {
        $table = $this->db->table('ext_task_dependencies');
        if ($draft['mode'] === 'award') {
            (clone $table)->where('definition_id', $id)->delete();
        }
        $targets = [];
        foreach ($this->registry->schedule($draft['condition'])['sources'] as [$kind, $source]) {
            if ($kind === PostRechecks::SOURCE && $draft['mode'] === 'award' && !$draft['autoEvaluate']) {
                continue;
            }
            $internal = in_array($kind, self::DEFINITIONS, true);
            if ($kind === 'canvas') {
                try {
                    $this->canvas->get(Input::id($source, 'boardId'), $actor);
                    $valid = true;
                } catch (ApiError) {
                    $valid = false;
                }
            } elseif (in_array($kind, ['wiki', 'wiki_body'], true)) {
                $valid = WikiPost::browsableDiscussions($actor)->whereKey($source)->exists();
            } elseif ($internal) {
                $valid = $this->db->table('ext_task_definitions')->where('mode', $kind === 'task' ? 'claim' : 'award')
                    ->whereNotNull('published_revision')->where('id', $source)->exists();
            } else {
                $valid = is_string($kind) && preg_match('/^[a-z][a-z0-9_]{0,11}$/D', $kind) && ctype_digit((string) $source);
            }
            if ($internal) {
                $targets[] = $source;
            }
            if (!$valid || ($internal && $source === $id)) {
                throw new ApiError('invalid_condition_source');
            }
            (clone $table)->insertOrIgnore([
                'definition_id' => $id, 'definition_revision' => $revision, 'source_kind' => $kind, 'source_id' => $source,
            ]);
        }
        if ($targets) {
            $this->checkDependencies($id, $targets, $effectiveAt);
        }

        if ($draft['mode'] !== 'award') {
            return;
        }
        $display = [];
        $published = $this->db->table('ext_task_definitions as d')->join('ext_task_revisions as r', static function ($join) {
            $join->on('r.definition_id', '=', 'd.id')->on('r.revision', '=', 'd.published_revision');
        })->where('d.mode', 'award')->select('d.id', 'r.definition')->get();
        foreach ($published as $node) {
            $display[$node->id] = Input::decode($node->definition)['display'] ?? ['groupKey' => 'general'];
        }
        $display[$id] = $draft['display'] ?? ['groupKey' => 'general'];
        $edges = [];
        foreach ($display as $node => $config) {
            if (isset($config['parentId'])) {
                $parent = $config['parentId'];
                if (($display[$parent]['groupKey'] ?? null) !== $config['groupKey']) {
                    throw new ApiError('invalid_display_parent');
                }
                $edges[$node][] = $parent;
            }
        }
        self::ensureAcyclic($edges, 'display_cycle');
    }

    // Keep old edges for replay. Check only revisions that can coexist with this publication.
    private function checkDependencies(string $id, array $targets, string $from): void
    {
        $rows = $this->db->table('ext_task_definitions as d')
            ->join('ext_task_revisions as r', 'r.definition_id', '=', 'd.id')->where('d.id', '<>', $id)
            ->where('r.revision', '>=', static fn ($q) => $q->from('ext_task_revisions as x')
                ->select('x.revision')->whereColumn('x.definition_id', 'd.id')
                ->where(fn ($active) => $active->whereNull('x.effective_at')->orWhere('x.effective_at', '<=', $from))
                ->orderByDesc('x.revision')->limit(1))
            ->leftJoin('ext_task_dependencies as e', static fn ($join) => $join->on('e.definition_id', '=', 'r.definition_id')
                ->on('e.definition_revision', '=', 'r.revision')->whereIn('e.source_kind', self::DEFINITIONS))
            ->get(['r.definition_id', 'r.revision', 'r.effective_at', 'e.source_id']);

        $changes = [];
        foreach ($rows as $row) {
            $at = max($from, $row->effective_at ?? $from);
            $changes[$at][$row->definition_id][$row->revision] ??= [];
            if ($row->source_id !== null) {
                $changes[$at][$row->definition_id][$row->revision][] = $row->source_id;
            }
        }
        ksort($changes);
        $edges = [$id => $targets];
        $active = [];
        foreach ($changes as $nodes) {
            // Switch all revisions at the same instant together, including removals of the last edge.
            foreach ($nodes as $node => $versions) {
                $revision = max(array_keys($versions));
                if ($revision > ($active[$node] ?? 0)) {
                    $active[$node] = $revision;
                    $edges[$node] = $versions[$revision];
                }
            }
            self::ensureAcyclic($edges, 'condition_cycle');
        }
    }

    /** @param array<string, list<string>> $edges */
    private static function ensureAcyclic(array $edges, string $reason): void
    {
        $incoming = array_fill_keys(array_keys($edges), 0);
        foreach ($edges as $sources) {
            foreach ($sources as $source) {
                $incoming[$source] = ($incoming[$source] ?? 0) + 1;
            }
        }
        $ready = array_keys($incoming, 0, true);
        $count = 0;
        while ($ready !== []) {
            $node = array_pop($ready);
            ++$count;
            foreach ($edges[$node] ?? [] as $source) {
                if (--$incoming[$source] === 0) {
                    $ready[] = $source;
                }
            }
        }
        if ($count !== count($incoming)) {
            throw new ApiError($reason);
        }
    }
}
