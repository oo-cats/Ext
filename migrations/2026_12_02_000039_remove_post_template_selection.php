<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        if ($schema->hasColumn('ext_post_templates', 'selection')) {
            $schema->table('ext_post_templates', static fn (Blueprint $table) => $table->dropColumn('selection'));
        }
    },
    'down' => static function (Builder $schema): void {},
];
