<?php

declare(strict_types=1);

namespace Local\Ext\Style;

use Local\Ext\Common\Input;

final class StyleSheet
{
    public const DEVICES = [
        'base' => ['name' => '桌面', 'width' => '', 'maxWidth' => null],
        'tablet' => ['name' => '平板', 'width' => '768px', 'maxWidth' => '900px'],
        'phone' => ['name' => '手机', 'width' => '390px', 'maxWidth' => '600px'],
    ];
    public const MODES = ['all', 'light', 'dark'];
    public const STATES = ['', 'hover', 'focus-within'];
    public const SECTORS = [
        '尺寸和间距' => ['width', 'min-width', 'max-width', 'height', 'min-height', 'max-height',
            'padding', 'margin', 'gap', 'box-sizing', 'aspect-ratio'],
        '文字' => ['color', 'font-family', 'font-size', 'font-weight', 'font-style', 'line-height',
            'letter-spacing', 'text-align', 'text-decoration', 'text-transform', 'text-shadow'],
        '背景与边框' => ['background-color', 'background-image', 'background-size', 'background-position',
            'background-repeat', 'border', 'border-radius', 'box-shadow', 'opacity'],
        '布局' => ['display', 'flex-direction', 'flex-wrap', 'justify-content', 'align-items',
            'align-content', 'order', 'grid-template-columns', 'grid-auto-flow', 'object-fit', 'object-position'],
        '变换' => ['transform', 'transform-origin', 'transition'],
    ];
    private const EXTRA_PROPERTIES = [
        'padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'padding-block', 'padding-inline',
        'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'margin-block', 'margin-inline',
        'border-width', 'border-style', 'border-color', 'border-top', 'border-right', 'border-bottom', 'border-left',
        'border-top-left-radius', 'border-top-right-radius', 'border-bottom-left-radius', 'border-bottom-right-radius',
        'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width',
        'border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color',
        'border-top-style', 'border-right-style', 'border-bottom-style', 'border-left-style',
        'align-self', 'justify-self', 'column-gap', 'row-gap', 'flex', 'flex-basis', 'flex-grow', 'flex-shrink',
        'grid-column', 'grid-row', 'grid-template-rows', 'grid-auto-columns', 'grid-auto-rows',
        'white-space', 'overflow-wrap', 'text-overflow', 'text-underline-offset', 'filter',
        'transition-property', 'transition-duration', 'transition-timing-function', 'transition-delay',
    ];
    private const FUNCTIONS = [
        'rgb', 'rgba', 'hsl', 'hsla', 'hwb', 'lab', 'lch', 'oklab', 'oklch', 'color', 'color-mix', 'light-dark',
        'calc', 'min', 'max', 'clamp', 'repeat', 'minmax', 'fit-content', 'linear-gradient', 'radial-gradient',
        'conic-gradient', 'repeating-linear-gradient', 'repeating-radial-gradient', 'repeating-conic-gradient',
        'translate', 'translatex', 'translatey', 'translate3d', 'rotate', 'rotatex', 'rotatey', 'rotatez', 'scale',
        'scalex', 'scaley', 'scale3d', 'skew', 'skewx', 'skewy', 'matrix', 'matrix3d', 'cubic-bezier', 'steps',
        'blur', 'brightness', 'contrast', 'drop-shadow', 'grayscale', 'hue-rotate', 'invert', 'saturate', 'sepia', 'var',
    ];

