<?php

declare(strict_types=1);

namespace Local\Ext\Shop;

interface ProductPreview
{
    public function preview(array $selection): ?array;
}
