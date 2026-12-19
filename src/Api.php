<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Flarum\Http\RequestUtil;
use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Lua\Failure;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

abstract class Api implements RequestHandlerInterface
{
    final public function handle(ServerRequestInterface $request): JsonResponse
    {
        try {
            $route = $request->getAttribute('routeParameters', []);
            return $this->dispatch(RequestUtil::getActor($request), $request->getMethod(),
                $route, array_diff_key($request->getQueryParams(), $route),
                $this->requestBody($request));
        } catch (ApiError $error) {
            $item = ['status' => (string) $error->status, 'code' => $error->reason,
                'detail' => str_replace('_', ' ', $error->reason)];
            if ($error->pointer !== null) {
                $item['source'] = ['pointer' => $error->pointer];
            }
            if ($error->meta !== []) {
                $item['meta'] = $error->meta;
            }

            $headers = ['Cache-Control' => 'private, no-store'];
            $retryAfter = $error->meta['retryAfter'] ?? null;
            if ($error->status === 429 && is_int($retryAfter) && $retryAfter > 0) {
                $headers['Retry-After'] = (string) $retryAfter;
            }

            return new JsonResponse(['errors' => [$item]], $error->status, $headers);
        } catch (Failure $error) {
            return new JsonResponse(['errors' => [['status' => (string) $error->status, 'code' => $error->reason,
                'detail' => str_replace('_', ' ', $error->reason)]]], $error->status, ['Cache-Control' => 'private, no-store']);
        }
    }

    protected function requestBody(ServerRequestInterface $request): array
    {
        return Input::object($request->getParsedBody() ?? [], '/');
    }

    abstract protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse;

    public static function authorize(User $actor, ?string $permission = null): void
    {
        if ($actor->isGuest()) {
            throw new ApiError('authentication_required', 401);
        }
        if ($permission !== null && !$actor->hasPermission('local-ext.'.$permission)) {
            throw new ApiError('permission_denied', 403);
        }
    }

    protected function response(mixed $data, int $status = 200, ?array $meta = null): JsonResponse
    {
        return new JsonResponse(['data' => $data, ...($meta === null ? [] : ['meta' => $meta])], $status,
            ['Cache-Control' => 'private, no-store']);
    }
}
