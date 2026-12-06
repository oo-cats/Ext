<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;

final readonly class RegistrationDays implements TaskCondition
{
    public const TYPE = 'users.registration_days';

    public function __construct(private ConnectionInterface $db) {}

    public function definition(): array
    {
        return ['typeKey' => self::TYPE, 'typeVersion' => 1, 'label' => '注册满指定天数',
            'paramsSchema' => ['type' => 'object', 'properties' => [
                'minimum' => ['type' => 'integer', 'title' => '最低注册天数', 'minimum' => 0, 'maximum' => 365000],
            ], 'required' => ['minimum'], 'additionalProperties' => false]];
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
            $joined = $dates->get($subject);
            $registered = $joined === null || $joined < '1000-01-01' ? null : new DateTimeImmutable($joined.' UTC');
            if ($registered === null || $registered > $asOf) {
                $results[$subject] = ['state' => 'unknown', 'reasonCode' => 'registration_date_unavailable'];
                continue;
            }
            $days = (int) self::calendarDate($registered, $zone)->diff($today)->days;
            $results[$subject] = ['state' => $days >= $minimum ? 'met' : 'unmet',
                'progress' => ['current' => (string) $days, 'target' => (string) $minimum, 'unit' => '天']];
        }

        return $results;
    }

    private static function calendarDate(DateTimeImmutable $time, DateTimeZone $zone): DateTimeImmutable
    {
        return new DateTimeImmutable($time->setTimezone($zone)->format('Y-m-d').'T00:00:00Z');
    }
}
