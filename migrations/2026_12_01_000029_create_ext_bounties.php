<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_bounties', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            // The creation transaction binds the discussion before commit. Keep the ID after deletion for audit.
            $table->unsignedInteger('discussion_id')->nullable()->unique();
            $table->unsignedInteger('sponsor_user_id');
            $table->char('create_request_id', 36);
            $table->char('create_fingerprint', 64);
            $table->unsignedBigInteger('currency_id');
            $table->bigInteger('amount_minor');
            $table->string('criteria', 300)->nullable();
            $table->dateTime('opened_at')->nullable();
            $table->dateTime('collect_until')->nullable();
            $table->dateTime('award_until')->nullable();
            $table->string('status', 12)->default('open');
            $table->unsignedInteger('revision')->default(1);
            $table->unsignedBigInteger('hold_transaction_id')->nullable();
            $table->unsignedInteger('winner_post_id')->nullable();
            $table->unsignedInteger('winner_user_id')->nullable();
            $table->char('winner_content_hash', 64)->nullable();
            $table->unsignedBigInteger('close_transaction_id')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->unsignedInteger('closed_by')->nullable();
            $table->string('close_reason', 32)->nullable();
            $table->string('close_note', 1000)->nullable();
            $table->dateTime('next_run_at')->nullable();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->string('last_error_code', 64)->nullable();
            $table->unique(['sponsor_user_id', 'create_request_id'], 'ext_bounty_publish_request');
            $table->index(['status', 'next_run_at', 'id'], 'ext_bounty_due');
            $table->index(['status', 'id'], 'ext_bounty_status_page');
        });
    },
    'down' => static function (Builder $schema): void {
        if ($schema->hasTable('ext_bounties') && $schema->getConnection()->table('ext_bounties')
            ->where('status', 'open')->whereNotNull('hold_transaction_id')->exists()) {
            throw new RuntimeException('Close funded bounties before removing their records.');
        }
        $schema->dropIfExists('ext_bounties');
    },
];
