<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_wallet_adjustments', static function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->unsignedInteger('actor_id');
            $t->string('operation', 16);
            $t->uuid('request_id');
            $t->char('fingerprint', 64);
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('currency_id');
            $t->string('direction', 8);
            $t->bigInteger('amount');
            $t->unsignedInteger('expected_revision');
            $t->bigInteger('expected_balance');
            $t->unsignedBigInteger('original_adjustment_id')->nullable();
            $t->unsignedBigInteger('transaction_id')->nullable()->unique();
            $t->string('reason', 200);
            $t->string('note', 500)->nullable();
            $t->string('status', 12);
            $t->string('failure_code', 64)->nullable();
            $t->bigInteger('balance_after')->nullable();
            $t->dateTime('created_at');
            $t->unique(['actor_id', 'operation', 'request_id'], 'ext_wallet_request');
            $t->index(['user_id', 'created_at', 'id'], 'ext_wallet_adjustment_page');
            $t->index(['original_adjustment_id', 'status'], 'ext_wallet_reversal');
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->dropIfExists('ext_wallet_adjustments');
    },
];
