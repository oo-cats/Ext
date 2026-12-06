<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

use Flarum\Api\Context;
use Flarum\Api\Schema;
use Local\Ext\Common\Input;

final readonly class ForumFields
{
    public function __construct(private Board $boards) {}

    public function __invoke(): array
    {
        return [Schema\Attribute::make('extCanvas')->nullable()->get(function (mixed $model, Context $context): ?array {
            $actor = $context->getActor();
            if (!$actor->hasPermission('viewForum')) {
                return null;
            }
            $board = $this->boards->table('boards')->where('key', 'community')->first();
            return $board && Input::decode($board->settings)['enabled']
                ? [...$this->boards->summary($board, $actor), 'canEmbedArchives' => $actor->isAdmin()]
                : null;
        })];
    }
}
