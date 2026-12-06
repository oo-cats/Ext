<?php

declare(strict_types=1);

namespace Local\Ext\Lua\Business;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Lua\Failure;
use Local\Ext\Lua\Library;
use Local\Ext\Lua\V2\Bindings;
use Local\Ext\Lua\V2\Json;
use Local\Ext\Lua\V2\PolicyTicket;
use Local\Ext\Lua\Workflow;

final readonly class Decisions
{
    public function __construct(private Workflow $workflow, private ConnectionInterface $db, private Bindings $bindings) {}

    /**
     * The business owner reads evidence and its source revisions from the same snapshot.
     * The proof must cover every underlying write and the owner must reauthorize the business operation.
     */
    public function prepare(
        string $hook, User $actor, string $subject, string $scope, array $data,
        array $evidence, string $expiresAt,
    ): PolicyTicket {
        $expires = Facts::sqlTime($expiresAt);
        if ($evidence === [] || $expires <= Library::time()) {
            throw new Failure('policy_proof_unavailable', 409);
        }
        $binding = $this->workflow->policy($hook, $scope);
        if ($binding === null) {
            return new PolicyTicket($hook, $scope, (string) $actor->id, $subject, $this->digest(null),
                Json::digest([$data, $evidence]), $expires, null);
        }
        if ((int) $binding->contract_version !== 2) {
            throw new Failure('policy_proof_unavailable', 409);
        }
        $policy = $this->digest($binding);
        $decision = $this->workflow->decide($hook, $actor, $subject, $scope, $data);
        if (($decision['binding'] ?? null) !== $binding->key || ($decision['revision'] ?? null) !== (int) $binding->revision
            || ($decision['version'] ?? null) !== (int) $binding->version) {
            throw new Failure('policy_changed', 409);
        }

        $verdict = $decision['verdict'];
        if ($hook === 'shop.policy' && $verdict['state'] === 'met' && !in_array($verdict['option'] ?? null, $data['options'] ?? [], true)) {
            $verdict = ['state' => 'unknown', 'reason' => 'unsupported_product_option'];
        }

        return new PolicyTicket($hook, $scope, (string) $actor->id, $subject, $policy,
            Json::digest([$data, $evidence]), $expires, $verdict);
    }

    /** Run before committing the owner's write, after refreshing and locking the declared source revisions. */
    public function confirm(PolicyTicket $ticket, User $actor, string $subject, callable $lockedEvidence): ?array
    {
        if ($this->db->transactionLevel() === 0) {
            throw new \LogicException('Formal Lua confirmation requires an owning transaction.');
        }
        if (!$this->bindings->gate()->online || $ticket->actorId !== (string) $actor->id || $ticket->subjectId !== $subject
            || $ticket->expiresAt <= Library::time()) {
            throw new Failure('policy_changed', 409);
        }
        $binding = $this->workflow->policy($ticket->hook, $ticket->scope, true);
        if (($binding !== null && (!$binding->active || !(User::query()->find($binding->executor_id)?->isAdmin() ?? false)))
            || !hash_equals($ticket->policyDigest, $this->digest($binding))
            || !hash_equals($ticket->evidenceDigest, Json::digest($lockedEvidence()))
            || $ticket->expiresAt <= Library::time()) {
            throw new Failure('policy_changed', 409);
        }

        return $ticket->verdict;
    }

    private function digest(?object $binding): string
    {
        return Json::digest($binding === null ? null : [$binding->key, (int) $binding->version, (int) $binding->revision, (int) $binding->policy_revision]);
    }

    /** Call within the owning confirmation transaction when authorizing a protected change. */
    public function task(User $actor, string $subjectId, string $task, array $period): ?array
    {
        return $this->workflow->decide('tasks.check', $actor, $subjectId, 'task:'.$task, ['period' => $period]);
    }

    public function achievement(User $actor, string $subjectId, string $achievement, array $period): ?array
    {
        return $this->workflow->decide('achievements.check', $actor, $subjectId, 'achievement:'.$achievement, ['period' => $period]);
    }

    /** @return array<int|string, true> */
    public function scopedShopRules(array $productIds, bool $lock = false): array
    {
        if ($productIds === []) {
            return [];
        }
        if ($lock) {
            $this->bindings->gate();
        }
        $query = $this->db->table('ext_lua_bindings')
            ->where('slot', ':decision')
            ->whereIn('hook', ['shop.policy', 'shop.quote', 'shop.confirm'])
            ->whereIn('scope', array_map(static fn ($id) => 'product:'.$id, $productIds))
            ->where(static fn ($state) => $state->whereNull('control_state')->orWhere('control_state', '<>', 'inherit'));
        $products = [];
        foreach (($lock ? $query->sharedLock() : $query)->pluck('scope') as $scope) {
            $products[substr($scope, strlen('product:'))] = true;
        }

        return $products;
    }

    /** Entitlement data and allowed options are freshly resolved by the owning commerce service. */
    public function shop(User $buyer, string $product, bool $confirm, array $entitlement, array $options): ?array
    {
        $data = [
            'stage' => $confirm ? 'confirm' : 'quote',
            'entitlement' => $entitlement,
            'options' => array_values($options),
        ];
        $result = $this->workflow->decide('shop.policy', $buyer, (string) $buyer->id, 'product:'.$product, $data, $confirm)
            ?? $this->workflow->decide($confirm ? 'shop.confirm' : 'shop.quote', $buyer, (string) $buyer->id, 'product:'.$product, $data, $confirm);
        if (($result['verdict']['state'] ?? null) === 'met' && !in_array($result['verdict']['option'] ?? null, $options, true)) {
            $result['verdict'] = ['state' => 'unknown', 'reason' => 'unsupported_product_option'];
        }

        return $result;
    }
}
