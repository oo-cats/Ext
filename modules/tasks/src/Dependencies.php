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

    public function __construct(private ConnectionInterface $db, private \Local\Ext\Canvas\Board $canvas) {}

    public function lock(): void
    {
        $this->db->table('ext_task_graph_control')->where('id', 1)->lockForUpdate()->first();
    }

    public function publish(User $actor, string $id, int $revision, array $draft): void
    {
        $table = $this->db->table('ext_task_dependencies');
        if ($draft['mode'] === 'award') {
            (clone $table)->where('definition_id', $id)->delete();
        }
        if (isset($draft['participation'])) {
            foreach (PostRechecks::sources($draft['condition']) as $source) {
                (clone $table)->insertOrIgnore(['definition_id' => $id, 'definition_revision' => $revision,
                    'source_kind' => PostRechecks::SOURCE, 'source_id' => $source]);
            }
        }
        foreach (DomainCondition::sources($draft['condition']) as [$kind, $source]) {
            $internal = in_array($kind, self::DEFINITIONS, true);
            if ($kind === 'canvas') {
                try {
                    $this->canvas->get(Input::id($source, 'boardId'), $actor);
                    $valid = true;
                } catch (ApiError) {
                    $valid = false;
                }
            } elseif ($kind === 'wiki') {
                $valid = WikiPost::browsableDiscussions($actor)->whereKey($source)->exists();
            } else {
                $valid = $this->db->table('ext_task_definitions')->where('mode', $kind === 'task' ? 'claim' : 'award')
                    ->whereNotNull('published_revision')->where('id', $source)->exists();
            }
            if (!$valid || ($internal && $source === $id)) {
                throw new ApiError('invalid_condition_source');
            }
            (clone $table)->insertOrIgnore([
                'definition_id' => $id, 'definition_revision' => $revision, 'source_kind' => $kind, 'source_id' => $source,
            ]);
        }
        $edges = [];
        foreach ($table->whereIn('source_kind', self::DEFINITIONS)->get(['definition_id', 'source_id']) as $edge) {
            $edges[$edge->definition_id][] = $edge->source_id;
        }
        self::ensureAcyclic($edges, 'condition_cycle');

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
