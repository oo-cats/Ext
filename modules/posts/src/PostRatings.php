<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Tasks\PostRechecks;
use Local\Ext\Tasks\Rechecks;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final readonly class PostRatings
{
    public function __construct(private ConnectionInterface $db, private PostActivity $activity, private Rechecks $rechecks) {}

    public function save(User $actor, string $id, array $input): array
    {
        Api::authorize($actor);
        Input::fields($input, ['score', 'reason', 'contentHash'], ['score']);
        $score = $input['score'] === null ? null : self::hundredths($input['score']);
        $reason = trim(Input::text($input['reason'] ?? '', 'reason', 1000, true));
        $hash = $input['contentHash'] ?? null;
        if ($score !== null && (!is_string($hash) || !preg_match('/^[0-9a-f]{64}$/D', $hash))) {
            Input::bad('contentHash');
        }

        return $this->db->transaction(function () use ($actor, $id, $score, $reason, $hash): array {
            $post = $this->activity->find($actor, $id, true);
            if (PostActivity::isWiki($post)) {
                throw new ApiError('post_rating_unavailable');
            }
            if ($score !== null) {
                if (!PostActivity::allowed($actor, $post, 'rate')) {
                    throw new ApiError('cannot_rate_post', 403);
                }
                if ($hash !== PostActivity::contentHash($post)) {
                    throw new ApiError('content_changed');
                }
            }
            $key = ['post_id' => $id, 'user_id' => $actor->id];
            $votes = $this->db->table('ext_post_ratings');
            $before = (clone $votes)->where($key)->first();
            if ($score === null ? $before === null : ($before !== null && (int) $before->score === $score
                && $before->content_hash === $hash && $before->reason === $reason)) {
                return $this->activity->summary($actor, $post);
            }
            $metrics = $this->activity->metrics($id);
            if ($score === null) {
                $votes->where($key)->delete();
            } else {
                $values = ['score' => $score, 'content_hash' => $hash, 'updated_at' => gmdate('Y-m-d H:i:s')];
                if ($before === null || $before->reason !== $reason) {
                    $values += ['reason' => $reason, 'reason_version' => bin2hex(random_bytes(16)), 'reason_hidden' => false];
                }
                $votes->updateOrInsert($key, $values);
            }
            $this->activity->storeMetrics($id, [
                'rating_count' => (int) ($metrics->rating_count ?? 0) - (int) ($before !== null) + (int) ($score !== null),
                'rating_sum' => (int) ($metrics->rating_sum ?? 0) - (int) ($before->score ?? 0) + ($score ?? 0),
            ]);

            if ($post->user_id && ($before === null || $score === null || (int) $before->score !== $score)) {
                $this->rechecks->notify(PostRechecks::SOURCE, PostRechecks::RATING, (string) $post->user_id, Input::iso(gmdate('Y-m-d H:i:s')),
                    observe: true, ratedDiscussion: (int) $post->discussion_id);
            }

            return $this->activity->summary($actor, $post);
        }, 3);
    }

    public static function hundredths(mixed $value, string $field = 'score'): int
    {
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value) || !preg_match('/^(0|[1-9][0-9]?|100)(?:\.([0-9]{1,2}))?$/D', $value, $parts)) {
            Input::bad($field);
        }
        $result = (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
        if ($result > 10000) {
            Input::bad($field);
        }

        return $result;
    }
}
