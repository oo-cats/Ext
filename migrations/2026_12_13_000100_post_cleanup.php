<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_post_cleanup_events', static function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->unsignedInteger('actor_id');
            $t->char('request_id', 32);
            $t->unsignedInteger('post_id');
            $t->unsignedInteger('active_post_id')->nullable()->unique();
            $t->string('action', 12);
            $t->char('version', 64);
            $t->string('reason', 300);
            $t->dateTime('created_at');
            $t->unique(['actor_id', 'request_id', 'post_id'], 'ext_cleanup_once');
            $t->index(['post_id', 'id']);
            $t->foreign('active_post_id')->references('id')->on('posts')->nullOnDelete();
        });
    },
    'down' => static fn (Builder $schema) => $schema->dropIfExists('ext_post_cleanup_events'),
];
