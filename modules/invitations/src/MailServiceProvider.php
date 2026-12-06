<?php

declare(strict_types=1);

namespace Local\Ext\Invitations;

use Flarum\Foundation\AbstractServiceProvider;
use Flarum\User\AccountActivationMailer;

final class MailServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->singleton(RegistrationMail::class);
        $this->container->alias(RegistrationMail::class, AccountActivationMailer::class);
    }
}
