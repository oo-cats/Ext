<?php

declare(strict_types=1);

namespace Local\Ext\Lua;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Lua\V2\Events;
use Local\Ext\Lua\V2\DecisionRunner;
use Psr\Log\LoggerInterface;

final class Workflow
{
    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly Registry $registry,
        private readonly LoggerInterface $logger,
        private readonly DecisionRunner $decisionRunner,
    ) {}

    public function policy(string $hook, string $scope, bool $lock = false): ?object
    {
        $scopes = Library::scopes($scope);
        $query = $this->db->table('ext_lua_bindings')->where('contract_version', 2)
            ->where('slot', ':decision')->where('hook', $hook)->whereIn('scope', $scopes);
        if ($lock) {
            $query->sharedLock();
        }
        $matches = $query->get()->keyBy('scope');
        foreach ($scopes as $candidate) {
            $binding = $matches->get($candidate);
            if ($binding && $binding->control_state !== 'inherit') {
                return $binding->control_state === 'default' ? null : $binding;
            }
        }

        return null;
    }

    public function decide(string $hook, User $actor, ?string $subjectId, string $scope, array $data, bool $confirm = true): ?array
    {
        try {
            $binding = $this->policy($hook, $scope, $confirm && $this->db->transactionLevel() > 0);
            if ($binding === null) {
                return null;
            }
            if (!$binding->active || !$this->db->table('ext_lua_controls')->where('id', 1)->value('online')
                || !User::find($binding->executor_id)?->isAdmin()) {
                throw new Failure('binding_paused', 503);
            }
            return [
                'verdict' => $this->decisionRunner->evaluate($binding, $actor, $subjectId, $scope, $data),
                'binding' => $binding->key, 'revision' => (int) $binding->revision, 'version' => (int) $binding->version,
            ];
        } catch (Failure $failure) {
            return ['verdict' => ['state' => 'unknown', 'reason' => $failure->reason]];
        } catch (\Throwable $exception) {
            if ($confirm && $exception instanceof \PDOException && $this->db->transactionLevel() > 0) {
                throw $exception;
            }
            $this->logger->error('Ext Lua decision failed', ['hook' => $hook, 'error_type' => $exception::class]);

            return ['verdict' => ['state' => 'unknown', 'reason' => 'evaluation_failed']];
        }
    }

    public function emit(string $hook, User $actor, ?string $subjectId, string $scope, array $data, ?array $parent = null, ?string $bindingKey = null): void
    {
        if ($this->registry->workflowHookDefinition($hook, 1)['kind'] !== 'event') {
            throw new \LogicException('Invalid Lua event: '.$hook);
        }
        $identity = isset($data['contribution_id']) ? 'contribution:'.$data['contribution_id'] : bin2hex(random_bytes(16));
        Events::record($this->db, $hook, $identity, (string) $actor->id, $subjectId, $scope, $data, $parent, $bindingKey);
    }
}
