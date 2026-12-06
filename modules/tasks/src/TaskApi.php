<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\Tokens;
use Local\Ext\Wallet\Ledger;

final class TaskApi extends Api
{
    private const GROUP_PREVIEW_SIZE = 3;
    private const GROUP_PREVIEW_LIMIT = 12;

    public function __construct(private readonly ConnectionInterface $db, private readonly Registry $registry,
        private readonly TaskDefinitions $definitions, private readonly Progress $progress, private readonly Achievements $achievements,
        private readonly Tokens $tokens, private readonly Rechecks $rechecks, private readonly Ledger $ledger,
        private readonly ConditionPresentation $presentation) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        $id = isset($route['id']) ? Input::id($route['id'], 'id') : null;
        $action = $route['action'] ?? null;
        if (isset($route['admin'])) {
            return $this->management($actor, $method, $route['resource'], $id, $action, $route, $query, $body);
        }
        $actor->assertCan('viewForum');
        if ($action === 'pending-claims') {
            self::authorize($actor);
            Input::fields($query, ['limit', 'cursor']);

            [$items, $next] = $this->pendingClaims($actor, $query);

            return $this->response($items, meta: ['nextCursor' => $next, 'currencies' => $this->rewardCurrencies($items)]);
        }
        if ($action === 'check') {
            Input::fields($body, ['periodKey']);

            return $this->response($this->progress->check($actor, $id, isset($body['periodKey']) ? Input::text($body['periodKey'], 'periodKey', 32) : null));
        }
        if ($action !== null) {
            Input::fields($body, ['periodKey', 'definitionRevision'], ['periodKey', 'definitionRevision']);
            $period = Input::text($body['periodKey'], 'periodKey', 32);
            $revision = Input::integer($body['definitionRevision'], 'definitionRevision');
            [$record, $created] = match ($action) {
                'participations' => $this->progress->participate($actor, $id, $period, $revision),
                'completions' => $this->progress->complete($actor, $id, $period, $revision),
                'claims' => $this->progress->claim($actor, $id, $period, $revision),
            };

            return $this->response($record, $created ? 201 : 200);
        }
        $mode = $route['resource'] === 'tasks' ? 'claim' : 'award';
        if ($id !== null) {
            Input::fields($query, $mode === 'award' ? ['subjectId', 'withProgress'] : ['periodKey', 'withProgress']);
            $withProgress = Input::option($query['withProgress'] ?? '0', 'withProgress', ['0', '1']) === '1';
            if ($mode === 'claim') {
                $task = $this->progress->taskDetail($actor, $id,
                    isset($query['periodKey']) ? Input::text($query['periodKey'], 'periodKey', 32) : null, $withProgress);
                $check = $task['check'] ?? null;
                unset($task['check']);

                return $this->response($task, meta: ['currencies' => $this->rewardCurrencies([$task]), ...($withProgress ? ['check' => $check] : [])]);
            }
            $subject = null;
            if (isset($query['subjectId'])) {
                self::authorize($actor, 'achievements.award');
                $subject = Input::id($query['subjectId'], 'subjectId');
                if (!User::query()->whereVisibleTo($actor)->whereKey($subject)->exists()) {
                    throw new ApiError('subject_not_found', 404);
                }
            }

            $published = $this->definitions->published($id, $mode);
            $snapshot = Input::decode($published->snapshot);
            $now = Progress::now();
            $achievement = $this->progress->views([$published], $actor, $mode, $subject, asOf: $now)[0];
            $batch = null;
            $availability = $achievement['availability'];
            if ($withProgress && $subject === null && !$actor->isGuest() && ($availability === 'open'
                || ($availability === 'closed' && Progress::canRecheckHistory($snapshot['condition'])))) {
                [$period, $window] = TaskPeriod::at($snapshot, $now);
                $batch = new ConditionBatch($actor, [(string) $actor->id], $id, $mode, [], $period, $window, $now,
                    formal: false, timeZone: $snapshot['timeZone']);
            }
            $condition = $this->presentation->details($snapshot['condition'], achievement: true, check: $batch);
            $achievement['condition'] = $condition;
            if (isset($achievement['display']['parentId'])) {
                $parent = $this->definitions->live('award')->where('definitions.id', $achievement['display']['parentId'])
                    ->where('definitions.display_group', $achievement['display']['groupKey'])->first();
                if ($parent !== null) {
                    $achievement['parent'] = ['id' => (string) $parent->id, 'title' => Input::decode($parent->snapshot)['title']];
                }
            }

            $meta = ['currencies' => $this->rewardCurrencies([$achievement])];
            if ($withProgress) {
                $meta['check'] = $batch === null ? null : ['state' => $condition['state'], 'progress' => $condition['progress'] ?? null,
                    'autoEvaluate' => (bool) ($snapshot['autoEvaluate'] ?? false)];
            }

            return $this->response($achievement, meta: $meta);
        }
        Input::fields($query, $mode === 'claim' ? ['availability', 'limit', 'cursor', 'includePending', 'grouped', 'groupKey']
            : ['groupKey', 'limit', 'cursor', 'awardState']);
        $includePending = Input::option($query['includePending'] ?? '0', 'includePending', ['0', '1']) === '1' && !$actor->isGuest();
        unset($query['includePending']);
        $grouped = Input::option($query['grouped'] ?? '0', 'grouped', ['0', '1']) === '1';
        unset($query['grouped']);
        if ($grouped) {
            Input::fields($query, ['availability']);
        }
        $now = Progress::now();
        $list = $this->definitions->live($mode, now: $now);
        if (isset($query['availability'])) {
            $status = Input::option($query['availability'], 'availability', ['open', 'upcoming', 'closed', 'disabled']);
            $definition = $list->getGrammar()->wrap('revisions.definition');
            $start = "NULLIF(JSON_UNQUOTE(JSON_EXTRACT($definition, '$.startsAt')), 'null')";
            $end = "NULLIF(JSON_UNQUOTE(JSON_EXTRACT($definition, '$.endsAt')), 'null')";
            $list->where('definitions.enabled', $status !== 'disabled');
            match ($status) {
                'upcoming' => $list->whereRaw("$start > ?", [$now]),
                'closed' => $list->whereRaw("$end <= ?", [$now]),
                'open' => $list->whereRaw("($start IS NULL OR $start <= ?) AND ($end IS NULL OR $end > ?)", [$now, $now]),
                default => null,
            };
        }
        $meta = [];
        $orderByPosition = $mode === 'award';
        if ($mode === 'award') {
            $groups = (clone $list)->select('definitions.display_group')->distinct()
                ->orderBy('definitions.display_group')->pluck('display_group')->all();
            $group = isset($query['groupKey']) ? Input::typeKey($query['groupKey'])
                : (in_array('general', $groups, true) ? 'general' : ($groups[0] ?? null));
            if ($group !== null) {
                $list->where('definitions.display_group', $group);
                $query['groupKey'] = $group;
            }
            $meta += ['groups' => $groups, 'groupKey' => $group];
            if (isset($query['awardState'])) {
                self::authorize($actor);
                $unearned = Input::option($query['awardState'], 'awardState', ['earned', 'unearned']) === 'unearned';
                $list->whereExists(static fn ($awards) => $awards->selectRaw('1')->from('ext_achievement_awards as earned')
                    ->whereColumn('earned.achievement_id', 'definitions.id')->where('earned.user_id', $actor->id)
                    ->where('earned.status', 'awarded'), 'and', $unearned);
            }
        } elseif (isset($query['groupKey'])) {
            $group = self::taskGroupKey($query['groupKey']);
            $list->where('definitions.display_group', $group);
            $meta['groupKey'] = $group;
            $orderByPosition = true;
        }
        if ($grouped) {
            [$rows, $meta['groups']] = $this->taskGroupPreviews($list);
            $next = null;
        } else {
            [$rows, $next] = $this->tokens->page($list, $query, 'definitions:'.$mode.':'.$actor->id, column: 'definitions.id',
                time: $orderByPosition ? 'display_position' : null);
        }
        $items = $this->progress->views($rows, $actor, $mode, asOf: $now);

