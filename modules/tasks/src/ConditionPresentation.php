<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Flarum\Discussion\Discussion;
use Flarum\Extension\ExtensionManager;
use Flarum\Tags\Tag;
use Flarum\User\Guest;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Invitations\GraduatedCount;
use Local\Ext\Lua\Failure;
use Local\Ext\Posts\SentTipCount;

final readonly class ConditionPresentation
{
    public function __construct(private Registry $registry, private ExtensionManager $extensions,
        private TaskDefinitions $definitions) {}

    public function label(array $binding): ?string
    {
        return $this->registry->find('conditions', $binding['typeKey'], $binding['typeVersion'])['definition']['label'] ?? null;
    }

    public function summary(array $binding): ?string
    {
        $params = (array) $binding['params'];
        $threshold = $params['minimum'] ?? null;

        return match ($binding['typeKey']) {
            PostCount::TYPE => '发布至少 '.$threshold.' '.match ($params['metric'] ?? 'all') {
                'first' => '篇主题首帖', 'replies' => '条回复', default => '篇帖子（首帖和回复）',
            },
            'wiki.fields_edited' => '编辑指定 Wiki 条目的资料至少 '.$threshold.' 次',
            'wiki.body_merged' => '指定 Wiki 条目的正文修订获合并至少 '.$threshold.' 次',
            'wiki.contributed' => '在指定 Wiki 条目贡献至少 '.$threshold.' 次',
            'canvas.artwork_count', 'canvas.danmaku_count' => \Local\Ext\Canvas\CanvasCondition::summary($binding['typeKey'], $params),
            RegistrationDays::TYPE => $threshold === 0 ? '完成注册' : '注册满 '.$threshold.' 个自然日',
            ReceivedReplyCount::TYPE => '收到至少 '.$threshold.' 条'.(($params['replyTo'] ?? null) === 'post' ? '楼层回复' : '主题回复'),
            ReceivedLikeCount::TYPE => ($params['metric'] ?? 'likes') === 'likers'
                ? '自己的帖子获得至少 '.$threshold.' 人点赞' : '自己的帖子收到至少 '.$threshold.' 次点赞',
            SentTipCount::TYPE => '成功打赏帖子至少 '.$threshold.' 次',
            GraduatedCount::TYPE => '至少 '.$threshold.' 位受邀人获得指定成就',
            'invitation.confirmed_count' => '至少 '.$threshold.' 位受邀人验证邮箱',
            'tasks.completed_periods' => '达成指定任务至少 '.$threshold.' 期',
            'conditions.combine' => match ($params['operator']) {
                'any' => '满足其中任一项', 'at_least' => '至少满足 '.$threshold.' 项条件', default => '满足全部条件',
            },
            default => $this->label($binding),
        };
    }

    public function details(array $binding, bool $achievement = false, ?ConditionBatch $check = null): array
    {
        $tagIds = $discussionIds = $definitionIds = [];
        $tree = $this->tree($binding, $tagIds, $discussionIds, $definitionIds, $achievement);
        $guest = new Guest();
        $tags = $tagIds !== [] && $this->extensions->isEnabled('flarum-tags')
            ? Tag::query()->whereVisibleTo($guest)->whereIn('tags.id', array_keys($tagIds))->pluck('name', 'id')->all() : [];
        $discussions = $discussionIds === [] ? [] : Discussion::query()->whereVisibleTo($guest)
            ->whereNull('discussions.hidden_at')->where('discussions.is_private', false)
            ->whereIn('discussions.id', array_keys($discussionIds))->pluck('title', 'id')->all();

        $references = [];
        foreach ($definitionIds as $mode => $ids) {
            foreach ($this->definitions->live($mode, now: $check?->asOf)->whereIn('definitions.id', array_keys($ids))->get() as $row) {
                $reference = ['id' => (string) $row->id, 'title' => Input::decode($row->snapshot)['title'],
                    'type' => $mode === 'claim' ? 'task' : 'achievement'];
                if ($mode === 'award') {
                    $reference['groupKey'] = $row->display_group;
                }
                $references[$mode][$row->id] = $reference;
            }
        }

        $tree = self::addScopes($tree, $tags, $discussions, $references);

        $memo = [];
        return $check === null ? $tree : $this->addProgress($tree, $binding, $check, $memo);
    }

    private function tree(array $binding, array &$tags, array &$discussions, array &$definitions, bool $achievement): array
    {
        $params = (array) $binding['params'];
        $line = ['text' => $this->summary($binding), 'notes' => []];
        if (($reference = self::reference($binding['typeKey'], $params)) !== null) {
            [$mode, $id] = $reference;
            $line['referenceKey'] = $reference;
            $definitions[$mode][$id] = true;
        }
        if (in_array($binding['typeKey'], [PostCount::TYPE, ReceivedReplyCount::TYPE, ReceivedLikeCount::TYPE], true)) {
            if (($params['scope'] ?? null) === 'tags') {
                $line['tagIds'] = $params['tagIds'];
                $line['tagMatch'] = $params['tagMatch'];
                $tags += array_fill_keys($params['tagIds'], true);
            } elseif (($params['scope'] ?? null) === 'discussion') {
                $line['discussionId'] = $params['discussionId'];
                $discussions[$params['discussionId']] = true;
            }
        }
        if (isset($params['entryId']) && str_starts_with($binding['typeKey'], 'wiki.')) {
            $line['discussionId'] = $params['entryId'];
            $discussions[$params['entryId']] = true;
        }
        if (isset($params['boardId']) && str_starts_with($binding['typeKey'], 'canvas.')) {
            $line['notes'][] = match ($params['edition']) {
                'all' => '画板全部期数', 'number' => '画板第 '.$params['number'].' 期', default => '画板当前期',
            };
            if (isset($params['minimumLikes'])) {
                $line['notes'][] = '每'.($binding['typeKey'] === 'canvas.artwork_count' ? '幅画作' : '条弹幕').'至少 '.$params['minimumLikes'].' 个赞';
            }
        }
        if ($binding['typeKey'] === 'tasks.completed_periods') {
            $window = (array) ($params['window'] ?? []);
            $line['notes'][] = $window ? '按来源周期开始时间 · '.($window['from'] ?? '不限').' 至 '.($window['until'] ?? '不限').'（不含）' : '累计达成';
        }
        if (isset($params['timeScope'])) {
            $line['notes'][] = match ($params['timeScope'] ?? 'period') {
                'lifetime' => '累计', 'dates' => $params['fromDate'].' 至 '.$params['throughDate'], default => $achievement ? '成就有效期' : '本周期',
            };
        }
        if (in_array($binding['typeKey'], [PostCount::TYPE, ReceivedReplyCount::TYPE], true) && !empty($params['includeNested'])) {
            $line['notes'][] = '含嵌套回复';
        }
        if ($binding['typeKey'] === PostCount::TYPE) {
            foreach (['minimumBodyCharacters' => '每篇正文至少 %s 字符', 'minimumRaters' => '每篇至少 %s 人评分',
                'minimumAverageScore' => '每篇平均分至少 %s'] as $key => $format) {
                if (isset($params[$key])) {
                    $line['notes'][] = sprintf($format, $params[$key]);
                }
            }
        }
        if ($binding['typeKey'] === 'conditions.combine') {
            $line['children'] = [];
            foreach ($params['conditions'] as $child) {
                $line['children'][] = $this->tree((array) $child, $tags, $discussions, $definitions, $achievement);
            }
        }

        return $line;
    }

    private static function reference(string $type, array $params): ?array
    {
        return match ($type) {
            'tasks.completed_periods' => ['claim', $params['taskId']],
            'achievements.has_award', GraduatedCount::TYPE => ['award', $params['achievementId']],
            default => null,
        };
    }

    private function addProgress(array $line, array $binding, ConditionBatch $batch, array &$memo): array
    {
        $params = (array) $binding['params'];
        $type = $binding['typeKey'];
        if ($type === 'conditions.combine') {
            $met = 0;
            $unknown = 0;
            foreach ($line['children'] as $index => $child) {
                $checked = $this->addProgress($child, (array) $params['conditions'][$index], $batch, $memo);
                $line['children'][$index] = $checked;
                $met += (int) ($checked['state'] === 'met');
                $unknown += (int) ($checked['state'] === 'unknown');
            }
            $target = DomainCondition::requiredCount($params);
            $line['state'] = DomainCondition::combinedState($target, $met, $unknown);
            if ($params['operator'] === 'at_least' && $unknown === 0) {
                $line['progress'] = ['current' => (string) $met, 'target' => (string) $target, 'unit' => '项'];
            }

            return $line;
        }

        $line['state'] = 'unknown';
        $entry = $this->registry->find('conditions', $type, $binding['typeVersion']);
        if (empty($entry['definition']['readableProgress'])
            || (self::reference($type, $params) !== null && !isset($line['reference']))) {
            return $line;
        }
        $provider = $entry['provider'];
        try {
            $result = $memo[Input::json($binding)] ??= $provider->evaluateMany($batch->withParams($params))[$batch->subjectIds[0]] ?? [];
        } catch (ApiError|Failure) {
            return $line;
        }
        if (in_array($result['state'] ?? null, ['met', 'unmet'], true)) {
            $line['state'] = $result['state'];
            if (isset($result['progress'])) {
                $line['progress'] = $result['progress'];
            }
        }

        return $line;
    }

    private static function addScopes(array $line, array $tags, array $discussions, array $references): array
    {
        if (isset($line['tagIds'])) {
            $names = array_intersect_key($tags, array_fill_keys($line['tagIds'], true));
            $line['notes'][] = count($names) === count($line['tagIds'])
                ? implode(($line['tagMatch'] ?? 'any') === 'all' ? ' ＋ ' : ' 或 ', $names) : '指定标签';
            unset($line['tagIds'], $line['tagMatch']);
        }
        if (isset($line['discussionId'])) {
            $id = $line['discussionId'];
            if (isset($discussions[$id])) {
                $line['discussion'] = ['id' => $id, 'title' => $discussions[$id]];
            } else {
                $line['notes'][] = '指定讨论';
            }
            unset($line['discussionId']);
        }
        if (isset($line['referenceKey'])) {
            [$mode, $id] = $line['referenceKey'];
            if (isset($references[$mode][$id])) {
                $line['reference'] = $references[$mode][$id];
            }
            unset($line['referenceKey']);
        }
        if (isset($line['children'])) {
            $line['children'] = array_map(static fn ($child) => self::addScopes($child, $tags, $discussions, $references), $line['children']);
        }

        return $line;
    }
}
