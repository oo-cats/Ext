<?php

declare(strict_types=1);

namespace Local\Ext\Lua\V2;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\Input;
use Local\Ext\Common\Tokens;
use Local\Ext\Lua\Business\Facts;
use Local\Ext\Lua\Failure;
use Local\Ext\Lua\Library;
use Local\Ext\Lua\Registry;
use Local\Ext\Lua\Runner;
use Local\Ext\Lua\Schema;

final readonly class Bindings
{
    public function __construct(private ConnectionInterface $db, private Registry $registry, private Library $library, private Tokens $tokens) {}

    public function gate(bool $exclusive = false): object
    {
        $query = $this->db->table('ext_lua_controls')->where('id', 1);
        $control = ($exclusive ? $query->lockForUpdate() : $query->sharedLock())->first();

        return (object) [...(array) $control, 'online' => (bool) $control->online, 'background' => (bool) $control->background];
    }

    public function find(string $key): object
    {
        return $this->db->table('ext_lua_bindings')->where('key', Library::key($key))->where('contract_version', 2)->first()
            ?? throw new Failure('binding_not_found', 404);
    }

    public function list(array $params = []): array
    {
        Input::fields($params, ['q', 'script', 'archived', 'state', 'limit', 'cursor']);
        $archived = Input::option($params['archived'] ?? '0', 'archived', ['0', '1']) === '1';
        $query = $this->db->table('ext_lua_bindings')->where('contract_version', 2)
            ->select(['key', 'script', 'version', 'hook', 'scope', 'revision', 'control_state', 'run_mode', 'archived_at']);
        $archived ? $query->whereNotNull('archived_at') : $query->whereNull('archived_at');
        if (isset($params['script'])) {
            $query->where('script', Library::key($params['script']));
        }
        if (isset($params['state'])) {
            $query->where('control_state', Input::option($params['state'], 'state', ['enabled', 'paused', 'default', 'inherit']));
        }
        if (isset($params['q'])) {
            $search = mb_strtolower(trim(Input::text($params['q'], 'q', 160, true)));
            $key = $query->getGrammar()->wrap('key');
            $query->whereRaw("(INSTR($key, ?) > 0 OR INSTR(script, ?) > 0 OR INSTR(hook, ?) > 0)", [$search, $search, $search]);
        }
        [$rows, $cursor] = $this->tokens->page($query, $params, 'lua-v2-bindings', column: 'key');

        return ['items' => $rows->all(), 'next_cursor' => $cursor];
    }

    public function detail(string $key): array
    {
        return $this->dto($this->find($key));
    }

    public function save(User $actor, string $key, array $input): array
    {
        Library::key($key);
        $hook = $input['hook'] ?? 'admin.action';
        $hookVersion = $input['hook_version'] ?? 1;
        $script = Library::key($input['script'] ?? null);
        $version = $input['version'] ?? null;
        $scope = Library::scope($input['scope'] ?? '*');
        $mode = $input['mode'] ?? 'inspect';
        $params = $input['params'] ?? [];
        $grant = $input['grant'] ?? [];
        $interval = $input['interval_minutes'] ?? null;
        if (!is_string($hook) || !is_int($hookVersion) || !is_int($version) || !in_array($mode, ['inspect', 'review', 'live', 'decision'], true)
            || !is_array($params) || !is_array($grant) || strlen(Runner::encode([$params, $grant])) > 16384
            || ($interval !== null && (!is_int($interval) || $interval < 5 || $interval > 43200))) {
            throw new Failure('invalid_binding');
        }
        $definition = $this->registry->workflowHookDefinition($hook, $hookVersion);
        if (($mode === 'decision') !== ($definition['kind'] === 'decision') || ($interval !== null && $definition['kind'] !== 'action')
            || ($mode === 'review' && ($interval !== null || $definition['kind'] !== 'action'))) {
            throw new Failure('invalid_trigger_mode');
        }
        $published = $this->library->version($script, $version, 2);
        if ($published->kind !== 'script') {
            throw new Failure('script_version_required');
        }
        Schema::check($params, Library::decode($published->parameters));
        foreach (Library::decode($published->apis) as $name => $apiVersion) {
            $method = $this->registry->workflowMethod($name, $apiVersion)[0];
            if (!in_array($mode, $method['modes'], true)) {
                throw new Failure('api_stage_denied');
            }
        }
        foreach (['max_pages' => 10000, 'max_commands' => 10000] as $limit => $maximum) {
            $grant[$limit] ??= 100;
            if (!is_int($grant[$limit]) || $grant[$limit] < 1 || $grant[$limit] > $maximum) {
                throw new Failure('invalid_grant');
            }
        }
        $grant = self::validateGrant($grant);

        return $this->db->transaction(function () use ($actor, $key, $input, $hook, $hookVersion, $script, $version, $scope, $mode, $params, $grant, $interval): array {
            $this->gate(true);
            $table = $this->db->table('ext_lua_bindings');
            $query = (clone $table)->where('key', $key);
            $old = $query->first();
            if ($old !== null && ((int) $old->contract_version !== 2 || (int) $old->revision !== ($input['revision'] ?? null))) {
                throw new Failure('binding_changed', 409);
            }
            if ($old?->archived_at !== null) {
                throw new Failure('binding_archived', 409);
            }
            if ($old?->script !== $script || (int) ($old->version ?? 0) !== $version) {
                $this->library->requireReferenceable($script);
            }
            $executor = $input['executor_id'] ?? (string) ($old->executor_id ?? $actor->id);
            if (!is_string($executor) || Facts::id($executor) === null || !User::query()->whereKey($executor)->exists()) {
                throw new Failure('invalid_executor');
            }
            $state = $old->control_state ?? 'paused';
            $slot = $mode === 'decision' ? ':decision' : $key;
            if ((clone $table)->where(['hook' => $hook, 'scope' => $scope, 'slot' => $slot])->where('key', '!=', $key)->exists()) {
                throw new Failure('binding_exists', 409);
            }
            $values = [
                'key' => $key, 'contract_version' => 2, 'hook' => $hook, 'scope' => $scope, 'slot' => $slot,
                'hook_version' => $hookVersion,
                'script' => $script, 'version' => $version, 'revision' => 1 + (int) ($old->revision ?? 0),
                'policy_revision' => 1 + (int) ($old->policy_revision ?? 0), 'executor_id' => $executor,
                'active' => $state === 'enabled', 'control_state' => $state, 'params' => Runner::encode((object) $params),
                'grant_json' => Runner::encode((object) $grant), 'run_mode' => $mode, 'interval_minutes' => $interval,
                'next_at' => $interval === null ? null : Library::time($interval * 60), 'pending_at' => null,
            ];
            $old === null ? $table->insert($values) : $query->update($values);

            return $this->dto((object) $values);
        });
    }

    public function control(string $key, array $input): array
    {
        $state = $input['state'] ?? null;
        if (!in_array($state, ['enabled', 'paused', 'default', 'inherit'], true)) {
            throw new Failure('invalid_binding_state');
        }

        return $this->db->transaction(function () use ($key, $input, $state): array {
            $this->gate(true);
            $row = $this->find($key);
            if ((int) $row->revision !== ($input['revision'] ?? null)) {
                throw new Failure('binding_changed', 409);
            }
            if ($row->archived_at !== null) {
                throw new Failure('binding_archived', 409);
            }
            $oldState = $row->control_state ?? ($row->active ? 'enabled' : 'paused');
            $patch = ['control_state' => $state, 'active' => $state === 'enabled', 'revision' => (int) $row->revision + 1];
            if (array_diff([$oldState, $state], ['enabled', 'paused']) !== []) {
                $patch['policy_revision'] = (int) $row->policy_revision + 1;
            }
            $this->db->table('ext_lua_bindings')->where('key', $key)->update($patch);
            if ($state !== 'paused') {
                $this->wake($key);
            }

            return $this->dto((object) [...(array) $row, ...$patch]);
        });
    }

    public function archive(string $key, int $revision, bool $archived): array
    {
        return $this->db->transaction(function () use ($key, $revision, $archived): array {
            $this->gate(true);
            $row = $this->find($key);
            if (($row->archived_at !== null) === $archived) {
                return $this->dto($row);
            }
            if ((int) $row->revision !== $revision) {
                throw new Failure('binding_changed', 409);
            }
            if ($row->control_state !== 'paused') {
                throw new Failure('binding_pause_required', 409);
            }
            $patch = ['archived_at' => $archived ? Library::time() : null, 'revision' => $revision + 1];
            $this->db->table('ext_lua_bindings')->where('key', $key)->update($patch);

            return $this->dto((object) [...(array) $row, ...$patch]);
        }, 3);
    }

    public function setGate(User $actor, array $input): array
    {
        return $this->db->transaction(function () use ($input, $actor): array {
            $old = $this->gate(true);
            if (($input['revision'] ?? null) !== (int) $old->revision) {
                throw new Failure('binding_changed', 409);
            }
            $patch = ['revision' => (int) $old->revision + 1, 'editor_id' => $actor->id];
            foreach (['online', 'background'] as $flag) {
                if (array_key_exists($flag, $input)) {
                    if (!is_bool($input[$flag])) {
                        throw new Failure('invalid_control');
                    }
                    $patch[$flag] = $input[$flag];
                }
            }
            $this->db->table('ext_lua_controls')->where('id', 1)->update($patch);
            if (($patch['background'] ?? false) && !$old->background) {
                $this->wake();
            }

            return [...(array) $old, ...$patch];
        });
    }

    public static function validateGrant(array $grant): array
    {
        foreach (['user_ids', 'wiki_ids', 'discussion_ids', 'canvas_ids'] as $key) {
            if (array_key_exists($key, $grant)) {
                $grant[$key] = self::ids($grant[$key], 500);
            }
        }
        foreach (['facts', 'rules', 'wiki_fields', 'eligibility_keys', 'config_keys', 'notice_templates', 'discussion_tags'] as $key) {
            if (!array_key_exists($key, $grant)) {
                continue;
            }
            $list = $grant[$key];
            if (!is_array($list) || !array_is_list($list) || count($list) > 500) {
                throw new Failure('invalid_grant');
            }
            foreach ($list as $value) {
                if (!is_string($value) || $value === '' || strlen($value) > 120) {
                    throw new Failure('invalid_grant');
                }
            }
            $grant[$key] = array_values(array_unique($list));
        }
        if (!in_array($grant['review_evidence'] ?? 'snapshot', ['snapshot', 'current'], true)) {
            throw new Failure('invalid_grant');
        }

        return $grant;
    }

    public static function ids(mixed $ids, int $limit): array
    {
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > $limit) {
            throw new Failure('invalid_user_selection');
        }
        foreach ($ids as $id) {
            if (!is_string($id) || Facts::id($id) === null) {
                throw new Failure('invalid_user_selection');
            }
        }

        return array_values(array_unique($ids));
    }

    private function wake(?string $binding = null): void
    {
        $this->db->table('ext_lua_runs')->where('contract_version', 2)->where('state', 'held')
            ->when($binding !== null, static fn ($q) => $q->where('binding', $binding))
            ->update(['state' => 'queued', 'available_at' => Library::time()]);
    }

    private function dto(object $row): array
    {
        return [...(array) $row, 'params' => Json::decode($row->params), 'grant' => Json::decode($row->grant_json)];
    }
}
