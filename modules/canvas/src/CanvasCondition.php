<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

use Local\Ext\Tasks\ConditionBatch;
use Local\Ext\Tasks\TaskCondition;

class CanvasCondition implements TaskCondition
{
    protected const INDEX = 0;
    protected const UNIT = '图层';

    public function __construct(private readonly CanvasFacts $facts) {}

    public function definition(): array
    {
        return ['typeKey' => CanvasFacts::NAMES[static::INDEX], 'typeVersion' => 1, 'label' => '当前画板'.static::UNIT.'数',
            'paramsSchema' => ['type' => 'object', 'properties' => [
                'boardId' => ['type' => 'string', 'title' => '画板 ID', 'pattern' => '^[1-9][0-9]{0,18}$'],
                'minimum' => ['type' => 'integer', 'title' => '最低数量', 'minimum' => 1, 'maximum' => 2147483647],
            ], 'required' => ['boardId', 'minimum'], 'additionalProperties' => false]];
    }

    public function evaluateMany(ConditionBatch $batch): array
    {
        $minimum = $batch->params['minimum'];
        $results = [];
        $groups = [];
        foreach ($batch->subjectIds as $subject) {
            $window = $batch->canvasWindows[$subject] ?? $batch->window;
            $key = json_encode($window, JSON_THROW_ON_ERROR);
            $groups[$key][] = $subject;
        }
        foreach ($groups as $key => $subjects) {
            $window = json_decode($key, true, 8, JSON_THROW_ON_ERROR);
            $rows = $this->facts->read(CanvasFacts::NAMES[static::INDEX], $batch->actor, $subjects, $batch->params['boardId'],
                $window, $batch->asOf, $batch->formal);
            foreach ($rows as $id => $row) {
                $results[$id] = $row['state'] === 'unknown' ? ['state' => 'unknown', 'reasonCode' => $row['reason']] : [
                    'state' => $row['value'] >= $minimum ? 'met' : 'unmet',
                    'progress' => ['current' => (string) $row['value'], 'target' => (string) $minimum, 'unit' => static::UNIT],
                    ...($batch->formal ? ['evidence' => $row['proof']] : []),
                ];
            }
        }
        return $results;
    }
}
