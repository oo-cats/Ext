<?php

declare(strict_types=1);

namespace Local\Ext\Style;

use Local\Ext\Posts\PostThemeTarget;

final readonly class PostThemeProduct extends StyleProduct
{
    public const TYPE = 'style.post-theme';
    protected const LABEL = '帖子主题';
    protected const TARGET_RENDERER = PostThemeTarget::KEY;
    protected const PREVIEW = PostThemeTarget::KEY;
}
