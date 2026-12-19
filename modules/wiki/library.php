<?php

declare(strict_types=1);

use Flarum\Extend;
use Illuminate\Console\Scheduling\Event;
use Local\Ext\Wiki\DocumentSearchApi;
use Local\Ext\Wiki\LibraryApi;
use Local\Ext\Wiki\LibraryNotice;
use Local\Ext\Wiki\LibraryUpdates;

return [
    (new Extend\Frontend('forum'))->route('/wiki/search', 'ext.wiki.search')
        ->js(__DIR__.'/js/search.js')->css(__DIR__.'/resources/search.css'),
    (new Extend\Frontend('forum'))->route('/wiki/library', 'ext.wiki.library')
        ->js(__DIR__.'/js/library.js')->css(__DIR__.'/resources/library.css'),
    (new Extend\Notification())->type(LibraryNotice::class, ['alert']),
    (new Extend\Console())->command(LibraryUpdates::class)
        ->schedule(LibraryUpdates::class, static fn (Event $event) => $event->everyMinute()->withoutOverlapping()),
    (new Extend\Routes('api'))
        ->get('/ext/wiki/search', 'ext.wiki.search.index', DocumentSearchApi::class)
        ->get('/ext/wiki/library', 'ext.wiki.library.index', LibraryApi::class)
        ->get('/ext/wiki/entries/{id:[0-9]+}/context', 'ext.wiki.entries.context', LibraryApi::class)
        ->put('/ext/wiki/entries/{id:[0-9]+}/follow', 'ext.wiki.follow.add', LibraryApi::class)
        ->patch('/ext/wiki/entries/{id:[0-9]+}/follow', 'ext.wiki.follow.read', LibraryApi::class)
        ->delete('/ext/wiki/entries/{id:[0-9]+}/follow', 'ext.wiki.follow.remove', LibraryApi::class),
];
