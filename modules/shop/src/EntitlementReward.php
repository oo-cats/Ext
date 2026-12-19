<?php

declare(strict_types=1);

namespace Local\Ext\Shop;

use Flarum\User\User;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;
use Local\Ext\Tasks\RewardContext;
use Local\Ext\Tasks\SnapshotReward;

final readonly class EntitlementReward implements SnapshotReward
{
    public function __construct(private Container $container) {}

    public function definition(): array
    {
        return ['typeKey' => 'shop.entitlement', 'typeVersion' => 1, 'label' => '商品权益', 'publicParams' => ['productId', 'label', 'days'],
            'paramsSchema' => ['type' => 'object', 'properties' => [
                'productId' => ['type' => 'string', 'maxLength' => 19],
                'revision' => ['type' => 'integer', 'minimum' => 1],
                'label' => ['type' => 'string', 'maxLength' => 200],
                'key' => ['type' => 'string', 'maxLength' => 96],
                'variant' => ['type' => 'string', 'maxLength' => 96],
                'typeKey' => ['type' => 'string', 'maxLength' => 96],
                'typeVersion' => ['type' => 'integer', 'minimum' => 1],
                'days' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 3650],
            ], 'required' => ['productId', 'revision'], 'additionalProperties' => false]];
    }

    public function authorizeFunding(User $actor, array $params, ?string $fundingAccountId): void
    {
        Api::authorize($actor, 'shop.grants');
    }

    public function snapshot(array $params): array
    {
        // Never trust the label, grant key, variant or duration in a draft.
        return $this->container->make(GrantItems::class)->terms(Input::id($params['productId'], 'productId'), Input::integer($params['revision'], 'revision'));
    }

    public function grant(RewardContext $context): array
    {
        $kind = Input::option($context->sourceKind, 'source', ['task_claim', 'achievement_award']);
        return $this->container->make(GrantItems::class)->record($context->subjectId, $context->params, $context->publisherId,
            (string) Str::uuid(), $kind === 'task_claim' ? '任务奖励' : '成就奖励',
            ['source_kind' => $kind, 'source_id' => $context->sourceId, 'source_item' => $context->itemNo]);
    }
}
