<?php

declare(strict_types=1);

use Flarum\Extend;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Local\Ext\Lua\Admin;
use Local\Ext\Lua\Business\AcknowledgementController;
use Local\Ext\Lua\Business\Provider;
use Local\Ext\Lua\Business\ReplyGuard;
use Local\Ext\Lua\Extend\Scripting;
use Local\Ext\Lua\Services;
use Local\Ext\Lua\V2\Admin as WorkflowAdmin;
use Local\Ext\Lua\V2\Provider as WorkflowProvider;
use Local\Ext\Lua\V2\WorkflowNotice;
use Local\Ext\Lua\WorkCommand;

return [
    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/admin.js')
        ->css(__DIR__.'/resources/admin.less'),
    (new Extend\ServiceProvider())->register(Services::class),
    (new Scripting())->provider(Provider::class)->provider(WorkflowProvider::class),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/forum.js'),
    (new Extend\Notification())->type(WorkflowNotice::class, ['alert']),
    (new Extend\Console())->command(WorkCommand::class)
        ->schedule(WorkCommand::class, static fn (ScheduledEvent $event) => $event->everyMinute()),
    (new Extend\Event())->listen(\Flarum\Post\Event\Saving::class, ReplyGuard::class),
    (new Extend\Routes('api'))
        ->get('/ext/lua/v2/{section:catalog|control|scripts|bindings|runs|events}', 'ext.lua.v2.index', WorkflowAdmin::class)
        ->post('/ext/lua/v2/{section:events}/{key:[0-9]+}/{action:retry}', 'ext.lua.v2.event.retry', WorkflowAdmin::class)
        ->post('/ext/lua/v2/{section:scripts|runs}', 'ext.lua.v2.create', WorkflowAdmin::class)
        ->put('/ext/lua/v2/{section:control}', 'ext.lua.v2.global', WorkflowAdmin::class)
        ->get('/ext/lua/v2/{section:scripts|bindings|runs}/{key:[a-z0-9_.-]+}', 'ext.lua.v2.show', WorkflowAdmin::class)
        ->get('/ext/lua/v2/{section:scripts}/{key:[a-z0-9_.-]+}/{action:versions}', 'ext.lua.v2.versions', WorkflowAdmin::class)
        ->get('/ext/lua/v2/{section:runs}/{key:[0-9]+}/{action:items|report}', 'ext.lua.v2.items', WorkflowAdmin::class)
        ->put('/ext/lua/v2/{section:scripts|bindings}/{key:[a-z0-9_.-]+}', 'ext.lua.v2.update', WorkflowAdmin::class)
        ->put('/ext/lua/v2/{section:scripts|bindings}/{key:[a-z0-9_.-]+}/{action:archive}', 'ext.lua.v2.archive', WorkflowAdmin::class)
        ->delete('/ext/lua/v2/{section:scripts}/{key:[a-z0-9_.-]+}', 'ext.lua.v2.delete', WorkflowAdmin::class)
        ->post('/ext/lua/v2/{section:scripts|bindings|runs}/{key:[a-z0-9_.-]+}/{action:publish|control|confirm|cancel}', 'ext.lua.v2.command', WorkflowAdmin::class)
        ->get('/ext/lua/{section:catalog|scripts|bindings|runs}', 'ext.lua.index', Admin::class)
        ->post('/ext/lua/{section:scripts|preview}', 'ext.lua.create', Admin::class)
        ->get('/ext/lua/{section:scripts|runs}/{key:[a-z0-9_.-]+}', 'ext.lua.show', Admin::class)
        ->put('/ext/lua/{section:scripts|bindings}/{key:[a-z0-9_.-]+}', 'ext.lua.update', Admin::class)
        ->post('/ext/lua/{section:scripts|runs}/{key:[a-z0-9_.-]+}/{action:publish|confirm|cancel}', 'ext.lua.command', Admin::class)
        ->put('/ext/lua/acknowledgements/{id:[0-9]+}', 'ext.lua.acknowledgements.update', AcknowledgementController::class),
];
