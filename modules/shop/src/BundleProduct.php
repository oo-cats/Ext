<?php

declare(strict_types=1);

namespace Local\Ext\Shop;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Lua\Business\Decisions;

final readonly class BundleProduct implements RefundableProductType
{
    public const TYPE = 'shop.bundle';
    public const MAX_ITEMS = 50;

    public function __construct(private ConnectionInterface $db, private Registry $registry,
        private Entitlements $entitlements, private Decisions $decisions) {}

    public function definition(): array
    {
        return [
            'typeKey' => self::TYPE, 'typeVersion' => 1, 'label' => '组合包', 'maxQuantity' => 1,
            'configSchema' => ['type' => 'object', 'additionalProperties' => false, 'properties' => [
                'productIds' => ['type' => 'array', 'title' => '包内商品', 'maxItems' => self::MAX_ITEMS, 'default' => [],
                    'items' => ['type' => 'string', 'maxLength' => 19]],
            ]],
            'inputSchema' => ['type' => 'object', 'additionalProperties' => false],
        ];
    }

    public function validateConfig(User $actor, array $config): array
    {
        $ids = [];
        foreach (Input::list($config['productIds'], 'config/productIds', self::MAX_ITEMS) as $index => $value) {
            $field = 'config/productIds/'.$index;
            $id = Input::id($value, $field);
            if (isset($ids[$id])) {
                Input::bad($field, 'bundle_item_duplicate');
            }
            $ids[$id] = $id;
        }

        return ['productIds' => array_values($ids)];
    }

    public function validateComposition(User $actor, ?string $id, array $ids, array $settlement): void
    {
        if (count($ids) < 2) {
            Input::bad('config/productIds', 'bundle_size');
        }
        $self = array_search($id, $ids, true);
        if ($self !== false) {
            Input::bad('config/productIds/'.$self, 'bundle_item_type');
        }
        [$entries, $states] = $this->load($actor, $ids, true);
        $seen = [];
        foreach ($ids as $index => $childId) {
            $reason = $this->itemReason($entries[$childId] ?? null, $settlement);
            if ($reason !== null) {
                Input::bad('config/productIds/'.$index, $reason);
            }
            $identity = $states[$childId]['identity'];
            if (isset($seen[$identity])) {
                Input::bad('config/productIds/'.$index, 'bundle_item_duplicate');
            }
            $seen[$identity] = true;
        }
    }

    public function candidates(User $actor, iterable $rows): array
    {
        $products = [];
        foreach ($rows as $row) {
            $products[$row->id] = Catalog::view($row);
        }
        $rules = $this->decisions->scopedShopRules(array_keys($products));
        $entries = $this->resolve($actor, $products, $rules, false);

        return array_values(array_map(static function (array $entry): array {
            $product = $entry['product'];

            return [
                'id' => $product['id'], 'name' => $product['name'], 'typeKey' => $product['typeKey'],
                'typeLabel' => $entry['typeLabel'], 'settlement' => $product['settlement'],
                'eligible' => $entry['reason'] === null, 'reasonCode' => $entry['reason'],
            ];
        }, $entries));
    }

    public function inspectMany(User $buyer, array $selections, bool $lock = false): array
    {
        $ids = [];
        foreach ($selections as $selection) {
            foreach ($selection['config']['productIds'] as $id) {
                $ids[$id] = $id;
            }
        }
        [$entries, $states] = $this->load($buyer, array_values($ids), $lock);
        $offers = [];
        foreach ($selections as $selection) {
            $itemIds = $selection['config']['productIds'];
            $items = $plan = $seen = [];
            $valid = count($itemIds) >= 2;
            $grants = 0;
            foreach ($itemIds as $index => $id) {
                $entry = $entries[$id] ?? null;
                $identity = $states[$id]['identity'] ?? null;
                $itemNo = $index + 1;
                if ($this->itemReason($entry, $selection['settlement']) !== null || isset($seen[$identity])) {
                    $valid = false;
                    $items[] = ['itemNo' => $itemNo, 'state' => 'unavailable'];
                    continue;
                }
                $seen[$identity] = true;
                $product = $entry['product'];
                $right = $entry['right'];
                $owned = ($right['intrinsicOwned'] ?? false) || $states[$id]['permanent'];
                $item = [
                    'itemNo' => $itemNo, 'productId' => $id, 'productRevision' => $product['revision'],
                    'typeKey' => $product['typeKey'], 'name' => $product['name'],
                    'state' => $owned ? 'already_owned' : 'will_grant',
                ];
                if (isset($right['styleVersionId'])) {
                    $item['styleVersionId'] = $right['styleVersionId'];
                }
                $plan[] = $item + ['key' => $right['key'], 'variant' => $right['variant'], 'typeVersion' => $product['typeVersion']];
                if (!$owned && $states[$id]['until'] !== null) {
                    $item['upgradeToPermanent'] = true;
                }
                $items[] = $item;
                $grants += (int) !$owned;
            }
            $offers[$selection['selectionKey']] = [
                'available' => $valid && $grants > 0, 'reasonCode' => !$valid ? 'bundle_unavailable' : ($grants === 0 ? 'bundle_owned' : null),
                'summary' => ['itemCount' => count($itemIds), 'owned' => $valid && $grants === 0],
                'preview' => ['items' => $items], 'fulfillment' => ['items' => $items],
                'deliveryPlan' => $plan, 'evidence' => $plan,
            ];
        }

        return $offers;
    }

    public function deliver(DeliveryContext $context): array
    {
        $grants = $items = [];
        foreach ($context->snapshot['deliveryPlan'] as $index => $planned) {
            $item = $context->snapshot['fulfillment']['items'][$index] + ['typeVersion' => $planned['typeVersion']];
            unset($item['upgradeToPermanent']);
            if ($planned['state'] === 'will_grant') {
                $grants[] = $planned;
                $item['state'] = 'granted';
                $item['startsAt'] = Input::iso($context->now);
            }
            $items[] = $item;
        }
        $this->entitlements->grantBundle($context, $grants);

        return ['orderId' => $context->orderId, 'entitlementRef' => $context->orderId,
            'delivery' => ['label' => $context->snapshot['product']['name'], 'items' => $items]];
    }

    private function grantedItems(DeliveryContext $context, array $receipt): array
    {
        if (($receipt['entitlementRef'] ?? null) !== $context->orderId) {
            return [];
        }
        $grants = array_filter($receipt['delivery']['items'], static fn (array $item): bool => $item['state'] === 'granted');

        return array_column($grants, 'itemNo');
    }

    public function refundBlocker(DeliveryContext $context, array $receipt): ?string
    {
        return $this->entitlements->bundleBlocker($context, $this->grantedItems($context, $receipt));
    }

    public function revoke(DeliveryContext $context, array $receipt): void
    {
        $this->entitlements->revokeBundle($context, $this->grantedItems($context, $receipt));
    }

    private function load(User $buyer, array $ids, bool $lock): array
    {
        if ($ids === []) {
            return [[], []];
        }
        $rules = $this->decisions->scopedShopRules($ids, $lock);
        $query = $this->db->table('ext_shop_products')->whereIn('id', $ids)->orderBy('id');
        $rows = ($lock ? $query->sharedLock() : $query)->get();
        $entries = $this->resolve($buyer, $rows->mapWithKeys(static fn (object $row): array => [$row->id => Catalog::view($row)])->all(), $rules, $lock);
        $rights = array_column($entries, 'right', 'id');

        return [$entries, $this->entitlements->rightStates($buyer, $rights, $lock)];
    }

    private function resolve(User $buyer, array $products, array $rules, bool $lock): array
    {
        $entries = $groups = $providers = [];
        foreach ($products as $id => $product) {
            $type = $this->registry->find('products', $product['typeKey'], $product['typeVersion']);
            $provider = $type['provider'] ?? null;
            $reason = match (true) {
                $product['status'] !== 'active' => 'bundle_item_unavailable',
                !$provider instanceof BundleItemProductType => 'bundle_item_type',
                $product['supplyLimit'] !== null || $product['perBuyerLimit'] !== null => 'bundle_item_limited',
                isset($rules[$id]) => 'bundle_item_policy',
                default => null,
            };
            $entries[$id] = ['id' => $id, 'product' => $product, 'typeLabel' => $type['definition']['label'] ?? $product['typeKey'], 'reason' => $reason];
            if ($reason === null) {
                $group = $product['typeKey'].'@'.$product['typeVersion'];
                $providers[$group] = $provider;
                $groups[$group][] = Catalog::selection($product, null, 1, []);
            }
        }
        foreach ($groups as $group => $selections) {
            $rights = $providers[$group]->inspectBundleItems($buyer, $selections, $lock);
            foreach ($selections as $selection) {
                $id = $selection['productId'];
                if (isset($rights[$id])) {
                    $entries[$id]['right'] = $rights[$id];
                } else {
                    $entries[$id]['reason'] = 'bundle_item_unavailable';
                }
            }
        }

        return $entries;
    }

    private function itemReason(?array $entry, array $settlement): ?string
    {
        if ($entry === null) {
            return 'bundle_item_unavailable';
        }

        return $entry['reason'] ?? ($entry['product']['settlement'] == $settlement ? null : 'bundle_item_settlement');
    }
}
