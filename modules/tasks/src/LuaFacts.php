<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Local\Ext\Common\Input;
use Local\Ext\Lua\Registry;
use Local\Ext\Lua\V2\Invocation;
use Local\Ext\Lua\V2\Provider;

final readonly class LuaFacts
{
    public function __construct(private TaskFacts $facts) {}

    public function register(Registry $registry): void
    {
        foreach (['tasks.completed_periods' => 'task_id', 'achievements.status' => 'achievement_id'] as $name => $field) {
            $registry->workflowFact($name, 1, Provider::object([$field => ['type' => 'string', 'maxLength' => 19]], [$field]),
                function (array $ids, array $args, Invocation $context, array $window) use ($name, $field): array {
                    $args[$field] = Input::id($args[$field], $field);
                    return $this->facts->read($name, $context->actor, $ids, $args, [
                        'from' => Input::iso($window['from']), 'until' => Input::iso($window['until']),
                    ], Input::iso($window['as_of']));
                });
        }
    }
}
