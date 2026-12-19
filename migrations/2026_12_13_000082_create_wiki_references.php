<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        $schema->create('ext_wiki_references', static function (Blueprint $t): void {
            $t->char('code', 6)->charset('utf8mb4')->collation('utf8mb4_0900_bin')->primary();
            $t->unsignedInteger('discussion_id')->nullable();
            $t->string('anchor', 80)->nullable()->charset('utf8mb4')->collation('utf8mb4_0900_bin');
            $t->unsignedInteger('version')->default(1);
            $t->dateTime('updated_at');
            // Preserve the code even after permanent deletion. Retired records are never recycled.
            $t->foreign('discussion_id')->references('id')->on('discussions')->nullOnDelete();
            $t->unique(['discussion_id', 'anchor']);
        });
    },
    'down' => static fn (Builder $schema) => $schema->dropIfExists('ext_wiki_references'),
];
