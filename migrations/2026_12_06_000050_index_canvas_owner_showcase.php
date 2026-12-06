<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('ext_canvas_layers', static fn (Blueprint $table) =>
            $table->index(['author_id', 'first_published_at', 'id'], 'ext_canvas_owner_showcase'));
    },
    'down' => static function (Builder $schema): void {
        $schema->table('ext_canvas_layers', static fn (Blueprint $table) => $table->dropIndex('ext_canvas_owner_showcase'));
    },
];
