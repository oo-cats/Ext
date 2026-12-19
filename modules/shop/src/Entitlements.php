<?php

declare(strict_types=1);

namespace Local\Ext\Shop;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final readonly class Entitlements implements RefundableProductType, BundleItemProductType, GrantableProductType
{
    private array $rightColumns;

    public function __construct(private ConnectionInterface $db) {}

    public function definition(): array
    {
        return [
            'typeKey' => 'entitlement.access', 'typeVersion' => 1, 'label' => '通用授权', 'maxQuantity' => 1,
            'configSchema' => ['type' => 'object', 'properties' => [
                'key' => ['type' => 'string', 'title' => '权益类型', 'maxLength' => 96],
                'variant' => ['type' => 'string', 'title' => '权益对象', 'maxLength' => 96],
                'label' => ['type' => 'string', 'title' => '交付说明', 'maxLength' => 160],
                'days' => ['type' => 'integer', 'title' => '有效天数（0 为永久）', 'minimum' => 0, 'maximum' => 3650, 'default' => 0],
            ], 'required' => ['key', 'variant', 'label'], 'additionalProperties' => false],
            'inputSchema' => ['type' => 'object', 'additionalProperties' => false], 'previewRendererKey' => null,
        ];
    }

    public function validateConfig(User $actor, array $config): array
    {
        Input::typeKey($config['key'], 'config/key');
        if ($config['key'] === 'style.use') {
            Input::bad('config/key');
        }
        Input::text($config['variant'], 'config/variant', 96);
        Input::text($config['label'], 'config/label', 160);

        return $config;
    }

    public function inspectMany(User $buyer, array $selections, bool $lock = false): array
    {
        $rights = [];
        foreach ($selections as $selection) {
            $config = $selection['config'];
            $rights[$selection['selectionKey']] = ['key' => $config['key'], 'variant' => $config['variant']];
        }
        $states = $buyer->isGuest() ? [] : $this->rightStates($buyer, $rights, $lock);
        $result = [];
        foreach ($selections as $selection) {
            $id = $selection['selectionKey'];
            $owned = $states[$id]['permanent'] ?? false;
            $days = $selection['config']['days'];
            $start = $days > 0 ? ($states[$id]['until'] ?? null) : null;
            $preview = ['label' => $selection['config']['label'], 'days' => $days,
                'startsAt' => Input::iso($start), 'expiresAt' => Input::iso($start ? self::expiry($start, $days) : null)];
            $result[$id] = ['available' => !$owned, 'reasonCode' => $owned ? 'entitlement_owned' : null,
                'evidence' => ['start' => $start], 'preview' => $preview, 'fulfillment' => $preview];
        }

        return $result;
    }

    public function grantTerms(array $config): array
    {
        return ['key' => $config['key'], 'variant' => $config['variant'], 'days' => $config['days']];
    }

    public function deliver(DeliveryContext $context): array
    {
        $config = $context->snapshot['config'];
        $start = $context->snapshot['fulfillment']['startsAt'] ?? null;
        return $this->grant($context, $config['key'], $config['variant'], $config['label'], $config['days'],
            $start === null ? null : gmdate('Y-m-d H:i:s', strtotime($start)));
    }

    public function inspectBundleItems(User $buyer, array $selections, bool $lock = false): array
    {
        $items = [];
        foreach ($selections as $selection) {
            $config = $selection['config'];
            if (($config['days'] ?? null) === 0) {
                $items[$selection['selectionKey']] = ['key' => $config['key'], 'variant' => $config['variant']];
            }
        }

        return $items;
    }

    private static function expiry(string $start, int $days): ?string
    {
        return $days > 0 ? gmdate('Y-m-d H:i:s', strtotime($start.' UTC') + $days * 86400) : null;
    }

