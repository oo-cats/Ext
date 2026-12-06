<?php

declare(strict_types=1);

namespace Local\Ext\Shop;

final class Registry extends \Local\Ext\Common\Registry
{
    public function productType(ProductType $provider): void
    {
        $definition = $provider->definition();
        $this->add('products', [...$definition, 'refundable' => $provider instanceof RefundableProductType,
            'bundleItem' => $provider instanceof BundleItemProductType], $provider);
    }
}
