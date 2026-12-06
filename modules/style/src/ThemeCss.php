<?php

declare(strict_types=1);

namespace Local\Ext\Style;

use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

/**
 * Validate the structure and resource boundary of a component stylesheet.
 * Leave CSS property grammar, selector matching, and the cascade to the browser.
 */
final class ThemeCss
{
    public const MAX_BYTES = 48 * 1024;

    private const MAX_DEPTH = 64;
    private const ASSET_PREFIX = '--theme-asset-';
    private const ANIMATION_PREFIX = '--theme-animation-';
    private const GROUPS = ['(' => ')', '[' => ']', '{' => '}'];
    private const CONDITIONAL = ['media', 'supports', 'container', 'starting-style'];
    private const IMAGE_FUNCTIONS = ['url', 'src', 'image', 'image-set', '-webkit-image-set', 'element', '-moz-element', 'paint'];
    private const GLOBAL_PROPERTIES = ['view-transition-name', 'view-transition-class', 'behavior', '-moz-binding'];
    private const ANIMATION_KEYWORDS = [
        'none', 'auto', 'initial', 'inherit', 'unset', 'revert', 'revert-layer', 'default',
        'ease', 'ease-in', 'ease-out', 'ease-in-out', 'linear', 'step-start', 'step-end',
        'infinite', 'normal', 'reverse', 'alternate', 'alternate-reverse', 'forwards', 'backwards',
        'both', 'running', 'paused', 'replace', 'add', 'accumulate',
    ];

