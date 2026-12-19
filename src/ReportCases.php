<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Attachments\PostAccess;

final readonly class ReportCases
{
    private const CASES = 'ext_report_cases';
    private const EVENTS = 'ext_report_events';
    private const RESULTS = [
        'hide' => '已限制展示', 'dismiss' => '已驳回', 'restore' => '已恢复',
        'uphold' => '维持原处理', 'changed' => '原内容已变更',
    ];

    public function __construct(private ConnectionInterface $db, private ModerationTargets $targets, private Tokens $tokens) {}

    private function canReview(User $actor, object $case): void
    {
        Api::authorize($actor, 'reports.review');
        Api::authorize($actor, ModerationTargets::PERMISSIONS[$case->type]);
        if ($case->post_id && !$actor->isAdmin()) {
            $post = PostAccess::visiblePosts($actor)->with('discussion.tags')->find($case->post_id);
            if (!$post || !$actor->can('hidePosts', $post->discussion)) {
                throw new ApiError('permission_denied', 403);
            }
        }
    }

    public function queue(User $actor, array $query): array
    {
        Api::authorize($actor, 'reports.review');
        Input::fields($query, ['type', 'status', 'assigneeId', 'from', 'until', 'cursor', 'limit']);
        $types = array_keys(array_filter(ModerationTargets::PERMISSIONS,
            static fn ($permission) => $actor->hasPermission('local-ext.'.$permission)));
        $cases = $this->db->table(self::CASES)->whereIn('type', $types);
        Operations::filterPeriod($cases, 'updated_at', $query);
        if (isset($query['type'])) {
            $cases->where('type', Input::option($query['type'], 'type', array_keys(ModerationTargets::PERMISSIONS)));
        }
        if (isset($query['assigneeId'])) {
            $cases->where('assignee_id', Input::id($query['assigneeId'], 'assigneeId'));
        }
        $status = Input::option($query['status'] ?? 'pending', 'status',
            ['pending', 'open', 'assigned', 'hidden', 'dismissed', 'appealed', 'upheld', 'restored', 'changed', 'all']);
        if ($status === 'pending') {
            $cases->whereIn('status', ['open', 'assigned', 'appealed']);
        } elseif ($status !== 'all') {
            $cases->where('status', $status);
        }

        // Post visibility is expressible in SQL. Check per-discussion moderation on batches before issuing a cursor.
        $checkPosts = !$actor->isAdmin() && array_intersect($types, ['tip', 'rating']);
        if ($checkPosts) {
            $cases->where(static fn ($q) => $q->whereNull('post_id')
                ->orWhereIn('post_id', PostAccess::visiblePosts($actor)->select('posts.id')));
        }
        $limit = $query['limit'] ?? '20';
        if (!is_string($limit) || !preg_match('/^[1-9][0-9]?$/D', $limit)) Input::bad('limit');
        $limit = Input::integer((int) $limit, 'limit', 1, 50);
        $cursor = $query['cursor'] ?? null;
        unset($query['limit'], $query['cursor']);
        ksort($query);
        $scope = 'reports:'.$actor->id.':'.hash('sha256', Input::json($query));
        if ($cursor !== null) {
            $cases->where('id', '<', $this->tokens->unpack($scope, $cursor, 'cursor', 'invalid_cursor')['id']);
        }
        $items = [];
        $batch = $checkPosts ? 64 : $limit + 1;
        do {
            $rows = (clone $cases)->orderByDesc('id')->limit($batch)->get();
            $ids = $rows->pluck('post_id')->filter()->unique();
            $allowed = $checkPosts && $ids->isNotEmpty() ? PostAccess::visiblePosts($actor)->whereIn('posts.id', $ids)
                ->with('discussion.tags')->get()->filter(static fn ($post) => $actor->can('hidePosts', $post->discussion))->keyBy('id') : [];
            foreach ($rows as $row) {
                if ($checkPosts && $row->post_id && !isset($allowed[$row->post_id])) continue;
                if (count($items) === $limit) {
                    return [$items, $this->tokens->pack($scope, ['id' => end($items)['id']])];
                }
                $items[] = self::summary($row);
            }
            if ($rows->count() < $batch) break;
            $cases->where('id', '<', $rows->last()->id);
        } while (true);
        return [$items, null];
    }

    private static function summary(object $row): array
    {
        return ['id' => (string) $row->id, 'type' => $row->type, 'targetId' => $row->target_id,
            'status' => $row->status, 'revision' => (int) $row->revision, 'total' => (int) $row->total,
            'assigneeId' => $row->assignee_id ? (string) $row->assignee_id : null, 'updatedAt' => Input::iso($row->updated_at)];
    }

    private function find(string $id, bool $lock = false): object
    {
        $query = $this->db->table(self::CASES)->where('id', $id);
        return ($lock ? $query->lockForUpdate() : $query)->first() ?? throw new ApiError('report_not_found', 404);
    }

    private function current(User $actor, object $case): ?array
    {
        try {
            $item = $this->targets->read($actor, $case->type, $case->target_id, true);
            return $item['version'] === $case->version ? $item : null;
        } catch (ApiError $e) {
            if ($e->status !== 404) throw $e;
            return null;
        }
    }

    public function detail(User $actor, string $id, bool $staff): array
    {
        $case = $this->find($id);
        $events = $this->db->table(self::EVENTS)->where('case_id', $id);
        if (!$staff) {
            $owner = $actor->id === $case->owner_id && in_array($case->status, ['hidden', 'appealed', 'upheld', 'restored'], true);
            if (!$owner && !(clone $events)->where('reporter_id', $actor->id)->exists()) {
                throw new ApiError('report_not_found', 404);
            }
            $decision = $events->whereIn('action', array_keys(self::RESULTS))->orderByDesc('id')->first();
            return ['id' => $id, 'type' => $case->type, 'status' => $case->status, 'revision' => (int) $case->revision,
                'canAppeal' => $owner && $case->status === 'hidden', 'reason' => $owner ? $decision?->reason : null];
        }
        $this->canReview($actor, $case);
        $target = $this->current($actor, $case);
        $actions = match ($case->status) {
            'open', 'assigned' => $target === null ? ['changed'] :
                [...($case->status === 'open' ? ['claim'] : []), ...($target['hidden'] ? [] : ['hide']), 'dismiss'],
            'hidden', 'upheld' => $target && $target['hidden'] ? ['restore'] : [],
            'appealed' => $target && $target['hidden'] ? ['restore', 'uphold'] : ['changed'],
            default => [],
        };
        return self::summary($case) + ['target' => $target, 'actions' => $actions, 'events' => $events->orderByDesc('id')->limit(100)
            ->get()->map(static fn ($event) => ['action' => $event->action, 'actorId' => (string) $event->actor_id,
                'reason' => $event->reason, 'at' => Input::iso($event->created_at)])->all()];
    }

    public function submit(User $actor, ?string $id, bool $staff, array $input, ?array $direct = null): string
    {
        $request = Input::requestId($input['requestId'] ?? null);
        $action = $direct ? ($input['hidden'] ? 'hide' : 'restore') :
            ($id === null ? 'report' : ($staff ? Input::option($input['action'] ?? null, 'action',
                ['claim', 'hide', 'dismiss', 'restore', 'uphold', 'changed']) : 'appeal'));
        $reason = trim(Input::text($input['reason'] ?? '', 'reason', 1000, $action === 'claim'));
        $expected = $id ? Input::integer($input['expectedRevision'] ?? null, 'expectedRevision') : null;
        if ($direct) {
            [$type, $targetId] = $direct;
        } elseif (!$id) {
            $target = Input::object($input['target'] ?? null, 'target');
            $type = Input::option($target['type'] ?? null, 'target/type', array_keys(ModerationTargets::PERMISSIONS));
            $targetId = Input::text($target['id'] ?? null, 'target/id', 96);
        } else {
            $type = $targetId = null;
        }
        $version = isset($input['version']) ? Input::text($input['version'], 'version', 64) : null;
        $digest = hash('sha256', Input::json([$id, $action, $type, $targetId, $version, $reason, $expected]));
        return $this->db->transaction(function () use ($actor, $id, $request, $action, $type, $targetId, $version,
            $reason, $expected, $digest, $direct, $staff): string {
            $db = $this->db;
            $now = gmdate('Y-m-d H:i:s');
            if ($direct) Api::authorize($actor, ModerationTargets::PERMISSIONS[$type]);
            if ($staff && !$direct) $this->canReview($actor, $this->find($id, true));
            $prior = $db->table(self::EVENTS)->where(['request_id' => $request, 'actor_id' => $actor->id])->lockForUpdate()->first();
            if ($prior) {
                if (!hash_equals($prior->digest, $digest)) throw new ApiError('idempotency_conflict');
                return (string) $prior->case_id;
            }
            if ($id === null) {
                $item = $this->targets->read($actor, $type, $targetId, (bool) $direct, true);
                if ($direct && $item['hidden'] === ($action === 'hide')) throw new ApiError('target_changed');
                if (($direct || !in_array($type, ['attachment', 'style'], true) || $version !== null) && $item['version'] !== $version) {
                    throw new ApiError('target_changed');
                }
                $target = ['type' => $type, 'target_id' => $targetId, 'version' => $item['version']];
                $case = $action === 'restore' ? $db->table(self::CASES)->where($target)
                    ->whereIn('status', ['hidden', 'appealed', 'upheld'])->orderByDesc('id')->lockForUpdate()->first() : null;
                if (!$case) {
                    $key = hash('sha256', Input::json([$type, $targetId, $item['version']]));
                    $db->table(self::CASES)->insertOrIgnore($target + ['active_key' => $key, 'owner_id' => $item['ownerId'],
                        'post_id' => $item['postId'] ?? null, 'created_at' => $now, 'updated_at' => $now]);
                    $case = $db->table(self::CASES)->where('active_key', $key)->lockForUpdate()->first();
                }
                $id = (string) $case->id;
                if (!$direct && $db->table(self::EVENTS)->where(['case_id' => $id, 'reporter_id' => $actor->id])->exists()) {
                    return $id;
                }
            } else {
                $case = $this->find($id, true);
                if (!$staff && ($case->owner_id !== $actor->id || $case->status !== 'hidden')) {
                    throw new ApiError('appeal_unavailable', 403);
                }
                if ((int) $case->revision !== $expected) throw new ApiError('report_changed');
                if ($staff && !in_array($action, $this->detail($actor, $id, true)['actions'], true)) {
                    throw new ApiError('report_changed');
                }
            }
            $changes = ['updated_at' => $now, 'revision' => $case->revision + 1];
            if ($action === 'report') {
                $changes['total'] = $case->total + 1;
            } elseif ($action === 'claim') {
                $changes += ['status' => 'assigned', 'assignee_id' => $actor->id];
            } elseif ($action === 'appeal') {
                $changes += ['status' => 'appealed', 'assignee_id' => null];
            } else {
                if ($action === 'hide' || $action === 'restore') {
                    $item = $this->targets->setHidden($actor, $case->type, $case->target_id, $case->version, $action === 'hide');
                    $changes['version'] = $item['version'];
                }
                $changes += ['active_key' => null, 'assignee_id' => $actor->id, 'status' => match ($action) {
                    'hide' => 'hidden', 'restore' => 'restored', 'dismiss' => 'dismissed', 'uphold' => 'upheld', 'changed' => 'changed',
                }];
            }
            $db->table(self::CASES)->where('id', $id)->update($changes);
            $db->table(self::EVENTS)->insert(['case_id' => $id, 'actor_id' => $actor->id, 'action' => $action,
                'reporter_id' => $action === 'report' ? $actor->id : null, 'request_id' => $request,
                'digest' => $digest, 'reason' => $reason, 'created_at' => $now]);
            if ($staff) {
                Operations::record($db, $actor, ModerationTargets::PERMISSIONS[$case->type], 'report.'.$action,
                    'report', $id, 'success', $case->owner_id ? (string) $case->owner_id : null);
            }
            if (isset(self::RESULTS[$action])) {
                $recipients = $db->table(self::EVENTS)->where('case_id', $id)->whereNotNull('reporter_id')->pluck('reporter_id');
                if ($case->owner_id && in_array($action, ['hide', 'restore', 'uphold'], true)) $recipients->push($case->owner_id);
                foreach ($db->table('users')->whereIn('id', $recipients->unique())->pluck('id') as $recipient) {
                    MemberNotices::record($db, $recipient, 'report', 'case:'.$id.':'.$changes['revision'], [
                        'title' => '举报 #'.$id.' · '.self::RESULTS[$action], 'route' => 'ext.report', 'routeParams' => ['id' => $id],
                    ]);
                }
            }
            return $id;
        }, 3);
    }
}
