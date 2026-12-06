<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Flarum\User\User;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Wallet\Ledger;

final readonly class CurrencyCredit implements TaskReward
{
    public function __construct(private Ledger $ledger) {}

    public function definition(): array
    {
        return ['typeKey' => 'currency.credit', 'typeVersion' => 1, 'label' => '货币奖励', 'publicParams' => ['currencyId', 'amount'],
            'paramsSchema' => ['type' => 'object', 'properties' => [
                'currencyId' => ['type' => 'string', 'title' => '币种', 'reference' => 'wallet.currency', 'maxLength' => 19],
                'amount' => ['type' => 'string', 'title' => '最小单位金额', 'maxLength' => 19],
            ], 'required' => ['currencyId', 'amount'], 'additionalProperties' => false]];
    }

    public function authorizeFunding(User $actor, array $params, ?string $fundingAccountId): void
    {
        if ($fundingAccountId === null || $fundingAccountId !== (string) $actor->id) {
            Api::authorize($actor, 'wallet.manage');
        }
        Input::amount($params['amount'], 'rewards/amount');
        if (!$this->ledger->currency(Input::id($params['currencyId'], 'rewards/currencyId'))->enabled) {
            throw new ApiError('currency_unavailable');
        }
    }

    public function grant(RewardContext $context): array
    {
        $params = $context->params;
        $from = $context->fundingAccountId === null ? 'system:issue' : Ledger::user($context->fundingAccountId);
        if ($from === Ledger::user($context->subjectId)) {
            throw new ApiError('invalid_funding_subject');
        }
        $transaction = $this->ledger->transfer($context->actor, $context->operationKey(), $params['currencyId'], $from,
            Ledger::user($context->subjectId), Input::amount($params['amount'], 'amount'), $context->sourceKind, $context->sourceId, 'grant');

        return ['transactionId' => $transaction, 'currencyId' => $params['currencyId'], 'amount' => $params['amount']];
    }
}
