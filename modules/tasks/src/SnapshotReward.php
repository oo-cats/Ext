<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

interface SnapshotReward extends TaskReward
{
    /** Resolve the selected product or other external terms once, at publication. */
    public function snapshot(array $params): array;
}
