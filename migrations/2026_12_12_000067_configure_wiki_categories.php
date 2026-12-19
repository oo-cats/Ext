<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_wiki_category_options', static function (Blueprint $table): void {
            $table->unsignedInteger('tag_id')->primary();
            $table->string('tracking', 8)->nullable();
            $table->boolean('anime_grid')->default(false);
        });
        $schema->table('ext_wiki_collections', static fn (Blueprint $table) => $table->string('tracking', 8)->nullable());
    },
    'down' => static function (Builder $schema): void {
        $schema->table('ext_wiki_collections', static fn (Blueprint $table) => $table->dropColumn('tracking'));
        $schema->dropIfExists('ext_wiki_category_options');
    },
];
