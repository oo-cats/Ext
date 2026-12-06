<?php

declare(strict_types=1);

namespace Local\Ext\Lua;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\Input;
use Local\Ext\Common\Tokens;

final readonly class Library
{
    public function __construct(private ConnectionInterface $db, private Registry $registry, private Engine $engine, private Tokens $tokens) {}

    public static function decode(?string $json): mixed
    {
        return $json === null ? null : json_decode($json, true, 24, JSON_THROW_ON_ERROR);
    }

    public static function time(int $offset = 0): string
    {
        return gmdate('Y-m-d H:i:s', time() + $offset);
    }

    public static function key(mixed $key): string
    {
        if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_.-]{0,79}$/D', $key)) {
            throw new Failure('invalid_key');
        }

        return $key;
    }

    public static function scope(mixed $scope): string
    {
        if (!is_string($scope) || strlen($scope) > 100
            || ($scope !== '*' && !preg_match('/^[a-z][a-z0-9_-]*:(?:\*|[a-zA-Z0-9_.-]+)$/D', $scope))) {
            throw new Failure('invalid_scope');
        }

        return $scope;
    }

    public static function scopes(string $scope): array
    {
        self::scope($scope);
        if ($scope === '*') {
            return ['*'];
        }

        return array_values(array_unique([$scope, explode(':', $scope, 2)[0].':*', '*']));
    }

    public function scripts(int $contract = 1): array
    {
        return $this->db->table('ext_lua_scripts')->where('contract_version', $contract)->orderBy('key')->limit(100)
            ->get(['key', 'title', 'revision', 'updated_at'])->all();
    }

    public function scriptPage(array $params): array
    {
        Input::fields($params, ['q', 'archived', 'pick', 'limit', 'cursor']);
        $archived = Input::option($params['archived'] ?? '0', 'archived', ['0', '1']) === '1';
        $pick = Input::option($params['pick'] ?? '', 'pick', ['', 'published', 'unbound']);
        $query = $this->db->table('ext_lua_scripts as scripts')->where('scripts.contract_version', 2)
            ->select('scripts.key', 'scripts.title', 'scripts.revision', 'scripts.updated_at', 'scripts.archived_at');
        $archived ? $query->whereNotNull('scripts.archived_at') : $query->whereNull('scripts.archived_at');
        if (isset($params['q'])) {
            $search = mb_strtolower(trim(Input::text($params['q'], 'q', 160, true)));
            $key = $query->getGrammar()->wrap('scripts.key');
            $title = $query->getGrammar()->wrap('scripts.title');
            $query->whereRaw("(INSTR(LOWER($title), ?) > 0 OR INSTR($key, ?) > 0)", [$search, $search]);
        }
        if ($pick !== '') {
            $query->whereExists(static fn ($q) => $q->selectRaw('1')->from('ext_lua_versions as versions')
                ->whereColumn('versions.script', 'scripts.key')->where('versions.kind', 'script'));
            if ($pick === 'unbound') {
                $query->whereNotExists(static fn ($q) => $q->selectRaw('1')->from('ext_lua_bindings as bindings')
                    ->whereColumn('bindings.key', 'scripts.key'));
            }
        }
        [$rows, $cursor] = $this->tokens->page($query, $params, 'lua-v2-scripts', column: 'scripts.key');

        return ['items' => $rows->all(), 'next_cursor' => $cursor];
    }

    public function versionPage(string $key, array $params = []): array
    {
        Input::fields($params, ['version', 'kind', 'limit', 'cursor']);
        $query = $this->versionQuery(self::key($key))->where('contract_version', 2);
        if (isset($params['kind'])) {
            $query->where('kind', Input::option($params['kind'], 'kind', ['script', 'library']));
        }
        if (isset($params['version'])) {
            $row = $query->where('version', Input::id($params['version'], 'version'))->first();

            return ['items' => $row === null ? [] : [self::versionSummary($row)], 'next_cursor' => null];
        }
        [$rows, $cursor] = $this->tokens->page($query, $params, 'lua-v2-versions:'.$key, descending: true, column: 'version');

        return ['items' => $rows->map(self::versionSummary(...))->all(), 'next_cursor' => $cursor];
    }

    public function script(string $key, int $contract = 1): array
    {
        $script = $this->draft($key);
        if ((int) $script->contract_version !== $contract) {
            throw new Failure('script_not_found', 404);
        }
        if ($contract === 2) {
            $page = $this->versionPage($key);

            return ['script' => $this->scriptDto($script), 'versions' => $page['items'], 'versions_cursor' => $page['next_cursor']];
        }
        $versions = $this->versionQuery($key)->orderByDesc('version')->limit(100)->get()->map(self::versionSummary(...))->all();

        return ['script' => $this->scriptDto($script), 'versions' => $versions];
    }

    private function versionQuery(string $key): \Illuminate\Database\Query\Builder
    {
        return $this->db->table('ext_lua_versions')->where('script', $key)
            ->select('version', 'title', 'digest', 'published_at', 'apis', 'parameters', 'kind', 'imports');
    }

    private static function versionSummary(object $row): array
    {
        return ['version' => (int) $row->version, 'title' => $row->title, 'digest' => $row->digest,
            'published_at' => $row->published_at, 'apis' => self::decode($row->apis),
            'parameter_schema' => self::decode($row->parameters), 'kind' => $row->kind, 'imports' => self::decode($row->imports)];
    }

    public function inspectableDraft(string $key, int $revision, mixed $draftId): array
    {
        $draft = $this->managedDraft($key, $revision, $draftId);
        self::requireUnarchived($draft);

        return $this->scriptDto($draft);
    }

    public function requireReferenceable(string $key): void
    {
        self::requireUnarchived($this->draft($key, true));
    }

    private static function requireUnarchived(object $draft): void
    {
        if ($draft->archived_at !== null) {
            throw new Failure('script_archived', 409);
        }
    }

    public function archive(string $key, int $revision, bool $archived, mixed $draftId): array
    {
        return $this->db->transaction(function () use ($key, $revision, $archived, $draftId): array {
            $draft = $this->managedDraft($key, $revision, $draftId);
            if (($draft->archived_at !== null) !== $archived) {
                $draft->archived_at = $archived ? self::time() : null;
                $this->db->table('ext_lua_scripts')->where('key', $key)->update(['archived_at' => $draft->archived_at]);
            }

            return $this->scriptDto($draft);
        }, 3);
    }

    public function deleteDraft(string $key, int $revision, mixed $draftId): void
    {
        $this->db->transaction(function () use ($key, $revision, $draftId): void {
            $this->managedDraft($key, $revision, $draftId);
            foreach (['ext_lua_versions', 'ext_lua_bindings', 'ext_lua_runs'] as $table) {
                if ($this->db->table($table)->where('script', $key)->exists()) {
                    throw new Failure('script_in_use', 409);
                }
            }
            // Drafts saved before import validation could have referenced an unpublished key.
            if ($this->db->table('ext_lua_scripts')->where('key', '!=', $key)
                ->whereRaw("JSON_CONTAINS_PATH(imports, 'one', ?) = 1", ['$."'.$key.'"'])->exists()) {
                throw new Failure('script_in_use', 409);
            }
            $this->db->table('ext_lua_scripts')->where('key', $key)->delete();
        }, 3);
    }

    private function managedDraft(string $key, int $revision, mixed $draftId): object
    {
        $draft = $this->draft($key, true);
        if ((int) $draft->contract_version !== 2) {
            throw new Failure('script_not_found', 404);
        }
        self::checkDraft($draft, 2, $revision, $draftId);

        return $draft;
    }

    private static function checkDraft(object $draft, int $contract, mixed $revision, mixed $draftId): void
    {
        if ((int) $draft->contract_version !== $contract || (int) $draft->revision !== $revision
            || ($contract === 2 && $draft->draft_id !== $draftId)) {
            throw new Failure('draft_changed', 409);
        }
    }

    private function draft(string $key, bool $lock = false): object
    {
        $query = $this->db->table('ext_lua_scripts')->where('key', self::key($key));

        return ($lock ? $query->lockForUpdate() : $query)->first() ?? throw new Failure('script_not_found', 404);
    }

    private function scriptDto(object $script): array
    {
        return [...(array) $script, 'apis' => self::decode($script->apis), 'parameter_schema' => self::decode($script->parameters),
            'imports' => self::decode($script->imports)];
    }

    public function code(array $input, int $contract = 1): array
    {
        $source = $input['source'] ?? null;
        $apis = $input['apis'] ?? [];
        if (!is_string($source) || trim($source) === '' || strlen($source) > 48 * 1024 || preg_match('//u', $source) !== 1
            || !is_array($apis) || ($contract === 1 && !array_is_list($apis)) || count($apis) > 50) {
            throw new Failure('invalid_source');
        }
        if ($contract === 2) {
            foreach ($apis as $name => $number) {
                if (!is_string($name) || !is_int($number)) {
                    throw new Failure('invalid_api_reference');
                }
                $this->registry->workflowMethod($name, $number);
            }
            ksort($apis, SORT_STRING);

            return [$source, $apis];
        }
        foreach ($apis as $api) {
            if (!is_string($api)) {
                throw new Failure('unknown_api');
            }
        }
        $apis = array_values(array_unique($apis));
        $this->registry->versions($apis);

        return [$source, $apis];
    }

    public function save(User $editor, array $input, ?string $key = null, int $contract = 1): array
    {
        [$source, $apis] = $this->code($input, $contract);
        $title = $input['title'] ?? '';
        $schema = $input['parameter_schema'] ?? ['type' => 'object'];
        if (!is_string($title) || trim($title) === '' || mb_strlen($title) > 160
            || !is_array($schema) || ($schema['type'] ?? null) !== 'object' || strlen(Runner::encode($schema)) > 16384) {
            throw new Failure('invalid_script');
        }
        Schema::definition($schema);
        $kind = $contract === 2 ? ($input['kind'] ?? 'script') : 'script';
        $imports = $contract === 2 ? ($input['imports'] ?? []) : [];
        if (!in_array($kind, ['script', 'library'], true) || !is_array($imports) || count($imports) > 12
            || ($kind === 'library' && ($apis !== [] || $imports !== []))) {
            throw new Failure('invalid_library_manifest');
        }
        foreach ($imports as $library => $number) {
            self::key($library);
            if (!is_int($number) || $number < 1) {
                throw new Failure('invalid_library_manifest');
            }
        }
        ksort($imports, SORT_STRING);
        $values = [
            'title' => trim($title), 'source' => $source, 'apis' => Runner::encode($apis), 'parameters' => Runner::encode($schema),
            'editor_id' => $editor->id, 'updated_at' => self::time(), 'contract_version' => $contract,
            'kind' => $kind, 'imports' => Runner::encode((object) $imports),
        ];
        return $this->db->transaction(function () use ($key, $input, $values, $contract, $imports): array {
            $table = $this->db->table('ext_lua_scripts');
            $old = $key === null ? null : $this->draft($key, true);
            if ($old !== null) {
                self::checkDraft($old, $contract, $input['revision'] ?? null, $input['draft_id'] ?? null);
                self::requireUnarchived($old);
            }
            foreach (array_diff_assoc($imports, self::decode($old?->imports) ?? []) as $library => $number) {
                $this->requireReferenceable($library);
                if ($this->version($library, $number, 2)->kind !== 'library') {
                    throw new Failure('library_version_required');
                }
            }
            if ($old === null) {
                $key = self::key($input['key'] ?? null);
                if (!$table->insertOrIgnore(['key' => $key, 'revision' => 1, 'draft_id' => bin2hex(random_bytes(16)), ...$values])) {
                    throw new Failure('script_exists', 409);
                }
            } else {
                $table->where('key', $key)->update(['revision' => (int) $old->revision + 1, ...$values]);
            }

            return $this->scriptDto($this->draft($key));
        }, 3);
    }

    public function publish(User $editor, string $key, mixed $revision, int $contract = 1, mixed $draftId = null): array
    {
        $draft = $this->draft($key);
        self::checkDraft($draft, $contract, $revision, $draftId);
        self::requireUnarchived($draft);
        $versions = $this->db->table('ext_lua_versions')->where('script', $key)->where('draft_revision', $revision);
        if (($published = (clone $versions)->first()) !== null) {
            if ($contract === 2) {
                self::checkDraft($this->draft($key), $contract, $revision, $draftId);
            }

            return $this->publishedDto($published);
        }
        $this->engine->compile($this->source($draft));

        return $this->db->transaction(function () use ($editor, $key, $revision, $versions, $contract, $draft): array {
            $compiled = $draft;
            $draft = $this->draft($key, true);
            self::requireUnarchived($draft);
            if ((array) $draft !== (array) $compiled) {
                throw new Failure('draft_changed', 409);
            }
            if (($published = $versions->first()) !== null) {
                return $this->publishedDto($published);
            }
            $apis = self::decode($draft->apis);
            $dependencies = $contract === 1 ? $this->registry->versions($apis) : $this->code(['source' => $draft->source, 'apis' => $apis], 2)[1];
            $version = 1 + (int) $this->db->table('ext_lua_versions')->where('script', $key)->max('version');
            $digest = hash('sha256', Runner::encode([$this->source($draft), $draft->parameters, $dependencies, $draft->kind]));
            $row = [
                'script' => $key, 'version' => $version, 'draft_revision' => $revision, 'title' => $draft->title, 'source' => $draft->source,
                'apis' => $draft->apis, 'parameters' => $draft->parameters,
                'dependencies' => Runner::encode($dependencies), 'digest' => $digest,
                'publisher_id' => $editor->id, 'published_at' => self::time(), 'contract_version' => $contract,
                'kind' => $draft->kind, 'imports' => $draft->imports,
            ];
            $this->db->table('ext_lua_versions')->insert($row);

            return $this->publishedDto((object) $row);
        });
    }

    private function publishedDto(object $version): array
    {
        return ['script' => $version->script, 'version' => (int) $version->version, 'digest' => $version->digest, 'published_at' => $version->published_at];
    }

    public function version(string $key, int $version, int $contract = 1): object
    {
        $row = $this->db->table('ext_lua_versions')->where('script', self::key($key))
            ->where('contract_version', $contract)->where('version', $version)->first() ?? throw new Failure('version_not_found', 404);
        $apis = self::decode($row->apis);
        $versions = $contract === 1 ? $this->registry->versions($apis) : $this->code(['source' => $row->source, 'apis' => $apis], 2)[1];
        if ($versions !== self::decode($row->dependencies)) {
            throw new Failure('api_version_changed', 409);
        }

        return $row;
    }

    public function source(object $record): string
    {
        $imports = self::decode($record->imports) ?? [];
        if ($imports === []) {
            return $record->source;
        }
        $prefix = "local libraries = {}\n";
        foreach ($imports as $key => $number) {
            $library = $this->version($key, $number, 2);
            if ($library->kind !== 'library') {
                throw new Failure('library_version_required');
            }
            $prefix .= 'libraries['.Runner::encode($key)."] = (function()\n"
                ."local _ENV = {assert=assert,error=error,ipairs=ipairs,pairs=pairs,select=select,type=type,tonumber=tonumber,tostring=tostring,math=math,string=string,table=table,utf8=utf8}\n"
                .$library->source."\nend)()\n";
        }
        $source = $prefix."local entry = (function()\n".$record->source."\nend)()\n"
            ."return function(ctx) ctx.libraries = libraries; return entry(ctx) end\n";
        if (strlen($source) > 48 * 1024) {
            throw new Failure('source_bundle_too_large');
        }

        return $source;
    }

    public function bindings(): array
    {
        return $this->db->table('ext_lua_bindings')->where('contract_version', 1)->orderBy('key')->limit(150)->get()
            ->map(fn (object $row) => $this->bindingDto($row))->all();
    }

    private function bindingDto(object $row): array
    {
        return [...(array) $row, 'active' => (bool) $row->active, 'params' => self::decode($row->params)];
    }

    public function bind(User $actor, string $key, array $input): array
    {
        $key = self::key($key);
        $hook = $input['hook'] ?? null;
        $scope = self::scope($input['scope'] ?? '*');
        $script = self::key($input['script'] ?? null);
        $version = $input['version'] ?? null;
        $active = $input['active'] ?? true;
        $params = $input['params'] ?? [];
        $interval = $input['interval_minutes'] ?? null;
        if (!is_string($hook) || !is_int($version) || !is_bool($active) || !is_array($params)
            || strlen(Runner::encode($params)) > 16384
            || ($interval !== null && ($hook !== 'admin.users' || !is_int($interval) || $interval < 5 || $interval > 43200))) {
            throw new Failure('invalid_binding');
        }
        $definition = $this->registry->hookDefinition($hook);
        $published = $this->version($script, $version);
        Schema::check($params, self::decode($published->parameters));
        $phase = $definition['phase'];
        $context = new Context($actor, $phase, $hook, null, 'binding:'.$key, $scope, $params, [], gmdate('Y-m-d\TH:i:s\Z'));
        $apis = self::decode($published->apis);
        if ($this->registry->allowed($apis, $context) !== $apis) {
            throw new Failure('api_stage_denied');
        }

        return $this->db->transaction(function () use ($actor, $key, $hook, $scope, $script, $version, $active, $params, $interval, $phase, $input): array {
            $this->db->table('ext_lua_controls')->where('id', 1)->lockForUpdate()->first();
            $table = $this->db->table('ext_lua_bindings');
            $old = (clone $table)->where('key', $key)->lockForUpdate()->first();
            if ($old !== null && ((int) $old->contract_version !== 1 || (int) $old->revision !== ($input['revision'] ?? null))) {
                throw new Failure('binding_changed', 409);
            }
            if ($old !== null && ($old->hook !== $hook || $old->scope !== $scope)) {
                throw new Failure('binding_scope_changed', 409);
            }
            $slot = $phase === 'decision' ? ':decision' : $key;
            $values = [
                'key' => $key, 'hook' => $hook, 'scope' => $scope, 'slot' => $slot, 'script' => $script,
                'version' => $version, 'active' => $active, 'params' => Runner::encode($params),
                'revision' => 1 + (int) ($old->revision ?? 0), 'executor_id' => $actor->id,
                'control_state' => $active ? 'enabled' : 'paused',
                'interval_minutes' => $interval, 'next_at' => $active && $interval !== null ? self::time($interval * 60) : null,
            ];
            if ($old === null) {
                if (!$table->insertOrIgnore($values)) {
                    throw new Failure('binding_exists', 409);
                }
            } else {
                $table->where('key', $key)->update($values);
            }

            return $this->bindingDto((object) $values);
        });
    }
}
