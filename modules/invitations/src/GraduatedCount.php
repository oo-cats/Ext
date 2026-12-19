<?php

declare(strict_types=1);

namespace Local\Ext\Invitations;

use Illuminate\Database\ConnectionInterface;
use Local\Ext\Tasks\ActivityCount;
use Local\Ext\Tasks\ConditionBatch;
use Local\Ext\Tasks\ConditionSchedule;
use Local\Ext\Tasks\TaskCondition;

final readonly class GraduatedCount implements TaskCondition, ConditionSchedule
{
    public const TYPE = 'invitation.graduated_count';
    public const DEPENDENCY = 'invite_award';

    public function __construct(private ConnectionInterface $db) {}

    public function definition(): array
    {
        return ['typeKey' => self::TYPE, 'typeVersion' => 1, 'readableProgress' => true, 'label' => '获得指定成就的受邀人数',
            'paramsSchema' => ['type' => 'object', 'properties' => [
                'achievementId' => ['type' => 'string', 'maxLength' => 19],
                'minimum' => ActivityCount::minimum('最低达标受邀人数'), ...ActivityCount::timeFields(),
            ], 'required' => ['achievementId', 'minimum'], 'additionalProperties' => false]];
    }

    public function schedule(array $params): array
    {
        return ['sources' => [[self::DEPENDENCY, $params['achievementId']]], 'periodic' => false, 'historical' => false];
    }

    public function evaluateMany(ConditionBatch $batch): array
    {
        $achievement = $batch->params['achievementId'];
        if (!$this->db->table('ext_task_definitions')->where(['id' => $achievement, 'mode' => 'award'])->whereNotNull('published_revision')->exists()) {
            return ActivityCount::unavailable($batch, 'graduation_achievement_unavailable');
        }
        $invites = $this->db->table('ext_invitations')->join('ext_achievement_awards as graduation', 'graduation.user_id', '=', 'ext_invitations.invitee_id')
            ->leftJoin('ext_achievement_actions as action', static fn ($join) => $join->on('action.award_id', '=', 'graduation.id')->on('action.revision', '=', 'graduation.revision'))
            ->where(['graduation.achievement_id' => $achievement, 'graduation.status' => 'awarded'])
            ->whereNull('ext_invitations.revoked_at')
            ->whereColumn('ext_invitations.inviter_id', '<>', 'ext_invitations.invitee_id');
        $grammar = $invites->getGrammar();
        $confirmedAt = 'COALESCE('.$grammar->wrap('ext_invitations.activated_at').', '.$grammar->wrap('ext_invitations.confirmed_at').')';
        $awardedAt = 'CASE WHEN '.$grammar->wrap('graduation.revision').' > 1 THEN '.$grammar->wrap('action.created_at')
            .' ELSE '.$grammar->wrap('graduation.awarded_at').' END';
        $date = $this->db->raw('GREATEST('.$confirmedAt.', '.$awardedAt.')');
        $limit = $batch->formal ? $batch->params['minimum'] : null;

        // Both relations have unique keys for the invitee. The activity occurs when the later prerequisite finishes.
        return ActivityCount::evaluate($batch, '人', static fn ($subjects, $window) => ActivityCount::rows(
            ActivityCount::during(clone $invites, $date, $window), $subjects, 'ext_invitations.inviter_id', 'ext_invitations.id', $limit));
    }
}
