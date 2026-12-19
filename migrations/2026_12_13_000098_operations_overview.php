<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('ext_bounties', static function (Blueprint $t): void {
            $t->dateTime('reminded_at')->nullable();
            $t->index(['status', 'reminded_at', 'award_until', 'id'], 'ext_bounty_reminder');
            $t->index(['sponsor_user_id', 'award_until', 'id'], 'ext_bounty_mine');
        });
        $schema->table('ext_ledger_lines', static fn (Blueprint $t) =>
            $t->index(['posted_at', 'transaction_id', 'currency_id'], 'ext_operations_period'));
        $schema->create('ext_worker_runs', static function (Blueprint $t): void {
            $t->string('worker', 40)->primary();
            $t->dateTime('finished_at');
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->dropIfExists('ext_worker_runs');
        $schema->table('ext_ledger_lines', static fn (Blueprint $t) => $t->dropIndex('ext_operations_period'));
        $schema->table('ext_bounties', static function (Blueprint $t): void {
            $t->dropIndex('ext_bounty_reminder');
            $t->dropIndex('ext_bounty_mine');
            $t->dropColumn('reminded_at');
        });
    },
];
