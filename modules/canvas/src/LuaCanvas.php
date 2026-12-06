<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

use Local\Ext\Common\Input;
use Local\Ext\Lua\Registry;
use Local\Ext\Lua\V2\Invocation;
use Local\Ext\Lua\V2\Provider;

final readonly class LuaCanvas
{
    public function __construct(private CanvasFacts $facts) {}

    public function register(Registry $registry): void
    {
        foreach (['canvas.layer.published', 'canvas.layer.like_changed', 'canvas.board.changed'] as $event) {
            $registry->workflowHook($event, 1, ['type' => 'object'], 'event');
        }
        foreach (CanvasFacts::NAMES as $name) {
            $registry->workflowFact($name, 1, Provider::object(['board_id' => ['type' => 'string', 'maxLength' => 19]], ['board_id']),
                function (array $ids, array $args, Invocation $context, array $window) use ($name): array {
                    $board = Input::id($args['board_id'], 'board_id');
                    $context->restrict('canvas_ids', $board);
                    $rows = $this->facts->read($name, $context->actor, $ids, $board,
                        ['from' => Input::iso($window['from']), 'until' => Input::iso($window['until'])], Input::iso($window['as_of']));
                    return array_map(fn ($row) => array_diff_key($row, ['proof' => true]), $rows);
                });
        }
    }
}
