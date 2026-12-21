<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\Post\CommentPost;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Wiki\WikiPost;

/** Partition a resolved outline before loading any post bodies. */
final readonly class PostSources
{
    private function __construct(
        public array $retained,
        public array $loadEntries,
        public array $retainedReplies,
        public array $loadReplies,
        public array $order,
    ) {}

    public static function visible(User $actor): Builder
    {
        return WikiPost::publishedPosts($actor)->where('posts.is_approved', true);
    }

    /** The request contains discussion IDs for membership, post IDs for every refresh. */
    public static function resolve(array $selection, array $baseline, array $refreshPostIds): self
    {
        $refresh = array_fill_keys($refreshPostIds, true);
        $retained = $entries = $saved = $replies = $order = [];
        foreach ($selection['chapters'] as $chapter) {
            foreach ($chapter['entries'] as $entry) {
                $id = (int) $entry['id'];
                $old = $baseline['pages'][$id] ?? null;
                $selected = $chapter['replies'][$id] ?? [];
                $order[$id] = array_map('intval', $selected);
                $pinned = array_column($old['replies'] ?? [], null, 'post');
                if ($old && !isset($refresh[$old['post']])) {
                    $retained[$id] = PublicationContent::article($old);
                } else {
                    $entries[] = $id;
                }
                foreach ($order[$id] as $postId) {
                    // A moved reply can still be pinned in its previous discussion.
                    if (isset($saved[$postId]) || isset($replies[$postId])) {
                        throw new ApiError('export_access_changed', 403);
                    }
                    if (isset($pinned[$postId]) && !isset($refresh[$postId])) {
                        $saved[$postId] = $pinned[$postId];
                    } else {
                        $replies[$postId] = $id;
                    }
                }
            }
        }
        return new self($retained, $entries, $saved, $replies, $order);
    }

    /** One budget for all first posts and replies read during this freeze. */
    public static function countBytes(int $bytes, CommentPost $post): int
    {
        $bytes += strlen($post->parsed_content);
        if ($bytes > ExportPlan::MAX_SOURCE_BYTES) {
            throw new ApiError('export_scope_too_large', 422, meta: [
                'discussionId' => (string) $post->discussion_id, 'postId' => (string) $post->id,
            ]);
        }
        return $bytes;
    }

    /** Returns only new or explicitly refreshed replies, in selection order. */
    public function replies(User $actor, int $bytes): array
    {
        $posts = [];
        $pending = $this->loadReplies;
        foreach (array_chunk(array_keys($pending), 100) as $chunk) {
            $rows = self::visible($actor)->whereIntegerInRaw('posts.id', $chunk)->with('discussion')->get()->keyBy('id');
            foreach ($chunk as $id) {
                $post = $rows->get($id);
                if (!$post instanceof CommentPost || $pending[$id] !== (int) $post->discussion_id
                    || !$post->discussion || (int) $post->discussion->first_post_id === $id) {
                    throw new ApiError('export_access_changed', 403);
                }
                $bytes = self::countBytes($bytes, $post);
                $posts[$id] = $post;
            }
        }
        return $posts;
    }

    /** Refresh commands are a set. Changing the selection prunes pending commands. */
    public static function refresh(array $resolved, array $ids, bool $explicit): array
    {
        $members = array_fill_keys($resolved['firstPostIds'], true);
        foreach ($resolved['selection']['chapters'] as $chapter) {
            foreach ($chapter['replies'] ?? [] as $posts) $members += array_fill_keys($posts, true);
        }
        $result = [];
        foreach ($ids as $value) {
            $postId = Input::id($value, 'refreshPostIds');
            if (isset($members[$postId])) $result[$postId] = $postId;
            elseif ($explicit) Input::bad('refreshPostIds');
        }
        return array_values($result);
    }
}
