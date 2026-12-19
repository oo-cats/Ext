<?php

declare(strict_types=1);

namespace Local\Ext\Shop;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\Operations;

final readonly class ManualGrants
{
    public function __construct(private ConnectionInterface $db, private GrantItems $items) {}

    public function issue(User $actor, array $body): array
    {
        Api::authorize($actor, 'shop.grants');
        $fields = ['requestId', 'userId', 'productId', 'expectedRevision', 'reason'];
        Input::fields($body, $fields, $fields);
        $userId = Input::id($body['userId'], 'userId');
        $productId = Input::id($body['productId'], 'productId');
        $revision = Input::integer($body['expectedRevision'], 'expectedRevision');
        $reason = trim(Input::text($body['reason'], 'reason', 500));
        $request = Input::requestId($body['requestId']);
        if ($userId === (string) $actor->id) throw new ApiError('grant_self', 403);

        return $this->db->transaction(function () use ($actor, $userId, $productId, $revision, $reason, $request): array {
            // Lock in numeric order. Purchases and refunds also lock the recipient first.
            $locked = $this->db->table('users')->whereIn('id', [$actor->id, $userId])
                ->orderBy('id')->lockForUpdate()->get(['id']);
            if ($locked->count() !== 2 || !User::query()->whereVisibleTo($actor)->whereKey($userId)->exists()) {
                throw new ApiError('user_not_found', 404);
            }

            $prior = $this->db->table('ext_shop_grants as g')->join('ext_shop_entitlements as e', 'e.id', '=', 'g.entitlement_id')
                ->where(['g.actor_id' => $actor->id, 'g.request_id' => $request])->first(['g.*', 'e.user_id']);
            if ($prior) {
                if ((string) $prior->user_id !== $userId || (string) $prior->product_id !== $productId
                    || (int) $prior->product_revision !== $revision || $prior->reason !== $reason) {
                    throw new ApiError('idempotency_conflict');
                }

                return [(string) $prior->entitlement_id, false];
            }

            $terms = $this->items->terms($productId, $revision);
            $now = gmdate('Y-m-d H:i:s');
            $right = ['user_id' => $userId, 'entitlement_key' => $terms['key'], 'variant' => $terms['variant']];
            $overlap = $this->db->table('ext_shop_entitlements')->where($right)->whereIn('id',
                $this->db->table('ext_shop_grants')->where('source_kind', 'manual')->select('entitlement_id'))
                ->whereNull('revoked_at')->where(static fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now))
                ->lockForUpdate()->first(['id']);
            if ($overlap) throw new ApiError('grant_active');
            $id = $this->items->record($userId, $terms, (string) $actor->id, $request, $reason)['entitlementId'];
            Operations::record($this->db, $actor, 'shop.grants', 'shop.grant', 'grant', $id, userId: $userId);

            return [$id, true];
        }, 3);
    }

    public function revoke(User $actor, string $id, array $body): void
    {
        Api::authorize($actor, 'shop.grants');
        Input::fields($body, ['reason'], ['reason']);
        $reason = trim(Input::text($body['reason'], 'reason', 500));
        $userId = $this->db->table('ext_shop_entitlements')->where('id', $id)->whereNull('order_id')->value('user_id')
            ?? throw new ApiError('grant_not_found', 404);
        if ((int) $userId === (int) $actor->id) throw new ApiError('grant_self', 403);

        $this->db->transaction(function () use ($actor, $id, $reason, $userId): void {
            $this->db->table('users')->where('id', $userId)->lockForUpdate()->first(['id']);
            if (!User::query()->whereVisibleTo($actor)->whereKey($userId)->exists()) {
                throw new ApiError('grant_not_found', 404);
            }
            $right = $this->db->table('ext_shop_entitlements')->where(['id' => $id, 'user_id' => $userId])->whereNull('order_id');
            $row = (clone $right)->lockForUpdate()->first() ?? throw new ApiError('grant_not_found', 404);
            if ($row->revoked_at !== null) return;
            $now = gmdate('Y-m-d H:i:s');
            if ($row->expires_at !== null && $row->expires_at <= $now) throw new ApiError('grant_expired');
            if (!$this->db->table('ext_shop_grants')->where('entitlement_id', $id)->where('source_kind', 'manual')
                ->update(['revoked_by' => $actor->id, 'revocation_reason' => $reason])) {
                throw new ApiError('grant_not_found', 404);
            }
            $right->update(['revoked_at' => $now]);
            Operations::record($this->db, $actor, 'shop.grants', 'shop.grant.revoke', 'grant', $id, userId: (string) $userId);
        }, 3);
    }
}
