<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_drafts', static function (Blueprint $table): void {
            $table->unsignedInteger('user_id');
            $table->string('scene', 16);
            $table->unsignedInteger('target_id');
            $table->json('payload');
            $table->dateTime('updated_at', 6);
            $table->primary(['user_id', 'scene', 'target_id']);
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    },
    'down' => static fn (Builder $schema) => $schema->drop('ext_drafts'),
];
