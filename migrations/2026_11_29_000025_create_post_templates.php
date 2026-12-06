<?php

declare(strict_types=1);

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

return Migration::createTable('ext_post_templates', static function (Blueprint $table): void {
    $table->string('type_key', 96);
    $table->string('rule_tags', 175);
    $table->unsignedInteger('category_tag_id');
    $table->mediumText('source');
    $table->char('revision', 32);
    $table->primary(['type_key', 'rule_tags', 'category_tag_id']);
});
