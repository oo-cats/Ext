<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\Post\Event\Posted;
use Flarum\Post\Event\Revised;
use Flarum\Post\Post;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;

final readonly class IndexPostReferences
{
    /** @param list<class-string<PostReferenceHandler>> $handlers */
    public function __construct(private ConnectionInterface $db, private Container $container, private array $handlers) {}

    public function mayReference(string $source): bool
    {
        foreach ($this->handlers as $handler) {
            if ($handler::hasReference($source, false)) {
                return true;
            }
        }

        return false;
    }

    /** First-post publication still holds the write transaction. */
    public function adoptTemplateMedia(Post $post, array $media): void
    {
        if ($media === []) {
            return;
        }
        foreach ($this->handlers as $handler) {
            if ($handler::hasReference($post->parsed_content ?? '', true)) {
                $this->container->make($handler)->sync($post, $media);
            }
        }
    }

    public function __invoke(Posted|Revised $event): void
    {
        $post = $event->post;
        $parsed = $post->parsed_content ?? '';
        $previous = $event instanceof Revised ? $event->oldContent : '';
        $handlers = array_filter($this->handlers, static fn (string $handler): bool =>
            $handler::hasReference($parsed, true) || $handler::hasReference($previous, false));
        if ($handlers === []) {
            return;
        }

        $sync = function () use ($post, $handlers): void {
            $saved = Post::query()->lockForUpdate()->find($post->id, [
                'id', 'type', 'discussion_id', 'number', 'content', 'user_id', 'edited_user_id',
            ]);
            if ($saved === null) {
                return;
            }
            if ($post->relationLoaded('discussion')) {
                $saved->setRelation('discussion', $post->getRelation('discussion'));
            }
            foreach ($handlers as $handler) {
                $this->container->make($handler)->sync($saved);
            }
        };

        if ($this->db->transactionLevel() > 0) {
            $sync();
        } else {
            $this->db->transaction($sync, 3);
        }
    }
}
