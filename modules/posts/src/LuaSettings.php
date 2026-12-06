<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Lua\Registry;
use Local\Ext\Lua\V2\Invocation;
use Local\Ext\Lua\V2\Json;
use Local\Ext\Lua\V2\Provider;

final readonly class LuaSettings
{
    private const DEPTH = 'local-ext.shortReplyDepth';

    public function __construct(private ConnectionInterface $db, private SettingsRepositoryInterface $settings) {}

    public function register(Registry $registry): void
    {
        $key = ['namespace' => ['enum' => ['posts']], 'key' => ['enum' => [self::DEPTH]], 'scope' => ['enum' => ['*']]];
        $registry->workflowApi('config.get', 1, [
            'input' => Provider::object($key, array_keys($key)), 'output' => ['type' => 'object'],
        ], function (array $args, Invocation $ctx): array {
            $ctx->restrict('config_keys', $args['key']);

            return $this->snapshot(false);
        });
        $fields = [...$key, 'value' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 32],
            'expected_revision' => ['type' => 'string', 'maxLength' => 64],
            'step_key' => ['type' => 'string', 'maxLength' => 120]];
        $registry->workflowApi('config.update', 1, [
            'kind' => 'command', 'input' => Provider::object($fields, array_keys($fields)), 'output' => ['type' => 'object'],
        ], function (array $args, Invocation $ctx, string $commandKey): array {
            $ctx->restrict('config_keys', $args['key']);
            $old = $this->snapshot(true);
            if (!hash_equals($old['revision'], $args['expected_revision'])) {
                return ['state' => 'conflict', 'reason' => 'config_changed'];
            }
            if ($old['value'] === $args['value']) {
                return ['state' => 'unchanged', 'data' => $old];
            }
            $this->settings->set(self::DEPTH, (string) $args['value']);

            return ['state' => 'applied', 'receipt_id' => $commandKey, 'data' => $this->snapshot(false)];
        });
    }

    private function snapshot(bool $lock): array
    {
        $query = $this->db->table('settings')->where('key', self::DEPTH);
        $value = ($lock ? $query->lockForUpdate() : $query)->value('value');

        return ['value' => ShortReply::allowedDepth($value ?? 1), 'revision' => Json::digest($value)];
    }
}