    public static function normalize(mixed $input, array $parts, ?array $limits = null, ?callable $acceptsValue = null,
        array $colors = []): array
    {
        $properties = array_fill_keys(array_merge(self::EXTRA_PROPERTIES, ...array_values(self::SECTORS)), true);
        $rules = [];
        $size = 0;
        foreach (Input::list($input, 'rules', 144) as $index => $value) {
            $path = 'rules/'.$index;
            $rule = Input::object($value, $path);
            $keys = ['part', 'device', 'mode', 'state', 'style'];
            Input::fields($rule, $keys, $keys);
            $part = Input::option($rule['part'], $path.'/part', array_keys($parts));
            $device = Input::option($rule['device'], $path.'/device', array_keys(self::DEVICES));
            $mode = Input::option($rule['mode'], $path.'/mode', self::MODES);
            $state = Input::option($rule['state'], $path.'/state', self::STATES);
            $key = "$part:$device:$mode:$state";
            if (isset($rules[$key])) {
                Input::bad($path, 'style_rule_duplicate');
            }
            $style = Input::object($rule['style'], $path.'/style');
            foreach ($style as $property => $raw) {
                $field = $path.'/style/'.$property;
                if (!isset($properties[$property]) || ($limits !== null && !in_array($property, $limits[$part], true))) {
                    Input::bad($field, 'style_property_invalid');
                }
                $text = trim(Input::text($raw, $field, 400));
                if ($binding = ShowcaseColors::binding($text)) {
                    [$effect, $id] = $binding;
                    $spec = ShowcaseColors::EFFECTS[$effect];
                    if (!isset($colors[$id]) || $spec['property'] !== $property || !in_array($part, $spec['parts'], true)) {
                        Input::bad($field, 'style_color_binding_invalid');
                    }
                } else {
                    self::assertValue($text, $field, $property);
                }
                if ($acceptsValue !== null && !$acceptsValue($property, $text)) {
                    Input::bad($field, 'style_declaration_invalid');
                }
                $size += strlen($property) + strlen($text) + 2;
                $style[$property] = $text;
            }
            if ($size > 24000) {
                Input::bad('rules', 'style_sheet_too_large');
            }
            $rules[$key] = compact('part', 'device', 'mode', 'state', 'style');
        }
        // The cascade uses the same order in the editor and on a published page.
        $result = array_values(array_filter($rules, static fn ($rule) => $rule['style'] !== []));
        $deviceOrder = array_flip(array_keys(self::DEVICES));
        $modeOrder = array_flip(self::MODES);
        usort($result, static fn ($a, $b) => [$deviceOrder[$a['device']], $modeOrder[$a['mode']]]
            <=> [$deviceOrder[$b['device']], $modeOrder[$b['mode']]]);

        return $result;
    }

    private static function assertValue(string $value, string $field, string $property): void
    {
        // Quoted names in font stacks are identifiers. Other properties only accept
        // tokens and known value functions. Asset URLs are resolved separately.
        $tokens = $property === 'font-family'
            ? preg_replace('/(["\'])[\p{L}\p{N} _-]+\1/u', 'font', $value)
            : $value;
        if ($tokens === null || !preg_match('/^[\p{L}\p{N} #.,%()+*\/-]+$/uD', $tokens)
            || str_contains($tokens, '/*') || str_contains($tokens, '*/')) {
            Input::bad($field, 'style_declaration_invalid');
        }
        $tokens = preg_replace('/var\(\s*--(?:ext-palette-(?:surface|header|heading|text|muted|link|border)'
            .'|(?:primary|text|heading|muted)-color|body-bg)\s*\)/i', 'color', $tokens);
        if (preg_match('/var\s*\(/i', $tokens)) {
            Input::bad($field, 'style_declaration_invalid');
        }
        preg_match_all('/([\p{L}\p{N}_-]+)\s*\(/u', strtolower($tokens), $functions);
        if (array_diff($functions[1], self::FUNCTIONS) !== []) {
            Input::bad($field, 'style_declaration_invalid');
        }
        $depth = 0;
        foreach (str_split($tokens) as $letter) {
            if ($letter === '(') {
                ++$depth;
            } elseif ($letter === ')' && --$depth < 0) {
                Input::bad($field, 'style_declaration_invalid');
            }
        }
        if ($depth !== 0) {
            Input::bad($field, 'style_declaration_invalid');
        }
    }

    public static function compile(array $rules, string $host): string
    {
        return self::compileRules($rules, static function (array $rule) use ($host): string {
            $selector = '.ExtProfile '.$host;
            if ($rule['mode'] !== 'all') {
                $mode = $rule['mode'];
                $theme = $mode === 'dark' ? 'html[data-theme^="dark"]' : 'html:not([data-theme^="dark"])';
                $selector = '.ExtProfile :where('.$theme.' .ExtProfile-board:not([data-style-theme]),'
                    .'.ExtProfile-board[data-style-theme="'.$mode.'"]) '.$host;
            }
            if ($rule['part'] !== 'frame') {
                $selector .= ' [data-style-part="'.$rule['part'].'"]';
            }
            return $selector;
        });
    }

    public static function compileRules(array $rules, callable $selectorFor): string
    {
        $sheet = [];
        foreach ($rules as $rule) {
            $selector = $selectorFor($rule);
            if ($rule['state'] !== '') {
                $selector .= ':'.$rule['state'];
            }
            $declarations = [];
            $style = $rule['style'];
            ksort($style, SORT_STRING);
            foreach ($style as $name => $value) {
                $declarations[] = $name.':'.$value;
            }
            $css = $selector.'{'.implode(';', $declarations).'}';
            $max = self::DEVICES[$rule['device']]['maxWidth'];
            $sheet[] = $max === null ? $css : '@media (max-width:'.$max.'){'.$css.'}';
        }

        return implode("\n", $sheet);
    }
}
