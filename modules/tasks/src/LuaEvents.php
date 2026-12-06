<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Local\Ext\Lua\Registry;

final class LuaEvents
{
    public function register(Registry $registry): void
    {
        foreach (['tasks.completed', 'tasks.claimed', 'achievements.awarded'] as $event) {
            $registry->workflowHook($event, 1, ['type' => 'object'], 'event');
        }
    }
}