        $pending = [];
        if ($includePending) {
            [$pending, $pendingNext] = $this->pendingClaims($actor, ['limit' => '3']);
            $meta['pendingClaims'] = ['data' => $pending, 'nextCursor' => $pendingNext];
        }

        return $this->response($items, meta: $meta + ['nextCursor' => $next, 'currencies' => $this->rewardCurrencies([...$items, ...$pending])]);
    }

    private function taskGroupPreviews(Builder $list): array
    {
        $counts = (clone $list)->select('definitions.display_group')->selectRaw('COUNT(*) AS total')
            ->groupBy('definitions.display_group')->pluck('total', 'display_group')->all();
        if ($counts === []) {
            return [[], []];
        }
        $settings = $this->definitions->taskGroups();
        $keys = array_keys($counts);
        usort($keys, static fn (string $left, string $right): int =>
            [$settings[$left]['position'] ?? PHP_INT_MAX, $left] <=> [$settings[$right]['position'] ?? PHP_INT_MAX, $right]);
        $previewKeys = array_slice($keys, 0, self::GROUP_PREVIEW_LIMIT);
        $grammar = $list->getGrammar();
        $groupColumn = $grammar->wrap('definitions.display_group');
        $positionColumn = $grammar->wrap('definitions.display_position');
        $idColumn = $grammar->wrap('definitions.id');

        // Rank lightweight IDs before reading the published snapshots and member records.
        $ranked = (clone $list)->select('definitions.id')
            ->selectRaw("ROW_NUMBER() OVER (PARTITION BY $groupColumn ORDER BY $positionColumn, $idColumn) AS group_row")
            ->whereIn('definitions.display_group', $previewKeys);
        $ids = $this->db->query()->fromSub($ranked, 'ranked_tasks')->where('group_row', '<=', self::GROUP_PREVIEW_SIZE)->select('id');
        $rows = $list->whereIn('definitions.id', $ids)->orderBy('definitions.display_position')->orderBy('definitions.id')->get();
        $previewed = array_fill_keys($previewKeys, true);
        $groups = array_map(static fn (string $key): array => [
            'key' => $key, 'hasMore' => !isset($previewed[$key]) || $counts[$key] > self::GROUP_PREVIEW_SIZE,
        ], $keys);

        return [$rows, $groups];
    }

    private static function taskGroupKey(mixed $value): string
    {
        return Input::typeKey(Input::text($value, 'groupKey', 80), 'groupKey');
    }

    private function pendingClaims(User $actor, array $query): array
    {
        $grammar = $this->db->getQueryGrammar();
        $terms = $grammar->wrap('revisions.definition');
        $window = $grammar->wrap('completions.fact_window');
        $until = "STR_TO_DATE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT($window, '$.until')), 'null'), '%Y-%m-%dT%H:%i:%sZ')";
        $grace = "CAST(JSON_UNQUOTE(JSON_EXTRACT($terms, '$.claimGraceSeconds')) AS UNSIGNED)";
        $now = Progress::now();
        $pending = $this->db->table('ext_task_completions as completions')
            ->join('ext_task_definitions as definitions', 'definitions.id', '=', 'completions.task_id')
            ->join('ext_task_revisions as revisions', static fn ($join) => $join
                ->on('revisions.definition_id', '=', 'completions.task_id')->on('revisions.revision', '=', 'completions.definition_revision'))
            ->leftJoin('ext_task_claims as claims', static fn ($join) => $join
                ->on('claims.user_id', '=', 'completions.user_id')->on('claims.task_id', '=', 'completions.task_id')
                ->on('claims.period_key', '=', 'completions.period_key'))
            ->where('completions.user_id', $actor->id)->where('definitions.mode', 'claim')->whereNull('claims.id')
            ->whereRaw("JSON_LENGTH($terms, '$.rewards') > 0")
            ->select('completions.id', 'completions.task_id', 'completions.period_key', 'completions.definition_revision',
                'completions.fact_window', 'revisions.definition')
            ->selectRaw("COALESCE(DATE_ADD($until, INTERVAL $grace SECOND), '9999-12-31 23:59:59') AS deadline_sort");
        $pending = $this->db->query()->fromSub($pending, 'pending')
            ->where('deadline_sort', '>', gmdate('Y-m-d H:i:s', strtotime($now)));
        [$rows, $next] = $this->tokens->page($pending, $query, 'pending-claims:'.$actor->id, time: 'deadline_sort');
        $items = [];
        foreach ($rows as $row) {
            $definition = Input::decode($row->definition);
            $items[] = ['id' => (string) $row->id, 'taskId' => (string) $row->task_id, 'title' => $definition['title'],
                'periodKey' => $row->period_key, 'definitionRevision' => (int) $row->definition_revision,
                'timeZone' => $definition['timeZone'], 'claimUntil' => TaskPeriod::deadline($definition, Input::decode($row->fact_window)),
                'rewards' => $this->definitions->rewardLabels($definition['rewards'])];
        }

        return [$items, $next];
    }

    private function rewardCurrencies(array $items): object
    {
        $currencyIds = [];
        foreach ($items as $item) {
            foreach ($item['rewards'] as $reward) {
                $currencyIds[] = $reward['currencyId'] ?? null;
            }
        }

        return $this->ledger->currencyMetadata($currencyIds);
    }

    private function management(User $actor, string $method, string $resource, ?string $id, ?string $action, array $route,
        array $query, array $body): JsonResponse
    {
        if ($resource === 'achievements') {
            if ($method === 'POST') {
                Input::fields($body, ['subjectId', 'reason'], ['subjectId', 'reason']);
                [$award, $created] = $this->achievements->award($actor, $id, Input::id($body['subjectId'], 'subjectId'),
                    trim(Input::text($body['reason'], 'reason', 1000)));

                return $this->response($award, $created ? 201 : 200);
            }
            Input::fields($body, ['expectedRevision', 'status', 'reason'], ['expectedRevision', 'status', 'reason']);

            return $this->response($this->achievements->update($actor, $id, Input::id($route['awardId'], 'awardId'),
                Input::integer($body['expectedRevision'], 'expectedRevision'), Input::option($body['status'], 'status', ['awarded', 'revoked']),
                trim(Input::text($body['reason'], 'reason', 1000))));
        }
        self::authorize($actor, 'tasks.manage');
        if ($resource === 'task-groups') {
            if ($method === 'GET') {
                return $this->response((object) $this->definitions->taskGroups());
            }
            $key = isset($route['group']) ? self::taskGroupKey($route['group']) : null;

            return $this->response($this->definitions->changeTaskGroup($actor, $method, $key, $body), $method === 'POST' ? 201 : 200);
        }
        if ($action === 'archival') {
            Input::fields($body, ['expectedDraftRevision', 'archived'], ['expectedDraftRevision', 'archived']);

            return $this->response($this->definitions->archive($id, Input::integer($body['expectedDraftRevision'], 'expectedDraftRevision'),
                Input::flag($body['archived'], 'archived')));
        }
        if ($method === 'DELETE') {
            Input::fields($body, ['expectedDraftRevision'], ['expectedDraftRevision']);
            $this->definitions->deleteDraft($id, Input::integer($body['expectedDraftRevision'], 'expectedDraftRevision'));

            return $this->response(['id' => $id]);
        }
        if ($action === 'rechecks') {
            Input::fields($body, ['subjectId', 'periodKey', 'definitionRevision'], ['subjectId', 'definitionRevision']);
            $subject = Input::id($body['subjectId'], 'subjectId');
            if (!User::query()->whereVisibleTo($actor)->whereKey($subject)->exists()) {
                throw new ApiError('subject_not_found', 404);
            }
            $definition = $this->definitions->definition($id);
            $period = $definition->mode === 'award' ? 'lifetime' : Input::text($body['periodKey'] ?? '', 'periodKey', 32);
            TaskPeriod::validateKey($period);
            $revision = Input::integer($body['definitionRevision'], 'definitionRevision');
            $effective = $this->definitions->published($id, $definition->mode, period: $definition->mode === 'claim' ? $period : null);
            if (!$definition->enabled || $revision !== (int) $effective->published_revision) {
                throw new ApiError('definition_changed');
            }

            return $this->response($this->rechecks->enqueue($id, $subject, $period, $revision), 202);
        }
        if ($action === 'capabilities') {
            return $this->response(['conditions' => $this->registry->definitions('conditions'), 'rewards' => $this->registry->definitions('rewards')],
                meta: ['currencies' => $this->ledger->pricingCurrencies(), 'canManageTaskGroups' => $actor->isAdmin()]);
        }
        if ($action === 'publications') {
            Input::fields($body, ['draftRevision'], ['draftRevision']);
            [$publication, $created, $canArchive] = $this->definitions->publish($actor, $id, Input::integer($body['draftRevision'], 'draftRevision'));

            return $this->response($publication, $created ? 201 : 200, meta: ['canArchive' => $canArchive]);
        }
        if ($action === 'checks') {
            Input::fields($body, ['draftRevision', 'subjectId'], ['draftRevision', 'subjectId']);

            return $this->response($this->progress->preview($actor, $id, Input::integer($body['draftRevision'], 'draftRevision'),
                Input::id($body['subjectId'], 'subjectId')));
        }
        if ($method !== 'GET') {
            return $this->response($this->definitions->saveDraft($actor, $body, $id), $id === null ? 201 : 200);
        }
        if ($id !== null) {
            return $this->response($this->definitions->view($this->definitions->definition($id), true));
        }
        Input::fields($query, ['mode', 'state', 'limit', 'cursor', 'order', 'q', 'published', 'groupKey']);
        $rows = $this->db->table('ext_task_definitions');
        $mode = isset($query['mode']) ? Input::option($query['mode'], 'mode', ['claim', 'award']) : null;
        $group = isset($query['groupKey']) ? self::taskGroupKey($query['groupKey']) : null;
        $taskGroup = $group !== null && $mode === 'claim';
        if ($taskGroup) {
            $this->definitions->usingTaskGroup($rows, $group);
        } elseif ($group !== null) {
            $rows->where(['mode' => 'award', 'display_group' => $group]);
        } elseif ($mode !== null) {
            $rows->where('mode', $mode);
        }
        if (!$taskGroup || isset($query['state'])) {
            $rows->whereNull('archived_at', not: ($query['state'] ?? null) === 'archived');
        }
        if (isset($query['state'])) {
            match (Input::option($query['state'], 'state', ['draft', 'active', 'disabled', 'archived'])) {
                'draft' => $rows->whereNull('published_revision'),
                'active' => $rows->whereNotNull('published_revision')->where('enabled', true),
                'disabled' => $rows->whereNotNull('published_revision')->where('enabled', false),
                'archived' => null,
            };
        }
        if (isset($query['published']) && Input::option($query['published'], 'published', ['0', '1']) === '1') {
            $rows->whereNotNull('published_revision');
        }
        $title = "JSON_UNQUOTE(JSON_EXTRACT(".$rows->getGrammar()->wrap('draft').", '$.title'))";
        if (isset($query['q'])) {
            $search = trim(Input::text($query['q'], 'q', 200));
            $idSearch = preg_match('/^#?([1-9][0-9]{0,18})$/D', $search, $match);
            if ($idSearch && str_starts_with($search, '#')) {
                $rows->where('id', $match[1]);
            } else {
                $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
                $rows->where(static function ($matches) use ($title, $pattern, $idSearch, $match): void {
                    $matches->whereRaw("LOWER($title) LIKE LOWER(?) ESCAPE '!'", [$pattern]);
                    if ($idSearch) {
                        $matches->orWhere('id', $match[1]);
                    }
                });
            }
        }
        $rows->select('id', 'mode', 'enabled', 'draft_revision', 'published_revision', 'archived_at')->selectRaw($title.' AS title');
        $recent = Input::option($query['order'] ?? 'oldest', 'order', ['oldest', 'recent']) === 'recent';
        [$items, $next] = $this->tokens->page($rows, $query, 'task-admin:'.$actor->id, descending: $recent);

        return $this->response($items->map(fn ($row) => $this->definitions->view($row))->all(), meta: ['nextCursor' => $next]);
    }
}
