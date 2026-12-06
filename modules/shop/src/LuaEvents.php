<?php

declare(strict_types=1);

namespace Local\Ext\Shop;

use Local\Ext\Lua\Registry;

final class LuaEvents
{
    public function register(Registry $registry): void
    {
        foreach (['shop.order.completed', 'shop.order.refunded'] as $event) {
            $registry->workflowHook($event, 1, ['type' => 'object'], 'event');
        }
    }
}