    private const TOKEN = <<<'REGEX'
        ~\G(?:
            (?<space>[ \t\r\n\f]+)
            | (?<string>"(?:\\(?:\r\n|.)|[^"\\\r\n\f])*"|'(?:\\(?:\r\n|.)|[^'\\\r\n\f])*')
            | (?<word>(?:[\w\x80-\xff-]|\\(?:[0-9a-fA-F]{1,6}(?:\r\n|[ \t\r\n\f])?|[^\r\n\f]))+)
            | (?<symbol>[^\x00-\x1f\x7f"'\\])
        )~sx
        REGEX;

    /** @var array{string, int, string}|null */
    private ?array $lookahead = null;
    private int $offset = 0;
    private array $edits = [];
    private array $animationNames = [];
    private array $animationReferences = [];
    private array $animationVariables = [];

    private function __construct(private readonly string $source, private readonly string $root,
        private readonly string $animationScope, private readonly array $images) {}

    /** @param array<string, string> $imageUrls Attachment aliases and server-generated URLs. */
    public static function compile(string $source, string $version, array $imageUrls = [], string $defaults = '',
        ?string $variant = null, bool $generalOnly = false): string
    {
        if (!preg_match('/^(?:preview|[1-9][0-9]{0,18})$/D', $version)) {
            throw new \InvalidArgumentException('Invalid theme scope version.');
        }
        $root = '[data-ext-style-root="'.$version.'"]';
        $animationScope = $version;
        if ($variant !== null) {
            $variant = Input::typeKey($variant, 'variant');
            $root .= '[data-ext-style-variant="'.$variant.'"]';
            $animationScope .= '-v'.bin2hex($variant);
        } elseif ($generalOnly) {
            $root .= ':not([data-ext-style-variant])';
        }
        $sheet = new self($source, $root, $animationScope, $imageUrls);
        if (strlen($source) > self::MAX_BYTES) {
            $sheet->fail(0, 'too_large', 'CSS 原稿超过大小限制。');
        }
        if (($offset = strpos($source, "\0")) !== false || ($offset = stripos($source, '</style')) !== false) {
            $sheet->fail($offset, 'unsafe_literal', 'CSS 中包含无法直接输出的字符。');
        }
        $sheet->readBlock('sheet', 0);

        return $sheet->stylesheet($defaults);
    }

    private function stylesheet(string $defaults): string
    {
        $variables = [];
        foreach ($this->images as $key => $url) {
            if (!is_string($key) || !preg_match('/^[a-z][a-z0-9-]{0,31}$/D', $key)) {
                throw new \InvalidArgumentException('Invalid theme attachment alias.');
            }
            $escaped = strtr($url, [
                '\\' => '\\\\', '"' => '\\"', '<' => '\3c ', "\n" => '\a ', "\r" => '\d ', "\f" => '\c ',
            ]);
            $variables[] = self::ASSET_PREFIX.$key.':url("'.$escaped.'")';
        }
        foreach ($this->animationNames as $name => $compiled) {
            $variables[] = self::ANIMATION_PREFIX.$name.':'.$compiled;
        }
        foreach ($this->animationReferences as [$name, $start, $length]) {
            if (isset($this->animationNames[$name])) {
                $this->edits[$start] = [$length, $this->animationNames[$name]];
            }
        }
        foreach ($this->animationVariables as [$alias, $start]) {
            if (!isset($this->animationNames[$alias])) {
                $this->fail($start, 'unknown_animation', '找不到此动画名称。');
            }
        }
        $css = $this->source;
        if ($this->edits !== []) {
            ksort($this->edits, SORT_NUMERIC);
            $position = 0;
            $chunks = [];
            foreach ($this->edits as $start => [$length, $replacement]) {
                $chunks[] = substr($this->source, $position, $start - $position).$replacement;
                $position = $start + $length;
            }
            $chunks[] = substr($this->source, $position);
            $css = implode('', $chunks);
        }
        $assets = $variables === [] ? '' : ':scope{'.implode(';', $variables)."}\n";

        return '@scope ('.$this->root.') to ([data-ext-style-root], [data-ext-style-chrome]) {'
            ."\n".$assets.$defaults."\n".$css."\n}\n";
    }

    private function readBlock(string $context, int $depth): void
    {
        if ($depth > self::MAX_DEPTH) {
            $this->fail($this->offset, 'too_deep', 'CSS 的规则嵌套过深。');
        }
        while (($first = $this->peek()) !== null) {
            $head = $first[0];
            if ($head === '}') {
                if ($depth === 0) {
                    $this->fail($first[1], 'unexpected_close', '意外的右花括号。');
                }
                $this->take();

                return;
            }
            if ($head === ';' && $context === 'style') {
                $this->take();
                continue;
            }
            if ($head === '@') {
                $this->readAtRule($context, $depth);
                continue;
            }

            $this->take();
            $second = $this->peek();
            $name = $first[2] === 'word' ? self::identifier($head) : '';
            $custom = str_starts_with($name, '--') && ($second[0] ?? null) === ':';
            $declaration = $custom || $context === 'keyframe';
            $end = $this->readStatement([$first], $declaration);
            if (($this->peek()[0] ?? null) === '{') {
                $this->take();
                $this->readBlock('style', $depth + 1);
                continue;
            }
            if ($context === 'sheet' || !isset($end[1]) || $first[2] !== 'word' || $end[1][0] !== ':') {
                $this->fail($first[1], 'expected_rule', '请填写 CSS 规则或属性声明。');
            }
            $this->readDeclaration($name, $end);
            if (($this->peek()[0] ?? null) === ';') {
                $this->take();
            }
        }
        if ($depth !== 0) {
            $this->fail(strlen($this->source), 'unclosed_block', 'CSS 规则缺少结束的右花括号。');
        }
    }

    private function readAtRule(string $context, int $depth): void
    {
        $marker = $this->take();
        $token = $this->take();
        if ($token === null || $token[2] !== 'word' || $token[1] !== $marker[1] + 1) {
            $this->fail($marker[1], 'invalid_at_rule', '请填写有效的 CSS @ 规则。');
        }
        $name = strtolower(self::identifier($token[0]));
        $conditional = in_array($name, self::CONDITIONAL, true);
        $keyframes = $name === 'keyframes' && $context === 'sheet';
        if ((!$conditional && !$keyframes) || $context === 'keyframe') {
            $this->fail($marker[1], 'unsupported_at_rule', '此 CSS @ 规则不能用于当前主题。');
        }
        $condition = $this->readStatement([], false);
        if (($this->peek()[0] ?? null) !== '{'
            || ($name === 'starting-style' ? $condition !== [] : $condition === [])) {
            $this->fail($marker[1], 'invalid_at_rule', '请检查 CSS @ 规则的参数和花括号。');
        }
        $this->take();
        if ($keyframes) {
            $this->readKeyframes($condition, $depth + 1);
        } else {
            $this->readBlock($context, $depth + 1);
        }
    }

    private function readKeyframes(array $condition, int $depth): void
    {
        [$raw, $offset, $kind] = $condition[0];
        $name = self::identifier($raw);
        if ($depth > self::MAX_DEPTH || count($condition) !== 1 || $kind !== 'word'
            || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_-]{0,47}$/D', $name)
            || in_array(strtolower($name), self::ANIMATION_KEYWORDS, true)) {
            $this->fail($offset, 'invalid_animation_name', '请填写简短且可区分的动画名称。');
        }
        $compiled = $this->animationNames[$name] ??= 'ext-theme-'.$this->animationScope.'-'.$name;
        $this->edits[$offset] = [strlen($raw), $compiled];
        while (($first = $this->peek()) !== null && $first[0] !== '}') {
            $selector = $this->readStatement([], false);
            if ($selector === [] || ($this->peek()[0] ?? null) !== '{') {
                $this->fail($first[1], 'invalid_keyframe', '动画关键帧需要选择器和声明块。');
            }
            $this->take();
            $this->readBlock('keyframe', $depth + 1);
        }
        if ($this->take() === null) {
            $this->fail(strlen($this->source), 'unclosed_block', '动画规则缺少结束的右花括号。');
        }
    }

