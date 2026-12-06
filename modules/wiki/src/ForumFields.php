<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Api\Context;
use Flarum\Api\Schema;

final readonly class ForumFields
{
    public function __construct(private WikiTags $tags) {}

    public function __invoke(): array
    {
        return [Schema\Boolean::make('extWikiDirectory')->get(fn (mixed $model, Context $context): bool =>
            $this->tags->visibleRoot($context->getActor()) !== null)];
    }
}
