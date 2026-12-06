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

    public function summary(Discussion $entry, User $actor): ?array
    {
        if (!$this->enabled($entry)) {
            return null;
        }
        $counts = $this->db->table('ext_wiki_votes')->where('discussion_id', $entry->id)
            ->selectRaw('score, COUNT(*) AS votes')
            ->when(!$actor->isGuest(), static fn ($votes) => $votes->selectRaw(
                'MAX(CASE WHEN user_id = ? THEN 1 ELSE 0 END) AS own_vote', [$actor->id]
            ))
            ->groupBy('score')->get()->keyBy('score');
        $count = 0;
        $sum = 0;
        $squares = 0;
        $own = null;
        $histogram = [];
        foreach (range(1, 10) as $score) {
            $group = $counts->get($score);
            $votesAtScore = (int) ($group->votes ?? 0);
            $count += $votesAtScore;
            $sum += $score * $votesAtScore;
            $squares += $score * $score * $votesAtScore;
            $histogram[] = $votesAtScore;
            if ((int) ($group->own_vote ?? 0) === 1) {
                $own = $score;
            }
        }

        return [
            'myScore' => $own,
            'canRate' => !$actor->isGuest(),
            'average' => $count > 0 ? round($sum / $count, 1) : null,
            'count' => $count,
            'distribution' => $histogram,
            'variance' => $count > 1 ? max(0.0, ($squares - $sum * $sum / $count) / ($count - 1)) : null,
        ];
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
