<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\Notification\AlertableInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\Driver\AlertNotificationDriver;
use Flarum\Notification\Driver\NotificationDriverInterface;
use Illuminate\Contracts\Queue\Queue;

final readonly class ReplyAlertDriver implements NotificationDriverInterface
{
    public function __construct(private AlertNotificationDriver $native, private Queue $queue) {}

    public function send(BlueprintInterface $blueprint, array $users): void
    {
        if (!$blueprint instanceof AlertableInterface || ReplyAlertJob::reply($blueprint) === null) {
            $this->native->send($blueprint, $users);
        } elseif ($users !== []) {
            $this->queue->push(new ReplyAlertJob($blueprint, $users));
        }
    }

    public function registerType(string $blueprintClass, array $driversEnabledByDefault): void
    {
        $this->native->registerType($blueprintClass, $driversEnabledByDefault);
    }
}
