<?php

declare(strict_types=1);

namespace Local\Ext\Shop;

use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

/** Manual gifts and activity awards share the same grantable products and ownership records. */
final readonly class GrantItems
{
    public function __construct(private ConnectionInterface $db, private Catalog $catalog, private Registry $registry) {}

    public function terms(string $id, int $revision): array
    {
        $product = Catalog::view($this->catalog->product($id, true));
        if ($product['revision'] !== $revision) throw new ApiError('product_changed');
        $provider = $this->registry->find('products', $product['typeKey'], $product['typeVersion'])['provider'] ?? null;
        if (!$provider instanceof GrantableProductType || $product['status'] !== 'active') {
            throw new ApiError('grant_unavailable');
        }
        $terms = $provider->grantTerms((array) $product['config']);
        return ['productId' => $id, 'revision' => $revision, 'label' => $product['name'], 'typeKey' => $product['typeKey'],
            'typeVersion' => $product['typeVersion'],
            'key' => $terms['key'], 'variant' => $terms['variant'], 'days' => Input::integer($terms['days'], 'days', 0, 3650)];
    }

    /** Caller holds the recipient lock and commits the source receipt in the same transaction. */
    public function record(string $user, array $terms, string $actor, string $request, string $reason, array $source = []): array
    {
        $now = gmdate('Y-m-d H:i:s');
        $expiry = $terms['days'] ? gmdate('Y-m-d H:i:s', strtotime($now.' UTC') + $terms['days'] * 86400) : null;
        $id = (string) $this->db->table('ext_shop_entitlements')->insertGetId([
            'user_id' => $user, 'entitlement_key' => $terms['key'], 'variant' => $terms['variant'],
            'order_id' => null, 'starts_at' => $now, 'expires_at' => $expiry,
        ]);
        $this->db->table('ext_shop_grants')->insert([
            'entitlement_id' => $id, 'product_id' => $terms['productId'], 'product_revision' => $terms['revision'],
            'name' => $terms['label'], 'type_key' => $terms['typeKey'], 'type_version' => $terms['typeVersion'],
            'actor_id' => $actor,
            'request_id' => $request, 'reason' => $reason,
        ] + $source);

        return ['entitlementId' => $id, 'startsAt' => Input::iso($now), 'expiresAt' => Input::iso($expiry)]
            + array_intersect_key($terms, array_flip(['productId', 'label', 'key', 'variant']));
    }
}
