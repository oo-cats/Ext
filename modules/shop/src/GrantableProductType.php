<?php

declare(strict_types=1);

namespace Local\Ext\Shop;

interface GrantableProductType extends ProductType
{
    /**
     * Resolve a single right without purchasing a product. Validate mutable
     * dependencies under lock before returning the terms.
     *
     * @return array{key: string, variant: string, days: int}
     */
    public function grantTerms(array $config): array;
}
