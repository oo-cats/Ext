<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_lua_acknowledgements', static function (Blueprint $table): void {
            $table->unsignedInteger('discussion_id');
            $table->unsignedInteger('user_id');
            $table->dateTime('accepted_at');
            $table->primary(['discussion_id', 'user_id']);
            $table->foreign('discussion_id')->references('id')->on('discussions')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        $schema->create('ext_lua_wiki_contributions', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedInteger('discussion_id');
            $table->unsignedInteger('user_id');
            $table->dateTime('occurred_at');
            $table->index(['user_id', 'occurred_at'], 'ext_lua_wiki_actor_time');
            $table->index(['discussion_id', 'user_id', 'occurred_at'], 'ext_lua_wiki_entry_actor_time');
            $table->foreign('discussion_id')->references('id')->on('discussions')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });

        $schema->create('ext_lua_eligibility', static function (Blueprint $table): void {
            $table->unsignedInteger('user_id');
            $table->string('eligibility_key', 80);
            $table->string('source', 100);
            $table->unsignedInteger('revision');
            $table->dateTime('granted_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->primary(['user_id', 'eligibility_key', 'source']);
            $table->index(['eligibility_key', 'expires_at', 'user_id'], 'ext_lua_eligibility_expiry');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->dropIfExists('ext_lua_eligibility');
        $schema->dropIfExists('ext_lua_wiki_contributions');
        $schema->dropIfExists('ext_lua_acknowledgements');
    },
];
