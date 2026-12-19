<?php

declare(strict_types=1);

use Flarum\Extend;
use Flarum\Api\Resource\ForumResource;
use Flarum\Api\Schema;
use Flarum\User\Event\Deleted;
use Local\Ext\Attachments\AttachmentScope;
use Local\Ext\Common\OwnerRevisionApi;
use Local\Ext\Profile\ProfileAccess;
use Local\Ext\Profile\ProfileApi;
use Local\Ext\Profile\Profiles;
use Local\Ext\Profile\ProfileTabContent;
use Local\Ext\Profile\ShowcaseImageAccess;
use Local\Ext\Profile\ShowcaseStorageApi;
use Local\Ext\Profile\ShowcaseTemplateApi;
use Local\Ext\Profile\ShowcaseTemplateAsset;
use Local\Ext\Profile\Templates;

$showcaseTemplatePath = '/ext/showcase-templates/{key:[a-z][a-z0-9_.-]{0,95}}/{version:[1-9][0-9]{0,9}}';
$profileTab = '{tabId:[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}}';

return [
    (new \Local\Ext\Common\Extend\Revisions())->type('profile', '个人资料', static fn ($q, $actor) => $q->where('subject', (string) $actor->id), \Local\Ext\Profile\Profiles::class)
        ->type('showcase.template', '展柜模板', editor: \Local\Ext\Profile\ShowcaseTemplates::class),
    (new Extend\Frontend('common'))->jsDirectory(__DIR__.'/js/preview-dist'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/showcase-storage.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/template-preview.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/showcases.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/forum.js')
        ->route('/u/{username}/tabs/'.$profileTab, 'ext.profile.tab', ProfileTabContent::class)
        ->jsDirectory(__DIR__.'/js/dist')->css(__DIR__.'/resources/forum.css'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/showcase-storage.js'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/template-preview.js'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/showcases.js')
        ->jsDirectory(__DIR__.'/js/dist')->css(__DIR__.'/resources/forum.css'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/admin-template-code.js')->css(__DIR__.'/resources/admin-template-code.css'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/admin-template-settings.js')->css(__DIR__.'/resources/admin-template-settings.css'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/admin-templates.js')->css(__DIR__.'/resources/admin-templates.css'),
    new AttachmentScope('profile', ProfileAccess::class),
    new AttachmentScope('profile-showcase', ShowcaseImageAccess::class),
    (new Extend\ApiResource(ForumResource::class))->fields(static fn () => [
        Schema\Attribute::make('extShowcaseTemplates')->get(Templates::cardTypes(...)),
        Schema\Boolean::make('extCanPublishShowcaseTemplates')->get(static fn ($value, $context) => $context->getActor()->isAdmin()),
    ]),
    (new Extend\Event())->listen(Deleted::class, [Profiles::class, 'deleted']),
    (new Extend\Routes('api'))
        ->get('/ext/showcase-templates', 'ext.showcase-templates.index', ShowcaseTemplateApi::class)
        ->post('/ext/showcase-templates', 'ext.showcase-templates.create', ShowcaseTemplateApi::class)
        ->get($showcaseTemplatePath, 'ext.showcase-templates.show', ShowcaseTemplateApi::class)
        ->patch($showcaseTemplatePath, 'ext.showcase-templates.save', ShowcaseTemplateApi::class)
        ->delete($showcaseTemplatePath, 'ext.showcase-templates.delete', ShowcaseTemplateApi::class)
        ->put($showcaseTemplatePath.'/{action:archive}', 'ext.showcase-templates.archive', ShowcaseTemplateApi::class)
        ->get($showcaseTemplatePath.'/{action:releases}', 'ext.showcase-templates.releases', ShowcaseTemplateApi::class)
        ->post($showcaseTemplatePath.'/{action:publications}', 'ext.showcase-templates.publish', ShowcaseTemplateApi::class)
        ->put($showcaseTemplatePath.'/{action:active}', 'ext.showcase-templates.active', ShowcaseTemplateApi::class)
        ->get('/ext/showcase-template-assets/{hash:[0-9a-f]{64}}.js', 'ext.showcase-template-asset', ShowcaseTemplateAsset::class)
        ->get('/ext/profiles/{id:[1-9][0-9]{0,9}}', 'ext.profiles.show', ProfileApi::class)
        ->get('/ext/profiles/{id:[1-9][0-9]{0,9}}/{appearance:appearance}', 'ext.profiles.appearance', ProfileApi::class)
        ->get('/ext/profiles/{id:[1-9][0-9]{0,9}}/tabs/'.$profileTab, 'ext.profiles.tab', ProfileApi::class)
        ->get('/ext/profiles/me/history', 'ext.profiles.history', OwnerRevisionApi::class)
        ->get('/ext/profiles/me/history/{revisionId:[0-9]+}', 'ext.profiles.history.show', OwnerRevisionApi::class)
        ->post('/ext/profiles/me/history/{revisionId:[0-9]+}/restore', 'ext.profiles.history.restore', OwnerRevisionApi::class)
        ->get('/ext/profiles/me/showcase-options/{type:recent|wiki|anime-grid|achievements|music|canvas|ownPosts}', 'ext.profiles.showcase-options', ProfileApi::class)
        ->get('/ext/profiles/me/showcase-storage/{cardId:[0-9a-f-]{36}}', 'ext.profiles.showcase-storage.show', ShowcaseStorageApi::class)
        ->patch('/ext/profiles/me/showcase-storage/{cardId:[0-9a-f-]{36}}', 'ext.profiles.showcase-storage.update', ShowcaseStorageApi::class)
        ->get('/ext/profiles/me/{action:draft}', 'ext.profiles.draft', ProfileApi::class)
        ->get('/ext/profiles/me/{action:preview-activity}', 'ext.profiles.preview-activity', ProfileApi::class)
        ->get('/ext/profiles/me/{action:showcase-catalog}', 'ext.profiles.showcase-catalog', ProfileApi::class)
        ->put('/ext/profiles/me/{action:draft}', 'ext.profiles.save', ProfileApi::class)
        ->post('/ext/profiles/me/{action:preview}', 'ext.profiles.preview', ProfileApi::class)
        ->post('/ext/profiles/me/{action:publications}', 'ext.profiles.publish', ProfileApi::class),
];
