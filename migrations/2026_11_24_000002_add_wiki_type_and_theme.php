<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('discussions', static function (Blueprint $table): void {
            $table->string('ext_wiki_type', 24)->nullable();
            $table->index(['ext_wiki_type', 'id']);
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->table('discussions', static function (Blueprint $table): void {
            $table->dropIndex(['ext_wiki_type', 'id']);
            $table->dropColumn('ext_wiki_type');
        });
    },
];
