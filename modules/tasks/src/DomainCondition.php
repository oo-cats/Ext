<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Illuminate\Contracts\Container\Container;
use Local\Ext\Canvas\CanvasFacts;
use Local\Ext\Canvas\CanvasCondition;
use Local\Ext\Canvas\DanmakuCondition;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Invitations\GraduatedCount;
use Local\Ext\Posts\SentTipCount;
use Local\Ext\Wiki\ContributionFacts;

final readonly class DomainCondition implements TaskCondition, ConditionSchedule
{
    public const LABELS = [
        'wiki.contributed' => 'Wiki 贡献',
        'wiki.fields_edited' => '编辑指定 Wiki 条目的资料',
        'wiki.body_merged' => '指定 Wiki 条目的正文修订获合并',
        'tasks.completed_periods' => '指定任务的达成期数',
        'achievements.has_award' => '已获得指定成就',
        'conditions.combine' => '组合多项条件',
    ];

    public function __construct(private string $type, private Container $container) {}

    public function definition(): array
    {
        $id = ['type' => 'string', 'maxLength' => 19];
        $fields = match ($this->type) {
            'wiki.fields_edited', 'wiki.body_merged', 'wiki.contributed' => ['entryId' => $id,
                'minimum' => ActivityCount::minimum('最低贡献次数') + ['default' => 1], ...ActivityCount::timeFields()],
            'tasks.completed_periods' => ['taskId' => $id, 'minimum' => ['type' => 'integer', 'title' => '至少达成多少期', 'minimum' => 1],
                'window' => ['type' => 'object', 'properties' => ['from' => ['type' => 'string'], 'until' => ['type' => 'string']], 'additionalProperties' => false]],
            'achievements.has_award' => ['achievementId' => $id],
            'conditions.combine' => ['operator' => ['enum' => ['all', 'any', 'at_least']],
                'minimum' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 12],
                'conditions' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 12, 'items' => ['type' => 'object']]],
        };
        $required = match ($this->type) {
            'conditions.combine' => ['operator', 'conditions'],
            'tasks.completed_periods' => ['taskId', 'minimum'],
            'achievements.has_award' => ['achievementId'],
            default => ['entryId'],
        };
        return ['typeKey' => $this->type, 'typeVersion' => 1, 'readableProgress' => true, 'label' => self::LABELS[$this->type],
            'paramsSchema' => ['type' => 'object', 'properties' => $fields,
                'required' => $required,
                'additionalProperties' => false]];
    }

    public function evaluateMany(ConditionBatch $batch): array
    {
        return match ($this->type) {
            'conditions.combine' => $this->combine($batch),
            'wiki.fields_edited', 'wiki.body_merged', 'wiki.contributed' => $this->wiki($batch),
            default => $this->facts($batch),
        };
    }

    private function wiki(ConditionBatch $batch): array
    {
        $facts = $this->container->make(ContributionFacts::class);
        $entry = $batch->params['entryId'];
        $minimum = $batch->params['minimum'];
        [$from, $until] = ActivityCount::window($batch);
        $window = compact('from', 'until');
        $sources = match ($this->type) {
            'wiki.fields_edited' => ['fields' => $entry],
            'wiki.body_merged' => ['body' => 'body:'.$entry],
            default => ['fields' => $entry, 'body' => 'body:'.$entry],
        };
        $results = [];
        foreach ($batch->subjectIds as $subject) {
            $anchors = $batch->anchors[$subject] ?? [];
            try {
                // Contribution IDs order edits even if acceptance and merging share a second.
                $after = [];
                foreach ($sources as $kind => $key) {
                    if ($batch->optIn && !isset($anchors[$key])) {
                        throw new ApiError('participation_required');
                    }
                    $after[$kind] = $anchors[$key] ?? '0';
                }
                $proof = $facts->counts($batch->actor, $entry, $subject, $window, $batch->asOf, $after, $batch->formal);
                $count = array_sum(array_column($proof, 'count'));
                $results[$subject] = ['state' => $count >= $minimum ? 'met' : 'unmet',
                    'progress' => ['current' => (string) $count, 'target' => (string) $minimum, 'unit' => '次'],
                    ...($batch->formal ? ['evidence' => $proof] : [])];
            } catch (ApiError $failure) {
                $results[$subject] = ['state' => 'unknown', 'reasonCode' => $failure->reason];
            }
        }

        return $results;
    }

    private function facts(ConditionBatch $batch): array
    {
        $isTask = $this->type === 'tasks.completed_periods';
        $window = ['from' => null, 'until' => null, ...(array) ($batch->params['window'] ?? [])];
        $rows = $this->container->make(TaskFacts::class)->read($isTask ? $this->type : 'achievements.status',
            $batch->actor, $batch->subjectIds, $isTask ? ['task_id' => $batch->params['taskId']] : ['achievement_id' => $batch->params['achievementId']],
            $window, $batch->asOf, $batch->formal);
        foreach ($rows as &$row) {
            $value = $row['value'] ?? $row['lower_bound'] ?? null;
            $met = $isTask ? $value !== null && $value >= $batch->params['minimum'] : $value === 'awarded';
            $row = ['state' => $met ? 'met' : ($row['state'] === 'known' ? 'unmet' : 'unknown'),
                'reasonCode' => $met ? null : ($row['reason'] ?? null), 'evidence' => $row['proof'] ?? [],
                ...($isTask && $value !== null ? ['progress' => ['current' => (string) $value, 'target' => (string) $batch->params['minimum'], 'unit' => '期']] : [])];
        }
        return $rows;
    }

    private function combine(ConditionBatch $batch): array
    {
        $operator = $batch->params['operator'];
        $remaining = count($batch->params['conditions']);
        $target = self::requiredCount($batch->params);
        $registry = $this->container->make(Registry::class);
        $results = [];
        $pending = array_fill_keys($batch->subjectIds, ['met' => 0, 'unknown' => 0, 'uncertain' => null, 'evidence' => []]);
        foreach ($batch->params['conditions'] as $binding) {
            if ($pending === []) {
                break;
            }
            $binding = (array) $binding;
            $provider = $registry->find('conditions', $binding['typeKey'], $binding['typeVersion'])['provider'] ?? null;
            $rows = $provider?->evaluateMany($batch->withParams((array) $binding['params'], array_map('strval', array_keys($pending)))) ?? [];
            --$remaining;
            foreach ($pending as $subject => &$counts) {
                $next = $rows[$subject] ?? [];
                if (!in_array($next['state'] ?? null, ['met', 'unmet', 'unknown'], true)) {
                    $next = ['state' => 'unknown', 'reasonCode' => 'provider_unavailable'];
                }
                if ($next['state'] === 'met') {
                    ++$counts['met'];
                    if (isset($next['evidence'])) {
                        $counts['evidence'][] = $next['evidence'];
                    }
                } elseif ($next['state'] === 'unknown') {
                    ++$counts['unknown'];
                    $counts['uncertain'] = $next;
                }

                // Progress checks report the exact satisfied count. Formal checks can stop at a decisive result.
                if ($operator === 'at_least' && !$batch->formal && $remaining > 0) {
                    continue;
                }
                $state = self::combinedState($target, $counts['met'], $counts['unknown'] + $remaining);
                if ($state === 'met') {
                    $result = $operator === 'any' ? $next : ['state' => 'met', 'evidence' => $counts['evidence']];
                } elseif ($state === 'unmet') {
                    $result = $operator === 'all' ? $next : ['state' => 'unmet'];
                } elseif ($remaining === 0) {
                    $result = $counts['uncertain'];
                } else {
                    continue;
                }
                if ($operator === 'at_least') {
                    $result['progress'] = ['current' => (string) $counts['met'], 'target' => (string) $target, 'unit' => '项'];
                }
                $results[$subject] = $result;
                unset($pending[$subject]);
            }
            unset($counts);
        }

        return $results;
    }

    public static function requiredCount(array $params): int
    {
        return match ($params['operator']) {
            'all' => count($params['conditions']),
            'any' => 1,
            'at_least' => $params['minimum'],
        };
    }

    public static function combinedState(int $target, int $met, int $unknown): string
    {
        return $met >= $target ? 'met' : ($met + $unknown < $target ? 'unmet' : 'unknown');
    }

    public static function sources(array $binding): array
    {
        $params = (array) $binding['params'];

        return match ($binding['typeKey']) {
            'wiki.contributed' => [['wiki', $params['entryId']], ['wiki_body', $params['entryId']]],
            'wiki.fields_edited' => [['wiki', $params['entryId']]],
            'wiki.body_merged' => [['wiki_body', $params['entryId']]],
            CanvasCondition::TYPE, DanmakuCondition::TYPE => [['canvas', $params['boardId']]],
            'tasks.completed_periods' => [['task', $params['taskId']]],
            'achievements.has_award' => [['achievement', $params['achievementId']]],
            GraduatedCount::TYPE => [[GraduatedCount::DEPENDENCY, $params['achievementId']]],
            'conditions.combine' => array_merge(...array_map(static fn ($child) => self::sources((array) $child), $params['conditions'])),
            'lua.policy' => array_map(static function ($fact) {
                $fact = (array) $fact;
                $args = (array) $fact['args'];

                return match ($fact['name']) {
                    'tasks.completed_periods' => ['task', $args['task_id']],
                    'achievements.status' => ['achievement', $args['achievement_id']],
                    'canvas.current_publications', 'canvas.current_likes_received', CanvasFacts::DANMAKU_LIKERS => ['canvas', $args['board_id']],
                };
            }, $params['facts'] ?? []),
            default => [],
        };
    }

    public function schedule(array $params): array
    {
        return ['sources' => self::sources(['typeKey' => $this->type, 'params' => $params]),
            'periodic' => false, 'historical' => $this->type !== 'achievements.has_award'];
    }

    public static function normalize(Registry $registry, array $binding, int $depth = 0): array
    {
        $binding = $registry->normalize('conditions', $binding);
        $params = (array) $binding['params'];
        if ($binding['typeVersion'] === 1) {
            $params = match ($binding['typeKey']) {
                CanvasCondition::TYPE, DanmakuCondition::TYPE => CanvasCondition::normalize($params),
                PostCount::TYPE => PostCount::normalize($params),
                ReceivedReplyCount::TYPE => ReceivedReplyCount::normalize($params),
                ReceivedLikeCount::TYPE => ReceivedLikeCount::normalize($params),
                'wiki.fields_edited', 'wiki.body_merged', 'wiki.contributed' => ['entryId' => $params['entryId'], 'minimum' => $params['minimum'], ...ActivityCount::normalizeTime($params)],
                'invitation.confirmed_count', SentTipCount::TYPE => ['minimum' => $params['minimum'], ...ActivityCount::normalizeTime($params)],
                GraduatedCount::TYPE => ['achievementId' => $params['achievementId'], 'minimum' => $params['minimum'], ...ActivityCount::normalizeTime($params)],
                default => $params,
            };
        }
        if ($binding['typeKey'] === 'conditions.combine') {
            if ($depth >= 3) {
                Input::bad('condition/conditions');
            }
            if ($params['operator'] === 'at_least') {
                $params['minimum'] = Input::integer($params['minimum'] ?? null, 'condition/minimum', 1, count($params['conditions']));
            } else {
                unset($params['minimum']);
            }
            $params['conditions'] = array_map(static function ($child) use ($registry, $depth) {
                $child = self::normalize($registry, (array) $child, $depth + 1);
                if ($child['typeKey'] === 'lua.policy') {
                    Input::bad('condition/conditions');
                }
                return $child;
            }, $params['conditions']);
        }
        if ($binding['typeKey'] === 'lua.policy' && $binding['typeVersion'] === 2) {
            PinnedPolicy::declarations($params);
        }
        foreach (['entryId', 'taskId', 'achievementId'] as $field) {
            if (isset($params[$field])) {
                $params[$field] = Input::id($params[$field], 'condition/'.$field);
            }
        }
        if (isset($params['window'])) {
            $window = (array) $params['window'];
            $from = Input::time($window['from'] ?? null, 'condition/window/from');
            $until = Input::time($window['until'] ?? null, 'condition/window/until');
            if ($from !== null && $until !== null && $from >= $until) {
                Input::bad('condition/window');
            }
            $params['window'] = (object) $window;
        }
        $binding['params'] = (object) $params;

        return $binding;
    }
}
