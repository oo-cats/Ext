<?php

declare(strict_types=1);

namespace Local\Ext\Lua\V2;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Lua\Failure;
use Local\Ext\Lua\Library;
use Local\Ext\Lua\Runner;

final readonly class Events
{
    public function __construct(private ConnectionInterface $db, private Bindings $bindings, private Jobs $jobs, private \Local\Ext\Canvas\Board $canvas) {}

    public static function record(
        ConnectionInterface $db, string $kind, string $identity, string $actor, ?string $subject,
        string $scope, array $data, ?array $parent = null, ?string $binding = null, int $version = 1,
    ): void {
        if ($db->transactionLevel() === 0) {
            throw new \LogicException('Lua events must be recorded in their business transaction.');
        }
        $parents = $parent['parents'] ?? [];
        if ($parent !== null && $binding !== null) {
            $parents[] = [$binding, $parent['kind'], $parent['scope']];
        }
        if (count($parents) >= 8) {
            return;
        }
        $db->table('ext_lua_outbox')->insertOrIgnore([
            'producer_key' => Json::digest([$kind, $identity]), 'kind' => $kind, 'scope' => Library::scope($scope),
            'subject_id' => $subject, 'actor_id' => $actor, 'created_at' => Library::time(),
            'version' => $version, 'available_at' => Library::time(),
            'payload' => Runner::encode(['data' => (object) $data, 'parent_event_id' => $parent['id'] ?? null,
                'cause_id' => $parent['cause_id'] ?? null, 'parents' => $parents]),
        ]);
    }

    public function dispatch(int $limit): void
    {
        for ($i = 0; $i < $limit; ++$i) {
            $event = null;
            try {
                $processed = $this->db->transaction(function () use (&$event): bool {
                    if (!$this->bindings->gate()->background) {
                        return false;
                    }
                    $event = $this->pending()->where('available_at', '<=', Library::time())
                        ->orderBy('available_at')->orderBy('id')->lock('for update skip locked')->first();
                    if ($event === null) {
                        return false;
                    }
                    $this->deliver($event);
                    $this->pending()->where('id', $event->id)->update(['dispatched_at' => Library::time(), 'last_error' => null]);

                    return true;
                });
            } catch (\Throwable $error) {
                if ($event === null) {
                    throw $error;
                }
                $attempt = (int) $event->attempts;
                $this->pending()->where('id', $event->id)->where('attempts', $attempt)->update([
                    'attempts' => $attempt + 1,
                    'available_at' => Library::time([2, 10, 30][$attempt] ?? 0),
                    'failed_at' => $attempt >= 3 ? Library::time() : null,
                    'last_error' => $error instanceof Failure ? $error->reason : 'delivery_failed',
                ]);
                continue;
            }
            if (!$processed) {
                break;
            }
        }
    }

    public function status(): array
    {
        return [
            'pending' => $this->pending()->count(), 'oldest' => $this->pending()->min('created_at'),
            'failed' => $this->db->table('ext_lua_outbox')->whereNotNull('failed_at')->orderByDesc('id')->limit(50)
                ->get(['id', 'kind', 'attempts', 'last_error', 'failed_at'])->map(static fn ($row) => [
                    ...((array) $row), 'id' => (string) $row->id,
                ])->all(),
        ];
    }

    public function retry(string $id): array
    {
        if (!preg_match('/^[1-9][0-9]{0,18}$/D', $id)
            || !$this->db->table('ext_lua_outbox')->where('id', $id)->whereNotNull('failed_at')->whereNull('dispatched_at')->update([
                'failed_at' => null, 'available_at' => Library::time(), 'attempts' => 0, 'last_error' => null,
            ])) {
            throw new Failure('event_not_failed', 409);
        }

        return ['id' => $id, 'state' => 'queued'];
    }

    private function pending()
    {
        return $this->db->table('ext_lua_outbox')->whereNull('dispatched_at')->whereNull('failed_at');
    }

    private function deliver(object $event): void
    {
        $payload = Library::decode($event->payload);
        if ($event->kind === 'lua.notice') {
            WorkflowNotice::deliver($event, $payload['data']);

            return;
        }
        $scope = $event->scope;
        $envelope = [
            ...$payload, 'id' => (string) $event->id, 'kind' => $event->kind, 'version' => (int) $event->version,
            'scope' => $scope, 'occurred_at' => str_replace(' ', 'T', $event->created_at).'Z',
            'actor_id' => (string) $event->actor_id, 'subject_id' => $event->subject_id,
            'cause_id' => $payload['cause_id'] ?? (string) $event->id,
        ];
        $bindings = $this->db->table('ext_lua_bindings')->where('contract_version', 2)->where('hook', $event->kind)
            ->where('hook_version', $event->version)->whereNull('archived_at')
            ->whereIn('scope', Library::scopes($scope))->whereIn('control_state', ['enabled', 'paused'])->orderBy('key')->get();
        foreach ($bindings as $binding) {
            if (in_array([$binding->key, $event->kind, $scope], $payload['parents'], true)) {
                continue;
            }
            $actor = User::query()->find($binding->executor_id);
            $projected = $actor?->isAdmin() ? EventProjection::forActor($envelope, $actor, Library::decode($binding->grant_json), $this->canvas) : null;
            if ($projected !== null) {
                $subject = $projected['subject_id'];
                $this->jobs->enqueue($binding, (string) $binding->executor_id, Json::digest(['event', (string) $event->id, $binding->key]),
                    ['event' => $projected, 'user_ids' => $subject === null ? [] : [$subject]]);
            }
        }
    }

    public function schedule(): void
    {
        $this->db->transaction(function (): void {
            if (!$this->bindings->gate()->background) {
                return;
            }
            $now = Library::time();
            $table = $this->db->table('ext_lua_bindings');
            $due = (clone $table)->where('contract_version', 2)->where('control_state', 'enabled')
                ->whereNull('archived_at')->whereNotNull('interval_minutes')
                ->where(static fn ($q) => $q->where('next_at', '<=', $now)->orWhereNotNull('pending_at'))
                ->orderBy('next_at')->limit(20)->lockForUpdate()->get();
            foreach ($due as $binding) {
                $pending = $binding->pending_at;
                $next = $binding->next_at;
                if ($next <= $now) {
                    $seconds = (int) $binding->interval_minutes * 60;
                    $start = strtotime($next.' UTC');
                    $latest = $start + intdiv(max(0, time() - $start), $seconds) * $seconds;
                    $pending = gmdate('Y-m-d H:i:s', $latest);
                    $next = gmdate('Y-m-d H:i:s', $latest + $seconds);
                }
                $running = $this->db->table('ext_lua_runs')->where('contract_version', 2)->where('binding', $binding->key)
                    ->where('binding_revision', $binding->policy_revision)->whereIn('state', ['queued', 'running', 'held'])->exists();
                if (!$running && $pending !== null) {
                    $this->jobs->enqueue($binding, (string) $binding->executor_id, Json::digest(['schedule', $binding->key, $pending]), [
                        'scheduled_for' => str_replace(' ', 'T', $pending).'Z',
                    ]);
                    $pending = null;
                }
                (clone $table)->where('key', $binding->key)->update(['next_at' => $next, 'pending_at' => $pending]);
            }
        }, 3);
    }
}
