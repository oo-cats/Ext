<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('ext_audio', static function (Blueprint $table): void {
            $table->string('filename', 255)->nullable();
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->table('ext_audio', static function (Blueprint $table): void {
            $table->dropColumn('filename');
        });
    },
];
