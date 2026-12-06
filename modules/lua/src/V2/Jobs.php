<?php

declare(strict_types=1);

namespace Local\Ext\Lua\V2;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Lua\Failure;
use Local\Ext\Lua\Library;
use Local\Ext\Lua\Registry;
use Local\Ext\Lua\Runner;
use Local\Ext\Lua\Schema;
use Psr\Log\LoggerInterface;

final readonly class Jobs
{
    public function __construct(
        private ConnectionInterface $db,
        private Bindings $bindings,
        private Library $library,
        private Registry $registry,
        private Runner $runner,
        private LoggerInterface $logger,
        private \Local\Ext\Canvas\Board $canvas,
    ) {}

    public function start(User $actor, array $input): array
    {
        $request = $input['request_id'] ?? null;
        $selection = isset($input['selection']) ? Bindings::ids($input['selection'], 500) : null;
        if (!is_string($request) || !preg_match('/\A[a-zA-Z0-9_-]{8,100}\z/', $request)) {
            throw new Failure('invalid_request_id');
        }
        $trigger = Json::digest(['manual', (string) $actor->id, $request]);
        if (isset($input['draft_key'])) {
            return $this->inspectDraft($actor, $input, $selection, $trigger);
        }
        $key = Library::key($input['binding_key'] ?? null);

        return $this->db->transaction(function () use ($actor, $input, $key, $selection, $trigger): array {
            $gate = $this->bindings->gate();
            $binding = $this->bindings->find($key);
            $mode = $input['mode'] ?? $binding->run_mode;
            $signature = Json::digest([$key, $mode, $selection]);
            $old = $this->runs()->where('trigger_key', $trigger)->first();
            if ($old !== null) {
                if ((Json::decode($old->run_snapshot)->request ?? null) !== $signature) {
                    throw new Failure('request_conflict', 409);
                }

                return $this->dto($old);
            }
            if (!$gate->background || $binding->control_state !== 'enabled') {
                throw new Failure('binding_paused', 409);
            }
            if ($mode !== $binding->run_mode || $this->registry->workflowHookDefinition($binding->hook, (int) $binding->hook_version)['kind'] !== 'action') {
                throw new Failure('invalid_trigger_mode');
            }
            $this->enqueue($binding, (string) $actor->id, $trigger, ['user_ids' => $selection], $signature);

            return $this->dto($this->runs()->where('trigger_key', $trigger)->first());
        }, 3);
    }

    private function inspectDraft(User $actor, array $input, ?array $selection, string $trigger): array
    {
        $key = Library::key($input['draft_key']);
        $revision = $input['revision'] ?? null;
        $draftId = $input['draft_id'] ?? null;
        $grant = $input['grant'] ?? [];
        $params = $input['params'] ?? [];
        if (($input['mode'] ?? 'inspect') !== 'inspect' || !is_int($revision) || !is_array($grant) || !is_array($params)
            || strlen(Runner::encode([$grant, $params])) > 16384) {
            throw new Failure('invalid_inspection');
        }
        if (!is_string($draftId) || strlen($draftId) !== 32) {
            throw new Failure('draft_changed', 409);
        }
        $grant['max_pages'] = 20;
        $grant['max_commands'] = 0;
        $grant = Bindings::validateGrant($grant);
        $signature = Json::digest([$key, $draftId, $revision, $grant, $params, $selection]);

        return $this->db->transaction(function () use ($actor, $key, $revision, $draftId, $params, $grant, $signature, $trigger, $selection): array {
            $gate = $this->bindings->gate();
            $old = $this->runs()->where('trigger_key', $trigger)->first();
            if ($old !== null) {
                if ((Json::decode($old->run_snapshot)->request ?? null) !== $signature) {
                    throw new Failure('request_conflict', 409);
                }

                return $this->dto($old);
            }
            if (!$gate->background) {
                throw new Failure('binding_paused', 409);
            }
            $draft = $this->library->inspectableDraft($key, $revision, $draftId);
            if ($draft['kind'] !== 'script') {
                throw new Failure('script_version_required');
            }
            Schema::check($params, $draft['parameter_schema']);
            $apis = array_filter($draft['apis'], fn (int $version, string $name): bool =>
                in_array('inspect', $this->registry->workflowMethod($name, $version)[0]['modes'], true), ARRAY_FILTER_USE_BOTH);
            $now = Library::time();
            $this->db->table('ext_lua_runs')->insertOrIgnore([
                'contract_version' => 2, 'hook' => 'admin.action', 'phase' => 'preview', 'scope' => '*',
                'script' => $key, 'actor_id' => $actor->id, 'source' => 'draft:'.$key, 'params' => Runner::encode((object) $params),
                'payload' => Runner::encode(['user_ids' => $selection]), 'trigger_key' => $trigger, 'as_of' => $now, 'available_at' => $now,
                'mode' => 'inspect', 'stage' => 'generate', 'state' => 'queued',
                'run_snapshot' => Runner::encode([
                    'request' => $signature, 'source' => $this->library->source((object) [
                        'source' => $draft['source'], 'imports' => Runner::encode($draft['imports']),
                    ]), 'apis' => $apis, 'grant' => $grant,
                    'cursor_secret' => bin2hex(random_bytes(32)), 'hook_version' => 1,
                ]),
            ]);

            // A concurrent insert can commit after this transaction's initial read.
            $run = $this->runs()->where('trigger_key', $trigger)->sharedLock()->first();
            if ($run === null || (Json::decode($run->run_snapshot)->request ?? null) !== $signature) {
                throw new Failure('request_conflict', 409);
            }

            return $this->dto($run);
        }, 3);
    }

    public function enqueue(object $binding, string $actorId, string $trigger, array $payload, ?string $request = null): void
    {
        $now = Library::time();
        $this->db->table('ext_lua_runs')->insertOrIgnore([
            'contract_version' => 2, 'hook' => $binding->hook, 'phase' => 'preview', 'scope' => $binding->scope,
            'script' => $binding->script, 'version' => $binding->version, 'binding' => $binding->key,
            'binding_revision' => $binding->policy_revision, 'actor_id' => $actorId,
            'source' => 'binding:'.$binding->key, 'params' => $binding->params, 'payload' => Runner::encode((object) $payload),
            'trigger_key' => $trigger, 'as_of' => $now, 'available_at' => $now,
            'mode' => $binding->run_mode, 'stage' => $binding->run_mode === 'live' ? 'execute' : 'generate',
            'subject_id' => $payload['event']['subject_id'] ?? null,
            'state' => 'queued', 'run_snapshot' => Runner::encode([
                'request' => $request, 'cursor_secret' => bin2hex(random_bytes(32)), 'hook_version' => (int) $binding->hook_version,
            ]),
        ]);
    }

    public function list(int $after): array
    {
        $query = $this->runs()->orderByDesc('id');
        if ($after > 0) {
            $query->where('id', '<', $after);
        }

        return $query->limit(50)->get()->map($this->dto(...))->all();
    }

    public function detail(int $id, int $after, ?string $kind = null): array
    {
        $run = $this->find($id);
        $query = $this->steps($id)->where('id', '>', $after)->where('kind', '!=', 'read')->orderBy('id');
        if ($kind !== null) {
            $query->where('kind', $kind);
        }
        $items = $query->limit(51)->get()->map(static fn ($step) => [
            'id' => (string) $step->id, 'method' => $step->method, 'kind' => $step->kind,
            'input' => Json::decode($step->input), 'result' => Json::decode($step->receipt ?? $step->result),
            'plan' => Json::decode($step->plan), 'committed' => $step->receipt !== null,
        ])->all();

        $commands = $this->steps($id)->where('kind', 'command');
        $committed = (clone $commands)->whereNotNull('receipt')->count();
        $remaining = (clone $commands)->whereNull('receipt');
        $summary = ['committed' => $committed, 'pending' => $remaining->count(),
            'conflict_step' => $run->error === 'plan_conflict' ? (string) $remaining->orderBy('id')->value('id') : null];
        return ['run' => [...$this->dto($run), ...$summary], 'items' => array_slice($items, 0, 50), 'next' => count($items) === 51 ? $items[49]['id'] : null];
    }

    public function confirm(User $actor, int $id, mixed $digest): array
    {
        return $this->db->transaction(function () use ($actor, $id, $digest): array {
            $gate = $this->bindings->gate();
            $run = $this->find($id, true);
            if ((string) $run->actor_id !== (string) $actor->id || !is_string($digest)
                || $run->digest === null || !hash_equals($run->digest, $digest)) {
                throw new Failure('plan_changed', 409);
            }
            if ($run->state === 'awaiting_confirmation') {
                $this->authorize($gate, $run);
                $this->fresh($run);
                $patch = ['state' => 'queued', 'stage' => 'apply_review', 'available_at' => Library::time()];
                $this->runs()->where('id', $id)->update($patch);

                return $this->dto((object) [...(array) $run, ...$patch]);
            }
            if ($run->stage !== 'apply_review') {
                throw new Failure('plan_unavailable', 409);
            }

            return $this->dto($run);
        }, 3);
    }

    public function cancel(int $id): array
    {
        return $this->db->transaction(function () use ($id): array {
            $run = $this->find($id, true);
            if (in_array($run->state, ['queued', 'running', 'held', 'awaiting_confirmation'], true)) {
                $this->runs()->where('id', $id)->update(['state' => 'cancelled', 'lease_token' => null, 'lease_until' => null]);
                $run->state = 'cancelled';
            }

            return $this->dto($run);
        }, 3);
    }

    public function work(int $limit): int
    {
        $this->db->transaction(function (): void {
            if ($this->bindings->gate()->background) {
                $eligible = $this->db->table('ext_lua_bindings')->whereIn('control_state', ['enabled', 'default', 'inherit'])->select('key');
                $this->runs()->where('state', 'held')->where(static fn ($q) => $q->whereIn('binding', $eligible)->orWhereNull('binding'))
                    ->update(['state' => 'queued', 'available_at' => Library::time()]);
            }
        }, 3);
        $turns = 0;
        while ($turns < $limit && ($claim = $this->claim()) !== null) {
            ++$turns;
            try {
                $claim->stage === 'apply_review' ? $this->apply($claim) : $this->page($claim);
            } catch (Failure $error) {
                if ($error->reason === 'lease_lost') {
                    continue;
                }
                $state = match ($error->reason) {
                    'binding_paused' => 'held',
                    'binding_changed', 'executor_forbidden', 'api_version_unavailable', 'replay_diverged',
                    'plan_expired', 'plan_conflict', 'scope_denied' => 'stale',
                    default => $this->steps((int) $claim->id)->whereNotNull('receipt')->exists() ? 'partial' : 'failed',
                };
                $this->finishClaim($claim, ['state' => $state, 'error' => $error->reason]);
            } catch (\Throwable $error) {
                $driverCode = $error instanceof \PDOException ? (int) ($error->errorInfo[1] ?? 0) : 0;
                $attempt = (int) $claim->attempts;
                if (in_array($driverCode, [1205, 1213, 5], true) && $attempt < 3) {
                    $this->finishClaim($claim, [
                        'state' => 'queued', 'error' => 'transaction_retry', 'attempts' => $attempt + 1,
                        'available_at' => Library::time([2, 10, 30][$attempt]),
                    ]);
                } else {
                    $this->logger->warning('Ext Lua workflow failed', ['run_id' => $claim->id, 'class' => $error::class]);
                    $state = $this->steps((int) $claim->id)->whereNotNull('receipt')->exists() ? 'partial' : 'failed';
                    $this->finishClaim($claim, ['state' => $state, 'error' => 'execution_failed']);
                }
            }
        }

        return $turns;
    }

    private function claim(): ?object
    {
        return $this->db->transaction(function (): ?object {
            $now = Library::time();
            $claim = function (string $state, string $clock) use ($now): ?object {
                $query = $this->runs()->where('state', $state)->where($clock, '<=', $now)->orderBy($clock)->orderBy('id');

                return ($this->db->getDriverName() === 'mysql' ? $query->lock('for update skip locked') : $query->lockForUpdate())->first();
            };
            $row = $claim('running', 'lease_until') ?? $claim('queued', 'available_at');
            if ($row === null) {
                return null;
            }
            $patch = ['state' => 'running', 'lease_token' => bin2hex(random_bytes(16)), 'lease_until' => Library::time(60)];
            $this->runs()->where('id', $row->id)->update($patch);

            return (object) [...(array) $row, ...$patch];
        }, 3);
    }

    private function page(object $claim): void
    {
        $context = $this->locked($claim, static fn (Invocation $invocation) => $invocation);
        $snapshot = Library::decode($claim->run_snapshot);
        $published = $claim->binding === null ? null : $this->library->version($claim->script, (int) $claim->version, 2);
        $apis = $published === null ? $snapshot['apis'] : Library::decode($published->apis);
        $data = $context->data;
        if (array_key_exists('user_ids', $data)) {
            $data['user_ids'] = $context->people();
        }
        $schema = $this->registry->workflowHookDefinition($claim->hook, $snapshot['hook_version'])['input'];
        Schema::check((object) $data, $schema, 0, true);
        $calls = 0;
        $result = $this->runner->execute([
            'source' => $published === null ? $snapshot['source'] : $this->library->source($published),
            'apis' => array_keys($apis), 'instructions' => 1000000,
            'memory_bytes' => 8 * 1024 * 1024,
            'context' => [
                'hook' => $claim->hook, 'hook_version' => $snapshot['hook_version'], 'mode' => $claim->mode, 'scope' => $claim->scope,
                'run_id' => (string) $claim->id, 'page_no' => (int) $claim->page_no,
                'page_state' => Json::decode($claim->page_state) ?? (object) [],
                'subject_id' => $data['event']['subject_id'] ?? $claim->subject_id, 'params' => Json::decode($claim->params),
                'data' => (object) $data, 'as_of' => str_replace(' ', 'T', $claim->as_of).'Z',
            ],
        ], function (string $name, array $arguments, int $deadline) use ($claim, $apis, &$calls) {
            if (++$calls > 120 || !isset($apis[$name]) || count($arguments) !== 1) {
                throw new Failure('invalid_workflow_call', 403);
            }

            return $this->step($claim, $calls, $name, $apis[$name], $arguments[0], $deadline);
        }, 4, true);
        if (!$result instanceof \stdClass || !in_array($result->status ?? null, ['continue', 'done'], true)
            || ($result->status === 'continue' && (!($result->page_state ?? null) instanceof \stdClass
                || strlen(Runner::encode($result->page_state)) > 65536))) {
            throw new Failure('invalid_page_result');
        }

        $this->locked($claim, function () use ($claim, $result, $context, $calls): void {
            $id = (int) $claim->id;
            if ($this->steps($id)->where('page_no', $claim->page_no)->where('ordinal', '>', $calls)->exists()) {
                throw new Failure('replay_diverged', 409);
            }
            if ($result->status === 'continue') {
                if ((int) $claim->page_no >= $context->grant['max_pages']) {
                    throw new Failure('page_limit');
                }
                $patch = [
                    'state' => 'queued', 'page_no' => (int) $claim->page_no + 1,
                    'page_state' => Runner::encode($result->page_state), 'available_at' => Library::time(),
                ];
            } else {
                $patch = ['state' => 'succeeded', 'result' => Runner::encode($result->result ?? null)];
                if ($claim->mode === 'review' && $this->steps($id)->where('kind', 'command')->exists()) {
                    $expires = Library::time(900);
                    $patch += ['expires_at' => $expires];
                    $patch['state'] = 'awaiting_confirmation';
                    $patch['digest'] = $this->planDigest($claim, $expires);
                }
            }
            $this->finishClaim($claim, [...$patch, 'attempts' => 0, 'error' => null]);
        });
    }

    private function step(object $claim, int $ordinal, string $name, int $version, mixed $input, int $deadline): mixed
    {
        [$definition, $handler, $predict, $recheck] = $this->registry->workflowMethod($name, $version);
        Schema::check($input, $definition['input'], 0, true);
        if (!in_array($claim->mode, $definition['modes'], true)) {
            throw new Failure('api_stage_denied', 403);
        }
        $digest = Json::digest([$name, $version, $input]);
        $kind = $definition['kind'];

        return $this->locked($claim, function (Invocation $context) use ($claim, $ordinal, $name, $version, $definition, $handler, $predict, $recheck, $input, $digest, $kind, $deadline) {
            $id = (int) $claim->id;
            $old = $this->steps($id)->where(['page_no' => $claim->page_no, 'ordinal' => $ordinal])->first();
            if ($old !== null) {
                if ($old->digest !== $digest) {
                    throw new Failure('replay_diverged', 409);
                }

                $result = Json::decode($old->result);
                if ($recheck !== null) {
                    $recheck((array) $input, $context, $result);
                }

                return $result;
            }
            $args = (array) $input;
            $stepKey = null;
            if ($kind === 'command' || $kind === 'report') {
                $key = $kind === 'report' ? ($args['row_key'] ?? null) : ($args['step_key'] ?? null);
                if (!is_string($key) || $key === '' || strlen($key) > 120) {
                    throw new Failure('invalid_step_key');
                }
                $stepKey = Json::digest([$kind, $key]);
                if ($this->steps($id)->where('step_key', $stepKey)->exists()) {
                    throw new Failure('duplicate_step_key', 409);
                }
                if ($kind === 'command' && (int) $context->run->count >= $context->grant['max_commands']) {
                    throw new Failure('command_limit');
                }
            }
            $plan = null;
            $receipt = null;
            $commandKey = Json::digest([$id, $stepKey]);
            if ($kind === 'command' && $claim->mode === 'review') {
                [$output, $plan] = $predict($args, $context, $commandKey);
                $output = [...$output, 'simulation' => true];
            } else {
                $output = $handler($args, $context, $commandKey);
                if ($kind === 'command') {
                    $receipt = Runner::encode($output);
                }
            }
            Schema::check($output, $definition['output']);
            $encoded = Runner::encode($output);
            $planJson = $plan === null ? null : Runner::encode($plan);
            if (strlen($encoded) > 200 * 1024 || ($planJson !== null && strlen($planJson) > 65536)) {
                throw new Failure('runtime_payload_too_large');
            }
            if (hrtime(true) >= $deadline || $claim->lease_until <= Library::time()) {
                throw new Failure('runtime_timeout', 503);
            }
            $this->db->table('ext_lua_run_steps')->insert([
                'run_id' => $id, 'page_no' => $claim->page_no, 'ordinal' => $ordinal, 'step_key' => $stepKey,
                'method' => $name, 'api_version' => $version, 'kind' => $kind, 'digest' => $digest,
                'input' => Runner::encode($input), 'result' => $encoded, 'plan' => $planJson,
                'receipt' => $receipt,
            ]);
            if ($kind === 'command') {
                $this->runs()->where('id', $id)->increment('count');
            }

            return $output;
        });
    }

    private function apply(object $claim): void
    {
        $this->locked($claim, function (Invocation $context) use ($claim): void {
            $step = $this->steps((int) $claim->id)->where('kind', 'command')->whereNull('receipt')->orderBy('id')->first();
            if ($step === null) {
                $this->finishClaim($claim, ['state' => 'succeeded', 'error' => null]);

                return;
            }
            $this->fresh($claim);
            [$definition, $handler] = $this->registry->workflowMethod($step->method, (int) $step->api_version);
            $predicted = (array) Json::decode($step->result);
            unset($predicted['simulation']);
            $result = $handler((array) Json::decode($step->input), $context,
                Json::digest([(int) $claim->id, $step->step_key]), Json::decode($step->plan));
            Schema::check($result, $definition['output']);
            if (Json::digest($result) !== Json::digest((object) $predicted)) {
                throw new Failure('plan_conflict', 409);
            }
            if ($claim->lease_until <= Library::time()) {
                throw new Failure('lease_lost', 409);
            }
            $this->db->table('ext_lua_run_steps')->where('id', $step->id)->update(['receipt' => Runner::encode($result)]);
            $this->finishClaim($claim, ['state' => 'queued', 'available_at' => Library::time(), 'attempts' => 0, 'error' => null]);
        });
    }

    private function locked(object $claim, callable $operation): mixed
    {
        return $this->db->transaction(function () use ($claim, $operation) {
            $gate = $this->bindings->gate();
            $run = $this->find((int) $claim->id, true);
            if ($run->state !== 'running' || $run->lease_token !== $claim->lease_token || $run->lease_until <= Library::time()) {
                throw new Failure('lease_lost', 409);
            }

            return $operation($this->authorize($gate, $run));
        });
    }

    private function authorize(object $gate, object $run): Invocation
    {
        $actor = User::query()->find($run->actor_id);
        if ($actor === null || !$actor->isAdmin()) {
            throw new Failure('executor_forbidden', 403);
        }
        if ($run->binding === null && $run->mode === 'inspect') {
            if (!$gate->background) {
                throw new Failure('binding_paused', 409);
            }

            return new Invocation($actor, $run, Library::decode($run->run_snapshot)['grant'], Library::decode($run->payload), $run->mode);
        }
        $binding = $this->bindings->find($run->binding);
        if ((int) $binding->policy_revision !== (int) $run->binding_revision
            || in_array($binding->control_state, ['default', 'inherit'], true)) {
            throw new Failure('binding_changed', 409);
        }
        if (!$gate->background || $binding->control_state !== 'enabled') {
            throw new Failure('binding_paused', 409);
        }
        $grant = Library::decode($binding->grant_json);
        $data = Library::decode($run->payload);
        if (isset($data['event'])) {
            $data['event'] = EventProjection::forActor($data['event'], $actor, $grant, $this->canvas)
                ?? throw new Failure('scope_denied', 403);
        }

        return new Invocation($actor, $run, $grant, $data, $run->mode);
    }

    private function find(int $id, bool $lock = false): object
    {
        $query = $this->runs()->where('id', $id);

        return ($lock ? $query->lockForUpdate() : $query)->first() ?? throw new Failure('run_not_found', 404);
    }

    private function runs()
    {
        return $this->db->table('ext_lua_runs')->where('contract_version', 2);
    }

    private function steps(int $id)
    {
        return $this->db->table('ext_lua_run_steps')->where('run_id', $id);
    }

    private function planDigest(object $run, string $expires): string
    {
        $hash = hash_init('sha256');
        hash_update($hash, Json::digest([(string) $run->id, (int) $run->binding_revision, (int) $run->version, $expires]));
        $this->steps((int) $run->id)->where('kind', 'command')->select(['id', 'digest', 'plan', 'result'])
            ->chunkById(32, static function ($steps) use ($hash): void {
                foreach ($steps as $step) {
                    hash_update($hash, Json::digest([$step->digest, Json::decode($step->plan), Json::decode($step->result)]));
                }
            });

        return hash_final($hash);
    }

    private function fresh(object $run): void
    {
        if ($run->expires_at === null || $run->expires_at <= Library::time()) {
            throw new Failure('plan_expired', 409);
        }
    }

    private function finishClaim(object $claim, array $patch): void
    {
        $this->runs()->where('id', $claim->id)->where('lease_token', $claim->lease_token)
            ->update([...$patch, 'lease_token' => null, 'lease_until' => null]);
    }

    private function dto(object $run): array
    {
        return [
            'id' => (string) $run->id, 'script' => $run->script, 'version' => (int) $run->version,
            'binding' => $run->binding, 'mode' => $run->mode, 'stage' => $run->stage, 'state' => $run->state,
            'page_no' => (int) $run->page_no, 'digest' => $run->digest, 'expires_at' => $run->expires_at,
            'count' => (int) $run->count, 'error' => $run->error, 'result' => Json::decode($run->result),
        ];
    }
}
