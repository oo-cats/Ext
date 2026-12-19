<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Local\Ext\Common\ApiError;

final readonly class ReasonModeration
{
    public function __construct(private ConnectionInterface $db, private PostActivity $activity) {}

    public static function version(object $rating): string
    {
        return $rating->reason_version ?? hash('sha256', $rating->reason);
    }

    private function query(string $type, string $id): Builder
    {
        if ($type === 'tip' && preg_match('/^[1-9][0-9]{0,18}$/D', $id)) {
            return $this->db->table('ext_post_tips')->where('id', $id)->whereNotNull('transaction_id');
        }
        if ($type === 'rating' && preg_match('/^([1-9][0-9]{0,9}):([1-9][0-9]{0,9})$/D', $id, $match)) {
            return $this->db->table('ext_post_ratings')->where(['post_id' => $match[1], 'user_id' => $match[2]]);
        }
        throw new ApiError('target_not_found', 404);
    }

    public function read(User $actor, string $type, string $id, bool $moderator, bool $lock): array
    {
        $query = $this->query($type, $id);
        $postId = $type === 'rating' ? explode(':', $id)[0] : (string) (clone $query)->value('post_id');
        $post = $this->activity->find($actor, $postId, $lock);
        if ($post->discussion === null || $post->discussion->hidden_at !== null ||
            ($type === 'rating' && PostActivity::isWiki($post))) {
            throw new ApiError('target_not_found', 404);
        }
        if ($moderator && !$actor->can('hidePosts', $post->discussion)) {
            throw new ApiError('permission_denied', 403);
        }
        $row = ($lock ? $query->lockForUpdate() : $query)->first();
        if ($row === null || $row->reason === '') {
            throw new ApiError('target_not_found', 404);
        }

        return ['postId' => $postId, 'discussionId' => (string) $post->discussion_id, 'number' => (int) $post->number,
            'ownerId' => (string) ($row->sender_id ?? $row->user_id), 'label' => $row->reason,
            'version' => $type === 'rating' ? self::version($row) : $id, 'hidden' => (bool) $row->reason_hidden];
    }

    public function change(string $type, string $id, bool $hidden): void
    {
        $this->query($type, $id)->update(['reason_hidden' => $hidden]);
    }
}
