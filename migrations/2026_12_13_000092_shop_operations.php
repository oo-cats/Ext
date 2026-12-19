<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_shop_refund_requests', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('order_id');
            $table->char('request_id', 36);
            $table->string('reason', 500);
            $table->dateTime('requested_at');
            $table->unsignedBigInteger('pending_order_id')->nullable()->unique('ext_shop_pending_refund');
            $table->unsignedBigInteger('refund_id')->nullable();
            $table->unsignedInteger('reviewer_id')->nullable();
            $table->string('rejection', 500)->nullable();
            $table->dateTime('reviewed_at')->nullable();
            $table->unique(['order_id', 'request_id'], 'ext_shop_refund_intent');
            $table->index(['order_id', 'id'], 'ext_shop_refund_history');
        });
        $schema->create('ext_invitation_actions', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('invitation_id');
            $table->unsignedInteger('actor_id');
            $table->string('action', 12);
            $table->string('reason', 500);
            $table->dateTime('created_at');
            $table->index(['invitation_id', 'id'], 'ext_invite_actions');
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->dropIfExists('ext_invitation_actions');
        $schema->dropIfExists('ext_shop_refund_requests');
    },
];
