<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\Registry;

final class PdfTemplates extends Registry
{
    private const DIRECTORY = __DIR__.'/../../resources/pdf/';
    private const MAX_BYTES = 131072;
    private const BODY_FIELDS = ['font', 'size', 'heading', 'leading', 'margin', 'depth', 'header', 'pages'];

    public function __construct()
    {
        $this->register('v1', '标准', self::DIRECTORY.'v1.typ', '每段下方显示作者和出处。', self::BODY_FIELDS, 2);
        $this->register('byline', '页边署名', self::DIRECTORY.'byline.typ', '右侧列出署名，长署名和出处收在文末。', self::BODY_FIELDS, 2);
        $this->register('magazine', '杂志版', self::DIRECTORY.'magazine.typ', '每栏另起一页，篇首汇总作者，段落下方只显示出处。', self::BODY_FIELDS, 2);
    }

    /** Body templates can opt into the shared controls, all templates use the same independent cover. */
    public function register(string $key, string $label, string $filename, string $description = '', array $fields = [], int $version = 1): void
    {
        if (array_diff($fields, self::BODY_FIELDS)) throw new \LogicException('Unknown PDF setting');
        $this->add('templates', ['typeKey' => $key, 'typeVersion' => $version, 'label' => $label,
            'file' => $filename, 'fields' => array_values(array_unique($fields)), 'description' => $description]);
    }

    public function catalogue(): array
    {
        return array_map(static fn ($d) => ['key' => $d['typeKey'], 'version' => $d['typeVersion'],
            'label' => $d['label'], 'fields' => $d['fields'], 'description' => $d['description']], $this->definitions('templates', true));
    }

    public static function style(mixed $input): array
    {
        $settings = Input::object($input ?? [], 'style');
        $result = [];
        foreach (['accent' => '#145e5b', 'paper' => '#faf4e8', 'titleColor' => '#184750'] as $field => $default) {
            $color = Input::text($settings[$field] ?? $default, $field, 7);
            if (!preg_match('/^#[0-9a-fA-F]{6}$/D', $color)) Input::bad($field);
            $result[$field] = strtolower($color);
        }
        foreach (['subtitle' => 100, 'credit' => 120, 'alt' => 200] as $field => $max) {
            $result[$field] = trim(preg_replace('/\s+/u', ' ', Input::text($settings[$field] ?? '', $field, $max, true)));
        }
        foreach (['focusX' => [.5, 0, 1], 'focusY' => [.5, 0, 1], 'zoom' => [1, 1, 4], 'shade' => [0, 0, 100],
            'titleSize' => [40, 16, 72], 'size' => [10.5, 8, 18], 'heading' => [20, 12, 42],
            'leading' => [.7, .2, 2], 'margin' => [21, 12, 33]] as $field => [$default, $min, $max]) {
            $number = $settings[$field] ?? $default;
            if ((!is_float($number) && !is_int($number)) || !is_finite($number) || $number < $min || $number > $max) Input::bad($field);
            $result[$field] = round($number, 3);
        }
        $result['align'] = Input::option($settings['align'] ?? 'left', 'align', ['left', 'center', 'right']);
        $result['font'] = Input::option($settings['font'] ?? 'serif', 'font', ['serif', 'sans']);
        $result['depth'] = Input::integer($settings['depth'] ?? 6, 'depth', 1, 6);
        $result['header'] = Input::flag($settings['header'] ?? true, 'header');
        $result['pages'] = Input::flag($settings['pages'] ?? true, 'pages');
        Input::fields($settings, array_keys($result));
        return $result;
    }

    private static function read(string $file): string
    {
        $source = @file_get_contents($file, false, null, 0, self::MAX_BYTES + 1);
        if (!$source || strlen($source) > self::MAX_BYTES) throw new ApiError('export_template_unavailable', 422);
        return $source;
    }

    /** The exact cover and body programs travel with each job. No live imports on retry. */
    public function freeze(mixed $key): array
    {
        $key = Input::typeKey($key, 'template');
        $definition = $this->find('templates', $key)['definition'] ?? throw new ApiError('export_template_unavailable', 422);
        $body = self::read($definition['file']);
        if (str_starts_with($body, "// @ext-layout\n")) {
            $body = self::read(self::DIRECTORY.'layout.typ')."\n".$body;
        }
        $source = self::read(self::DIRECTORY.'cover.typ')."\n".$body;
        if (strlen($source) > self::MAX_BYTES) throw new ApiError('export_template_unavailable', 422);
        return ['key' => $key, 'version' => $definition['typeVersion'], 'source' => $source];
    }

    public static function coverSource(): string
    {
        return self::read(self::DIRECTORY.'cover.typ');
    }
}
