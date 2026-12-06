<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use DateTimeImmutable;
use DateTimeZone;
use Local\Ext\Common\Input;

final class TaskPeriod
{
    public static function at(array $definition, string $asOf): array
    {
        $time = (new DateTimeImmutable($asOf))->setTimezone(new DateTimeZone($definition['timeZone']));
        $kind = $definition['period'];
        $start = match ($kind) {
            'day' => $time->setTime(0, 0),
            'week' => $time->modify('monday this week')->setTime(0, 0),
            'month' => $time->modify('first day of this month')->setTime(0, 0),
            default => null,
        };
        $end = $start?->modify('+1 '.$kind);
        $from = $start === null ? $definition['startsAt'] : max($definition['startsAt'] ?? '', self::utc($start));
        $until = $end === null ? $definition['endsAt'] : min($definition['endsAt'] ?? '9999-01-01T00:00:00Z', self::utc($end));

        return [$start === null ? 'lifetime' : $kind.':'.$start->format('Y-m-d'),
            ['from' => $from, 'until' => $until], $start, $end];
    }

    public static function validateKey(string $key): void
    {
        if ($key === 'lifetime') {
            return;
        }
        if (!preg_match('/^(day|week|month):([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $key, $parts)
            || (int) $parts[2] < 1000 || !checkdate((int) $parts[3], (int) $parts[4], (int) $parts[2])) {
            Input::bad('periodKey');
        }
    }

    public static function byKey(array $definition, string $key, string $now): array
    {
        self::validateKey($key);
        $date = $key === 'lifetime' ? $now : (new DateTimeImmutable(substr($key, strpos($key, ':') + 1).' 12:00:00',
            new DateTimeZone($definition['timeZone'])))->format(DATE_ATOM);
        $period = self::at($definition, $date);
        if ($period[0] !== $key) {
            Input::bad('periodKey');
        }

        return $period;
    }

    public static function utc(DateTimeImmutable $date): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $date->getTimestamp());
    }

    public static function deadline(array $definition, array $window): ?string
    {
        if ($window['until'] === null) {
            return null;
        }

        $timestamp = (new DateTimeImmutable($window['until']))->getTimestamp() + $definition['claimGraceSeconds'];

        return gmdate('Y-m-d\TH:i:s\Z', min($timestamp, (new DateTimeImmutable('9999-12-31T23:59:59Z'))->getTimestamp()));
    }
}
