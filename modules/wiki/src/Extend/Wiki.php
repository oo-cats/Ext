<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Extend;

use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use Illuminate\Contracts\Container\Container;
use Local\Ext\Posts\Extend\Documents;
use Local\Ext\Wiki\Registry;
use Local\Ext\Wiki\WikiDocument;

final class Wiki implements ExtenderInterface
{
    private array $types = [];
    private array $components = [];

    public function entryType(array $definition): self
    {
        $this->types[] = $definition;

        return $this;
    }

    public function component(string $class): self
    {
        $this->components[] = $class;

        return $this;
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        $types = $this->types;
        $components = $this->components;
        $documents = new Documents();
        foreach ($types as $type) {
            $documents->type(WikiDocument::class, Registry::documentType($type));
        }
        $documents->extend($container, $extension);
        Registry::configure($container, static function (Registry $registry, Container $container) use ($types, $components): void {
            foreach ($types as $type) {
                $registry->entryType($type);
            }
            foreach ($components as $component) {
                $registry->component($container->make($component));
            }
        });
    }
}
