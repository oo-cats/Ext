<?php

declare(strict_types=1);

namespace Local\Ext\Lua\V2;

final readonly class PolicyTicket
{
    public function __construct(
        public string $hook,
        public string $scope,
        public string $actorId,
        public string $subjectId,
        public string $policyDigest,
        public string $evidenceDigest,
        public string $expiresAt,
        public ?array $verdict,
    ) {}
}
