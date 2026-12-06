<?php

declare(strict_types=1);

namespace Local\Ext\Posts\Documents;

/** Validates settings associated with a single tag combination. */
interface RuleSettings
{
    public function normalizeRuleSettings(array $settings, string $path): array;
}
