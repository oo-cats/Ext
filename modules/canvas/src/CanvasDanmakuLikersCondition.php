<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

final class CanvasDanmakuLikersCondition extends CanvasCondition
{
    protected const INDEX = 2;
    protected const UNIT = '人';

    public function definition(): array
    {
        $definition = parent::definition();
        $definition['label'] = '弹幕获得的点赞人数';
        $definition['paramsSchema']['properties']['minimum']['title'] = '最少点赞人数';
        return $definition;
    }
}
