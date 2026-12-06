<?php

declare(strict_types=1);

namespace Local\Ext\Shop;

use Flarum\User\User;

interface BundleItemProductType extends ProductType
{
    /**
     * Return one permanent entitlement per valid selection, keyed by selectionKey.
     * Use a shared read of the source records when confirming a purchase.
     *
     * @return array<int|string, array{key: string, variant: string, intrinsicOwned?: bool, styleVersionId?: string}>
     */
    public function inspectBundleItems(User $buyer, array $selections, bool $lock = false): array;
}
