<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\RestorableDraft;
use Local\Ext\Common\RevisionHistory;
use Local\Ext\Common\RevisionPreview;
use Local\Ext\Invitations\GraduatedCount;
use Local\Ext\Lua\V2\Json;

final readonly class TaskDefinitions implements RestorableDraft, RevisionPreview
{
    public const TASK_GROUPS_SETTING = 'local-ext.task_groups';

    public function __construct(private ConnectionInterface $db, private Registry $registry, private SettingsRepositoryInterface $settings,
        private Dependencies $dependencies, private PinnedPolicy $policies, private RevisionHistory $history) {}

    public function previewRevision(User $actor, string $subject, array $snapshot): array
    {
        Api::authorize($actor, 'tasks.manage');

        return $this->publication($this->revision($subject, $snapshot['revision']));
    }

    public function restoreState(User $actor, string $subject, array $snapshot, bool $lock): array
    {
        Api::authorize($actor, 'tasks.manage');
        if ($lock) {
            $this->dependencies->lock();
        }
        $row = $this->definition($subject, $lock);
        if ($row->archived_at !== null) {
            throw new ApiError('task_definition_archived', 409);
        }
        return ['draftRevision' => (int) $row->draft_revision];
    }

    public function restoreDraft(User $actor, string $subject, array $snapshot, array $expected): int
    {
        $record = $this->revision($subject, $snapshot['revision']);
        $result = $this->saveDraft($actor, ['expectedDraftRevision' => $expected['draftRevision'],
            'draft' => Input::decode($record->definition)], $subject, replace: true);
        return $result['draftRevision'];
    }

    public function taskGroups(): array
    {
        return self::readTaskGroups($this->settings->get(self::TASK_GROUPS_SETTING));
    }

    private function storedTaskGroups(): array
    {
        return self::readTaskGroups($this->db->table('settings')->where('key', self::TASK_GROUPS_SETTING)->value('value'));
    }

    public function changeTaskGroup(User $actor, string $method, ?string $key, array $input): array
    {
        $actor->assertAdmin();

        return $this->db->transaction(function () use ($method, $key, $input): array {
            $this->dependencies->lock();
            $groups = $this->storedTaskGroups();
            if ($method === 'DELETE') {
                Input::fields($input, []);
                if ($key === 'general' || $this->usingTaskGroup($this->db->table('ext_task_definitions'), $key)->exists()) {
                    throw new ApiError('task_group_in_use', 409);
                }
                unset($groups[$key]);
            } else {
                Input::fields($input, ['name', 'position'], ['name']);
                $name = trim(Input::text($input['name'], 'name', 80, true));
                $key ??= 'group-'.Str::uuid();
                if ($method === 'PATCH' && $key !== 'general' && !isset($groups[$key])) {
                    throw new ApiError('task_group_not_found', 404);
                }
                if ($key !== 'general' && $name === '') {
                    Input::bad('name', 'required_field');
                }
                foreach ($groups as $other => $group) {
                    if ($other !== $key && $name !== '' && mb_strtolower($group['name'] ?? '') === mb_strtolower($name)) {
                        throw new ApiError('task_group_name_in_use', 409);
                    }
                }
                $groups[$key] = ['name' => $name !== '' ? $name : null, 'position' => isset($input['position'])
                    ? Input::integer($input['position'], 'position', 0, 1000000) : null];
            }
            $this->settings->set(self::TASK_GROUPS_SETTING, Input::json((object) $groups));

            return ['key' => $key, 'groups' => (object) $groups];
        }, 3);
    }

    public function usingTaskGroup(Builder $definitions, string $key): Builder
    {
        $now = Progress::now();
        $definition = $definitions->getGrammar()->wrap('revisions.definition');
        $group = "COALESCE(JSON_UNQUOTE(JSON_EXTRACT($definition, '$.display.groupKey')), 'general')";
        $live = $this->live('claim', now: $now)->whereRaw("$group = ?", [$key])->select('definitions.id');
        $scheduled = $this->db->table('ext_task_revisions as revisions')->select('revisions.definition_id')
            ->where('revisions.effective_at', '>', str_replace(['T', 'Z'], [' ', ''], $now))->whereRaw("$group = ?", [$key]);

        return $definitions->where('mode', 'claim')->where(static fn (Builder $matches) => $matches
            ->where(static fn (Builder $published) => $published->whereNotNull('published_revision')->where('display_group', $key))
            ->orWhereRaw("COALESCE(JSON_UNQUOTE(JSON_EXTRACT(draft, '$.display.groupKey')), 'general') = ?", [$key])
            ->orWhereIn('id', $live)->orWhereIn('id', $scheduled));
    }

    public static function readTaskGroups(?string $value): array
    {
        $decoded = json_decode($value ?? '{}', true);
        $groups = [];
        foreach (is_array($decoded) ? $decoded : [] as $key => $group) {
            if (!is_string($key) || strlen($key) > 80 || !preg_match('/^[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)*$/D', $key)
                || !is_array($group)) {
                continue;
            }
            $name = is_string($group['name'] ?? null) ? trim($group['name']) : '';
            $position = $group['position'] ?? null;
            $groups[$key] = [
                'name' => $name !== '' && mb_strlen($name) <= 80 ? $name : null,
                'position' => is_int($position) && $position >= 0 && $position <= 1000000 ? $position : null,
            ];
        }

        return $groups;
    }

    public function view(object $row, bool $detail = false): array
    {
        $summary = ['id' => (string) $row->id, 'title' => $row->title ?? Input::decode($row->draft)['title'], 'mode' => $row->mode,
            'state' => ($row->archived_at ?? null) !== null ? 'archived'
                : ($row->published_revision === null ? 'draft' : ($row->enabled ? 'active' : 'disabled')),
            'enabled' => (bool) $row->enabled, 'draftRevision' => (int) $row->draft_revision,
            'definitionRevision' => $row->published_revision === null ? null : (int) $row->published_revision];
        if ($detail) {
            $draft = Input::decode($row->draft);
            $summary['draft'] = self::document($draft);
            $summary['publication'] = $row->published_revision === null ? null : $this->publication(
                $this->revision((string) $row->id, (int) $row->published_revision));
            $summary['currentRevision'] = $this->currentRevision($summary['publication']);
            $summary['termsLocked'] = $summary['publication']['termsLocked'] ?? false;
            $summary['canArchive'] = $summary['state'] !== 'archived' && $this->canArchive($row);
            $references = self::definitionReferences($draft);
            if ($references !== []) {
                $names = $this->db->table('ext_task_definitions')->whereIn('id', array_slice($references, 0, 64))
                    ->select('id')->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(draft, '$.title')) AS title")->pluck('title', 'id');
                $summary['referenceTitles'] = (object) $names->all();
            }
        }

        return $summary;
    }

    public function definition(string $id, bool $lock = false): object
    {
        $query = $this->db->table('ext_task_definitions')->where('id', $id);

        return ($lock ? $query->lockForUpdate() : $query)->first() ?? throw new ApiError('definition_not_found', 404);
    }

    public function live(string $mode, ?string $period = null, ?string $now = null, bool $lock = false): Builder
    {
        $query = $this->db->table('ext_task_definitions as definitions')->join('ext_task_revisions as revisions',
            'revisions.definition_id', '=', 'definitions.id')->where('definitions.mode', $mode)
            ->select('definitions.id', 'definitions.mode', 'definitions.enabled', 'definitions.display_group', 'definitions.display_position',
                'revisions.revision as published_revision', 'revisions.definition as snapshot',
                'revisions.publisher_id', 'revisions.published_at', 'revisions.policy_snapshot');
        if ($mode === 'award') {
            return $query->whereColumn('revisions.revision', 'definitions.published_revision');
        }

        return $query->where('revisions.revision', '=', static function ($eligible) use ($period, $now, $lock): void {
            $eligible->from('ext_task_revisions as eligible')->select('eligible.revision')
                ->whereColumn('eligible.definition_id', 'definitions.id')->where(function ($active) use ($period, $now): void {
                    if ($period === null) {
                        $active->whereNull('eligible.effective_at')->orWhere('eligible.effective_at', '<=',
                            str_replace(['T', 'Z'], [' ', ''], $now ?? Progress::now()));
                    } else {
                        $active->whereNull('eligible.effective_period_key')->orWhere('eligible.effective_period_key', '<=', $period);
                    }
                })->orderByDesc('eligible.revision')->limit(1);
            if ($lock) {
                $eligible->sharedLock();
            }
        });
    }

    public function published(string $id, string $mode, bool $lock = false, ?string $period = null, ?string $now = null): object
    {
        if ($lock) {
            $this->db->table('ext_task_definitions')->where('id', $id)->sharedLock()->first();
        }
        $query = $this->live($mode, $period, $now, $lock)->where('definitions.id', $id);

        return ($lock ? $query->sharedLock() : $query)->first() ?? throw new ApiError('definition_not_found', 404);
    }

    public function revision(string $id, int $revision): object
    {
        return $this->db->table('ext_task_revisions')->where(['definition_id' => $id, 'revision' => $revision])->first()
            ?? throw new ApiError('definition_not_found', 404);
    }

    public function saveDraft(User $actor, array $input, ?string $id, bool $replace = false): array
    {
        Api::authorize($actor, 'tasks.manage');

        return $this->db->transaction(function () use ($actor, $input, $id, $replace): array {
            if ($id === null || isset($input['draft'])) {
                $this->dependencies->lock();
            }
            $old = $id === null ? null : $this->definition($id, true);
            if ($old) {
                Input::fields($input, ['expectedDraftRevision', 'draft', 'enabled'], ['expectedDraftRevision']);
                $this->requireCurrent($old, Input::integer($input['expectedDraftRevision'], 'expectedDraftRevision'));
            }
            $enabled = array_key_exists('enabled', $input) ? Input::flag($input['enabled'], 'enabled') : ($old ? (bool) $old->enabled : true);
            if ($old) {
                $draft = Input::decode($old->draft);
                if (array_key_exists('draft', $input)) {
                    $source = Input::object($input['draft'], 'draft');
                    $draft = $this->normalize($replace ? $source : array_replace($draft, $source));
                }
                $this->stable($old, $draft);
            } else {
                unset($input['enabled']);
                $draft = $this->normalize($input);
            }
            if (($old?->archived_at ?? null) !== null) {
                throw new ApiError('task_definition_archived', 409);
            }
            $this->validateNewChoices($draft, $old ? Input::decode($old->draft) : []);
            $values = ['mode' => $draft['mode'], 'enabled' => $enabled,
                'draft_revision' => $old ? $old->draft_revision + 1 : 1, 'draft' => Input::json(self::document($draft))];
            $table = $this->db->table('ext_task_definitions');
            if ($old) {
                $table->where('id', $id)->update($values);
                if (!$old->enabled && $enabled && $old->published_revision !== null) {
                    $published = $this->revision($id, (int) $old->published_revision);
                    $active = Input::decode($published->definition);
                    if ($active['mode'] === 'claim' || $active['autoEvaluate']) {
                        $this->db->table('ext_achievement_scans')->updateOrInsert(['achievement_id' => $id], [
                            'definition_revision' => $old->published_revision, 'after_user_id' => 0, 'scan_period' => null, 'next_due_at' => null, 'due_at' => gmdate('Y-m-d H:i:s'),
                        ]);
                    }
                }
            } else {
                $id = (string) $table->insertGetId($values + ['creator_id' => $actor->id]);
            }

            return $this->view($this->definition($id), true);
        }, 3);
    }

    public function publish(User $actor, string $id, int $revision): array
    {
        Api::authorize($actor, 'tasks.manage');

        return $this->db->transaction(function () use ($actor, $id, $revision): array {
            $this->policies->lockControls();
            $this->dependencies->lock();
            $row = $this->definition($id, true);
            $key = ['definition_id' => $id, 'revision' => $revision];
            if ($existing = $this->db->table('ext_task_revisions')->where($key)->first()) {
                return [$this->publication($existing), false, $row->archived_at === null && $this->canArchive($row)];
            }
            $this->requireCurrent($row, $revision);
            if ($row->archived_at !== null) {
                throw new ApiError('task_definition_archived', 409);
            }
            $draft = $this->normalize(Input::decode($row->draft));
            foreach ($draft['rewards'] as $index => $binding) {
                $provider = $this->registry->require('rewards', $binding['typeKey'], $binding['typeVersion'])['provider'];
                $provider->authorizeFunding($actor, (array) $binding['params'], $draft['fundingAccountId']);
                if ($provider instanceof SnapshotReward) {
                    $draft['rewards'][$index]['params'] = (object) $provider->snapshot((array) $binding['params']);
                }
            }
            $this->stable($row, $draft);
            $snapshot = $key + ['definition' => Input::json(self::document($draft)), 'published_at' => gmdate('Y-m-d H:i:s'), 'publisher_id' => $actor->id];
            if ($draft['mode'] === 'claim') {
                $now = Input::iso($snapshot['published_at']);
                $effective = $draft['startsAt'] !== null && $draft['startsAt'] > $now ? $draft['startsAt'] : $now;
                $active = $row->published_revision === null ? null : $this->published($id, 'claim', now: $now);
                $visibleAt = $now;
                if ($active && $draft['period'] !== 'lifetime') {
                    $previous = Input::decode($active->snapshot);
                    $openPeriod = $previous['startsAt'] === null || $previous['startsAt'] <= $now;
                    if ($openPeriod) {
                        $effective = max($effective, TaskPeriod::utc(TaskPeriod::at($draft, $now)[3]));
                        $visibleAt = $effective;
                    }
                }
                $snapshot['effective_period_key'] = TaskPeriod::at($draft, $effective)[0];
                $snapshot['effective_at'] = str_replace(['T', 'Z'], [' ', ''], $visibleAt);
            }
            $this->dependencies->publish($actor, $id, $revision, $draft, $snapshot['effective_at'] ?? $snapshot['published_at']);
            if ($draft['condition']['typeKey'] === 'lua.policy' && $draft['condition']['typeVersion'] === 2) {
                $snapshot['policy_snapshot'] = Input::json($this->policies->snapshot($id, $draft['mode'], (array) $draft['condition']['params']));
            }
            $this->db->table('ext_task_revisions')->insert($snapshot);
            $this->history->publish($draft['mode'] === 'award' ? 'achievement.definition' : 'task.definition',
                $id, ['revision' => $revision], (int) $actor->id, $snapshot['published_at']);
            $this->db->table('ext_task_definitions')->where('id', $id)->update(['published_revision' => $revision, 'draft' => $snapshot['definition'],
                'display_group' => $draft['display']['groupKey'] ?? 'general', 'display_position' => $draft['display']['position'] ?? 0]);
            if ($draft['mode'] === 'claim' || $draft['autoEvaluate']) {
                $this->db->table('ext_achievement_scans')->updateOrInsert(['achievement_id' => $id], [
                    'definition_revision' => $revision, 'after_user_id' => 0, 'scan_period' => null, 'next_due_at' => null, 'due_at' => gmdate('Y-m-d H:i:s'),
                ]);
            } else {
                $this->db->table('ext_achievement_scans')->where('achievement_id', $id)->delete();
            }

            $row->published_revision = $revision;

            return [$this->publication((object) $snapshot), true, $this->canArchive($row)];
        }, 3);
    }

    private static function definitionReferences(array $draft): array
    {
        $references = [];
        foreach (isset($draft['condition']) ? DomainCondition::sources($draft['condition']) : [] as [$kind, $id]) {
            if (in_array($kind, ['task', 'achievement', GraduatedCount::DEPENDENCY], true)) {
                $references[] = (string) $id;
            }
        }
        if (isset($draft['display']['parentId'])) {
            $references[] = (string) $draft['display']['parentId'];
        }

        return array_values(array_unique($references));
    }

    private function validateNewChoices(array $draft, array $old): void
    {
        $group = $draft['display']['groupKey'] ?? 'general';
        if ($draft['mode'] === 'claim' && $group !== 'general' && $group !== ($old['display']['groupKey'] ?? 'general')
            && !isset($this->storedTaskGroups()[$group])) {
            throw new ApiError('task_group_not_found', 409);
        }
        $new = array_diff(self::definitionReferences($draft), self::definitionReferences($old));
        if ($new !== [] && $this->db->table('ext_task_definitions')->whereIn('id', $new)->whereNull('archived_at')->count() !== count($new)) {
            throw new ApiError('invalid_condition_source', 409);
        }
    }

    private function canArchive(object $row): bool
    {
        if ($row->published_revision === null) {
            return false;
        }
        if (!$row->enabled) {
            return true;
        }
        $now = Progress::now();
        $active = $this->live($row->mode, now: $now)->where('definitions.id', $row->id)->first();
        $end = Input::decode($active?->snapshot)['endsAt'] ?? null;
        if ($end === null || $end > $now) {
            return false;
        }

        return $row->mode === 'award' || !$this->db->table('ext_task_revisions')->where('definition_id', $row->id)
            ->where('effective_at', '>', gmdate('Y-m-d H:i:s'))
            ->whereRaw("COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(definition, '$.endsAt')), 'null'), '9999-12-31T23:59:59Z') > ?", [$now])->exists();
    }

    public function archive(string $id, int $expectedRevision, bool $archived): array
    {
        return $this->db->transaction(function () use ($id, $expectedRevision, $archived): array {
            $this->dependencies->lock();
            $row = $this->definition($id, true);
            $this->requireCurrent($row, $expectedRevision);
            if (($row->archived_at !== null) !== $archived) {
                if ($archived && !$this->canArchive($row)) {
                    throw new ApiError('task_archive_requires_closed', 409);
                }
                $row->archived_at = $archived ? gmdate('Y-m-d H:i:s') : null;
                $this->db->table('ext_task_definitions')->where('id', $id)->update(['archived_at' => $row->archived_at]);
            }

            return $this->view($row, true);
        }, 3);
    }

    public function deleteDraft(string $id, int $expectedRevision): void
    {
        $this->db->transaction(function () use ($id, $expectedRevision): void {
            $this->dependencies->lock();
            $row = $this->definition($id, true);
            $this->requireCurrent($row, $expectedRevision);
            if ($row->published_revision !== null || $this->db->table('ext_task_revisions')->where('definition_id', $id)->exists()) {
                throw new ApiError('task_definition_published', 409);
            }
            $candidates = $this->db->table('ext_task_definitions')->where('id', '!=', $id)
                ->whereRaw("JSON_SEARCH(draft, 'one', ?, NULL, '$.condition', '$.display.parentId') IS NOT NULL", [$id])
                ->lazyById(100, 'id');
            foreach ($candidates as $candidate) {
                if (in_array($id, self::definitionReferences(Input::decode($candidate->draft)), true)) {
                    throw new ApiError('task_definition_in_use', 409, meta: ['definitionId' => (string) $candidate->id]);
                }
            }
            $this->db->table('ext_task_definitions')->where('id', $id)->delete();
        }, 3);
    }

    public function requireCurrent(object $row, int $revision): void
    {
        if ((int) $row->draft_revision !== $revision) {
            throw new ApiError('revision_conflict', 409, meta: ['currentRevision' => (int) $row->draft_revision]);
        }
    }

    public function rewardLabels(array $rewards): array
    {
        return array_map(function (array $reward): array {
            $definition = $this->registry->find('rewards', $reward['typeKey'], $reward['typeVersion'])['definition'] ?? [];

            return ['typeKey' => $reward['typeKey'], 'label' => $definition['label'] ?? $reward['typeKey'],
                ...array_intersect_key((array) $reward['params'], array_flip($definition['publicParams'] ?? []))];
        }, $rewards);
    }

    private function stable(object $row, array $draft): void
    {
        if ($draft['mode'] !== $row->mode) {
            Input::bad('mode');
        }
        if ($row->published_revision !== null) {
            $published = Input::decode($this->revision((string) $row->id, (int) $row->published_revision)->definition);
            if ($draft['period'] !== $published['period'] || $draft['timeZone'] !== $published['timeZone']) {
                throw new ApiError('period_locked');
            }
            if ($draft['mode'] === 'claim' && $draft['participation'] !== $published['participation']) {
                throw new ApiError('participation_locked');
            }
            if ($draft['period'] === 'lifetime' && $draft['mode'] === 'claim') {
                $terms = array_flip(['participation', 'condition', 'startsAt', 'endsAt', 'rewards', 'fundingAccountId', 'claimGraceSeconds']);
                $proposed = Input::decode(Input::json(array_intersect_key($draft, $terms)));
                if (self::termsLocked($published)
                    && Json::digest($proposed) !== Json::digest(array_intersect_key($published, $terms))) {
                    throw new ApiError('task_terms_locked');
                }
            }
        }
    }

    private static function termsLocked(array $published): bool
    {
        return $published['period'] === 'lifetime' && $published['mode'] === 'claim'
            && ($published['startsAt'] === null || $published['startsAt'] <= Progress::now());
    }

    private function normalize(array $draft): array
    {
        Input::fields($draft, ['title', 'description', 'mode', 'period', 'condition', 'rewards', 'startsAt', 'endsAt',
            'timeZone', 'fundingAccountId', 'autoEvaluate', 'participation', 'claimGraceSeconds', 'display'], ['title', 'mode', 'period', 'condition']);
        $mode = Input::option($draft['mode'], 'mode', ['claim', 'award']);
        $period = Input::option($draft['period'], 'period', $mode === 'claim' ? ['day', 'week', 'month', 'lifetime'] : ['lifetime']);
        $starts = Input::time($draft['startsAt'] ?? null, 'startsAt');
        $ends = Input::time($draft['endsAt'] ?? null, 'endsAt');
        if ($starts !== null && $ends !== null && $starts >= $ends) {
            Input::bad('endsAt');
        }
        $tz = $draft['timeZone'] ?? $this->settings->get('timezone', 'UTC');
        if (!in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
            Input::bad('timeZone');
        }
        if ($mode === 'claim' && array_key_exists('autoEvaluate', $draft)) {
            Input::bad('autoEvaluate');
        }
        $participation = [];
        if ($mode === 'claim') {
            $participation = [
                'participation' => Input::option($draft['participation'] ?? 'automatic', 'participation', ['automatic', 'opt_in']),
                'claimGraceSeconds' => Input::integer($draft['claimGraceSeconds'] ?? 0, 'claimGraceSeconds', 0),
            ];
        } elseif (isset($draft['participation']) || isset($draft['claimGraceSeconds'])) {
            Input::bad('participation');
        }
        $funding = $draft['fundingAccountId'] ?? null;
        if ($funding !== null && !User::query()->whereKey(Input::id($funding, 'fundingAccountId'))->exists()) {
            Input::bad('fundingAccountId');
        }

        $display = [];
        if (isset($draft['display'])) {
            $value = Input::object($draft['display'], 'display');
            Input::fields($value, $mode === 'award' ? ['groupKey', 'parentId', 'position', 'iconKey'] : ['groupKey', 'position'], ['groupKey']);
            $display['display'] = [
                'groupKey' => $mode === 'claim' && $value['groupKey'] === '' ? 'general'
                    : Input::typeKey(Input::text($value['groupKey'], 'display/groupKey', 80), 'display/groupKey'),
                'position' => Input::integer($value['position'] ?? 0, 'display/position', 0, 1000000),
            ];
            if ($mode === 'award') {
                $display['display'] += [
                    'parentId' => isset($value['parentId']) ? Input::id($value['parentId'], 'display/parentId') : null,
                    'iconKey' => isset($value['iconKey']) ? Input::option($value['iconKey'], 'display/iconKey', ['award', 'star', 'trophy', 'medal', 'pen']) : null,
                ];
            }
        }

        return ['title' => Input::text($draft['title'], 'title', 200),
            'description' => Input::text($draft['description'] ?? '', 'description', 10000, true), 'mode' => $mode, 'period' => $period,
            'timeZone' => $tz, 'startsAt' => $starts, 'endsAt' => $ends, 'fundingAccountId' => $funding,
            'condition' => DomainCondition::normalize($this->registry, Input::object($draft['condition'], 'condition')),
            'rewards' => array_map(fn ($reward) => $this->registry->normalize('rewards', Input::object($reward, 'rewards')),
                Input::list($draft['rewards'] ?? [], 'rewards', 24)),
            ...$participation, ...$display, ...($mode === 'award' ? ['autoEvaluate' => Input::flag($draft['autoEvaluate'] ?? false, 'autoEvaluate')] : [])];
    }

    private static function document(array $draft): array
    {
        $draft['condition']['params'] = (object) $draft['condition']['params'];
        foreach ($draft['rewards'] as &$reward) {
            $reward['params'] = (object) $reward['params'];
        }

        return $draft;
    }

    public function currentRevision(?array $publication): ?int
    {
        if ($publication === null || $publication['effectiveAt'] <= Progress::now()) {
            return $publication['definitionRevision'] ?? null;
        }

        return (int) $this->published($publication['definitionId'], 'claim')->published_revision;
    }

    private function publication(object $row): array
    {
        $definition = Input::decode($row->definition);

        return ['definitionId' => (string) $row->definition_id, 'definitionRevision' => (int) $row->revision,
            'publishedAt' => Input::iso($row->published_at),
            'effectiveAt' => Input::iso($row->effective_at ?? $row->published_at),
            'effectivePeriodKey' => $row->effective_period_key ?? null,
            'definition' => self::document($definition), 'termsLocked' => self::termsLocked($definition),
            'policy' => !isset($row->policy_snapshot) ? null : array_intersect_key(Input::decode($row->policy_snapshot),
                array_flip(['binding', 'script', 'version', 'source_digest']))];
    }
}
