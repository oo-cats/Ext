<?php

declare(strict_types=1);

namespace Local\Ext\Invitations;

use Illuminate\Database\ConnectionInterface;
use Local\Ext\Tasks\ActivityCount;
use Local\Ext\Tasks\ConditionBatch;
use Local\Ext\Tasks\ConditionSchedule;
use Local\Ext\Tasks\TaskCondition;

final readonly class ConfirmedCount implements TaskCondition, ConditionSchedule
{
    public function __construct(private ConnectionInterface $db) {}

    public function definition(): array
    {
        return ['typeKey' => 'invitation.confirmed_count', 'typeVersion' => 1, 'readableProgress' => true, 'label' => '已验证邮箱的受邀人数',
            'paramsSchema' => ['type' => 'object', 'properties' => [
                'minimum' => ActivityCount::minimum('最低受邀人数'), ...ActivityCount::timeFields(),
            ], 'required' => ['minimum'], 'additionalProperties' => false]];
    }

    public function schedule(array $params): array
    {
        return ['sources' => [], 'periodic' => false, 'historical' => true];
    }

    public function evaluateMany(ConditionBatch $batch): array
    {
        $confirmed = $this->db->raw('COALESCE(activated_at, confirmed_at)');
        $limit = $batch->formal ? $batch->params['minimum'] : null;
        return ActivityCount::evaluate($batch, '人', fn ($subjects, $window) => ActivityCount::rows(
            ActivityCount::during($this->db->table('ext_invitations'), $confirmed, $window),
            $subjects, 'inviter_id', 'id', $limit));
    }
}
