<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Illuminate\Database\ConnectionInterface;
use Local\Ext\Tasks\ActivityCount;
use Local\Ext\Tasks\ConditionBatch;
use Local\Ext\Tasks\ConditionSchedule;
use Local\Ext\Tasks\TaskCondition;

final readonly class SentTipCount implements TaskCondition, ConditionSchedule
{
    public const TYPE = 'posts.sent_tip_count';

    public function __construct(private ConnectionInterface $db) {}

    public function definition(): array
    {
        return ['typeKey' => self::TYPE, 'typeVersion' => 1, 'readableProgress' => true, 'label' => '送出的帖子打赏次数',
            'paramsSchema' => ['type' => 'object', 'properties' => [
                'minimum' => ActivityCount::minimum('最低成功打赏次数'), ...ActivityCount::timeFields(),
            ], 'required' => ['minimum'], 'additionalProperties' => false]];
    }

    public function schedule(array $params): array
    {
        return ['sources' => [], 'periodic' => false, 'historical' => true];
    }

    public function evaluateMany(ConditionBatch $batch): array
    {
        $tips = $this->db->table('ext_post_tips')->whereNotNull('transaction_id');
        $limit = $batch->formal ? $batch->params['minimum'] : null;

        return ActivityCount::evaluate($batch, '次打赏', static fn ($subjects, $window) => ActivityCount::rows(
            ActivityCount::during(clone $tips, 'created_at', $window), $subjects, 'sender_id', 'id', $limit));
    }
}