    public function grant(DeliveryContext $context, string $key, string $variant, string $label, int $days, ?string $start = null): array
    {
        // Each renewal owns its own interval. Refunding a purchase never moves another order's dates.
        $start = max($start, $context->now);
        $expiry = self::expiry($start, $days);
        $context->connection->table('ext_shop_entitlements')->insert($this->grantRow($context, 1, $key, $variant, $expiry, $start));

        return ['orderId' => $context->orderId, 'entitlementRef' => $context->orderId,
            'delivery' => ['label' => $label, 'startsAt' => Input::iso($start), 'expiresAt' => Input::iso($expiry)]];
    }

    public function refundBlocker(DeliveryContext $context, array $receipt): ?string
    {
        return ($receipt['entitlementRef'] ?? null) === $context->orderId
            ? $this->bundleBlocker($context, [1]) : 'delivery_unavailable';
    }

    public function revoke(DeliveryContext $context, array $receipt): void
    {
        if (($receipt['entitlementRef'] ?? null) !== $context->orderId) {
            throw new ApiError('refund_unavailable');
        }
        $this->revokeBundle($context, [1]);
    }

    /** @param list<array{itemNo: int, key: string, variant: string}> $items */
    public function grantBundle(DeliveryContext $context, array $items): void
    {
        if ($items === []) {
            throw new ApiError('delivery_unavailable');
        }
        $context->connection->table('ext_shop_entitlements')->insert(array_map(
            fn ($item) => $this->grantRow($context, $item['itemNo'], $item['key'], $item['variant'], null), $items));
    }

    private function grantRow(DeliveryContext $context, int $itemNo, string $key, string $variant, ?string $expiry, ?string $start = null): array
    {
        return ['order_id' => $context->orderId, 'item_no' => $itemNo, 'user_id' => $context->buyerId,
            'entitlement_key' => $key, 'variant' => $variant, 'starts_at' => $start ?? $context->now, 'expires_at' => $expiry];
    }

    private function unrevoked(DeliveryContext $context, array $itemNos): Builder
    {
        return $context->connection->table('ext_shop_entitlements')->where('order_id', $context->orderId)
            ->where('user_id', $context->buyerId)->whereNull('revoked_at')->whereIn('item_no', $itemNos);
    }

    public function bundleBlocker(DeliveryContext $context, array $itemNos): ?string
    {
        return $itemNos && $this->unrevoked($context, $itemNos)->count() === count($itemNos)
            ? null : 'delivery_unavailable';
    }

    /** @param list<int> $itemNos */
    public function revokeBundle(DeliveryContext $context, array $itemNos): void
    {
        if (!$itemNos || $this->unrevoked($context, $itemNos)->update(['revoked_at' => $context->now]) !== count($itemNos)) {
            throw new ApiError('refund_unavailable');
        }
    }

    /**
     * @param array<int|string, array{key: string, variant: string}> $rights
     * @return array<int|string, array{permanent: bool, until: ?string, identity: int}>
     */
    public function rightStates(User $buyer, array $rights, bool $lock = false): array
    {
        if ($rights === []) {
            return [];
        }
        $single = count($rights) === 1 ? reset($rights) : null;
        $query = $this->db->query();
        if ($single) {
            // A single quote needs no derived table or collation lookup.
            $query->selectRaw('1 AS ordinal, 1 AS identity_no');
        } else {
            [$key, $variant] = $this->rightColumns ??= $this->bundleColumns();
            $query->fromRaw(
                "(SELECT ordinal, $key AS entitlement_key, $variant AS variant
                FROM JSON_TABLE(?, '$[*]' COLUMNS (ordinal FOR ORDINALITY,
                    right_key VARCHAR(96) PATH '$.key', right_variant VARCHAR(96) PATH '$.variant')) AS supplied) AS requested",
                [Input::json(array_values($rights))]);
            $query->selectRaw('ordinal, DENSE_RANK() OVER (ORDER BY requested.entitlement_key, requested.variant) AS identity_no');
        }
        if (!$buyer->isGuest()) {
            $owned = $this->db->table('ext_shop_entitlements')->where('user_id', $buyer->id)->whereNull('revoked_at')->limit(1);
            if ($single) {
                $owned->where(['entitlement_key' => $single['key'], 'variant' => $single['variant']]);
            } else {
                $owned->whereRaw('entitlement_key = requested.entitlement_key AND variant = requested.variant');
            }
            if ($lock) {
                $owned->sharedLock();
            }
            $now = gmdate('Y-m-d H:i:s');
            $permanent = (clone $owned)->selectRaw('1')->whereNull('expires_at')->where('starts_at', '<=', $now);
            // Include already purchased future intervals when calculating the next renewal.
            $temporary = $owned->select('expires_at')->where('expires_at', '>', $now)->orderByDesc('expires_at');
            $query->selectRaw("EXISTS ({$permanent->toSql()}) AS has_permanent, ({$temporary->toSql()}) AS valid_until",
                [...$permanent->getBindings(), ...$temporary->getBindings()]);
        }

