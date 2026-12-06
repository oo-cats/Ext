<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('ext_style_versions', static fn (Blueprint $table) => $table->json('variant_css')->nullable());
    },
    'down' => static function (Builder $schema): void {
        $schema->table('ext_style_versions', static fn (Blueprint $table) => $table->dropColumn('variant_css'));
    },
];
