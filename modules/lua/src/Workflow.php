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
    private static ?array $causal = null;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly Registry $registry,
        private readonly Library $library,
        private readonly Engine $engine,
        private readonly LoggerInterface $logger,
        private readonly DecisionRunner $decisionRunner,
    ) {}

    private function context(object $run, User $actor, bool $simulation = false): Context
    {
        return new Context(
            $actor, $run->phase, $run->hook, $run->subject_id, $run->source, $run->scope,
            Library::decode($run->params), Library::decode($run->payload),
            str_replace(' ', 'T', $run->as_of).'Z', $simulation,
        );
    }

    public function policy(string $hook, string $scope, bool $lock = false): ?object
    {
        $scopes = Library::scopes($scope);
        $query = $this->db->table('ext_lua_bindings')->where('slot', ':decision')->where('hook', $hook)->whereIn('scope', $scopes);
        if ($lock) {
            $query->sharedLock();
        }
        $matches = $query->get()->keyBy('scope');
        $binding = null;
        foreach ($scopes as $candidate) {
            if ($matches->has($candidate)) {
                $match = $matches->get($candidate);
                if ($match->control_state === 'inherit') {
                    continue;
                }
                if ($match->control_state === 'default') {
                    return null;
                }
                $binding = $match;
                break;
            }
        }

        return $binding;
    }

    public function decide(string $hook, User $actor, ?string $subjectId, string $scope, array $data, bool $confirm = true): ?array
    {
        try {
            $binding = $this->policy($hook, $scope, $confirm && $this->db->transactionLevel() > 0);
            if ($binding === null) {
                return null;
            }
            if (!$binding->active || !$this->db->table('ext_lua_controls')->where('id', 1)->value('online')
                || !$this->executor((int) $binding->executor_id)) {
                throw new Failure('binding_paused', 503);
            }
            if ((int) $binding->contract_version === 2) {
                return [
                    'verdict' => $this->decisionRunner->evaluate($binding, $actor, $subjectId, $scope, $data),
                    'binding' => $binding->key, 'revision' => (int) $binding->revision, 'version' => (int) $binding->version,
                ];
            }
            if ($this->registry->hookDefinition($hook)['phase'] !== 'decision') {
                throw new Failure('invalid_hook_phase');
            }
            $version = $this->library->version($binding->script, (int) $binding->version);
            $context = new Context(
                $actor, 'decision', $hook, $subjectId, 'binding:'.$binding->key, $scope,
                Library::decode($binding->params), $data, gmdate('Y-m-d\TH:i:s\Z'), !$confirm,
            );
            $evaluated = $this->engine->run($version->source, Library::decode($version->apis), $context);

            return ['verdict' => $evaluated['result'], 'binding' => $binding->key, 'revision' => (int) $binding->revision, 'version' => (int) $binding->version];
        } catch (Failure $failure) {
            return ['verdict' => ['state' => 'unknown', 'reason' => $failure->reason]];
        } catch (\Throwable $exception) {
            if ($confirm && $exception instanceof \PDOException && $this->db->transactionLevel() > 0) {
                throw $exception;
            }
            $this->report($hook, $exception);

            return ['verdict' => ['state' => 'unknown', 'reason' => 'evaluation_failed']];
        }
    }

    public function emit(string $hook, User $actor, ?string $subjectId, string $scope, array $data, ?array $parent = null, ?string $bindingKey = null): void
    {
        if ($this->registry->hookDefinition($hook)['phase'] !== 'event') {
            throw new \LogicException('Lua event has a different phase: '.$hook);
        }
        $depth = (self::$causal['depth'] ?? -1) + 1;
        if ($depth >= 8) {
            return;
        }
        $cause = self::$causal['cause'] ?? bin2hex(random_bytes(16));
        if ($this->db->transactionLevel() > 0) {
            Events::record($this->db, $hook, isset($data['contribution_id']) ? 'contribution:'.$data['contribution_id'] : bin2hex(random_bytes(16)),
                (string) $actor->id, $subjectId, $scope, $data, $parent, $bindingKey);
        }
        $bindings = $this->db->table('ext_lua_bindings')->where('contract_version', 1)->where('hook', $hook)
            ->whereIn('scope', Library::scopes($scope))->where('active', true)->orderBy('key')->get();
        foreach ($bindings as $binding) {
            if ($this->db->table('ext_lua_runs')->where('cause', $cause)->where('binding', $binding->key)->exists()) {
                continue;
            }
            $this->enqueue($binding, 'event', $scope, $subjectId, [...$data, 'event_actor_id' => (string) $actor->id],
                hash('sha256', Runner::encode([$cause, $binding->key])), $cause, $depth);
        }
    }

    private function enqueue(object $binding, string $phase, string $scope, ?string $subjectId, array $data, string $trigger, string $cause, int $depth): void
    {
        $now = Library::time();
        $this->db->table('ext_lua_runs')->insertOrIgnore([
            'hook' => $binding->hook, 'phase' => $phase, 'scope' => $scope, 'script' => $binding->script,
            'version' => $binding->version, 'binding' => $binding->key, 'binding_revision' => $binding->revision,
            'actor_id' => $binding->executor_id, 'subject_id' => $subjectId, 'source' => 'binding:'.$binding->key,
            'params' => $binding->params, 'payload' => Runner::encode($data), 'trigger_key' => $trigger,
            'cause' => $cause, 'depth' => $depth, 'state' => 'queued', 'as_of' => $now, 'available_at' => $now,
        ]);
    }

    public function preview(User $actor, array $input): array
    {
        $hook = $input['hook'] ?? 'admin.users';
        $subject = $input['subject_id'] ?? null;
        $params = $input['params'] ?? [];
        $scope = Library::scope($input['scope'] ?? '*');
        Schema::check($params, ['type' => 'object']);
        if (!is_string($hook) || strlen(Runner::encode($params)) > 16384
            || ($subject !== null && ((!is_string($subject) && !is_int($subject)) || !preg_match('/^[1-9][0-9]{0,18}$/D', (string) $subject)))) {
            throw new Failure('invalid_preview');
        }
        $definition = $this->registry->hookDefinition($hook);
        $published = null;
        if (isset($input['script'])) {
            $key = Library::key($input['script']);
            if (!is_int($input['version'] ?? null)) {
                throw new Failure('version_not_found', 404);
            }
            $published = $this->library->version($key, $input['version']);
            Schema::check($params, Library::decode($published->parameters));
            [$source, $apis] = [$published->source, Library::decode($published->apis)];
        } else {
            [$source, $apis] = $this->library->code($input);
        }

        $now = Library::time();
        $row = [
            'hook' => $hook, 'phase' => $definition['phase'], 'scope' => $scope,
            'script' => $published?->script, 'version' => $published?->version,
            'actor_id' => $actor->id, 'subject_id' => $subject === null ? null : (string) $subject,
            'source' => 'manual:'.$actor->id, 'params' => Runner::encode($params), 'payload' => '{}',
            'cause' => bin2hex(random_bytes(16)), 'as_of' => $now, 'available_at' => $now, 'state' => 'failed',
        ];
        try {
            $evaluated = $this->engine->run($source, $apis, $this->context((object) $row, $actor, true));
        } catch (Failure $failure) {
            $evaluated = null;
            $row['error'] = $failure->reason;
        } catch (\Throwable $exception) {
            $this->report($hook, $exception);
            $evaluated = null;
            $row['error'] = 'evaluation_failed';
        }

        $id = $this->db->transaction(function () use ($row, $evaluated): int {
            $id = (int) $this->db->table('ext_lua_runs')->insertGetId($row);
            if ($evaluated !== null) {
                $this->savePlan($id, $evaluated, true);
            }

            return $id;
        });

        return $this->run($id)['run'];
    }

    public function run(int $id, int $after = 0): array
    {
        $row = $this->find($id);
        $items = $this->db->table('ext_lua_run_items')->where('run_id', $id)->where('id', '>', $after)->orderBy('id')->limit(101)
            ->get()->map(static fn (object $item) => [...(array) $item,
                'data' => Library::decode($item->data), 'receipt' => Library::decode($item->receipt),
            ])->all();

        return ['run' => $this->dto($row), 'items' => array_slice($items, 0, 100), 'next' => count($items) > 100 ? (int) $items[99]['id'] : null];
    }

    public function runs(): array
    {
        return $this->db->table('ext_lua_runs')->where('contract_version', 1)->orderByDesc('id')->limit(50)->get()
            ->map(fn (object $row) => $this->dto($row, false))->all();
    }

    private function dto(object $row, bool $detail = true): array
    {
        return [
            'id' => (int) $row->id, 'hook' => $row->hook, 'script' => $row->script, 'version' => $row->version,
            'binding' => $row->binding, 'scope' => $row->scope, 'subject_id' => $row->subject_id,
            'state' => $row->state, 'error' => $row->error, 'count' => (int) $row->count,
            'digest' => $row->digest, 'expires_at' => $row->expires_at, 'as_of' => $row->as_of,
            ...($detail ? ['result' => Library::decode($row->result), 'trace' => Library::decode($row->trace)] : []),
        ];
    }

    public function confirm(User $actor, int $id, mixed $digest): array
    {
        return $this->db->transaction(function () use ($actor, $id, $digest): array {
            $row = $this->find($id, true);
            if ((int) $row->actor_id !== (int) $actor->id || !is_string($digest) || $row->digest === null
                || !hash_equals($row->digest, $digest)) {
                throw new Failure('plan_changed', 409);
            }
            if ($row->state === 'previewed') {
                if ($row->expires_at <= Library::time()) {
                    throw new Failure('plan_expired', 409);
                }
                $this->update($id, ['state' => 'queued', 'available_at' => Library::time()]);
                $row->state = 'queued';
            } elseif (!in_array($row->state, ['queued', 'running', 'completed', 'partial'], true)) {
                throw new Failure('plan_unavailable', 409);
            }

            return $this->dto($row);
        });
    }

    public function cancel(int $id): array
    {
        return $this->db->transaction(function () use ($id): array {
            $row = $this->find($id, true);
            if (in_array($row->state, ['previewed', 'queued', 'running'], true)) {
                $this->update($id, ['state' => 'cancelled', 'lease_token' => null, 'lease_until' => null]);
                $row->state = 'cancelled';
            }

            return $this->dto($row);
        });
    }

    private function savePlan(int $id, array $evaluation, bool $manual): void
    {
        $actions = $evaluation['actions'];
        foreach (array_chunk($actions, 50) as $chunk) {
            $this->db->table('ext_lua_run_items')->insert(array_map(static fn (array $action) => [
                'run_id' => $id, 'key' => $action['key'], 'api' => $action['api'],
                'api_version' => $action['api_version'],
                'data' => Runner::encode($action['data']), 'state' => 'pending',
            ], $chunk));
        }
        $this->update($id, [
            'state' => $actions === [] ? 'succeeded' : ($manual ? 'previewed' : 'running'),
            'prepared' => true, 'error' => null, 'result' => Runner::encode($evaluation['result']), 'trace' => Runner::encode($evaluation['trace']),
            'count' => count($actions), 'digest' => $manual && $actions !== [] ? hash('sha256', Runner::encode([$id, $actions])) : null,
            'expires_at' => $manual && $actions !== [] ? Library::time(900) : null,
        ]);
    }

    private function find(int $id, bool $lock = false): object
    {
        $query = $this->db->table('ext_lua_runs')->where('contract_version', 1)->where('id', $id);

        return ($lock ? $query->lockForUpdate() : $query)->first() ?? throw new Failure('run_not_found', 404);
    }

    private function update(int $id, array $patch): void
    {
        $this->db->table('ext_lua_runs')->where('id', $id)->update($patch);
    }

    private function executor(int $id): ?User
    {
        $user = User::find($id);

        return $user !== null && $user->isAdmin() ? $user : null;
    }

    private function binding(object $run): ?object
    {
        if ($run->binding === null) {
            return null;
        }

        return $this->db->table('ext_lua_bindings')->where('key', $run->binding)->sharedLock()->first();
    }

    private function authorize(object $run): User
    {
        $binding = $this->binding($run);
        if ($run->binding !== null && ($binding === null || (int) $binding->revision !== (int) $run->binding_revision)) {
            throw new Failure('binding_changed', 409);
        }
        if ($binding !== null && !$binding->active) {
            throw new Failure('binding_paused', 409);
        }

        return $this->executor((int) $run->actor_id) ?? throw new Failure('executor_forbidden', 403);
    }

    public function work(int $limit): int
    {
        $this->schedule();
        $count = 0;
        while ($count < $limit && ($run = $this->claim()) !== null) {
            $this->process($run);
            $count++;
        }

        return $count;
    }

    private function schedule(): void
    {
        $this->db->transaction(function (): void {
            $now = Library::time();
            $rows = $this->db->table('ext_lua_bindings')->where('contract_version', 1)->where('active', true)->whereNotNull('next_at')
                ->where('next_at', '<=', $now)->orderBy('next_at')->limit(20)->lockForUpdate()->get();
            foreach ($rows as $binding) {
                $key = hash('sha256', Runner::encode([$binding->key, $binding->revision, $binding->next_at]));
                $this->enqueue($binding, 'preview', $binding->scope, null, ['scheduled_at' => $binding->next_at], $key, substr($key, 0, 32), 0);
                $period = (int) $binding->interval_minutes * 60;
                $delay = $period - (max(0, time() - strtotime($binding->next_at.' UTC')) % $period);
                $this->db->table('ext_lua_bindings')->where('key', $binding->key)->update(['next_at' => Library::time($delay)]);
            }
        });
    }

    private function claim(): ?object
    {
        return $this->db->transaction(function (): ?object {
            $now = Library::time();
            $run = $this->db->table('ext_lua_runs')->where('contract_version', 1)->where(function ($q) use ($now): void {
                $q->where(static fn ($q) => $q->where('state', 'queued')->where('available_at', '<=', $now))
                    ->orWhere(static fn ($q) => $q->where('state', 'running')->where('lease_until', '<=', $now));
            })->orderBy('id')->lockForUpdate()->first();
            if ($run !== null) {
                $run->lease_token = bin2hex(random_bytes(16));
                $this->update((int) $run->id, ['state' => 'running', 'lease_token' => $run->lease_token, 'lease_until' => Library::time(60)]);
            }

            return $run;
        });
    }

    private function owns(object $run, object $claim): bool
    {
        return $run->state === 'running' && $run->lease_token === $claim->lease_token;
    }

    private function process(object $claim): void
    {
        $id = (int) $claim->id;
        try {
            if (!$claim->prepared) {
                $actor = $this->authorize($claim);
                $version = $this->library->version($claim->script, (int) $claim->version);
                $evaluation = $this->engine->run($version->source, Library::decode($version->apis), $this->context($claim, $actor));
                $this->db->transaction(function () use ($id, $claim, $evaluation): void {
                    $row = $this->find($id, true);
                    if ($this->owns($row, $claim)) {
                        $this->authorize($row);
                        $this->savePlan($id, $evaluation, false);
                    }
                });
            }
            for ($step = 0; $step < 20 && $this->applyNext($claim); $step++) {
                // Bound the work claimed in one turn.
            }
            $this->finish($claim, ['state' => 'queued', 'available_at' => Library::time()]);
        } catch (Failure $failure) {
            $state = in_array($failure->reason, ['executor_forbidden', 'binding_changed', 'api_version_changed'], true) ? 'stale' : 'failed';
            $retry = in_array($failure->status, [429, 503], true) && (int) $claim->attempts < 2;
            $this->finish($claim, [
                'state' => $retry ? 'queued' : $state, 'error' => $failure->reason,
                'attempts' => (int) $claim->attempts + 1, 'available_at' => Library::time(60),
            ]);
        } catch (\Throwable $exception) {
            $this->report($claim->hook, $exception);
            $this->finish($claim, ['state' => 'failed', 'error' => 'execution_failed']);
        }
    }

    private function finish(object $claim, array $patch): void
    {
        $this->db->table('ext_lua_runs')->where('id', $claim->id)->where('lease_token', $claim->lease_token)
            ->where('state', 'running')->update([...$patch, 'lease_token' => null, 'lease_until' => null]);
    }

    private function applyNext(object $claim): bool
    {
        $item = null;
        try {
            return $this->db->transaction(function () use ($claim, &$item): bool {
                $run = $this->find((int) $claim->id, true);
                if (!$this->owns($run, $claim)) {
                    return false;
                }
                $actor = $this->authorize($run);
                $items = $this->db->table('ext_lua_run_items')->where('run_id', $run->id);
                $item = (clone $items)->where('state', 'pending')->orderBy('id')->lockForUpdate()->first();
                if ($item === null) {
                    $partial = (clone $items)->whereIn('state', ['stale', 'failed'])->exists();
                    $this->update((int) $run->id, ['state' => $partial ? 'partial' : 'completed', 'error' => null, 'lease_until' => null, 'lease_token' => null]);

                    return false;
                }
                $prior = self::$causal;
                self::$causal = ['cause' => $run->cause, 'depth' => (int) $run->depth];
                try {
                    $receipt = $this->registry->apply(
                        $item->api, (int) $item->api_version, Library::decode($item->data), $this->context($run, $actor), $run->id.':'.$item->key,
                    );
                } finally {
                    self::$causal = $prior;
                }
                $this->db->table('ext_lua_run_items')->where('id', $item->id)->update([
                    'state' => ($receipt['state'] ?? null) === 'stale' ? 'stale' : 'completed', 'receipt' => Runner::encode($receipt),
                ]);
                $this->update((int) $run->id, ['lease_until' => Library::time(60)]);

                return true;
            });
        } catch (Failure $failure) {
            if ($item === null || $failure->status >= 500) {
                throw $failure;
            }
            $this->db->transaction(function () use ($claim, $item, $failure): void {
                if ($this->owns($this->find((int) $claim->id, true), $claim)) {
                    $this->db->table('ext_lua_run_items')->where('id', $item->id)
                        ->update(['state' => $failure->reason === 'api_version_changed' ? 'stale' : 'failed', 'error' => $failure->reason]);
                }
            });

            return true;
        }
    }

    private function report(string $hook, \Throwable $error): void
    {
        $this->logger->error('Ext Lua operation failed', ['hook' => $hook, 'error_type' => $error::class]);
    }
}
