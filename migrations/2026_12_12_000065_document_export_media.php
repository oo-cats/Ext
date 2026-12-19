<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->table('ext_file_blobs', static fn (Blueprint $t) => $t->unsignedTinyInteger('image_validation')->default(0));
        $schema->table('ext_document_exports', static function (Blueprint $t): void {
            $t->text('warnings')->nullable();
            $t->text('selection')->nullable();
        });
    },
    'down' => static function (Builder $schema): void {
        $schema->table('ext_document_exports', static fn (Blueprint $t) => $t->dropColumn(['warnings','selection']));
        $schema->table('ext_file_blobs', static fn (Blueprint $t) => $t->dropColumn('image_validation'));
    },
];
