<?php

declare(strict_types=1);

use Flarum\Api\Resource\UserResource;
use Flarum\Api\Schema;
use Flarum\Extend;
use Flarum\User\Event\Activated;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Local\Ext\Invitations\InvitationApi;
use Local\Ext\Invitations\InvitationProduct;
use Local\Ext\Invitations\MailServiceProvider;
use Local\Ext\Invitations\Registration;
use Local\Ext\Invitations\WorkCommand;
use Local\Ext\Shop\Extend\Shop;

return [
    (new Shop())->productType(InvitationProduct::class),
    (new Extend\ServiceProvider())->register(MailServiceProvider::class),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/signup.js'),
    (new Extend\Settings())->default(Registration::SETTING, 'optional')
        ->serializeToForum('extInvitationSignupMode', Registration::SETTING, Registration::normalizeMode(...)),
    (new Extend\ApiResource(UserResource::class))
        ->fields(static fn () => [Schema\Str::make(Registration::FIELD)->nullable()->writableOnCreate()->visible(false)
            ->set(static function (): void {})])
        ->endpoint('create', Registration::class),
    (new Extend\Event())->listen(Activated::class, [Registration::class, 'activated']),
    (new Extend\Console())->command(WorkCommand::class)
        ->schedule(WorkCommand::class, static fn (ScheduledEvent $event) => $event->everyMinute()),
    (new Extend\Routes('api'))
        ->get('/ext/invitations/{id:[0-9]+}', 'ext.invitations.show', InvitationApi::class)
        ->get('/ext/invitations/{id:[0-9]+}/{action:code}', 'ext.invitations.code', InvitationApi::class)
        ->get('/ext/{admin:admin}/invitations', 'ext.invitations.admin.index', InvitationApi::class)
        ->get('/ext/{admin:admin}/invitations/{id:[0-9]+}', 'ext.invitations.admin.show', InvitationApi::class)
        ->get('/ext/{admin:admin}/invitations/{action:settings}', 'ext.invitations.admin.settings', InvitationApi::class)
        ->put('/ext/{admin:admin}/invitations/{action:settings}', 'ext.invitations.admin.settings.update', InvitationApi::class)
        ->post('/ext/{admin:admin}/invitations/{id:[0-9]+}/{action:code-actions}', 'ext.invitations.admin.change', InvitationApi::class)
        ->post('/ext/{admin:admin}/invitations/{id:[0-9]+}/{action:reward-retries}', 'ext.invitations.admin.retry', InvitationApi::class),
];
