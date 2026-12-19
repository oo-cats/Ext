<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Flarum\User\User;

final readonly class RewardContext
{
    public function __construct(public User $actor, public string $subjectId, public ?string $fundingAccountId,
        public array $params, public string $sourceKind, public string $sourceId, public int $itemNo, public string $publisherId) {}

    public function operationKey(): string
    {
        return $this->sourceKind.':'.$this->sourceId.':'.$this->itemNo;
    }
}
