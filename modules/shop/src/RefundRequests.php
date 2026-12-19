<?php

declare(strict_types=1);

namespace Local\Ext\Shop;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\Operations;

final readonly class RefundRequests
{
    public function __construct(private ConnectionInterface $db, private Orders $orders) {}

    public function latest(string $orderId): ?array
    {
        $row = $this->db->table('ext_shop_refund_requests')->where('order_id', $orderId)->orderByDesc('id')->first();

        return $row ? self::view($row) : null;
    }

    /** Serialize submissions and decisions on the same order as the refund. */
    public function submit(User $buyer, string $orderId, array $body): array
    {
        Api::authorize($buyer);
        Input::fields($body, ['requestId', 'reason'], ['requestId', 'reason']);
        $request = Input::requestId($body['requestId']);
        $reason = trim(Input::text($body['reason'], 'reason', 500));

        return $this->db->transaction(function () use ($buyer, $orderId, $request, $reason): array {
            $order = $this->orders->record($orderId, true);
            if ((int) $order->buyer_id !== (int) $buyer->id) {
                throw new ApiError('order_not_found', 404);
            }

            $table = $this->db->table('ext_shop_refund_requests');
            $existing = (clone $table)->where(['order_id' => $orderId, 'request_id' => $request])->lockForUpdate()->first();
            if ($existing) {
                if ($existing->reason !== $reason) throw new ApiError('idempotency_conflict');

                return [self::view($existing), false];
            }
            if ((clone $table)->where('pending_order_id', $orderId)->lockForUpdate()->first(['id'])) {
                throw new ApiError('refund_pending');
            }
            if (!$this->orders->eligibility($buyer, $order, member: true)['allowed']) {
                throw new ApiError('refund_unavailable');
            }
            $id = $table->insertGetId(['order_id' => $orderId, 'pending_order_id' => $orderId,
                'request_id' => $request, 'reason' => $reason, 'requested_at' => gmdate('Y-m-d H:i:s')]);

            return [self::view($table->find($id)), true];
        }, 3);
    }

    public function reject(User $actor, string $orderId, array $body): array
    {
        Api::authorize($actor, 'shop.refund');
        Input::fields($body, ['refundRequestId', 'reason'], ['refundRequestId', 'reason']);
        $id = Input::id($body['refundRequestId'], 'refundRequestId');
        $reason = trim(Input::text($body['reason'], 'reason', 500));

        return $this->db->transaction(function () use ($actor, $orderId, $id, $reason): array {
            $order = $this->orders->record($orderId, true);
            $request = $this->db->table('ext_shop_refund_requests')->where('order_id', $orderId)->where('id', $id);
            $row = (clone $request)->lockForUpdate()->first();
            if (!$row || $row->pending_order_id === null || $order->status !== 'completed') {
                throw new ApiError('refund_request_changed');
            }
            $request->update(['reviewed_at' => gmdate('Y-m-d H:i:s'), 'reviewer_id' => $actor->id,
                'rejection' => $reason, 'pending_order_id' => null]);
            Operations::record($this->db, $actor, 'shop.refund', 'shop.refund.reject', 'order', $orderId,
                userId: (string) $order->buyer_id, reference: $id);

            return self::view($request->first());
        }, 3);
    }

    private static function view(object $row): array
    {
        return ['id' => (string) $row->id, 'reason' => $row->reason, 'requestedAt' => Input::iso($row->requested_at),
            'status' => $row->pending_order_id ? 'pending' : ($row->refund_id ? 'approved' : 'rejected'),
            'reviewedAt' => Input::iso($row->reviewed_at), 'rejection' => $row->rejection,
            'refundId' => $row->refund_id ? (string) $row->refund_id : null];
    }
}
