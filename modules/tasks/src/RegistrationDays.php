<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;

final readonly class RegistrationDays implements TaskCondition, ConditionSchedule
{
    public const TYPE = 'users.registration_days';

    public function __construct(private ConnectionInterface $db) {}

    public function definition(): array
    {
        return ['typeKey' => self::TYPE, 'typeVersion' => 1, 'readableProgress' => true, 'label' => '注册满指定天数',
            'paramsSchema' => ['type' => 'object', 'properties' => [
                'minimum' => ['type' => 'integer', 'title' => '最低注册天数', 'minimum' => 0, 'maximum' => 365000],
            ], 'required' => ['minimum'], 'additionalProperties' => false]];
    }

    public function schedule(array $params): array
    {
        return ['sources' => [], 'periodic' => true, 'historical' => true];
    }

    public function evaluateMany(ConditionBatch $batch): array
    {
        $dates = $this->db->table('users')->whereIn('id', $batch->subjectIds)->pluck('joined_at', 'id');
        $zone = new DateTimeZone($batch->timeZone);
        $asOf = new DateTimeImmutable($batch->asOf);
        $today = self::calendarDate($asOf, $zone);
        $minimum = $batch->params['minimum'];
        $results = [];
        foreach ($batch->subjectIds as $subject) {
            $days = self::days($dates->get($subject), $asOf, $zone, $today);
            if ($days === null) {
                $results[$subject] = ['state' => 'unknown', 'reasonCode' => 'registration_date_unavailable'];
                continue;
            }
            $results[$subject] = ['state' => $days >= $minimum ? 'met' : 'unmet',
                'progress' => ['current' => (string) $days, 'target' => (string) $minimum, 'unit' => '天']];
        }

        return $results;
    }

    public static function days(?string $joined, DateTimeImmutable $asOf, DateTimeZone $zone, ?DateTimeImmutable $today = null): ?int
    {
        if ($joined === null || $joined < '1000-01-01') return null;
        $registered = new DateTimeImmutable($joined.' UTC');
        $today ??= self::calendarDate($asOf, $zone);
        return $registered > $asOf ? null : (int) self::calendarDate($registered, $zone)->diff($today)->days;
    }

    public static function milestone(string $joined, array $definition): string
    {
        $date = (new DateTimeImmutable($joined, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($definition['timeZone']))
            ->setTime(0, 0)->modify('+'.(int) $definition['condition']['params']['minimum'].' days');

        return gmdate('Y-m-d H:i:s', $date->getTimestamp());
    }

    private static function calendarDate(DateTimeImmutable $time, DateTimeZone $zone): DateTimeImmutable
    {
        return new DateTimeImmutable($time->setTimezone($zone)->format('Y-m-d').'T00:00:00Z');
    }
}