    private function readDeclaration(string $property, array $top): void
    {
        $name = strtolower($property);
        $offset = $top[0][1];
        if (!preg_match('/^(?:--|-?[_a-z\x80-\xff])[_a-z0-9\x80-\xff-]+$|^[a-z]$/D', $name)
            || in_array($name, self::GLOBAL_PROPERTIES, true)
            || str_starts_with($property, self::ASSET_PREFIX)
            || str_starts_with($property, self::ANIMATION_PREFIX)) {
            $this->fail($offset, 'invalid_property', '此 CSS 属性无法在主题中定义。');
        }
        if (!isset($top[2]) && !str_starts_with($property, '--')) {
            $this->fail($offset, 'missing_value', '请填写 CSS 属性值。');
        }
        if ($name === 'animation' || $name === 'animation-name') {
            foreach (array_slice($top, 2) as [$raw, $start, $kind]) {
                if ($kind === 'word' && ($this->source[$start + strlen($raw)] ?? '') !== '(') {
                    $this->animationReferences[] = [self::identifier($raw), $start, strlen($raw)];
                }
            }
        }
    }

    /** Walk a statement without reordering declarations or expanding selector combinations. */
    private function readStatement(array $top, bool $valueBraces): array
    {
        $groups = [];
        if ($top !== []) {
            $this->inspect($top[0]);
            $opening = $top[0][0];
            if (isset(self::GROUPS[$opening])) {
                $groups[] = self::GROUPS[$opening];
            } elseif (in_array($opening, [')', ']'], true)) {
                $this->fail($top[0][1], 'unbalanced_group', 'CSS 的括号不匹配。');
            }
        }
        while (($token = $this->peek()) !== null) {
            [$value, $offset, $kind] = $token;
            if ($groups === [] && ($value === ';' || $value === '}' || ($value === '{' && !$valueBraces))) {
                break;
            }
            $this->take();
            $this->inspect($token);
            if ($groups === []) {
                $top[] = $token;
            }
            if ($kind !== 'symbol') {
                continue;
            }
            switch ($value) {
                case '(':
                case '[':
                case '{':
                    $groups[] = self::GROUPS[$value];
                    if (count($groups) > self::MAX_DEPTH) {
                        $this->fail($offset, 'too_deep', 'CSS 的表达式嵌套过深。');
                    }
                    break;
                case ')':
                case ']':
                case '}':
                    if (array_pop($groups) !== $value) {
                        $this->fail($offset, 'unbalanced_group', 'CSS 的括号不匹配。');
                    }
                    break;
            }
        }
        if ($groups !== []) {
            $this->fail(strlen($this->source), 'unclosed_group', 'CSS 的括号未闭合。');
        }

        return $top;
    }

