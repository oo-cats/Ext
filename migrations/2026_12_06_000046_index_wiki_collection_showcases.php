<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('ext_wiki_collections', static function (Blueprint $table): void {
            $table->index(['user_id', 'favorite', 'discussion_id'], 'ext_wiki_collection_favorites');
            $table->index(['user_id', 'status', 'discussion_id'], 'ext_wiki_collection_status');
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->table('ext_wiki_collections', static function (Blueprint $table): void {
            $table->dropIndex('ext_wiki_collection_favorites');
            $table->dropIndex('ext_wiki_collection_status');
        });
    },
];
