<?php

declare(strict_types=1);

use Flarum\Extend;
use Flarum\Foundation\Paths;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Local\Ext\Attachments\AttachmentMarkup;
use Local\Ext\Attachments\AttachmentScope;
use Local\Ext\Attachments\AudioController;
use Local\Ext\Attachments\FileController;
use Local\Ext\Attachments\FolderApi;
use Local\Ext\Attachments\InspectionController;
use Local\Ext\Attachments\LibraryApi;
use Local\Ext\Attachments\PostAccess;
use Local\Ext\Attachments\QuotaApi;
use Local\Ext\Attachments\UsageApi;
use Local\Ext\Attachments\WorkCommand;

return [
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/editor.js')->css(__DIR__.'/resources/editor.css'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/paste.js')->css(__DIR__.'/resources/paste.css'),
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/forum.js')
        ->css(__DIR__.'/resources/forum.css')
        ->route('/attachments', 'ext.attachments'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/picker.js'),
    (new Extend\Frontend('admin'))->css(__DIR__.'/resources/editor.css'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/admin.js'),
    (new Extend\Filesystem())->disk('ext-files', static fn (Paths $paths) => ['root' => $paths->storage]),
    new AttachmentScope('post', PostAccess::class),
    (new Extend\Formatter())->configure(AttachmentMarkup::class),
    (new Extend\Console())->command(WorkCommand::class)
        ->schedule(WorkCommand::class, static fn (ScheduledEvent $event) => $event->everyFiveMinutes()),
    (new Extend\Routes('api'))
        ->get('/ext/attachments', 'ext.attachments.library', LibraryApi::class)
        ->get('/ext/attachments/{id:[a-f0-9]{32}}/references', 'ext.attachments.references', UsageApi::class)
        ->get('/ext/attachments/folders', 'ext.attachments.folders', FolderApi::class)
        ->post('/ext/attachments/{view:paths}', 'ext.attachments.paths', FolderApi::class)
        ->post('/ext/attachments/folders', 'ext.attachments.folders.create', FolderApi::class)
        ->patch('/ext/attachments/folders/{folder:[1-9][0-9]{0,18}}', 'ext.attachments.folders.update', FolderApi::class)
        ->delete('/ext/attachments/folders/{folder:[1-9][0-9]{0,18}}', 'ext.attachments.folders.delete', FolderApi::class)
        ->patch('/ext/attachments/files/{attachment:[a-f0-9]{32}}', 'ext.attachments.files.update', FolderApi::class)
        ->delete('/ext/attachments/{kind:images|audio|documents}/{id:[a-f0-9]{32}}', 'ext.attachments.trash', LibraryApi::class)
        ->post('/ext/attachments/{kind:images|audio|documents}/{id:[a-f0-9]{32}}/restore', 'ext.attachments.restore', LibraryApi::class)
        ->post('/ext/attachments/{kind:images|documents}', 'ext.attachments.files.upload', FileController::class)
        ->get('/ext/attachments/images/{id:[a-f0-9]{32}}/{thumbnail:thumbnail}', 'ext.attachments.images.thumbnail', FileController::class)
        ->get('/ext/attachments/{kind:images|documents}/{id:[a-f0-9]{32}}', 'ext.attachments.files.show', FileController::class)
        ->post('/ext/admin/attachments/{id:[a-f0-9]{32}}/inspections', 'ext.attachments.inspect', InspectionController::class)
        ->get('/ext/admin/attachments/quota', 'ext.attachments.quota', QuotaApi::class)
        ->put('/ext/admin/attachments/quota', 'ext.attachments.quota.update', QuotaApi::class)
        ->get('/ext/admin/attachments/quota/{id:[1-9][0-9]{0,9}}', 'ext.attachments.quota.user', QuotaApi::class)
        ->put('/ext/admin/attachments/quota/{id:[1-9][0-9]{0,9}}', 'ext.attachments.quota.user.update', QuotaApi::class)
        ->post('/ext/attachments/audio', 'ext.attachments.audio.upload', AudioController::class)
        ->get('/ext/attachments/audio/{id:[a-f0-9]{32}}', 'ext.attachments.audio.show', AudioController::class),
];
