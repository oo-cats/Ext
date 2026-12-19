<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_document_exports', static function (Blueprint $table): void {
            $table->char('id', 32)->primary();
            $table->unsignedInteger('owner_id');
            $table->char('request_hash', 64);
            $table->string('title', 200);
            $table->string('status', 16);
            $table->longText('manifest');
            $table->char('worker_token', 32)->nullable();
            $table->dateTime('lease_until')->nullable();
            $table->string('failure', 80)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('expires_at')->index();
            $table->index(['owner_id', 'created_at']);
            $table->index(['status', 'lease_until']);
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->getConnection()->table('ext_attachment_refs')->where('scope', 'document.export')->delete();
        $schema->dropIfExists('ext_document_exports');
    },
];
