<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class InternalApi implements RequestHandlerInterface
{
    public function __construct(private Live $live) {}

    public function handle(ServerRequestInterface $request): JsonResponse
    {
        $secret = getenv('EXT_CANVAS_INTERNAL_KEY');
        if (!$secret || strlen($secret) < 32 || !hash_equals($secret, $request->getHeaderLine('X-Ext-Canvas-Key'))) {
            throw new ApiError('route_unavailable', 404);
        }
        $payload = Input::object($request->getParsedBody(), 'body');
        $action = $request->getAttribute('routeParameters')['internal'];
        return new JsonResponse(['data' => $action === 'redeem' ? $this->live->redeem($payload) : $this->live->control($payload)],
            200, ['Cache-Control' => 'private, no-store']);
    }
}
