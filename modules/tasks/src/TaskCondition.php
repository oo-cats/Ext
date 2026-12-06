<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

interface TaskCondition
{
    public function definition(): array;

    /** @return array<string, array{state: string, progress?: array, reasonCode?: string}> */
    public function evaluateMany(ConditionBatch $batch): array;
}
