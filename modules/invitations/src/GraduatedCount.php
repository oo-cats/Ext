<?php

declare(strict_types=1);

namespace Local\Ext\Invitations;

use Illuminate\Database\ConnectionInterface;
use Local\Ext\Tasks\ActivityCount;
use Local\Ext\Tasks\ConditionBatch;
use Local\Ext\Tasks\TaskCondition;

final readonly class GraduatedCount implements TaskCondition
{
    public const TYPE = 'invitation.graduated_count';
    public const DEPENDENCY = 'invite_award';

    public function __construct(private ConnectionInterface $db) {}

    public function definition(): array
    {
        return ['typeKey' => self::TYPE, 'typeVersion' => 1, 'label' => '获得指定成就的受邀人数',
            'paramsSchema' => ['type' => 'object', 'properties' => [
                'achievementId' => ['type' => 'string', 'maxLength' => 19],
                'minimum' => ActivityCount::minimum('最低达标受邀人数'), ...ActivityCount::timeFields(),
            ], 'required' => ['achievementId', 'minimum'], 'additionalProperties' => false]];
    }

    public function evaluateMany(ConditionBatch $batch): array
    {
        $achievement = $batch->params['achievementId'];
        if (!$this->db->table('ext_task_definitions')->where(['id' => $achievement, 'mode' => 'award'])->whereNotNull('published_revision')->exists()) {
            return ActivityCount::unavailable($batch, 'graduation_achievement_unavailable');
        }
        $invites = $this->db->table('ext_invitations')->join('ext_achievement_awards as graduation', 'graduation.user_id', '=', 'ext_invitations.invitee_id')
            ->where(['graduation.achievement_id' => $achievement, 'graduation.status' => 'awarded'])
            ->whereNull('ext_invitations.revoked_at')->whereNotNull('ext_invitations.confirmed_at')
            ->whereColumn('ext_invitations.inviter_id', '<>', 'ext_invitations.invitee_id');
        $grammar = $invites->getGrammar();
        $date = $this->db->raw('GREATEST('.$grammar->wrap('ext_invitations.confirmed_at').', '.$grammar->wrap('graduation.awarded_at').')');
        $limit = $batch->formal ? $batch->params['minimum'] : null;

        // Both relations have unique keys for the invitee. The activity occurs when the later prerequisite finishes.
        return ActivityCount::evaluate($batch, '人', static fn ($subjects, $window) => ActivityCount::rows(
            ActivityCount::during(clone $invites, $date, $window), $subjects, 'ext_invitations.inviter_id', 'ext_invitations.id', $limit));
    }
}
