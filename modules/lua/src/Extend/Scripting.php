<?php

declare(strict_types=1);

namespace Local\Ext\Lua\Extend;

use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use Illuminate\Contracts\Container\Container;
use Local\Ext\Lua\Registry;

final class Scripting implements ExtenderInterface
{
    private array $providers = [];

    public function provider(string $class): self
    {
        $this->providers[] = $class;

        return $this;
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        if (!$container->bound(Registry::class)) {
            $container->singleton(Registry::class);
        }
        $providers = $this->providers;
        $container->extend(Registry::class, static function (Registry $registry, Container $container) use ($providers): Registry {
            foreach ($providers as $provider) {
                $container->make($provider)->register($registry);
            }

            return $registry;
        });
    }
}
