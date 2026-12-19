<?php

declare(strict_types=1);

namespace Local\Ext\Profile;

use Local\Ext\Common\Input;

final class Templates
{
    public const FRAME = 'showcase.frame';
    public const CUSTOM_TYPE = 'custom';
    public const CUSTOM_SHELL = 'custom.shell';
    public const ANIME_GRID = 'anime-grid';
    public const ANIME_GRID_LABELS = ['入坑作', '重温最多', '最想安利', '最感动', '最喜欢', '最治愈', '最佳剧情', '最佳画面', '最佳配乐'];
    public const ANIME_GRID_LABEL_LIMIT = 20;
    public const WIKI_COLLECTION = 'wiki-collection';
    public const COLLECTION_COUNT = 6;
    public const COLLECTION_LIMIT = 9;
    public const VERSION = 1;
    public const COMMON_PARTS = ['frame' => '外框', 'header' => '标题栏', 'title' => '标题', 'body' => '内容', 'action' => '操作'];
    public const TYPES = [
        'bio' => ['key' => 'bio.intro', 'label' => '关于我', 'name' => '简介卡', 'width' => 'half',
            'parts' => ['intro' => '简介', 'field' => '字段行', 'links' => '链接组']],
        'recent' => ['key' => 'posts.list', 'label' => '帖子', 'name' => '帖子列表', 'width' => 'full',
            'parts' => ['item' => '帖子行', 'item-title' => '帖子标题', 'summary' => '摘要', 'meta' => '时间及状态']],
        'wiki' => ['key' => 'wiki.covers', 'label' => 'Wiki 精选', 'name' => '封面网格', 'width' => 'half',
            'parts' => ['item' => '条目', 'media' => '封面', 'item-title' => '名称', 'meta' => '分类']],
        self::ANIME_GRID => ['key' => 'wiki.anime-grid', 'label' => 'Wiki 九宫格', 'name' => '九格封面', 'width' => 'half',
            'labels' => self::ANIME_GRID_LABELS, 'labelLimit' => self::ANIME_GRID_LABEL_LIMIT,
            'parts' => ['item' => '格子', 'media' => '封面', 'item-title' => '作品标题', 'meta' => '格子标题']],
        self::WIKI_COLLECTION => ['key' => 'wiki.collection', 'label' => '个人收藏', 'name' => '收藏展柜', 'width' => 'half',
            'parts' => ['item' => '收藏条目', 'media' => '封面', 'item-title' => '作品标题', 'meta' => '分类']],
        'achievements' => ['key' => 'achievements.badges', 'label' => '成就', 'name' => '徽章墙', 'width' => 'half',
            'parts' => ['item' => '徽章', 'icon' => '图标', 'item-title' => '名称', 'meta' => '获得时间']],
        'gallery' => ['key' => 'gallery.grid', 'label' => '图集', 'name' => '图片网格', 'width' => 'full',
            'parts' => ['item' => '图片单元', 'media' => '缩略图', 'summary' => '说明']],
        'music' => ['key' => 'music.card', 'label' => '音乐', 'name' => '音乐卡', 'width' => 'half',
            'parts' => ['item' => '音乐条目', 'media' => '封面', 'item-title' => '名称', 'meta' => '曲目信息', 'play' => '播放操作']],
        'canvas' => ['key' => 'canvas.work', 'label' => '我参与的画板', 'name' => '作品卡', 'width' => 'full',
            'parts' => ['item' => '作品', 'media' => '作品图', 'item-title' => '名称', 'meta' => '贡献者']],
    ];

    public static function cardTypes(): array
    {
        return self::TYPES + [self::CUSTOM_TYPE => [
            'key' => self::CUSTOM_SHELL, 'label' => '自定义展柜', 'name' => '自定义模板', 'width' => 'half',
        ]];
    }

    public static function target(string $key): ?array
    {
        if ($key === self::FRAME) {
            return ['key' => $key, 'version' => self::VERSION, 'name' => '通用展柜外壳', 'parts' => self::COMMON_PARTS];
        }
        foreach (self::TYPES as $type => $template) {
            if ($template['key'] === $key) {
                return ['key' => $key, 'version' => self::VERSION, 'type' => $type,
                    'name' => $template['label'].' · '.$template['name'], 'parts' => self::COMMON_PARTS + $template['parts']];
            }
        }

        return null;
    }

    public static function template(array $card): string
    {
        return $card['templateKey'] ?? self::defaultKey($card['type']);
    }

    public static function defaultKey(string $type): string
    {
        return $type === self::CUSTOM_TYPE ? self::CUSTOM_SHELL : self::TYPES[$type]['key'];
    }

    public static function checked(string $type, mixed $key, string $field): string
    {
        $default = self::defaultKey($type);
        $key = Input::typeKey($key ?? $default, $field);
        if ($key !== $default && ($key === self::CUSTOM_SHELL || !str_starts_with($key, 'custom.'))) {
            Input::bad($field);
        }

        return $key;
    }

    public static function identity(array $card): string
    {
        return self::template($card).'@'.($card['templateVersion'] ?? self::VERSION);
    }

    public static function styleTarget(array $style, array $card): ?array
    {
        $target = self::target($style['targetKey']) ?? ($style['showcaseTemplate'] ?? null);
        if ($target === null || $style['targetVersion'] !== $target['version']
            || ($target['key'] !== self::FRAME && (($target['type'] ?? null) !== $card['type']
                || $target['key'].'@'.$target['version'] !== self::identity($card)))) {
            return null;
        }

        return $target;
    }
}
