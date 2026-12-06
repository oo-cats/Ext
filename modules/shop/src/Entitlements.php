<?php

declare(strict_types=1);

namespace Local\Ext\Shop;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final readonly class Entitlements implements RefundableProductType, BundleItemProductType
{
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

    public function inspectMany(User $buyer, array $selections): array
    {
        $result = [];
        foreach ($selections as $selection) {
            $preview = ['label' => $selection['config']['label'], 'days' => $selection['config']['days']];
            $result[$selection['selectionKey']] = ['available' => true, 'reasonCode' => null, 'evidence' => [],
                'preview' => $preview, 'fulfillment' => $preview + ['startsAt' => null, 'expiresAt' => null]];
        }

        return $result;
    }

    public function deliver(DeliveryContext $context): array
    {
        $config = $context->snapshot['config'];
        return $this->grant($context, $config['key'], $config['variant'], $config['label'], $config['days']);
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

    public function grant(DeliveryContext $context, string $key, string $variant, string $label, int $days): array
    {
        $expiry = $days > 0 ? gmdate('Y-m-d H:i:s', strtotime($context->now.' UTC') + $days * 86400) : null;
        $context->connection->table('ext_shop_entitlements')->insert($this->grantRow($context, 1, $key, $variant, $expiry));

        return ['orderId' => $context->orderId, 'entitlementRef' => $context->orderId,
            'delivery' => ['label' => $label, 'startsAt' => Input::iso($context->now), 'expiresAt' => Input::iso($expiry)]];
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

    private function grantRow(DeliveryContext $context, int $itemNo, string $key, string $variant, ?string $expiry): array
    {
        return ['order_id' => $context->orderId, 'item_no' => $itemNo, 'user_id' => $context->buyerId,
            'entitlement_key' => $key, 'variant' => $variant, 'starts_at' => $context->now, 'expires_at' => $expiry];
    }

    /** @param list<int> $itemNos */
    public function revokeBundle(DeliveryContext $context, array $itemNos): void
    {
        if ($itemNos === [] || $context->connection->table('ext_shop_entitlements')
            ->where('order_id', $context->orderId)->where('user_id', $context->buyerId)->whereNull('revoked_at')
            ->whereIn('item_no', $itemNos)->update(['revoked_at' => $context->now]) !== count($itemNos)) {
            throw new ApiError('refund_unavailable');
        }
    }

    /**
     * @param array<int|string, array{key: string, variant: string}> $rights
     * @return array<int|string, array{permanent: bool, temporary: bool, identity: int}>
     */
    public function bundleStates(User $buyer, array $rights, bool $lock = false): array
    {
        if ($rights === []) {
            return [];
        }
        [$key, $variant] = $this->bundleColumns();
        $query = $this->db->query()->fromRaw(
            "(SELECT ordinal, $key AS entitlement_key, $variant AS variant
            FROM JSON_TABLE(?, '$[*]' COLUMNS (ordinal FOR ORDINALITY,
                right_key VARCHAR(96) PATH '$.key', right_variant VARCHAR(96) PATH '$.variant')) AS supplied) AS requested",
            [Input::json(array_values($rights))]);
        $query->selectRaw('ordinal, DENSE_RANK() OVER (ORDER BY requested.entitlement_key, requested.variant) AS identity_no');
        if (!$buyer->isGuest()) {
            $owned = $this->activeAt(gmdate('Y-m-d H:i:s'))->where('user_id', $buyer->id)
                ->whereRaw('entitlement_key = requested.entitlement_key AND variant = requested.variant')
                ->selectRaw('1')->limit(1);
            if ($lock) {
                $owned->sharedLock();
            }
            $permanent = (clone $owned)->whereNull('expires_at');
            $temporary = $owned->whereNotNull('expires_at');
            $query->selectRaw("EXISTS ({$permanent->toSql()}) AS has_permanent, EXISTS ({$temporary->toSql()}) AS has_temporary",
                [...$permanent->getBindings(), ...$temporary->getBindings()]);
        }

        $states = [];
        $ids = array_keys($rights);
        foreach ($query->get() as $row) {
            $states[$ids[(int) $row->ordinal - 1]] = ['identity' => (int) $row->identity_no,
                'permanent' => (bool) ($row->has_permanent ?? false), 'temporary' => (bool) ($row->has_temporary ?? false)];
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

    private function active(User $user, string $key): Builder
    {
        return $this->activeAt(gmdate('Y-m-d H:i:s'))->where('entitlement_key', $key)->where('user_id', $user->id);
    }

    private function activeAt(string $now): Builder
    {
        return $this->db->table('ext_shop_entitlements')->whereNull('revoked_at')->where('starts_at', '<=', $now)
            ->where(static fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now));
    }
}
