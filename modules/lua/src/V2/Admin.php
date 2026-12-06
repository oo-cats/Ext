<?php

declare(strict_types=1);

namespace Local\Ext\Lua\V2;

use Flarum\Http\RequestUtil;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Lua\Failure;
use Local\Ext\Lua\Library;
use Local\Ext\Lua\Registry;
use Local\Ext\Lua\Runner;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class Admin implements RequestHandlerInterface
{
    public function __construct(
        private Bindings $bindings, private Jobs $jobs, private Library $library, private Registry $registry, private Runner $runner, private Events $events,
    ) {}

    public function handle(ServerRequestInterface $request): JsonResponse
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertAdmin();
        $route = $request->getAttribute('routeParameters');
        $section = $route['section'];
        $key = $route['key'] ?? null;
        $action = $route['action'] ?? null;
        $input = (array) $request->getParsedBody();
        $params = array_diff_key($request->getQueryParams(), $route);
        $after = max(0, (int) ($params['after'] ?? 0));
        $headers = ['Cache-Control' => 'private, no-store'];
        try {
            if ($section === 'runs' && $key !== null && !preg_match('/\A[1-9][0-9]{0,15}\z/', $key)) {
                throw new Failure('run_not_found', 404);
            }
            $payload = match ([$request->getMethod(), $section, $key !== null, $action]) {
                ['GET', 'catalog', false, null] => [...$this->registry->workflowCatalog(), 'runtime_available' => $this->runner->available()],
                ['GET', 'events', false, null] => $this->events->status(),
                ['POST', 'events', true, 'retry'] => ['event' => $this->events->retry($key)],
                ['GET', 'control', false, null] => ['control' => $this->bindings->gate()],
                ['PUT', 'control', false, null] => ['control' => $this->bindings->setGate($actor, $input)],
                ['GET', 'scripts', false, null] => $this->library->scriptPage($params),
                ['GET', 'scripts', true, null] => $this->library->script($key, 2),
                ['GET', 'scripts', true, 'versions'] => $this->library->versionPage($key, $params),
                ['POST', 'scripts', false, null] => ['script' => $this->library->save($actor, $input, contract: 2)],
                ['PUT', 'scripts', true, null] => ['script' => $this->library->save($actor, $input, $key, 2)],
                ['POST', 'scripts', true, 'publish'] => ['version' => $this->library->publish($actor, $key,
                    $input['revision'] ?? null, 2, $input['draft_id'] ?? null)],
                ['PUT', 'scripts', true, 'archive'] => ['script' => $this->library->archive($key,
                    Input::integer($input['revision'] ?? null, 'revision'), Input::flag($input['archived'] ?? null, 'archived'),
                    $input['draft_id'] ?? null)],
                ['DELETE', 'scripts', true, null] => $this->deleteDraft($key, $input),
                ['GET', 'bindings', false, null] => $this->bindings->list($params),
                ['GET', 'bindings', true, null] => ['binding' => $this->bindings->detail($key)],
                ['PUT', 'bindings', true, null] => ['binding' => $this->bindings->save($actor, $key, $input)],
                ['POST', 'bindings', true, 'control'] => ['binding' => $this->bindings->control($key, $input)],
                ['PUT', 'bindings', true, 'archive'] => ['binding' => $this->bindings->archive($key,
                    Input::integer($input['revision'] ?? null, 'revision'), Input::flag($input['archived'] ?? null, 'archived'))],
                ['POST', 'runs', false, null] => ['run' => $this->jobs->start($actor, $input)],
                ['GET', 'runs', false, null] => ['items' => $this->jobs->list($after)],
                ['GET', 'runs', true, null], ['GET', 'runs', true, 'items'] => $this->jobs->detail((int) $key, $after),
                ['GET', 'runs', true, 'report'] => $this->jobs->detail((int) $key, $after, 'report'),
                ['POST', 'runs', true, 'confirm'] => ['run' => $this->jobs->confirm($actor, (int) $key, $input['digest'] ?? null)],
                ['POST', 'runs', true, 'cancel'] => ['run' => $this->jobs->cancel((int) $key)],
                default => throw new Failure('not_found', 404),
            };
        } catch (Failure|ApiError $failure) {
            return new JsonResponse(['errors' => [['code' => $failure->reason, 'detail' => $failure->reason,
                ...($failure instanceof ApiError && $failure->pointer !== null ? ['source' => ['pointer' => $failure->pointer]] : []),
            ]]], $failure->status, $headers);
        } catch (\JsonException) {
            return new JsonResponse(['errors' => [['code' => 'invalid_json']]], 422, $headers);
        }

        return new JsonResponse($payload, 200, $headers);
    }

    private function deleteDraft(string $key, array $input): array
    {
        $this->library->deleteDraft($key, Input::integer($input['revision'] ?? null, 'revision'), $input['draft_id'] ?? null);

        return ['deleted' => true];
    }
}
