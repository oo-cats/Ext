<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('ext_styles', static function (Blueprint $table): void {
            $table->dateTime('archived_at')->nullable();
            $table->index(['author_id', 'archived_at', 'id'], 'ext_styles_author_archive');
        });
        $schema->table('ext_showcase_templates', static fn (Blueprint $table) => $table->dateTime('archived_at')->nullable());
        $schema->table('ext_shop_products', static function (Blueprint $table): void {
            $table->unsignedBigInteger('style_draft_id')->nullable()
                ->storedAs("CAST(JSON_UNQUOTE(JSON_EXTRACT(details, '$.styleDraftId')) AS UNSIGNED)");
            $table->index('style_draft_id', 'ext_shop_style_draft');
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->table('ext_shop_products', static function (Blueprint $table): void {
            $table->dropIndex('ext_shop_style_draft');
            $table->dropColumn('style_draft_id');
        });
        $schema->table('ext_styles', static function (Blueprint $table): void {
            $table->dropIndex('ext_styles_author_archive');
            $table->dropColumn('archived_at');
        });
        $schema->table('ext_showcase_templates', static fn (Blueprint $table) => $table->dropColumn('archived_at'));
    },
];
