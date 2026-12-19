<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Flarum\User\User;
use Local\Ext\Canvas\CanvasFacts;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Lua\Failure;
use Local\Ext\Lua\Library;
use Local\Ext\Lua\V2\Bindings;
use Local\Ext\Lua\V2\DecisionRunner;
use Local\Ext\Lua\V2\Json;
use Local\Ext\Lua\V2\PolicyTicket;

final readonly class PinnedPolicy implements TaskCondition, ConditionSchedule
{
    public function __construct(private Bindings $bindings, private Library $library,
        private DecisionRunner $runner, private TaskFacts $facts, private CanvasFacts $canvas) {}

    public function definition(): array
    {
        $fields = ['bindingKey' => ['type' => 'string', 'maxLength' => 80],
            'facts' => ['type' => 'array', 'maxItems' => 8, 'items' => ['type' => 'object']]];

        return ['typeKey' => 'lua.policy', 'typeVersion' => 2, 'label' => '已发布 Lua 策略与事实',
            'paramsSchema' => ['type' => 'object', 'properties' => $fields, 'required' => ['bindingKey'], 'additionalProperties' => false]];
    }

    public function schedule(array $params): array
    {
        return ['sources' => DomainCondition::sources(['typeKey' => 'lua.policy', 'params' => $params]),
            'periodic' => true, 'historical' => false];
    }

    public static function declarations(array $params): array
    {
        $keys = [];
        foreach ($params['facts'] ?? [] as $fact) {
            $fact = (array) $fact;
            Input::fields($fact, ['key', 'name', 'version', 'args', 'window'], ['key', 'name', 'version', 'args']);
            $key = Input::text($fact['key'], 'condition/facts/key', 80);
            if (isset($keys[$key]) || !preg_match('/^[a-z][a-z0-9_.-]*$/D', $key) || $fact['version'] !== 1) {
                Input::bad('condition/facts');
            }
            $name = Input::option($fact['name'], 'condition/facts/name', ['tasks.completed_periods', 'achievements.status', ...CanvasFacts::NAMES]);
            $arg = match ($name) { 'tasks.completed_periods' => 'task_id', 'achievements.status' => 'achievement_id', default => 'board_id' };
            $args = (array) $fact['args'];
            Input::fields($args, [$arg], [$arg]);
            $window = (array) ($fact['window'] ?? []);
            Input::fields($window, ['from', 'until']);
            $from = Input::time($window['from'] ?? null, 'condition/facts/window/from');
            $until = Input::time($window['until'] ?? null, 'condition/facts/window/until');
            if ($from !== null && $until !== null && $from >= $until) {
                Input::bad('condition/facts/window');
            }
            $keys[$key] = ['name' => $name, 'args' => [$arg => Input::id($args[$arg], 'condition/facts/args')],
                'window' => ['from' => $from, 'until' => $until]];
        }
        return $keys;
    }

    public function snapshot(string $definition, string $mode, array $params): array
    {
        $sources = self::declarations($params);
        $scope = ($mode === 'award' ? 'achievement:' : 'task:').$definition;
        $hook = $mode === 'award' ? 'achievements.check' : 'tasks.check';
        try {
            $binding = $this->bindings->find($params['bindingKey']);
            $version = $this->library->version($binding->script, (int) $binding->version);
            if ($binding->hook !== $hook || $binding->run_mode !== 'decision'
                || !in_array($binding->scope, Library::scopes($scope), true)
                || ($sources && !isset(Library::decode($version->apis)['policy.fact']))) {
                throw new ApiError('invalid_policy_binding');
            }
            $policy = ['binding' => $binding->key, 'hook' => $hook, 'hook_version' => (int) $binding->hook_version,
                'scope' => $scope, 'script' => $binding->script, 'version' => (int) $binding->version,
                'params' => $binding->params, 'executor' => (string) $binding->executor_id, 'sources' => $sources,
                'source_digest' => hash('sha256', $this->library->source($version))];
            $this->current($policy);
            return $policy;
        } catch (Failure $failure) {
            throw new ApiError($failure->reason);
        }
    }

    public function lockControls(): void
    {
        $this->bindings->gate();
    }

    public function current(array $policy): object
    {
        $gate = $this->bindings->gate();
        try {
            $binding = $this->bindings->find($policy['binding']);
        } catch (Failure) {
            throw new ApiError('policy_changed');
        }
        $grant = Library::decode($binding->grant_json);
        if (!$gate->online || $binding->control_state !== 'enabled' || $binding->hook !== $policy['hook']
            || (int) $binding->hook_version !== $policy['hook_version'] || (string) $binding->executor_id !== $policy['executor']
            || !in_array($binding->scope, Library::scopes($policy['scope']), true)
            || array_diff(array_keys($policy['sources']), $grant['facts'] ?? [])
            || !User::query()->find($policy['executor'])?->isAdmin()) {
            throw new ApiError('policy_changed');
        }

        foreach ($policy['sources'] as $source) {
            if (in_array($source['name'], CanvasFacts::NAMES, true)
                && !in_array($source['args']['board_id'], $grant['canvas_ids'] ?? [], true)) {
                throw new ApiError('scope_denied', 403);
            }
        }
        return $binding;
    }

    public function prepare(array $policy, ConditionBatch $batch, string $subject): PolicyTicket
    {
        $current = $this->current($policy);
        $grant = Library::decode($current->grant_json);
        if (isset($grant['user_ids']) && !in_array($subject, $grant['user_ids'], true)) {
            throw new ApiError('scope_denied', 403);
        }
        $facts = $this->evidence($policy, $batch, $subject);
        $public = $facts;
        $unknown = null;
        foreach ($public as &$fact) {
            unset($fact['proof']);
            if ($fact['state'] !== 'known') {
                $unknown = ($fact['reason'] ?? null) === 'history_coverage_unverified' ? 'history_coverage_unverified' : ($unknown ?? 'fact_unavailable');
            }
        }
        unset($fact);
        $expiry = Library::time(20);
        try {
            $version = $this->library->version($policy['script'], $policy['version']);
            if (!hash_equals($policy['source_digest'], hash('sha256', $this->library->source($version)))) {
                throw new ApiError('policy_changed');
            }
            $verdict = $unknown !== null ? ['state' => 'unknown', 'reason' => $unknown]
                : $this->runner->evaluate((object) [...(array) $current, 'script' => $policy['script'],
                    'version' => $policy['version'], 'params' => $policy['params'],
                    'grant_json' => Input::json(['facts' => array_keys($public)])], $batch->actor, $subject, $policy['scope'], [
                        'period' => $batch->window, 'period_key' => $batch->periodKey, 'definition_id' => $batch->definitionId,
                        'facts' => $public,
                    ], $batch->asOf);
        } catch (Failure $failure) {
            throw new ApiError($failure->reason);
        }
        return new PolicyTicket($policy['hook'], $policy['scope'], (string) $batch->actor->id, $subject, Json::digest($policy),
            $this->digest($batch, $facts), $expiry, $verdict);
    }

    public function confirm(PolicyTicket $ticket, array $policy, ConditionBatch $batch, string $subject): array
    {
        $current = $this->current($policy);
        $allowed = Library::decode($current->grant_json)['user_ids'] ?? null;
        if (($allowed !== null && !in_array($subject, $allowed, true)) || $ticket->expiresAt <= Library::time()
            || $ticket->actorId !== (string) $batch->actor->id || $ticket->subjectId !== $subject
            || !hash_equals($ticket->policyDigest, Json::digest($policy))
            || !hash_equals($ticket->evidenceDigest, $this->digest($batch, $this->evidence($policy, $batch, $subject, true)))) {
            throw new ApiError('policy_changed');
        }
        return $ticket->verdict;
    }

    private function digest(ConditionBatch $batch, array $facts): string
    {
        return Json::digest([$batch->periodKey, $batch->window, $batch->asOf, $facts]);
    }

    private function evidence(array $policy, ConditionBatch $batch, string $subject, bool $locked = false): array
    {
        $facts = [];
        foreach ($policy['sources'] as $key => $source) {
            if (in_array($source['name'], CanvasFacts::NAMES, true)) {
                $effective = $batch->window;
                $from = array_filter([$effective['from'], $source['window']['from'], $batch->acceptedFrom[$subject] ?? null]);
                $until = array_filter([$effective['until'], $source['window']['until']]);
                $window = ['from' => $from ? max($from) : null, 'until' => $until ? min($until) : null];
                $facts[$key] = $this->canvas->read($source['name'], $batch->actor, [$subject], $source['args']['board_id'],
                    $window, $batch->asOf, $locked)[$subject];
                continue;
            }
            $facts[$key] = $this->facts->read($source['name'], $batch->actor, [$subject], $source['args'], $source['window'], $batch->asOf, $locked)[$subject];
        }
        return $facts;
    }

    public function evaluateMany(ConditionBatch $batch): array
    {
        $results = [];
        foreach ($batch->subjectIds as $subject) {
            try {
                $policy = $batch->policy ?? $this->snapshot($batch->definitionId, $batch->mode, $batch->params);
                $verdict = $this->prepare($policy, $batch, $subject)->verdict;
                $results[$subject] = ['state' => $verdict['state'], 'reasonCode' => $verdict['reason'] ?? null];
            } catch (ApiError $failure) {
                $results[$subject] = ['state' => 'unknown', 'reasonCode' => $failure->reason];
            }
        }

        return $results;
    }
}
