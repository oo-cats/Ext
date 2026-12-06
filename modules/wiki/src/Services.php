<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Foundation\AbstractServiceProvider;
use Illuminate\Contracts\Container\Container;

final class Services extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->singleton(WikiWrites::class);
        $this->container->singleton(WikiTypes::class);
        Registry::configure($this->container, static function (Registry $registry, Container $container): void {
            foreach (array_keys(Registry::COMMON_COMPONENTS) as $key) {
                $registry->component($container->make(CoreComponent::class, ['key' => $key]));
            }
        });
    }
}
