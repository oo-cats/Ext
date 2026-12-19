<?php

declare(strict_types=1);

use Flarum\Api\Context;
use Flarum\Api\Resource\ForumResource;
use Flarum\Api\Schema;
use Flarum\Extend;
use Local\Ext\Common\Operations;
use Local\Ext\Common\OperationsApi;
use Local\Ext\Common\OperationsOverview;
use Local\Ext\Common\ReportNotice;

return [
    (new Extend\ApiResource(ForumResource::class))->fields(static fn () => [
        Schema\Arr::make('extOperations')->get(static fn (mixed $model, Context $ctx) => Operations::permissions($ctx->getActor())),
    ]),
    (new Extend\Notification())->type(ReportNotice::class, ['alert']),
    (new Extend\Frontend('forum'))
        ->route('/manage', 'ext.manage')
        ->route('/manage/{section:[a-z]+}', 'ext.manage.section')
        ->route('/manage/{section:[a-z]+}/{id:[a-z0-9]+}', 'ext.manage.item')
        ->route('/reports/{id:[0-9]+}', 'ext.report')
        ->route('/todo', 'ext.todo')
        ->js(__DIR__.'/../resources/operations.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/../resources/members.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/../resources/todo.js')->css(__DIR__.'/../resources/todo.css'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/../modules/wallet/js/management.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/../resources/overview.js'),
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/../resources/moderation.js')
        ->css(__DIR__.'/../resources/operations.css'),
    (new Extend\Routes('api'))
        ->get('/ext/admin/overview', 'ext.operations.overview', OperationsOverview::class)
        ->get('/ext/admin/overview/{detail:transactions}', 'ext.operations.ledger', OperationsOverview::class)
        ->get('/ext/reports/{id:[0-9]+}', 'ext.report.show', OperationsApi::class)
        ->post('/ext/reports', 'ext.report.create', OperationsApi::class)
        ->post('/ext/reports/{id:[0-9]+}/appeals', 'ext.report.appeal', OperationsApi::class)
        ->get('/ext/admin/{area:reports|history|attachments}', 'ext.operations.index', OperationsApi::class)
        ->get('/ext/admin/{area:reports}/{id:[0-9]+}', 'ext.operations.case', OperationsApi::class)
        ->post('/ext/admin/{area:reports}/{id:[0-9]+}/decisions', 'ext.operations.decision', OperationsApi::class)
        ->get('/ext/admin/{area:attachments}/{id:[a-f0-9]{32}}', 'ext.operations.file', OperationsApi::class)
        ->post('/ext/admin/{area:attachments}/{id:[a-f0-9]{32}}/restrictions', 'ext.operations.restrict', OperationsApi::class)
        ->get('/ext/admin/{area:styles}/versions/{id:[0-9]+}/usage', 'ext.operations.style', OperationsApi::class)
        ->post('/ext/admin/{area:styles}/versions/{id:[0-9]+}/availability', 'ext.operations.availability', OperationsApi::class),
];
