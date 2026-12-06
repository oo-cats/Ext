<?php

declare(strict_types=1);

use Flarum\Api\Context;
use Flarum\Api\Endpoint\Endpoint;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\Api\Resource\ForumResource;
use Flarum\Api\Resource\PostResource;
use Flarum\Api\Schema;
use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Saving as DiscussionSaving;
use Flarum\Extend;
use Flarum\Post\Event;
use Flarum\Post\Post;
use Flarum\User\Event\Registered;
use Local\Ext\Canvas\ArchiveMarkup;
use Local\Ext\Posts\Documents\TypeApi;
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

return [
    new \Local\Ext\Attachments\AttachmentScope('post-template', \Local\Ext\Posts\Documents\TemplateMedia::class),
    (new Scripting())->provider(LuaSettings::class),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/document-types.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/theme.js'),
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/forum.js')
        ->css(__DIR__.'/../../resources/forum.css')
        ->css(__DIR__.'/resources/reply.css'),
    ...require __DIR__.'/drafts.php',
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/post-templates.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/content.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/music.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/typography.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/image-completion.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/activity.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/social-notifications.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/../canvas/js/archive-completion.js'),
    (new Extend\Formatter())
        ->configure([TableOfContents::class, 'configure'])
        ->configure([ArchiveMarkup::class, 'configure'])
        ->render([ArchiveMarkup::class, 'render'])
        ->configure([MusicMarkup::class, 'configure'])
        ->render([MusicMarkup::class, 'render'])
        ->configure([ImageLayout::class, 'configure'])
        ->configure([Typography::class, 'configure']),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/admin.js'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/music.js'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/../canvas/js/archive-completion.js'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/image-completion.js'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/typography.js'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/content.js'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/document-types.js'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/document-types-admin.js'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/post-templates-admin.js'),
    (new Extend\Settings())
        ->default(PostThemeChoices::SETTING, '1')
        ->default('local-ext.shortReplyDepth', '1')
        ->serializeToForum('extShortReplyDepth', 'local-ext.shortReplyDepth', static fn ($value) => ShortReply::allowedDepth($value)),
    (new Extend\ApiResource(ForumResource::class))->fields(static fn () => [
        Schema\Attribute::make('extTypography')->get(static fn () => Typography::editorOptions()),
    ]),
    (new Extend\ApiResource(PostResource::class))
        ->fields(PostThemeProjection::class)
        ->fields(static fn () => [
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
        ->endpoint('create', PostWrites::class)
        ->endpoint('create', DocumentWrites::class)
        ->endpoint('delete', static function (Endpoint $endpoint): Endpoint {
            $native = clone $endpoint;

            return $endpoint->action(static function (Context $context) use ($native) {
                /** @var Discussion $discussion */
                $discussion = $context->model;

                return $discussion->getConnection()->transaction(static function () use ($discussion, $context, $native) {
                    $locked = $discussion->newQuery()->lockForUpdate()->findOrFail($discussion->getKey());

                    // Detach the short-reply tree before MySQL cascades the discussion delete (bug #121443).
                    $locked->posts()->whereNotNull('ext_parent_post_id')->toBase()->update(['ext_parent_post_id' => null]);

                    return $native->process($context->withModel($locked));
                });
            });
        }),
    (new Extend\Routes('api'))
        ->get('/ext/posts/me/{resource:theme|theme-options}', 'ext.posts.theme.show', PostThemeApi::class)
        ->put('/ext/posts/me/{resource:theme}', 'ext.posts.theme.update', PostThemeApi::class)
        ->get('/ext/document-types', 'ext.document-types', TypeApi::class)
        ->get('/ext/{admin:admin}/document-types', 'ext.document-types.admin', TypeApi::class)
        ->put('/ext/{admin:admin}/document-types', 'ext.document-types.update', TypeApi::class)
        ->get('/ext/post-templates', 'ext.post-templates', TemplateApi::class)
        ->get('/ext/{admin:admin}/post-templates', 'ext.post-templates.admin', TemplateApi::class)
        ->put('/ext/{admin:admin}/post-templates', 'ext.post-templates.update', TemplateApi::class)
        ->post('/ext/{admin:admin}/post-templates/preview', 'ext.post-templates.preview', TemplateApi::class)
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
        ->listen(Event\Posted::class, [ShortReply::class, 'notify']),
    (new Extend\Notification())
        ->type(ShortReplyNotification::class, ['alert'])
        ->driver('alert', ReplyAlertDriver::class),
    (new Extend\Conditional())->whenExtensionEnabled('flarum-subscriptions', static fn () => [
        (new Extend\Event())->listen(Registered::class, FollowNewDiscussions::class),
    ]),
];
