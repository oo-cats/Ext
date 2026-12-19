<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

use Local\Ext\Common\Input;
use Local\Ext\Tasks\ActivityCount;
use Local\Ext\Tasks\ConditionBatch;
use Local\Ext\Tasks\ConditionSchedule;
use Local\Ext\Tasks\TaskCondition;

class CanvasCondition implements TaskCondition, ConditionSchedule
{
    public const TYPE = 'canvas.artwork_count';
    protected const LABEL = '画板作画';

    public function __construct(private readonly CanvasFacts $facts) {}

    public function definition(): array
    {
        return ['typeKey' => static::TYPE, 'typeVersion' => 1, 'label' => static::LABEL, 'readableProgress' => true,
            'paramsSchema' => ['type' => 'object', 'properties' => [
                'boardId' => ['type' => 'string', 'title' => '画板', 'pattern' => '^[1-9][0-9]{0,18}$'],
                'edition' => ['enum' => ['current', 'all', 'number'], 'default' => 'current'],
                'number' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 2147483647],
                'metric' => ['enum' => ['published', 'likes', 'likers'], 'default' => 'published'],
                'minimum' => ActivityCount::minimum('最低数量'),
                'minimumLikes' => ActivityCount::minimum('每件至少获赞'),
                ...ActivityCount::timeFields(),
            ], 'required' => ['boardId', 'minimum'], 'additionalProperties' => false]];
    }

    public static function normalize(array $params): array
    {
        $result = ['boardId' => Input::id($params['boardId'], 'boardId'), 'metric' => $params['metric'],
            'minimum' => $params['minimum'], 'edition' => $params['edition'], ...ActivityCount::normalizeTime($params)];
        if ($params['edition'] === 'number') {
            $result['number'] = Input::integer($params['number'] ?? null, 'condition/number');
        }
        if ($params['metric'] === 'published' && isset($params['minimumLikes'])) {
            $result['minimumLikes'] = $params['minimumLikes'];
        }
        return $result;
    }

    public static function summary(string $type, array $params): string
    {
        $art = $type === self::TYPE;
        $count = $params['minimum'];
        return match ($params['metric']) {
            'likes' => ($art ? '画作' : '弹幕').'收到至少 '.$count.' 次点赞',
            'likers' => ($art ? '画作' : '弹幕').'获得至少 '.$count.' 人点赞',
            default => $art ? '发布至少 '.$count.' 幅画作' : '发送至少 '.$count.' 条弹幕',
        };
    }

    public function schedule(array $params): array
    {
        return ['sources' => [['canvas', $params['boardId']]], 'periodic' => false, 'historical' => false];
    }

    public function evaluateMany(ConditionBatch $batch): array
    {
        $art = static::TYPE === self::TYPE;
        $unit = match ($batch->params['metric']) {
            'likes' => '次点赞', 'likers' => '人', default => $art ? '幅' : '条',
        };
        return ActivityCount::evaluate($batch, $unit, fn ($subjects, $window) =>
            $this->facts->counts($art, $batch->params, $batch->actor, $subjects,
                ['from' => Input::iso($window['from']), 'until' => Input::iso($window['until'])], $batch->asOf, $batch->formal));
    }
}
