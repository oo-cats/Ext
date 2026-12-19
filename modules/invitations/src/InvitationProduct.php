<?php

declare(strict_types=1);

namespace Local\Ext\Invitations;

use Flarum\User\User;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;
use Local\Ext\Shop\DeliveryContext;
use Local\Ext\Shop\RefundableProductType;
use Local\Ext\Wallet\Ledger;

final readonly class InvitationProduct implements RefundableProductType, \Local\Ext\Shop\InventoryProduct
{
    public const TYPE = 'invitation.code';

    public function __construct(private Invitations $invitations, private InvitationCode $codes, private Ledger $ledger) {}

    public function definition(): array
    {
        return ['typeKey' => self::TYPE, 'typeVersion' => 1, 'label' => '邀请码', 'maxQuantity' => 1,
            'configSchema' => ['type' => 'object', 'properties' => [
                'validDays' => ['type' => 'integer', 'title' => '有效天数', 'minimum' => 1, 'maximum' => 365, 'default' => 30],
                'currencyId' => ['type' => 'string', 'title' => '奖励币种', 'maxLength' => 19],
                'inviterAmount' => ['type' => 'string', 'title' => '购买者奖励', 'maxLength' => 19, 'default' => '0'],
                'inviteeAmount' => ['type' => 'string', 'title' => '受邀人奖励', 'maxLength' => 19, 'default' => '0'],
            ], 'additionalProperties' => false],
            'inputSchema' => ['type' => 'object', 'additionalProperties' => false], 'previewRendererKey' => null];
    }

    public function validateConfig(User $actor, array $config): array
    {
        $inviter = Input::amount($config['inviterAmount'], 'config/inviterAmount', true);
        $invitee = Input::amount($config['inviteeAmount'], 'config/inviteeAmount', true);
        if ($inviter > PHP_INT_MAX - $invitee) {
            Input::bad('config/inviteeAmount', 'amount_out_of_range');
        }
        if ($inviter || $invitee) {
            Api::authorize($actor, 'wallet.manage');
            $this->ledger->currency(Input::id($config['currencyId'] ?? null, 'config/currencyId'));
        } else {
            unset($config['currencyId']);
        }

        return $config;
    }

    public function inventoryMany(User $buyer, array $lines): array
    {
        $summaries = $this->invitations->orderSummaries($buyer->id, array_column($lines, 'orderId'));
        $states = [];
        foreach ($lines as $key => $line) {
            if (isset($summaries[$line['orderId']])) $states[$key] = ['invitation' => $summaries[$line['orderId']]];
        }
        return $states;
    }

    public function inspectMany(User $buyer, array $selections): array
    {
        $currencyIds = array_unique(array_column(array_column($selections, 'config'), 'currencyId'));
        $enabled = array_fill_keys($this->ledger->enabledCurrencyIds($currencyIds), true);
        $canIssue = $this->codes->available();
        $result = [];
        foreach ($selections as $selection) {
            $config = $selection['config'];
            $currency = $config['currencyId'] ?? null;
            $reason = $canIssue ? null : 'invitation_code_unavailable';
            if ($currency !== null && !isset($enabled[$currency])) {
                $reason = 'currency_unavailable';
            }
            $summary = [...$config, 'currencyId' => $currency];
            $result[$selection['selectionKey']] = ['available' => $reason === null, 'reasonCode' => $reason,
                'evidence' => [], 'preview' => $summary,
                'fulfillment' => ['label' => '邀请码（'.$config['validDays'].' 天）', 'startsAt' => null, 'expiresAt' => null, ...$summary]];
        }

        return $result;
    }

    public function deliver(DeliveryContext $context): array
    {
        return $this->invitations->issue($context);
    }

    public function refundBlocker(DeliveryContext $context, array $receipt): ?string
    {
        return $this->invitations->refundBlocker($context, $receipt);
    }

    public function revoke(DeliveryContext $context, array $receipt): void
    {
        $this->invitations->revoke($context, $receipt);
    }
}
