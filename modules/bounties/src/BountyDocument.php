<?php

declare(strict_types=1);

namespace Local\Ext\Bounties;

use Closure;
use Flarum\Api\Context;
use Flarum\Discussion\Discussion;
use Local\Ext\Posts\Documents\TransactionalDocument;

final readonly class BountyDocument implements TransactionalDocument
{
    public const TYPE = 'bounty.question';

    public function __construct(private Bounties $bounties) {}

    public function create(Context $context, array $fields, Closure $publish): Discussion
    {
        return $this->bounties->publish($context->getActor(), $context->body()['data'], $fields, $publish);
    }
}
