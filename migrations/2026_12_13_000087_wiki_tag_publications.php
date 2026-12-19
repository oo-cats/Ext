<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_wiki_tag_settings', static function (Blueprint $t): void {
            $t->unsignedInteger('tag_id')->primary();
            $t->string('mode', 16)->default('discussions');
            $t->unsignedInteger('version')->default(0);
            $t->foreign('tag_id')->references('id')->on('tags')->cascadeOnDelete();
        });
        $schema->create('ext_wiki_tag_managers', static function (Blueprint $t): void {
            $t->unsignedInteger('tag_id');
            $t->unsignedInteger('user_id');
            $t->primary(['tag_id', 'user_id']);
            $t->foreign('tag_id')->references('tag_id')->on('ext_wiki_tag_settings')->cascadeOnDelete();
            $t->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
        $schema->create('ext_wiki_tag_catalogues', static function (Blueprint $t): void {
            $t->unsignedInteger('tag_id');
            $t->unsignedBigInteger('catalogue_id');
            $t->unsignedInteger('position');
            $t->primary(['tag_id', 'catalogue_id']);
            $t->unique(['tag_id', 'position']);
            $t->index(['catalogue_id', 'tag_id']);
            $t->foreign('tag_id')->references('tag_id')->on('ext_wiki_tag_settings')->cascadeOnDelete();
            $t->foreign('catalogue_id')->references('id')->on('ext_wiki_catalogues')->cascadeOnDelete();
        });
        $schema->create('ext_wiki_publication_plans', static function (Blueprint $t): void {
            $t->unsignedBigInteger('catalogue_id')->primary();
            $t->unsignedBigInteger('revision_id');
            $t->unsignedInteger('publisher_id');
            $t->unsignedInteger('generation');
            $t->string('state', 16);
            $t->text('schedule');
            $t->mediumText('basis');
            $t->dateTime('next_at');
            $t->dateTime('available_at');
            $t->dateTime('slot_utc')->nullable();
            $t->char('lease', 32)->nullable();
            $t->char('request_id', 32)->nullable();
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->dateTime('checked_at')->nullable();
            $t->string('result', 80)->nullable();
            $t->index(['state', 'available_at', 'catalogue_id'], 'wiki_plan_due');
            $t->foreign('catalogue_id')->references('id')->on('ext_wiki_catalogues')->cascadeOnDelete();
        });
        $schema->table('ext_wiki_editions', static function (Blueprint $t): void {
            $t->char('content_hash', 64)->nullable();
            $t->char('stats_hash', 64)->nullable();
            $t->dateTime('published_at')->nullable();
            $t->unsignedInteger('plan_generation')->nullable();
            $t->dateTime('slot_utc')->nullable();
            $t->unique(['catalogue_id', 'plan_generation', 'slot_utc'], 'wiki_edition_slot');
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->table('ext_wiki_editions', static function (Blueprint $t): void {
            $t->dropUnique('wiki_edition_slot');
            $t->dropColumn(['content_hash', 'stats_hash', 'published_at', 'plan_generation', 'slot_utc']);
        });
        foreach (['publication_plans', 'tag_catalogues', 'tag_managers', 'tag_settings'] as $name) $schema->dropIfExists('ext_wiki_'.$name);
    },
];
