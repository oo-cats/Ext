<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_invitations', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('order_id')->unique();
            $table->unsignedInteger('inviter_id')->nullable();
            $table->unsignedInteger('invitee_id')->nullable()->unique();
            $table->binary('code_digest', length: 32, fixed: true)->unique();
            $table->binary('code_secret', length: 56)->nullable();
            $table->dateTime('issued_at');
            $table->dateTime('expires_at');
            $table->dateTime('redeemed_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->dateTime('confirmed_at')->nullable();
            $table->unsignedBigInteger('reward_currency_id')->nullable();
            $table->bigInteger('inviter_amount');
            $table->bigInteger('invitee_amount');
            $table->string('reward_status', 12);
            $table->unsignedBigInteger('reward_transaction_id')->nullable();
            $table->json('reward_result')->nullable();
            $table->dateTime('next_run_at')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('last_error', 64)->nullable();
            $table->index(['inviter_id', 'confirmed_at', 'id'], 'ext_invite_inviter_confirmed');
            $table->index(['next_run_at', 'id'], 'ext_invite_due');
            $table->index(['reward_status', 'id'], 'ext_invite_reward_page');
            $table->foreign('order_id')->references('id')->on('ext_shop_orders');
            $table->foreign('inviter_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('invitee_id')->references('id')->on('users')->nullOnDelete();
        });
    },
    'down' => static fn (Builder $schema) => $schema->dropIfExists('ext_invitations'),
];
