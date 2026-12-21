<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Local\Ext\Attachments\Attachments;
use Local\Ext\Attachments\Kind;
use Local\Ext\Attachments\RasterImage;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Psr\Log\LoggerInterface;

final readonly class PdfWorker
{
    public function __construct(private ExportJobs $jobs, private Attachments $files, private LoggerInterface $logger, private Catalogues $books, private ChapterFiles $chapters) {}

    public function run(object $job): void
    {
        $work = null;
        try {
            $path = $this->jobs->directory().'/'.$job->id.'-'.$job->worker_token;
            $work = $path.'.work';
            $output = $path.'.pdf';
            if (!mkdir($work, 0700)) throw new ApiError('export_storage_unavailable', 503);
            $manifest = $job->chapter_of ? $this->chapters->source($job) : Input::decode($job->manifest);
            if ($job->chapter_of === null) $this->jobs->verifyEdition($job);
            $actor = User::query()->find($job->owner_id);
            if (!$actor || !$actor->can('viewForum')) throw new ApiError('export_access_changed', 403);
            $this->jobs->authorizeManifest($actor, $manifest);
            if ($job->chapter_of === null) $this->books->stage($job, $manifest);
            $paths = $validated = $warnings = [];
            $cover = $job->chapter_of ? null : ($manifest['cover'] ?? null);
            $images = $manifest['assets'];
            if (isset($cover['image'])) $images[$cover['image']['id']] = $cover['image'];
            foreach ($images as $id => $asset) {
                $ext = match ($asset['mime']) {
                    'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif',
                    'image/webp' => 'webp', default => null,
                };
                if ($ext === null) continue;
                [$file, $stream] = $this->files->openReference(Kind::Image, 'document.export', $job->chapter_of ?? $job->id, $id);
                try {
                    if ($file->sha256 !== $asset['sha256']) throw new ApiError('export_asset_changed', 409);
                    $name = $asset['sha256'].'.'.$ext;
                    $target = $work.'/'.$name;
                    if (!is_file($target) && file_put_contents($target, $stream) !== (int) $asset['bytes']) throw new ApiError('export_storage_unavailable', 503);
                    if (!isset($validated[$name])) {
                        if (!hash_equals($asset['sha256'], hash_file('sha256', $target))) throw new ApiError('export_asset_changed', 409);
                        $validated[$name] = RasterImage::readable(file_get_contents($target));
                    }
                    if ($validated[$name]) {
                        $paths[$id] = $name;
                    } else {
                        foreach ($manifest['pages'] as $entryId => $page) {
                            if (in_array($id, $page['assetIds'], true)) {
                                $warnings[] = ['discussionId' => (string) $entryId, 'filename' => $file->filename ?: '图片'];
                            }
                        }
                    }
                } finally { fclose($stream); }
            }
            // Transient web paragraphs and backlink occurrences need no Typst blocks or page lookups.
            $document = new PrintDocument($manifest, $paths, webAnchors: false);
            $edition = $job->chapter_of === null ? $job->id : null;
            $html = $document->html($edition ?? $job->chapter_of);
            $metadata = ['title' => $job->title, 'at' => $manifest['at']];
            if ($edition && ($manifest['introduction'] ?? '') !== '') $metadata['introduction'] = $manifest['introduction'];
            if (isset($manifest['number'])) $metadata['number'] = $manifest['number'];
            $metadata['bylines'] = $document->bylines();
            $metadata['style'] = PdfTemplates::style($manifest['style'] ?? []);
            $metadata['cover'] = self::coverMetadata($cover, $paths);
            if (!empty($manifest['issue']['label'])) {
                $metadata['issue'] = $manifest['issue'];
                $metadata['issue']['label'] .= ' · 第'.$metadata['number'].'版';
            }
            if ($manifest['template']['key'] === 'magazine') {
                $metadata['authors'] = $document->articleAuthors();
            }
            if (file_put_contents($work.'/main.typ', $manifest['template']['source']) === false
                || file_put_contents($work.'/export.json', Input::json($metadata)) === false
                || file_put_contents($work.'/body.html', $html) === false) {
                throw new ApiError('export_storage_unavailable', 503);
            }
            $this->execute(['pandoc', '--sandbox', '--from=html-raw_html', '--to=typst', '--wrap=none', '--output=body.typ', 'body.html'], $work);
            $this->execute(['typst', 'compile', '--root', '.', 'main.typ', 'document.pdf'], $work);
            $size = filesize($work.'/document.pdf');
            if (!$size || $size > 80 * 1024 * 1024) throw new ApiError('export_file_limit', 422);
            $positions = $edition ? $this->positions($work, $html, isset($metadata['introduction'])) : [];
            if (!rename($work.'/document.pdf', $output)) throw new ApiError('export_storage_unavailable', 503);
            if (!$this->jobs->finish($job, null, $warnings, $positions) && is_file($output)) unlink($output);
        } catch (\Throwable $error) {
            $code = $error instanceof ApiError ? $error->reason : 'export_render_failed';
            $this->logger->warning('Wiki PDF export failed', ['job' => $job->id, 'reason' => $code]);
            if (isset($output) && is_file($output)) unlink($output);
            $this->jobs->finish($job, $code);
        } finally {
            if ($work !== null) self::removeWork($work);
        }
    }

    /** Only an authorized, decoded local image can enter the template. */
    private static function coverMetadata(?array $cover, array $paths): array
    {
        $layout = $cover['layout'] ?? 'none';
        if ($layout === 'none' || $layout === 'plain') return compact('layout');
        $asset = $cover['image'] ?? [];
        $path = $paths[$asset['id'] ?? ''] ?? throw new ApiError('cover_unavailable', 409);
        if (empty($asset['width']) || empty($asset['height'])) throw new ApiError('cover_unavailable', 409);
        return ['layout' => $layout, 'path' => $path, 'width' => $asset['width'], 'height' => $asset['height']];
    }

    /** A cover proof runs only the trusted cover prelude. It never stages an edition or runs Pandoc. */
    public function coverProof(array $metadata, array $cover, ?array $file): string
    {
        $work = $this->jobs->directory().'/'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(16)).'.work';
        try {
            if (!mkdir($work, 0700)) throw new ApiError('export_storage_unavailable', 503);
            $paths = [];
            if ($file !== null) {
                [$record, $stream] = $file;
                $extension = match ($record->mime) {
                    'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp',
                    'image/gif' => 'gif', default => throw new ApiError('cover_unavailable', 422),
                };
                $name = 'cover.'.$extension;
                $path = $work.'/'.$name;
                if (file_put_contents($path, $stream) !== (int) $record->bytes
                    || !hash_equals($record->sha256, hash_file('sha256', $path))
                    || !RasterImage::readable(file_get_contents($path))) throw new ApiError('cover_unavailable', 409);
                $paths[$cover['image']['id']] = $name;
            }
            $metadata['cover'] = self::coverMetadata($cover, $paths);
            if (file_put_contents($work.'/main.typ', PdfTemplates::coverSource()) === false
                || file_put_contents($work.'/export.json', Input::json($metadata)) === false) {
                throw new ApiError('export_storage_unavailable', 503);
            }
            $this->execute(['typst', 'compile', '--root', '.', '--format', 'png', '--ppi', '96', '--pages', '1',
                'main.typ', 'preview.png'], $work, timeout: 12);
            if (!is_file($work.'/preview.png') || filesize($work.'/preview.png') > 5 * 1024 * 1024) {
                throw new ApiError('export_render_failed', 422);
            }
            return base64_encode(file_get_contents($work.'/preview.png'));
        } finally {
            self::removeWork($work);
        }
    }

    public static function removeWork(string $work): void
    {
        if (!is_dir($work) || is_link($work)) return;
        foreach (new \FilesystemIterator($work) as $file) {
            if ($file->isFile() || $file->isLink()) unlink($file->getPathname());
        }
        rmdir($work);
    }

    /** Query the same frozen, paginated Typst document once per edition, never on a reader request. */
    private function positions(string $dir, string $html, bool $introduction): array
    {
        preg_match_all('/\bid="(doc-[1-9][0-9]*(?:-[a-zA-Z0-9_-]+)?)"/', $html, $matches);
        if ($introduction) $matches[1][] = 'intro';
        if (!$matches[1]) return [];
        if (file_put_contents($dir.'/targets.json', Input::json($matches[1])) === false) throw new ApiError('export_storage_unavailable', 503);
        $expr = <<<'TYP'
        {
            let pages = (:)
            for key in json("targets.json") {
                let items = query(label(key))
                if items.len() == 1 { pages.insert(key, items.first().location().page()) }
            }
            pages
        }
        TYP;
        $this->execute(['typst', 'eval', '--root', '.', '--in', 'main.typ', $expr], $dir, $dir.'/pages.json');
        $pages = Input::decode(file_get_contents($dir.'/pages.json'));
        $byEntry = [];
        foreach ($matches[1] as $key) {
            $page = $pages[$key] ?? null;
            if (!is_int($page) || $page <= 0) continue;
            if ($key === 'intro') $byEntry['intro'] = $page;
            else $byEntry[(int) substr($key, 4)][$key] = $page;
        }
        return $byEntry;
    }

    private function execute(array $args, string $dir, string $output = '/dev/null', int $timeout = 180): void
    {
        if (!function_exists('proc_open')) throw new ApiError('export_renderer_unavailable', 503);
        $binary = null;
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $path) {
            if ($path !== '' && is_file($path.'/'.$args[0]) && is_executable($path.'/'.$args[0])) {
                $binary = $path.'/'.$args[0];
                break;
            }
        }
        if ($binary === null) throw new ApiError('export_renderer_unavailable', 503);
        $args[0] = $binary;
        $process = proc_open($args, [0 => ['file','/dev/null','r'], 1 => ['file',$output,'w'],
            2 => ['file','/dev/null','w']], $pipes, $dir);
        if (!is_resource($process)) throw new ApiError('export_renderer_unavailable', 503);
        $deadline = hrtime(true) + $timeout * 1_000_000_000;
        try {
            do {
                $state = proc_get_status($process);
                if (!$state['running']) {
                    if ($state['exitcode'] !== 0) throw new ApiError('export_render_failed', 422);
                    return;
                }
                usleep(100000);
            } while (hrtime(true) < $deadline);
            proc_terminate($process, 9);
            throw new ApiError('export_renderer_timeout', 503);
        } finally { proc_close($process); }
    }
}
