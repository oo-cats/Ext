<?php

declare(strict_types=1);

namespace Local\Ext\Lua\Business;

use Flarum\User\User;
use Local\Ext\Lua\Context;
use Local\Ext\Lua\Failure;
use Local\Ext\Lua\Registry;

final readonly class Provider
{
    public function __construct(private Facts $facts, private MysqlRules $rules, private Eligibility $eligibility) {}

    public function register(Registry $registry): void
    {
        $verdict = ['type' => 'object', 'properties' => ['state' => ['enum' => ['met', 'unmet', 'unknown']]], 'required' => ['state']];
        $id = ['type' => 'string', 'minLength' => 1, 'maxLength' => 10];
        $key = ['type' => 'string', 'minLength' => 1, 'maxLength' => 80];
        $unsignedFilter = ['type' => 'object', 'properties' => [
            'minimum' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 10000],
        ], 'required' => ['minimum'], 'additionalProperties' => false];
        $registry->hook('admin.users', ['title' => '管理玩家', 'description' => '按当前管理员权限搜索玩家并预览批量操作。', 'phase' => 'preview']);
        $registry->hook('tasks.check', ['title' => '任务判定', 'description' => '任务服务读取当前主体和周期的正式结果。', 'phase' => 'decision', 'result' => $verdict]);
        $registry->hook('achievements.check', ['title' => '成就判定', 'description' => '成就服务读取当前主体和周期的正式结果。', 'phase' => 'decision', 'result' => $verdict]);
        $registry->hook('posts.before_save', ['title' => '发表回复前', 'description' => '在原生发帖权限检查后确认新回复的附加条件。范围为 topic:主题ID。', 'phase' => 'decision', 'result' => $verdict]);
        $registry->hook('wiki.fields.before_save', ['title' => '保存 Wiki 资料前', 'description' => '已绑定的规则确认保存 Wiki 资料的条件。', 'phase' => 'decision', 'result' => $verdict]);
        $registry->hook('wiki.fields.updated', ['title' => 'Wiki 资料已变更', 'description' => '原事务提交后处理 Wiki 资料贡献事件。', 'phase' => 'event']);
        $registry->hook('posts.acknowledgement.updated', ['title' => '版规确认已变更', 'description' => '用户确认或撤回确认后的事件。', 'phase' => 'event']);
        $shopVerdict = $verdict;
        $shopVerdict['properties']['option'] = $key;
        $registry->hook('shop.quote', ['title' => '商品报价', 'description' => '商品服务提供当前权益和可选交付方式，由脚本判定资格。', 'phase' => 'decision', 'result' => $shopVerdict]);
        $registry->hook('shop.confirm', ['title' => '确认购买', 'description' => '商品服务在交易时用最新权益和可选交付方式复核策略。', 'phase' => 'decision', 'result' => $shopVerdict]);

        $registry->api('users.search', [
            'title' => '搜索玩家',
            'description' => '按用户名开头或指定用户 ID 分页，只返回 ID 和用户名。',
            'phases' => ['preview'],
            'args' => [['type' => 'object', 'properties' => [
                'prefix' => ['type' => 'string', 'maxLength' => 80],
                'ids' => ['type' => 'array', 'items' => $id, 'minItems' => 1, 'maxItems' => 100],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
            ], 'additionalProperties' => false], ['type' => 'any', 'optional' => true]],
            'result' => ['type' => 'object', 'properties' => [
                'items' => ['type' => 'array', 'maxItems' => 100, 'items' => ['type' => 'object', 'properties' => [
                    'id' => $id, 'username' => ['type' => 'string', 'maxLength' => 80],
                ], 'required' => ['id', 'username'], 'additionalProperties' => false]],
                'next_cursor' => ['type' => 'any'],
            ], 'required' => ['items', 'next_cursor'], 'additionalProperties' => false],
        ], fn (array $args, Context $context): array => $this->search($context, $args[0], $args[1] ?? null));
        $registry->api('posts.acknowledgement.check', [
            'title' => '检查版规确认',
            'description' => '按当前主体读取可见主题的显式确认。',
            'phases' => Registry::PHASES, 'args' => [$id], 'result' => $verdict, 'confirmable' => true,
        ], fn (array $args, Context $context): array => $this->facts->acknowledgement($context, $args[0]));
        $registry->api('tasks.mysql.check', [
            'title' => '运行已登记 SQL 规则',
            'description' => '规则标识例如 native.replies@1。该规则接受 minimum 及可选 discussion_id。',
            'phases' => Registry::PHASES, 'args' => [$key, ['type' => 'object']], 'result' => $verdict, 'confirmable' => true,
        ], fn (array $args, Context $context): array => $this->rules->check($context, $args[0], $args[1]));
        $registry->api('wiki.contribution.check', [
            'title' => '检查 Wiki 资料贡献',
            'description' => '统计实际修改 Wiki 资料的次数。范围是具体条目 ID 或 all。',
            'phases' => Registry::PHASES, 'args' => [['type' => 'string', 'minLength' => 1, 'maxLength' => 10], $unsignedFilter],
            'result' => $verdict, 'confirmable' => true,
        ], fn (array $args, Context $context): array => $this->facts->contribution($context, $args[0], $args[1]['minimum']));
        $registry->api('eligibility.status', [
            'title' => '读取活动资格',
            'description' => '查询当前主体在任一来源下具有的有效资格。',
            'phases' => Registry::PHASES, 'args' => [$key], 'result' => $verdict, 'confirmable' => true,
        ], fn (array $args, Context $context): array => $this->eligibility->status($context, $args[0]));
        $registry->api('eligibility.set_many', [
            'title' => '规划活动资格变更',
            'description' => '预览或登记当前绑定来源的资格授予和撤销。事件可变更本事件的一个主体。',
            'phases' => ['preview', 'event'],
            'args' => [['type' => 'array', 'minItems' => 1, 'maxItems' => 50, 'items' => [
                'type' => 'object', 'properties' => [
                    'user_id' => $id, 'key' => $key, 'action' => ['enum' => ['grant', 'revoke']],
                    'expires_at' => ['type' => 'string', 'maxLength' => 20],
                ], 'required' => ['user_id', 'key', 'action'], 'additionalProperties' => false,
            ]]],
        ], fn (array $args, Context $context): array => $this->eligibility->plan($context, $args[0]),
            fn (array $item, Context $context): array => $this->eligibility->apply($context, $item));
        $registry->api('shop.entitlements', [
            'title' => '读取购买者的当前权益',
            'description' => '读取商城为当前产品提供的权益。只在报价和购买确认中可用。',
            'phases' => ['decision'], 'args' => [$key], 'confirmable' => true,
        ], static function (array $args, Context $context): array {
            if (!in_array($context->hook, ['shop.quote', 'shop.confirm'], true)
                || $context->scope !== 'product:'.$args[0] || !isset($context->data['entitlement'])) {
                return ['state' => 'unknown', 'reason' => 'entitlement_unavailable'];
            }

            return $context->data['entitlement'];
        });
    }

    private function search(Context $context, array $filter, mixed $cursor): array
    {
        $context->actor->assertAdmin();
        $prefix = $filter['prefix'] ?? '';
        $limit = $filter['limit'] ?? 25;
        $ids = [];
        foreach ($filter['ids'] ?? [] as $value) {
            $ids[] = Facts::id($value) ?? throw new Failure('invalid_user_filter_id');
        }
        $signature = substr(hash('sha256', json_encode([$prefix, $ids], JSON_THROW_ON_ERROR)), 0, 24);
        $after = 0;
        if ($cursor !== null) {
            $decoded = is_string($cursor) && strlen($cursor) <= 64 ? base64_decode($cursor, true) : false;
            $parts = is_string($decoded) ? explode(':', $decoded) : [];
            if (count($parts) !== 2 || $parts[0] !== $signature || ($after = Facts::id($parts[1])) === null) {
                throw new Failure('invalid_user_search_cursor');
            }
        }
        $query = User::query()->whereVisibleTo($context->actor)->where('id', '>', $after)->orderBy('id')->limit($limit + 1);
        if ($prefix !== '') {
            $query->whereRaw("username LIKE ? ESCAPE '!'", [strtr($prefix, ['!' => '!!', '%' => '!%', '_' => '!_']).'%']);
        }
        if ($ids !== []) {
            $query->whereIntegerInRaw('id', $ids);
        }
        $rows = $query->get(['id', 'username']);
        $items = $rows->take($limit)->map(static fn (User $user): array => ['id' => (string) $user->id, 'username' => $user->username])->all();

        return ['items' => $items, 'next_cursor' => $rows->count() > $limit ? base64_encode($signature.':'.$items[$limit - 1]['id']) : null];
    }
}
