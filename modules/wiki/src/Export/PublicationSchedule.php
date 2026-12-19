<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use DateTimeImmutable;
use DateTimeZone;
use Local\Ext\Common\Input;

/** Anchor each occurrence to a civil date, never to completion time or a previous short month. */
final class PublicationSchedule
{
    public static function validate(array $data): array
    {
        Input::fields($data, ['unit','every','start','time','zone','statistics','follow','target','approval',
            'bindCurrent','empty','fallback','publicOnly'], ['unit','start','time','zone']);
        $unit = $data['unit'];
        if (!in_array($unit, ['day','week','month'], true)) Input::bad('unit');
        $zone = Input::text($data['zone'], 'zone', 64);
        if (!in_array($zone, DateTimeZone::listIdentifiers(), true) && $zone !== 'UTC') Input::bad('zone');
        $time = Input::text($data['time'], 'time', 5);
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time)) Input::bad('time');
        $start = Input::text($data['start'], 'start', 10);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $start, new DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d') !== $start || $start < '1970-01-01' || $start > '2100-12-31') Input::bad('start');
        return compact('unit','zone','time','start') + ['every' => Input::integer($data['every'] ?? 1, 'every', 1, 365),
            'statistics' => Input::flag($data['statistics'] ?? false, 'statistics'),
            'follow' => Input::flag($data['follow'] ?? false, 'follow'),
            'target' => Input::option($data['target'] ?? 'reuse', 'target', ['reuse','new']),
            'approval' => Input::option($data['approval'] ?? 'manual', 'approval', ['manual','auto']),
            'bindCurrent' => Input::flag($data['bindCurrent'] ?? false, 'bindCurrent'),
            'publicOnly' => Input::flag($data['publicOnly'] ?? true, 'publicOnly'),
            'empty' => Input::option($data['empty'] ?? 'hold', 'empty', ['hold','skip']),
            'fallback' => Input::option($data['fallback'] ?? 'hold', 'fallback', ['hold','text'])];
    }

    /** First occurrence strictly after the supplied instant. */
    public static function next(array $s, int $after): int
    {
        return self::boundary($s, $after, false);
    }

    public static function latestDue(array $s, int $now): int
    {
        return self::boundary($s, $now, true);
    }

    private static function boundary(array $s, int $after, bool $previous): int
    {
        $zone = new DateTimeZone($s['zone']);
        $utc = new DateTimeZone('UTC');
        $today = (new DateTimeImmutable('@'.$after))->setTimezone($zone);
        $start = new DateTimeImmutable($s['start'], $utc);
        $months = $s['unit'] === 'month';
        $step = $s['every'] * ($s['unit'] === 'week' ? 7 : 1);
        $elapsed = $months ? ((int) $today->format('Y') - (int) $start->format('Y')) * 12
            + (int) $today->format('m') - (int) $start->format('m')
            : (int) $start->diff(new DateTimeImmutable($today->format('Y-m-d'), $utc))->format('%r%a');
        for ($n = max(0, intdiv($elapsed, $step)) * $step; ; $n += $previous ? -$step : $step) {
            if ($months) {
                $date = $start->modify("first day of $n months");
                $day = min((int) $start->format('j'), (int) $date->format('t'));
                $ymd = $date->format('Y-m-').sprintf('%02d', $day);
            } else {
                $ymd = $start->modify("$n days")->format('Y-m-d');
            }
            // Find UTC intervals containing this local instant. The earliest match wins a fold.
            $wall = (new DateTimeImmutable("$ymd ".$s['time'], $utc))->getTimestamp();
            $transitions = $zone->getTransitions($wall - 172800, $wall + 172800);
            foreach ($transitions as $i => $period) {
                $instant = max($period['ts'], $wall - $period['offset']);
                if ($instant >= ($transitions[$i + 1]['ts'] ?? PHP_INT_MAX)) continue;
                if ($previous ? $instant <= $after : $instant > $after) return $instant;
                break;
            }
        }
    }
}
