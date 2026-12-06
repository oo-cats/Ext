<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_wiki_collections', static function (Blueprint $table): void {
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('discussion_id');
            $table->string('status', 9)->nullable();
            $table->boolean('favorite')->default(false);
            $table->primary(['user_id', 'discussion_id']);
            $table->index('discussion_id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('discussion_id')->references('id')->on('discussions')->cascadeOnDelete();
        });
    },
    'down' => static fn (Builder $schema) => $schema->dropIfExists('ext_wiki_collections'),
];
