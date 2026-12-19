<?php

declare(strict_types=1);

use Flarum\Api\Context;
use Flarum\Api\Endpoint\Update;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Api\Resource\NotificationResource;
use Flarum\Api\Resource\ForumResource;
use Flarum\Api\Resource\PostResource;
use Flarum\Api\Schema;
use Flarum\Discussion\Event\Saving as DiscussionSaving;
use Flarum\Extend;
use Flarum\Notification\Notification;
use Flarum\Post\Event;
use Flarum\Post\Post;
use Flarum\User\Event\Registered;
use Local\Ext\Canvas\ArchiveMarkup;
use Local\Ext\Posts\Bookmarks;
use Local\Ext\Posts\PostHistory;
use Local\Ext\Posts\PostHistoryApi;
use Local\Ext\Posts\Documents\TypeApi;
use Local\Ext\Posts\Documents\DocumentBlocks;
use Local\Ext\Posts\Documents\TemplateApi;
use Local\Ext\Posts\Documents\Writes as DocumentWrites;
use Local\Ext\Posts\ImageLayout;
use Local\Ext\Posts\IndexPostReferences;
use Local\Ext\Posts\MusicMarkup;
use Local\Ext\Posts\PostActivityApi;
use Local\Ext\Posts\PostResourceActivity;
use Local\Ext\Posts\PostThemeApi;
use Local\Ext\Posts\PostThemeChoices;
use Local\Ext\Posts\PostThemeProjection;
use Local\Ext\Posts\PostWrites;
use Local\Ext\Posts\ReplyBranch;
use Local\Ext\Posts\ReplyAlertDriver;
use Local\Ext\Posts\FollowNewDiscussions;
use Local\Ext\Posts\ShortReply;
use Local\Ext\Posts\ShortReplyNotification;
use Local\Ext\Posts\LuaSettings;
use Local\Ext\Lua\Extend\Scripting;
use Local\Ext\Posts\TableOfContents;
use Local\Ext\Posts\Typography;
use Local\Ext\Posts\TypographySettings;

