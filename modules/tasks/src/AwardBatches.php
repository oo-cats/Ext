<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\Tokens;

final readonly class AwardBatches
{
    public function __construct(private ConnectionInterface $db, private TaskDefinitions $definitions,
        private Achievements $achievements, private Tokens $tokens) {}

    public function preview(User $actor, string $id, array $input): array
    {
        $fields = ['action', 'subjectIds', 'reason', 'definitionRevision'];
        Input::fields($input, $fields, $fields);
        $action = Input::option($input['action'], 'action', ['grant', 'revoke', 'restore']);
        $reason = trim(Input::text($input['reason'], 'reason', 1000));
        $revision = Input::integer($input['definitionRevision'], 'definitionRevision');
        $members = self::members($input['subjectIds']);
        $published = $this->definitions->published($id, 'award');
        if ((int) $published->published_revision !== $revision) {
            throw new ApiError('definition_changed');
        }
        $snapshot = Input::decode($published->snapshot);
        $availability = Progress::availability($published, $snapshot, Progress::now());
        if ($action === 'grant' && !in_array($availability, ['open', 'closed'], true)) {
            throw new ApiError('task_unavailable');
        }
        $names = User::query()->whereVisibleTo($actor)->whereKey($members)->pluck('username', 'id');
        $awards = $this->db->table('ext_achievement_awards')->where('achievement_id', $id)->whereIn('user_id', $members)
            ->get(['id', 'user_id', 'status', 'revision', 'reward_status', 'definition_revision'])->keyBy('user_id');
        $self = $awards->get($actor->id);
        $ownTerms = $action === 'restore' && $self && (int) $self->definition_revision !== $revision
            ? Input::decode($this->definitions->revision($id, (int) $self->definition_revision)->definition) : $snapshot;
        $items = $targets = $seen = [];
        foreach ($members as $member) {
            $existing = $awards->get($member);
            $name = $names->get($member);
            $state = match (true) {
                isset($seen[$member]) => 'duplicate',
                $name === null => 'unavailable',
                $action === 'grant' && $existing !== null => $existing->status,
                $action === 'grant' && $snapshot['fundingAccountId'] === $member && $snapshot['rewards'] !== [] => 'self_funding',
                $action === 'revoke' && $existing?->status !== 'awarded' => 'not_awarded',
                $action === 'restore' && $existing?->status !== 'revoked' => 'not_revoked',
                $action !== 'revoke' && Achievements::selfGift($actor, $member, $ownTerms) => 'grant_self',
                default => 'ready',
            };
            $seen[$member] = true;
            $items[] = ['userId' => $member, 'username' => $name, 'state' => $state,
                'rewardStatus' => $name === null ? null : $existing?->reward_status,
                'awardVersion' => $name !== null && $existing ? (int) $existing->definition_revision : null];
            if ($state === 'ready') {
                $targets[$member] = $existing ? [(string) $existing->id, (int) $existing->revision, $existing->reward_status] : [];
            }
        }

        $token = $targets === [] ? null : $this->tokens->pack('award-batch:'.$actor->id.':'.$id, [
            'batch' => bin2hex(random_bytes(16)), 'until' => time() + 900, 'action' => $action,
            'reason' => $reason, 'targets' => $targets, 'revision' => $revision,
        ]);

        return ['confirmation' => $token, 'items' => $items, 'count' => count($targets), 'action' => $action,
            'closed' => $availability === 'closed', 'rewards' => $action === 'grant' ? $this->definitions->rewardLabels($snapshot['rewards']) : []];
    }

    public function submit(User $actor, string $id, array $body): array
    {
        Input::fields($body, ['confirmation', 'subjectIds'], ['confirmation']);
        $plan = $this->tokens->unpack('award-batch:'.$actor->id.':'.$id, $body['confirmation'], 'confirmation', 'invalid_confirmation');
        if ($plan['until'] <= time()) {
            throw new ApiError('preview_expired');
        }
        $targets = $plan['targets'];
        if (array_key_exists('subjectIds', $body)) {
            $ids = self::members($body['subjectIds']);
            if (array_diff($ids, array_keys($targets))) {
                Input::bad('subjectIds');
            }
            $targets = array_intersect_key($targets, array_flip($ids));
        }

        // A failed subject rolls back independently. The same signed plan can safely retry that subject alone.
        $items = [];
        foreach ($targets as $subject => $expected) {
            $member = (string) $subject;
            try {
                $result = $this->apply($actor, $id, $member, $plan, $expected);
            } catch (ApiError $failure) {
                $result = ['state' => 'failed', 'error' => $failure->reason];
            }
            $items[] = ['userId' => $member] + $result;
        }

        return $items;
    }

    private function apply(User $actor, string $id, string $member, array $plan, array $expected): array
    {
        return $this->db->transaction(function () use ($actor, $id, $member, $plan, $expected): array {
            $key = ['batch_id' => $plan['batch'], 'user_id' => $member];
            $items = $this->db->table('ext_achievement_batch_items');
            if (!$items->insertOrIgnore($key)) {
                return ['state' => 'replayed', 'awardId' => (string) $items->where($key)->lockForUpdate()->value('award_id')];
            }
            if ($plan['action'] === 'grant') {
                [$award, $created] = $this->achievements->award($actor, $id, $member, $plan['reason'], manualRevision: $plan['revision']);
                if (!$created) {
                    throw new ApiError('award_changed');
                }
            } else {
                [$awardId, $revision, $reward] = $expected;
                $status = $plan['action'] === 'restore' ? 'awarded' : 'revoked';
                $award = $this->achievements->update($actor, $id, $awardId, $revision, $status, $plan['reason'],
                    ['subject' => $member, 'reward' => $reward, 'definitionRevision' => $plan['revision']]);
            }
            $items->where($key)->update(['award_id' => $award['id']]);

            return ['state' => 'done', 'awardId' => $award['id']];
        }, 3);
    }

    private static function members(mixed $values): array
    {
        if (!is_array($values) || !array_is_list($values) || $values === [] || count($values) > 50) {
            Input::bad('subjectIds');
        }

        return array_map(static fn ($value) => Input::id($value, 'subjectIds'), $values);
    }
}
