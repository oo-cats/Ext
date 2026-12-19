<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Attachments\SiteFonts;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

final class TypographySettings extends Api
{
    public const KEY = 'local-ext.typography';
    private const GENERIC = ['system-ui', 'ui-monospace', 'ui-serif', 'ui-sans-serif', 'sans-serif', 'serif', 'monospace', 'cursive', 'fantasy'];
    private const DEFAULTS = [
        'fonts' => [
            ['key' => 'sans', 'label' => '无衬线', 'stack' => 'system-ui, Noto Sans CJK SC, PingFang SC, Microsoft YaHei, sans-serif', 'enabled' => true],
            ['key' => 'serif', 'label' => '衬线', 'stack' => 'Noto Serif CJK SC, Songti SC, SimSun, Georgia, serif', 'enabled' => true],
            ['key' => 'mono', 'label' => '等宽', 'stack' => 'ui-monospace, Cascadia Code, SFMono-Regular, Consolas, monospace', 'enabled' => true],
        ],
        'presets' => [12, 14, 16, 18, 20, 24, 32, 36],
    ];

    public function __construct(
        private readonly SettingsRepositoryInterface $settings,
        private readonly SiteFonts $files,
        private readonly ConnectionInterface $db,
    ) {}

    public static function normalize(array $input): array
    {
        Input::fields($input, ['fonts', 'presets'], ['fonts', 'presets']);
        $fonts = [];
        foreach (Input::list($input['fonts'], 'fonts', 32) as $i => $row) {
            $row = Input::object($row, "fonts/$i");
            $keys = ['key','label','stack','enabled'];
            Input::fields($row, [...$keys, 'file'], $keys);
            $key = Input::text($row['key'], 'key', 32);
            if (!preg_match('/^[a-z][a-z0-9_-]*$/D', $key) || isset($fonts[$key])) Input::bad('key', 'font_key_invalid');
            $label = trim(Input::text($row['label'], 'label', 40));
            $names = array_map('trim', explode(',', Input::text($row['stack'], 'stack', 240)));
            foreach ($names as $name) {
                if (!preg_match('/^[\p{L}\p{N}\p{M}_ -]{1,64}$/uD', $name)) Input::bad('stack', 'font_stack_invalid');
            }
            $stack = implode(', ', array_unique($names));
            if (mb_strlen($stack) > 240) Input::bad('stack', 'font_stack_invalid');
            $enabled = Input::flag($row['enabled'], 'enabled');
            $fonts[$key] = compact('key', 'label', 'stack', 'enabled');
            if (isset($row['file'])) {
                if (!SiteFonts::validName($row['file'])) {
                    Input::bad('file', 'font_file_invalid');
                }
                $fonts[$key]['file'] = $row['file'];
            }
        }
        $presets = Input::list($input['presets'], 'presets', Typography::MAX_SIZE - Typography::MIN_SIZE + 1);
        foreach ($presets as $size) Input::integer($size, 'presets', Typography::MIN_SIZE, Typography::MAX_SIZE);
        sort($presets);

        return ['fonts' => array_values($fonts), 'presets' => array_values(array_unique($presets))];
    }

    private function catalogue(bool $lock = false): array
    {
        $raw = $lock
            ? $this->db->table('settings')->where('key', self::KEY)->lockForUpdate()->value('value')
            : $this->settings->get(self::KEY);
        if (!is_string($raw) || $raw === '') return self::DEFAULTS;
        static $last, $data;
        if ($last !== $raw) {
            try {
                $data = self::normalize(Input::object(json_decode($raw, true), 'typography'));
            } catch (ApiError $e) {
                $data = self::DEFAULTS;
            }
            $last = $raw;
        }
        return $data;
    }

    public function options(): array
    {
        static $last, $options;
        $catalogue = $this->catalogue();
        if ($last === $catalogue) return $options;
        $last = $catalogue;
        $fonts = $stacks = $web = [];
        foreach ($catalogue['fonts'] as $row) {
            $key = $row['key'];
            if ($row['enabled']) $fonts[$key] = $row['label'];
            // Disabled entries remain usable in existing drafts and posts.
            $stacks[$key] = implode(', ', array_map(static fn (string $name) =>
                in_array($name, self::GENERIC, true) ? $name : '"'.$name.'"', explode(', ', $row['stack'])));
            if (isset($row['file'])) {
                $web[$key] = $this->files->url($row['file']);
                $stacks[$key] = '"ExtWeb-'.$key.'", '.$stacks[$key];
            }
        }
        return $options = ['fonts' => $fonts, 'stacks' => $stacks, 'web' => $web,
            'labels' => array_column($catalogue['fonts'], 'label', 'key'),
            'size' => ['min' => Typography::MIN_SIZE, 'max' => Typography::MAX_SIZE, 'presets' => $catalogue['presets']]];
    }

    protected function requestBody(ServerRequestInterface $request): array
    {
        $body = parent::requestBody($request);
        if (!isset($body['catalogue'])) return $body;

        $json = $body['catalogue'];
        if (!is_string($json)) Input::bad('catalogue');
        $body = Input::object(json_decode($json, true), 'catalogue');
        $uploads = $request->getUploadedFiles()['fonts'] ?? [];
        if (!is_array($uploads)) Input::bad('fonts');
        foreach ($uploads as $i => $file) {
            if (!is_array($body['fonts'][$i] ?? null) || !$file instanceof UploadedFileInterface) Input::bad('fonts');
            $body['fonts'][$i]['file'] = $file;
        }
        return $body;
    }

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        $actor->assertAdmin();
        Input::fields($query, []);
        $current = $this->catalogue();
        $revision = hash('sha256', Input::json($current));
        if ($method === 'PUT') {
            Input::fields($body, ['fonts', 'presets', 'revision'], ['fonts', 'presets', 'revision']);
            if ($body['revision'] !== $revision) throw new ApiError('font_catalogue_changed', 409);
            unset($body['revision']);
            $pending = [];
            foreach (Input::list($body['fonts'], 'fonts', 32) as $i => $row) {
                $file = $row['file'] ?? null;
                if (!$file instanceof UploadedFileInterface) continue;
                $filename = $this->files->filename($file);
                $body['fonts'][$i]['file'] = $filename;
                $pending[$filename] = $file;
            }
            $next = self::normalize($body);
            $previous = array_column($current['fonts'], null, 'key');
            foreach ($next['fonts'] as $font) {
                $key = $font['key'];
                $file = $font['file'] ?? null;
                if ($file !== null && $file !== ($previous[$key]['file'] ?? null) && !isset($pending[$file])) {
                    Input::bad('file', 'font_file_invalid');
                }
                unset($previous[$key]);
            }
            if ($previous) Input::bad('fonts', 'font_key_in_use');
            $this->db->transaction(function () use ($current, $next, $pending): void {
                if ($this->catalogue(true) !== $current) throw new ApiError('font_catalogue_changed', 409);
                foreach ($pending as $filename => $upload) $this->files->publish($filename, $upload);
                $this->settings->set(self::KEY, Input::json($next));
            }, 3);
            $current = $next;
            $revision = hash('sha256', Input::json($current));
        }
        return $this->response($current + ['revision' => $revision], meta: [
            'web' => $this->options()['web'],
            'formats' => array_keys(SiteFonts::FORMATS),
            'maxUpload' => ini_parse_quantity(ini_get('upload_max_filesize')),
        ]);
    }
}
