<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $prefix = $schema->getConnection()->getTablePrefix();
        $schema->create('ext_member_notices', static function (Blueprint $table) use ($prefix): void {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->string('kind', 16);
            $table->string('notice_key', 160);
            $table->json('content');
            $table->dateTime('remind_at')->nullable();
            $table->dateTime('next_run_at')->nullable();
            $table->boolean('unread');
            $table->unsignedInteger('notification_id')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->unsignedInteger('revision')->default(1);
            $table->unique(['user_id', 'kind', 'notice_key'], 'ext_member_notice_identity');
            $table->index(['kind', 'remind_at', 'id'], 'ext_member_notice_reminders');
            $table->index(['next_run_at', 'id'], 'ext_member_notice_due');
            $table->foreign('user_id', $prefix.'ext_member_notice_user')->references('id')->on('users')->cascadeOnDelete();
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->getConnection()->table('notifications')->whereIn('type', [
            'extTaskNotice', 'extAchievementNotice', 'extWalletNotice',
        ])->delete();
        $schema->dropIfExists('ext_member_notices');
    },
];
