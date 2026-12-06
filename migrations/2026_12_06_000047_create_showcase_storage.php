<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_showcase_storage', static function (Blueprint $table): void {
            $table->unsignedInteger('user_id');
            $table->uuid('card_id');
            $table->string('template_key', 96);
            $table->unsignedInteger('template_version');
            $table->unsignedInteger('revision');
            $table->json('values_json');
            $table->primary(['user_id', 'card_id', 'template_key', 'template_version'], 'ext_showcase_storage_instance');
            $table->foreign('user_id')->references('user_id')->on('ext_profiles')->cascadeOnDelete();
        });
    },
    'down' => static fn (Builder $schema) => $schema->dropIfExists('ext_showcase_storage'),
];
