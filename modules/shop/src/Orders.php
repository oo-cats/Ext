<?php

declare(strict_types=1);

namespace Local\Ext\Shop;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\Tokens;
use Local\Ext\Common\Operations;
use Local\Ext\Lua\Business\Decisions;
use Local\Ext\Lua\V2\Events;
use Local\Ext\Wallet\Ledger;

final readonly class Orders
{
    public function __construct(private ConnectionInterface $db, private Catalog $catalog, private Registry $registry,
        private Ledger $ledger, private Tokens $tokens, private Decisions $policies) {}

    public function quote(User $buyer, array $input): array
    {
        Api::authorize($buyer, 'shop.buy');
        Input::fields($input, ['productId', 'currencyId', 'quantity', 'input'], ['productId', 'currencyId']);
        $id = Input::id($input['productId'], 'productId');
        $currency = $input['currencyId'] === null ? null : Input::id($input['currencyId'], 'currencyId');
        $quantity = Input::integer($input['quantity'] ?? 1, 'quantity', 1, 1000);
        $choices = Input::object($input['input'] ?? [], 'input');
        $order = $this->plan($buyer, $this->catalog->product($id), $currency, $quantity, $choices);
        $policy = $this->policy($buyer, $id, false, $order);
        $expires = time() + 300;
        $terms = ['buyerId' => (string) $buyer->id, 'productId' => $id, 'revision' => $order['product']['revision'],
            'quantity' => $quantity, 'currencyId' => $currency, 'unitAmount' => $order['unitAmount'], 'input' => (object) $order['input'],
            'evidence' => $order['evidence'], 'policy' => $policy, 'expires' => $expires];
        $token = $this->tokens->pack('shop.quote', $terms);
        $balance = $currency === null ? null : $this->ledger->balance($currency, Ledger::user($buyer->id));

        return ['quoteToken' => $token, 'productId' => $id, 'productRevision' => $terms['revision'],
            'currencyId' => $currency, 'quantity' => $quantity, 'unitAmount' => $order['unitAmount'],
            'totalAmount' => $order['totalAmount'], 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $expires),
            'fulfillment' => $order['fulfillment'],
            'balance' => $balance === null ? null : (string) $balance,
            'shortfall' => (string) max(0, (int) $order['totalAmount'] - ($balance ?? 0))];
    }

    public function purchase(User $buyer, array $body): array
    {
        Api::authorize($buyer, 'shop.buy');
        Input::fields($body, ['quoteToken', 'requestId'], ['quoteToken', 'requestId']);
        $request = Input::requestId($body['requestId']);
        $token = Input::text($body['quoteToken'], 'quoteToken', 16384);
        $intent = hash('sha256', $token);
        if ($order = $this->findRequest($buyer, $request)) {
            return [$this->replay($order, $intent), false];
        }
        $terms = $this->tokens->unpack('shop.quote', $token, 'quoteToken', 'invalid_quote');
        if ($terms['buyerId'] !== (string) $buyer->id) {
            throw new ApiError('quote_not_found', 404);
        }

        return $this->db->transaction(function () use ($buyer, $terms, $request, $intent): array {
            $this->db->table('users')->where('id', $buyer->id)->lockForUpdate()->first() ?? throw new ApiError('buyer_not_found', 404);
            if ($order = $this->findRequest($buyer, $request, true)) {
                return [$this->replay($order, $intent), false];
            }
            if ($terms['expires'] <= time()) {
                throw new ApiError('quote_expired');
            }
            $id = $terms['productId'];
            $row = $this->catalog->product($id, true);
            if ((int) $row->revision !== $terms['revision']) {
                throw new ApiError('product_changed');
            }
            $snapshot = $this->plan($buyer, $row, $terms['currencyId'], $terms['quantity'], (array) $terms['input'], true);
            if ($snapshot['evidence'] !== $terms['evidence'] || $snapshot['unitAmount'] !== $terms['unitAmount']) {
                throw new ApiError('entitlement_changed');
            }
            if ($this->policy($buyer, $id, true, $snapshot) !== $terms['policy']) {
                throw new ApiError('policy_changed');
            }
            if ($terms['expires'] <= time()) {
                throw new ApiError('quote_expired');
            }
            $now = gmdate('Y-m-d H:i:s');
            $orderId = (string) $this->db->table('ext_shop_orders')->insertGetId([
                'buyer_id' => $buyer->id, 'request_id' => $request, 'intent' => $intent, 'product_id' => $id,
                'status' => 'completed', 'snapshot' => Input::json($snapshot), 'completed_at' => $now,
            ]);
            $provider = $this->registry->require('products', $snapshot['product']['typeKey'], $snapshot['product']['typeVersion'])['provider'];
            $receipt = $provider->deliver(new DeliveryContext($this->db, $buyer, (string) $buyer->id, $orderId, $snapshot, $now));
            if (!isset($receipt['delivery']['label'], $receipt['entitlementRef']) || ($receipt['orderId'] ?? null) !== $orderId) {
                throw new ApiError('delivery_unavailable');
            }
            $payment = null;
            if ($snapshot['currencyId'] !== null) {
                $settlement = $snapshot['settlement'];
                $to = $settlement['mode'] === 'account' ? Ledger::user($settlement['accountId']) : 'system:sink';
                $payment = $this->ledger->transfer($buyer, 'shop:'.$orderId, $snapshot['currencyId'], Ledger::user($buyer->id),
                    $to, (int) $snapshot['totalAmount'], 'shop_order', $orderId, 'purchase');
            }
            $this->usage($id, (string) $buyer->id, $snapshot['quantity']);
            $this->db->table('ext_shop_orders')->where('id', $orderId)->update(['receipt' => Input::json($receipt), 'payment_id' => $payment]);
            Events::record($this->db, 'shop.order.completed', 'order:'.$orderId, (string) $buyer->id,
                (string) $buyer->id, 'product:'.$id, ['order_id' => $orderId, 'product_id' => $id]);

            return [$this->project([$this->record($orderId)])[0], true];
        }, 3);
    }

    private static function canReverse(User $actor): bool
    {
        return $actor->hasPermission('local-ext.wallet.manage') || $actor->hasPermission('local-ext.wallet.reverse');
    }

    public function eligibility(User $actor, object $order, bool $member = false): array
    {
        $reason = $this->refundBlocker($actor, $order, $member);

        return ['allowed' => $reason === null, 'reason' => $reason];
    }

    private function refundBlocker(User $actor, object $order, bool $member): ?string
    {
        if ($order->status === 'refunded') return 'already_refunded';
        if (!$member && !$actor->hasPermission('local-ext.shop.refund')) return 'read_only';
        if (!$member && $order->payment_id !== null && !self::canReverse($actor)) return 'payment_permission';

        $snapshot = Input::decode($order->snapshot);
        if (!$snapshot['refundable']) return 'not_refundable';
        $product = $snapshot['product'];
        $provider = $this->registry->find('products', $product['typeKey'], $product['typeVersion'])['provider'] ?? null;
        if (!$provider instanceof RefundableProductType) return 'provider_unavailable';
        $context = new DeliveryContext($this->db, $actor, (string) $order->buyer_id, (string) $order->id,
            $snapshot, gmdate('Y-m-d H:i:s'));
        $blocker = $provider->refundBlocker($context, Input::decode($order->receipt));
        if ($blocker !== null) return $blocker;

        // A buyer may still file a request when the seller must replenish their balance.
        $settlement = $snapshot['settlement'];
        if (!$member && $order->payment_id !== null && $settlement['mode'] === 'account'
            && $this->ledger->balance($snapshot['currencyId'], Ledger::user($settlement['accountId'])) < (int) $snapshot['totalAmount']) {
            return 'settlement_unavailable';
        }

        return null;
    }

    public function refund(User $actor, string $id, array $body): array
    {
        Api::authorize($actor, 'shop.refund');
        Input::fields($body, ['reason', 'refundRequestId'], ['reason']);
        $requestId = isset($body['refundRequestId']) ? Input::id($body['refundRequestId'], 'refundRequestId') : null;
        $reason = trim(Input::text($body['reason'], 'reason', 1000));
        $initial = $this->record($id);
        if ($initial->payment_id !== null && !self::canReverse($actor)) {
            throw new ApiError('permission_denied', 403);
        }

        return $this->db->transaction(function () use ($actor, $id, $initial, $reason, $requestId): array {
            $this->db->table('users')->where('id', $initial->buyer_id)->lockForUpdate()->first();
            $this->catalog->product((string) $initial->product_id, true);
            $order = $this->record($id, true);
            if ($order->status === 'refunded') {
                return [$this->refundView($this->db->table('ext_shop_refunds')->where('order_id', $id)->first(), Input::decode($order->snapshot)), false];
            }
            $requests = $this->db->table('ext_shop_refund_requests')->where('pending_order_id', $id);
            $pending = (clone $requests)->lockForUpdate()->first(['id']);
            if (($pending ? (string) $pending->id : null) !== $requestId) {
                throw new ApiError('refund_request_changed');
            }

            $snapshot = Input::decode($order->snapshot);
            $provider = $this->registry->require('products', $snapshot['product']['typeKey'], $snapshot['product']['typeVersion'])['provider'];
            if (!$snapshot['refundable'] || !$provider instanceof RefundableProductType) {
                throw new ApiError('refund_unavailable');
            }
            $now = gmdate('Y-m-d H:i:s');
            $provider->revoke(new DeliveryContext($this->db, $actor, (string) $order->buyer_id, $id, $snapshot, $now), Input::decode($order->receipt));
            $payment = null;
            if ($order->payment_id !== null) {
                try {
                    $payment = $this->ledger->reverse($actor, (string) $order->payment_id, 'shop_refund', $id);
                } catch (ApiError $failure) {
                    if ($failure->reason !== 'insufficient_funds') {
                        throw $failure;
                    }
                    throw new ApiError('refund_unavailable');
                }
            }
            $this->usage((string) $order->product_id, (string) $order->buyer_id, -$snapshot['quantity']);
            $refund = ['order_id' => $id, 'actor_id' => $actor->id, 'reason' => $reason, 'payment_id' => $payment, 'refunded_at' => $now];
            $refund['id'] = $this->db->table('ext_shop_refunds')->insertGetId($refund);
            $this->db->table('ext_shop_orders')->where('id', $id)->update(['status' => 'refunded']);
            if ($pending) {
                $requests->update(['refund_id' => $refund['id'], 'reviewer_id' => $actor->id,
                    'reviewed_at' => $now, 'pending_order_id' => null]);
            }
            Operations::record($this->db, $actor, 'shop.refund', 'shop.refund', 'order', $id,
                userId: (string) $order->buyer_id, reference: (string) $refund['id']);
            Events::record($this->db, 'shop.order.refunded', 'order:'.$id, (string) $actor->id,
                (string) $order->buyer_id, 'product:'.$order->product_id, ['order_id' => $id, 'product_id' => (string) $order->product_id]);

            return [$this->refundView((object) $refund, $snapshot), true];
        }, 3);
    }

    public function record(string $id, bool $lock = false): object
    {
        $query = $this->db->table('ext_shop_orders')->where('id', $id);

        return ($lock ? $query->lockForUpdate() : $query)->first() ?? throw new ApiError('order_not_found', 404);
    }

    public function findRequest(User $buyer, string $request, bool $lock = false): ?object
    {
        $query = $this->db->table('ext_shop_orders')->where(['buyer_id' => $buyer->id, 'request_id' => $request]);

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    public function project(iterable $orders, bool $audit = false, bool $detail = true): array
    {
        $refundIds = [];
        foreach ($orders as $row) {
            if ($row->status === 'refunded') {
                $refundIds[] = $row->id;
            }
        }
        $refunds = $refundIds === [] ? [] : $this->db->table('ext_shop_refunds')->whereIn('order_id', $refundIds)->get()->keyBy('order_id')->all();
        $items = [];
        foreach ($orders as $row) {
            $snapshot = Input::decode($row->snapshot);
            $refund = $refunds[$row->id] ?? null;
            $delivery = Input::decode($row->receipt)['delivery'];
            if (!$detail && $snapshot['product']['typeKey'] === BundleProduct::TYPE) {
                unset($delivery['items']);
            }
            $item = ['id' => (string) $row->id, 'requestId' => $row->request_id, 'status' => $row->status,
                'product' => $snapshot['product'], 'quantity' => $snapshot['quantity'], 'currencyId' => $snapshot['currencyId'],
                'unitAmount' => $snapshot['unitAmount'], 'totalAmount' => $snapshot['totalAmount'],
                'paymentId' => $row->payment_id === null ? null : (string) $row->payment_id,
                'delivery' => $delivery, 'completedAt' => Input::iso($row->completed_at),
                'refund' => $refund ? $this->refundView($refund, $snapshot) : null];
            if ($audit) $item['buyerId'] = (string) $row->buyer_id;
            if ($audit && $refund) {
                $item['refundAudit'] = ['actorId' => (string) $refund->actor_id, 'reason' => $refund->reason];
            }
            $items[] = $item;
        }

        return $items;
    }

    private function replay(object $order, string $intent): array
    {
        if (!hash_equals($order->intent, $intent)) {
            throw new ApiError('idempotency_conflict');
        }

        return $this->project([$order])[0];
    }

    private function refundView(object $row, array $snapshot): array
    {
        return ['id' => (string) $row->id, 'orderId' => (string) $row->order_id, 'currencyId' => $snapshot['currencyId'],
            'amount' => $snapshot['totalAmount'], 'refundPaymentId' => $row->payment_id === null ? null : (string) $row->payment_id,
            'refundedAt' => Input::iso($row->refunded_at)];
    }

    private function plan(User $buyer, object $row, ?string $currency, int $quantity, array $input, bool $lock = false): array
    {
        $product = Catalog::view($row);
        if ($row->status !== 'active') {
            throw new ApiError('product_not_found', 404);
        }
        $entry = $this->registry->require('products', $product['typeKey'], $product['typeVersion']);
        Input::integer($quantity, 'quantity', 1, min(1000, $entry['definition']['maxQuantity'] ?? 1));
        $input = Input::schema($input, $entry['definition']['inputSchema'], 'input');
        if (($currency === null) !== ($product['prices'] === [])) {
            Input::bad('currencyId');
        }
        $price = $currency === null ? '0' : (array_column($product['prices'], 'unitAmount', 'currencyId')[$currency] ?? null);
        if ($price === null) {
            Input::bad('currencyId');
        }
        $amount = Input::amount($price, 'price', true);
        if ($amount > intdiv(PHP_INT_MAX, $quantity)) {
            Input::bad('quantity', 'amount_out_of_range');
        }
        if ($currency !== null && !$this->ledger->currency($currency)->enabled) {
            throw new ApiError('currency_unavailable');
        }
        if ($product['settlement']['mode'] === 'account' && $product['settlement']['accountId'] === (string) $buyer->id) {
            throw new ApiError('invalid_buyer');
        }
        if ($product['supplyLimit'] !== null && $quantity > $product['supplyLimit'] - (int) $row->sold) {
            throw new ApiError('sold_out');
        }
        $usage = $this->db->table('ext_shop_buyer_usage')->where(['product_id' => $row->id, 'buyer_id' => $buyer->id]);
        if ($product['perBuyerLimit'] !== null && $quantity > $product['perBuyerLimit'] - (int) ($lock ? $usage->lockForUpdate() : $usage)->value('quantity')) {
            throw new ApiError('purchase_limit');
        }
        $provider = $entry['provider'];
        $selections = [Catalog::selection($product, $currency, $quantity, $input)];
        $offers = $provider instanceof BundleProduct || $provider instanceof Entitlements
            ? $provider->inspectMany($buyer, $selections, $lock)
            : $provider->inspectMany($buyer, $selections);
        $offer = $offers[$product['id']] ?? [];
        if (!($offer['available'] ?? false)) {
            throw new ApiError($offer['reasonCode'] ?? 'delivery_unavailable');
        }

        return ['product' => array_intersect_key($product, array_flip(['id', 'name', 'typeKey', 'typeVersion', 'revision'])),
            'config' => (array) $product['config'], 'input' => $input, 'quantity' => $quantity, 'currencyId' => $currency,
            'unitAmount' => $price, 'totalAmount' => (string) ($amount * $quantity), 'settlement' => $product['settlement'],
            'refundable' => $product['refundable'], 'fulfillment' => $offer['fulfillment'] ?? null,
            ...($provider instanceof BundleProduct ? ['deliveryPlan' => $offer['deliveryPlan']] : []),
            'evidence' => hash('sha256', Input::json($offer['evidence'] ?? []))];
    }

    private function policy(User $buyer, string $id, bool $confirm, array $plan): ?string
    {
        $option = $plan['currencyId'] ?? 'free';
        $result = $this->policies->shop($buyer, $id, $confirm, ['product_revision' => $plan['product']['revision'],
            'quantity' => $plan['quantity'], 'amount' => $plan['totalAmount'], 'evidence' => $plan['evidence']], [$option]);
        if ($result === null) {
            return null;
        }
        if (($result['verdict']['state'] ?? null) !== 'met') {
            throw new ApiError($confirm ? 'policy_changed' : 'purchase_not_allowed');
        }

        return hash('sha256', Input::json([$result['binding'], $result['revision'], $result['version'], $result['verdict']['option'] ?? null]));
    }

    private function usage(string $product, string $buyer, int $delta): void
    {
        $key = ['product_id' => $product, 'buyer_id' => $buyer];
        $this->db->table('ext_shop_buyer_usage')->insertOrIgnore($key + ['quantity' => 0]);
        $this->db->table('ext_shop_buyer_usage')->where($key)->increment('quantity', $delta);
        $this->db->table('ext_shop_products')->where('id', $product)->increment('sold', $delta);
    }
}
