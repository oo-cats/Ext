<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use Local\Ext\Common\Input;

final class ActivityCount
{
    public static function minimum(string $title): array
    {
        return ['type' => 'integer', 'title' => $title, 'minimum' => 1, 'maximum' => 10000];
    }

    public static function timeFields(): array
    {
        $date = ['type' => 'string', 'maxLength' => 10];

        return ['timeScope' => ['enum' => ['period', 'lifetime', 'dates'], 'default' => 'period'],
            'fromDate' => $date, 'throughDate' => $date];
    }

    public static function normalizeTime(array $params): array
    {
        $time = ['timeScope' => $params['timeScope']];
        if ($params['timeScope'] === 'dates') {
            $time['fromDate'] = self::date($params['fromDate'] ?? null, 'fromDate');
            $time['throughDate'] = self::date($params['throughDate'] ?? null, 'throughDate');
            if ($time['throughDate'] < $time['fromDate']) {
                Input::bad('condition/throughDate');
            }
        }

        return $time;
    }

    /** Counts can carry a proof or an explicit unavailable state from the source module. */
    public static function evaluate(ConditionBatch $batch, string $unit, callable $readCounts): array
    {
        [$from, $until] = self::window($batch);
        $groups = [];
        $results = [];
        foreach ($batch->subjectIds as $subject) {
            $accepted = $batch->acceptedFrom[$subject] ?? null;
            if ($batch->optIn && $accepted === null) {
                $results[$subject] = ['state' => 'unknown', 'reasonCode' => 'participation_required'];
            } else {
                $groups[max($from ?? '', $accepted ?? '')][] = $subject;
            }
        }

        $minimum = $batch->params['minimum'];
        foreach ($groups as $from => $subjects) {
            $counts = $from > $batch->asOf || ($until !== null && $from >= $until) ? []
                : $readCounts($subjects, ['from' => $from === '' ? null : self::sqlTime($from),
                    'until' => $until === null ? null : self::sqlTime($until), 'asOf' => self::sqlTime($batch->asOf)]);
            foreach ($subjects as $subject) {
                $row = $counts[$subject] ?? 0;
                if (is_array($row) && $row['state'] === 'unknown') {
                    $results[$subject] = ['state' => 'unknown', 'reasonCode' => $row['reason']];
                    continue;
                }
                $count = (int) (is_array($row) ? $row['value'] : $row);
                $results[$subject] = ['state' => $count >= $minimum ? 'met' : 'unmet',
                    'progress' => ['current' => (string) $count, 'target' => (string) $minimum, 'unit' => $unit],
                    ...($batch->formal && isset($row['proof']) ? ['evidence' => $row['proof']] : [])];
            }
        }

        return $results;
    }

    public static function unavailable(ConditionBatch $batch, string $reason): array
    {
        $results = [];
        foreach ($batch->subjectIds as $subject) {
            $results[$subject] = ['state' => 'unknown', 'reasonCode' => $batch->optIn && !isset($batch->acceptedFrom[$subject])
                ? 'participation_required' : $reason];
        }

        return $results;
    }

    public static function during(Builder $query, string|Expression $column, array $window): Builder
    {
        return $query->where($column, '<=', $window['asOf'])
            ->when($window['from'], static fn ($q, $from) => $q->where($column, '>=', $from))
            ->when($window['until'], static fn ($q, $until) => $q->where($column, '<', $until));
    }

    public static function rows(Builder $query, array $subjects, string $subjectColumn, string $rowColumn, ?int $limit): array
    {
        if ($limit !== null) {
            $counts = [];
            foreach ($subjects as $subject) {
                $counts[$subject] = (clone $query)->where($subjectColumn, $subject)->limit($limit)->sharedLock()->pluck($rowColumn)->count();
            }
            return $counts;
        }

        return $query->whereIn($subjectColumn, $subjects)->select($subjectColumn)->selectRaw('COUNT(*) AS amount')
            ->groupBy($subjectColumn)->pluck('amount', $subjectColumn)->all();
    }

    public static function window(ConditionBatch $batch): array
    {
        $until = $batch->window['until'];
        $scope = $batch->params['timeScope'] ?? 'period';
        if ($scope === 'dates') {
            $zone = new DateTimeZone($batch->timeZone);
            $from = new DateTimeImmutable($batch->params['fromDate'], $zone);
            // Advance the calendar date before interpreting its midnight in the definition's time zone.
            $next = (new DateTimeImmutable($batch->params['throughDate'].'T00:00:00Z'))->modify('+1 day')->format('Y-m-d');
            $end = TaskPeriod::utc(new DateTimeImmutable($next, $zone));

            return [TaskPeriod::utc($from), $until === null ? $end : min($until, $end)];
        }

        return [$scope === 'period' ? $batch->window['from'] : null, $until];
    }

    private static function date(mixed $value, string $field): string
    {
        if ($value === null) {
            Input::bad('condition/'.$field, 'required_field');
        }
        if ($value < '1001-01-01' || $value > '9998-12-31') {
            Input::bad('condition/'.$field);
        }
        Input::time($value.'T00:00:00Z', 'condition/'.$field);

        return $value;
    }

    private static function sqlTime(string $time): string
    {
        return str_replace('T', ' ', substr($time, 0, -1));
    }
}
