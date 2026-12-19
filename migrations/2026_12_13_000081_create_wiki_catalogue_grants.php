<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_wiki_catalogue_grants', static function (Blueprint $table): void {
            $table->unsignedBigInteger('catalogue_id');
            $table->unsignedInteger('user_id');
            $table->boolean('can_edit');
            $table->boolean('can_publish');
            $table->text('chapters');
            $table->char('version', 32);
            $table->primary(['catalogue_id', 'user_id']);
            $table->index(['user_id', 'catalogue_id']);
            $table->foreign('catalogue_id')->references('id')->on('ext_wiki_catalogues')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    },
    'down' => static fn (Builder $schema) => $schema->dropIfExists('ext_wiki_catalogue_grants'),
];
