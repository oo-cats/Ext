<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\Discussion\Discussion;
use Flarum\Foundation\ValidationException;
use Flarum\Post\CommentPost;
use Flarum\Post\Event\Deleted;
use Flarum\Post\Post;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\RevisionHistory;
use s9e\TextFormatter\Utils;

final readonly class PostHistory
{
    public const KIND = 'post.content';

    public function __construct(private RevisionHistory $history, private ConnectionInterface $db) {}

    public static function visible(User $actor): Builder
    {
        return Post::query()->whereVisibleTo($actor)->where('posts.type', CommentPost::$type)->whereNull('posts.hidden_at')
            ->whereRelation('discussion', 'discussions.hidden_at', null)
            ->where(static fn ($q) => $q->where('posts.number', '<>', 1)
                ->orWhereRelation('discussion', 'discussions.ext_document_type', null));
    }

    private static function ordinary(Post $post): bool
    {
        return $post instanceof CommentPost && $post->hidden_at === null && $post->discussion->hidden_at === null
            && ((int) $post->number !== 1 || $post->discussion->ext_document_type === null);
    }

    /** The native endpoint already holds the discussion and post locks. */
    public function edit(Post $post, User $actor, array $attributes, callable $save): Post
    {
        $restoring = isset($attributes['extPostExpectedRevision']) || isset($attributes['extPostRestoreRevision']);
        if (!self::ordinary($post)) {
            if ($restoring) throw new ApiError('revision_not_found', 404);
            return $save();
        }

        $id = (string) $post->id;
        $before = (string) $post->content;
        $author = $post->edited_user_id ?? $post->user_id;
        $time = ($post->edited_at ?? $post->created_at)?->format('Y-m-d H:i:s');
        if ($restoring) {
            $actor->assertCan('edit', $post);
            $expected = Input::integer($attributes['extPostExpectedRevision'] ?? null, 'extPostExpectedRevision', 1, PHP_INT_MAX);
            $source = Input::integer($attributes['extPostRestoreRevision'] ?? null, 'extPostRestoreRevision', 1, PHP_INT_MAX);
            if ($this->history->head(self::KIND, $id) !== $expected) {
                throw new ApiError('revision_restore_conflict', 409);
            }
            $versions = $this->history->getMany(self::KIND, $id, [$source, $expected]);
            if ($source === $expected || empty($versions[$source]['published'])) {
                throw new ApiError('revision_not_found', 404);
            }
            if (($versions[$expected]['snapshot']['content'] ?? null) !== $before) {
                throw new ApiError('revision_restore_conflict', 409);
            }
        }

        $saved = $save();
        if (!self::ordinary($saved)) return $saved;
        $content = (string) $saved->content;
        if ($before === $content) return $saved;

        // Allocate a history only on first edit. Unedited posts need no extra rows.
        if ($restoring) {
            $this->checkMedia($saved);
        } elseif ($this->history->head(self::KIND, $id) === null) {
            $this->history->publish(self::KIND, $id, ['content' => $before], $author === null ? null : (int) $author, $time);
        }
        $snapshot = compact('content');
        if ($restoring && $versions[$source]['snapshot']['content'] === $content) {
            $snapshot['restoredFrom'] = $source;
        }
        $this->history->publish(self::KIND, $id, $snapshot, (int) $actor->id);
        return $saved;
    }

    /** Native reference handlers have run. An old source cannot reinstate a removed or inaccessible attachment. */
    private function checkMedia(CommentPost $post): void
    {
        $xml = $post->parsed_content ?? '';
        $ids = array_unique([
            ...Utils::getAttributeValues($xml, 'IMG', 'extattachment'),
            ...Utils::getAttributeValues($xml, 'URL', 'extattachment'),
            ...Utils::getAttributeValues($xml, 'EXTMUSIC', 'target'),
        ]);
        if ($ids === []) return;
        $files = $this->db->table('ext_attachment_refs as r')->join('ext_attachments as a', 'a.id', '=', 'r.attachment_id')
            ->where('r.scope', 'post')->where('r.post_id', $post->id)->whereIn('a.id', $ids)
            ->whereNull('a.trashed_at')->whereNull('a.restricted_at')->sharedLock()->pluck('a.id')->all();
        if (array_diff($ids, $files)) {
            throw new ValidationException(['content' => '旧版本中的附件已不可用，请替换或移除后再保存。']);
        }
    }

    public function deleted(Deleted $event): void
    {
        $id = (string) $event->post->id;
        if ($this->history->head(self::KIND, $id) !== null) $this->history->forget(self::KIND, $id);
    }

    /** Flarum deletes a discussion's posts in bulk without individual Deleted events. */
    public function deletingDiscussion(Discussion $discussion): void
    {
        $heads = $this->db->table('ext_revision_heads')->where('kind', self::KIND)->select('subject');
        foreach ($discussion->posts()->whereIn('posts.id', $heads)->toBase()->select('posts.id')->lazyById(100) as $post) {
            $this->history->forget(self::KIND, (string) $post->id);
        }
    }
}