        $states = [];
        $ids = array_keys($rights);
        foreach ($query->get() as $row) {
            $states[$ids[(int) $row->ordinal - 1]] = ['identity' => (int) $row->identity_no,
                'permanent' => (bool) ($row->has_permanent ?? false), 'until' => $row->valid_until ?? null];
        }

        return $states;
    }

    /** Match the collation used for standalone ownership, including Unicode variants. */
    private function bundleColumns(): array
    {
        $columns = $this->db->select('SELECT COLUMN_NAME AS name, CHARACTER_SET_NAME AS encoding, COLLATION_NAME AS collation_name
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
            AND COLUMN_NAME IN (?, ?)', [$this->db->getTablePrefix().'ext_shop_entitlements', 'entitlement_key', 'variant']);
        $expressions = [];
        foreach ($columns as $column) {
            if (!preg_match('/^[a-z0-9_]+$/D', $column->encoding) || !preg_match('/^[a-z0-9_]+$/D', $column->collation_name)) {
                throw new \LogicException('Unexpected shop entitlement collation.');
            }
            $source = $column->name === 'entitlement_key' ? 'right_key' : 'right_variant';
            $expressions[$column->name] = "CONVERT($source USING {$column->encoding}) COLLATE {$column->collation_name}";
        }

        return [$expressions['entitlement_key'], $expressions['variant']];
    }

    public function owns(User $user, string $key, string $variant): bool
    {
        return !$user->isGuest() && $this->active($user, $key)->where('variant', $variant)->exists();
    }

    public function variants(User $user, string $key, ?array $ids = null): array
    {
        return $user->isGuest() ? [] : $this->active($user, $key)
            ->when($ids !== null, static fn ($query) => $query->whereIn('variant', $ids))->distinct()->pluck('variant')->all();
    }

    /** @param array<int, string> $variantsByUser */
    public function expirations(string $key, array $variantsByUser, string $now): array
    {
        if ($variantsByUser === []) {
            return [];
        }
        $usersByVariant = [];
        foreach ($variantsByUser as $user => $variant) {
            $usersByVariant[$variant][] = $user;
        }

        return $this->activeAt($now)->where('entitlement_key', $key)->where(static function (Builder $query) use ($usersByVariant): void {
            foreach ($usersByVariant as $variant => $users) {
                $query->orWhere(static fn (Builder $pair) => $pair->where('variant', (string) $variant)
                    ->whereIntegerInRaw('user_id', $users));
            }
        })->selectRaw('user_id, CASE WHEN COUNT(*) = COUNT(expires_at) THEN MAX(expires_at) END AS valid_until')
            ->groupBy('user_id')->pluck('valid_until', 'user_id')->all();
    }

    public function active(User $user, string $key): Builder
    {
        return $this->activeAt(gmdate('Y-m-d H:i:s'))->where('entitlement_key', $key)->where('user_id', $user->id);
    }

    private function activeAt(string $now): Builder
    {
        return $this->db->table('ext_shop_entitlements')->whereNull('revoked_at')->where('starts_at', '<=', $now)
            ->where(static fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now));
    }
}
