<?php

declare(strict_types=1);

namespace Local\Ext\Invitations;

use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;
use Local\Ext\Common\Tokens;
use Local\Ext\Wallet\Ledger;

final class InvitationApi extends Api
{
    private const REWARD_STATES = ['none', 'waiting', 'pending', 'paid', 'blocked', 'skipped'];

    public function __construct(private readonly ConnectionInterface $db, private readonly Invitations $invitations,
        private readonly Rewards $rewards, private readonly Tokens $tokens, private readonly SettingsRepositoryInterface $settings,
        private readonly Ledger $ledger) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        $id = isset($route['id']) ? Input::id($route['id'], 'id') : null;
        $action = $route['action'] ?? null;
        if (!isset($route['admin'])) {
            self::authorize($actor);
            if ($action === 'code') {
                return $this->response(['code' => $this->invitations->code($id, $actor->id)]);
            }

            return $this->response($this->invitations->ownerDetail($id, $actor->id));
        }

        if ($action === 'settings') {
            self::authorize($actor, 'invitations.manage');
            if ($method === 'PUT') {
                Input::fields($body, ['signupMode'], ['signupMode']);
                $this->settings->set(Registration::SETTING, Input::option($body['signupMode'], 'signupMode', ['optional', 'required']));
            }

            return $this->response(['signupMode' => Registration::normalizeMode($this->settings->get(Registration::SETTING))]);
        }
        self::authorize($actor, 'invitations.view');
        if ($action === 'reward-retries') {
            self::authorize($actor, 'invitations.retry');
            Input::fields($body, []);

            return $this->response($this->rewards->retry($actor, $id));
        }
        if ($id !== null) {
            Input::fields($query, []);
            if ($action === 'code-actions') {
                self::authorize($actor, 'invitations.revoke');
                $this->invitations->changeCode($actor, $id, $body);
            }
            $item = $this->adminView($this->invitations->record($id));
            if ($actor->hasPermission('local-ext.invitations.revoke')) {
                $item['lastAction'] = $this->invitations->lastAction($id);
            }

            return $this->response($item, meta: ['currencies' => $this->ledger->currencyMetadata([$item['currencyId']])]);
        }
        Input::fields($query, ['orderId', 'inviterId', 'inviteeId', 'rewardStatus', 'limit', 'cursor']);
        $table = $this->db->table('ext_invitations')->select(['id', 'order_id', 'inviter_id', 'invitee_id', 'issued_at',
            'expires_at', 'revoked_at', 'redeemed_at', 'confirmed_at', 'reward_currency_id', 'inviter_amount', 'invitee_amount',
            'reward_status', 'reward_transaction_id', 'reward_result', 'next_run_at', 'attempts', 'last_error']);
        foreach (['orderId' => 'order_id', 'inviterId' => 'inviter_id', 'inviteeId' => 'invitee_id'] as $field => $column) {
            if (isset($query[$field])) $table->where($column, Input::id($query[$field], $field));
        }
        if (isset($query['rewardStatus'])) {
            $table->where('reward_status', Input::option($query['rewardStatus'], 'rewardStatus', self::REWARD_STATES));
        }
        [$rows, $next] = $this->tokens->page($table, $query, 'invitations-admin:'.$actor->id, true);

        return $this->response($rows->map($this->adminView(...))->all(), meta: ['nextCursor' => $next]);
    }

    private function adminView(object $row): array
    {
        return ['id' => (string) $row->id, 'orderId' => (string) $row->order_id, 'status' => Invitations::status($row),
            'expiresAt' => Input::iso($row->expires_at), 'redeemedAt' => Input::iso($row->redeemed_at),
            'confirmedAt' => Input::iso($row->confirmed_at),
            'inviterId' => $row->inviter_id === null ? null : (string) $row->inviter_id,
            'inviteeId' => $row->invitee_id === null ? null : (string) $row->invitee_id, 'issuedAt' => Input::iso($row->issued_at),
            'revokedAt' => Input::iso($row->revoked_at), 'rewardStatus' => $row->reward_status,
            'currencyId' => $row->reward_currency_id === null ? null : (string) $row->reward_currency_id,
            'inviterAmount' => (string) $row->inviter_amount, 'inviteeAmount' => (string) $row->invitee_amount,
            'transactionId' => $row->reward_transaction_id === null ? null : (string) $row->reward_transaction_id,
            'rewardResult' => (object) Input::decode($row->reward_result), 'lastError' => $row->last_error,
            'nextRunAt' => Input::iso($row->next_run_at), 'attempts' => (int) $row->attempts];
    }
}
