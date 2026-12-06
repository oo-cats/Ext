<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\Api\Context;
use Flarum\Api\Endpoint\Endpoint;
use Flarum\Post\Post;

final readonly class PostResourceActivity
{
    public function __construct(private PostActivity $activity) {}

    public function __invoke(Endpoint $endpoint): Endpoint
    {
        return $endpoint->beforeSerialization(function (Context $context, array|Post $result): void {
            $posts = is_array($result) ? $result['models'] : [$result];
            ReplyBranch::addVisibility($context, $posts);
            $this->activity->decorate($context->getActor(), $posts);
        });
    }
}
