<?php

declare(strict_types=1);

namespace Local\Ext\Lua;

use Flarum\Http\RequestUtil;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class Admin implements RequestHandlerInterface
{
    public function __construct(
        private Registry $registry,
        private Runner $runner,
        private Library $library,
        private Workflow $workflow,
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
        $headers = ['Cache-Control' => 'private, no-store'];

        try {
            if ($section === 'runs' && $key !== null && !preg_match('/^[1-9][0-9]{0,15}$/D', $key)) {
                throw new Failure('run_not_found', 404);
            }
            $payload = match ([$request->getMethod(), $section, $key !== null, $action]) {
                ['GET', 'catalog', false, null] => [...$this->registry->catalog(), 'runtime_available' => $this->runner->available()],
                ['GET', 'scripts', false, null] => ['items' => $this->library->scripts()],
                ['GET', 'scripts', true, null] => $this->library->script($key),
                ['POST', 'scripts', false, null] => ['script' => $this->library->save($actor, $input)],
                ['PUT', 'scripts', true, null] => ['script' => $this->library->save($actor, $input, $key)],
                ['POST', 'scripts', true, 'publish'] => ['version' => $this->library->publish($actor, $key, $input['revision'] ?? null)],
                ['GET', 'bindings', false, null] => ['items' => $this->library->bindings()],
                ['PUT', 'bindings', true, null] => ['binding' => $this->library->bind($actor, $key, $input)],
                ['POST', 'preview', false, null] => ['run' => $this->workflow->preview($actor, $input)],
                ['GET', 'runs', false, null] => ['items' => $this->workflow->runs()],
                ['GET', 'runs', true, null] => $this->workflow->run((int) $key, max(0, (int) ($request->getQueryParams()['after'] ?? 0))),
                ['POST', 'runs', true, 'confirm'] => ['run' => $this->workflow->confirm($actor, (int) $key, $input['digest'] ?? null)],
                ['POST', 'runs', true, 'cancel'] => ['run' => $this->workflow->cancel((int) $key)],
                default => throw new Failure('not_found', 404),
            };
        } catch (Failure $failure) {
            return new JsonResponse(['errors' => [['code' => $failure->reason, 'detail' => $failure->reason]]], $failure->status, $headers);
        } catch (\JsonException) {
            return new JsonResponse(['errors' => [['code' => 'invalid_json', 'detail' => 'invalid_json']]], 422, $headers);
        }

        return new JsonResponse($payload, 200, $headers);
    }
}
