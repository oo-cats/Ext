<?php

declare(strict_types=1);

use Flarum\Api\Resource\DiscussionResource;
use Flarum\Api\Schema;
use Flarum\Extend;
use Local\Ext\Posts\MoveApi;

return [
    (new Extend\Routes('api'))
        ->get('/ext/posts/redirects/{discussion:[0-9]+}/{number:[0-9]+}', 'ext.posts.redirect', MoveApi::class)
        ->post('/ext/posts/{id:[0-9]+}/moves/{preview:preview}', 'ext.posts.move.preview', MoveApi::class)
        ->post('/ext/posts/{id:[0-9]+}/moves', 'ext.posts.move', MoveApi::class),
    (new Extend\ApiResource(DiscussionResource::class))->fields(static fn () => [
        Schema\Integer::make('extMovedThrough')->property('ext_moved_through'),
    ]),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/moves.js'),
];
