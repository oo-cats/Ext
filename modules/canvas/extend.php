<?php

declare(strict_types=1);

use Flarum\Extend;
use Flarum\Api\Resource\ForumResource;
use Local\Ext\Canvas\ForumFields;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Local\Ext\Canvas\Assets;
use Local\Ext\Canvas\CanvasApi;
use Local\Ext\Canvas\InternalApi;
use Local\Ext\Canvas\LuaCanvas;
use Local\Ext\Canvas\RolloverCommand;
use Local\Ext\Canvas\WorkCommand;
use Local\Ext\Lua\Extend\Scripting;

$api = new Extend\Routes('api');
$base = '/ext/canvas/boards';
$board = $base.'/{board:[1-9][0-9]*}';
$admin = '/ext/{admin:admin}/canvas/boards';
$managed = $admin.'/{board:[1-9][0-9]*}';
$draft = $board.'/drafts/{draft:[a-f0-9]{32}}';
$session = $board.'/sessions/{session:[a-f0-9]{32}}';
$layer = '/layers/{layer:[1-9][0-9]*}';
$media = '/media/{media:[a-f0-9]{32}}';
$period = $board.'/periods/{period:[1-9][0-9]*}';
$managedPeriod = $managed.'/periods/{period:[1-9][0-9]*}';
$postPeriod = '/ext/canvas/posts/{post:[1-9][0-9]*}/boards/{board:[1-9][0-9]*}/periods/{period:[1-9][0-9]*}';
foreach ([
    ['get', $base, 'boards'], ['get', $admin, 'admin-boards'], ['get', $board, 'board'],
    ['get', $board.'/{action:workspace|view|layers}', 'read'],
    ['post', $board.'/{action:drafts|sessions|tickets}', 'create'],
    ['post', $board.'/{action:danmaku}', 'danmaku-send'],
    ['put', $period.'/danmaku/{seq:[1-9][0-9]*}/{action:like}', 'danmaku-like'],
    ['put', $period.'/danmaku/{seq:[1-9][0-9]*}/{action:withdraw}', 'danmaku-withdraw'],
    ['get', $board.'/{action:periods}', 'periods'],
    ['get', $board.'/{action:periods}/{period:[1-9][0-9]*}', 'period'],
    ['get', $period.'/{action:layers|danmaku}', 'period-content'],
    ['get', str_replace('/periods/', '/{action:periods}/', $postPeriod), 'post-period'],
    ['get', $postPeriod.'/{action:layers|danmaku}', 'post-period-content'],
    ['put', $postPeriod.'/danmaku/{seq:[1-9][0-9]*}/{action:withdraw}', 'post-danmaku-withdraw'],
    ['get', str_replace('/drafts/', '/{action:drafts}/', $draft), 'draft'],
    ['put', str_replace('/drafts/', '/{action:drafts}/', $draft), 'save'],
    ['delete', str_replace('/drafts/', '/{action:drafts}/', $draft), 'discard'],
    ['post', $draft.'/{action:publications}', 'publish'],
    ['post', $session.'/{action:seats}', 'join'],
    ['patch', str_replace('/sessions/', '/{action:sessions}/', $session), 'session'],
    ['patch', $session.'/{action:seats}/{seat:[a-f0-9]{32}}', 'renew'],
    ['delete', $session.'/{action:seats}/{seat:[a-f0-9]{32}}', 'leave'],
    ['get', $session.'/{action:snapshot}', 'snapshot'],
    ['get', $session.'/{action:members}', 'members'],
    ['post', $session.'/{action:removals}', 'removals'],
    ['delete', $session.'/{action:restrictions}/{restriction:[a-f0-9]{32}}', 'lift-restriction'],
    ['put', $board.$layer.'/{action:like}', 'like'],
    ['delete', $board.'/{action:layers}/{layer:[1-9][0-9]*}', 'remove-own'],
    ['post', $draft.'/{action:media}', 'media'],
    ['patch', $draft.'/{action:media}/{media:[a-f0-9]{32}}', 'media-set'],
    ['delete', $draft.'/{action:media}/{media:[a-f0-9]{32}}', 'media-remove'],
    ['get', $board.'/{action:facts}/me', 'facts'],
    ['post', $managed.'/{action:facts}/check', 'facts-check'],
    ['get', $managed.'/{action:settings|render-status|history|session-status}', 'admin-read'],
    ['get', $managed.'/{action:history}/{version:[1-9][0-9]*}', 'history'],
    ['get', $managed.'/{action:layers}', 'admin-layers'],
    ['patch', $managed.'/{action:settings}', 'settings'],
    ['post', $managed.'/actions/{action:archive|reset|rollback|unlock}', 'manage'],
    ['delete', $managed.'/{action:layers}/{layer:[1-9][0-9]*}', 'remove'],
    ['get', $managed.'/{action:periods}', 'admin-periods'],
    ['get', $managed.'/{action:periods}/{period:[1-9][0-9]*}', 'admin-period'],
    ['get', $managedPeriod.'/{action:layers}', 'admin-period-layers'],
    ['get', $managedPeriod.'/{action:danmaku}', 'admin-period-danmaku'],
    ['put', $managedPeriod.'/danmaku/{seq:[1-9][0-9]*}/{action:moderation}', 'admin-danmaku-visibility'],
    ['delete', $managedPeriod.'/{action:layers}/{layer:[1-9][0-9]*}', 'admin-remove-period-layer'],
] as [$method, $path, $name]) {
    $api->$method($path, 'ext.canvas.'.$name, CanvasApi::class);
}
foreach ([
    $board.'/{assetAction:assets}/{version:[1-9][0-9]*}/{variant:desktop|mobile|hover}',
    $board.'/view/{assetAction:assets}/{version:[1-9][0-9]*}/{variant:background}',
    $board.'/{assetAction:hit|export}',
    $board.'/{assetAction:media}/{media:[a-f0-9]{32}}',
    $draft.'/{assetAction:thumb}',
    $board.'/view/{assetAction:segments}/{version:[1-9][0-9]*}[/{segment:[0-9]+}]',
    $board.'/view/{version:[1-9][0-9]*}'.$layer.'/{assetAction:stickers}/{media:[a-f0-9]{32}}',
    $board.'/view/{version:[1-9][0-9]*}'.$layer.'/{assetAction:thumb|raster}',
    $board.'/view'.$layer.'/{assetAction:thumb|raster}',
    $managed.'/history/{version:[1-9][0-9]*}/{assetAction:export|preview}',
    $managed.'/history/{version:[1-9][0-9]*}'.$layer.'/{assetAction:stickers}/{media:[a-f0-9]{32}}',
    $managed.'/history/{version:[1-9][0-9]*}'.$layer.'/{assetAction:thumb}',
    $period.'/{assetAction:assets}/{version:[1-9][0-9]*}/{variant:desktop|mobile}',
    $period.'/{assetAction:hit|export}',
    $period.$layer.'/{assetAction:thumb|raster}',
    $period.$layer.'/{assetAction:stickers}/{media:[a-f0-9]{32}}',
    $managedPeriod.$layer.'/{assetAction:thumb}',
    $postPeriod.'/{assetAction:assets}/{version:[1-9][0-9]*}/{variant:desktop|mobile|background}',
    $postPeriod.'/{assetAction:hit}',
    $postPeriod.$layer.'/{assetAction:thumb|raster}',
    $board.'/view/{version:[1-9][0-9]*}'.$layer.'/{assetAction:focus}[/{side:below|above}]',
    $postPeriod.$layer.'/{assetAction:focus}[/{side:below|above}]',
] as $i => $path) {
    $api->get($path, 'ext.canvas.asset.'.$i, Assets::class);
}
$api->post('/ext/canvas/internal/{internal:redeem|control}', 'ext.canvas.internal', InternalApi::class);

