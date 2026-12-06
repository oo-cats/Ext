<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final readonly class Rechecks
{
    public function __construct(private ConnectionInterface $db, private TaskDefinitions $definitions) {}

    public function notify(string $kind, string $source, string|array $subject, string $occurred): void
    {
        $subjects = (array) $subject;
        if ($subjects === []) {
            return;
        }
        sort($subjects, SORT_NUMERIC);
        $currentPeriodOnly = $kind === PostRechecks::SOURCE;
        $targets = $currentPeriodOnly ? $this->definitions->live('claim', now: $occurred)
            ->join('ext_task_dependencies as dep', static fn ($join) => $join
                ->on('dep.definition_id', '=', 'definitions.id')->on('dep.definition_revision', '=', 'revisions.revision'))
            ->where('dep.source_kind', $kind)->where('dep.source_id', $source)->where('definitions.enabled', true)
            ->select('definitions.id', 'definitions.mode', 'revisions.revision as published_revision', 'revisions.definition', 'revisions.revision')
            ->orderBy('definitions.id')->get()
            : $this->db->table('ext_task_dependencies as dep')->join('ext_task_definitions as d', 'd.id', '=', 'dep.definition_id')
            ->join('ext_task_revisions as r', static function ($join) {
                $join->on('dep.definition_id', '=', 'r.definition_id')->on('dep.definition_revision', '=', 'r.revision');
            })->where('dep.source_kind', $kind)->where('dep.source_id', $source)
            ->where('d.enabled', true)->orderBy('dep.definition_id')->orderBy('dep.definition_revision')
            ->get(['d.id', 'd.mode', 'd.published_revision', 'r.definition', 'r.revision']);
        foreach ($targets as $target) {
            $snapshot = Input::decode($target->definition);
            if ($target->mode === 'award') {
                if ((int) $target->published_revision === (int) $target->revision && $snapshot['autoEvaluate']) {
                    foreach ($subjects as $id) {
                        $this->enqueue((string) $target->id, $id, 'lifetime', (int) $target->revision);
                    }
                }
                continue;
            }
            if (!isset($snapshot['participation'])) {
                continue;
            }
            [$period] = TaskPeriod::at($snapshot, $occurred);
            $effective = $currentPeriodOnly ? $target : $this->definitions->live('claim', period: $period, now: $occurred)->where('definitions.id', $target->id)->first();
            if ($effective === null || (int) $effective->published_revision !== (int) $target->revision) {
                continue;
            }
            $eligible = $snapshot['participation'] === 'opt_in' ? $this->db->table('ext_task_participations')->where([
                'task_id' => $target->id, 'period_key' => $period,
            ])->whereIn('user_id', $subjects)->orderBy('user_id')->pluck('user_id')->map('strval')->all() : $subjects;
            if ($currentPeriodOnly && $eligible !== []) {
                $completed = $this->db->table('ext_task_completions')->where(['task_id' => $target->id, 'period_key' => $period])
                    ->whereIn('user_id', $eligible)->pluck('user_id')->all();
                $eligible = array_diff($eligible, $completed);
            }
            foreach ($eligible as $id) {
                $this->enqueue((string) $target->id, $id, $period, (int) $target->revision);
            }
        }
    }

    public function enqueue(string $definition, string $subject, string $period, int $revision): array
    {
        $identity = ['definition_id' => $definition, 'user_id' => $subject, 'period_key' => $period];
        // A running lease remains owned until its current holder observes the new generation.
        $this->db->table('ext_task_rechecks')->upsert([$identity + [
            'definition_revision' => $revision, 'state' => 'pending', 'due_at' => self::time(),
        ]], array_keys($identity), [
            'definition_revision', 'due_at', 'attempts' => 0, 'last_error' => null,
            'generation' => $this->db->raw('generation + 1'),
            'state' => $this->db->raw("CASE WHEN state = 'running' THEN 'running' ELSE 'pending' END"),
        ]);

        return ['status' => 'queued', 'definitionId' => $definition, 'subjectId' => $subject, 'periodKey' => $period,
            'definitionRevision' => $revision];
    }

    public function claim(): ?object
    {
        return $this->db->transaction(function (): ?object {
            $query = $this->db->table('ext_task_rechecks');
            $now = self::time();
            $row = (clone $query)->where('state', 'running')->where('lease_until', '<=', $now)
                ->orderBy('lease_until')->orderBy('id')->lock('for update skip locked')->first()
                ?? (clone $query)->where('state', 'pending')->where('due_at', '<=', $now)
                    ->orderBy('due_at')->orderBy('id')->lock('for update skip locked')->first();
            if ($row === null) {
                return null;
            }
            $patch = ['state' => 'running', 'lease_token' => bin2hex(random_bytes(16)), 'lease_until' => self::time(60)];
            $query->where('id', $row->id)->update($patch);

            return (object) [...(array) $row, ...$patch];
        }, 3);
    }

    public function finish(object $job, ?string $reason = null, bool $strict = false): void
    {
        $this->db->transaction(function () use ($job, $reason, $strict): void {
            $query = $this->db->table('ext_task_rechecks')->where('id', $job->id)->where('lease_token', $job->lease_token);
            $current = (clone $query)->lockForUpdate()->first();
            if ($current === null || $current->lease_until <= self::time()) {
                if ($strict) {
                    throw new ApiError('recheck_changed');
                }

                return;
            }
            if ((string) $current->generation !== (string) $job->generation && $strict) {
                throw new ApiError('recheck_changed');
            }
            $changed = (string) $current->generation !== (string) $job->generation;
            $retry = in_array($reason, ['criteria_unknown', 'policy_changed', 'runtime_unavailable', 'transaction_retry'], true);
            $attempt = $changed ? 0 : (int) $job->attempts + ($retry ? 1 : 0);
            $state = $changed || ($retry && $attempt <= 6) ? 'pending'
                : (in_array($reason, [null, 'criteria_unmet', 'participation_required', 'award_revoked'], true) ? 'done' : 'blocked');
            $query->update(['state' => $state, 'due_at' => self::time($retry ? min(300, 2 ** min($attempt, 8)) : 0),
                'attempts' => $attempt, 'last_error' => $changed ? null : $reason, 'lease_token' => null, 'lease_until' => null]);
        }, 3);
    }

    private static function time(int $offset = 0): string
    {
        return gmdate('Y-m-d H:i:s', time() + $offset);
    }
}