return [
    (new \Local\Ext\Common\Extend\Revisions())->type('post.template', '新帖模板', static function ($q, $actor): void {
        if (!$actor->hasPermission('local-ext.posts.types.manage')) $q->whereRaw('1 = 0');
    })->type(PostHistory::KIND, '普通楼层', static function ($q, $actor): void {
        if (!$actor->isAdmin()) $q->whereRaw('1 = 0');
        else $q->whereIn('subject', PostHistory::visible($actor)->select('posts.id'));
    }),
    new \Local\Ext\Attachments\AttachmentScope('post-template-history', \Local\Ext\Posts\Documents\TemplateHistory::class),
    new \Local\Ext\Attachments\AttachmentScope('post-template', \Local\Ext\Posts\Documents\TemplateMedia::class),
    (new Scripting())->provider(LuaSettings::class),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/document-types.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/theme.js'),
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/forum.js')
        ->css(__DIR__.'/../../resources/forum.css')
        ->css(__DIR__.'/resources/reply.css'),
    ...require __DIR__.'/drafts.php',
    ...require __DIR__.'/cleanup.php',
    ...require __DIR__.'/moves.php',
    (new Extend\Frontend('forum'))->route('/bookmarks', 'ext.bookmarks')->js(__DIR__.'/js/post-tools.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/post-templates.js'),
    (new Extend\Frontend('forum'))
        ->route('/post-templates/editor', 'ext.post-templates.editor')
        ->js(__DIR__.'/js/template-composer.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/content.js'),
    (new Extend\Frontend('forum'))->jsDirectory(__DIR__.'/js/dist')
        ->js(__DIR__.'/js/object-properties.js')->css(__DIR__.'/resources/object-properties.css'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/writing-room.js')->css(__DIR__.'/resources/writing-room.css')
        ->css(__DIR__.'/resources/draft-status.css'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/document-blocks.js')->css(__DIR__.'/resources/document-blocks.css'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/music.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/type-selection.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/typography.js')->css(__DIR__.'/resources/typography.css'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/image-completion.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/activity.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/social-notifications.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/../canvas/js/archive-completion.js'),
    (new Extend\Formatter())
        ->configure([TableOfContents::class, 'configure'])
        ->configure([DocumentBlocks::class, 'configure'])
        ->configure([ArchiveMarkup::class, 'configure'])
        ->render([ArchiveMarkup::class, 'render'])
        ->configure([MusicMarkup::class, 'configure'])
        ->render([MusicMarkup::class, 'render'])
        ->configure([ImageLayout::class, 'configure'])
        ->configure([Typography::class, 'configure']),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/admin.js')->css(__DIR__.'/resources/typography-admin.css'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/document-types.js'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/document-types-admin.js'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/post-templates-admin.js'),
    (new Extend\Settings())
        ->default(PostThemeChoices::SETTING, '1')
        ->default('local-ext.shortReplyDepth', '1')
        ->serializeToForum('extShortReplyDepth', 'local-ext.shortReplyDepth', static fn ($value) => ShortReply::allowedDepth($value)),
    (new Extend\ApiResource(ForumResource::class))->fields(static fn () => [
        Schema\Attribute::make('extTypography')->get(static fn () => Typography::editorOptions()),
        Schema\Attribute::make('extDocumentBlocks')->get(static fn () => DocumentBlocks::labels()),
    ]),
    (new Extend\ApiResource(NotificationResource::class))->fields(static fn () => [
        // A native read covers the same post on every page, including likes the client hasn't loaded.
        Schema\Integer::make('extUnreadNotificationCount')
            ->visible(static fn (Notification $notice, Context $context) => $context->endpoint instanceof Update
                && $notice->type === 'postLiked' && $notice->user_id === $context->getActor()->id)
            ->get(static fn (Notification $notice, Context $context) => $context->getActor()->getUnreadNotificationCount()),
    ]),
    (new Extend\ApiResource(PostResource::class))
        ->fields(PostThemeProjection::class)
        ->fields(static fn () => [
            Schema\Boolean::make('extBookmarked')->property('ext_bookmarked')
                ->visible(static fn (Post $post) => $post->getAttribute('ext_bookmarked') !== null),
            Schema\Integer::make('extPostExpectedRevision')->writableOnUpdate()->visible(false)->set(static function (): void {}),
            Schema\Integer::make('extPostRestoreRevision')->writableOnUpdate()->visible(false)->set(static function (): void {}),
            Schema\Integer::make('extParentPostId')
                ->property('ext_parent_post_id')->nullable()->writableOnCreate(),
            Schema\Boolean::make('extHasVisibleNestedReplies')
                ->property('ext_has_visible_nested_replies')
                ->visible(static fn (Post $post) => $post->getAttribute('ext_has_visible_nested_replies') !== null),
            Schema\Boolean::make('extNestedParentVisible')
                ->property('ext_nested_parent_visible')
                ->visible(static fn (Post $post) => $post->getAttribute('ext_nested_parent_visible') !== null),
            Schema\Attribute::make('extPostActivity')
                ->property('ext_post_activity')
                ->visible(static fn (Post $post) => $post->getAttribute('ext_post_activity') !== null),
        ])
        ->endpoint(['index', 'show', 'create', 'update'], PostResourceActivity::class)
        ->endpoint(['create', 'update'], ArchiveMarkup::class)
        ->endpoint(['create', 'update'], PostWrites::class),
    (new Extend\ApiResource(DiscussionResource::class))
        ->fields(static fn () => [
            Schema\Str::make('extDocumentType')->property('ext_document_type')->nullable(),
            Schema\Integer::make('extDocumentVersion')->property('ext_document_version')->nullable(),
            Schema\Arr::make('extDocumentFields')->writableOnCreate()->visible(false)->set(static function (): void {}),
            Schema\Str::make('extDocumentSelection')->writableOnCreate()->visible(false)->set(static function (): void {}),
        ])
        ->endpoint(['create', 'delete'], PostWrites::class)
        ->endpoint('create', DocumentWrites::class),
    (new Extend\Routes('api'))
        ->get('/ext/posts/me/{resource:theme|theme-options}', 'ext.posts.theme.show', PostThemeApi::class)
        ->put('/ext/posts/me/{resource:theme}', 'ext.posts.theme.update', PostThemeApi::class)
        ->get('/ext/admin/typography', 'ext.posts.typography.show', TypographySettings::class)
        ->put('/ext/admin/typography', 'ext.posts.typography.update', TypographySettings::class)
        ->get('/ext/document-types', 'ext.document-types', TypeApi::class)
        ->get('/ext/{admin:admin}/document-types', 'ext.document-types.admin', TypeApi::class)
        ->put('/ext/{admin:admin}/document-types', 'ext.document-types.update', TypeApi::class)
        ->get('/ext/post-templates', 'ext.post-templates', TemplateApi::class)
        ->get('/ext/{admin:admin}/post-templates', 'ext.post-templates.admin', TemplateApi::class)
        ->get('/ext/{admin:admin}/post-templates/{history:history}', 'ext.post-templates.history', TemplateApi::class)
        ->get('/ext/{admin:admin}/post-templates/{history:history}/{id:[0-9]+}', 'ext.post-templates.version', TemplateApi::class)
        ->put('/ext/{admin:admin}/post-templates', 'ext.post-templates.update', TemplateApi::class)
        ->post('/ext/{admin:admin}/post-templates/preview', 'ext.post-templates.preview', TemplateApi::class)
        ->get('/ext/bookmarks', 'ext.bookmarks.list', Bookmarks::class)
        ->put('/ext/posts/{id:[0-9]+}/bookmark', 'ext.bookmarks.save', Bookmarks::class)
        ->delete('/ext/posts/{id:[0-9]+}/bookmark', 'ext.bookmarks.remove', Bookmarks::class)
        ->get('/ext/posts/{id:[0-9]+}/history', 'ext.posts.history', PostHistoryApi::class)
        ->get('/ext/posts/{id:[0-9]+}/history/{revision:[0-9]+}', 'ext.posts.history.show', PostHistoryApi::class)
        ->get('/ext/posts/{id:[0-9]+}/short-replies', 'ext.posts.short-replies', ReplyBranch::class)
        ->get('/ext/posts/{id:[0-9]+}/activity', 'ext.posts.activity', PostActivityApi::class)
        ->put('/ext/posts/{id:[0-9]+}/rating', 'ext.posts.rating', PostActivityApi::class)
        ->post('/ext/posts/{id:[0-9]+}/tips', 'ext.posts.tips', PostActivityApi::class),
    (new Extend\Event())
        ->listen(DiscussionSaving::class, [DocumentWrites::class, 'assign'])
        ->listen(Event\Saving::class, [ShortReply::class, 'validate'])
        ->listen(Event\Saving::class, [ArchiveMarkup::class, 'validate'])
        ->listen(Event\Posted::class, IndexPostReferences::class)
        ->listen(Event\Revised::class, IndexPostReferences::class)
        ->listen(Event\Deleted::class, [PostHistory::class, 'deleted'])
        ->listen(Event\Posted::class, [ShortReply::class, 'notify']),
    (new Extend\Notification())
        ->type(ShortReplyNotification::class, ['alert'])
        ->driver('alert', ReplyAlertDriver::class),
    (new Extend\Conditional())->whenExtensionEnabled('flarum-subscriptions', static fn () => [
        (new Extend\Event())->listen(Registered::class, FollowNewDiscussions::class),
    ]),
];
