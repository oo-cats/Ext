<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\Input;

final readonly class TaskFacts
{
    public function __construct(private ConnectionInterface $db) {}

    public function read(string $name, User $actor, array $subjects, array $args, array $window, string $asOf, bool $locked = false): array
    {
        $task = $name === 'tasks.completed_periods';
        $id = $args[$task ? 'task_id' : 'achievement_id'];
        $unknown = ['state' => 'unknown', 'reason' => 'fact_unavailable'];
        $result = array_fill_keys($subjects, $unknown);
        if (!$actor->can('viewForum')) {
            return $result;
        }
        $published = $this->db->table('ext_task_definitions')->where('mode', $task ? 'claim' : 'award')
            ->whereNotNull('published_revision')->where('id', $id);
        if (!($locked ? $published->sharedLock() : $published)->first(['id'])) {
            return $result;
        }
        $visible = $actor->hasPermission('local-ext.tasks.manage')
            ? User::query()->whereVisibleTo($actor)->whereIn('id', $subjects)->pluck('id')->map('strval')->all()
            : array_intersect($subjects, [(string) $actor->id]);
        if ($visible === []) {
            return $result;
        }
        if (!$task) {
            $query = $this->db->table('ext_achievement_awards')->where('achievement_id', $id)->whereIn('user_id', $visible);
            $rows = ($locked ? $query->sharedLock() : $query)->get(['id', 'user_id', 'status', 'revision'])->keyBy('user_id');
            foreach ($visible as $subject) {
                $row = $rows->get($subject);
                $result[$subject] = ['state' => 'known', 'value' => $row->status ?? 'not_awarded',
                    'proof' => $row ? [(string) $row->id, (int) $row->revision] : []];
            }

            return $result;
        }

        $revisions = $this->db->table('ext_task_revisions')->where('definition_id', $id)->whereNotNull('effective_at')
            ->where('effective_at', '<=', self::sqlTime($asOf))->orderBy('revision');
        $revision = ($locked ? $revisions->sharedLock() : $revisions)->first(['definition', 'effective_period_key', 'effective_at']);
        $coverage = null;
        if ($revision) {
            $definition = Input::decode($revision->definition);
            $first = TaskPeriod::byKey($definition, $revision->effective_period_key, Input::iso($revision->effective_at));
            $coverage = $first[2] ? TaskPeriod::utc($first[2]) : Input::iso($revision->effective_at);
        }
        $query = $this->db->table('ext_task_completions')->where('task_id', $id)->whereIn('user_id', $visible)
            ->where('confirmed_at', '<=', self::sqlTime($asOf))
            ->when($window['from'], fn ($q, $v) => $q->where('period_started_at', '>=', self::sqlTime($v)))
            ->when($window['until'], fn ($q, $v) => $q->where('period_started_at', '<', self::sqlTime($v)));
        if ($window['from'] === null && $coverage !== null) {
            $query->where(fn ($q) => $q->whereNull('period_started_at')->orWhere('period_started_at', '>=', self::sqlTime($coverage)));
        }
        $counts = ($locked ? $query->sharedLock() : $query)->selectRaw('user_id, count(*) as total, max(id) as last_id')->groupBy('user_id')->get()->keyBy('user_id');
        foreach ($visible as $subject) {
            $row = $counts->get($subject);
            $count = (int) ($row->total ?? 0);
            $proof = [$coverage, (string) ($row->last_id ?? 0), $count];
            $result[$subject] = $coverage !== null && ($window['from'] === null || $window['from'] >= $coverage)
                && ($window['until'] === null || $window['until'] > $coverage)
                ? ['state' => 'known', 'value' => $count, 'proof' => $proof]
                : ['state' => 'unknown', 'reason' => 'history_coverage_unverified', 'lower_bound' => $count, 'proof' => $proof];
        }

        return $result;
    }

    private static function sqlTime(string $value): string
    {
        return str_replace(['T', 'Z'], [' ', ''], $value);
    }
}
