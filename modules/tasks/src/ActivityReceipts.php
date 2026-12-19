<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Illuminate\Database\ConnectionInterface;

/** Resolve the current member's receipts to the activity and title at settlement. */
final readonly class ActivityReceipts
{
    public function __construct(private ConnectionInterface $db) {}

    public function targets(string $user, string $kind, array $ids): array
    {
        if (!$ids || !in_array($kind, ['task_claim', 'achievement_award'], true)) return [];
        $task = $kind === 'task_claim';
        $column = $task ? 'c.task_id' : 'c.achievement_id';
        $rows = $this->db->table(($task ? 'ext_task_claims' : 'ext_achievement_awards').' as c')
            ->join('ext_task_revisions as r', static fn ($join) => $join->on('r.definition_id', '=', $column)
                ->on('r.revision', '=', 'c.definition_revision'))
            ->where('c.user_id', $user)->whereIn('c.id', $ids)
            ->get(['c.id', $column.' as activity_id', 'r.definition->title as title', ...($task ? ['c.period_key'] : [])]);

        return $rows->mapWithKeys(static fn ($row) => [$row->id => [
            'activityId' => (string) $row->activity_id, 'title' => $row->title,
            ...($task ? ['periodKey' => $row->period_key] : []),
        ]])->all();
    }
}
