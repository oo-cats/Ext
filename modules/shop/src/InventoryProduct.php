<?php

declare(strict_types=1);

namespace Local\Ext\Shop;

use Flarum\User\User;

interface InventoryProduct
{
    /**
     * Return buyer-visible fields keyed like the input lines. Never include secrets.
     * A line can represent an order, a bundle member, or a right issued without an order.
     */
    public function inventoryMany(User $buyer, array $lines): array;
}
