<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\Api\Context;
use Flarum\Api\Schema;
use Local\Ext\Posts\Documents\Types;

final readonly class ForumFields
{
    public function __construct(private WikiTags $tags, private Types $documents, private Export\CatalogueGrants $grants) {}

    public function __invoke(): array
    {
        return [
            Schema\Boolean::make('extCanReviewWiki')->get(static fn (mixed $model, Context $ctx) => $ctx->getActor()->isAdmin()),
            Schema\Boolean::make('extCanPublishDocuments')->get(fn (mixed $model, Context $ctx) => $this->grants->hasAny($ctx->getActor())),
            Schema\Boolean::make('extWikiDirectory')->get(fn (mixed $model, Context $context): bool =>
                $this->tags->visibleRoot($context->getActor()) !== null),
            Schema\Arr::make('extPrintableTypes')->get(function (): array {
                $types = [];
                foreach ($this->documents->definitions('documents') as $type) {
                    if ($type['printable'] ?? false) $types[] = Types::token($type['typeKey'], $type['typeVersion']);
                }
                return $types;
            }),
        ];
    }
}
