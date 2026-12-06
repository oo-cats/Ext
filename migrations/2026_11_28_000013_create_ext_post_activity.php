<?php

declare(strict_types=1);

use Flarum\Group\Group;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_post_activity', static function (Blueprint $table): void {
            $table->unsignedInteger('post_id')->primary();
            $table->unsignedInteger('rating_count')->default(0);
            $table->unsignedBigInteger('rating_sum')->default(0);
            $table->unsignedBigInteger('tip_count')->default(0);
            $table->foreign('post_id')->references('id')->on('posts')->cascadeOnDelete();
        });

        $schema->create('ext_post_ratings', static function (Blueprint $table): void {
            $table->unsignedInteger('post_id');
            $table->unsignedInteger('user_id');
            $table->unsignedSmallInteger('score');
            $table->char('content_hash', 64);
            $table->string('reason', 1000)->default('');
            $table->dateTime('updated_at');
            $table->primary(['post_id', 'user_id']);
            $table->index(['post_id', 'updated_at', 'user_id'], 'ext_post_rating_page');
            $table->foreign('post_id')->references('id')->on('posts')->cascadeOnDelete();
        });

        $schema->create('ext_post_tips', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            // Keep the settlement's original post and user identities for wallet audits.
            $table->unsignedInteger('post_id');
            $table->unsignedInteger('sender_id');
            $table->unsignedInteger('recipient_id');
            $table->char('request_id', 36);
            $table->unsignedBigInteger('currency_id');
            $table->unsignedBigInteger('amount');
            $table->string('reason', 1000)->default('');
            $table->unsignedBigInteger('transaction_id')->nullable()->unique();
            $table->dateTime('created_at');
            $table->unique(['sender_id', 'request_id'], 'ext_post_tip_request');
            $table->index(['post_id', 'created_at', 'id'], 'ext_post_tip_page');
        });

        $schema->getConnection()->table('group_permission')->insertOrIgnore([
            ['group_id' => Group::MEMBER_ID, 'permission' => 'local-ext.posts.rate'],
            ['group_id' => Group::MEMBER_ID, 'permission' => 'local-ext.posts.tip'],
        ]);
    },
    'down' => static function (Builder $schema): void {
        $schema->getConnection()->table('group_permission')->whereIn('permission', ['local-ext.posts.rate', 'local-ext.posts.tip'])->delete();
        $schema->dropIfExists('ext_post_tips');
        $schema->dropIfExists('ext_post_ratings');
        $schema->dropIfExists('ext_post_activity');
    },
];
