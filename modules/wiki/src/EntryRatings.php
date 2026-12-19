<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Discussion\Discussion;
use Flarum\Foundation\ValidationException;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;

final readonly class EntryRatings
{
    public function __construct(private ConnectionInterface $db) {}

    /** Public statistics keyed by discussion ID. The caller supplies visible Wiki entries. */
    public function summaries(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }
        $groups = $this->db->table('ext_wiki_votes')->whereIntegerInRaw('discussion_id', $ids)
            ->selectRaw('discussion_id, score, COUNT(*) AS votes')->groupBy('discussion_id', 'score')
            ->get()->groupBy('discussion_id');
        $result = [];
        foreach ($ids as $id) {
            $count = $sum = $squares = 0;
            $distribution = array_fill(0, 10, 0);
            foreach ($groups[$id] ?? [] as $group) {
                $score = (int) $group->score;
                $votes = (int) $group->votes;
                $distribution[$score - 1] = $votes;
                $count += $votes;
                $sum += $score * $votes;
                $squares += $score * $score * $votes;
            }
            $result[$id] = ['average' => $count ? round($sum / $count, 1) : null, 'count' => $count,
                'distribution' => $distribution, 'variance' => $count > 1 ? max(0.0, ($squares - $sum * $sum / $count) / ($count - 1)) : null];
        }
        return $result;
    }

    public function viewerState(Discussion $entry, User $actor): array
    {
        $score = $actor->isGuest() ? null : $this->db->table('ext_wiki_votes')
            ->where(['discussion_id' => $entry->id, 'user_id' => $actor->id])->value('score');

        return ['myScore' => $score === null ? null : (int) $score, 'canRate' => !$actor->isGuest() && $this->enabled($entry)];
    }

    public function save(Discussion $entry, User $actor, array $input): void
    {
        $actor->assertRegistered();
        if (!$this->enabled($entry)) {
            throw new ApiError('rating_disabled');
        }
        if (!array_key_exists('score', $input) || ($input['score'] !== null
            && (!is_int($input['score']) || $input['score'] < 1 || $input['score'] > 10))) {
            throw new ValidationException(['score' => '请输入 1–10 的整数，或撤回评分。']);
        }
        $votes = $this->db->table('ext_wiki_votes');
        $key = ['discussion_id' => $entry->id, 'user_id' => $actor->id];
        if ($input['score'] === null) {
            $votes->where($key)->delete();
        } else {
            $votes->upsert([[...$key, 'score' => $input['score']]], array_keys($key), ['score']);
        }
    }

    public function enabled(Discussion $entry): bool
    {
        return WikiPost::isDiscussion($entry);
    }
}
