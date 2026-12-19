<?php

declare(strict_types=1);

namespace Local\Ext\Style;

use Flarum\Http\UrlGenerator;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Local\Ext\Attachments\Kind;
use Local\Ext\Attachments\References;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\RestorableDraft;
use Local\Ext\Common\RevisionHistory;
use Local\Ext\Common\Tokens;
use Local\Ext\Profile\CustomPalette;
use Local\Ext\Profile\Templates;
use Local\Ext\Posts\Documents\Types;
use Local\Ext\Posts\PostThemeTarget;
use Local\Ext\Shop\Entitlements;

final readonly class Styles implements RestorableDraft
{
    public const RIGHT = 'style.use';

    public function __construct(private ConnectionInterface $db, private References $references,
        private Entitlements $entitlements, private UrlGenerator $url, private Types $types,
        private StyleTargets $targets, private RevisionHistory $history) {}

    public function restoreState(User $actor, string $subject, array $snapshot, bool $lock): array
    {
        if (!$actor->hasPermission('local-ext.styles.design')) {
            throw new ApiError('permission_denied', 403);
        }
        $row = $this->design($actor, $subject, $lock);
        self::requireEditable($row);
        if (!isset($snapshot['design'])) {
            throw new ApiError('revision_source_unavailable', 409);
        }
        return ['draftRevision' => (int) $row->revision];
    }

    public function restoreDraft(User $actor, string $subject, array $snapshot, array $expected): int
    {
        $source = $snapshot['design'];
        $target = $this->targets->find($source['targetKey'], $source['targetVersion'] ?? null, lock: true)
            ?? throw new ApiError('style_unavailable', 409);
        return $this->save($actor, $subject, $expected['draftRevision'], Design::normalize($source, $target))['revision'];
    }

    public function designs(User $actor, array $params, Tokens $tokens): array
    {
        $state = Input::option($params['state'] ?? 'active', 'state', ['active', 'archived']);
        $type = Input::option($params['type'] ?? 'all', 'type', ['all', 'posts', 'showcase']);
        $search = trim(Input::text($params['q'] ?? '', 'q', 80, true));
        $query = $this->db->table('ext_styles')->where('author_id', $actor->id)
            ->whereNull('archived_at', not: $state === 'archived');
        $name = "JSON_UNQUOTE(JSON_EXTRACT(draft, '$.name'))";
        $target = "JSON_UNQUOTE(JSON_EXTRACT(draft, '$.targetKey'))";
        if ($type !== 'all') {
            $query->whereRaw("$target ".($type === 'posts' ? '=' : '<>').' ?', [PostThemeTarget::KEY]);
        }
        if (preg_match('/^#[1-9][0-9]{0,18}$/D', $search)) {
            $query->where('id', substr($search, 1));
        } elseif ($search !== '') {
            $query->whereRaw("INSTR(LOWER($name), LOWER(?)) > 0", [$search]);
        }
        $query->select('id', 'revision', 'published_version_id', 'archived_at')->selectRaw("$name as name, $target as target_key");
        [$rows, $next] = $tokens->page($query, $params, 'style-designs:'.$actor->id, true);
        return [$rows->map(static fn (object $row) => ['id' => (string) $row->id, 'revision' => (int) $row->revision,
                'publishedVersionId' => $row->published_version_id === null ? null : (string) $row->published_version_id,
                'archived' => $row->archived_at !== null, 'design' => ['name' => $row->name, 'targetKey' => $row->target_key]])->all(), $next];
    }

    public function save(User $actor, ?string $id, int $revision, array $design): array
    {
        return $this->db->transaction(function () use ($actor, $id, $revision, $design) {
            $table = $this->db->table('ext_styles');
            $row = $id === null ? null : $this->design($actor, $id, true);
            $previous = Input::decode($row?->draft ?? null);
            if (str_starts_with($design['targetKey'], 'custom.')) {
                $target = $this->targets->find($design['targetKey'], $design['targetVersion'] ?? null, lock: true);
                if ($target === null || (!empty($target['archived'])
                    && (($previous['targetKey'] ?? null) !== $design['targetKey']
                        || ($previous['targetVersion'] ?? 1) !== ($design['targetVersion'] ?? 1)))) {
                    Input::bad('targetKey', 'style_unavailable');
                }
            }
            if ($row === null) {
                $id = (string) (clone $table)->insertGetId(['author_id' => $actor->id, 'revision' => 1, 'draft' => Input::json($design)]);
            } else {
                self::requireEditable($row);
                if ((int) $row->revision !== $revision) {
                    throw new ApiError('style_revision_conflict');
                }
                (clone $table)->where('id', $id)->update(['revision' => $revision + 1, 'draft' => Input::json($design)]);
            }
            $this->references->replace('style-draft', $id, Kind::Image, self::imageIds($design), (int) $actor->id);

            return self::draft($table->where('id', $id)->first());
        }, 3);
    }

    public function design(User $actor, string $id, bool $lock = false): object
    {
        $query = $this->db->table('ext_styles')->where('id', $id)->where('author_id', $actor->id);
        return ($lock ? $query->lockForUpdate() : $query)->first() ?? throw new ApiError('style_not_found', 404);
    }

    public function canEditDraft(User $actor, string $id): bool
    {
        return $actor->hasPermission('local-ext.styles.design') && $this->db->table('ext_styles')
            ->where('id', $id)->where('author_id', $actor->id)->exists();
    }

    public function draftTarget(User $actor, string $id): ?array
    {
        $row = $this->design($actor, $id, true);
        self::requireEditable($row);
        $design = Input::decode($row->draft);

        $target = $this->targets->find($design['targetKey'], $design['targetVersion'] ?? null, lock: true);
        return !empty($target['archived']) ? null : $target;
    }

    public function setArchived(User $actor, string $id, int $revision, bool $archived): array
    {
        return $this->db->transaction(function () use ($actor, $id, $revision, $archived): array {
            $row = $this->design($actor, $id, true);
            if (($row->archived_at !== null) !== $archived) {
                if ((int) $row->revision !== $revision) {
                    throw new ApiError('style_revision_conflict', 409);
                }
                $this->db->table('ext_styles')->where('id', $id)->update([
                    'archived_at' => $archived ? gmdate('Y-m-d H:i:s') : null,
                ]);
                $row->archived_at = $archived ? gmdate('Y-m-d H:i:s') : null;
            }

            return self::draft($row);
        }, 3);
    }

    public function delete(User $actor, string $id, int $revision): void
    {
        $this->db->transaction(function () use ($actor, $id, $revision): void {
            $row = $this->design($actor, $id, true);
            if ((int) $row->revision !== $revision) {
                throw new ApiError('style_revision_conflict', 409);
            }
            if ($this->db->table('ext_style_versions')->where('style_id', $id)->sharedLock()->first(['id'])) {
                throw new ApiError('style_published', 409);
            }
            if ($this->db->table('ext_shop_products')->where('style_draft_id', $id)->sharedLock()->first(['id'])) {
                throw new ApiError('style_in_use', 409);
            }
            $this->references->replace('style-draft', $id, Kind::Image, [], (int) $actor->id);
            $this->db->table('ext_styles')->where('id', $id)->delete();
        }, 3);
    }

    private static function requireEditable(object $row): void
    {
        if ($row->archived_at !== null) {
            throw new ApiError('style_archived', 409);
        }
    }

    public static function draft(object $row): array
    {
        return ['id' => (string) $row->id, 'revision' => (int) $row->revision,
            'archived' => $row->archived_at !== null,
            'publishedVersionId' => $row->published_version_id === null ? null : (string) $row->published_version_id,
            'design' => Design::openDraft(Input::decode($row->draft))];
    }

    public function publish(User $actor, string $id, int $revision, bool $publishImage = false): array
    {
        return $this->db->transaction(function () use ($actor, $id, $revision, $publishImage) {
            $row = $this->design($actor, $id, true);
            if ((int) $row->revision !== $revision) {
                throw new ApiError('style_revision_conflict');
            }
            $table = $this->db->table('ext_style_versions');
            if ($old = (clone $table)->where('style_id', $id)->where('revision', $revision)
                ->first(['id', 'style_id', 'target_key', 'presentation', 'css'])) {
                $old->author_id = $row->author_id;
                return $this->targets->withRenderers([self::view($old)])[0];
            }
            self::requireEditable($row);
            $design = Design::openDraft(Input::decode($row->draft));
            $view = Design::preview($design, $this->targets->find($design['targetKey'], $design['targetVersion'] ?? null));
            if ($design['targetKey'] === PostThemeTarget::KEY && !isset($design['cssSource'])) {
                $view['thumbnail'] = self::themeThumbnail($view, $design['rules'] ?? []);
            }
            $images = self::imageIds($design);
            if ($design['targetKey'] === PostThemeTarget::KEY && $images !== [] && !$publishImage) {
                Input::bad('publishImage', 'style_image_publication_required');
            }
            $version = (string) (clone $table)->insertGetId(['style_id' => $id, 'revision' => $revision,
                'target_key' => $design['targetKey'], 'target_version' => $view['targetVersion'], 'presentation' => Input::json($view), 'css' => '']);
            $this->references->replace('style-version', $version, Kind::Image, $images, (int) $actor->id);
            $compiled = ['css' => $this->compile($design, $version)];
            $variants = [];
            foreach ($design['variants'] ?? [] as $key => $scope) {
                $variants[$key] = PostThemeSource::compile($scope, $version, $this->imageUrls($scope), $key);
            }
            if ($variants !== []) {
                $compiled['variant_css'] = Input::json($variants);
            }
            (clone $table)->where('id', $version)->update($compiled);
            $this->db->table('ext_styles')->where('id', $id)->update(['published_version_id' => $version]);
            $this->history->publish('style', $id, ['versionId' => $version, 'design' => $design], (int) $actor->id);

            return $this->versions([$version])[$version];
        }, 3);
    }

    public function preview(User $actor, array $design): array
    {
        if (!$this->references->canUseImages(self::imageIds($design), (int) $actor->id)) {
            Input::bad(isset($design['cssSource']) ? 'assets' : 'imageId');
        }

        $target = $this->targets->find($design['targetKey'], $design['targetVersion'] ?? null);
        $preview = Design::preview($design, $target) + ['id' => 'preview', 'css' => $this->compile($design, 'preview')];
        if (isset($target['assetUrl'])) {
            $preview['showcaseTemplate'] = $target;
            $preview['targetType'] = $target['type'];
        }
        if (isset($design['palette'])) {
            $warning = CustomPalette::firstContrastIssue($design['palette'],
                $design['targetKey'] === PostThemeTarget::KEY ? ['heading' => ['surface']] : []);
            if ($warning !== null) {
                $preview['contrastWarning'] = $warning;
            }
        }

        return $preview;
    }

    public function versions(array $ids, bool $includeCss = true, bool $lock = false): array
    {
        if ($ids === []) {
            return [];
        }
        $query = $this->query()->whereIn('versions.id', $ids);
        if ($includeCss) {
            $query->addSelect('versions.css');
        }
        if ($lock) {
            $query->orderBy('versions.id')->sharedLock();
        }

        return $this->targets->withRenderers($query->get()->mapWithKeys(static fn ($row) => [$row->id => self::view($row)])->all(), $lock);
    }

    public function previewVersion(string $id, ?string $variant): ?array
    {
        $query = $this->query()->where('versions.id', $id);
        if ($variant === null) {
            $query->addSelect('versions.css');
        } else {
            $css = $query->getGrammar()->wrap('versions.variant_css');
            $query->where('versions.target_key', PostThemeTarget::KEY)
                ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT($css, ?)) as css", ['$."'.$variant.'"']);
        }
        $row = $query->first();
        if ($row === null || $row->css === null) {
            return null;
        }
        $style = $this->targets->withRenderers([self::view($row)])[0];
        if (isset($style['variants'])) {
            $variants = $style['variants'];
            $available = array_values(array_filter(PostThemeTarget::variantTypes($this->types),
                static fn (array $type) => isset($variants[$type['typeKey']])));
            unset($style['variants']);
            if ($available !== []) {
                $style['variants'] = $available;
            }
            if ($variant !== null) {
                if (!in_array($variant, array_column($available, 'typeKey'), true)) {
                    return null;
                }
                $style['variant'] = $variant;
                $style['layers'] = $variants[$variant]['layers'];
            }
        }

        return $style;
    }

    public function usable(User $owner, array $ids, bool $includeCss = true): array
    {
        if ($ids === [] || $owner->isGuest()) {
            return [];
        }
        $grants = array_fill_keys($this->entitlements->variants($owner, self::RIGHT, $ids), true);
        return array_filter($this->versions($ids, $includeCss), static fn ($version) =>
            (!isset($version['templateOptions']) || isset($version['showcaseTemplate']))
            && (isset($grants[$version['id']]) || $version['authorId'] === (string) $owner->id));
    }

    public function showcaseBindings(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return $this->query(includeDisabled: true)->whereIn('versions.id', $ids)
            ->where('versions.target_key', 'like', 'custom.%')
            ->select('versions.id', 'versions.target_key', 'versions.target_version')->get()
            ->mapWithKeys(static fn ($row) => [$row->id => ['templateKey' => $row->target_key,
                'templateVersion' => (int) $row->target_version]])->all();
    }

    /**
     * @param array<int, string> $versionsByUser
     * @param array<int, array<string, true>> $variantsByVersion
     */
    public function postThemePresentations(array $versionsByUser, array $variantsByVersion = [], bool $includeName = false): array
    {
        if ($versionsByUser === []) {
            return [];
        }
        $now = gmdate('Y-m-d H:i:s');
        $query = $this->query()->where('versions.target_key', PostThemeTarget::KEY)
            ->whereIn('versions.target_version', PostThemeTarget::SUPPORTED_VERSIONS)->whereIn('versions.id', array_unique($versionsByUser))
            ->select('versions.id', 'versions.target_version', 'styles.author_id');
        $presentation = $query->getGrammar()->wrap('versions.presentation');
        $query->selectRaw("JSON_EXTRACT($presentation, '$.layers') as layers");
        if ($includeName) {
            $query->selectRaw("JSON_UNQUOTE(JSON_EXTRACT($presentation, '$.name')) as name");
        }
        if ($variantsByVersion !== []) {
            // Project only the version and type pairs present as first posts in the batch.
            $branches = $bindings = [];
            foreach ($variantsByVersion as $version => $types) {
                $pairs = array_fill(0, count($types), "?, JSON_EXTRACT($presentation, ?)");
                $branches[] = 'WHEN ? THEN JSON_OBJECT('.implode(', ', $pairs).')';
                $bindings[] = $version;
                foreach ($types as $type => $_) {
                    $bindings[] = $type;
                    $bindings[] = '$.variants."'.$type.'"';
                }
            }
            $versionId = $query->getGrammar()->wrap('versions.id');
            $query->selectRaw("CASE $versionId ".implode(' ', $branches).' END as variants', $bindings);
        }
        $versions = $query->get()->keyBy('id');
        $results = $needsGrant = [];
        foreach ($versionsByUser as $user => $version) {
            $row = $versions[$version] ?? null;
            if ($row === null) {
                continue;
            }
            if ((int) $row->author_id === $user) {
                $results[$user] = ['versionId' => $version, 'validUntil' => null];
            } else {
                $needsGrant[$user] = $version;
            }
        }
        foreach ($this->entitlements->expirations(self::RIGHT, $needsGrant, $now) as $user => $expiresAt) {
            $results[$user] = ['versionId' => $needsGrant[$user], 'validUntil' => Input::iso($expiresAt)];
        }
        $presentations = [];
        foreach ($results as &$result) {
            $id = $result['versionId'];
            $row = $versions[$id];
            if ($includeName) {
                $result['name'] = $row->name;
            }
            if ((int) $row->target_version === PostThemeTarget::VERSION) {
                $result += $presentations[$id] ??= ['targetVersion' => PostThemeTarget::VERSION, 'layers' => Input::decode($row->layers)]
                    + (isset($row->variants) ? ['variants' => Input::decode($row->variants)] : []);
            }
        }
        unset($result);

        return $results;
    }

    public function postThemeAvailability(User $buyer, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $versions = $this->query(includeDisabled: true)->where('versions.target_key', PostThemeTarget::KEY)
            ->whereIn('versions.target_version', PostThemeTarget::SUPPORTED_VERSIONS)->whereIn('versions.id', $ids)
            ->select('versions.id', 'versions.enabled', 'styles.author_id')->get();
        $activeIds = $versions->filter(static fn ($version) => $version->enabled
            && (int) $version->author_id !== (int) $buyer->id)->pluck('id')->all();
        $grants = $activeIds === [] ? [] : array_fill_keys($this->entitlements->variants($buyer, self::RIGHT, $activeIds), true);
        $states = array_fill_keys($ids, 'unavailable');
        foreach ($versions as $version) {
            if (!$version->enabled) {
                $states[$version->id] = 'disabled';
            } else {
                $states[$version->id] = (int) $version->author_id === (int) $buyer->id || isset($grants[$version->id])
                    ? 'available' : 'unlicensed';
            }
        }

        return $states;
    }

    public function showcaseAvailability(User $buyer, array $ids): array
    {
        $states = array_fill_keys($ids, 'unavailable');
        $needsGrant = [];
        foreach ($this->versions($ids, includeCss: false) as $id => $style) {
            if (isset($style['templateOptions']) && !isset($style['showcaseTemplate'])) {
                $states[$id] = 'template_unavailable';
            } elseif ((StyleTargets::forStyle($style)['renderer'] ?? null) === 'showcase') {
                if ($style['authorId'] === (string) $buyer->id) {
                    $states[$id] = 'available';
                } else {
                    $states[$id] = 'unlicensed';
                    $needsGrant[] = $id;
                }
            }
        }
        if ($needsGrant !== []) {
            foreach ($this->entitlements->variants($buyer, self::RIGHT, $needsGrant) as $id) {
                $states[$id] = 'available';
            }
        }

        return $states;
    }

    public function options(User $actor, ?string $target = null, ?string $version = null, ?int $limit = 150): array
    {
        $owned = $this->entitlements->variants($actor, self::RIGHT, $version === null ? null : [$version]);
        $targets = $this->optionTargets($target, false);
        $types = array_column($targets, 'type', 'key');
        $query = $this->optionQuery($targets)
            ->where(static fn ($q) => $q->where('styles.author_id', $actor->id)->orWhereIn('versions.id', $owned));

        return $query->when($version !== null, static fn ($q) => $q->where('versions.id', $version))
            ->orderByDesc('versions.id')->when($limit !== null, static fn ($q) => $q->limit($limit))->get()
            ->map(static fn ($row) => self::option($row, $types))->all();
    }

    public function postThemeOptions(User $actor, array $params, ?string $current, Tokens $tokens): array
    {
        $requested = isset($params['version']) ? Input::id($params['version'], 'version') : null;
        $search = trim(Input::text($params['q'] ?? '', 'q', 100, empty: true));
        // Join only this member's versions, combining multiple valid grants with author access.
        $authored = $this->db->table('ext_styles as own')->where('own.author_id', $actor->id)
            ->join('ext_style_versions as v', 'v.style_id', '=', 'own.id')->where('v.target_key', PostThemeTarget::KEY)
            ->select('v.id as version_id')->selectRaw('NULL as entitlement_id');
        $grants = $this->entitlements->active($actor, self::RIGHT)->whereRaw("variant REGEXP '^[1-9][0-9]{0,18}$'")
            ->selectRaw('CAST(variant AS UNSIGNED) as version_id, id as entitlement_id');
        $rights = $this->db->query()->fromSub($authored->unionAll($grants), 'sources')->groupBy('version_id')
            ->select('version_id')->selectRaw('MAX(entitlement_id) as entitlement_id');
        $targets = $this->optionTargets(PostThemeTarget::KEY, false);
        $types = array_column($targets, 'type', 'key');
        $query = $this->optionQuery($targets)->joinSub($rights, 'rights', 'rights.version_id', '=', 'versions.id')
            ->addSelect('rights.entitlement_id');
        if (preg_match('/^#[1-9][0-9]{0,18}$/D', $search)) {
            $query->where('versions.id', substr($search, 1));
        } elseif ($search !== '') {
            $presentation = $query->getGrammar()->wrap('versions.presentation');
            $query->whereRaw("INSTR(LOWER(JSON_UNQUOTE(JSON_EXTRACT($presentation, '$.name'))), LOWER(?)) > 0", [$search]);
        }
        // Rank inside the filtered results. Both pins participate in cursor pagination and page size.
        $id = $query->getGrammar()->wrap('versions.id');
        $query->selectRaw("CASE $id WHEN ? THEN 2 WHEN ? THEN 1 ELSE 0 END AS priority", [$requested, $current]);
        [$rows, $next] = $tokens->page($this->db->query()->fromSub($query, 'themes'), $params + ['current' => $current],
            'post-themes:'.$actor->id, descending: true, time: 'priority');

        return [$rows->map(static fn ($row) => self::option($row, $types)
            + ($row->entitlement_id !== null ? ['entitlementId' => (string) $row->entitlement_id] : []))->all(), $next];
    }

    public function forSale(User $actor, ?string $target, ?string $version, array $params, Tokens $tokens, ?int $contract = null): array
    {
        $targets = $this->optionTargets($target, true);
        if ($version === null) {
            $targets = array_filter($targets, static fn (array $entry) => empty($entry['archived']));
        }
        $types = array_column($targets, 'type', 'key');
        $query = $this->optionQuery($targets)->addSelect('versions.style_id', 'styles.author_id')
            ->when($contract !== null, static fn ($q) => $q->where('versions.target_version', $contract));
        if ($version === null) {
            $query->whereNull('styles.archived_at');
        }
        $search = trim(Input::text($params['q'] ?? '', 'q', 80, empty: true));
        if ($search !== '') {
            $presentation = $query->getGrammar()->wrap('versions.presentation');
            $query->whereRaw("INSTR(LOWER(JSON_UNQUOTE(JSON_EXTRACT($presentation, '$.name'))), LOWER(?)) > 0", [$search]);
        }
        if ($version !== null) {
            $rows = $query->where('versions.id', $version)->limit(1)->get();
            $next = null;
        } else {
            $scope = hash('sha256', Input::json([$target, $contract, $search]));
            [$rows, $next] = $tokens->page($query, $params, 'styles-for-sale:'.$actor->id.':'.$scope, true, 'versions.id');
        }
        $canEdit = $actor->hasPermission('local-ext.styles.design');

        return [$rows->map(static fn ($row) => self::option($row, $types) + [
            'editableStyleId' => $canEdit && (int) $row->author_id === $actor->id ? (string) $row->style_id : null,
        ])->all(), $next];
    }

    public function showcaseCatalogVersions(string $key, ?int $contract, bool $includeFrame): Builder
    {
        $targets = $contract === null ? $this->optionTargets($key, false) : array_filter([$this->targets->find($key, $contract)]);
        if ($includeFrame && $key !== Templates::FRAME) {
            $targets[] = StyleTargets::builtin(Templates::FRAME);
        }
        $targets = array_filter($targets, static fn (array $target) => $target['renderer'] === 'showcase' && empty($target['archived']));

        return $this->optionQuery($targets)->select('versions.id');
    }

    private function optionTargets(?string $target, bool $sale): array
    {
        return array_filter($target === null ? $this->targets->all(allVersions: true) : $this->targets->versions($target), static fn (array $definition) =>
            $target !== null ? $definition['key'] === $target : ($sale || $definition['renderer'] === 'showcase'));
    }

    private function optionQuery(array $targets): Builder
    {
        $query = $this->query()->select('versions.id', 'versions.target_key', 'versions.target_version');
        $presentation = $query->getGrammar()->wrap('versions.presentation');
        $query->selectRaw("JSON_UNQUOTE(JSON_EXTRACT($presentation, '$.name')) as name");
        if ($targets === []) {
            return $query->whereRaw('0 = 1');
        }
        $query->where(static function ($supported) use ($targets): void {
            foreach ($targets as $definition) {
                $supported->orWhere(static fn ($pair) => $pair->where('versions.target_key', $definition['key'])
                    ->whereIn('versions.target_version', $definition['supportedVersions'] ?? [$definition['version']]));
            }
        });

        return $query;
    }

    private static function option(object $row, array $types): array
    {
        return ['id' => (string) $row->id, 'name' => $row->name, 'targetKey' => $row->target_key, 'targetVersion' => (int) $row->target_version]
            + (isset($types[$row->target_key]) ? ['targetType' => $types[$row->target_key]] : []);
    }

    private function query(bool $includeDisabled = false): Builder
    {
        return $this->db->table('ext_style_versions as versions')->join('ext_styles as styles', 'styles.id', '=', 'versions.style_id')
            ->when(!$includeDisabled, static fn ($query) => $query->where('versions.enabled', true))
            ->select('versions.id', 'versions.style_id', 'versions.target_key', 'versions.presentation', 'styles.author_id', 'styles.archived_at');
    }

    private static function view(object $row): array
    {
        $presentation = Input::decode($row->presentation);
        if (isset($presentation['templateOptions'])) {
            $presentation['templateOptions'] = (object) $presentation['templateOptions'];
        }
        if ($row->target_key === PostThemeTarget::KEY && ($presentation['targetVersion'] ?? 1) === 1) {
            $presentation['thumbnail'] ??= self::themeThumbnail($presentation);
        } elseif ($row->target_key === PostThemeTarget::KEY) {
            unset($presentation['thumbnail']);
        }

        return ['id' => (string) $row->id, 'styleId' => (string) $row->style_id,
            'archived' => ($row->archived_at ?? null) !== null,
            'authorId' => isset($row->author_id) ? (string) $row->author_id : null,
            ...$presentation, ...(isset($row->css) ? ['css' => $row->css] : [])];
    }

    private static function themeThumbnail(array $style, array $rules = []): array
    {
        $result = [];
        foreach (['light', 'dark'] as $mode) {
            $frame = [];
            foreach ($rules as $rule) {
                if ($rule['part'] === 'post.frame' && $rule['device'] === 'base' && $rule['state'] === ''
                    && ($rule['mode'] === 'all' || $rule['mode'] === $mode)) {
                    $frame = array_replace($frame, array_intersect_key($rule['style'], array_flip(['background-color', 'background-image', 'border-color'])));
                }
            }
            $palette = $style['palette'][$mode]['colors'] ?? [];
            $result[$mode] = array_filter([
                'frame' => $frame['background-color'] ?? $palette['header'] ?? null,
                'gradient' => $frame['background-image'] ?? null,
                'border' => $frame['border-color'] ?? $palette['border'] ?? null,
                'surface' => $palette['surface'] ?? null,
                'text' => $palette['text'] ?? null,
            ], static fn ($color) => $color !== null);
        }

        return $result;
    }

    private function imageUrl(?string $id): ?string
    {
        return $id === null ? null : $this->url->to('api')->path('ext/attachments/images/'.$id);
    }

    private static function imageIds(array $design): array
    {
        if (!isset($design['cssSource'])) {
            return isset($design['imageId']) ? [$design['imageId']] : [];
        }
        $assets = (array) $design['assets'];
        foreach ($design['variants'] ?? [] as $scope) {
            foreach ((array) $scope['assets'] as $id) {
                $assets[] = $id;
            }
        }

        return array_values(array_unique($assets));
    }

    private function compile(array $design, string $version): string
    {
        return Design::compile($design, $version, $this->imageUrl($design['imageId'] ?? null), $this->imageUrls($design));
    }

    private function imageUrls(array $scope): array
    {
        return array_map($this->imageUrl(...), (array) ($scope['assets'] ?? []));
    }
}
