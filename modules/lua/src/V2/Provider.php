<?php

declare(strict_types=1);

namespace Local\Ext\Lua\V2;

use Flarum\Discussion\Discussion;
use Flarum\Api\JsonApi;
use Flarum\Api\Resource\DiscussionResource;
use Flarum\User\Guest;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Contracts\Container\Container;
use Laminas\Diactoros\ServerRequest;
use Local\Ext\Lua\Business\Eligibility;
use Local\Ext\Lua\Business\Facts;
use Local\Ext\Lua\Business\MysqlRules;
use Local\Ext\Lua\Context;
use Local\Ext\Lua\Failure;
use Local\Ext\Lua\Library;
use Local\Ext\Lua\Registry;
use Local\Ext\Lua\Runner;
use Local\Ext\Lua\Schema;
use Local\Ext\Wiki\EntryFields;
use Local\Ext\Wiki\WikiDocument;
use Local\Ext\Wiki\WikiPost;
use Local\Ext\Wiki\WikiTags;
use Local\Ext\Wiki\WikiWrites;

final readonly class Provider
{
    public function __construct(
        private ConnectionInterface $db, private Eligibility $eligibility, private MysqlRules $rules,
        private Container $container, private ReviewEvidence $review,
    ) {}

    public function register(Registry $registry): void
    {
        $id = ['type' => 'string', 'minLength' => 1, 'maxLength' => 10];
        $key = ['type' => 'string', 'minLength' => 1, 'maxLength' => 80];
        $time = ['type' => 'string', 'minLength' => 20, 'maxLength' => 20];
        $step = ['type' => 'string', 'minLength' => 1, 'maxLength' => 120];
        $ids = ['type' => 'array', 'items' => $id, 'maxItems' => 100];
        $object = ['type' => 'object'];
        $receipt = self::object(['state' => ['enum' => ['applied', 'unchanged', 'conflict', 'denied', 'unavailable']],
            'reason' => $key, 'data' => $object, 'receipt_id' => $key, 'simulation' => ['type' => 'boolean']], ['state']);
        $registry->workflowHook('admin.action', 1, $object, 'action');
        foreach (['wiki.fields.updated', 'posts.acknowledgement.updated', 'eligibility.changed'] as $hook) {
            $registry->workflowHook($hook, 1, $object, 'event');
        }
        $verdict = self::object(['state' => ['enum' => ['met', 'unmet', 'unknown']], 'reason' => $key], ['state']);
        foreach (['posts.before_save', 'tasks.check', 'achievements.check'] as $hook) {
            $registry->workflowHook($hook, 1, $object, 'decision', $verdict);
        }
        $wiki = $verdict;
        $wiki['properties']['patch'] = self::object([
            'summary' => ['type' => 'string', 'maxLength' => 12000],
            'aliases' => ['type' => 'array', 'maxItems' => 32, 'items' => $key],
            'tags' => ['type' => 'array', 'maxItems' => 32, 'items' => $key],
        ]);
        $registry->workflowHook('wiki.fields.before_save', 1, $object, 'decision', $wiki);
        $shop = $verdict;
        $shop['properties']['option'] = $key;
        $registry->workflowHook('shop.policy', 1, $object, 'decision', $shop);
        $registry->workflowApi('policy.fact', 1, [
            'online' => true, 'input' => self::object(['key' => $key], ['key']), 'output' => $object,
        ], static function (array $args, Invocation $invocation): array {
            $invocation->restrict('facts', $args['key']);

            $fact = $invocation->data['facts'][$args['key']] ?? ['state' => 'unknown', 'reason' => 'fact_unavailable'];

            return array_intersect_key((array) $fact, array_flip(['state', 'value', 'reason', 'coverage', 'lower_bound', 'progress']));
        });
        $registry->workflowApi('rule.not', 1, ['online' => true, 'input' => $verdict, 'output' => $verdict],
            static fn (array $args): array => match ($args['state']) {
                'met' => ['state' => 'unmet'],
                'unmet' => ['state' => 'met'],
                default => $args,
            });
        $query = self::object([
            'ids' => $ids, 'cursor' => $key, 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
            'group_ids' => $ids, 'joined_from' => $time, 'active_from' => $time,
            'fields' => ['type' => 'array', 'items' => ['enum' => ['id', 'username', 'joined_at', 'active_at']], 'maxItems' => 4],
        ]);
        $registry->workflowApi('users.query', 1, ['input' => $query, 'output' => $object], $this->users(...));
        $registry->workflowApi('discussions.query', 1, ['input' => self::object([
            'ids' => $ids, 'author_ids' => $ids, 'cursor' => $key, 'limit' => $query['properties']['limit'],
        ]), 'output' => $object], $this->discussions(...), recheck: static function (array $args, Invocation $context, object $result): void {
            $ids = array_column($result->items, 'id');
            if (Discussion::query()->whereVisibleTo($context->actor)->whereIn('id', $ids)->count() !== count($ids)) {
                throw new Failure('scope_denied', 403);
            }
        });
        $registry->workflowApi('discussions.create', 1, ['kind' => 'command', 'input' => self::object([
            'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200],
            'content' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 16000],
            'tag_ids' => $ids, 'step_key' => $step,
        ], ['title', 'content', 'step_key']), 'output' => $receipt], $this->createDiscussion(...));
        $registry->workflowApi('notifications.enqueue', 1, ['kind' => 'command', 'input' => self::object([
            'user_id' => $id, 'template' => ['enum' => ['discussion']],
            'params' => self::object(['discussion_id' => $id], ['discussion_id']), 'step_key' => $step,
        ], ['user_id', 'template', 'params', 'step_key']), 'output' => $receipt], $this->enqueueNotice(...));
        $registry->workflowApi('wiki.entries.query', 1, ['input' => self::object([
            'ids' => $ids, 'cursor' => $key, 'limit' => $query['properties']['limit'],
            'category_tag_id' => $id,
        ]), 'output' => $object], $this->wikiEntries(...), recheck: static function (array $args, Invocation $context, object $result): void {
            $ids = array_column($result->items, 'id');
            $entries = WikiPost::browsableDiscussions($context->actor)->whereIn('discussions.id', $ids)->with('firstPost')->get();
            if ($entries->count() !== count($ids) || $entries->contains(
                static fn (Discussion $entry): bool => !$context->actor->can('edit', $entry->firstPost)
            )) {
                throw new Failure('scope_denied', 403);
            }
        });
        $registry->workflowApi('wiki.entries.update', 1, ['kind' => 'command', 'input' => self::object([
            'id' => $id, 'patch' => self::object([
                'summary' => ['type' => 'string', 'maxLength' => 12000],
                'aliases' => ['type' => 'array', 'maxItems' => 32, 'items' => $key],
                'tags' => ['type' => 'array', 'maxItems' => 32, 'items' => $key],
                'related' => $ids,
            ]), 'expected_revision' => $key, 'step_key' => $step,
        ], ['id', 'patch', 'expected_revision', 'step_key']), 'output' => $receipt], $this->updateWiki(...));
        $registry->workflowFact('wiki.field_edits', 1, self::object([]),
            fn (array $ids, array $args, Invocation $ctx, array $window) => $this->wikiEdits($ids, $ctx, $window));
        $registry->workflowFact('posts.replies_by_topic', 1, self::object([]),
            fn (array $ids, array $args, Invocation $ctx, array $window) => $this->replies($ids, $window));
        $registry->workflowFact('mysql.native.replies_by_topic', 1, self::object([]),
            fn (array $ids, array $args, Invocation $ctx, array $window) => $this->replies($ids, $window));
        $registry->workflowFact('eligibility.status', 1, self::object(['key' => $key], ['key']),
            fn (array $ids, array $args, Invocation $ctx, array $window) => $this->status($ids, $ctx, $args, $window));
        $registry->workflowApi('facts.batch', 1, ['input' => self::object([
            'ids' => $ids, 'window' => self::object(['from' => $time, 'until' => $time]),
            'sources' => ['type' => 'array', 'maxItems' => 8, 'minItems' => 1, 'items' => self::object([
                'name' => $key, 'version' => ['type' => 'integer', 'minimum' => 1], 'args' => $object,
            ], ['name', 'version'])],
        ], ['ids', 'sources']), 'output' => $object],
            fn (array $args, Invocation $context) => $this->batch($args, $context, $registry));
        $registry->workflowApi('rules.check', 1, ['input' => self::object([
            'user_id' => $id, 'rule' => $key, 'args' => $object, 'window' => self::object(['from' => $time, 'until' => $time]),
        ], ['user_id', 'rule', 'args']), 'output' => $object], $this->checkRule(...));
        $registry->workflowApi('rules.batch', 1, ['input' => self::object([
            'ids' => $ids, 'rule' => $key, 'args' => $object, 'window' => self::object(['from' => $time, 'until' => $time]),
        ], ['ids', 'rule', 'args']), 'output' => $object],
            fn (array $args, Invocation $context) => $this->batchRule($args, $context, $registry));
        foreach (['grant', 'revoke'] as $action) {
            $fields = ['user_id' => $id, 'key' => $key, 'step_key' => $step, 'expected_revision' => $key];
            $fields['proof_refs'] = ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 1024], 'maxItems' => 8];
            if ($action === 'grant') {
                $fields['expires_at'] = $time;
            }
            $registry->workflowApi('eligibility.'.$action, 1, [
                'kind' => 'command', 'input' => self::object($fields, ['user_id', 'key', 'step_key']), 'output' => $receipt,
            ], fn (array $args, Invocation $context, string $commandKey, ?object $plan = null) =>
                $this->change($action, $args, $context, $commandKey, $plan),
                fn (array $args, Invocation $context, string $commandKey) => $this->predict($action, $args, $context, $commandKey));
        }
        $registry->workflowApi('report.append', 1, ['kind' => 'report', 'input' => self::object([
            'row_key' => $key, 'fields' => $object,
        ], ['row_key', 'fields']), 'output' => $receipt], static function (array $args): array {
            if (strlen(Runner::encode($args['fields'])) > 4096) {
                throw new Failure('report_row_too_large');
            }

            return ['state' => 'applied'];
        });
        $registry->workflowApi('state.get', 1, ['input' => self::object(['key' => $key], ['key']), 'output' => $object],
            function (array $args, Invocation $context): array {
                $row = $this->state($args, $context)->first();

                return ['revision' => (string) ($row->revision ?? 0), 'value' => Json::decode($row->value ?? null)];
            });
        $registry->workflowApi('state.compare_and_set', 1, ['kind' => 'command', 'input' => self::object([
            'key' => $key, 'expected_revision' => $key, 'value' => ['type' => 'any'], 'step_key' => $step,
        ], ['key', 'expected_revision', 'value', 'step_key']), 'output' => $receipt],
            function (array $args, Invocation $context, string $commandKey): array {
                $query = $this->state($args, $context);
                $row = (clone $query)->lockForUpdate()->first();
                if ((string) ($row->revision ?? 0) !== $args['expected_revision']) {
                    return ['state' => 'conflict', 'reason' => 'state_changed'];
                }
                $value = Runner::encode($args['value']);
                if (strlen($value) > 65536) {
                    throw new Failure('state_too_large');
                }
                $revision = 1 + (int) ($row->revision ?? 0);
                $patch = ['revision' => $revision, 'value' => $value];
                if ($row === null) {
                    $this->db->table('ext_lua_state')->insert(['binding_key' => $context->run->binding, 'state_key' => $args['key'], ...$patch]);
                } else {
                    $query->update($patch);
                }

                return ['state' => 'applied', 'receipt_id' => $commandKey, 'data' => ['revision' => (string) $revision]];
            });
    }

    public static function object(array $properties, array $required = []): array
    {
        return ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false];
    }

    private function users(array $args, Invocation $context): array
    {
        $query = User::query()->whereVisibleTo($context->actor);
        $ids = isset($args['ids']) ? Bindings::ids($args['ids'], 100) : null;
        $people = $context->people();
        if ($people !== null) {
            $ids = $ids === null ? $people : array_values(array_intersect($ids, $people));
        }
        if ($ids !== null) {
            $query->whereIn('id', $ids);
        }
        if (isset($args['group_ids'])) {
            $groups = Bindings::ids($args['group_ids'], 100);
            $query->whereHas('groups', static fn ($q) => $q->whereIn('groups.id', $groups));
        }
        foreach (['joined_from' => 'joined_at', 'active_from' => 'last_seen_at'] as $key => $field) {
            if (isset($args[$key])) {
                $query->where($field, '>=', Facts::sqlTime($args[$key]));
            }
        }
        $fields = $args['fields'] ?? ['id', 'username'];

        return $this->paginate($query, $args, $context, 'users', static function (User $user) use ($fields): array {
            $row = ['id' => (string) $user->id];
            foreach (array_intersect($fields, ['username', 'joined_at', 'active_at']) as $field) {
                $row[$field] = match ($field) {
                    'active_at' => $user->last_seen_at?->toIso8601ZuluString(),
                    'joined_at' => $user->joined_at?->toIso8601ZuluString(),
                    default => $user->username,
                };
            }

            return $row;
        });
    }

    private function discussions(array $args, Invocation $context): array
    {
        $query = Discussion::query()->whereVisibleTo($context->actor);
        if (isset($context->grant['discussion_ids'])) {
            $query->whereIn('id', $context->grant['discussion_ids']);
        }
        if (isset($args['ids'])) {
            $query->whereIn('id', Bindings::ids($args['ids'], 100));
        }
        if (isset($args['author_ids'])) {
            $query->whereIn('user_id', Bindings::ids($args['author_ids'], 100));
        }

        return $this->paginate($query, $args, $context, 'discussions', static fn (Discussion $row): array => [
            'id' => (string) $row->id, 'title' => $row->title, 'user_id' => $row->user_id === null ? null : (string) $row->user_id,
        ]);
    }

    private function createDiscussion(array $args, Invocation $context, string $commandKey): array
    {
        $tags = Bindings::ids($args['tag_ids'] ?? [], 20);
        if ($tags === []) {
            $context->restrict('discussion_tags', 'untagged');
        }
        foreach ($tags as $tag) {
            $context->restrict('discussion_tags', $tag);
        }
        // Use the native resource inside the journal transaction, including its first-post and tag validation.
        $resource = clone $this->container->make(JsonApi::class);
        $body = ['attributes' => ['title' => $args['title'], 'content' => $args['content']]];
        if ($tags !== []) {
            $body['relationships'] = ['tags' => ['data' => array_map(static fn ($id) => ['type' => 'tags', 'id' => $id], $tags)]];
        }
        $discussion = $resource->forResource(DiscussionResource::class)->forEndpoint('create')
            ->withRequest(new ServerRequest())->process(['data' => $body], [], ['actor' => $context->actor]);

        return ['state' => 'applied', 'receipt_id' => $commandKey, 'data' => [
            'discussion_id' => (string) $discussion->id, 'first_post_id' => (string) $discussion->first_post_id,
        ]];
    }

    private function enqueueNotice(array $args, Invocation $context, string $commandKey): array
    {
        $context->restrict('notice_templates', $args['template']);
        if (!$context->permitsUser($args['user_id'])) {
            throw new Failure('scope_denied', 403);
        }
        $discussionId = $args['params']->discussion_id;
        if (!in_array($discussionId, $context->grant['notice_discussion_ids'] ?? [], true)) {
            $created = $this->db->table('ext_lua_run_steps')->where('run_id', $context->run->id)
                ->where('method', 'discussions.create')->whereNotNull('receipt')->pluck('receipt');
            if (!$created->contains(static fn (string $receipt) => (Json::decode($receipt)->data->discussion_id ?? null) === $discussionId)) {
                throw new Failure('scope_denied', 403);
            }
        }
        $recipient = User::query()->whereVisibleTo($context->actor)->find($args['user_id']);
        if ($recipient === null || !Discussion::query()->whereVisibleTo($recipient)->whereKey($discussionId)->exists()
            || !Discussion::query()->whereVisibleTo($context->actor)->whereKey($discussionId)->exists()) {
            return ['state' => 'denied', 'reason' => 'notice_target_unavailable'];
        }
        Events::record($this->db, 'lua.notice', $commandKey, (string) $context->actor->id, $args['user_id'], 'topic:'.$discussionId,
            ['discussion_id' => $discussionId]);

        return ['state' => 'applied', 'receipt_id' => $commandKey, 'data' => ['notice_id' => $commandKey]];
    }

    private function wikiEntries(array $args, Invocation $context): array
    {
        $query = WikiPost::browsableDiscussions($context->actor)->with('firstPost');
        $scope = $context->grant['wiki_ids'] ?? [];
        $ids = isset($args['ids']) ? array_intersect(Bindings::ids($args['ids'], 100), $scope) : $scope;
        $query->whereIn('discussions.id', array_values($ids));
        $tags = $this->container->make(WikiTags::class);
        if (isset($args['category_tag_id'])) {
            $tags->filter($query, $context->actor, $args['category_tag_id']);
        }
        $service = $this->container->make(EntryFields::class);

        $result = $this->paginate($query, $args, $context, 'wiki', static fn (Discussion $entry): array => [
            'id' => (string) $entry->id, 'title' => $entry->title, 'type' => WikiDocument::TYPE,
            ...$service->snapshot($entry, $context->actor),
        ]);
        $categories = $tags->forEntries($context->actor, array_column($result['items'], 'id'));
        $result['items'] = array_map(static fn (array $item) => $item + ['category' => $categories[$item['id']] ?? null],
            $result['items']);

        return $result;
    }

    private function updateWiki(array $args, Invocation $context, string $commandKey): array
    {
        $context->restrict('wiki_ids', $args['id']);
        $patch = (array) $args['patch'];
        foreach (array_keys($patch) as $field) {
            $context->restrict('wiki_fields', $field);
        }
        if (isset($patch['related'])) {
            $patch['related'] = Bindings::ids($patch['related'], 100);
        }
        $entry = WikiPost::browsableDiscussions($context->actor)->find((int) $args['id']);
        if ($entry === null) {
            return ['state' => 'conflict', 'reason' => 'wiki_entry_unavailable'];
        }
        $result = $this->container->make(WikiWrites::class)->patchFields($entry, $context->actor, $patch, $args['expected_revision'],
            $context->data['event'] ?? null, $context->run->binding);
        if ($result === null) {
            return ['state' => 'conflict', 'reason' => 'wiki_revision_changed'];
        }

        return ['state' => $result['revision'] === $args['expected_revision'] ? 'unchanged' : 'applied',
            'receipt_id' => $commandKey, 'data' => ['revision' => $result['revision']]];
    }

    private function paginate($query, array $args, Invocation $context, string $name, callable $project): array
    {
        $cursor = $args['cursor'] ?? null;
        unset($args['cursor']);
        $queryDigest = Json::digest([$name, $context->run->id, $context->run->binding_revision, $args]);
        $secret = Json::decode($context->run->run_snapshot)->cursor_secret;
        $sign = static fn ($after, $maximum): string => substr(hash_hmac('sha256', $queryDigest.':'.$after.':'.$maximum, $secret), 0, 32);
        $after = 0;
        $maximum = 0;
        if ($cursor === null) {
            $maximum = (int) (clone $query)->max('id');
        } else {
            $parts = explode('.', $cursor);
            if (count($parts) !== 3 || ($after = Facts::id($parts[1])) === null
                || ($maximum = Facts::id($parts[2])) === null || $after > $maximum || !hash_equals($sign($after, $maximum), $parts[0])) {
                throw new Failure('invalid_cursor');
            }
        }
        $limit = $args['limit'] ?? 30;
        $page = $query->where('id', '>', $after)->where('id', '<=', $maximum)->orderBy('id')->limit($limit + 1)->get();
        $items = $page->take($limit)->map($project)->all();

        $last = $items[$limit - 1]['id'] ?? null;

        return ['items' => $items, 'next_cursor' => $page->count() > $limit ? $sign($last, $maximum).'.'.$last.'.'.$maximum : null];
    }

    private function batch(array $args, Invocation $context, Registry $registry): array
    {
        $ids = Bindings::ids($args['ids'], 100);
        $people = $context->people();
        $candidates = $people === null ? $ids : array_values(array_intersect($ids, $people));
        $visible = User::query()->whereVisibleTo($context->actor)->whereIn('id', $candidates)->pluck('id')->map(static fn ($id) => (string) $id)->all();
        $window = Facts::window($this->context($context, null, (array) ($args['window'] ?? [])));
        $rows = [];
        $seen = [];
        foreach ($args['sources'] as $source) {
            if (isset($seen[$source->name])) {
                throw new Failure('duplicate_fact_source');
            }
            $seen[$source->name] = true;
            $context->restrict('facts', $source->name);
            [$schema, $read] = $registry->workflowFactDefinition($source->name, $source->version);
            $params = $source->args ?? (object) [];
            Schema::check($params, $schema, 0, true);
            $values = $read($visible, (array) $params, $context, $window);
            foreach ($ids as $id) {
                $fact = in_array($id, $visible, true)
                    ? ($values[$id] ?? ['state' => 'unknown', 'reason' => 'fact_unavailable'])
                    : ['state' => 'unknown', 'reason' => 'subject_unavailable'];
                if ($source->name === 'achievements.status' && $source->version === 1 && $fact['state'] === 'known'
                    && $context->mode === 'review' && ($context->grant['review_evidence'] ?? 'snapshot') === 'current') {
                    $fact['proof_ref'] = $this->review->reference($context, $id, $params->achievement_id, $fact);
                }
                if (in_array($source->name, ['achievements.status', 'tasks.completed_periods'], true)) {
                    unset($fact['proof']);
                }
                $rows[$id][$source->name] = $fact;
            }
        }

        return ['rows' => (object) $rows];
    }

    private function wikiEdits(array $ids, Invocation $context, array $window): array
    {
        $query = $this->db->table('ext_lua_wiki_contributions')->whereIn('user_id', $ids)
            ->whereIn('discussion_id', WikiPost::browsableDiscussions($context->actor)->select('discussions.id'));
        $counts = $this->window($query, 'occurred_at', $window)->selectRaw('user_id, count(*) as total')->groupBy('user_id')
            ->pluck('total', 'user_id')->all();
        $coverage = $this->db->table('ext_lua_wiki_contributions')->min('occurred_at');
        $complete = $coverage !== null && $window['from'] !== null && $window['from'] >= $coverage;
        $result = [];
        foreach ($ids as $id) {
            $result[$id] = $complete ? ['state' => 'known', 'value' => (int) ($counts[$id] ?? 0)]
                : ['state' => 'unknown', 'reason' => 'history_coverage_unverified'];
        }

        return $result;
    }

    private function replies(array $ids, array $window): array
    {
        $guest = new Guest();
        $query = WikiPost::publishedPosts($guest)->whereIn('posts.user_id', $ids)->where('posts.number', '>', 1)
            ->whereNull('posts.ext_parent_post_id')->whereIn('posts.discussion_id', Discussion::query()->whereVisibleTo($guest)->select('id'));
        $groups = $this->window($query, 'posts.created_at', $window)
            ->select('posts.user_id', 'posts.discussion_id')->selectRaw('count(*) as total')->groupBy('posts.user_id', 'posts.discussion_id')
            ->orderBy('posts.user_id')->orderBy('posts.discussion_id')->limit(2501)->get();
        if ($groups->count() > 2500) {
            return array_fill_keys($ids, ['state' => 'unknown', 'reason' => 'aggregate_truncated']);
        }
        $result = array_fill_keys($ids, ['state' => 'known', 'value' => (object) []]);
        $byUser = [];
        foreach ($groups as $row) {
            $byUser[$row->user_id][(string) $row->discussion_id] = (int) $row->total;
        }
        foreach ($byUser as $id => $topics) {
            $result[$id]['value'] = (object) $topics;
        }

        return $result;
    }

    private function status(array $ids, Invocation $context, array $args, array $window): array
    {
        $key = Library::key($args['key'] ?? null);
        $context->restrict('eligibility_keys', $key);
        $rows = $this->db->table('ext_lua_eligibility')->where('eligibility_key', $key)->whereIn('user_id', $ids)
            ->where('granted_at', '<=', $window['as_of'])
            ->where(static fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $window['as_of']))
            ->distinct()->pluck('user_id')->mapWithKeys(static fn ($id) => [$id => true])->all();
        $result = [];
        foreach ($ids as $id) {
            $result[$id] = ['state' => 'known', 'value' => isset($rows[$id])];
        }

        return $result;
    }

    private function window($query, string $column, array $bounds)
    {
        return $query->where($column, '<=', $bounds['as_of'])
            ->when($bounds['from'], static fn ($q, $from) => $q->where($column, '>=', $from))
            ->when($bounds['until'], static fn ($q, $until) => $q->where($column, '<', $until));
    }

    private function checkRule(array $args, Invocation $context): array
    {
        $context->restrict('rules', $args['rule']);
        if (!$context->permitsUser($args['user_id'])) {
            throw new Failure('scope_denied', 403);
        }

        return $this->rules->check($this->context($context, $args['user_id'], (array) ($args['window'] ?? [])), $args['rule'], (array) $args['args']);
    }

    private function batchRule(array $args, Invocation $context, Registry $registry): array
    {
        $context->restrict('rules', $args['rule']);
        if (!preg_match('/\A([a-z][a-z0-9_.]+)@([1-9][0-9]{0,5})\z/', $args['rule'], $match)) {
            throw new Failure('invalid_rule_version');
        }
        $provider = 'mysql.'.$match[1];
        $restricted = new Invocation($context->actor, $context->run, [...$context->grant, 'facts' => [$provider]],
            $context->data, $context->mode);
        $result = $this->batch([
            ...$args, 'sources' => [(object) ['name' => $provider, 'version' => (int) $match[2], 'args' => $args['args']]],
        ], $restricted, $registry);
        $rows = [];
        foreach ($result['rows'] as $id => $row) {
            $rows[$id] = $row[$provider];
        }

        return ['rows' => (object) $rows];
    }

    private function predict(string $action, array $args, Invocation $context, string $commandKey): array
    {
        $this->review->validate($context, $args['user_id'], $args['proof_refs'] ?? []);
        $item = $this->changeItem($action, $args, $context);
        $unchanged = $item['previously_granted'] === ($action === 'grant')
            && ($action === 'revoke' || $item['expires_at'] === $item['previous_expiry']);
        $receipt = ['state' => $unchanged ? 'unchanged' : 'applied', 'receipt_id' => $commandKey, 'data' => [
            'revision' => (string) ($item['revision'] + ($unchanged ? 0 : 1)),
        ]];

        return [$receipt, $item];
    }

    private function change(string $action, array $args, Invocation $context, string $commandKey, ?object $plan): array
    {
        $item = $plan === null ? $this->changeItem($action, $args, $context) : (array) $plan;
        if (!$context->permitsUser($args['user_id'])) {
            throw new Failure('scope_denied', 403);
        }
        $context->restrict('eligibility_keys', $args['key']);
        $this->review->validate($context, $args['user_id'], $args['proof_refs'] ?? [], apply: true);
        $result = $this->eligibility->apply($this->context($context, $item['user_id']), $item);
        if ($result['state'] === 'stale') {
            return ['state' => 'conflict', 'reason' => $result['reason']];
        }
        if ($result['state'] === 'applied') {
            Events::record($this->db, 'eligibility.changed', 'eligibility:'.$commandKey, (string) $context->actor->id,
                $item['user_id'], 'eligibility:'.$item['key'], ['user_id' => $item['user_id'], 'action' => $action, 'key' => $item['key']],
                $context->data['event'] ?? null, $context->run->binding);
        }

        return ['state' => $result['state'], 'receipt_id' => $commandKey, 'data' => ['revision' => (string) $result['revision']]];
    }

    private function changeItem(string $action, array $args, Invocation $context): array
    {
        if (!$context->permitsUser($args['user_id'])) {
            throw new Failure('scope_denied', 403);
        }
        $context->restrict('eligibility_keys', $args['key']);
        $item = $this->eligibility->plan($this->context($context, $args['user_id']), [[
            'user_id' => $args['user_id'], 'key' => $args['key'], 'action' => $action, 'expires_at' => $args['expires_at'] ?? null,
        ]])[0]['data'];
        if (isset($args['expected_revision'])) {
            if (!preg_match('/\A(0|[1-9][0-9]{0,9})\z/', $args['expected_revision'])) {
                throw new Failure('invalid_revision');
            }
            $item['revision'] = (int) $args['expected_revision'];
        }

        return $item;
    }

    private function context(Invocation $context, ?string $subject, array $period = []): Context
    {
        return new Context(
            $context->actor, 'preview', $context->run->hook, $subject, $context->run->source, $context->run->scope,
            [], ['period' => $period], str_replace(' ', 'T', $context->run->as_of).'Z',
        );
    }

    private function state(array $args, Invocation $context)
    {
        return $this->db->table('ext_lua_state')->where([
            'binding_key' => $context->run->binding, 'state_key' => Library::key($args['key']),
        ]);
    }
}
