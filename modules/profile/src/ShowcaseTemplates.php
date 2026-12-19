<?php

declare(strict_types=1);

namespace Local\Ext\Profile;

use Flarum\Http\UrlGenerator;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\RestorableDraft;
use Local\Ext\Common\RevisionHistory;
use Local\Ext\Common\Tokens;

final readonly class ShowcaseTemplates implements RestorableDraft
{
    private const TEMPLATES = 'ext_showcase_templates';
    private const RELEASES = 'ext_showcase_template_releases';
    private const SUMMARY = ['id', 'template_key', 'contract_version', 'draft_revision',
        'active_release_id', 'activated_at', 'activated_by', 'archived_at'];

    public function __construct(private ConnectionInterface $db, private UrlGenerator $url, private Tokens $tokens,
        private RevisionHistory $history) {}

    public function restoreState(User $actor, string $subject, array $snapshot, bool $lock): array
    {
        $actor->assertAdmin();
        $query = $this->db->table(self::TEMPLATES)->where('id', $subject);
        $draft = ($lock ? $query->lockForUpdate() : $query)->first(['draft_revision', 'archived_at'])
            ?? throw new ApiError('template_not_found', 404);
        if ($draft->archived_at !== null) {
            throw new ApiError('template_archived', 409);
        }
        if (($snapshot['releaseId'] ?? null) === null) {
            throw new ApiError('revision_source_unavailable', 409);
        }
        return ['draftRevision' => (int) $draft->draft_revision];
    }

    public function restoreDraft(User $actor, string $subject, array $snapshot, array $expected): int
    {
        $row = $this->db->table(self::TEMPLATES)->where('id', $subject)->first(['template_key', 'contract_version']);
        $release = $this->releases($subject)->where('id', $snapshot['releaseId'])->first(['definition', 'source'])
            ?? throw new ApiError('template_release_not_found', 404);
        $input = Input::decode($release->definition);
        $input['contentFields'] = self::fieldsById($input['contentFields'] ?? []);
        $input['source'] = $release->source;
        $result = $this->save($row->template_key, (int) $row->contract_version, $subject, $expected['draftRevision'], $input);
        return $result['draftRevision'];
    }

    public static function options(array $template, array $saved = []): array
    {
        return $saved + array_map(static fn (array $property) => $property['default'],
            $template['optionsSchema']['properties'] ?? []);
    }

    public function page(array $params): array
    {
        $archived = Input::option($params['state'] ?? 'active', 'state', ['active', 'archived']) === 'archived';
        $term = trim(Input::text($params['q'] ?? '', 'q', 96, true));
        $query = $this->db->table(self::TEMPLATES)->whereNull('archived_at', not: $archived);
        if ($term !== '') {
            $query->whereRaw("(INSTR(LOWER(template_key), LOWER(?)) > 0 OR INSTR(LOWER(JSON_UNQUOTE(JSON_EXTRACT(draft, '$.name'))), LOWER(?)) > 0)", [$term, $term]);
        }
        [$groups, $next] = $this->tokens->page($query->select('template_key')->distinct(), $params, 'showcase-admin', column: 'template_key');
        $rows = $this->summaryQuery()->whereIn('template_key', $groups->pluck('template_key'))
            ->whereNull(self::TEMPLATES.'.archived_at', not: $archived)->orderBy('template_key')->orderByDesc('contract_version')
            ->get()->map(self::summary(...))->groupBy('key');

        return [$rows->values()->map(static fn ($versions) => ['key' => $versions->first()['key'],
            'name' => $versions->first()['name'], 'contracts' => $versions->values()->all()])->all(), $next];
    }

    private function summaryQuery(): Builder
    {
        $query = $this->db->table(self::TEMPLATES)
            ->leftJoin(self::RELEASES.' as active', 'active.id', '=', self::TEMPLATES.'.active_release_id')
            ->select(array_map(static fn ($column) => self::TEMPLATES.'.'.$column, self::SUMMARY))
            ->addSelect('active.revision as active_revision')
            ->selectSub($this->db->table(self::RELEASES)->selectRaw('1')
                ->whereColumn('template_id', self::TEMPLATES.'.id')->limit(1), 'has_releases');
        $draft = $query->getGrammar()->wrap(self::TEMPLATES.'.draft');

        return $query->selectRaw("JSON_UNQUOTE(JSON_EXTRACT($draft, '$.name')) as name, JSON_UNQUOTE(JSON_EXTRACT($draft, '$.type')) as type");
    }

    public function detail(string $key, int $version, ?string $templateId = null): array
    {
        $row = $this->row($key, $version, templateId: $templateId);
        [$releases, $next] = $this->releasesPage($row->id, []);
        $row->active_revision = $row->active_release_id === null ? null
            : $this->releases($row->id)->where('id', $row->active_release_id)->value('revision');
        $row->has_releases = $releases !== [];
        $draft = Input::decode($row->draft) + ['source' => $row->draft_source];
        $row->name = $draft['name'];
        $row->type = $draft['type'];
        $draft['parts'] = (object) $draft['parts'];
        $draft['optionsSchema']['properties'] = (object) ($draft['optionsSchema']['properties'] ?? []);
        $draft['contentFields'] = (object) self::fieldsById($draft['contentFields'] ?? []);
        $draft['storageKeys'] = (object) ($draft['storageKeys'] ?? []);

        return self::summary($row) + [
            'draft' => $draft,
            'releases' => $releases, 'nextReleaseCursor' => $next,
        ];
    }

    public function releasePage(string $key, int $version, array $params): array
    {
        return $this->releasesPage($this->row($key, $version)->id, $params);
    }

    private function releasesPage(int|string $id, array $params): array
    {
        [$releases, $next] = $this->tokens->page($this->releases($id)
            ->select('id', 'revision', 'source_hash', 'published_by', 'published_at'), $params, 'showcase-releases:'.$id, true, 'revision');

        return [$releases->map(fn ($release) => [
            'id' => (string) $release->id, 'revision' => (int) $release->revision,
            'assetUrl' => $this->assetUrl($release->source_hash), 'publishedAt' => Input::iso($release->published_at),
            'publishedBy' => $release->published_by === null ? null : (string) $release->published_by,
        ])->all(), $next];
    }

    public function create(?string $key, ?int $version, array $input): array
    {
        $key ??= 'custom.template-'.bin2hex(random_bytes(8));
        for ($attempt = 0; ; $attempt++) {
            try {
                [$savedVersion, $templateId] = $this->db->transaction(function () use ($key, $version, $input) {
                    $preceding = $this->db->table(self::TEMPLATES)->where('template_key', $key)
                        ->orderByDesc('contract_version')->lockForUpdate()->first(['contract_version', 'draft']);
                    $next = (int) ($preceding?->contract_version ?? 0) + 1;
                    if ($version !== null && $version !== $next) {
                        throw new ApiError('template_version_conflict', 409, '/version');
                    }
                    $type = $preceding === null ? Templates::CUSTOM_TYPE : Input::decode($preceding->draft)['type'];
                    $draft = ShowcaseTemplateDraft::normalize($input, $type);
                    if ($preceding !== null && $type !== $draft['type']) {
                        Input::bad('type', 'template_type_frozen');
                    }
                    $id = $this->db->table(self::TEMPLATES)->insertGetId([
                        'template_key' => $key, 'contract_version' => $next, 'draft_revision' => 1,
                        'draft' => Input::json(self::definition($draft)), 'draft_source' => $draft['source'],
                    ]);
                    return [$next, (string) $id];
                }, 3);
                return $this->detail($key, $savedVersion, $templateId);
            } catch (QueryException $error) {
                if (($error->errorInfo[1] ?? null) !== 1062) {
                    throw $error;
                }
                if ($version !== null || $attempt >= 2) {
                    throw new ApiError('template_version_conflict', 409, '/version');
                }
            }
        }
    }

    public function save(string $key, int $version, string $templateId, int $revision, array $input): array
    {
        $this->db->transaction(function () use ($key, $version, $templateId, $revision, $input) {
            $row = $this->row($key, $version, lock: true, templateId: $templateId);
            self::checkRevision($row, $revision);
            $previous = Input::decode($row->draft) + ['contentFields' => [], 'storageKeys' => []];
            $input += ['contentFields' => self::fieldsById($previous['contentFields']), 'storageKeys' => $previous['storageKeys']];
            $draft = ShowcaseTemplateDraft::normalize($input, $previous['type']);
            $definition = self::definition($draft);
            if ($definition['type'] !== $previous['type']) {
                Input::bad('type', 'template_type_frozen');
            }
            $published = Input::decode($this->releases($row->id)->orderByDesc('revision')->value('definition'));
            if ($published !== []) {
                $published['contentFields'] = self::fieldsById($published['contentFields'] ?? []);
            }
            if ($published !== [] && !ShowcaseTemplateDraft::compatible($draft, $published)) {
                throw new ApiError('template_contract_changed', 409);
            }
            if ($row->draft_source === $draft['source'] && self::sameDefinition($definition, $previous)) {
                return;
            }
            $this->db->table(self::TEMPLATES)->where('id', $row->id)->update([
                'draft_revision' => $revision + 1, 'draft' => Input::json($definition), 'draft_source' => $draft['source'],
            ]);
        }, 3);

        return $this->detail($key, $version, $templateId);
    }

    public function publish(User $actor, string $key, int $version, string $templateId, int $revision): array
    {
        $this->db->transaction(function () use ($actor, $key, $version, $templateId, $revision) {
            $row = $this->row($key, $version, lock: true, templateId: $templateId);
            if ($this->releases($row->id)->where('revision', $revision)->exists()) {
                return;
            }
            self::checkRevision($row, $revision);
            $release = $this->db->table(self::RELEASES)->insertGetId([
                'template_id' => $row->id,
                'revision' => $revision,
                'definition' => $row->draft,
                'source_hash' => hash('sha256', $row->draft_source),
                'source' => $row->draft_source,
                'published_by' => $actor->id,
                'published_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->activate($row->id, (string) $release, $actor);
        }, 3);

        return $this->detail($key, $version, $templateId);
    }

    public function setActive(User $actor, string $key, int $version, string $templateId, ?string $release): array
    {
        $this->db->transaction(function () use ($actor, $key, $version, $templateId, $release) {
            $row = $this->row($key, $version, lock: true, templateId: $templateId);
            if ($release !== null && !$this->releases($row->id)->where('id', $release)->exists()) {
                throw new ApiError('template_release_not_found', 404);
            }
            if ($row->active_release_id !== null ? (string) $row->active_release_id === $release : $release === null) {
                return;
            }
            $this->activate($row->id, $release, $actor);
        }, 3);

        return $this->detail($key, $version, $templateId);
    }

    public function setArchived(string $key, int $version, string $templateId, int $revision, bool $archived): array
    {
        $this->db->transaction(function () use ($key, $version, $templateId, $revision, $archived): void {
            $row = $this->row($key, $version, lock: true, templateId: $templateId);
            if (($row->archived_at !== null) === $archived) {
                return;
            }
            self::checkRevision($row, $revision);
            $this->db->table(self::TEMPLATES)->where('id', $row->id)->update([
                'archived_at' => $archived ? gmdate('Y-m-d H:i:s') : null,
            ]);
        }, 3);

        return $this->detail($key, $version, $templateId);
    }

    public function delete(string $key, int $version, string $templateId, int $revision): void
    {
        $this->db->transaction(function () use ($key, $version, $templateId, $revision): void {
            $row = $this->row($key, $version, lock: true, templateId: $templateId);
            self::checkRevision($row, $revision);
            // Both profile cards and style drafts select a custom contract through an active release.
            if ($this->releases($row->id)->sharedLock()->first(['id'])) {
                throw new ApiError('template_published', 409);
            }
            $this->db->table(self::TEMPLATES)->where('id', $row->id)->delete();
        }, 3);
    }

    public function active(): array
    {
        $latest = [];
        foreach ($this->activeVersions() as $definition) {
            $latest[$definition['key']] ??= $definition;
        }

        return $latest;
    }

    public function activeVersions(?string $key = null): array
    {
        return $this->activeQuery()->when($key !== null, static fn ($query) => $query->where('templates.template_key', $key))
            ->orderBy('templates.template_key')->orderByDesc('templates.contract_version')
            ->get()->map($this->view(...))->all();
    }

    public function findActive(string $key, ?int $version = null, bool $lock = false): ?array
    {
        $query = $this->activeQuery()->where('templates.template_key', $key);
        if ($version !== null) {
            $query->where('templates.contract_version', $version);
        }
        $row = ($lock ? $query->sharedLock() : $query)->orderByDesc('templates.contract_version')->first();

        return $row === null ? null : $this->view($row);
    }

    public function forVersions(array $references, bool $lock = false): array
    {
        $wanted = [];
        foreach ($references as $reference) {
            $key = $reference['targetKey'];
            if (str_starts_with($key, 'custom.')) {
                $wanted[$key][(int) $reference['targetVersion']] = true;
            }
        }
        if ($wanted === []) {
            return [];
        }
        $query = $this->activeQuery()->where(static function (Builder $outer) use ($wanted) {
            foreach ($wanted as $key => $versions) {
                $outer->orWhere(static fn (Builder $query) => $query->where('templates.template_key', $key)
                    ->whereIn('templates.contract_version', array_keys($versions)));
            }
        });
        if ($lock) {
            $query->orderBy('templates.template_key')->orderBy('templates.contract_version')->sharedLock();
        }

        return $query->get()->mapWithKeys(fn ($row) => [$row->template_key.'@'.$row->contract_version => $this->view($row)])->all();
    }

    public function asset(string $hash): Builder
    {
        return $this->db->table(self::RELEASES)->where('source_hash', $hash);
    }

    private function row(string $key, int $version, bool $lock = false, ?string $templateId = null): object
    {
        $query = $this->db->table(self::TEMPLATES)->where(['template_key' => $key, 'contract_version' => $version]);
        $row = ($lock ? $query->lockForUpdate() : $query)->first() ?? throw new ApiError('template_not_found', 404);
        if ($templateId !== null && (string) $row->id !== $templateId) {
            throw new ApiError('template_identity_conflict', 409, '/templateId');
        }

        return $row;
    }

    private function activeQuery(): Builder
    {
        $latestContract = $this->db->table(self::RELEASES)->select('definition')
            ->whereColumn('template_id', 'templates.id')->orderByDesc('revision')->limit(1);
        return $this->db->table(self::TEMPLATES.' as templates')
            ->join(self::RELEASES.' as releases', 'releases.id', '=', 'templates.active_release_id')
            ->select('templates.template_key', 'templates.contract_version', 'templates.archived_at', 'releases.id',
                'releases.definition', 'releases.source_hash')
            ->selectSub($latestContract, 'latest_contract');
    }

    private function releases(int|string $template): Builder
    {
        return $this->db->table(self::RELEASES)->where('template_id', $template);
    }

    private function activate(int|string $template, ?string $release, User $actor): void
    {
        $at = gmdate('Y-m-d H:i:s');
        $this->db->table(self::TEMPLATES)->where('id', $template)->update([
            'active_release_id' => $release, 'activated_by' => $actor->id, 'activated_at' => $at,
        ]);
        $this->history->publish('showcase.template', (string) $template, ['releaseId' => $release], (int) $actor->id, $at);
    }

    private function view(object $row): array
    {
        $definition = Input::decode($row->definition);
        // Restoring an older renderer keeps the latest compatible declarations available.
        $latestContract = Input::decode($row->latest_contract);
        $definition['parts'] = Templates::COMMON_PARTS + $latestContract['parts'];
        $definition['optionsSchema'] = $latestContract['optionsSchema'];
        $definition['contentFields'] = self::fieldsById($latestContract['contentFields'] ?? []);
        $definition['storageKeys'] = $latestContract['storageKeys'] ?? [];

        return [
            'key' => $row->template_key, 'version' => (int) $row->contract_version, 'releaseId' => (string) $row->id,
            'archived' => $row->archived_at !== null,
            'assetUrl' => $this->assetUrl($row->source_hash), 'renderer' => 'showcase',
        ] + $definition;
    }

    private function assetUrl(string $hash): string
    {
        return $this->url->to('api')->route('ext.showcase-template-asset', ['hash' => $hash]);
    }

    private static function checkRevision(object $row, int $revision): void
    {
        if ((int) $row->draft_revision !== $revision) {
            throw new ApiError('template_revision_conflict', 409, '/revision');
        }
    }

    private static function summary(object $row): array
    {
        return [
            'templateId' => (string) $row->id,
            'key' => $row->template_key, 'version' => (int) $row->contract_version,
            'archived' => $row->archived_at !== null,
            'type' => $row->type, 'name' => $row->name, 'draftRevision' => (int) $row->draft_revision,
            'activeReleaseId' => $row->active_release_id === null ? null : (string) $row->active_release_id,
            'activeRevision' => $row->active_revision === null ? null : (int) $row->active_revision,
            'hasReleases' => (bool) $row->has_releases,
            'hasUnpublishedChanges' => (int) $row->active_revision !== (int) $row->draft_revision,
            'activatedAt' => Input::iso($row->activated_at),
            'activatedBy' => $row->activated_by === null ? null : (string) $row->activated_by,
        ];
    }

    private static function definition(array $draft): array
    {
        unset($draft['source']);
        // MySQL JSON objects do not preserve key order. Store the field order as a list.
        $fields = [];
        foreach ($draft['contentFields'] as $id => $field) {
            $fields[] = ['id' => $id] + $field;
        }
        $draft['contentFields'] = $fields;

        return $draft;
    }

    private static function fieldsById(array $stored): array
    {
        $fields = [];
        foreach ($stored as $field) {
            $id = $field['id'];
            unset($field['id']);
            $fields[$id] = $field;
        }

        return $fields;
    }

    private static function sameDefinition(array $current, array $stored): bool
    {
        if (count($current) !== count($stored)) {
            return false;
        }
        foreach ($current as $key => $value) {
            if (!array_key_exists($key, $stored)) {
                return false;
            }
            $previous = $stored[$key];
            if ($value !== $previous && !(is_array($value) && is_array($previous) && self::sameDefinition($value, $previous))) {
                return false;
            }
        }

        return true;
    }
}
