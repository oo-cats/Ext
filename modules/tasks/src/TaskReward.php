<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Flarum\User\User;

interface TaskReward
{
    public function definition(): array;

    public function authorizeFunding(User $actor, array $params, ?string $fundingAccountId): void;

    public function grant(RewardContext $context): array;
}
