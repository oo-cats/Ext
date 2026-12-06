<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Local\Ext\Lua\Workflow;

final readonly class LuaCondition implements TaskCondition
{
    public function __construct(private Workflow $lua) {}

    public function definition(): array
    {
        return ['typeKey' => 'lua.policy', 'typeVersion' => 1, 'label' => '已绑定 Lua 策略',
            'paramsSchema' => ['type' => 'object', 'additionalProperties' => false]];
    }

    public function evaluateMany(ConditionBatch $batch): array
    {
        $result = [];
        $achievement = $batch->mode === 'award';
        foreach ($batch->subjectIds as $id) {
            $policy = $this->lua->decide($achievement ? 'achievements.check' : 'tasks.check', $batch->actor, $id,
                ($achievement ? 'achievement:' : 'task:').$batch->definitionId, ['period' => $batch->window,
                    'period_key' => $batch->periodKey, 'definition_id' => $batch->definitionId], $batch->formal);
            $verdict = $policy['verdict'] ?? [];
            $result[$id] = ['state' => $verdict['state'] ?? 'unknown', 'reasonCode' => $verdict['reason'] ?? ($policy ? null : 'policy_unavailable')];
        }

        return $result;
    }
}
