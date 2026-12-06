<?php

declare(strict_types=1);

use Flarum\Api\Resource\ForumResource;
use Flarum\Api\Schema;
use Flarum\Extend;
use Local\Ext\Attachments\AttachmentScope;
use Local\Ext\Shop\Extend\Shop;
use Local\Ext\Style\PostThemeProduct;
use Local\Ext\Style\PostThemeStylesheet;
use Local\Ext\Style\StyleAccess;
use Local\Ext\Style\StyleApi;
use Local\Ext\Style\StyleProduct;

return [
    new AttachmentScope('style-version', StyleAccess::class),
    (new Shop())->productType(StyleProduct::class)->productType(PostThemeProduct::class),
    (new Extend\Frontend('common'))->jsDirectory(__DIR__.'/js/dist'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/post-theme-render.js')->css(__DIR__.'/resources/post-theme.css'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/post-theme-render.js')->css(__DIR__.'/resources/post-theme.css'),
    (new Extend\Frontend('forum'))->route('/styles/edit', 'ext.styles.edit')->js(__DIR__.'/js/workbench.js')->css(__DIR__.'/resources/forum.css'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/workbench.js')->css(__DIR__.'/resources/forum.css'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/admin.js'),
    (new Extend\ApiResource(ForumResource::class))->fields(static fn () => [
        Schema\Boolean::make('extCanDesignStyles')->get(static fn ($value, $context) => $context->getActor()->hasPermission('local-ext.styles.design')),
        Schema\Boolean::make('extCanManageShop')->get(static fn ($value, $context) => $context->getActor()->hasPermission('local-ext.shop.manage')),
    ]),
    (new Extend\Routes('api'))
        ->get('/ext/styles/post-themes/{id:[1-9][0-9]{0,18}}.css', 'ext.styles.post-theme-css', PostThemeStylesheet::class)
        ->get('/ext/styles/{resource:targets|available|for-sale|designs}', 'ext.styles.index', StyleApi::class)
        ->get('/ext/styles/{resource:versions|designs|for-sale}/{id:[0-9]+}', 'ext.styles.show', StyleApi::class)
        ->post('/ext/styles/{resource:designs|preview}', 'ext.styles.create', StyleApi::class)
        ->patch('/ext/styles/{resource:designs}/{id:[0-9]+}', 'ext.styles.update', StyleApi::class)
        ->delete('/ext/styles/{resource:designs}/{id:[0-9]+}', 'ext.styles.delete', StyleApi::class)
        ->put('/ext/styles/{resource:designs}/{id:[0-9]+}/{action:archive}', 'ext.styles.archive', StyleApi::class)
        ->post('/ext/styles/{resource:designs}/{id:[0-9]+}/{action:publications}', 'ext.styles.publish', StyleApi::class),
];
