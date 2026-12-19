<?php

declare(strict_types=1);

return [
    (new \Flarum\Extend\ServiceProvider())->register(\Local\Ext\Common\PostReferenceServices::class),
    (new \Flarum\Extend\ErrorHandling())->handler(\Local\Ext\Common\ApiError::class, \Local\Ext\Common\NativeError::class),
    (new \Flarum\Extend\Frontend('forum'))->js(__DIR__.'/resources/community.js')->css(__DIR__.'/resources/community.css'),
    (new \Flarum\Extend\Frontend('forum'))->js(__DIR__.'/resources/paged-list.js'),
    ...require __DIR__.'/src/operations-extend.php',
    (new \Flarum\Extend\Frontend('forum'))->js(__DIR__.'/resources/owner-history.js'),
    (new \Flarum\Extend\Frontend('forum'))->js(__DIR__.'/resources/completion-parser.js'),
    (new \Flarum\Extend\Frontend('forum'))->js(__DIR__.'/resources/writing.js'),
    (new \Flarum\Extend\Frontend('forum'))->js(__DIR__.'/resources/editor-completion.js'),
    (new \Flarum\Extend\Frontend('forum'))->js(__DIR__.'/resources/ratings.js'),
    (new \Flarum\Extend\Frontend('forum'))->js(__DIR__.'/resources/member-notices.js'),
    (new \Flarum\Extend\Frontend('forum'))->js(__DIR__.'/resources/member-data.js')->css(__DIR__.'/resources/member-data.css'),
    new \Flarum\Extend\ApiResource(\Local\Ext\Common\MemberNoticeResource::class),
    (new \Flarum\Extend\Notification())
        ->type(\Local\Ext\Common\TaskNotice::class, ['alert'])
        ->type(\Local\Ext\Common\AchievementNotice::class, ['alert'])
        ->type(\Local\Ext\Common\WalletNotice::class, ['alert']),
    (new \Flarum\Extend\Frontend('admin'))->js(__DIR__.'/resources/community.js')->css(__DIR__.'/resources/community.css'),
    (new \Flarum\Extend\Frontend('admin'))->js(__DIR__.'/resources/paged-list.js'),
    (new \Flarum\Extend\Frontend('admin'))->js(__DIR__.'/resources/owner-history.js'),
    (new \Flarum\Extend\Frontend('admin'))->js(__DIR__.'/resources/revision-admin.js')->css(__DIR__.'/resources/revision-admin.css'),
    (new \Flarum\Extend\Routes('api'))
        ->get('/ext/admin/revisions', 'ext.admin.revisions', \Local\Ext\Common\RevisionAdminApi::class)
        ->get('/ext/admin/revisions/{id:[0-9]+}', 'ext.admin.revisions.show', \Local\Ext\Common\RevisionAdminApi::class)
        ->post('/ext/admin/revisions/{id:[0-9]+}/restore', 'ext.admin.revisions.restore', \Local\Ext\Common\RevisionRestoreApi::class),
    (new \Flarum\Extend\Frontend('forum'))
        ->css(__DIR__.'/resources/ui/theme.css')
        ->css(__DIR__.'/resources/ui/components.css')
        ->css(__DIR__.'/resources/ui/layouts.css')
        ->css(__DIR__.'/resources/ui/discussions.css'),
    ...require __DIR__.'/modules/attachments/extend.php',
    ...require __DIR__.'/modules/canvas/extend.php',
    ...require __DIR__.'/modules/lua/extend.php',
    ...require __DIR__.'/modules/music/extend.php',
    ...require __DIR__.'/modules/posts/extend.php',
    ...require __DIR__.'/modules/profile/extend.php',
    ...require __DIR__.'/modules/style/extend.php',
    ...require __DIR__.'/modules/wallet/extend.php',
    ...require __DIR__.'/modules/bounties/extend.php',
    ...require __DIR__.'/modules/shop/extend.php',
    ...require __DIR__.'/modules/invitations/extend.php',
    ...require __DIR__.'/modules/tasks/extend.php',
    ...require __DIR__.'/modules/wiki/extend.php',
    (new \Flarum\Extend\Frontend('forum'))->js(__DIR__.'/resources/ui/appearance.js'),
    (new \Flarum\Extend\Console())->command(\Local\Ext\Common\MemberNoticeCommand::class)
        ->schedule(\Local\Ext\Common\MemberNoticeCommand::class, static fn (\Illuminate\Console\Scheduling\Event $event) =>
            $event->everyMinute()->withoutOverlapping(5)),
];
