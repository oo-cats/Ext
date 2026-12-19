<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

interface ConditionSchedule
{
    /**
     * Event source keys use a provider-owned name of up to 12 characters and a numeric ID.
     * Set periodic for time-driven or partially observable conditions. Set historical only
     * when evaluateMany can reconstruct the complete condition for a closed period.
     * @return array{sources: list<array{string, string}>, periodic: bool, historical: bool}
     */
    public function schedule(array $params): array;
}