return [
    (new \Local\Ext\Common\Extend\Revisions())->type('canvas.board', '画板', unavailable: 'revision_use_canvas_controls')
        ->type('canvas.layer', '画板图层', unavailable: 'revision_use_canvas_controls')
        ->type('canvas.archive', '画板归档', unavailable: 'revision_use_canvas_controls'),
    $api,
    (new Extend\ApiResource(ForumResource::class))->fields(ForumFields::class),
    (new Extend\Event())->listen(\Flarum\User\Event\Deleted::class, \Local\Ext\Canvas\Accounts::class),
    (new Extend\Csrf())->exemptRoute('ext.canvas.internal'),
    (new Scripting())->provider(LuaCanvas::class),
    (new Extend\Console())->command(WorkCommand::class)->schedule(WorkCommand::class, static fn (ScheduledEvent $event) => $event->everyMinute()->withoutOverlapping()),
    (new Extend\Console())->command(RolloverCommand::class)->schedule(RolloverCommand::class, static fn (ScheduledEvent $event) => $event->everyMinute()->withoutOverlapping()),
    (new Extend\Frontend('forum'))->jsDirectory(__DIR__.'/js/dist')->jsDirectory(__DIR__.'/js/editor'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/live-client.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/danmaku.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/banner.js'),
    (new Extend\Frontend('forum'))->route('/canvas/edit', 'ext.canvas.edit')->js(__DIR__.'/js/forum.js')->css(__DIR__.'/resources/forum.css'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/admin.js')->css(__DIR__.'/resources/admin.css'),
];
