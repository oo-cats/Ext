<?php

declare(strict_types=1);

namespace Local\Ext\Invitations;

use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\Input;
use Local\Ext\Tasks\ConditionBatch;
use Local\Ext\Tasks\TaskCondition;

final readonly class ConfirmedCount implements TaskCondition
{
    public function __construct(private ConnectionInterface $db) {}

    public function definition(): array
    {
        return ['typeKey' => 'invitation.confirmed_count', 'typeVersion' => 1, 'label' => '已验证邮箱的受邀人数',
            'paramsSchema' => ['type' => 'object', 'properties' => [
                'minimum' => ['type' => 'integer', 'title' => '最低人数', 'minimum' => 1, 'maximum' => 10000],
            ], 'required' => ['minimum'], 'additionalProperties' => false]];
    }

    public function evaluateMany(ConditionBatch $batch): array
    {
        $minimum = $batch->params['minimum'];
        $query = $this->db->table('ext_invitations')->whereIn('inviter_id', $batch->subjectIds)
            ->where('confirmed_at', '<=', Input::time($batch->asOf, 'asOf'))
            ->when($batch->window['from'], static fn ($q, $from) => $q->where('confirmed_at', '>=', Input::time($from, 'from')))
            ->when($batch->window['until'], static fn ($q, $until) => $q->where('confirmed_at', '<', Input::time($until, 'until')));
        $counts = $query->selectRaw('inviter_id, COUNT(*) AS amount')->groupBy('inviter_id')->pluck('amount', 'inviter_id');
        $result = [];
        foreach ($batch->subjectIds as $id) {
            $count = (int) ($counts[$id] ?? 0);
            $result[$id] = ['state' => $count >= $minimum ? 'met' : 'unmet',
                'progress' => ['current' => (string) $count, 'target' => (string) $minimum, 'unit' => '人']];
        }

        return $result;
    }
}
