<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\Tokens;
use Local\Ext\Wallet\Ledger;

final class TaskOperationsApi extends Api
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly TaskDefinitions $definitions,
        private readonly AwardBatches $batches,
        private readonly Achievements $achievements,
        private readonly Tokens $tokens,
        private readonly Ledger $ledger,
    ) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        self::authorize($actor);
        $action = $route['action'] ?? null;
        if ($action === 'claim-history') {
            return $this->claims($actor, $query);
        }
        $canAward = $actor->hasPermission('local-ext.achievements.award');
        $canManage = $actor->hasPermission('local-ext.tasks.manage');
        if (!$canAward && !$canManage) {
            throw new ApiError('permission_denied', 403);
        }
        if (!isset($route['id'])) {
            return $this->activities($actor, $query, $canManage);
        }
        $id = Input::id($route['id'], 'id');
        if ($method === 'POST') {
            self::authorize($actor, 'achievements.award');
            Input::fields($query, []);
            if ($action === 'reward-retries') {
                $fields = ['awardId', 'revision', 'attempts'];
                Input::fields($body, $fields, $fields);

                return $this->response($this->achievements->retryReward($actor, $id, Input::id($body['awardId'], 'awardId'),
                    Input::integer($body['revision'], 'revision'), Input::integer($body['attempts'], 'attempts', 0)), 202);
            }
            if ($action === 'award-preview') {
                $preview = $this->batches->preview($actor, $id, $body);

                return $this->response($preview, meta: [
                    'currencies' => $this->ledger->currencyMetadata(array_column($preview['rewards'], 'currencyId')),
                ]);
            }

            return $this->response($this->batches->submit($actor, $id, $body));
        }

        Input::fields($query, ['definitionRevision', 'periodKey', 'list', 'userId', 'limit', 'cursor']);
        $definition = $this->definitions->definition($id);
        if ($definition->published_revision === null || (!$canManage && $definition->mode !== 'award')) {
            throw new ApiError('definition_not_found', 404);
        }

        return $this->report($actor, $definition, $query, $canManage, $canAward);
    }

    private function activities(User $actor, array $query, bool $canManage): JsonResponse
    {
        Input::fields($query, ['q', 'limit', 'cursor']);
        $list = $this->db->table('ext_task_definitions as d')->join('ext_task_revisions as r', static fn ($join) => $join
            ->on('d.id', '=', 'r.definition_id')->on('d.published_revision', '=', 'r.revision'))
            ->select('d.id', 'd.mode', 'd.enabled', 'r.definition->title as title', 'r.revision');
        if (!$canManage) {
            $list->where('d.mode', 'award');
        }
        if (isset($query['q'])) {
            $term = trim(Input::text($query['q'], 'q', 200));
            if (str_starts_with($term, '#')) {
                $list->where('d.id', Input::id(substr($term, 1), 'q'));
            } else {
                $list->where('r.definition->title', 'like', '%'.addcslashes($term, '\\%_').'%');
            }
        }
        [$rows, $next] = $this->tokens->page($list, $query, 'activity-list:'.$actor->id, true, 'd.id');

        return $this->response($rows->map(static fn ($item) => [
            'id' => (string) $item->id, 'title' => $item->title, 'mode' => $item->mode,
            'enabled' => (bool) $item->enabled, 'revision' => (int) $item->revision,
        ])->all(), meta: ['nextCursor' => $next]);
    }

    private function claims(User $actor, array $query): JsonResponse
    {
        Input::fields($query, ['taskId', 'cursor', 'limit']);
        $claims = $this->db->table('ext_task_claims as c')->where('c.user_id', $actor->id)
            ->join('ext_task_revisions as r', static fn ($join) => $join
                ->on('r.definition_id', '=', 'c.task_id')->on('r.revision', '=', 'c.definition_revision'))
            ->select('c.*', 'r.definition->title as title');
        if (isset($query['taskId'])) {
            $claims->where('c.task_id', Input::id($query['taskId'], 'taskId'));
        }
        [$rows, $next] = $this->tokens->page($claims, $query, 'my-claims:'.$actor->id, true, 'c.id');
        $currencies = [];
        $items = [];
        foreach ($rows as $row) {
            $rewards = [];
            foreach (Input::decode($row->rewards) as $reward) {
                if ($reward['typeKey'] === 'currency.credit') {
                    $rewards[] = $reward['receipt'];
                    $currencies[] = $reward['receipt']['currencyId'];
                } elseif ($reward['typeKey'] === 'shop.entitlement') {
                    $rewards[] = ['typeKey' => 'shop.entitlement', 'label' => $reward['receipt']['label'],
                        'productId' => $reward['receipt']['productId'], 'entitlementId' => $reward['receipt']['entitlementId']];
                }
            }
            $items[] = ['id' => (string) $row->id, 'title' => $row->title, 'taskId' => (string) $row->task_id,
                'periodKey' => $row->period_key, 'definitionRevision' => (int) $row->definition_revision,
                'claimedAt' => Input::iso($row->claimed_at), 'rewards' => $rewards];
        }

        return $this->response($items, meta: ['nextCursor' => $next, 'currencies' => $this->ledger->currencyMetadata($currencies)]);
    }

    private function report(User $actor, object $definition, array $query, bool $canManage, bool $canAward): JsonResponse
    {
        $id = (string) $definition->id;
        $award = $definition->mode === 'award';
        $latest = (int) $definition->published_revision;
        $periodKey = isset($query['periodKey']) ? Input::text($query['periodKey'], 'periodKey', 32) : null;
        $live = $award ? null : $this->definitions->live('claim', $periodKey)
            ->where('definitions.id', $id)->select('revisions.revision', 'revisions.definition')->first();
        $effective = $award ? $latest : (int) $live?->revision;
        $version = isset($query['definitionRevision']) ? (int) Input::id($query['definitionRevision'], 'definitionRevision')
            : ($effective ?: $latest);
        $source = $live && $version === $effective ? $live : $this->definitions->revision($id, $version);
        $snapshot = Input::decode($source->definition);
        $period = $periodKey !== null ? TaskPeriod::byKey($snapshot, $periodKey, Progress::now())[0]
            : TaskPeriod::at($snapshot, Progress::now())[0];
        $visible = User::query()->whereVisibleTo($actor)->select('users.id');
        if (isset($query['userId'])) {
            $visible->whereKey(Input::id($query['userId'], 'userId'));
        }
        $base = fn (string $table, string $column) => $this->db->table('ext_'.$table)
            ->where([$column => $id, 'definition_revision' => $version])->whereIn('user_id', clone $visible);

        $sets = [];
        if ($award) {
            $awards = $base('achievement_awards', 'achievement_id');
            $sets['awarded'] = (clone $awards)->where('status', 'awarded');
            $sets['revoked'] = (clone $awards)->where('status', 'revoked');
            foreach (['pending', 'paid', 'blocked'] as $reward) {
                $sets[$reward] = (clone $awards)->where('reward_status', $reward);
            }
        } else {
            if ($snapshot['participation'] === 'opt_in') {
                $sets['accepted'] = $base('task_participations', 'task_id')->where('period_key', $period);
            }
            $sets['completed'] = $base('task_completions', 'task_id')->where('period_key', $period);
            $sets['claimed'] = $base('task_claims', 'task_id')->where('period_key', $period);
        }
        if ($canManage) {
            $sets['failed'] = $base('task_rechecks', 'definition_id')->where(['period_key' => $period, 'state' => 'blocked']);
        }
        $selected = Input::option($query['list'] ?? ($award ? 'awarded' : 'completed'), 'list', array_keys($sets));
        $query += ['periodKey' => $period, 'definitionRevision' => (string) $version, 'list' => $selected];
        $counts = null;
        if (!isset($query['cursor'])) {
            $counts = [];
            if ($award) {
                $stats = $awards->selectRaw("SUM(status = 'awarded') AS awarded, SUM(status = 'revoked') AS revoked,
                    SUM(reward_status = 'pending') AS pending, SUM(reward_status = 'paid') AS paid,
                    SUM(reward_status = 'blocked') AS blocked")->first();
                $counts = array_map('intval', (array) $stats);
            }
            foreach ($sets as $key => $set) {
                $counts[$key] ??= (clone $set)->count();
            }
        }

        $columns = match ($selected) {
            'accepted' => ['accepted_at'],
            'completed' => ['confirmed_at'],
            'claimed' => ['claimed_at', 'rewards'],
            'failed' => ['last_error'],
            default => ['awarded_at', 'status', 'reward_status', 'revision', 'reward_attempts', 'reward_error', 'retry_at'],
        };
        [$rows, $next] = $this->tokens->page($sets[$selected]->select(['id', 'user_id', ...$columns]),
            $query, 'activity-report:'.$actor->id.':'.$id, true);
        $names = $this->db->table('users')->whereIn('id', $rows->pluck('user_id'))->pluck('username', 'id');
        $canAudit = $actor->hasPermission('local-ext.wallet.audit');
        $payments = $canAudit && $award && $selected !== 'failed'
            ? $this->db->table('ext_achievement_rewards')->whereIn('award_id', $rows->pluck('id'))
                ->where('type_key', 'currency.credit')->get(['award_id', 'receipt'])->groupBy('award_id')->all() : [];
        $items = [];
        foreach ($rows as $row) {
            $transactions = [];
            if ($canAudit) {
                foreach (Input::decode($row->rewards ?? null) as $entry) {
                    if (isset($entry['receipt']['transactionId'])) {
                        $transactions[] = $entry['receipt']['transactionId'];
                    }
                }
                foreach ($payments[$row->id] ?? [] as $entry) {
                    $transactions[] = Input::decode($entry->receipt)['transactionId'];
                }
            }
            $failure = ($row->reward_status ?? null) === 'blocked' ? [
                'attempts' => (int) $row->reward_attempts, 'revision' => (int) $row->revision,
                'reason' => $row->reward_error, 'retryAt' => Input::iso($row->retry_at),
                'canRetry' => $canAward && $row->status === 'awarded'
                    && !Achievements::selfGift($actor, (string) $row->user_id, $snapshot),
            ] : null;
            $items[] = ['id' => (string) $row->id, 'userId' => (string) $row->user_id, 'username' => $names->get($row->user_id),
                'at' => Input::iso($row->claimed_at ?? $row->accepted_at ?? $row->confirmed_at ?? $row->awarded_at ?? null),
                'status' => $row->status ?? null, 'rewardStatus' => $row->reward_status ?? null, 'error' => $row->last_error ?? null,
                'transactions' => $transactions, ...($failure ? ['rewardFailure' => $failure] : [])];
        }

        return $this->response($items, meta: ['id' => $id, 'mode' => $definition->mode, 'title' => $snapshot['title'],
            'definitionRevision' => $version, 'latestRevision' => $latest, 'periodKey' => $period, 'list' => $selected,
            'enabled' => (bool) $definition->enabled, 'canRecheck' => $canManage && $definition->enabled && $version === $effective,
            'canAward' => $canAward && $award && $version === $latest, 'counts' => $counts, 'nextCursor' => $next]);
    }
}
