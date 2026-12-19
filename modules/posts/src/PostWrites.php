<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\Api\Context;
use Flarum\Api\Endpoint\Delete;
use Flarum\Api\Endpoint\Endpoint;
use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Illuminate\Database\ConnectionInterface;

final readonly class PostWrites
{
    public function __construct(private ConnectionInterface $db, private IndexPostReferences $references,
        private PostHistory $history) {}

    public function __invoke(Endpoint $endpoint): Endpoint
    {
        if ($endpoint instanceof Delete) return $this->deleteDiscussion($endpoint);
        $native = clone $endpoint;

        return $endpoint->action(function (Context $context) use ($native) {
            $attributes = $context->body()['data']['attributes'] ?? [];
            $content = $attributes['content'] ?? null;
            if (!is_string($content)) {
                return $native->process($context);
            }
            $post = $context->model;
            if ($post instanceof Post && $post->exists) {
                return $this->db->transaction(function () use ($post, $context, $native, $attributes) {
                    $discussion = Discussion::query()->lockForUpdate()->findOrFail($post->discussion_id);
                    $current = Post::query()->where('discussion_id', $discussion->id)->lockForUpdate()
                        ->findOrFail($post->id)->setRelation('discussion', $discussion);

                    return $this->history->edit($current, $context->getActor(), $attributes,
                        static fn () => $native->process($context->withModel($current)));
                }, 3);
            }
            if (isset($attributes['extParentPostId']) || isset($attributes['extDraftReplyToPostId'])) {
                $id = $context->body()['data']['relationships']['discussion']['data']['id'] ?? null;
                if (is_string($id) || is_int($id)) {
                    // Validate and insert a targeted reply under the same discussion lock as a move.
                    return $this->db->transaction(static function () use ($context, $native, $id) {
                        Discussion::query()->lockForUpdate()->findOrFail($id, ['id']);
                        return $native->process($context);
                    }, 3);
                }
            }
            if ($this->db->transactionLevel() === 0 && $this->references->mayReference($content)) {
                return $this->db->transaction(fn () => $native->process($context), 3);
            }

            return $native->process($context);
        });
    }

    private function deleteDiscussion(Endpoint $endpoint): Endpoint
    {
        $native = clone $endpoint;

        return $endpoint->action(function (Context $context) use ($native) {
            return $this->db->transaction(function () use ($context, $native) {
                $locked = Discussion::query()->lockForUpdate()->findOrFail($context->model->getKey());
                $this->history->deletingDiscussion($locked);

                // Detach the short-reply tree before MySQL cascades the discussion delete (bug #121443).
                $locked->posts()->whereNotNull('ext_parent_post_id')->toBase()->update(['ext_parent_post_id' => null]);

                return $native->process($context->withModel($locked));
            });
        });
    }
}
