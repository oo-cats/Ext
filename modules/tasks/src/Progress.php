<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use DateTimeImmutable;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Lua\V2\Events;
use Local\Ext\Wiki\ContributionFacts;
use Local\Ext\Wiki\WikiPost;

final readonly class Progress
{
    private const PARTICIPATION = ['id', 'task_id', 'period_key', 'definition_revision', 'accepted_at'];
    private const COMPLETION = ['id', 'task_id', 'period_key', 'definition_revision', 'confirmed_at'];

    public function __construct(private ConnectionInterface $db, private TaskDefinitions $definitions, private Registry $registry,
        private ContributionFacts $wiki, private Rechecks $rechecks, private PinnedPolicy $policies,
        private ConditionPresentation $presentation, private ActivityNotices $notices, private TaskListProgress $listProgress) {}

    public function check(User $actor, string $id, ?string $period = null): array
    {
        Api::authorize($actor);
        $now = self::now();
        $row = $this->task($id, $period, $now);
        $snapshot = Input::decode($row->snapshot);
        $subject = (string) $actor->id;
        $cycle = $period === null ? TaskPeriod::at($snapshot, $now) : TaskPeriod::byKey($snapshot, $period, $now);
        $key = self::cycleKey($subject, $id, $cycle[0]);
        [$participation, $completion] = $this->periodRecords($snapshot, $key, anchors: true);

        return $this->checkPeriod($row, $snapshot, $actor, $cycle, $now, $participation, $completion,
            $this->db->table('ext_task_claims')->where($key)->exists());
    }

    private function periodRecords(array $snapshot, array $key, bool $anchors): array
    {
        return [
            $snapshot['participation'] === 'opt_in' ? $this->db->table('ext_task_participations')->where($key)
                ->first($anchors ? [...self::PARTICIPATION, 'user_id', 'source_anchors'] : self::PARTICIPATION) : null,
            $this->db->table('ext_task_completions')->where($key)->first([...self::COMPLETION, 'fact_window']),
        ];
    }

    private function checkPeriod(object $row, array $snapshot, User $actor, array $cycle, string $now,
        ?object $participation, ?object $completion, bool $claimed): array
    {
        $subject = (string) $actor->id;
        $terms = $completion ? $this->completionTerms($completion, $row, $snapshot) : $snapshot;
        $deadline = TaskPeriod::deadline($terms, $completion ? Input::decode($completion->fact_window) : $cycle[1]);
        $cycle = self::participationWindow($cycle, $participation, $snapshot);
        $reason = $this->completionBlock($row, $snapshot, $cycle, $participation, $now);
        $check = $this->evaluate($row, $snapshot, $actor, [$subject], cycle: $cycle, asOf: $now,
            blocked: $completion ? 'already_completed' : $reason, anchors: [$subject => Input::decode($participation->source_anchors ?? null)],
            participation: $participation)[$subject];
        if (!$completion && $row->enabled && ($participation !== null || $snapshot['participation'] !== 'opt_in')) {
            $proof = $this->recordedEvent($row, $snapshot, $subject, $cycle[0]);
            if ($proof !== null) {
                $check['state'] = 'met';
                $check['reasonCode'] = null;
                $check['progress'] = $proof['progress'];
            }
        }
        if ($completion) {
            $check['state'] = 'met';
            $check['reasonCode'] = null;
        }
        $check['claimable'] = $check['state'] === 'met' && $terms['rewards'] !== [] && ($deadline === null || $now < $deadline);
        $check += ['participation' => self::participationView($participation), 'completion' => self::completionView($completion),
            'claimUntil' => $deadline, 'completable' => $completion === null && $check['state'] === 'met'];
        if ($claimed) {
            $check['claimable'] = false;
            $check['reasonCode'] = 'already_claimed';
        }

        return $check;
    }

    private function completionTerms(object $completion, object $row, array $snapshot): array
    {
        return (int) $completion->definition_revision === (int) $row->published_revision ? $snapshot
            : Input::decode($this->definitions->revision((string) $completion->task_id, (int) $completion->definition_revision)->definition);
    }

    public function preview(User $actor, string $id, int $revision, string $subject): array
    {
        Api::authorize($actor, 'tasks.manage');
        if (!User::query()->whereVisibleTo($actor)->whereKey($subject)->exists()) {
            throw new ApiError('subject_not_found', 404);
        }
        $row = $this->definitions->definition($id);
        $this->definitions->requireCurrent($row, $revision);
        $snapshot = Input::decode($row->draft);
        $now = self::now();
        $cycle = TaskPeriod::at($snapshot, $now);
        $enrollment = ($snapshot['participation'] ?? null) === 'opt_in' ? $this->db->table('ext_task_participations')
            ->where(self::cycleKey($subject, $id, $cycle[0]))->first(['user_id', 'accepted_at', 'source_anchors']) : null;
        $result = $this->evaluate($row, $snapshot, $actor, [$subject], draft: true, cycle: $cycle, asOf: $now,
            anchors: [$subject => Input::decode($enrollment->source_anchors ?? null)], participation: $enrollment)[$subject];

        return [...$result, 'draftRevision' => $revision, 'diagnostics' => $result['reasonCode'] === null ? []
            : [['code' => $result['reasonCode'], 'detail' => str_replace('_', ' ', $result['reasonCode'])]]];
    }

    public function claim(User $actor, string $id, string $period, int $revision): array
    {
        Api::authorize($actor);
        $subject = (string) $actor->id;
        TaskPeriod::validateKey($period);
        $key = self::cycleKey($subject, $id, $period);

        if ($receipt = $this->db->table('ext_task_claims')->where($key)->first()) {
            return [$this->claimView($receipt), false];
        }
        if ($this->db->table('ext_task_completions')->where($key)->exists()) {
            return $this->claimCompletion($actor, $key);
        }
        $now = self::now();
        $candidate = $this->task($id, $period, $now);
        $snapshot = Input::decode($candidate->snapshot);
        $entries = self::wikiEntries($snapshot);
        $prepared = null;
        $cycle = TaskPeriod::byKey($snapshot, $period, $now);
        if ((int) $candidate->published_revision === $revision) {
            $this->requireSettlement($snapshot, $cycle[1], $now);
            $prepared = $this->preparePolicy($candidate, $snapshot, $actor, $subject, $cycle, $now);
        }
        $result = $this->db->transaction(function () use ($actor, $id, $period, $revision, $subject, $key, $entries, $prepared): ?array {
            $this->lockSources($entries, $prepared);
            $this->lockSubject($subject);
            if ($receipt = $this->db->table('ext_task_claims')->where($key)->lockForUpdate()->first()) {
                return [$this->claimView($receipt), false];
            }
            if ($this->db->table('ext_task_completions')->where($key)->sharedLock()->first(['id']) !== null) {
                return null;
            }
            $now = self::now();
            $row = $this->task($id, $period, $now, true);
            $draft = Input::decode($row->snapshot);
            $cycle = TaskPeriod::byKey($draft, $period, $now);
            self::requireRevision($row, $revision);
            $this->requireSettlement($draft, $cycle[1], $now);
            $this->confirm($actor, $key, $row, $draft, $cycle, $revision, $now, $entries, $prepared);

            return null;
        }, 3);

        // Commit the completion before attempting to pay, so a failed reward can be retried.
        return $result ?? $this->claimCompletion($actor, $key);
    }

    /** Settle only the selected completions, with the same transaction and replay rules as a single claim. */
    public function claimPending(User $actor, array $ids): array
    {
        Api::authorize($actor);
        $rows = $this->db->table('ext_task_completions')->where('user_id', $actor->id)
            ->whereIn('id', $ids)->get(['id', 'task_id', 'period_key'])->keyBy('id');
        $results = [];
        foreach ($ids as $id) {
            $row = $rows->get($id);
            if ($row === null) {
                $results[] = ['id' => $id, 'error' => 'completion_not_found'];
                continue;
            }
            try {
                $key = self::cycleKey((string) $actor->id, (string) $row->task_id, $row->period_key);
                [$receipt] = $this->claimCompletion($actor, $key);
                $results[] = ['id' => $id, 'claimId' => $receipt['id']];
            } catch (ApiError $error) {
                $results[] = ['id' => $id, 'error' => $error->reason];
            }
        }

        return $results;
    }

    private function claimCompletion(User $actor, array $key): array
    {
        return $this->db->transaction(function () use ($actor, $key): array {
            $this->lockSubject($key['user_id']);
            if ($receipt = $this->db->table('ext_task_claims')->where($key)->lockForUpdate()->first()) {
                return [$this->claimView($receipt), false];
            }
            $completion = $this->db->table('ext_task_completions')->where($key)->first(['definition_revision', 'fact_window'])
                ?? throw new ApiError('criteria_unknown');
            $original = $this->definitions->revision($key['task_id'], (int) $completion->definition_revision);
            $row = (object) ['published_revision' => $original->revision, 'publisher_id' => $original->publisher_id];
            $draft = Input::decode($original->definition);
            $window = Input::decode($completion->fact_window);
            $this->requireSettlement($draft, $window, self::now());
            $receipt = $this->settle($actor, $key, $row, $draft);
            $this->requireSettlement($draft, $window, self::now());
            $this->notices->claimed($key, $draft);

            return [$this->claimView($receipt), true];
        }, 3);
    }

    public function participate(User $actor, string $id, string $period, int $revision): array
    {
        Api::authorize($actor);
        TaskPeriod::validateKey($period);
        $subject = (string) $actor->id;
        $key = self::cycleKey($subject, $id, $period);

        if ($existing = $this->db->table('ext_task_participations')->where($key)->first()) {
            return [self::participationView($existing), false];
        }
        $candidate = Input::decode($this->task($id, null, self::now())->snapshot);
        $entries = self::wikiEntries($candidate);
        return $this->db->transaction(function () use ($actor, $subject, $id, $period, $revision, $key, $entries): array {
            $this->lockSources($entries, null);
            $this->lockSubject($subject);
            $table = $this->db->table('ext_task_participations');
            if ($existing = (clone $table)->where($key)->first()) {
                return [self::participationView($existing), false];
            }
            $now = self::now();
            $row = $this->task($id, null, $now, true);
            $draft = Input::decode($row->snapshot);
            if (TaskPeriod::at($draft, $now)[0] !== $period) {
                throw new ApiError('period_changed');
            }
            self::requireRevision($row, $revision);
            if (($draft['participation'] ?? null) !== 'opt_in' || self::availability($row, $draft, $now) !== 'open') {
                throw new ApiError('task_unavailable');
            }
            $record = $key + ['definition_revision' => $revision, 'accepted_at' => Carbon::now('UTC')->format('Y-m-d H:i:s.u')];
            if (self::wikiEntries($draft) !== $entries) {
                throw new ApiError('definition_changed');
            }
            $anchors = [];
            foreach ($entries as $entry) {
                if (!WikiPost::browsableDiscussions($actor)->whereKey($entry)->exists()) {
                    throw new ApiError('criteria_unknown');
                }
                $anchors[$entry] = $this->wiki->anchor($entry, $subject);
                $anchors['body:'.$entry] = $this->wiki->anchor($entry, $subject, true);
            }
            $record['source_anchors'] = $anchors === [] ? null : Input::json((object) $anchors);
            $record['id'] = $table->insertGetId($record);
            $this->rechecks->enqueue($id, $subject, $period, $revision);
            if ($draft['condition']['typeKey'] === RegistrationDays::TYPE) {
                $this->rechecks->wakeScan($id, $revision, RegistrationDays::milestone((string) $actor->joined_at, $draft));
            }

            return [self::participationView((object) $record), true];
        }, 3);
    }

    /** Save the first positive observation for a definition revision; settlement remains asynchronous. */
    public function captureEvent(object $row, array $definition, string $subject, string $at): void
    {
        if (self::availability($row, $definition, $at) !== 'open') {
            return;
        }
        $cycle = TaskPeriod::at($definition, $at);
        $identity = ['definition_id' => $row->id, 'definition_revision' => $row->published_revision, 'user_id' => $subject, 'period_key' => $cycle[0]];
        $proofs = $this->db->table('ext_task_event_evidence');
        if ((clone $proofs)->where($identity)->exists()) {
            return;
        }
        $publisher = User::query()->find($row->publisher_id);
        if (!$publisher?->hasPermission('local-ext.tasks.manage')) {
            return;
        }
        $participant = null;
        if (($definition['participation'] ?? null) === 'opt_in') {
            $participant = $this->db->table('ext_task_participations')->where(self::cycleKey($subject, (string) $row->id, $cycle[0]))->first();
            if (!$participant || (int) $participant->definition_revision !== (int) $row->published_revision
                || self::acceptanceStart($participant->accepted_at) > $at) {
                return;
            }
        }
        $cycle = self::participationWindow($cycle, $participant, $definition);
        $result = $this->evaluate($row, $definition, $publisher, [$subject], formal: true, cycle: $cycle, asOf: $at,
            anchors: [$subject => Input::decode($participant->source_anchors ?? null)], participation: $participant)[$subject];
        if ($result['state'] === 'met') {
            $proofs->insertOrIgnore($identity + ['observed_at' => str_replace(['T', 'Z'], [' ', ''], $at),
                'evidence' => Input::json(['progress' => $result['progress'], 'proof' => $result['evidence'] ?? []])]);
        }
    }

    public function recordedEvent(object $row, array $draft, string $subject, string $period): ?array
    {
        if (!PostRechecks::needsObservation($draft['condition'])) {
            return null;
        }
        $record = $this->db->table('ext_task_event_evidence')->where(['definition_id' => $row->id,
            'user_id' => $subject, 'period_key' => $period, 'definition_revision' => $row->published_revision])->first();
        if (!$record) {
            return null;
        }
        $proof = Input::decode($record->evidence);

        return ['state' => 'met', 'progress' => $proof['progress'],
            'evidence' => ['observedAt' => Input::iso($record->observed_at), 'condition' => $proof['proof']]];
    }

    public function complete(User $actor, string $id, string $period, int $revision): array
    {
        Api::authorize($actor);

        return $this->completeFor($actor, (string) $actor->id, $id, $period, $revision);
    }

    public function completeFor(User $actor, string $subject, string $id, string $period, int $revision, ?callable $finish = null): array
    {
        if ($subject !== (string) $actor->id) {
            Api::authorize($actor, 'tasks.manage');
        }
        TaskPeriod::validateKey($period);
        $key = self::cycleKey($subject, $id, $period);
        if ($existing = $this->db->table('ext_task_completions')->where($key)->first()) {
            $finish?->__invoke();

            return [self::completionView($existing), false];
        }
        $now = self::now();
        $candidate = $this->task($id, $period, $now);
        $draft = Input::decode($candidate->snapshot);
        $entries = self::wikiEntries($draft);
        $prepared = $this->preparePolicy($candidate, $draft, $actor, $subject, TaskPeriod::byKey($draft, $period, $now), $now);

        return $this->db->transaction(function () use ($actor, $subject, $id, $period, $revision, $key, $entries, $prepared, $finish): array {
            $this->lockSources($entries, $prepared);
            $this->lockSubject($subject);
            if ($existing = $this->db->table('ext_task_completions')->where($key)->first()) {
                $finish?->__invoke();

                return [self::completionView($existing), false];
            }
            $now = self::now();
            $row = $this->task($id, $period, $now, true);
            $draft = Input::decode($row->snapshot);
            $completion = $this->confirm($actor, $key, $row, $draft, TaskPeriod::byKey($draft, $period, $now), $revision, $now, $entries, $prepared);
            if ($finish !== null || $subject !== (string) $actor->id) {
                if ((int) $completion->definition_revision !== $revision) {
                    $draft = Input::decode($this->definitions->revision($id, (int) $completion->definition_revision)->definition);
                }
                $this->notices->completed($completion, $draft, self::now());
            }
            $finish?->__invoke();

            return [self::completionView($completion), true];
        }, 3);
    }

    public static function wikiEntries(array $snapshot): array
    {
        $entries = [];
        foreach (DomainCondition::sources($snapshot['condition']) as [$kind, $id]) {
            if (in_array($kind, ['wiki', 'wiki_body'], true)) {
                $entries[] = $id;
            }
        }
        $entries = array_values(array_unique($entries));
        sort($entries, SORT_STRING);

        return $entries;
    }

    public function lockSources(array $entries, ?array $prepared): void
    {
        if ($prepared !== null) {
            $this->policies->current($prepared['policy']);
        }
        foreach ($entries as $entry) {
            $this->wiki->lock($entry);
        }
    }

    public function preparePolicy(object $row, array $snapshot, User $actor, string $subject, array $cycle, string $now): ?array
    {
        $policy = Input::decode($row->policy_snapshot ?? null);
        if ($policy === []) {
            return null;
        }
        $optIn = ($snapshot['participation'] ?? null) === 'opt_in';
        $participation = $optIn
            ? $this->db->table('ext_task_participations')->where(self::cycleKey($subject, (string) $row->id, $cycle[0]))->first()
            : null;
        if ($optIn && !$participation) {
            throw new ApiError('participation_required');
        }
        $accepted = $participation ? [$subject => self::acceptanceStart($participation->accepted_at)] : [];
        $batch = new ConditionBatch($actor, [$subject], (string) $row->id, $row->mode, [], $cycle[0], $cycle[1], $now, false,
            optIn: $optIn, acceptedFrom: $accepted);

        return ['policy' => $policy, 'batch' => $batch, 'ticket' => $this->policies->prepare($policy, $batch, $subject)];
    }

    public function confirmPolicy(object $row, ?array $prepared, array $cycle, string $subject, ?object $participation = null): ?array
    {
        $policy = Input::decode($row->policy_snapshot ?? null);
        if ($policy === []) {
            if ($prepared !== null) {
                throw new ApiError('policy_changed');
            }

            return null;
        }
        if ($prepared === null || $prepared['batch']->periodKey !== $cycle[0] || $prepared['batch']->window !== $cycle[1]) {
            throw new ApiError('policy_changed');
        }
        if (isset($prepared['batch']->acceptedFrom[$subject]) && (!$participation
            || $prepared['batch']->acceptedFrom[$subject] !== self::acceptanceStart($participation->accepted_at))) {
            throw new ApiError('policy_changed');
        }
        $result = $this->policies->confirm($prepared['ticket'], $policy, $prepared['batch'], $subject);
        return ['state' => $result['state'], 'reasonCode' => $result['reason'] ?? null, 'progress' => null, 'evidence' => [
            'script' => $policy['script'], 'version' => $policy['version'],
            'policyDigest' => $prepared['ticket']->policyDigest, 'evidenceDigest' => $prepared['ticket']->evidenceDigest,
        ]];
    }

    private function task(string $id, ?string $period, string $now, bool $lock = false): object
    {
        $active = $this->definitions->published($id, 'claim', $lock, now: $now);
        if ($period === null) {
            return $active;
        }
        $definition = Input::decode($active->snapshot);
        if (TaskPeriod::at($definition, $now)[0] === $period) {
            return $active;
        }
        $cycle = TaskPeriod::byKey($definition, $period, $now);
        if ($cycle[2] !== null && TaskPeriod::utc($cycle[2]) > $now) {
            throw new ApiError('period_changed');
        }

        return $this->definitions->published($id, 'claim', $lock, $period, $now);
    }

    private function confirm(User $actor, array $key, object $row, array $draft, array $cycle, int $revision, string $now, array $entries, ?array $prepared): object
    {
        self::requireRevision($row, $revision);
        if ($existing = $this->db->table('ext_task_completions')->where($key)->first()) {
            return $existing;
        }
        $participation = $this->db->table('ext_task_participations')->where($key)->lockForUpdate()->first();
        if ($participation && (int) $participation->definition_revision !== $revision) {
            $original = $this->definitions->revision($key['task_id'], (int) $participation->definition_revision);
            $row->published_revision = $original->revision;
            $row->policy_snapshot = $original->policy_snapshot;
            $draft = Input::decode($original->definition);
        }
        if ($entries !== self::wikiEntries($draft)) {
            throw new ApiError('definition_changed');
        }
        $policy = $this->confirmPolicy($row, $prepared, $cycle, $key['user_id'], $participation);
        $cycle = self::participationWindow($cycle, $participation, $draft);
        $recorded = $row->enabled ? $this->recordedEvent($row, $draft, $key['user_id'], $cycle[0]) : null;
        if ($recorded === null && ($blocked = $this->completionBlock($row, $draft, $cycle, $participation, $now))) {
            throw new ApiError($blocked);
        }
        $result = $recorded ?? $policy ?? $this->evaluate($row, $draft, $actor, [$key['user_id']], formal: true, cycle: $cycle, asOf: $now,
            anchors: [$key['user_id'] => Input::decode($participation->source_anchors ?? null)], participation: $participation)[$key['user_id']];
        self::requireMet($result);
        if ($recorded === null && ($blocked = $this->completionBlock($row, $draft, $cycle, $participation, self::now()))) {
            throw new ApiError($blocked);
        }
        $completion = $this->saveCompletion($key, $row, $cycle, $draft,
            ['asOf' => $now, 'progress' => $result['progress'], 'condition' => $draft['condition']['typeKey'], 'proof' => $result['evidence'] ?? []]);
        $this->rechecks->notify('task', $key['task_id'], $key['user_id'], $now, observe: true);
        Events::record($this->db, 'tasks.completed', 'completion:'.$completion->id, $key['user_id'], $key['user_id'], 'task:'.$key['task_id'],
            ['task_id' => $key['task_id'], 'completion_id' => (string) $completion->id, 'period_key' => $key['period_key']]);

        return $completion;
    }

    private function saveCompletion(array $key, object $row, array $cycle, array $draft, array $evidence): object
    {
        $completion = $key + ['definition_revision' => (int) $row->published_revision,
            'period_started_at' => $cycle[2] === null ? null : gmdate('Y-m-d H:i:s', $cycle[2]->getTimestamp()),
            'fact_window' => Input::json($cycle[1]), 'confirmed_at' => Carbon::now('UTC')->format('Y-m-d H:i:s'),
            'pending_until' => $draft['rewards'] ? self::deadlineSort(TaskPeriod::deadline($draft, $cycle[1])) : null,
            'source' => 'confirmed', 'evidence' => Input::json($evidence)];
        $completion['id'] = $this->db->table('ext_task_completions')->insertGetId($completion);

        return (object) $completion;
    }

    // Undated claims sort last. NULL is reserved for rows with nothing left to collect.
    private static function deadlineSort(?string $utc): string
    {
        return $utc === null ? '9999-12-31 23:59:59' : str_replace(['T', 'Z'], [' ', ''], $utc);
    }

    private function settle(User $actor, array $key, object $row, array $draft): object
    {
        $claims = $this->db->table('ext_task_claims');
        $receipt = $key + ['definition_revision' => (int) $row->published_revision, 'claimed_at' => gmdate('Y-m-d H:i:s')];
        // A previous-period claim made during grace must not demote today's task.
        $end = TaskPeriod::byKey($draft, $key['period_key'], self::now())[3];
        $receipt['period_ends_at'] = self::deadlineSort($end ? TaskPeriod::utc($end) : null);
        $receipt['id'] = $claims->insertGetId($receipt);
        $receipt['rewards'] = Input::json($this->grant($actor, $key['user_id'], $draft, (string) $row->publisher_id, 'task_claim', (string) $receipt['id']));
        $claims->where('id', $receipt['id'])->update(['rewards' => $receipt['rewards']]);
        $this->db->table('ext_task_completions')->where($key)->update(['pending_until' => null]);
        Events::record($this->db, 'tasks.claimed', 'claim:'.$receipt['id'], $key['user_id'], $key['user_id'], 'task:'.$key['task_id'],
            ['task_id' => $key['task_id'], 'claim_id' => (string) $receipt['id'], 'period_key' => $key['period_key']]);

        return (object) $receipt;
    }

    private static function cycleKey(string $subject, string $id, string $period): array
    {
        return ['user_id' => $subject, 'task_id' => $id, 'period_key' => $period];
    }

    private static function requireRevision(object $row, int $revision): void
    {
        if ((int) $row->published_revision !== $revision) {
            throw new ApiError('definition_changed');
        }
    }

    private function requireSettlement(array $draft, array $window, string $now): void
    {
        $deadline = TaskPeriod::deadline($draft, $window);
        if ($deadline !== null && $now >= $deadline) {
            throw new ApiError('claim_expired');
        }
        if ($draft['rewards'] === []) {
            throw new ApiError('task_no_rewards');
        }
    }

    public static function acceptanceStart(string $accepted): string
    {
        // Posts have second-resolution timestamps. Use the first full second after enrollment.
        return gmdate('Y-m-d\TH:i:s\Z', (new DateTimeImmutable($accepted, new \DateTimeZone('UTC')))->getTimestamp() + 1);
    }

    private static function participationWindow(array $cycle, ?object $participation, array $snapshot): array
    {
        if ($participation !== null && self::wikiEntries($snapshot) === []) {
            $cycle[1]['from'] = max($cycle[1]['from'] ?? '', self::acceptanceStart($participation->accepted_at));
        }

        return $cycle;
    }

    private function completionBlock(object $row, array $draft, array $cycle, ?object $participation, string $now): ?string
    {
        $availability = self::availability($row, $draft, $now);
        $closed = $cycle[1]['until'] !== null && $now >= $cycle[1]['until'];
        if (in_array($availability, ['disabled', 'upcoming'], true)
            || ($cycle[1]['until'] !== null && $cycle[1]['from'] !== null && $cycle[1]['from'] >= $cycle[1]['until'])) {
            return 'task_unavailable';
        }
        if ($draft['participation'] === 'opt_in' && $participation === null) {
            return 'participation_required';
        }

        if ($closed && !$this->registry->schedule($draft['condition'])['historical']) {
            return 'history_coverage_unverified';
        }

        return $cycle[1]['from'] !== null && $now < $cycle[1]['from'] ? 'criteria_unmet' : null;
    }

    public static function requireMet(array $result): void
    {
        if ($result['state'] === 'met') {
            return;
        }
        if ($result['state'] === 'unmet') {
            throw new ApiError('criteria_unmet');
        }

        throw new ApiError(($result['reasonCode'] ?? null) === 'history_coverage_unverified' ? 'history_coverage_unverified' : 'criteria_unknown');
    }

    public function lockSubject(string $subject): void
    {
        $this->db->table('users')->where('id', $subject)->lockForUpdate()->first() ?? throw new ApiError('subject_not_found', 404);
    }

    public function grant(User $actor, string $subject, array $snapshot, string $publisherId, string $kind, string $id): array
    {
        if ($snapshot['rewards'] === []) {
            return [];
        }
        $publisher = User::query()->find($publisherId) ?? throw new ApiError('funding_unavailable');
        $rewards = [];
        foreach ($snapshot['rewards'] as $index => $binding) {
            $provider = $this->registry->require('rewards', $binding['typeKey'], $binding['typeVersion'])['provider'];
            $args = (array) $binding['params'];
            $funding = $snapshot['fundingAccountId'];
            $provider->authorizeFunding($publisher, $args, $funding);
            $receipt = $provider->grant(new RewardContext($actor, $subject, $funding, $args, $kind, $id, $index + 1, $publisherId));
            $rewards[] = ['itemNo' => $index + 1, 'typeKey' => $binding['typeKey'], 'status' => 'paid', 'receipt' => (object) $receipt];
        }

        return $rewards;
    }

    public function evaluate(object $row, array $snapshot, User $actor, array $subjects, bool $formal = false, bool $draft = false,
        ?array $cycle = null, ?string $asOf = null, ?string $blocked = null, array $anchors = [], ?object $participation = null): array
    {
        $now = $asOf ?? self::now();
        [$period, $window] = $cycle ?? TaskPeriod::at($snapshot, $now);
        $binding = $snapshot['condition'];
        $provider = $this->registry->find('conditions', $binding['typeKey'], $binding['typeVersion'])['provider'] ?? null;
        $available = $blocked === null && ($draft || self::availability($row, $snapshot, $now) === 'open'
            || ($row->enabled && $window['until'] !== null && $now >= $window['until'] && $this->registry->schedule($binding)['historical']));
        $optIn = ($snapshot['participation'] ?? null) === 'opt_in';
        $acceptedFrom = [];
        if ($available && $optIn) {
            if ($participation) {
                $acceptedFrom[$participation->user_id] = self::acceptanceStart($participation->accepted_at);
            } elseif ($draft) {
                $available = false;
                $blocked = 'participation_required';
            } else {
                $accepted = $this->db->table('ext_task_participations')->where('task_id', $row->id)
                    ->where('period_key', $period)->whereIn('user_id', $subjects);
                foreach (($formal ? $accepted->sharedLock() : $accepted)->pluck('accepted_at', 'user_id') as $id => $time) {
                    $acceptedFrom[$id] = self::acceptanceStart($time);
                }
            }
        }
        $batch = new ConditionBatch($actor, $subjects, (string) $row->id, $row->mode, (array) $binding['params'], $period, $window, $now, $formal, $anchors,
            $optIn, isset($row->policy_snapshot) && !$draft ? Input::decode($row->policy_snapshot) : null, $snapshot['timeZone'], $acceptedFrom);
        $results = $available && $provider ? $provider->evaluateMany($batch) : [];
        $output = [];
        foreach ($subjects as $id) {
            $result = $results[$id] ?? [];
            $state = $result['state'] ?? 'unknown';
            if (!in_array($state, ['met', 'unmet', 'unknown'], true)) {
                $state = 'unknown';
            }
            $output[$id] = ['definitionId' => (string) $row->id, 'definitionRevision' => $draft ? null : (int) $row->published_revision,
                'periodKey' => $period, 'window' => $window, 'asOf' => $batch->asOf, 'state' => $state, 'progress' => $result['progress'] ?? null,
                'reasonCode' => $result['reasonCode'] ?? $blocked ?? ($available ? ($provider ? null : 'provider_unavailable') : 'task_unavailable'),
                ...($formal ? ['evidence' => $result['evidence'] ?? []] : []),
                'claimable' => !$draft && $row->mode === 'claim' && $available && $state === 'met'];
        }

        return $output;
    }

    public function taskDetail(User $viewer, string $id, ?string $period = null, bool $withProgress = false): array
    {
        $now = self::now();
        $row = $this->task($id, $period, $now);
        $snapshot = Input::decode($row->snapshot);
        $current = TaskPeriod::at($snapshot, $now);
        $cycle = $period === null ? $current : TaskPeriod::byKey($snapshot, $period, $now);
        $subject = $viewer->isGuest() ? null : (string) $viewer->id;
        $task = $this->taskView($row, $snapshot, $cycle, $subject, $now);
        $enrollment = $completion = $claim = null;
        if ($subject !== null) {
            $key = self::cycleKey($subject, $id, $cycle[0]);
            [$enrollment, $completion] = $this->periodRecords($snapshot, $key, $withProgress);
            $claim = $this->db->table('ext_task_claims')->where($key)->first();
            $task['viewer']['claim'] = $claim === null ? null : $this->claimView($claim);
            $task['viewer']['participation'] = self::participationView($enrollment);
            $task['viewer']['completion'] = self::completionView($completion);
            if ($completion !== null) {
                $terms = $this->completionTerms($completion, $row, $snapshot);
                $task['rewards'] = $this->definitions->rewardLabels($terms['rewards']);
                $task['claimUntil'] = TaskPeriod::deadline($terms, Input::decode($completion->fact_window));
                $task['claimClosed'] = $task['claimUntil'] !== null && $now >= $task['claimUntil'];
            }
        }
        $previousKey = null;
        if ($current[2] !== null) {
            $previous = TaskPeriod::utc($current[2]->modify('-1 second'));
            $candidateKey = TaskPeriod::at($snapshot, $previous)[0];
            $prior = $this->definitions->live('claim', $candidateKey, $now)->where('definitions.id', $id)
                ->select('revisions.definition as snapshot')->first();
            if ($prior !== null) {
                [, $priorWindow] = TaskPeriod::at(Input::decode($prior->snapshot), $previous);
                if ($priorWindow['from'] < $priorWindow['until']) {
                    $previousKey = $candidateKey;
                }
            }
        }
        $closed = $cycle[1]['until'] !== null && $now >= $cycle[1]['until'];
        $canCheck = $task['viewer'] !== null && $row->enabled && !isset($task['viewer']['claim']) && !isset($task['viewer']['completion'])
            && (($task['participation'] ?? null) !== 'opt_in' || $enrollment !== null)
            && (($cycle[0] === $current[0] && $task['availability'] === 'open' && !$closed)
                || ($closed && $task['availability'] !== 'upcoming'
                    && $this->registry->schedule($snapshot['condition'])['historical']));

        $view = $task + ['selectedPeriodKey' => $cycle[0], 'currentPeriodKey' => $current[0], 'previousPeriodKey' => $previousKey,
            'window' => self::participationWindow($cycle, $enrollment, $snapshot)[1], 'canCheck' => $canCheck,
            'condition' => $this->presentation->details($snapshot['condition'])];
        if ($withProgress) {
            $view['check'] = $canCheck ? $this->checkPeriod($row, $snapshot, $viewer, $cycle, $now, $enrollment, $completion, $claim !== null) : null;
        }

        return $view;
    }

    private function baseView(object $row, array $snapshot, string $now): array
    {
        return ['id' => (string) $row->id, 'title' => $snapshot['title'], 'description' => $snapshot['description'],
            'definitionRevision' => (int) $row->published_revision, 'availability' => self::availability($row, $snapshot, $now),
            'rewards' => $this->definitions->rewardLabels($snapshot['rewards']),
            'conditionLabel' => $this->presentation->label($snapshot['condition']),
            'conditionSummary' => $this->presentation->summary($snapshot['condition'])];
    }

    private function taskView(object $row, array $snapshot, array $cycle, ?string $subject, string $now): array
    {
        $item = $this->baseView($row, $snapshot, $now) + array_intersect_key($snapshot, array_flip(['period', 'startsAt', 'endsAt', 'timeZone']));
        $item['display'] = ['groupKey' => $row->display_group, 'position' => (int) $row->display_position];
        $item['viewer'] = $subject === null ? null : ['periodKey' => $cycle[0], 'claim' => null];
        $item['participation'] = $snapshot['participation'];
        $item['claimUntil'] = TaskPeriod::deadline($snapshot, $cycle[1]);
        $item['claimClosed'] = $item['claimUntil'] !== null && $now >= $item['claimUntil'];
        if ($subject !== null) {
            $item['viewer'] += ['participation' => null, 'completion' => null];
        }

        return $item;
    }

    public function views(iterable $rows, User $viewer, string $mode, ?string $subject = null, ?string $period = null, ?string $asOf = null): array
    {
        $ids = [];
        $items = [];
        $now = $asOf ?? self::now();
        $subject ??= $viewer->isGuest() ? null : (string) $viewer->id;
        $periods = [];
        $previews = [];
        $optIn = [];
        foreach ($rows as $row) {
            $id = (string) $row->id;
            $ids[] = $id;
            $snapshot = Input::decode($row->snapshot);
            if ($mode === 'claim') {
                $cycle = $period === null ? TaskPeriod::at($snapshot, $now) : TaskPeriod::byKey($snapshot, $period, $now);
                $periods[$id] = $cycle[0];
                $items[$id] = $this->taskView($row, $snapshot, $cycle, $subject, $now);
                if ($subject !== null && $items[$id]['availability'] === 'open' && !$row->policy_snapshot) {
                    $previews[$id] = [$snapshot['condition'], $cycle[1]];
                }
                if ($snapshot['participation'] === 'opt_in') {
                    $optIn[] = $id;
                }
            } else {
                $items[$id] = $this->baseView($row, $snapshot, $now);
                $items[$id]['award'] = null;
                $items[$id]['display'] = $snapshot['display'] ?? ['groupKey' => 'general', 'parentId' => null, 'position' => 0, 'iconKey' => null];
            }
        }
        if ($subject !== null && $ids !== []) {
            if ($mode === 'claim') {
                foreach ($this->db->table('ext_task_claims')->where('user_id', $subject)->whereIn('task_id', $ids)
                    ->whereIn('period_key', array_unique($periods))->get() as $claim) {
                    if ($periods[$claim->task_id] === $claim->period_key) {
                        $items[$claim->task_id]['viewer']['claim'] = $this->claimView($claim);
                    }
                }
                if ($optIn !== []) {
                    foreach ($this->db->table('ext_task_participations')->where('user_id', $subject)->whereIn('task_id', $optIn)
                        ->whereIn('period_key', array_unique($periods))->get(self::PARTICIPATION) as $record) {
                        if ($periods[$record->task_id] === $record->period_key) {
                            $items[$record->task_id]['viewer']['participation'] = self::participationView($record);
                        }
                    }
                }
                foreach ($this->db->table('ext_task_completions')->where('user_id', $subject)->whereIn('task_id', $ids)
                    ->whereIn('period_key', array_unique($periods))->get(self::COMPLETION) as $record) {
                    if ($periods[$record->task_id] === $record->period_key) {
                        $items[$record->task_id]['viewer']['completion'] = self::completionView($record);
                    }
                }
                $this->listProgress->populate($viewer, $items, $previews, $now);
            } else {
                foreach ($this->db->table('ext_achievement_awards')->where('user_id', $subject)->whereIn('achievement_id', $ids)->get() as $award) {
                    $items[$award->achievement_id]['award'] = Achievements::view($award, $viewer->hasPermission('local-ext.achievements.award'))
                        + ['definitionRevision' => (int) $award->definition_revision];
                }
            }
        }

        return array_values($items);
    }

    public static function availability(object $row, array $definition, string $now): string
    {
        if (!$row->enabled) {
            return 'disabled';
        }
        if ($definition['startsAt'] !== null && $now < $definition['startsAt']) {
            return 'upcoming';
        }

        return $definition['endsAt'] !== null && $now >= $definition['endsAt'] ? 'closed' : 'open';
    }

    public static function now(): string
    {
        return Carbon::now('UTC')->format('Y-m-d\TH:i:s\Z');
    }

    private static function participationView(?object $row): ?array
    {
        return $row === null ? null : ['id' => (string) $row->id, 'taskId' => (string) $row->task_id, 'periodKey' => $row->period_key,
            'definitionRevision' => (int) $row->definition_revision, 'acceptedAt' => str_replace(' ', 'T', $row->accepted_at).'Z'];
    }

    private static function completionView(?object $row): ?array
    {
        return $row === null ? null : ['id' => (string) $row->id, 'taskId' => (string) $row->task_id, 'periodKey' => $row->period_key,
            'definitionRevision' => (int) $row->definition_revision, 'confirmedAt' => Input::iso($row->confirmed_at)];
    }

    private function claimView(object $row): array
    {
        return ['id' => (string) $row->id, 'taskId' => (string) $row->task_id, 'periodKey' => $row->period_key,
            'definitionRevision' => (int) $row->definition_revision, 'claimedAt' => Input::iso($row->claimed_at), 'rewards' => Input::decode($row->rewards)];
    }
}
