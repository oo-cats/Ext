<?php

declare(strict_types=1);

namespace Local\Ext\Invitations;

use Closure;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\Operations;
use Local\Ext\Shop\DeliveryContext;
use SensitiveParameter;

final readonly class Invitations
{
    public function __construct(private ConnectionInterface $db, private InvitationCode $codes, private \Illuminate\Contracts\Container\Container $container) {}

    public function issue(DeliveryContext $context): array
    {
        $config = $context->snapshot['config'];
        $expires = gmdate('Y-m-d H:i:s', strtotime($context->now.' UTC') + $config['validDays'] * 86400);
        $table = $context->connection->table('ext_invitations');
        $record = [
            'order_id' => $context->orderId, 'inviter_id' => $context->buyerId, 'issued_at' => $context->now, 'expires_at' => $expires,
            'reward_currency_id' => $config['currencyId'] ?? null, 'inviter_amount' => $config['inviterAmount'],
            'invitee_amount' => $config['inviteeAmount'], 'reward_status' => isset($config['currencyId']) ? 'waiting' : 'none',
        ];
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            [$digest, $secret] = $this->codes->issue();
            try {
                $id = (string) $table->insertGetId($record + ['code_digest' => $digest, 'code_secret' => $secret]);

                return ['orderId' => $context->orderId, 'entitlementRef' => $id, 'delivery' => [
                    'label' => '一次性邀请码', 'startsAt' => Input::iso($context->now), 'expiresAt' => Input::iso($expires), 'invitationId' => $id,
                ]];
            } catch (UniqueConstraintViolationException $failure) {
                if (!(clone $table)->where('code_digest', $digest)->lockForUpdate()->first(['id'])) {
                    throw $failure;
                }
            }
        }

        throw new ApiError('delivery_unavailable');
    }

    private function refundIssue(?object $row, array $receipt): ?string
    {
        if ($row === null || (string) $row->id !== ($receipt['entitlementRef'] ?? null)) {
            return 'delivery_unavailable';
        }

        return $row->redeemed_at !== null ? 'invitation_used' : null;
    }

    public function refundBlocker(DeliveryContext $context, array $receipt): ?string
    {
        $row = $context->connection->table('ext_invitations')->where('order_id', $context->orderId)->first(['id', 'redeemed_at']);

        return $this->refundIssue($row, $receipt);
    }

    public function revoke(DeliveryContext $context, array $receipt): void
    {
        $query = $context->connection->table('ext_invitations')->where('order_id', $context->orderId);
        $row = (clone $query)->lockForUpdate()->first(['id', 'redeemed_at', 'revoked_at', 'reward_status']);
        if ($this->refundIssue($row, $receipt) !== null) {
            throw new ApiError('refund_unavailable');
        }
        // A moderator may already have invalidated a leaked code without refunding the order.
        if ($row->revoked_at === null) {
            $query->update(self::revoked($row, $context->now));
        }
    }

    private static function revoked(object $row, string $now): array
    {
        return ['revoked_at' => $now, 'code_secret' => null,
            'reward_status' => $row->reward_status === 'none' ? 'none' : 'skipped'];
    }

    private function actions(string $id): Builder
    {
        return $this->db->table('ext_invitation_actions')->where('invitation_id', $id)->orderByDesc('id');
    }

    public function lastAction(string $id): ?array
    {
        $row = $this->actions($id)->first();

        return $row ? ['id' => (string) $row->id, 'action' => $row->action, 'actorId' => (string) $row->actor_id,
            'at' => Input::iso($row->created_at), 'reason' => $row->reason] : null;
    }

    public function changeCode(User $actor, string $id, array $body): void
    {
        $fields = ['action', 'reason', 'expectedActionId'];
        Input::fields($body, $fields, $fields);
        $action = Input::option($body['action'], 'action', ['revoke', 'replace']);
        $reason = trim(Input::text($body['reason'], 'reason', 500));
        $expected = $body['expectedActionId'] === null ? null : Input::id($body['expectedActionId'], 'expectedActionId');

        $this->db->transaction(function () use ($actor, $id, $action, $reason, $expected): void {
            $query = $this->db->table('ext_invitations')->where('id', $id);
            $row = (clone $query)->lockForUpdate()->first() ?? throw new ApiError('invitation_not_found', 404);
            $now = gmdate('Y-m-d H:i:s');
            $last = $this->actions($id)->lockForUpdate()->first(['id']);
            if (($last ? (string) $last->id : null) !== $expected || self::status($row, $now) !== 'available') {
                throw new ApiError('invitation_changed');
            }

            if ($action === 'replace') {
                [$digest, $secret] = $this->codes->issue();
                $query->update(['code_digest' => $digest, 'code_secret' => $secret]);
            } else {
                $query->update(self::revoked($row, $now));
            }
            $actionId = $this->db->table('ext_invitation_actions')->insertGetId([
                'invitation_id' => $id, 'actor_id' => $actor->id, 'action' => $action,
                'reason' => $reason, 'created_at' => $now,
            ]);
            Operations::record($this->db, $actor, 'invitations.revoke', 'invitations.'.$action, 'invitation', $id,
                userId: (string) $row->inviter_id, reference: (string) $actionId);
        }, 3);
    }

    public function redeem(#[SensitiveParameter] string $code, Closure $create): User
    {
        $digest = InvitationCode::digest($code);

        return $this->db->transaction(function () use ($digest, $create): User {
            $query = $this->db->table('ext_invitations')->where('code_digest', $digest);
            $row = (clone $query)->lockForUpdate()->first();
            $now = gmdate('Y-m-d H:i:s');
            if ($row === null || self::status($row, $now) !== 'available') {
                Input::bad('data/attributes/extInvitationCode', 'invitation_invalid');
            }
            $user = $create();
            if (!$user instanceof User || !$user->wasRecentlyCreated || !$user->id || $user->getConnection() !== $this->db) {
                throw new ApiError('invitation_registration_unavailable', 503);
            }
            $query->update(['invitee_id' => $user->id, 'redeemed_at' => $now, 'activated_at' => $user->is_email_confirmed ? $now : null, 'code_secret' => null, 'next_run_at' => $now]);

            if ($user->is_email_confirmed && $row->inviter_id !== null) {
                $this->notifyInviter((string) $row->inviter_id, $now);
            }

            return $user;
        });
    }

    public function wake(int $userId): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $this->db->transaction(function () use ($userId, $now) {
            $query = $this->db->table('ext_invitations')->where('invitee_id', $userId)->whereNull('confirmed_at')->whereNull('activated_at');
            $row = (clone $query)->lockForUpdate()->first(['inviter_id']);
            if ($row) {
                $query->update(['activated_at' => $now, 'next_run_at' => $now]);
                if ($row->inviter_id !== null) {
                    $this->notifyInviter((string) $row->inviter_id, $now);
                }
            }
        }, 3);
    }

    private function notifyInviter(string $id, string $now): void
    {
        $this->container->make(\Local\Ext\Tasks\Rechecks::class)->notify(\Local\Ext\Tasks\PostRechecks::SOURCE,
            \Local\Ext\Tasks\PostRechecks::INVITE_CONFIRMED, $id, Input::iso($now), observe: true);
    }

    public function record(string $id, ?int $inviter = null): object
    {
        return $this->db->table('ext_invitations')->where('id', $id)
            ->when($inviter !== null, static fn ($query) => $query->where('inviter_id', $inviter))
            ->first() ?? throw new ApiError('invitation_not_found', 404);
    }

    public function code(string $id, int $inviter): string
    {
        $row = $this->record($id, $inviter);
        if (self::status($row) !== 'available' || $row->code_secret === null) {
            throw new ApiError('invitation_unavailable', 409);
        }

        return $this->codes->reveal($row->code_secret);
    }

    public function orderLinks(int $inviter, array $ids): array
    {
        return $this->db->table('ext_invitations')->where('inviter_id', $inviter)->whereIn('id', $ids)
            ->get(['id', 'order_id'])->mapWithKeys(static fn ($row) => [$row->id => ['invitationOrderId' => (string) $row->order_id]])->all();
    }

    public function ownerDetail(string $id, int $inviter): array
    {
        $row = $this->ownedSummaries($inviter)->where('id', $id)->first()
            ?? throw new ApiError('invitation_not_found', 404);

        return ['id' => (string) $row->id, 'orderId' => (string) $row->order_id,
            'expiresAt' => Input::iso($row->expires_at)] + self::ownerSummary($row, gmdate('Y-m-d H:i:s'));
    }

    public function orderSummaries(int $inviter, array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }
        $now = gmdate('Y-m-d H:i:s');
        $rows = $this->ownedSummaries($inviter)->whereIn('order_id', $orderIds)->get();

        return $rows->mapWithKeys(static fn ($row) => [(string) $row->order_id => self::ownerSummary($row, $now)])->all();
    }

    private function ownedSummaries(int $inviter): Builder
    {
        return $this->db->table('ext_invitations')->where('inviter_id', $inviter)
            ->select(['id', 'order_id', 'inviter_id', 'expires_at', 'revoked_at', 'redeemed_at', 'confirmed_at',
                'reward_currency_id', 'inviter_amount', 'reward_status', 'reward_result', 'reward_transaction_id'])
            ->selectRaw('code_secret IS NOT NULL AS has_code');
    }

    private static function ownerSummary(object $row, string $now): array
    {
        $status = self::status($row, $now);
        $state = match (true) {
            (int) $row->inviter_amount === 0 => 'none',
            in_array($status, ['expired', 'revoked'], true) => 'skipped',
            $row->reward_status === 'paid' && (Input::decode($row->reward_result)['inviter'] ?? '0') === '0' => 'skipped',
            default => $row->reward_status,
        };

        return ['status' => $status, 'canShare' => $status === 'available' && (bool) $row->has_code,
            'redeemedAt' => Input::iso($row->redeemed_at), 'confirmedAt' => Input::iso($row->confirmed_at),
            'reward' => ['state' => $state, 'currencyId' => $row->reward_currency_id === null ? null : (string) $row->reward_currency_id,
                'amount' => (string) $row->inviter_amount,
                'transactionId' => $state === 'paid' && $row->reward_transaction_id !== null
                    ? (string) $row->reward_transaction_id : null]];
    }

    public static function status(object $row, ?string $now = null): string
    {
        return match (true) {
            $row->revoked_at !== null => 'revoked',
            $row->redeemed_at !== null => 'redeemed',
            $row->inviter_id === null => 'revoked',
            $row->expires_at <= ($now ?? gmdate('Y-m-d H:i:s')) => 'expired',
            default => 'available',
        };
    }
}
