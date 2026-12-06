<?php

declare(strict_types=1);

namespace Local\Ext\Posts\Extend;

use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use Illuminate\Contracts\Container\Container;
use Local\Ext\Posts\Documents\Types;

final class Documents implements ExtenderInterface
{
    private array $types = [];

    public function type(string $provider, array $definition): self
    {
        $this->types[] = [$provider, $definition];

        return $this;
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        Types::configure($container, function (Types $types): void {
            foreach ($this->types as [$provider, $definition]) {
                $types->register($provider, $definition);
            }
        });
    }
}
