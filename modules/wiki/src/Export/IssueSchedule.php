<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use DateTimeImmutable;
use DateTimeZone;
use Local\Ext\Common\Input;

final class IssueSchedule
{
    public static function period(mixed $period): string
    {
        if (!is_string($period) || !preg_match('/^(?:19|20|21)\d{2}-(0[1-9]|1[0-2])$/D', $period)) Input::bad('period');
        return $period;
    }

    public static function label(string $period): string
    {
        return substr($period, 0, 4).' 年 '.(int) substr($period, 5).' 月号';
    }

    public static function month(string $zone): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone($zone)))->format('Y-m');
    }

    private static function localDate(int $at, array $schedule): string
    {
        return (new DateTimeImmutable('@'.$at))->setTimezone(new DateTimeZone($schedule['zone']))->format('Y-m-d');
    }

    /** Use midnight boundaries even when the publication itself is scheduled later in the day. */
    public static function current(array $schedule, int $at): string
    {
        $midnight = ['time' => '00:00'] + $schedule;
        return max($schedule['start'], self::localDate(PublicationSchedule::latestDue($midnight, $at), $schedule));
    }

    public static function dates(string $date, array $schedule): array
    {
        $midnight = ['time' => '00:00'] + $schedule;
        $start = PublicationSchedule::next(['start' => $date] + $midnight, strtotime($date.' UTC') - 86400);
        $end = PublicationSchedule::next($midnight, $start);
        $next = self::localDate($end, $schedule);
        $label = match (true) {
            $schedule['unit'] === 'month' && $schedule['every'] === 1 => self::label($date),
            $schedule['unit'] === 'month' && $schedule['every'] === 12 => substr($date, 0, 4).' 年',
            default => $date,
        };
        return ['starts_at' => gmdate('Y-m-d H:i:s', $start), 'cutoff_at' => gmdate('Y-m-d H:i:s', $end),
            'release_at' => gmdate('Y-m-d H:i:s', PublicationSchedule::next($schedule, $end - 1)),
            'next' => $next, 'label' => $label];
    }

    public static function upcoming(array $schedule, string $date): array
    {
        $windows = [];
        for ($i = 0; $i < 3; ++$i) {
            $span = self::dates($date, $schedule);
            $windows[] = ['label' => $span['label'], 'startAt' => Input::iso($span['starts_at']),
                'cutoffAt' => Input::iso($span['cutoff_at']), 'releaseAt' => Input::iso($span['release_at'])];
            $date = $span['next'];
        }
        return $windows;
    }
}
