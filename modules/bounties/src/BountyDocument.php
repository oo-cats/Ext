<?php

declare(strict_types=1);

namespace Local\Ext\Bounties;

use Closure;
use Flarum\Api\Context;
use Flarum\Discussion\Discussion;
use Flarum\User\User;
use Local\Ext\Common\Input;
use Local\Ext\Posts\Documents\TransactionalDocument;

final readonly class BountyDocument implements TransactionalDocument
{
    public const TYPE = 'bounty.question';

    public function __construct(private Bounties $bounties) {}

    public function prepare(Discussion $discussion, array $type): void {}

    public function save(Discussion $discussion, User $actor, array $fields, array $type, array $templateMedia = []): void
    {
        Input::bad('extDocumentSelection', 'bounty_selection_required');
    }

    public function create(Context $context, array $fields, Closure $publish): Discussion
    {
        return $this->bounties->publish($context->getActor(), $context->body()['data'], $fields, $publish);
    }
}
