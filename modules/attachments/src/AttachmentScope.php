<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use Illuminate\Contracts\Container\Container;

final readonly class AttachmentScope implements ExtenderInterface
{
    /** @param class-string<ReferenceAccess> $reader */
    public function __construct(private string $scope, private string $reader) {}

    public function extend(Container $container, ?Extension $extension = null): void
    {
        $container->extend(References::class, function (References $references): References {
            $references->register($this->scope, $this->reader);

            return $references;
        });
    }
}
