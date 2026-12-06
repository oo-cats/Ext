<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Local\Ext\Posts\Documents\Types;
use Local\Ext\Style\StyleSheet;

final class PostThemeTarget
{
    public const KEY = 'post.theme';
    public const RULES_VERSION = 1;
    public const VERSION = 2;
    public const SUPPORTED_VERSIONS = [self::RULES_VERSION, self::VERSION];

    private const OUTLINE = ['border-color', 'border-radius', 'border-style', 'border-width', 'box-shadow'];
    private const CARD = ['background-color', 'color', ...self::OUTLINE];
    private const FRAME = ['background-color', 'background-image', 'background-position', 'background-size', 'padding', ...self::OUTLINE];
    private const TYPE = ['font-family', 'font-size', 'font-weight', 'line-height', 'text-align'];
    private const DECORATION = ['text-decoration', 'font-weight'];
    private const LINKS = ' .Post-body a:not(.Button,.ExtWiki-card,.ExtAttachments-postDocument)';
    private const PIXELS = [
        'padding' => ['内边距', 0, 24], 'border-width' => ['边框宽度', 0, 4],
        'border-radius' => ['圆角', 0, 36], 'font-size' => ['字号', 12, 32],
    ];
    private const OPTIONS = [
        'font-family' => ['字体', ['sans-serif' => '无衬线', 'serif' => '衬线', 'monospace' => '等宽', 'system-ui' => '系统字体']],
        'border-style' => ['边框样式', ['none' => '无', 'solid' => '实线', 'dashed' => '虚线', 'dotted' => '点线', 'double' => '双线']],
        'background-size' => ['背景尺寸', ['auto' => '原始尺寸', 'cover' => '铺满', 'contain' => '完整显示']],
        'text-decoration' => ['链接下划线', ['underline' => '实线', 'underline dotted' => '点线', 'underline dashed' => '虚线',
            'underline double' => '双线', 'underline wavy' => '波浪线']],
    ];
    private const CARDS = [
        'attachment.document', 'wiki.card', 'music.track', 'music.playlist', 'bounty.card', 'canvas.archive',
    ];
    private const PARTS = [
        'post.frame' => ['楼层外壳', '', self::FRAME],
        'post.author' => ['作者栏', ' .Post-header', self::OUTLINE],
        'post.body' => ['正文', ' .Post-body', self::TYPE],
        'post.footer' => ['底部区域', ' .Post-footer', self::OUTLINE],
        'post.action' => ['楼层互动按钮', ' .Post-actions :is(.ExtPosts-actionIcon,.ExtPosts-tipButton)', self::OUTLINE],
        'markdown.heading' => ['正文标题', ' .Post-body > :is(h1,h2,h3,h4,h5,h6)', self::TYPE],
        'markdown.link' => ['正文链接', self::LINKS, self::DECORATION],
        'markdown.quote' => ['引用', ' .Post-body blockquote', self::OUTLINE],
        'markdown.code' => ['代码块', ' .Post-body pre', self::OUTLINE],
        'markdown.inline-code' => ['行内代码', ' .Post-body :not(pre) > code', self::OUTLINE],
        'markdown.table' => ['表格', ' .Post-body table', self::OUTLINE],
        'markdown.table-header' => ['表头', ' .Post-body th', self::OUTLINE],
        'markdown.details' => ['折叠区', ' .Post-body details', self::OUTLINE],
        'markdown.toc' => ['正文目录', ' .Post-body .ExtPosts-toc', self::OUTLINE],
        'attachment.image' => ['图片', ' .Post-body img:not(.ExtWiki-cardImage)', self::OUTLINE],
        'attachment.document' => ['附件卡片', ' .Post-body .ExtAttachments-postDocument', self::CARD],
        'wiki.card' => ['Wiki 条目卡片', ' .Post-body .ExtWiki-card', self::CARD],
        'music.track' => ['音乐单曲', ' .Post-body :is(.ExtMusic-ref[data-kind="track"],.ExtMusic-card-track)', self::CARD],
        'music.playlist' => ['音乐歌单', ' .Post-body :is(.ExtMusic-ref[data-kind="playlist"],.ExtMusic-tracklist)', self::CARD],
        'bounty.card' => ['悬赏卡片', ' .Post-body .ExtBounty-card', self::CARD],
        'canvas.archive' => ['画板归档', ' .Post-body .ExtCanvas-archiveEmbed', self::CARD],
        'reply.branch' => ['嵌套回复连接线', '', ['border-color']],
        'reply.toggle' => ['嵌套回复展开按钮', ' > .Button', self::OUTLINE],
    ];

