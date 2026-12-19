<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final readonly class Rechecks
{
    public function __construct(private ConnectionInterface $db, private TaskDefinitions $definitions,
        private \Illuminate\Contracts\Container\Container $container) {}

    /** Set observe only while committing the underlying fact. Replays can enqueue, without claiming present aggregates describe the past. */
    public function notify(string $kind, string $source, string|array $subject, string $occurred, bool $observe = false, ?int $ratedDiscussion = null): void
    {
        $subjects = (array) $subject;
        if ($subjects === []) {
            return;
        }
        if ($this->db->transactionLevel() === 0) {
            $this->db->transaction(fn () => $this->notify($kind, $source, $subjects, $occurred, $observe, $ratedDiscussion), 3);
            return;
        }
        $subjects = array_unique(array_map('strval', $subjects));
        sort($subjects, SORT_NUMERIC);
        $progress = null;
        // Resolve each dependency once, then read eligibility for this event in sets.
        foreach (['claim', 'award'] as $mode) {
            $targets = $this->definitions->live($mode, now: $occurred)
                ->join('ext_task_dependencies as dep', static fn ($join) => $join
                    ->on('dep.definition_id', '=', 'definitions.id')->on('dep.definition_revision', '=', 'revisions.revision'))
                ->where('dep.source_kind', $kind)->where('dep.source_id', $source)->where('definitions.enabled', true)
                ->orderBy('definitions.id')->get();
            $rules = $periods = $optIn = [];
            foreach ($targets as $row) {
                $definition = Input::decode($row->snapshot);
                if ($mode === 'award' && !$definition['autoEvaluate']) {
                    continue;
                }
                if ($ratedDiscussion !== null && $definition['condition']['typeKey'] === PostCount::TYPE) {
                    $params = $definition['condition']['params'];
                    if (($params['scope'] ?? null) === 'discussion' && (int) $params['discussionId'] !== $ratedDiscussion) {
                        continue;
                    }
                }
                $id = (string) $row->id;
                if ($kind === PostRechecks::SOURCE && $source === PostRechecks::REGISTERED && $definition['condition']['typeKey'] === RegistrationDays::TYPE) {
                    $this->wakeScan($id, (int) $row->published_revision, RegistrationDays::milestone($occurred, $definition));
                }
                [$period] = TaskPeriod::at($definition, $occurred);
                $periods[$id] = $period;
                if ($mode === 'claim' && $definition['participation'] === 'opt_in') {
                    $optIn[$id] = $period;
                }
                $rules[$id] = [$row, $observe && PostRechecks::needsObservation($definition['condition']) ? $definition : null];
            }
            if (!$rules) {
                continue;
            }
            $accepted = $this->memberIndex('ext_task_participations', $optIn, $subjects);
            $done = $this->memberIndex($mode === 'claim' ? 'ext_task_completions' : 'ext_achievement_awards', $periods, $subjects);
            $jobs = [];
            foreach ($rules as $id => [$row, $observation]) {
                foreach ($subjects as $member) {
                    if (isset($done[$id][$member]) || (isset($optIn[$id]) && !isset($accepted[$id][$member]))) {
                        continue;
                    }
                    // Volatile facts must still be observed while the originating change is committed.
                    if ($observation !== null) {
                        $progress ??= $this->container->make(Progress::class);
                        $progress->captureEvent($row, $observation, $member, $occurred);
                    }
                    $jobs[] = self::job((string) $id, $member, $periods[$id], (int) $row->published_revision);
                    if (count($jobs) === 250) {
                        $this->writeJobs($jobs);
                        $jobs = [];
                    }
                }
            }
            $this->writeJobs($jobs);
        }
    }

    private function memberIndex(string $table, array $periods, array $subjects): array
    {
        if (!$periods) {
            return [];
        }
        $column = $table === 'ext_achievement_awards' ? 'achievement_id' : 'task_id';
        $rows = $this->db->table($table)->whereIn('user_id', $subjects)->whereIn($column, array_keys($periods));
        if ($column === 'task_id') {
            $rows->whereIn('period_key', array_unique($periods))->select('period_key');
        }
        $index = [];
        foreach ($rows->addSelect($column, 'user_id')->get() as $row) {
            $id = $row->$column;
            if ($column !== 'task_id' || $periods[$id] === $row->period_key) {
                $index[$id][$row->user_id] = true;
            }
        }

        return $index;
    }

    public function wakeScan(string $id, int $revision, string $due): void
    {
        $scans = $this->db->table('ext_achievement_scans');
        $scans->insertOrIgnore(['achievement_id' => $id, 'definition_revision' => $revision, 'after_user_id' => 0, 'due_at' => $due]);
        $scans->where('achievement_id', $id)->where('due_at', '>', $due)->update(['due_at' => $due, 'after_user_id' => 0]);
    }

    public function enqueue(string $definition, string $subject, string $period, int $revision): array
    {
        $this->writeJobs([self::job($definition, $subject, $period, $revision)]);

        return ['status' => 'queued', 'definitionId' => $definition, 'subjectId' => $subject, 'periodKey' => $period,
            'definitionRevision' => $revision];
    }

    public function enqueueScan(string $definition, array $subjects, string $period, int $revision): void
    {
        foreach (array_chunk($subjects, 250) as $batch) {
            $this->writeJobs(array_map(static fn (string $subject) => self::job($definition, $subject, $period, $revision), $batch));
        }
    }

    private static function job(string $definition, string $subject, string $period, int $revision): array
    {
        return ['definition_id' => $definition, 'user_id' => $subject, 'period_key' => $period,
            'definition_revision' => $revision, 'state' => 'pending', 'due_at' => self::time()];
    }

    private function writeJobs(array $jobs): void
    {
        if (!$jobs) {
            return;
        }
        // A running lease remains owned until its current holder observes the new generation.
        $this->db->table('ext_task_rechecks')->upsert($jobs, ['definition_id', 'user_id', 'period_key'], [
            'definition_revision', 'due_at', 'attempts' => 0, 'last_error' => null,
            'generation' => $this->db->raw('generation + 1'),
            'state' => $this->db->raw("CASE WHEN state = 'running' THEN 'running' ELSE 'pending' END"),
        ]);
    }

    public function retireMember(string $id): void
    {
        $this->db->table('ext_task_rechecks')->where('user_id', $id)->whereIn('state', ['pending', 'running', 'blocked'])
            ->update(['state' => 'done', 'last_error' => 'subject_deleted', 'lease_token' => null, 'lease_until' => null]);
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
            // A job may be enqueued by a late event after deletion. Hidden members remain recoverable.
            if ($reason === 'subject_not_found' && !$this->db->table('users')->where('id', $job->user_id)->exists()) {
                $reason = 'subject_deleted';
            }
            $changed = (string) $current->generation !== (string) $job->generation;
            $retry = in_array($reason, ['criteria_unknown', 'policy_changed', 'runtime_unavailable', 'transaction_retry'], true);
            $attempt = $changed ? 0 : (int) $job->attempts + ($retry ? 1 : 0);
            $state = $changed || ($retry && $attempt <= 6) ? 'pending'
                : (in_array($reason, [null, 'criteria_unmet', 'participation_required', 'award_revoked', 'subject_deleted'], true) ? 'done' : 'blocked');
            $query->update(['state' => $state, 'due_at' => self::time($retry ? min(300, 2 ** min($attempt, 8)) : 0),
                'attempts' => $attempt, 'last_error' => $changed ? null : $reason, 'lease_token' => null, 'lease_until' => null]);
        }, 3);
    }

    private static function time(int $offset = 0): string
    {
        return gmdate('Y-m-d H:i:s', time() + $offset);
    }
}
