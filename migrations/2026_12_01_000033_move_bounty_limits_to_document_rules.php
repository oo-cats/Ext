<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Builder;
use Local\Ext\Common\Input;

return [
    'up' => static function (Builder $schema): void {
        $db = $schema->getConnection();
        $db->transaction(static function () use ($db): void {
            $legacy = Input::decode($db->table('settings')->where('key', 'local-ext.bounty-policy')->value('value'));
            if (!($legacy['enabled'] ?? false)) {
                return;
            }
            $limits = [];
            foreach ($legacy['currencies'] ?? [] as $id => $bounds) {
                $limits[] = ['id' => (string) $id, 'max' => (string) $bounds['max']];
            }
            if ($limits === []) {
                return;
            }

            $query = $db->table('ext_document_rules')->where('id', 1);
            $current = (clone $query)->lockForUpdate()->first();
            $rules = Input::decode($current->rules);
            $changed = false;
            foreach ($rules as &$rule) {
                if ($rule['typeKey'] === 'bounty.question' && !array_key_exists('settings', $rule)) {
                    $rule['settings'] = ['limits' => $limits];
                    $changed = true;
                }
            }
            unset($rule);
            if ($changed) {
                $query->update(['rules' => Input::json($rules), 'revision' => (int) $current->revision + 1]);
            }
        });
    },
    // The copied limits become administrator-owned configuration and are preserved on rollback.
    'down' => static function (Builder $schema): void {},
];
