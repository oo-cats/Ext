<?php

declare(strict_types=1);

namespace Local\Ext\Bounties;

use Flarum\Api\Context;
use Flarum\Api\Endpoint\Endpoint;
use Flarum\Discussion\Discussion;

final readonly class DiscussionResourceBounty
{
    public function __construct(private Bounties $bounties) {}

    public function __invoke(Endpoint $endpoint): Endpoint
    {
        return $endpoint->beforeSerialization(function (Context $context, array|Discussion $result): void {
            $this->bounties->decorate($context->getActor(), is_array($result) ? $result['models'] : [$result], $context->listing());
        });
    }
}
