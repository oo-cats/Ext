<?php

declare(strict_types=1);

namespace Local\Ext\Shop\Extend;

use Closure;
use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use Illuminate\Contracts\Container\Container;
use Local\Ext\Shop\Registry;

final class Shop implements ExtenderInterface
{
    private array $providers = [];

    /** @param class-string<\Local\Ext\Shop\ProductType>|Closure(Registry, Container): \Local\Ext\Shop\ProductType $provider */
    public function productType(string|Closure $provider): self
    {
        $this->providers[] = $provider;

        return $this;
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        $providers = $this->providers;
        Registry::configure($container, static function (Registry $registry, Container $container) use ($providers): void {
            foreach ($providers as $provider) {
                $registry->productType($provider instanceof Closure ? $provider($registry, $container) : $container->make($provider));
            }
        });
    }
}
