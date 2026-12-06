<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\Post\Post;

interface PostReferenceHandler
{
    public static function hasReference(string $content, bool $parsed): bool;

    /** Read the saved post without modifying it. The caller holds its lock. */
    public function sync(Post $saved, array $templateMedia = []): void;
}
