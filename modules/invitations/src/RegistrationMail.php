<?php

declare(strict_types=1);

namespace Local\Ext\Invitations;

use Closure;
use Flarum\Http\UrlGenerator;
use Flarum\Locale\TranslatorInterface;
use Flarum\Queue\RoutingQueue;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\AccountActivationMailer;
use Flarum\User\User;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Queue\DatabaseQueue;
use Psr\Log\LoggerInterface;
use Throwable;

final class RegistrationMail extends AccountActivationMailer
{
    private bool $invited = false;

    public function __construct(SettingsRepositoryInterface $settings, Queue $queue, UrlGenerator $url,
        TranslatorInterface $translator, private readonly LoggerInterface $logger)
    {
        parent::__construct($settings, $queue, $url, $translator);
    }

    public function duringInvite(Closure $register): User
    {
        $previous = $this->invited;
        $this->invited = true;
        try {
            return $register();
        } finally {
            $this->invited = $previous;
        }
    }

    protected function sendConfirmationEmail(User $user, array $data): void
    {
        $connection = $user->getConnection();
        $driver = $this->queue instanceof RoutingQueue ? $this->queue->getDriver() : $this->queue;
        if (!$this->invited || $connection->transactionLevel() === 0
            || ($driver instanceof DatabaseQueue && $driver->getDatabase() === $connection)) {
            parent::sendConfirmationEmail($user, $data);
            return;
        }

        $connection->afterCommit(function () use ($user, $data): void {
            try {
                parent::sendConfirmationEmail($user, $data);
            } catch (Throwable $error) {
                $this->logger->warning('Unable to send activation email after invited registration', [
                    'user_id' => (int) $user->getKey(), 'error' => $error::class,
                ]);
            }
        });
    }
}
