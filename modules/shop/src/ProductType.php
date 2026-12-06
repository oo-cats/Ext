<?php

declare(strict_types=1);

namespace Local\Ext\Shop;

use Flarum\User\User;

interface ProductType
{
    public function definition(): array;

    public function validateConfig(User $actor, array $config): array;

    public function inspectMany(User $buyer, array $selections): array;

    public function deliver(DeliveryContext $context): array;
}
