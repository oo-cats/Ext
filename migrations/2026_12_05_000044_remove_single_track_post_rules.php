<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Builder;
use Local\Ext\Common\Input;

return [
    'up' => static function (Builder $schema): void {
        $db = $schema->getConnection();
        $db->transaction(static function () use ($db): void {
            $query = $db->table('ext_document_rules')->where('id', 1);
            $current = (clone $query)->lockForUpdate()->first(['revision', 'rules']);
            if ($current === null) {
                return;
            }
            $rules = Input::decode($current->rules);
            $remaining = array_values(array_filter($rules, static fn (array $rule) => $rule['typeKey'] !== 'music.track'));
            if (count($remaining) !== count($rules)) {
                $query->update(['revision' => (int) $current->revision + 1, 'rules' => Input::json($remaining)]);
            }
        });
    },
    'down' => static function (Builder $schema): void {},
];
