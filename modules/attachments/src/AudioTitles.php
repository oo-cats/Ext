<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Closure;
use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

/** The music module supplies the optional ID/title join for path completion. */
final readonly class AudioTitles implements ExtenderInterface
{
    /** @param Closure(ConnectionInterface): Builder $query */
    public function __construct(private Closure $query) {}

    public function extend(Container $container, ?Extension $extension = null): void
    {
        $container->instance(self::class, $this);
    }

    public function query(ConnectionInterface $db): Builder
    {
        return ($this->query)($db);
    }
}
