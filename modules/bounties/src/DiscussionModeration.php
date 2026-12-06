<?php

declare(strict_types=1);

namespace Local\Ext\Bounties;

use Flarum\Api\Context;
use Flarum\Api\Endpoint\Delete;
use Flarum\Api\Endpoint\Endpoint;
use Flarum\Discussion\Discussion;
use Illuminate\Database\ConnectionInterface;

final readonly class DiscussionModeration
{
    public function __construct(private Bounties $bounties, private ConnectionInterface $db) {}

    public function __invoke(Endpoint $endpoint): Endpoint
    {
        $native = clone $endpoint;
        $deleting = $endpoint instanceof Delete;
        return $endpoint->action(function (Context $context) use ($native, $deleting) {
            $discussion = $context->model;
            if ($discussion->ext_document_type !== BountyDocument::TYPE
                || (!$deleting && ($context->body()['data']['attributes']['isHidden'] ?? null) !== true)) {
                return $native->process($context);
            }
            return $this->db->transaction(function () use ($context, $discussion, $native, $deleting) {
                $locked = Discussion::query()->lockForUpdate()->findOrFail($discussion->id);
                $actor = $context->getActor();
                $actor->assertCan($deleting ? 'delete' : 'hide', $locked);
                $this->bounties->moderate($actor, $locked, $deleting ? 'discussion_deleted' : 'discussion_hidden');

                return $native->process($context->withModel($locked));
            }, 3);
        });
    }
}
