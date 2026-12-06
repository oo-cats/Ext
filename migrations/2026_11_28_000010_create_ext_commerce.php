<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->getConnection()->table('settings')->insertOrIgnore([
            'key' => 'local-ext.signing-key', 'value' => bin2hex(random_bytes(32)),
        ]);
        $schema->create('ext_currencies', static function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->string('code', 24)->unique();
            $t->string('name', 80);
            $t->unsignedTinyInteger('scale');
            $t->boolean('enabled');
            $t->unsignedInteger('revision')->default(1);
            $t->boolean('posted')->default(false);
        });
        $schema->create('ext_wallet_accounts', static function (Blueprint $t): void {
            $t->unsignedBigInteger('currency_id');
            $t->string('account_key', 48);
            $t->bigInteger('amount')->default(0);
            $t->primary(['currency_id', 'account_key']);
            $t->index(['account_key', 'currency_id']);
        });
        $schema->create('ext_ledger_transactions', static function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->string('operation_key', 160)->unique();
            $t->char('fingerprint', 64);
            $t->unsignedInteger('actor_id');
            $t->string('kind', 32);
            $t->string('source_kind', 40);
            $t->string('source_id', 48);
            $t->unsignedBigInteger('reversal_of')->nullable()->unique();
            $t->dateTime('posted_at');
        });
        $schema->create('ext_ledger_lines', static function (Blueprint $t): void {
            $t->unsignedBigInteger('transaction_id');
            $t->unsignedSmallInteger('line_no');
            $t->unsignedBigInteger('currency_id');
            $t->string('account_key', 48);
            $t->bigInteger('amount');
            $t->dateTime('posted_at');
            $t->primary(['transaction_id', 'line_no']);
            $t->index(['account_key', 'posted_at', 'transaction_id'], 'ext_ledger_account_page');
            $t->index(['account_key', 'currency_id', 'posted_at', 'transaction_id'], 'ext_ledger_currency_page');
        });
        $schema->create('ext_shop_products', static function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->string('type_key', 96);
            $t->unsignedInteger('type_version');
            $t->unsignedInteger('revision')->default(1);
            $t->string('status', 12);
            $t->json('details');
            $t->unsignedBigInteger('sold')->default(0);
            $t->index(['status', 'id']);
            $t->index(['type_key', 'status', 'id']);
        });
        $schema->create('ext_shop_buyer_usage', static function (Blueprint $t): void {
            $t->unsignedBigInteger('product_id');
            $t->unsignedInteger('buyer_id');
            $t->unsignedBigInteger('quantity')->default(0);
            $t->primary(['product_id', 'buyer_id']);
        });
        $schema->create('ext_shop_orders', static function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->unsignedInteger('buyer_id');
            $t->char('request_id', 36);
            $t->char('intent', 64);
            $t->unsignedBigInteger('product_id');
            $t->string('status', 12);
            $t->json('snapshot');
            $t->json('receipt')->nullable();
            $t->unsignedBigInteger('payment_id')->nullable();
            $t->dateTime('completed_at');
            $t->unique(['buyer_id', 'request_id']);
            $t->index(['buyer_id', 'completed_at', 'id'], 'ext_shop_order_page');
        });
        $schema->create('ext_shop_refunds', static function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('order_id')->unique();
            $t->unsignedInteger('actor_id');
            $t->string('reason', 1000);
            $t->unsignedBigInteger('payment_id')->nullable();
            $t->dateTime('refunded_at');
        });
        $schema->create('ext_shop_entitlements', static function (Blueprint $t): void {
            $t->unsignedBigInteger('order_id')->primary();
            $t->unsignedInteger('user_id');
            $t->string('entitlement_key', 96);
            $t->string('variant', 96);
            $t->dateTime('starts_at');
            $t->dateTime('expires_at')->nullable();
            $t->dateTime('revoked_at')->nullable();
            $t->index(['user_id', 'entitlement_key', 'variant'], 'ext_shop_entitlement_owner');
        });
    },
    'down' => static function (Builder $schema): void {
        foreach (['ext_shop_entitlements', 'ext_shop_refunds', 'ext_shop_orders', 'ext_shop_buyer_usage',
            'ext_shop_products', 'ext_ledger_lines', 'ext_ledger_transactions', 'ext_wallet_accounts', 'ext_currencies'] as $table) {
            $schema->dropIfExists($table);
        }
        $schema->getConnection()->table('settings')->where('key', 'local-ext.signing-key')->delete();
    },
];
