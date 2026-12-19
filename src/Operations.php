<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

final class Operations
{
    private const PERMISSIONS = [
        'wallet.audit', 'wallet.credit', 'wallet.debit', 'wallet.notes', 'wallet.reverseAdjustment',
        'shop.orders.view', 'shop.refund', 'invitations.view', 'invitations.retry', 'invitations.revoke',
        'reports.review', 'history.view', 'attachments.inspect', 'tasks.manage', 'achievements.award',
        'shop.grants', 'bounty.manage', 'operations.view', 'posts.cleanup', 'posts.move', 'canvas.manage',
    ];

    public static function finished(string $worker): void
    {
        resolve(ConnectionInterface::class)->table('ext_worker_runs')->upsert([
            ['worker' => $worker, 'finished_at' => gmdate('Y-m-d H:i:s')],
        ], ['worker'], ['finished_at']);
    }

    public static function filterPeriod(Builder $rows, string $column, array $query): void
    {
        foreach (['from' => '>=', 'until' => '<'] as $key => $op) {
            if (!isset($query[$key])) continue;
            $utc = Input::time($query[$key], $key);
            $rows->where($column, $op, str_replace('T', ' ', substr($utc, 0, 19)));
        }
        if (isset($query['from'], $query['until']) && $query['from'] >= $query['until']) Input::bad('until');
    }

    public static function permissions(User $actor): array
    {
        if ($actor->isGuest()) {
            return [];
        }
        $targets = array_unique(ModerationTargets::PERMISSIONS);
        $rights = array_filter([...self::PERMISSIONS, ...$targets],
            static fn (string $key) => $actor->hasPermission('local-ext.'.$key));
        if (!array_intersect($rights, $targets)) $rights = array_diff($rights, ['reports.review']);
        if (in_array('history.view', $rights, true) && !self::historyScope($actor, $rights)) {
            $rights = array_diff($rights, ['history.view']);
        }
        return array_values($rights);
    }

    /** The same scopes determine whether history has a reachable source and which rows may appear. */
    public static function historyScope(User $actor, array $rights): array
    {
        if ($actor->isAdmin()) return $rights;
        // A global index cannot authorize individual posts in restricted discussions.
        $scopes = ['wallet.audit', 'shop.refund', 'shop.grants', 'invitations.retry', 'invitations.revoke',
            'achievements.award', 'tasks.manage', 'bounty.manage', 'canvas.manage', 'attachments.inspect'];
        if (in_array('reports.review', $rights, true)) {
            array_push($scopes, 'attachments.restrict', 'profile.moderate', 'style.suspend');
        }
        return array_intersect($rights, $scopes);
    }

    public static function record(ConnectionInterface $db, User $actor, string $permission, string $action,
        string $target, string $targetId, string $result = 'success', ?string $userId = null, ?string $reference = null): void
    {
        $db->table('ext_operations')->insert([
            'actor_id' => $actor->id, 'permission' => $permission, 'action' => $action,
            'target' => $target, 'target_id' => $targetId, 'user_id' => $userId, 'result' => $result,
            'reference' => $reference, 'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }
}
