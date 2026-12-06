<?php

declare(strict_types=1);

namespace Local\Ext\Lua\V2;

use Flarum\User\User;
use Local\Ext\Lua\Failure;
use Local\Ext\Lua\Library;
use Local\Ext\Lua\Registry;
use Local\Ext\Lua\Runner;
use Local\Ext\Lua\Schema;

final readonly class DecisionRunner
{
    public function __construct(private Library $library, private Registry $registry, private Runner $runner) {}

    public function evaluate(object $binding, User $actor, ?string $subject, string $scope, array $data, ?string $asOf = null): array
    {
        $hookVersion = (int) $binding->hook_version;
        $hook = $this->registry->workflowHookDefinition($binding->hook, $hookVersion);
        $published = $this->library->version($binding->script, (int) $binding->version, 2);
        $apis = Library::decode($published->apis);
        $grant = Library::decode($binding->grant_json);
        $run = (object) ['binding' => $binding->key, 'scope' => $scope, 'as_of' => $asOf === null ? Library::time() : str_replace(['T', 'Z'], [' ', ''], $asOf)];
        $invocation = new Invocation($actor, $run, $grant, $data, 'decision');
        $public = $data;
        unset($public['facts'], $public['evidence']);
        $input = Json::decode(Runner::encode((object) $public));
        Schema::check($input, $hook['input'], 0, true);
        $calls = 0;
        $result = $this->runner->execute([
            'source' => $this->library->source($published), 'apis' => array_keys($apis), 'instructions' => 100000,
            'memory_bytes' => 8 * 1024 * 1024,
            'context' => [
                'hook' => $binding->hook, 'hook_version' => $hookVersion, 'mode' => 'decision', 'scope' => $scope,
                'subject_id' => $subject, 'params' => Json::decode($binding->params), 'data' => $input,
                'as_of' => str_replace(' ', 'T', $run->as_of).'Z',
            ],
        ], function (string $name, array $args, int $deadline) use ($invocation, $apis, &$calls) {
            if (++$calls > 12 || !isset($apis[$name]) || count($args) !== 1 || hrtime(true) >= $deadline) {
                throw new Failure('invalid_workflow_call', 403);
            }
            [$definition, $handler] = $this->registry->workflowMethod($name, $apis[$name]);
            if (!in_array('decision', $definition['modes'], true)) {
                throw new Failure('api_stage_denied', 403);
            }
            Schema::check($args[0], $definition['input'], 0, true);
            $output = $handler((array) $args[0], $invocation);
            if (hrtime(true) >= $deadline) {
                throw new Failure('runtime_timeout', 503);
            }
            Schema::check($output, $definition['output']);

            return $output;
        }, 0.75, true);
        Schema::check($result, $hook['output'], 0, true);

        return json_decode(Runner::encode($result), true, 24, JSON_THROW_ON_ERROR);
    }
}