    public static function definition(): array
    {
        static $definition;

        return $definition ??= ['key' => self::KEY, 'version' => self::VERSION, 'supportedVersions' => self::SUPPORTED_VERSIONS,
            'name' => '帖子主题', 'renderer' => self::KEY, 'sourceParts' => PostThemeParts::LABELS,
            'selectors' => PostThemeParts::selectors(), 'layerParts' => PostThemeParts::LAYERS,
            'parts' => array_map(static fn (array $part) => $part[0], self::PARTS),
            'properties' => array_map(static fn (array $part) => $part[2], self::PARTS), 'fields' => self::fields()];
    }

    public static function supports(string $part): bool
    {
        return isset(self::PARTS[$part]);
    }

    public static function supportsVariant(string $typeKey): bool
    {
        return $typeKey !== 'wiki' && $typeKey !== 'discussion';
    }

    public static function variantTypes(Types $types): array
    {
        $variants = [];
        foreach ($types->definitions('documents', current: true) as $type) {
            if (self::supportsVariant($type['typeKey'])) {
                $variants[] = ['typeKey' => $type['typeKey'], 'label' => $type['label'] ?? $type['typeKey']];
            }
        }

        return $variants;
    }

    private static function fields(): array
    {
        $fields = [];
        foreach (self::OPTIONS as $property => [$label, $choices]) {
            $options = [];
            foreach ($choices as $id => $name) {
                $options[] = ['id' => $id, 'label' => $name];
            }
            $fields[$property] = ['type' => 'select', 'label' => $label, 'options' => $options];
        }
        foreach (self::PIXELS as $property => [$label, $min, $max]) {
            $fields[$property] = ['type' => 'select', 'label' => $label, 'options' => array_map(
                static fn (int $size) => ['id' => $size.'px', 'label' => $size.' px'], range($min, $max))];
        }
        $heights = [];
        for ($tenth = 12; $tenth <= 22; $tenth++) {
            $height = (string) ($tenth / 10);
            $heights[] = ['id' => $height, 'label' => $height];
        }
        $fields['line-height'] = ['type' => 'select', 'label' => '行高', 'options' => [['id' => 'normal', 'label' => '正常'], ...$heights]];
        $fields['box-shadow'] = ['type' => 'text', 'label' => '阴影'];
        $fields['background-image'] = ['type' => 'text', 'label' => '背景渐变'];
        $fields['color'] = ['type' => 'color', 'label' => '文字颜色'];
        $fields['background-color'] = ['type' => 'color', 'label' => '背景颜色'];

        return $fields;
    }

    public static function acceptsValue(string $property, string $value): bool
    {
        if (isset(self::OPTIONS[$property])) {
            return isset(self::OPTIONS[$property][1][$value]);
        }
        if (isset(self::PIXELS[$property])) {
            [, $min, $max] = self::PIXELS[$property];
            if ($property === 'font-size') {
                return preg_match('/^[0-9]{2}px$/D', $value) && (int) $value >= $min && (int) $value <= $max;
            }

            return preg_match('/^(?:0|[0-9]{1,2}px)(?: +(?:0|[0-9]{1,2}px)){0,3}$/D', $value)
                && max(array_map('intval', explode(' ', $value))) <= $max;
        }

        return match ($property) {
            'box-shadow' => self::boundedShadow($value),
            'line-height' => $value === 'normal' || (preg_match('/^\d(?:\.\d{1,2})?$/D', $value) && (float) $value >= 1.2 && (float) $value <= 2.29),
            default => true,
        };
    }

