<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('ext_wiki_publication_presets', static function (Blueprint $table): void {
            $table->unsignedInteger('version')->default(1);
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->table('ext_wiki_publication_presets', static function (Blueprint $table): void {
            $table->dropColumn('version');
        });
    },
];
