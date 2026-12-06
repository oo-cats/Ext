<?php

declare(strict_types=1);

namespace Local\Ext\Lua\Business;

use Flarum\Foundation\ValidationException;
use Flarum\Http\RequestUtil;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Lua\Workflow;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class AcknowledgementController implements RequestHandlerInterface
{
    public function __construct(private Facts $facts, private Workflow $workflow) {}

    public function handle(ServerRequestInterface $request): JsonResponse
    {
        $actor = RequestUtil::getActor($request);
        $actor->assertRegistered();
        $actor->assertCan('viewForum');
        $topicId = (string) $request->getAttribute('routeParameters')['id'];
        $accepted = ((array) $request->getParsedBody())['accepted'] ?? null;
        if (!is_bool($accepted)) {
            throw new ValidationException(['accepted' => '请明确选择是否确认。']);
        }

        $this->facts->saveAcknowledgement($this->workflow, $actor, $topicId, $accepted);

        return new JsonResponse(['topic_id' => $topicId, 'accepted' => $accepted], 200, ['Cache-Control' => 'private, no-store']);
    }
}
