<?php

declare(strict_types=1);

use Flarum\Extend;
use Illuminate\Contracts\Container\Container;
use Local\Ext\Lua\Extend\Scripting;
use Local\Ext\Shop\BundleProduct;
use Local\Ext\Shop\Entitlements;
use Local\Ext\Shop\Extend\Shop;
use Local\Ext\Shop\GrantApi;
use Local\Ext\Shop\LuaEvents;
use Local\Ext\Shop\Registry;
use Local\Ext\Shop\ShopApi;

return [
    (new Shop())->productType(Entitlements::class)
        ->productType(static fn (Registry $registry, Container $container) => $container->make(BundleProduct::class, ['registry' => $registry])),
    (new Scripting())->provider(LuaEvents::class),
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/forum.js')->css(__DIR__.'/resources/forum.css')
        ->route('/shop', 'ext.shop')
        ->route('/shop/products/{id:[0-9]+}', 'ext.shop.product')
        ->route('/shop/orders', 'ext.shop.orders')
        ->route('/shop/orders/{id:[0-9]+}', 'ext.shop.order')
        ->route('/u/{username}/backpack', 'ext.shop.backpack'),
    (new Extend\Frontend('forum'))->css(__DIR__.'/resources/checkout.css'),
    (new Extend\Frontend('forum'))->css(__DIR__.'/resources/backpack.css'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/management.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/grants.js'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/admin.js')->css(__DIR__.'/resources/admin.css'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/reward.js'),
    (new Extend\Routes('api'))
        ->get('/ext/shop/items', 'ext.shop.items', \Local\Ext\Shop\BackpackApi::class)
        ->get('/ext/shop/items/{id:[0-9]+}/sources', 'ext.shop.items.sources', \Local\Ext\Shop\BackpackApi::class)
        ->get('/ext/shop/grants', 'ext.shop.grants', GrantApi::class)
        ->get('/ext/{admin:admin}/shop/{resource:grants|grant-products}', 'ext.shop.admin.grants', GrantApi::class)
        ->get('/ext/{admin:admin}/shop/grants/{id:[0-9]+}', 'ext.shop.admin.grant', GrantApi::class)
        ->post('/ext/{admin:admin}/shop/grants', 'ext.shop.admin.grants.create', GrantApi::class)
        ->post('/ext/{admin:admin}/shop/grants/{id:[0-9]+}/revocations', 'ext.shop.admin.grants.revoke', GrantApi::class)
        ->get('/ext/shop/{resource:products|orders}', 'ext.shop.index', ShopApi::class)
        ->get('/ext/shop/{resource:products|orders}/{id:[0-9]+}', 'ext.shop.show', ShopApi::class)
        ->get('/ext/shop/{resource:products}/{id:[0-9]+}/{action:preview}', 'ext.shop.preview', ShopApi::class)
        ->post('/ext/shop/{resource:quotes|orders}', 'ext.shop.create', ShopApi::class)
        ->post('/ext/shop/{resource:orders}/{id:[0-9]+}/{action:refund-requests}', 'ext.shop.refunds.request', ShopApi::class)
        ->post('/ext/{admin:admin}/shop/{resource:orders}/{id:[0-9]+}/{action:refund-rejections}', 'ext.shop.refunds.reject', ShopApi::class)
        ->get('/ext/{admin:admin}/shop/{resource:orders}/{id:[0-9]+}', 'ext.shop.admin.order', ShopApi::class)
        ->get('/ext/{admin:admin}/shop/{resource:orders}', 'ext.shop.admin.orders', ShopApi::class)
        ->get('/ext/{admin:admin}/shop/{resource:products|product-types}', 'ext.shop.admin.index', ShopApi::class)
        ->get('/ext/{admin:admin}/shop/{resource:products}/{id:[0-9]+}', 'ext.shop.admin.show', ShopApi::class)
        ->post('/ext/{admin:admin}/shop/{resource:products}', 'ext.shop.admin.create', ShopApi::class)
        ->patch('/ext/{admin:admin}/shop/{resource:products}/{id:[0-9]+}', 'ext.shop.admin.edit', ShopApi::class)
        ->post('/ext/{admin:admin}/shop/{resource:orders}/{id:[0-9]+}/refunds', 'ext.shop.admin.refund', ShopApi::class),
];
