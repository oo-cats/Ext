<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Flarum\Foundation\AbstractServiceProvider;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Attachments\PostReferences as AttachmentReferences;
use Local\Ext\Music\PostReferences as MusicReferences;
use Local\Ext\Posts\IndexPostReferences;
use Local\Ext\Wiki\IndexReferences as WikiReferences;

final class PostReferenceServices extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->singleton(IndexPostReferences::class, static fn (Container $container) => new IndexPostReferences(
            $container->make(ConnectionInterface::class),
            $container,
            [AttachmentReferences::class, MusicReferences::class, WikiReferences::class],
        ));
    }
}
