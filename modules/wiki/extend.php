<?php

declare(strict_types=1);

use Flarum\Api\Resource\DiscussionResource;
use Flarum\Api\Resource\ForumResource;
use Local\Ext\Wiki\BangumiApi;
use Local\Ext\Wiki\CollectionApi;
use Local\Ext\Wiki\ForumFields;
use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Saving as DiscussionSaving;
use Flarum\Api\Schema;
use Flarum\Extend;
use Flarum\Post\Post;
use Local\Ext\Attachments\AttachmentScope;
use Local\Ext\Attachments\PostAccess;
use Local\Ext\Wiki\WikiImages;
use Local\Ext\Wiki\Defaults;
use Local\Ext\Wiki\EntryPolicy;
use Local\Ext\Wiki\Markup;
use Local\Ext\Wiki\Extend\NativeWiki;
use Local\Ext\Wiki\Extend\Wiki;
use Local\Ext\Wiki\Services;
use Local\Ext\Wiki\WikiApi;
use Local\Ext\Wiki\WikiPost;
use Local\Ext\Wiki\WikiTags;

return [
    (new Extend\ServiceProvider())->register(Services::class),
    (new Wiki())->entryType(Defaults::entryType()),
    new NativeWiki(),
    new AttachmentScope(WikiImages::SCOPE, PostAccess::class),
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/forum.js')->css(__DIR__.'/resources/directory.css')
        ->route('/wiki', 'ext.wiki'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/bangumi.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/collection.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/content.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/autocomplete.js'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/bangumi.js'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/collection.js'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/content.js')->css(__DIR__.'/resources/directory.css'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/autocomplete.js'),
    (new Extend\Formatter())
        ->configure([Markup::class, 'configure'])
        ->parse([Markup::class, 'parse'])
        ->render([Markup::class, 'render']),
    (new Extend\ApiResource(ForumResource::class))->fields(ForumFields::class),
    (new Extend\ApiResource(DiscussionResource::class))->fields(static fn () => [
        Schema\Integer::make('extWikiRevision')->property('ext_wiki_revision')->visible(WikiPost::isDiscussion(...)),
        Schema\Arr::make('extWikiFields')->writableOnCreate()->visible(false)->set(static function (): void {}),
    ]),
    (new Extend\Routes('api'))
        ->post('/ext/wiki/bangumi/{action:search|preview}', 'ext.wiki.bangumi', BangumiApi::class)
        ->post('/ext/wiki/preview', 'ext.wiki.preview', \Local\Ext\Wiki\Preview::class)
        ->get('/ext/wiki/{resource:categories}', 'ext.wiki.categories', WikiApi::class)
        ->get('/ext/wiki/{search:suggestions|tag-suggestions}', 'ext.wiki.suggestions', WikiApi::class)
        ->get('/ext/wiki/entries', 'ext.wiki.entries', WikiApi::class)
        ->get('/ext/wiki/entries/{id:[0-9]+}', 'ext.wiki.entries.show', WikiApi::class)
        ->get('/ext/wiki/entries/{id:[0-9]+}/{action:edit|content}', 'ext.wiki.entries.read', WikiApi::class)
        ->get('/ext/wiki/entries/{id:[0-9]+}/collection', 'ext.wiki.collections.read', CollectionApi::class)
        ->patch('/ext/wiki/entries/{id:[0-9]+}/collection', 'ext.wiki.collections.update', CollectionApi::class)
        ->patch('/ext/wiki/entries/{id:[0-9]+}', 'ext.wiki.entries.edit', WikiApi::class)
        ->put('/ext/wiki/entries/{id:[0-9]+}/{action:rating}', 'ext.wiki.entries.rate', WikiApi::class),
    (new Extend\Event())
        ->listen(DiscussionSaving::class, [WikiTags::class, 'validate']),
    (new Extend\Policy())->modelPolicy(Post::class, EntryPolicy::class),
];
