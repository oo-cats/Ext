<?php

declare(strict_types=1);

use Flarum\Extend;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Local\Ext\Lua\Business\AcknowledgementController;
use Local\Ext\Lua\Business\ReplyGuard;
use Local\Ext\Lua\Extend\Scripting;
use Local\Ext\Lua\Services;
use Local\Ext\Lua\V2\Admin;
use Local\Ext\Lua\V2\Provider;
use Local\Ext\Lua\V2\WorkflowNotice;
use Local\Ext\Lua\WorkCommand;

return [
    (new \Local\Ext\Common\Extend\Revisions())->type('lua.script', 'Lua 脚本', editor: \Local\Ext\Lua\Library::class),
    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/admin.js')
        ->css(__DIR__.'/resources/admin.less'),
    (new Extend\ServiceProvider())->register(Services::class),
    (new Scripting())->provider(Provider::class),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/forum.js'),
    (new Extend\Notification())->type(WorkflowNotice::class, ['alert']),
    (new Extend\Console())->command(WorkCommand::class)
        ->schedule(WorkCommand::class, static fn (ScheduledEvent $event) => $event->everyMinute()),
    (new Extend\Event())->listen(\Flarum\Post\Event\Saving::class, ReplyGuard::class),
    (new Extend\Routes('api'))
        ->get('/ext/lua/{section:catalog|control|scripts|bindings|runs|events}', 'ext.lua.index', Admin::class)
        ->post('/ext/lua/{section:events}/{key:[0-9]+}/{action:retry}', 'ext.lua.event.retry', Admin::class)
        ->post('/ext/lua/{section:scripts|runs}', 'ext.lua.create', Admin::class)
        ->put('/ext/lua/{section:control}', 'ext.lua.global', Admin::class)
        ->get('/ext/lua/{section:scripts|bindings|runs}/{key:[a-z0-9_.-]+}', 'ext.lua.show', Admin::class)
        ->get('/ext/lua/{section:scripts}/{key:[a-z0-9_.-]+}/{action:versions}', 'ext.lua.versions', Admin::class)
        ->get('/ext/lua/{section:runs}/{key:[0-9]+}/{action:items|report}', 'ext.lua.items', Admin::class)
        ->put('/ext/lua/{section:scripts|bindings}/{key:[a-z0-9_.-]+}', 'ext.lua.update', Admin::class)
        ->put('/ext/lua/{section:scripts|bindings}/{key:[a-z0-9_.-]+}/{action:archive}', 'ext.lua.archive', Admin::class)
        ->delete('/ext/lua/{section:scripts}/{key:[a-z0-9_.-]+}', 'ext.lua.delete', Admin::class)
        ->post('/ext/lua/{section:scripts|bindings|runs}/{key:[a-z0-9_.-]+}/{action:publish|control|confirm|cancel}', 'ext.lua.command', Admin::class)
        ->put('/ext/lua/acknowledgements/{id:[0-9]+}', 'ext.lua.acknowledgements.update', AcknowledgementController::class),
];