    private function inspect(array $token): void
    {
        [$raw, $offset, $kind] = $token;
        $after = $offset + strlen($raw);
        if ($kind !== 'word' || ($this->source[$after] ?? '') !== '(') {
            return;
        }
        $function = strtolower(self::identifier($raw));
        if (in_array($function, self::IMAGE_FUNCTIONS, true) || $function === 'expression') {
            $this->fail($offset, 'unmanaged_resource', '图片请从附件选择，并引用编辑器生成的素材变量。');
        }
        if ($function !== 'var') {
            return;
        }
        $valueOffset = $after + 1;
        $name = $this->tokenAt($valueOffset);
        if ($name === null || $name[2] !== 'word') {
            return;
        }
        $property = self::identifier($name[0]);
        if (str_starts_with($property, self::ASSET_PREFIX)
            && !isset($this->images[substr($property, strlen(self::ASSET_PREFIX))])) {
            $this->fail($name[1], 'unknown_asset', '找不到此图片素材。');
        }
        if (str_starts_with($property, self::ANIMATION_PREFIX)) {
            $this->animationVariables[] = [substr($property, strlen(self::ANIMATION_PREFIX)), $name[1]];
        }
    }

    private static function identifier(string $raw): string
    {
        if (!str_contains($raw, '\\')) {
            return $raw;
        }
        $escape = <<<'REGEX'
            ~\\(?:([0-9a-fA-F]{1,6})(?:\r\n|[ \t\r\n\f])?|([^\r\n\f]))~s
            REGEX;

        return preg_replace_callback($escape, static function (array $match): string {
            if (!isset($match[2])) {
                $value = hexdec($match[1]);

                return mb_chr($value, 'UTF-8') ?: "\u{FFFD}";
            }

            return $match[2];
        }, $raw) ?? $raw;
    }

    private function peek(): ?array
    {
        return $this->lookahead ??= $this->tokenAt($this->offset);
    }

    private function take(): ?array
    {
        $token = $this->peek();
        $this->lookahead = null;

        return $token;
    }

    private function tokenAt(int &$offset): ?array
    {
        $length = strlen($this->source);
        while ($offset < $length) {
            if (substr_compare($this->source, '/*', $offset, 2) === 0) {
                $end = strpos($this->source, '*/', $offset + 2);
                if ($end === false) {
                    $this->fail($offset, 'unclosed_comment', 'CSS 注释未闭合。');
                }
                $offset = $end + 2;
                continue;
            }
            if (preg_match(self::TOKEN, $this->source, $tokens, PREG_UNMATCHED_AS_NULL, $offset) !== 1) {
                $this->fail($offset, 'invalid_token', '请检查 CSS 引号或转义字符。');
            }
            $start = $offset;
            $offset += strlen($tokens[0]);
            if ($tokens['space'] !== null) {
                continue;
            }
            $kind = $tokens['word'] !== null ? 'word' : ($tokens['string'] !== null ? 'string' : 'symbol');

            return [$tokens[0], $start, $kind];
        }

        return null;
    }

    private function fail(int $offset, string $code, string $message): never
    {
        $prefix = str_replace(["\r\n", "\r", "\f"], "\n", substr($this->source, 0, $offset));
        $lastNewline = strrpos($prefix, "\n");
        throw new ApiError('style_source_invalid', 422, '/cssSource', [
            'code' => $code,
            'message' => $message,
            'line' => substr_count($prefix, "\n") + 1,
            'column' => mb_strlen($lastNewline === false ? $prefix : substr($prefix, $lastNewline + 1), 'UTF-8') + 1,
        ]);
    }
}
