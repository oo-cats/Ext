<?php

declare(strict_types=1);

namespace Local\Ext\Common;

final class RetryBackoff
{
    private const DELAYS = [60, 300, 900, 3600];
    private const MAX_FAILURES = 8;

    /** @return array{attempts: int, nextRunAt: ?string} */
    public static function afterFailure(int $previousFailures, bool $retryable, int $nowUnix): array
    {
        $attempts = $previousFailures + 1;
        $nextRunAt = null;
        if ($retryable && $attempts < self::MAX_FAILURES) {
            $delay = self::DELAYS[min($previousFailures, count(self::DELAYS) - 1)];
            $nextRunAt = gmdate('Y-m-d H:i:s', $nowUnix + $delay);
        }

        return ['attempts' => $attempts, 'nextRunAt' => $nextRunAt];
    }
}
