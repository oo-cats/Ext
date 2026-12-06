<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

use Illuminate\Contracts\Filesystem\Factory;
use Local\Ext\Attachments\Attachments;
use Local\Ext\Attachments\Kind;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Symfony\Component\Process\Process;

final readonly class Artwork
{
    public const HIT_TILE = 32;
    public const HIT_ALPHA_LIMIT = 125;

    public function __construct(private Board $boards, private Attachments $attachments, private Factory $files) {}

    public function file(string $key): ?string
    {
        $disk = $this->files->disk('ext-files');
        return $disk->fileExists($key) ? $disk->path($key) : null;
    }

    private function store(string $key, string $bytes): string
    {
        $disk = $this->files->disk('ext-files');
        $temp = $key.'.'.Board::token().'.partial';
        try {
            if (!$disk->put($temp, $bytes) || !$disk->move($temp, $key)) {
                throw new \RuntimeException('Canvas cache write failed.');
            }
        } finally {
            if ($disk->fileExists($temp)) {
                $disk->delete($temp);
            }
        }
        return $disk->path($key);
    }

    public function derivative(string $scope, string $subject, string $attachment): string
    {
        [$metadata, $stream] = $this->attachments->openReference(Kind::Image, $scope, $subject, $attachment);
        $key = 'canvas/cache/media-v1/'.$metadata->sha256.'.png';
        try {
            if ($path = $this->file($key)) {
                return $path;
            }
            $bytes = stream_get_contents($stream, Kind::Image->limit() + 1);
        } finally {
            fclose($stream);
        }
        $info = is_string($bytes) ? @getimagesizefromstring($bytes) : false;
        if (!$info || $info[0] * $info[1] > 8000000) {
            throw new ApiError('canvas_image_too_large', 422);
        }
        $source = @imagecreatefromstring($bytes);
        if (!$source) {
            throw new ApiError('invalid_canvas_image', 422);
        }
        $scale = min(1, 1600 / max($info[0], $info[1]));
        $image = $this->surface(max(1, (int) round($info[0] * $scale)), max(1, (int) round($info[1] * $scale)));
        imagealphablending($image, false);
        imagecopyresampled($image, $source, 0, 0, 0, 0, imagesx($image), imagesy($image), $info[0], $info[1]);
        return $this->store($key, $this->png($image));
    }

    private function surface(int $width, int $height, ?string $color = null): \GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, $color === null ? imagecolorallocatealpha($image, 0, 0, 0, 127) : hexdec(substr($color, 1)));
        imagealphablending($image, true);
        return $image;
    }

    private function png(\GdImage $image): string
    {
        ob_start();
        try {
            if (!imagepng($image)) {
                throw new \RuntimeException('Canvas PNG encoding failed.');
            }
            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    public function original(array $entry): array
    {
        $digest = $this->boards->table('layer_revisions')->where('layer_id', $entry['layerId'])
            ->where('revision', $entry['layerRevision'])->value('digest');
        return [$digest, $this->boards->readContent($digest)];
    }

    public function layer(array $entry, array $settings): string
    {
        $digest = $this->boards->table('layer_revisions')->where('layer_id', $entry['layerId'])
            ->where('revision', $entry['layerRevision'])->value('digest');
        $key = 'canvas/cache/layer-v1/'.$settings['width'].'x'.$settings['height'].'/'.$digest.'.png';
        if ($path = $this->file($key)) {
            return $path;
        }
        $png = $this->renderContent($this->boards->readContent($digest), $settings, 'canvas.layer_revision',
            $entry['layerId'].':'.$entry['layerRevision']);
        return $this->store($key, $png);
    }

    public function draftThumbnail(object $draft, array $settings): string
    {
        $key = 'canvas/cache/draft-thumb-v1/'.$settings['width'].'x'.$settings['height'].'/'.$draft->id.'/'.$draft->digest.'.png';
        if ($path = $this->file($key)) {
            return $path;
        }
        $png = $this->renderContent($this->boards->readContent($draft->digest), $settings, 'canvas.draft', $draft->id, 192);
        return $this->store($key, $png);
    }

    private function renderContent(array $content, array $settings, string $scope, string $subject, ?int $thumbnailWidth = null): string
    {
        foreach ($content['stickers'] as &$sticker) {
            $sticker['path'] = $this->derivative($scope, $subject, $sticker['attachmentId']);
        }
        unset($sticker);
        $render = new Process([getenv('EXT_CANVAS_NODE') ?: 'node', dirname(__DIR__).'/runtime/renderer.cjs']);
        $render->setTimeout(30);
        $render->setInput(Input::json(['width' => $settings['width'], 'height' => $settings['height'], 'content' => $content,
            'thumbnailWidth' => $thumbnailWidth]));
        $render->run();
        $png = $render->getOutput();
        $info = @getimagesizefromstring($png);
        $width = $thumbnailWidth === null ? $settings['width'] : min($settings['width'], $thumbnailWidth);
        $height = max(1, (int) round($settings['height'] * $width / $settings['width']));
        if (!$render->isSuccessful() || !$info || $info[2] !== IMAGETYPE_PNG || $info[0] !== $width || $info[1] !== $height) {
            throw new \RuntimeException('Canvas renderer did not produce the required PNG.');
        }
        return $png;
    }

    public function thumbnail(array $entry, array $settings): string
    {
        $layer = $this->layer($entry, $settings);
        $key = 'canvas/cache/thumb-v1/'.$settings['width'].'x'.$settings['height'].'/'.basename($layer);
        if ($path = $this->file($key)) {
            return $path;
        }
        $image = imagecreatefrompng($layer);
        $width = min(256, $settings['width']);
        $height = max(1, (int) round($width * $settings['height'] / $settings['width']));
        $out = $this->surface($width, $height);
        imagealphablending($out, false);
        imagecopyresampled($out, $image, 0, 0, 0, 0, $width, $height, $settings['width'], $settings['height']);
        return $this->store($key, $this->png($out));
    }

    private function stack(\GdImage $out, string $path): void
    {
        $layer = imagecreatefrompng($path);
        if (!$layer) {
            throw new \RuntimeException('Canvas cached PNG is unavailable.');
        }
        imagecopy($out, $layer, 0, 0, 0, 0, imagesx($out), imagesy($out));
    }

    private function group(array $entries, array $settings, ?callable $renew = null): string
    {
        $paths = [];
        foreach ($entries as $entry) {
            $paths[] = $this->layer($entry, $settings);
            $renew?->__invoke();
        }
        $key = 'canvas/cache/block-v1/'.hash('sha256', Input::json([$settings['width'], $settings['height'], array_map('basename', $paths)])).'.png';
        if ($existing = $this->file($key)) {
            return $existing;
        }
        $out = $this->surface($settings['width'], $settings['height']);
        foreach ($paths as $path) {
            $this->stack($out, $path);
        }
        return $this->store($key, $this->png($out));
    }

    public function render(object $revision, ?callable $renew = null): void
    {
        $settings = Input::decode($revision->settings);
        $items = Input::decode($revision->manifest);
        $width = $settings['width'];
        $height = $settings['height'];
        $background = $this->surface($width, $height, $settings['background']['color']);
        if ($asset = $settings['background']['attachmentId']) {
            $image = imagecreatefrompng($this->derivative('canvas.board_revision', $revision->board_id.':'.$revision->revision, $asset));
            $scaleX = $width / imagesx($image);
            $scaleY = $height / imagesy($image);
            $scale = $settings['background']['layout'] === 'cover' ? max($scaleX, $scaleY) : min($scaleX, $scaleY);
            $w = (int) ceil(imagesx($image) * $scale);
            $h = (int) ceil(imagesy($image) * $scale);
            imagecopyresampled($background, $image, (int) floor(($width - $w) / 2), (int) floor(($height - $h) / 2), 0, 0,
                $w, $h, imagesx($image), imagesy($image));
        }
        $this->store(self::key($revision, 'background'), $this->png($background));
        foreach (array_chunk($items, 20) as $group) {
            $renew?->__invoke();
            $this->stack($background, $this->group($group, $settings, $renew));
        }
        $this->buildHitIndex($revision, $items, $settings);
        $this->store(self::key($revision, 'full'), $this->png($background));
        foreach (['desktop' => 1600, 'mobile' => 760] as $name => $limit) {
            $target = min($limit, $width);
            $heightOut = max(1, (int) round($target * $height / $width));
            $out = $this->surface($target, $heightOut);
            imagecopyresampled($out, $background, 0, 0, 0, 0, $target, $heightOut, $width, $height);
            $this->store(self::key($revision, $name), $this->png($out));
        }
    }

    public function complete(object $revision): bool
    {
        foreach (['background', 'full', 'desktop', 'mobile'] as $variant) {
            if ($this->file(self::key($revision, $variant)) === null) {
                return false;
            }
        }
        return $this->file(self::hitKey($revision)) !== null;
    }

    public static function key(object $revision, string $variant): string
    {
        return 'canvas/cache/version-v1/'.$revision->board_id.'/'.$revision->revision.'/'.$variant.'.png';
    }

    public function segment(object $revision, array $items, array $manifest): string
    {
        $settings = Input::decode($revision->settings);
        $key = 'canvas/cache/segment-v1/'.hash('sha256', Input::json([$revision->board_id, $revision->revision, $items])).'.png';
        if ($path = $this->file($key)) {
            return $path;
        }
        $out = $this->surface($settings['width'], $settings['height']);
        $positions = array_flip(array_column($manifest, 'layerId'));
        $blocks = [];
        foreach ($items as $entry) {
            $blocks[intdiv($positions[$entry['layerId']], 20)][] = $entry;
        }
        foreach ($blocks as $group) {
            $this->stack($out, $this->group($group, $settings));
        }
        return $this->store($key, $this->png($out));
    }

    public function hitIndex(object $revision): array
    {
        $file = $this->file(self::hitKey($revision));
        if ($file === null) {
            throw new ApiError('renderer_pending');
        }
        return Input::decode(file_get_contents($file));
    }

    public function hoverMask(object $revision, array $items, array $settings): string
    {
        $key = self::key($revision, 'hover');
        if ($path = $this->file($key)) {
            return $path;
        }
        $width = $settings['width'];
        $height = $settings['height'];
        $mask = imagecreate($width, $height);
        $empty = imagecolorallocate($mask, 0, 0, 0);
        imagecolortransparent($mask, $empty);
        $ink = imagecolorallocate($mask, 255, 255, 255);
        $tilesByLayer = $tiles = $remaining = [];
        foreach ($this->hitIndex($revision) as $tile => $layers) {
            [$row, $column] = explode(':', $tile);
            $left = (int) $column * self::HIT_TILE;
            $top = (int) $row * self::HIT_TILE;
            $right = min($width, $left + self::HIT_TILE);
            $bottom = min($height, $top + self::HIT_TILE);
            $tiles[$tile] = [$left, $top, $right, $bottom];
            $remaining[$tile] = ($right - $left) * ($bottom - $top);
            foreach ($layers as $layerId) {
                $tilesByLayer[$layerId][] = $tile;
            }
        }
        foreach (array_reverse($items) as $item) {
            $layer = null;
            foreach ($tilesByLayer[$item['layerId']] ?? [] as $tile) {
                if ($remaining[$tile] === 0) {
                    continue;
                }
                $layer ??= imagecreatefrompng($this->layer($item, $settings));
                if (!$layer) {
                    throw new \RuntimeException('Canvas cached PNG is unavailable.');
                }
                [$left, $top, $right, $bottom] = $tiles[$tile];
                for ($y = $top; $y < $bottom; ++$y) {
                    for ($x = $left; $x < $right; ++$x) {
                        if (((imagecolorat($layer, $x, $y) >> 24) & 127) < self::HIT_ALPHA_LIMIT && imagecolorat($mask, $x, $y) === $empty) {
                            imagesetpixel($mask, $x, $y, $ink);
                            --$remaining[$tile];
                        }
                    }
                }
            }
        }
        return $this->store($key, $this->png($mask));
    }

    private static function hitKey(object $revision): string
    {
        return 'canvas/cache/version-v1/'.$revision->board_id.'/'.$revision->revision.'/hit.json';
    }

    private function buildHitIndex(object $revision, array $items, array $settings): void
    {
        $index = [];
        foreach ($items as $item) {
            $digest = $this->boards->table('layer_revisions')->where('layer_id', $item['layerId'])
                ->where('revision', $item['layerRevision'])->value('digest');
            $cache = 'canvas/cache/tile-v1/'.$settings['width'].'x'.$settings['height'].'/'.$digest.'.json';
            if ($tileFile = $this->file($cache)) {
                $tiles = Input::decode(file_get_contents($tileFile));
            } else {
                $content = $this->boards->readContent($digest);
                $tiles = [];
                foreach ($content['strokes'] as $stroke) {
                    $previous = null;
                    foreach ($stroke['points'] as [$x, $y]) {
                        $this->tiles($tiles, min($x, $previous[0] ?? $x), min($y, $previous[1] ?? $y),
                            max($x, $previous[0] ?? $x), max($y, $previous[1] ?? $y), $stroke['size'] + 2, $settings);
                        $previous = [$x, $y];
                    }
                }
                foreach ($content['stickers'] as $sticker) {
                    $this->tiles($tiles, $sticker['x'], $sticker['y'], $sticker['x'], $sticker['y'],
                        hypot($sticker['width'], $sticker['height']) / 2, $settings);
                }
                $this->store($cache, Input::json($tiles));
            }
            foreach ($tiles as $key => $unused) {
                $index[$key][] = $item['layerId'];
            }
        }
        $this->store(self::hitKey($revision), Input::json($index));
    }

    private function tiles(array &$tiles, float $left, float $top, float $right, float $bottom, float $radius, array $settings): void
    {
        for ($y = (int) floor(max(0, $top - $radius) / self::HIT_TILE); $y <= (int) floor(min($settings['height'] - 1, $bottom + $radius) / self::HIT_TILE); ++$y) {
            for ($x = (int) floor(max(0, $left - $radius) / self::HIT_TILE); $x <= (int) floor(min($settings['width'] - 1, $right + $radius) / self::HIT_TILE); ++$x) {
                $tiles[$y.':'.$x] = true;
            }
        }
    }

    public function prune(int $days): int
    {
        $disk = $this->files->disk('ext-files');
        $before = time() - $days * 86400;
        $protected = [];
        foreach ($this->boards->table('boards')->get() as $board) {
            foreach (array_filter([$board->head_revision, $board->visible_revision]) as $revision) {
                $protected[] = 'canvas/cache/version-v1/'.$board->id.'/'.$revision.'/';
            }
        }
        foreach ($this->boards->table('periods')->whereNotNull('archive_render_token')
            ->where('archive_render_due', '>', $this->boards->databaseNow())->get(['board_id', 'archive_head_revision']) as $period) {
            $protected[] = 'canvas/cache/version-v1/'.$period->board_id.'/'.$period->archive_head_revision.'/';
        }
        foreach ($this->boards->table('periods')->whereNotNull('archive_visible_revision')->where('archive_accessed_at', '>=', Board::now(-$days * 86400))
            ->orderByDesc('archive_accessed_at')->orderByDesc('id')->limit(16)->get(['board_id', 'archive_visible_revision']) as $period) {
            $protected[] = 'canvas/cache/version-v1/'.$period->board_id.'/'.$period->archive_visible_revision.'/';
        }
        $removed = 0;
        foreach ($disk->allFiles('canvas/cache') as $key) {
            if (array_any($protected, fn ($prefix) => str_starts_with($key, $prefix)) || $disk->lastModified($key) >= $before) {
                continue;
            }
            $removed += (int) $disk->delete($key);
        }
        return $removed;
    }
}
