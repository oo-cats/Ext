<?php

declare(strict_types=1);

namespace Local\Ext\Lua;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\Input;
use Local\Ext\Common\RestorableDraft;
use Local\Ext\Common\RevisionHistory;
use Local\Ext\Common\Tokens;

final readonly class Library implements RestorableDraft
{
    public function __construct(private ConnectionInterface $db, private Registry $registry, private Runner $runner,
        private Tokens $tokens, private RevisionHistory $history) {}

    public function restoreState(User $actor, string $subject, array $snapshot, bool $lock): array
    {
        $actor->assertAdmin();
        $draft = $this->draft($subject, $lock);
        self::requireUnarchived($draft);
        return ['draftRevision' => (int) $draft->revision, 'draftId' => $draft->draft_id];
    }

    public function restoreDraft(User $actor, string $subject, array $snapshot, array $expected): int
    {
        $version = $this->version($subject, $snapshot['version']);
        $saved = $this->save($actor, [
            'title' => $version->title, 'source' => $version->source, 'apis' => self::decode($version->apis),
            'parameter_schema' => self::decode($version->parameters), 'kind' => $version->kind,
            'imports' => self::decode($version->imports) ?? [], 'revision' => $expected['draftRevision'], 'draft_id' => $expected['draftId'],
        ], $subject);
        return (int) $saved['revision'];
    }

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
        [$rows, $cursor] = $this->tokens->page($query, $params, 'lua-scripts', column: 'scripts.key');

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
        [$rows, $cursor] = $this->tokens->page($query, $params, 'lua-versions:'.$key, descending: true, column: 'version');

        return ['items' => $rows->map(self::versionSummary(...))->all(), 'next_cursor' => $cursor];
    }

    public function script(string $key): array
    {
        $script = $this->draft($key);
        $page = $this->versionPage($key);

        return ['script' => $this->scriptDto($script), 'versions' => $page['items'], 'versions_cursor' => $page['next_cursor']];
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
        self::checkDraft($draft, $revision, $draftId);

        return $draft;
    }

    private static function checkDraft(object $draft, mixed $revision, mixed $draftId): void
    {
        if ((int) $draft->revision !== $revision || $draft->draft_id !== $draftId) {
            throw new Failure('draft_changed', 409);
        }
    }

    private function draft(string $key, bool $lock = false): object
    {
        $query = $this->db->table('ext_lua_scripts')->where('contract_version', 2)->where('key', self::key($key));

        return ($lock ? $query->lockForUpdate() : $query)->first() ?? throw new Failure('script_not_found', 404);
    }

    private function scriptDto(object $script): array
    {
        return [...(array) $script, 'apis' => self::decode($script->apis), 'parameter_schema' => self::decode($script->parameters),
            'imports' => self::decode($script->imports)];
    }

    private function code(array $input): array
    {
        $source = $input['source'] ?? null;
        $apis = $input['apis'] ?? [];
        if (!is_string($source) || trim($source) === '' || strlen($source) > 48 * 1024 || preg_match('//u', $source) !== 1
            || !is_array($apis) || count($apis) > 50) {
            throw new Failure('invalid_source');
        }
        foreach ($apis as $name => $number) {
            if (!is_string($name) || !is_int($number)) {
                throw new Failure('invalid_api_reference');
            }
            $this->registry->workflowMethod($name, $number);
        }
        ksort($apis, SORT_STRING);

        return [$source, $apis];
    }

    public function save(User $editor, array $input, ?string $key = null): array
    {
        [$source, $apis] = $this->code($input);
        $title = $input['title'] ?? '';
        $schema = $input['parameter_schema'] ?? ['type' => 'object'];
        if (!is_string($title) || trim($title) === '' || mb_strlen($title) > 160
            || !is_array($schema) || ($schema['type'] ?? null) !== 'object' || strlen(Runner::encode($schema)) > 16384) {
            throw new Failure('invalid_script');
        }
        Schema::definition($schema);
        $kind = $input['kind'] ?? 'script';
        $imports = $input['imports'] ?? [];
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
            'editor_id' => $editor->id, 'updated_at' => self::time(), 'contract_version' => 2,
            'kind' => $kind, 'imports' => Runner::encode((object) $imports),
        ];
        return $this->db->transaction(function () use ($key, $input, $values, $imports): array {
            $table = $this->db->table('ext_lua_scripts');
            $old = $key === null ? null : $this->draft($key, true);
            if ($old !== null) {
                self::checkDraft($old, $input['revision'] ?? null, $input['draft_id'] ?? null);
                self::requireUnarchived($old);
            }
            foreach (array_diff_assoc($imports, self::decode($old?->imports) ?? []) as $library => $number) {
                $this->requireReferenceable($library);
                if ($this->version($library, $number)->kind !== 'library') {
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

    public function publish(User $editor, string $key, mixed $revision, mixed $draftId): array
    {
        $draft = $this->draft($key);
        self::checkDraft($draft, $revision, $draftId);
        self::requireUnarchived($draft);
        $versions = $this->db->table('ext_lua_versions')->where('contract_version', 2)
            ->where('script', $key)->where('draft_revision', $revision);
        if (($published = (clone $versions)->first()) !== null) {
            self::checkDraft($this->draft($key), $revision, $draftId);

            return $this->publishedDto($published);
        }
        $this->runner->compile($this->source($draft));

        return $this->db->transaction(function () use ($editor, $key, $revision, $versions, $draft): array {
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
            $dependencies = $this->code(['source' => $draft->source, 'apis' => $apis])[1];
            $version = 1 + (int) $this->db->table('ext_lua_versions')->where('script', $key)->max('version');
            $digest = hash('sha256', Runner::encode([$this->source($draft), $draft->parameters, $dependencies, $draft->kind]));
            $row = [
                'script' => $key, 'version' => $version, 'draft_revision' => $revision, 'title' => $draft->title, 'source' => $draft->source,
                'apis' => $draft->apis, 'parameters' => $draft->parameters,
                'dependencies' => Runner::encode($dependencies), 'digest' => $digest,
                'publisher_id' => $editor->id, 'published_at' => self::time(), 'contract_version' => 2,
                'kind' => $draft->kind, 'imports' => $draft->imports,
            ];
            $this->db->table('ext_lua_versions')->insert($row);
            $this->history->publish('lua.script', $key, ['version' => $version], (int) $editor->id, $row['published_at']);

            return $this->publishedDto((object) $row);
        });
    }

    private function publishedDto(object $version): array
    {
        return ['script' => $version->script, 'version' => (int) $version->version, 'digest' => $version->digest, 'published_at' => $version->published_at];
    }

    public function version(string $key, int $version): object
    {
        $row = $this->db->table('ext_lua_versions')->where('script', self::key($key))
            ->where('contract_version', 2)->where('version', $version)->first() ?? throw new Failure('version_not_found', 404);
        $apis = self::decode($row->apis);
        $versions = $this->code(['source' => $row->source, 'apis' => $apis])[1];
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
            $library = $this->version($key, $number);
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
}
