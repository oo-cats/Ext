<?php

declare(strict_types=1);

use Flarum\Api\Resource\DiscussionResource;
use Flarum\Api\Schema;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Local\Ext\Bounties\AwardNotification;
use Local\Ext\Bounties\BountyApi;
use Local\Ext\Bounties\BountyDocument;
use Local\Ext\Bounties\DiscussionResourceBounty;
use Local\Ext\Bounties\DiscussionModeration;
use Local\Ext\Bounties\WorkCommand;
use Local\Ext\Posts\Extend\Documents;

return [
    (new Documents())->type(BountyDocument::class, [
        'typeKey' => BountyDocument::TYPE,
        'typeVersion' => 1,
        'label' => '悬赏问答',
        'editorKey' => 'bounty',
    ]),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/forum.js')->css(__DIR__.'/resources/forum.css')->css(__DIR__.'/resources/post-card.css'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/admin.js')->css(__DIR__.'/resources/admin.css')->css(__DIR__.'/resources/post-card.css'),
    (new Extend\Notification())->type(AwardNotification::class, ['alert']),
    (new Extend\Notification())->type(\Local\Ext\Bounties\DeadlineNotice::class, ['alert']),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/inbox.js'),
    (new Extend\Console())->command(WorkCommand::class)
        ->schedule(WorkCommand::class, static fn (ScheduledEvent $event) => $event->everyMinute()->withoutOverlapping()),
    (new Extend\ApiResource(DiscussionResource::class))->fields(static fn () => [
        Schema\Attribute::make('extBounty')->property('ext_bounty')
            ->visible(static fn (Discussion $discussion) => $discussion->getAttribute('ext_bounty') !== null),
    ])->endpoint(['index', 'show', 'create', 'update'], DiscussionResourceBounty::class)
        ->endpoint(['delete', 'update'], DiscussionModeration::class),
    (new Extend\Routes('api'))
        ->get('/ext/bounties/{action:options|inbox}', 'ext.bounties.options', BountyApi::class)
        ->get('/ext/bounties/{action:publish-requests}/{requestId:[a-fA-F0-9-]{36}}', 'ext.bounties.receipt', BountyApi::class)
        ->get('/ext/bounties/{id:[0-9]+}', 'ext.bounties.show', BountyApi::class)
        ->post('/ext/bounties/{id:[0-9]+}/{action:award}', 'ext.bounties.award', BountyApi::class)
        ->get('/ext/{admin:admin}/bounties', 'ext.bounties.admin.index', BountyApi::class)
        ->get('/ext/{admin:admin}/bounties/{action:config}', 'ext.bounties.admin.config', BountyApi::class)
        ->post('/ext/{admin:admin}/bounties/{id:[0-9]+}/{action:cancel|retry-refund}', 'ext.bounties.admin.close', BountyApi::class),
];
