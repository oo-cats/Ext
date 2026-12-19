<?php

declare(strict_types=1);

use Flarum\Group\Group;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

$permissions = ['local-ext.attachments.uploadImage', 'local-ext.attachments.uploadAudio', 'local-ext.attachments.uploadDocument'];

return [
    'up' => static function (Builder $schema) use ($permissions): void {
        $schema->table('ext_post_ratings', static function (Blueprint $table): void {
            $table->char('reason_version', 32)->nullable();
            $table->boolean('reason_hidden')->default(false);
        });
        $schema->table('ext_post_tips', static fn (Blueprint $table) => $table->boolean('reason_hidden')->default(false));
        $schema->table('ext_profiles', static fn (Blueprint $table) => $table->json('moderation')->nullable());
        $schema->table('ext_style_versions', static fn (Blueprint $table) => $table->unsignedInteger('moderation_revision')->default(1));
        $schema->table('ext_attachments', static function (Blueprint $table): void {
            $table->dateTime('restricted_at')->nullable();
            $table->unsignedInteger('moderation_revision')->default(1);
        });
        $schema->create('ext_attachment_inspections', static function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->char('attachment_id', 32);
            $table->unsignedInteger('actor_id');
            $table->string('reason', 500);
            $table->dateTime('created_at');
            $table->index(['attachment_id', 'created_at']);
        });
        $schema->getConnection()->table('group_permission')->insertOrIgnore(array_map(
            static fn (string $permission) => ['group_id' => Group::MEMBER_ID, 'permission' => $permission], $permissions
        ));
    },
    'down' => static function (Builder $schema) use ($permissions): void {
        $schema->getConnection()->table('group_permission')->whereIn('permission', $permissions)->delete();
        $schema->dropIfExists('ext_attachment_inspections');
        $schema->table('ext_attachments', static fn (Blueprint $table) => $table->dropColumn(['restricted_at', 'moderation_revision']));
        $schema->table('ext_style_versions', static fn (Blueprint $table) => $table->dropColumn('moderation_revision'));
        $schema->table('ext_profiles', static fn (Blueprint $table) => $table->dropColumn('moderation'));
        $schema->table('ext_post_tips', static fn (Blueprint $table) => $table->dropColumn('reason_hidden'));
        $schema->table('ext_post_ratings', static fn (Blueprint $table) => $table->dropColumn(['reason_version', 'reason_hidden']));
    },
];
