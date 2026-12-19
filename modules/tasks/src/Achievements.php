<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\Operations;
use Local\Ext\Common\RetryBackoff;
use Local\Ext\Lua\V2\Events;

final readonly class Achievements
{
    public function __construct(private ConnectionInterface $db, private TaskDefinitions $definitions, private Progress $progress,
        private Rechecks $rechecks, private ActivityNotices $notices, private Registry $registry) {}

    public function award(User $actor, string $id, string $subject, ?string $reason, ?int $evaluationRevision = null, ?callable $finish = null,
        ?int $manualRevision = null): array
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
        return $this->db->transaction(function () use ($actor, $id, $subject, $reason, $evaluationRevision, $entries, $prepared, $finish, $manualRevision): array {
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
            $recorded = $reason === null && $row->enabled ? $this->progress->recordedEvent($row, $snapshot, $subject, 'lifetime') : null;
            if ($manualRevision !== null && $manualRevision !== (int) $row->published_revision) {
                throw new ApiError('definition_changed');
            }
            if ($reason !== null && self::selfGift($actor, $subject, $snapshot)) {
                throw new ApiError('grant_self', 403);
            }
            // A reviewed batch may recognize members after an event ends. Disabled definitions stay closed.
            $late = $availability === 'closed' && ($reason === null
                ? $this->registry->schedule($snapshot['condition'])['historical'] : $manualRevision !== null);
            if ($recorded === null && $availability !== 'open' && !$late) {
                throw new ApiError($availability === 'closed' && $reason === null ? 'history_coverage_unverified' : 'task_unavailable');
            }
            $result = [];
            if ($reason === null) {
                if (!$snapshot['autoEvaluate'] || ($evaluationRevision !== null && $evaluationRevision !== (int) $row->published_revision)) {
                    throw new ApiError('definition_changed');
                }
                if ($entries !== Progress::wikiEntries($snapshot)) {
                    throw new ApiError('definition_changed');
                }
                $result = $recorded ?? $this->progress->confirmPolicy($row, $prepared, TaskPeriod::at($snapshot, Progress::now()), $subject)
                    ?? $this->progress->evaluate($row, $snapshot, $actor, [$subject], formal: true)[$subject];
                Progress::requireMet($result);
            }
            $now = gmdate('Y-m-d H:i:s');
            $pending = $snapshot['rewards'] !== [];
            $award = ['achievement_id' => $id, 'user_id' => $subject, 'definition_revision' => $row->published_revision,
                'revision' => 1, 'status' => 'awarded', 'reward_status' => $pending ? 'pending' : 'none',
                'awarded_at' => $now, 'retry_at' => $pending ? $now : null, 'actor_id' => $actor->id, 'reason' => $reason,
                'evidence' => $reason === null ? Input::json($result['evidence'] ?? []) : null];
            $award['id'] = $awards->insertGetId($award);
            $this->action($actor, $award, $now);
            $this->notices->achievement($award, $snapshot);
            Events::record($this->db, 'achievements.awarded', 'award:'.$award['id'], (string) $actor->id, $subject, 'achievement:'.$id,
                ['achievement_id' => $id, 'award_id' => (string) $award['id']]);

            $this->changedAward($id, $subject, $now);
            $finish?->__invoke();

            return [self::view((object) $award, $reason !== null), true];
        }, 3);
    }

    /** @param array{subject: string, reward: string, definitionRevision: int}|null $preview */
    public function update(User $actor, string $achievement, string $id, int $revision, string $status, string $reason,
        ?array $preview = null): array
    {
        Api::authorize($actor, 'achievements.award');

        return $this->db->transaction(function () use ($actor, $achievement, $id, $revision, $status, $reason, $preview): array {
            $query = $this->db->table('ext_achievement_awards')->where(['achievement_id' => $achievement, 'id' => $id]);
            $subject = $preview['subject'] ?? (clone $query)->value('user_id') ?? throw new ApiError('award_not_found', 404);
            $this->progress->lockSubject((string) $subject);
            $award = (clone $query)->lockForUpdate()->first() ?? throw new ApiError('award_not_found', 404);
            if ($preview !== null) {
                if ((string) $award->user_id !== $subject || (int) $award->revision !== $revision || $award->reward_status !== $preview['reward']) {
                    throw new ApiError('award_changed');
                }
                $current = $this->db->table('ext_task_definitions')->where('id', $achievement)->sharedLock()->value('published_revision');
                if ((int) $current !== $preview['definitionRevision']) {
                    throw new ApiError('definition_changed');
                }
            }
            if (!User::query()->whereVisibleTo($actor)->whereKey($award->user_id)->exists()) {
                throw new ApiError('subject_not_found', 404);
            }
            if ((int) $award->revision !== $revision) {
                throw new ApiError('revision_conflict', 409, meta: ['currentRevision' => (int) $award->revision]);
            }
            if ($award->status === $status) {
                return self::view($award, true);
            }
            $definition = Input::decode($this->definitions->revision($achievement, (int) $award->definition_revision)->definition);
            if ($status === 'awarded' && self::selfGift($actor, (string) $award->user_id, $definition)) {
                throw new ApiError('grant_self', 403);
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
            $this->action($actor, $current, $now);
            if ($reward === 'paused') {
                $this->notices->achievement(array_replace((array) $award, ['reward_status' => 'paused']), $definition, refresh: true);
            }
            $this->notices->achievement($current, $definition);
            $this->changedAward($achievement, (string) $award->user_id, $now);

            return self::view((object) $current, true);
        }, 3);
    }

    public static function selfGift(User $actor, string $subject, array $definition): bool
    {
        return (string) $actor->id === $subject && in_array('shop.entitlement', array_column($definition['rewards'], 'typeKey'), true);
    }

    private function changedAward(string $id, string $subject, string $now): void
    {
        $this->rechecks->notify('achievement', $id, $subject, Input::iso($now), observe: true);
        $inviter = $this->db->table('ext_invitations')->where('invitee_id', $subject)
            ->where(fn ($q) => $q->whereNotNull('activated_at')->orWhereNotNull('confirmed_at'))->whereNull('revoked_at')->value('inviter_id');
        if ($inviter !== null) {
            $this->rechecks->notify(\Local\Ext\Invitations\GraduatedCount::DEPENDENCY, $id, (string) $inviter, Input::iso($now), observe: true);
        }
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

    public function work(int $limit, ?int $scanLimit = null, ?int $recheckLimit = null): array
    {
        $scanLimit ??= $limit;
        $recheckLimit ??= 3 * $limit;
        // Process already due events first. Both scans share the remaining consumption capacity.
        $checked = $this->processRechecks($recheckLimit);
        $remaining = $recheckLimit - $checked;
        $evaluated = 0;
        if ($remaining > 0 && $scanLimit > 0) {
            $evaluated = $this->scan(min($scanLimit, intdiv($remaining + 1, 2)), 'award');
            if ($remaining > $evaluated) {
                $evaluated += $this->scan(min($scanLimit, $remaining - $evaluated), 'claim');
            }
            if ($evaluated) {
                $checked += $this->processRechecks($remaining);
            }
        }
        $this->notices->due($limit);
        $paid = $blocked = 0;
        $due = $this->db->table('ext_achievement_awards')->whereIn('reward_status', ['pending', 'blocked'])
            ->where('retry_at', '<=', gmdate('Y-m-d H:i:s'))->orderBy('retry_at')->orderBy('id')->limit($limit)
            ->get(['id', 'user_id', 'revision', 'reward_status', 'reward_attempts', 'retry_at']);
        foreach ($due as $item) {
            $result = $this->attemptPayment($item);
            $paid += (int) ($result === 'paid');
            $blocked += (int) ($result === 'blocked');
        }

        return ['paid' => $paid, 'blocked' => $blocked, 'evaluated' => $evaluated, 'rechecked' => $checked];
    }

    private function attemptPayment(object $item): ?string
    {
        try {
            return $this->pay((string) $item->id, (string) $item->user_id) ? 'paid' : null;
        } catch (ApiError $failure) {
            $code = $failure->reason;
            $temporary = $failure->status >= 500;
        } catch (QueryException $failure) {
            if (!in_array((int) ($failure->errorInfo[1] ?? 0), [1205, 1213], true)) {
                throw $failure;
            }
            $code = 'transaction_retry';
            $temporary = true;
        }

        return $this->rewardFailure($item, $code, $temporary) ? 'blocked' : null;
    }

    private function rewardFailure(object $item, string $code, bool $temporary): bool
    {
        $temporary = $temporary || in_array($code, ['balance_changed', 'currency_changed', 'runtime_unavailable', 'transaction_retry'], true);
        $retry = RetryBackoff::afterFailure((int) $item->reward_attempts, $temporary, time());
        // Keep provider internals out of management views. A concurrent payment or revocation wins.
        $reason = match ($code) {
            'funding_unavailable', 'permission_denied', 'insufficient_funds', 'invalid_funding_subject', 'currency_unavailable',
            'currency_not_found', 'subject_not_found', 'provider_unavailable', 'amount_out_of_range', 'transaction_retry',
            'balance_changed', 'currency_changed', 'runtime_unavailable', 'grant_unavailable', 'product_changed' => $code,
            default => 'reward_unavailable',
        };

        return $this->db->table('ext_achievement_awards')->where((array) $item)->where('status', 'awarded')
            ->update(['reward_status' => 'blocked', 'reward_error' => $reason,
                'reward_attempts' => $retry['attempts'], 'retry_at' => $retry['nextRunAt']]) === 1;
    }

    public function retryReward(User $actor, string $achievement, string $id, int $revision, int $attempts): array
    {
        Api::authorize($actor, 'achievements.award');

        return $this->db->transaction(function () use ($actor, $achievement, $id, $revision, $attempts): array {
            $query = $this->db->table('ext_achievement_awards')->where(['id' => $id, 'achievement_id' => $achievement]);
            $award = (clone $query)->lockForUpdate()->first();
            if (!$award || !User::query()->whereVisibleTo($actor)->whereKey($award->user_id)->exists()) {
                throw new ApiError('award_not_found', 404);
            }
            if ($award->status !== 'awarded' || $award->reward_status !== 'blocked' || (int) $award->revision !== $revision
                || (int) $award->reward_attempts !== $attempts) {
                throw new ApiError('award_changed');
            }
            if ((string) $award->user_id === (string) $actor->id) {
                $definition = Input::decode($this->definitions->revision($achievement, (int) $award->definition_revision)->definition);
                if (self::selfGift($actor, (string) $award->user_id, $definition)) {
                    throw new ApiError('grant_self', 403);
                }
            }
            $query->update(['reward_status' => 'pending', 'retry_at' => gmdate('Y-m-d H:i:s')]);
            Operations::record($this->db, $actor, 'achievements.award', 'achievement.retry', 'achievement',
                $achievement, 'success', (string) $award->user_id, $id);

            return ['awardId' => $id, 'rewardStatus' => 'pending'];
        }, 3);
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
            } catch (QueryException $failure) {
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
                || $award->retry_at === null || $award->retry_at > gmdate('Y-m-d H:i:s')) {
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
            $query->update(['reward_status' => 'paid', 'retry_at' => null, 'reward_error' => null]);
            $this->notices->achievement(array_replace((array) $award, ['reward_status' => 'paid']), $definition, refresh: true, paid: $rewards);

            return true;
        }, 3);
    }

    private function scan(int $limit, string $mode): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $table = $this->db->table('ext_achievement_scans');
        $scan = (clone $table)->where('due_at', '<=', $now)->whereIn('achievement_id',
            $this->db->table('ext_task_definitions')->where('enabled', true)->where('mode', $mode)->select('id'))->orderBy('due_at')->orderBy('achievement_id')->first();
        if (!$scan) {
            return 0;
        }
        $id = (string) $scan->achievement_id;
        $definition = $this->definitions->live($mode)->where('definitions.id', $id)->first();
        $query = $table->where(['achievement_id' => $id, 'definition_revision' => $scan->definition_revision,
            'after_user_id' => $scan->after_user_id, 'due_at' => $scan->due_at]);
        if ($definition === null) {
            // The first revision may not be effective until the next period.
            $next = $this->definitions->revision($id, (int) $scan->definition_revision)->effective_at;
            $query->update(['due_at' => $next > $now ? $next : gmdate('Y-m-d H:i:s', time() + 300)]);
            return 0;
        }
        $snapshot = Input::decode($definition->snapshot);
        $at = Input::iso($now);
        [$period, $window] = TaskPeriod::at($snapshot, $at);
        if ($snapshot['startsAt'] !== null && $at < $snapshot['startsAt']) {
            $query->update(['due_at' => str_replace(['T', 'Z'], [' ', ''], $snapshot['startsAt'])]);
            return 0;
        }
        $actor = User::query()->find($definition->publisher_id);
        $users = [];
        $nextDue = $period === $scan->scan_period ? $scan->next_due_at : null;
        if ($actor?->hasPermission('local-ext.tasks.manage')) {
            $members = User::query()->whereVisibleTo($actor)->where('users.id', '>', $period === $scan->scan_period ? $scan->after_user_id : 0);
            if ($mode === 'award') {
                $members->whereNotIn('users.id', $this->db->table('ext_achievement_awards')->where('achievement_id', $id)->select('user_id'));
            } else {
                $key = ['task_id' => $id, 'period_key' => $period];
                $members->whereNotIn('users.id', $this->db->table('ext_task_completions')->where($key)->select('user_id'));
                if ($snapshot['participation'] === 'opt_in') {
                    $members->whereIn('users.id', $this->db->table('ext_task_participations')->where($key)->select('user_id'));
                }
            }
            $dates = $members->orderBy('users.id')->limit($limit)->pluck('users.joined_at', 'users.id');
            $users = array_map('strval', $dates->keys()->all());
            $this->rechecks->enqueueScan($id, $users, $period, (int) $definition->published_revision);
            // Join dates are immutable. A registration-only rule can wake at the next local midnight milestone.
            if ($snapshot['condition']['typeKey'] === RegistrationDays::TYPE) {
                foreach ($dates as $joined) {
                    if ($joined === null) {
                        continue;
                    }
                    $due = RegistrationDays::milestone((string) $joined, $snapshot);
                    if ($due > $now && ($nextDue === null || $due < $nextDue)) {
                        $nextDue = $due;
                    }
                }
            }
        }
        $more = count($users) === $limit;
        $candidates = array_filter([$nextDue, $window['until'] !== null && $window['until'] > $at ? str_replace(['T', 'Z'], [' ', ''], $window['until']) : null]);
        if ($snapshot['condition']['typeKey'] !== RegistrationDays::TYPE && $this->registry->schedule($snapshot['condition'])['periodic']) {
            $candidates[] = gmdate('Y-m-d H:i:s', time() + 300);
        }
        // A later task revision can start even when the current definition has no other due work.
        if ($mode === 'claim' && (int) $definition->published_revision !== (int) $scan->definition_revision) {
            $effective = $this->definitions->revision($id, (int) $scan->definition_revision)->effective_at;
            if ($effective > $now) {
                $candidates[] = $effective;
            }
        }
        if (!$more && (!$candidates || ($snapshot['endsAt'] !== null && $at >= $snapshot['endsAt']))) {
            $query->delete();
        } else {
            $query->update(['after_user_id' => $more ? end($users) : 0, 'scan_period' => $period,
                'next_due_at' => $more ? $nextDue : null, 'due_at' => $more ? $now : min($candidates)]);
        }

        return count($users);
    }

    private function action(User $actor, array $award, string $now): void
    {
        $this->db->table('ext_achievement_actions')->insert(['award_id' => $award['id'], 'revision' => $award['revision'],
            'actor_id' => $award['actor_id'], 'status' => $award['status'], 'reason' => $award['reason'], 'created_at' => $now]);
        if ($award['reason'] !== null) {
            $action = $award['status'] === 'revoked' ? 'revoke' : ($award['revision'] === 1 ? 'grant' : 'restore');
            Operations::record($this->db, $actor, 'achievements.award', 'achievement.'.$action,
                'achievement', (string) $award['achievement_id'], 'success', (string) $award['user_id'], (string) $award['id']);
        }
    }
}
