<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_showcase_templates', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('template_key', 96);
            $table->unsignedInteger('contract_version');
            $table->unsignedInteger('draft_revision');
            $table->json('draft');
            $table->mediumText('draft_source');
            $table->unsignedBigInteger('active_release_id')->nullable();
            $table->unsignedInteger('activated_by')->nullable();
            $table->dateTime('activated_at')->nullable();
            $table->unique(['template_key', 'contract_version'], 'ext_showcase_template_contract');
        });
        $schema->create('ext_showcase_template_releases', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('template_id');
            $table->foreign('template_id')->references('id')->on('ext_showcase_templates')->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->json('definition');
            $table->string('source_hash', 64)->index();
            $table->mediumText('source');
            $table->unsignedInteger('published_by')->nullable();
            $table->foreign('published_by')->references('id')->on('users')->nullOnDelete();
            $table->dateTime('published_at');
            $table->unique(['template_id', 'revision'], 'ext_showcase_template_revision');
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->dropIfExists('ext_showcase_template_releases');
        $schema->dropIfExists('ext_showcase_templates');
    },
];
