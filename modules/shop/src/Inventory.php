<?php

declare(strict_types=1);

namespace Local\Ext\Shop;

use Flarum\User\User;
use Psr\Log\LoggerInterface;

final readonly class Inventory
{
    public function __construct(private Registry $registry, private LoggerInterface $logger) {}

    public function project(User $buyer, array $orders): array
    {
        $groups = [];
        foreach ($orders as $i => $order) {
            if (($order['active'] ?? true) === false) continue;
            $bundle = $order['product']['typeKey'] === BundleProduct::TYPE;
            $items = $bundle ? ($order['delivery']['items'] ?? []) : [$order['delivery']];
            foreach ($items as $j => $item) {
                if ($bundle && $item['state'] !== 'granted') continue;
                $type = $bundle ? $item['typeKey'] : $order['product']['typeKey'];
                $version = $bundle ? $item['typeVersion'] : $order['product']['typeVersion'];
                $key = $order['id'].':'.($item['itemNo'] ?? 0);
                $groups[$type][$version][$key] = [
                    'orderId' => isset($order['entitlementId']) ? $order['orderId'] : $order['id'],
                    'entitlementId' => $order['entitlementId'] ?? null, 'delivery' => $item,
                    'i' => $i, 'j' => $bundle ? $j : null,
                ];
            }
        }
        foreach ($groups as $type => $versions) {
            foreach ($versions as $version => $lines) {
                $provider = $this->registry->find('products', $type, (int) $version)['provider'] ?? null;
                if ($provider !== null && !$provider instanceof InventoryProduct) continue;
                try {
                    $states = $provider?->inventoryMany($buyer, $lines) ?? [];
                } catch (\Exception $error) {
                    $this->logger->warning('Inventory state unavailable', ['type' => $type, 'error' => get_class($error)]);
                    $states = [];
                }
                foreach ($lines as $key => $line) {
                    $fields = $states[$key] ?? ['statusUnavailable' => true];
                    if ($line['j'] === null) {
                        $orders[$line['i']]['delivery'] += $fields;
                    } else {
                        $orders[$line['i']]['delivery']['items'][$line['j']] += $fields;
                    }
                }
            }
        }

        return $orders;
    }
}
