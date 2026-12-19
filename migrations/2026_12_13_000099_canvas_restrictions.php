<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_canvas_restrictions', static function (Blueprint $table): void {
            $table->char('session_id', 32);
            $table->unsignedInteger('user_id');
            $table->char('lease_id', 32);
            $table->dateTime('expires_at');
            $table->primary(['session_id', 'user_id']);
            $table->unique(['session_id', 'lease_id'], 'ext_canvas_restricted_lease');
            $table->index('expires_at');
        });
    },
    'down' => static fn (Builder $schema) => $schema->dropIfExists('ext_canvas_restrictions'),
];