    private static function boundedShadow(string $value): bool
    {
        if ($value === 'none') {
            return true;
        }
        $length = '(-?[0-9]{1,2}px|0)';
        $color = '(?:#[0-9a-f]{3,8}|[a-z]+|(?:rgba?|hsla?|var)\([^()]*\))';
        if (!preg_match("/^(?:inset +)?$length +$length(?: +$length)?(?: +$length)?(?: +$color)?(?: +inset)?$/iD", $value, $parts)) {
            return false;
        }

        return abs((int) $parts[1]) <= 24 && abs((int) $parts[2]) <= 24
            && abs((int) ($parts[3] ?? 0)) <= 32 && abs((int) ($parts[4] ?? 0)) <= 12;
    }

    public static function compile(array $design, string $id, ?string $imageUrl): string
    {
        $post = '.CommentPost[data-ext-post-theme="'.$id.'"]';
        $branch = '.ExtReply-actions[data-ext-reply-theme="'.$id.'"]';
        $rules = [];
        if ($imageUrl !== null) {
            $image = json_encode($imageUrl, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $rules[] = $post.'{background-image:url('.$image.');background-size:cover;background-position:center}';
        }
        if ($design['palette'] !== null) {
            foreach (['light', 'dark'] as $mode) {
                $tokens = [];
                foreach ($design['palette'][$mode]['colors'] as $role => $color) {
                    $tokens[] = '--ext-palette-'.$role.':'.$color;
                }
                $selectors = implode(',', [self::modeSelector($post, $mode), self::modeSelector($branch, $mode)]);
                $rules[] = $selectors.'{'.implode(';', $tokens).'}';
            }
            $cards = implode(',', array_map(static fn (string $part) => $post.self::PARTS[$part][1], self::CARDS));
            $rules[] = $cards.'{background-color:var(--ext-palette-surface);color:var(--ext-palette-text);border-color:var(--ext-palette-border)}';
        }
        $rules[] = $post.' .Post-main{background-color:var(--ext-palette-surface,var(--body-bg));color:var(--ext-palette-text,var(--text-color))}';
        $rules[] = $post.' .Post-header{background-color:var(--ext-palette-header,var(--ext-palette-surface,var(--body-bg)));color:var(--ext-palette-heading,var(--text-color))}';
        $rules[] = $post.' .Post-body > :is(h1,h2,h3,h4,h5,h6){color:var(--ext-palette-heading,var(--heading-color,var(--text-color)))}';
        $rules[] = $post.self::LINKS.'{color:var(--ext-palette-link,var(--link-color))}';
        $rules[] = $post.' :is(.Post-footer,.ExtWiki-cardSummary,.ExtWiki-cardCategory){color:var(--ext-palette-muted,var(--muted-color))}';
        $rules[] = $branch.':where(:has(> .Button)){border-inline-start:2px solid var(--ext-palette-border,var(--control-bg))}';

        return implode("\n", $rules)."\n".StyleSheet::compileRules($design['rules'],
            static function (array $rule) use ($post, $branch): string {
                $host = str_starts_with($rule['part'], 'reply.') ? $branch : $post;
                $selector = self::modeSelector($host, $rule['mode']).self::PARTS[$rule['part']][1];

                return $selector;
            });
    }

    private static function modeSelector(string $host, string $mode): string
    {
        if ($mode === 'all') {
            return $host;
        }
        $forum = $mode === 'dark' ? 'html[data-theme^="dark"]' : 'html:not([data-theme^="dark"])';

        return ':is(:where('.$forum.') '.$host.':where(:not([data-ext-post-theme-mode])),'
            .$host.':where([data-ext-post-theme-mode="'.$mode.'"]))';
    }
}
