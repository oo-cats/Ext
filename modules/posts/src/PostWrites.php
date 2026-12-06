<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\Api\Context;
use Flarum\Api\Endpoint\Endpoint;
use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Illuminate\Database\ConnectionInterface;

final readonly class PostWrites
{
    public function __construct(private ConnectionInterface $db, private IndexPostReferences $references) {}

    public function __invoke(Endpoint $endpoint): Endpoint
    {
        $native = clone $endpoint;

        return $endpoint->action(function (Context $context) use ($native) {
            $content = $context->body()['data']['attributes']['content'] ?? null;
            if (!is_string($content)) {
                return $native->process($context);
            }
            $post = $context->model;
            if ($post instanceof Post && $post->exists) {
                return $this->db->transaction(static function () use ($post, $context, $native) {
                    $discussion = Discussion::query()->lockForUpdate()->findOrFail($post->discussion_id);
                    $current = Post::query()->lockForUpdate()->findOrFail($post->id)->setRelation('discussion', $discussion);

                    return $native->process($context->withModel($current));
                }, 3);
            }
            if ($this->db->transactionLevel() === 0 && $this->references->mayReference($content)) {
                return $this->db->transaction(fn () => $native->process($context), 3);
            }

            return $native->process($context);
        });
    }
}
