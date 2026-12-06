<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('discussions', static function (Blueprint $t): void {
            $t->string('ext_wiki_type', 96)->nullable()->change();
            $t->unsignedInteger('ext_wiki_type_version')->nullable();
            $t->unsignedInteger('ext_wiki_revision')->default(0);
        });
        $schema->create('ext_wiki_type_settings', static function (Blueprint $t): void {
            $t->string('type_key', 96)->primary();
            $t->boolean('enabled');
            $t->unsignedInteger('revision');
        });
        $schema->create('ext_wiki_revisions', static function (Blueprint $t): void {
            $t->unsignedInteger('discussion_id');
            $t->unsignedInteger('revision');
            $t->unsignedInteger('editor_id');
            $t->json('snapshot');
            $t->dateTime('created_at');
            $t->primary(['discussion_id', 'revision']);
            $t->foreign('discussion_id')->references('id')->on('discussions')->cascadeOnDelete();
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->dropIfExists('ext_wiki_revisions');
        $schema->dropIfExists('ext_wiki_type_settings');
        $schema->table('discussions', static function (Blueprint $t): void {
            $t->dropColumn(['ext_wiki_type_version', 'ext_wiki_revision']);
        });
    },
];
