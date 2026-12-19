<?php

declare(strict_types=1);

namespace Local\Ext\Common\Extend;

use Closure;
use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use Illuminate\Contracts\Container\Container;
use Local\Ext\Common\RevisionTypes;

final class Revisions implements ExtenderInterface
{
    private array $types = [];

    /** The scope restricts a commit query for the actor. With no scope the type is administrator-only. */
    public function type(string $kind, string $label, ?Closure $scope = null, ?string $editor = null,
        string $unavailable = 'revision_restore_unavailable', ?Closure $describe = null): self
    {
        $this->types[] = [$kind, $label, $scope, $editor, $unavailable, $describe];
        return $this;
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        RevisionTypes::configure($container, function (RevisionTypes $registry): void {
            foreach ($this->types as $type) {
                $registry->register(...$type);
            }
        });
    }
}
