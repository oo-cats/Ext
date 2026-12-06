<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Lua\V2\Events;

final readonly class Achievements
{
    public function __construct(private ConnectionInterface $db, private TaskDefinitions $definitions, private Progress $progress,
        private Rechecks $rechecks, private ActivityNotices $notices) {}

    public function award(User $actor, string $id, string $subject, ?string $reason, ?int $evaluationRevision = null, ?callable $finish = null): array
    {
        Api::authorize($actor, $reason === null ? 'tasks.manage' : 'achievements.award');
        if (!User::query()->whereVisibleTo($actor)->whereKey($subject)->exists()) {
            throw new ApiError('subject_not_found', 404);
        }

        $candidate = $this->definitions->published($id, 'award');
        $draft = Input::decode($candidate->snapshot);
        $now = Progress::now();
        $entries = $reason === null ? Progress::wikiEntries($draft) : [];
        $prepared = $reason === null && !$this->db->table('ext_achievement_awards')->where(['achievement_id' => $id, 'user_id' => $subject])->exists()
            ? $this->progress->preparePolicy($candidate, $draft, $actor, $subject, TaskPeriod::at($draft, $now), $now) : null;
        return $this->db->transaction(function () use ($actor, $id, $subject, $reason, $evaluationRevision, $entries, $prepared, $finish): array {
            $this->progress->lockSources($entries, $prepared);
            $this->progress->lockSubject($subject);
            $awards = $this->db->table('ext_achievement_awards');
            if ($existing = (clone $awards)->where(['achievement_id' => $id, 'user_id' => $subject])->first()) {
                if ($existing->status === 'revoked') {
                    throw new ApiError('award_revoked');
                }

                $finish?->__invoke();

                return [self::view($existing, $reason !== null), false];
            }
            $row = $this->definitions->published($id, 'award', true);
            $snapshot = Input::decode($row->snapshot);
            $availability = Progress::availability($row, $snapshot, Progress::now());
            if ($availability !== 'open' && !($availability === 'closed' && $reason === null && Progress::canRecheckHistory($snapshot['condition']))) {
                throw new ApiError('task_unavailable');
            }
            $result = [];
            if ($reason === null) {
                if (!$snapshot['autoEvaluate'] || ($evaluationRevision !== null && $evaluationRevision !== (int) $row->published_revision)) {
                    throw new ApiError('definition_changed');
                }
                if ($entries !== Progress::wikiEntries($snapshot)) {
                    throw new ApiError('definition_changed');
                }
                $result = $this->progress->confirmPolicy($row, $prepared, TaskPeriod::at($snapshot, Progress::now()), $subject)
                    ?? $this->progress->evaluate($row, $snapshot, $actor, [$subject], formal: true)[$subject];
                if ($result['state'] !== 'met') {
                    throw new ApiError($result['state'] === 'unknown' ? 'criteria_unknown' : 'criteria_unmet');
                }
            }
            $now = gmdate('Y-m-d H:i:s');
            $pending = $snapshot['rewards'] !== [];
            $award = ['achievement_id' => $id, 'user_id' => $subject, 'definition_revision' => $row->published_revision,
                'revision' => 1, 'status' => 'awarded', 'reward_status' => $pending ? 'pending' : 'none',
                'awarded_at' => $now, 'retry_at' => $pending ? $now : null, 'actor_id' => $actor->id, 'reason' => $reason,
                'evidence' => $reason === null ? Input::json($result['evidence'] ?? []) : null];
            $award['id'] = $awards->insertGetId($award);
            $this->action($award, $now);
            $this->notices->achievement($award, $snapshot);
            Events::record($this->db, 'achievements.awarded', 'award:'.$award['id'], (string) $actor->id, $subject, 'achievement:'.$id,
                ['achievement_id' => $id, 'award_id' => (string) $award['id']]);

            $this->rechecks->notify('achievement', $id, $subject, Input::iso($now));
            $finish?->__invoke();

            return [self::view((object) $award, $reason !== null), true];
        }, 3);
    }

    public function update(User $actor, string $achievement, string $id, int $revision, string $status, string $reason): array
    {
        Api::authorize($actor, 'achievements.award');

        return $this->db->transaction(function () use ($actor, $achievement, $id, $revision, $status, $reason): array {
            $query = $this->db->table('ext_achievement_awards')->where(['achievement_id' => $achievement, 'id' => $id]);
            $candidate = (clone $query)->first() ?? throw new ApiError('award_not_found', 404);
            $this->progress->lockSubject((string) $candidate->user_id);
            $award = (clone $query)->lockForUpdate()->first() ?? throw new ApiError('award_not_found', 404);
            if (!User::query()->whereVisibleTo($actor)->whereKey($award->user_id)->exists()) {
                throw new ApiError('subject_not_found', 404);
            }
            if ((int) $award->revision !== $revision) {
                throw new ApiError('revision_conflict', 409, meta: ['currentRevision' => (int) $award->revision]);
            }
            if ($award->status === $status) {
                return self::view($award, true);
            }
            $reward = $award->reward_status;
            if (!in_array($reward, ['paid', 'none'], true)) {
                $reward = $status === 'awarded' ? 'pending' : 'paused';
            }
            $now = gmdate('Y-m-d H:i:s');
            $changes = ['status' => $status, 'revision' => $revision + 1, 'reward_status' => $reward,
                'retry_at' => $reward === 'pending' ? $now : null, 'reason' => $reason, 'actor_id' => $actor->id];
            $query->update($changes);
            $current = array_replace((array) $award, $changes);
            $this->action($current, $now);
            $definition = Input::decode($this->definitions->revision($achievement, (int) $award->definition_revision)->definition);
            if ($reward === 'paused') {
                $this->notices->achievement(array_replace((array) $award, ['reward_status' => 'paused']), $definition, refresh: true);
            }
            $this->notices->achievement($current, $definition);

            return self::view((object) $current, true);
        }, 3);
    }

    public static function view(object $award, bool $audit = false): array
    {
        return ['id' => (string) $award->id, 'achievementId' => (string) $award->achievement_id, 'subjectId' => (string) $award->user_id,
            'status' => $award->status, 'revision' => (int) $award->revision, 'awardedAt' => Input::iso($award->awarded_at),
            'rewardStatus' => $award->reward_status,
            ...($audit ? ['actorId' => (string) $award->actor_id, 'reason' => $award->reason, 'evidence' => Input::decode($award->evidence ?? null)] : [])];
    }

    public function showcaseCards(User $viewer, int $owner, ?array $ids, int $limit, string $search = '', int $offset = 0): array
    {
        if (!$viewer->can('viewForum')) {
            return [];
        }
        $source = $this->definitions->live('award')->join('ext_achievement_awards as awards', 'awards.achievement_id', '=', 'definitions.id')
            ->where(['awards.user_id' => $owner, 'awards.status' => 'awarded'])->addSelect('awards.awarded_at');
        if ($ids !== null) {
            $source->whereIn('definitions.id', $ids);
        } else {
            $source->when($search !== '', static fn ($query) => $query
                ->where('revisions.definition->title', 'like', '%'.addcslashes($search, '\\%_').'%'))
                ->orderByDesc('awards.awarded_at')
                ->orderByDesc('awards.id')->offset($offset)->limit($limit);
        }

        return $source->get()->map(static function ($row) {
            $definition = Input::decode($row->snapshot);
            return ['id' => (string) $row->id, 'title' => $definition['title'], 'description' => $definition['description'] ?? '',
                'icon' => $definition['display']['iconKey'] ?? 'award', 'time' => Input::iso($row->awarded_at)];
        })->all();
    }

    public function work(int $limit): array
    {
        $checked = $this->processRechecks($limit);
        $this->notices->due($limit);
        $paid = 0;
        $blocked = 0;
        $due = $this->db->table('ext_achievement_awards')->whereIn('reward_status', ['pending', 'blocked'])
            ->where('retry_at', '<=', gmdate('Y-m-d H:i:s'))->orderBy('retry_at')->limit($limit)->get(['id', 'user_id']);
        foreach ($due as $item) {
            try {
                $paid += (int) $this->pay((string) $item->id, (string) $item->user_id);
            } catch (ApiError $failure) {
                $this->db->table('ext_achievement_awards')->where('id', $item->id)->where('status', 'awarded')
                    ->whereIn('reward_status', ['pending', 'blocked'])->update(['reward_status' => 'blocked', 'retry_at' => gmdate('Y-m-d H:i:s', time() + 60)]);
                ++$blocked;
            }
        }

        return ['paid' => $paid, 'blocked' => $blocked, 'evaluated' => $this->scan($limit), 'rechecked' => $checked];
    }

    private function processRechecks(int $limit): int
    {
        $checked = 0;
        while ($checked < $limit && ($job = $this->rechecks->claim()) !== null) {
            ++$checked;
            try {
                $id = (string) $job->definition_id;
                $subject = (string) $job->user_id;
                $definition = $this->definitions->definition($id);
                $revision = $this->definitions->revision($id, (int) $job->definition_revision);
                $actor = User::query()->find($revision->publisher_id);
                if (!$definition->enabled || !$actor?->hasPermission('local-ext.tasks.manage')) {
                    throw new ApiError('definition_disabled');
                }
                $finish = fn () => $this->rechecks->finish($job, strict: true);
                if ($definition->mode === 'award') {
                    $this->award($actor, $id, $subject, null, (int) $job->definition_revision, $finish);
                } else {
                    $this->progress->completeFor($actor, $subject, $id, $job->period_key, (int) $job->definition_revision, $finish);
                }
            } catch (ApiError $failure) {
                $this->rechecks->finish($job, $failure->reason);
            } catch (\Illuminate\Database\QueryException $failure) {
                if (!in_array((int) ($failure->errorInfo[1] ?? 0), [1205, 1213], true)) {
                    throw $failure;
                }
                $this->rechecks->finish($job, 'transaction_retry');
            }
        }

        return $checked;
    }

    private function pay(string $id, string $subject): bool
    {
        return $this->db->transaction(function () use ($id, $subject): bool {
            $this->progress->lockSubject($subject);
            $query = $this->db->table('ext_achievement_awards')->where('id', $id);
            $award = (clone $query)->lockForUpdate()->first();
            if (!$award || $award->status !== 'awarded' || !in_array($award->reward_status, ['pending', 'blocked'], true)
                || $award->retry_at > gmdate('Y-m-d H:i:s')) {
                return false;
            }
            $revision = $this->definitions->revision((string) $award->achievement_id, (int) $award->definition_revision);
            $actor = User::query()->find($revision->publisher_id) ?? throw new ApiError('funding_unavailable');
            $definition = Input::decode($revision->definition);
            $rewards = $this->progress->grant($actor, $subject, $definition, (string) $actor->id, 'achievement_award', $id);
            foreach ($rewards as $reward) {
                $this->db->table('ext_achievement_rewards')->insert(['award_id' => $id, 'item_no' => $reward['itemNo'],
                    'type_key' => $reward['typeKey'], 'receipt' => Input::json($reward['receipt'])]);
            }
            $query->update(['reward_status' => 'paid', 'retry_at' => null]);
            $this->notices->achievement(array_replace((array) $award, ['reward_status' => 'paid']), $definition, refresh: true, paid: $rewards);

            return true;
        }, 3);
    }

    private function scan(int $limit): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $table = $this->db->table('ext_achievement_scans');
        $scan = (clone $table)->where('due_at', '<=', $now)->whereIn('achievement_id',
            $this->db->table('ext_task_definitions')->where('enabled', true)->select('id'))->orderBy('due_at')->orderBy('achievement_id')->first();
        if (!$scan) {
            return 0;
        }
        $id = (string) $scan->achievement_id;
        $definition = $this->definitions->published($id, 'award');
        $snapshot = Input::decode($definition->snapshot);
        $eventDrivenOnly = DomainCondition::sources($snapshot['condition']) !== [] && !DomainCondition::needsPeriodicScan($snapshot['condition']);
        $actor = User::query()->find($definition->publisher_id);
        $users = [];
        if ($actor && $actor->hasPermission('local-ext.tasks.manage')) {
            $users = User::query()->whereVisibleTo($actor)->where('users.id', '>', $scan->after_user_id)->whereNotIn('users.id',
                $this->db->table('ext_achievement_awards')->where('achievement_id', $id)->select('user_id'))
                ->orderBy('users.id')->limit($limit)->pluck('users.id')->map('strval')->all();
        }
        if ($users !== []) {
            if ($eventDrivenOnly) {
                foreach ($users as $subject) {
                    $this->rechecks->enqueue($id, $subject, 'lifetime', (int) $definition->published_revision);
                }
                $results = [];
            } else {
                $results = $this->progress->evaluate($definition, $snapshot, $actor, $users);
            }
            foreach ($results as $subject => $verdict) {
                if ($verdict['state'] !== 'met') {
                    continue;
                }
                try {
                    $this->award($actor, $id, (string) $subject, null, (int) $scan->definition_revision);
                } catch (ApiError $failure) {
                    if (!in_array($failure->reason, ['criteria_unknown', 'criteria_unmet', 'definition_changed', 'award_revoked', 'subject_not_found', 'task_unavailable'], true)) {
                        throw $failure;
                    }
                }
            }
        }
        $more = count($users) === $limit;
        $query = $table->where(['achievement_id' => $id, 'definition_revision' => $scan->definition_revision,
            'after_user_id' => $scan->after_user_id, 'due_at' => $scan->due_at]);
        if (!$more && $eventDrivenOnly) {
            $query->delete();
        } else {
            $query->update([
                'after_user_id' => $more ? end($users) : 0, 'due_at' => gmdate('Y-m-d H:i:s', time() + ($more ? 1 : 300)),
            ]);
        }

        return count($users);
    }

    private function action(array $award, string $now): void
    {
        $this->db->table('ext_achievement_actions')->insert(['award_id' => $award['id'], 'revision' => $award['revision'],
            'actor_id' => $award['actor_id'], 'status' => $award['status'], 'reason' => $award['reason'], 'created_at' => $now]);
    }
}
