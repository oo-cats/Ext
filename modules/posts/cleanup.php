<?php

declare(strict_types=1);

use Flarum\Extend;
use Flarum\Post\Event\Hidden;
use Flarum\Post\Event\Restored;
use Local\Ext\Posts\PostCleanup;
use Local\Ext\Posts\PostCleanupApi;

return [
    (new Extend\Routes('api'))
        ->get('/ext/admin/posts/cleanup', 'ext.posts.cleanup.list', PostCleanupApi::class)
        ->post('/ext/admin/posts/cleanup/{preview:preview}', 'ext.posts.cleanup.preview', PostCleanupApi::class)
        ->post('/ext/admin/posts/cleanup', 'ext.posts.cleanup.apply', PostCleanupApi::class),
    (new Extend\Event())
        ->listen(Hidden::class, [PostCleanup::class, 'visibilityChanged'])
        ->listen(Restored::class, [PostCleanup::class, 'visibilityChanged']),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/cleanup.js'),
];
