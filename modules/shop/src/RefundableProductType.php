<?php

declare(strict_types=1);

namespace Local\Ext\Shop;

interface RefundableProductType extends ProductType
{
    /** Read-only preflight. Revoke must validate delivery again under lock. */
    public function refundBlocker(DeliveryContext $context, array $receipt): ?string;

    public function revoke(DeliveryContext $context, array $receipt): void;
}
