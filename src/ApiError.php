<?php

declare(strict_types=1);

namespace Local\Ext\Common;

final class ApiError extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $status = 409,
        public readonly ?string $pointer = null, public readonly array $meta = [])
    {
        parent::__construct($reason);
    }
}
