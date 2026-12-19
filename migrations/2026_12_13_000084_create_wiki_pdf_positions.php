<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_wiki_pdf_positions', static function (Blueprint $t): void {
            $t->char('edition_id', 32);
            $t->unsignedInteger('discussion_id');
            $t->mediumText('positions');
            $t->primary(['edition_id', 'discussion_id']);
            $t->foreign('edition_id')->references('id')->on('ext_wiki_editions')->cascadeOnDelete();
        });
    },
    'down' => static fn (Builder $schema) => $schema->dropIfExists('ext_wiki_pdf_positions'),
];
