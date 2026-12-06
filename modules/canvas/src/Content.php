<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final class Content
{
    public const MAX_BYTES = 4000000;

    public static function empty(): array
    {
        return ['schemaVersion' => 1, 'brushVersion' => 1, 'strokes' => [], 'stickers' => []];
    }

    public static function token(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[a-f0-9]{32}$/D', $value)) {
            throw new ApiError('invalid_canvas_id', 422);
        }
        return $value;
    }

    public static function color(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^#[a-f0-9]{6}$/D', $value)) {
            throw new ApiError('invalid_canvas_color', 422);
        }
        return $value;
    }

    private static function number(mixed $value, float $min, float $max, int $precision = 1): float
    {
        if ((!is_float($value) && !is_int($value)) || !is_finite((float) $value) || $value < $min || $value > $max) {
            throw new ApiError('invalid_canvas_geometry', 422);
        }
        return round((float) $value, $precision) + 0.0;
    }

    public static function normalize(mixed $data, int $width, int $height): array
    {
        $data = Input::object($data, 'content');
        $out = self::empty();
        if (($data['schemaVersion'] ?? null) !== 1 || ($data['brushVersion'] ?? null) !== 1) {
            throw new ApiError('invalid_canvas_content_version', 422);
        }
        $pointCount = 0;
        $ids = [];
        foreach (Input::list($data['strokes'] ?? null, 'strokes', 1500) as $item) {
            $stroke = Input::object($item, 'stroke');
            $id = self::token($stroke['id'] ?? null);
            $tool = Input::option($stroke['tool'] ?? null, 'tool', ['pen', 'eraser', 'line', 'rect', 'ellipse']);
            $points = [];
            foreach (Input::list($stroke['points'] ?? null, 'points', 30000) as $point) {
                if (count(Input::list($point, 'point', 3)) !== 3) {
                    Input::bad('point');
                }
                [$x, $y, $pressure] = $point;
                $points[] = [self::number($x, 0, $width), self::number($y, 0, $height), self::number($pressure, 0, 1, 3)];
            }
            $pointCount += count($points);
            if ($points === [] || isset($ids[$id]) || $pointCount > 30000 || (!in_array($tool, ['pen', 'eraser'], true) && count($points) !== 2)) {
                throw new ApiError('invalid_canvas_stroke', 422);
            }
            $ids[$id] = true;
            $out['strokes'][] = ['id' => $id, 'tool' => $tool, 'color' => self::color($stroke['color'] ?? null),
                'size' => self::number($stroke['size'] ?? null, 1, 32),
                'pointerType' => Input::option($stroke['pointerType'] ?? null, 'pointerType', ['pen', 'mouse', 'touch']),
                'points' => $points];
        }
        foreach (Input::list($data['stickers'] ?? null, 'stickers', 32) as $item) {
            $sticker = Input::object($item, 'sticker');
            $id = self::token($sticker['id'] ?? null);
            if (isset($ids[$id])) {
                throw new ApiError('invalid_canvas_sticker', 422);
            }
            $ids[$id] = true;
            $out['stickers'][] = ['id' => $id, 'attachmentId' => self::token($sticker['attachmentId'] ?? null),
                'x' => self::number($sticker['x'] ?? null, 0, $width), 'y' => self::number($sticker['y'] ?? null, 0, $height),
                'width' => self::number($sticker['width'] ?? null, 1, $width * 2),
                'height' => self::number($sticker['height'] ?? null, 1, $height * 2),
                'rotation' => self::number($sticker['rotation'] ?? null, -180, 180)];
        }
        if (strlen(Input::json($out)) > self::MAX_BYTES) {
            throw new ApiError('canvas_content_too_large', 413);
        }
        return $out;
    }

    public static function assets(array $content): array
    {
        return array_values(array_unique(array_column($content['stickers'], 'attachmentId')));
    }

    /** Keep the wire projection independent of the original attachment identifier. */
    public static function shared(array $content, array $media): array
    {
        $content['stickers'] = array_values(array_filter($content['stickers'], static fn ($item) => isset($media[$item['attachmentId']])));
        foreach ($content['stickers'] as &$item) {
            $item['attachmentId'] = $media[$item['attachmentId']];
        }
        return $content;
    }

    public static function checkpointDigest(array $content): string
    {
        $strokes = array_map(static fn ($s) => [$s['id'], $s['tool'], $s['color'], (int) round($s['size'] * 10), $s['pointerType'],
            array_map(static fn ($p) => [(int) round($p[0] * 10), (int) round($p[1] * 10), (int) round($p[2] * 1000)], $s['points'])], $content['strokes']);
        $stickers = array_map(static fn ($s) => [$s['id'], $s['attachmentId'], ...array_map(
            static fn ($key) => (int) round($s[$key] * 10), ['x', 'y', 'width', 'height', 'rotation'])], $content['stickers']);
        return hash('sha256', Input::json([$strokes, $stickers]));
    }
}
