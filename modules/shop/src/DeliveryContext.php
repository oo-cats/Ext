<?php

declare(strict_types=1);

namespace Local\Ext\Shop;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;

final readonly class DeliveryContext
{
    public function __construct(public ConnectionInterface $connection, public User $actor,
        public string $buyerId, public string $orderId, public array $snapshot, public string $now) {}
}
