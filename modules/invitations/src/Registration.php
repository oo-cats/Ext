<?php

declare(strict_types=1);

namespace Local\Ext\Invitations;

use Flarum\Api\Context;
use Flarum\Api\Endpoint\Endpoint;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Event\Activated;
use Illuminate\Contracts\Container\Container;
use Local\Ext\Common\ApiError;
use Psr\Log\LoggerInterface;
use Throwable;

final readonly class Registration
{
    public const FIELD = 'extInvitationCode';
    public const SETTING = 'local-ext.invitations.signupMode';
    public const POINTER = '/data/attributes/'.self::FIELD;

    public function __construct(private SettingsRepositoryInterface $settings, private Invitations $invitations,
        private Container $container, private LoggerInterface $logger) {}

    public static function normalizeMode(mixed $value): string
    {
        return $value === 'required' ? 'required' : 'optional';
    }

    public function __invoke(Endpoint $endpoint): Endpoint
    {
        $native = clone $endpoint;

        return $endpoint->action(function (Context $context) use ($native) {
            $code = $context->body()['data']['attributes'][self::FIELD] ?? null;
            $admin = $context->getActor()->isAdmin();
            if ($code === null || (is_string($code) && trim($code) === '')) {
                if (!$admin && self::normalizeMode($this->settings->get(self::SETTING)) === 'required') {
                    throw new ApiError('invitation_required', 422, self::POINTER);
                }

                return $native->process($context);
            }
            if (!is_string($code) || $admin) {
                throw new ApiError('invitation_invalid', 422, self::POINTER);
            }

            return $this->container->make(RegistrationMail::class)->duringInvite(fn () => $this->invitations->redeem($code,
                static fn () => $native->process($context)));
        });
    }

    public function activated(Activated $event): void
    {
        $id = (int) $event->user->getKey();
        if ($id > 0) {
            try {
                $this->invitations->wake($id);
            } catch (Throwable $error) {
                $this->logger->warning('Invitation activation wake failed', [
                    'user_id' => $id, 'error' => $error::class,
                ]);
            }
        }
    }
}
