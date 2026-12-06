<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

final class PostThemeParts
{
    public const LABELS = [
        'post.frame' => '楼层外壳',
        'post.author' => '作者栏',
        'post.author.avatar' => '头像',
        'post.author.name' => '作者名',
        'post.author.time' => '楼层时间',
        'post.body' => '正文',
        'post.footer' => '底部区域',
        'post.action' => '楼层互动按钮',
        'markdown.h1' => '一级标题',
        'markdown.h2' => '二级标题',
        'markdown.h3' => '三级标题',
        'markdown.h4' => '四级标题',
        'markdown.h5' => '五级标题',
        'markdown.h6' => '六级标题',
        'markdown.paragraph' => '正文段落',
        'markdown.link' => '正文链接',
        'markdown.list' => '列表',
        'markdown.quote' => '引用',
        'markdown.code' => '代码块',
        'markdown.inline-code' => '行内代码',
        'markdown.table' => '表格',
        'markdown.table-header' => '表头',
        'markdown.table-cell' => '表格单元格',
        'markdown.details' => '折叠区',
        'markdown.toc' => '正文目录',
        'markdown.toc.title' => '目录标题',
        'markdown.toc.link' => '目录链接',
        'attachment.image' => '正文图片',
        'attachment.document' => '附件卡片',
        'wiki.card' => 'Wiki 条目卡片',
        'wiki.card.title' => 'Wiki 卡片标题',
        'wiki.card.cover' => 'Wiki 卡片封面',
        'wiki.card.meta' => 'Wiki 卡片分类',
        'wiki.card.summary' => 'Wiki 卡片摘要',
        'music.track' => '音乐单曲',
        'music.track.title' => '单曲标题',
        'music.track.meta' => '曲目作者与专辑',
        'music.track.status' => '单曲播放状态',
        'music.track.action' => '单曲播放按钮',
        'music.playlist' => '音乐歌单',
        'music.playlist.title' => '歌单标题',
        'music.playlist.meta' => '歌单曲目数',
        'music.playlist.row' => '歌单曲目行',
        'music.playlist.status' => '歌单反馈与播放状态',
        'music.playlist.action' => '歌单控制按钮',
        'bounty.card' => '悬赏卡片',
        'bounty.card.amount' => '悬赏金额',
        'bounty.card.status' => '悬赏状态',
        'bounty.card.criteria' => '悬赏采纳标准',
        'bounty.card.meta' => '悬赏日期',
        'bounty.card.action' => '悬赏操作',
        'canvas.archive' => '画板归档外壳',
        'canvas.archive.panel' => '画板归档面板',
        'canvas.archive.artwork' => '画板作品区',
        'canvas.archive.toolbar' => '画板归档工具栏',
        'canvas.archive.action' => '画板归档操作',
        'canvas.archive.status' => '画板归档状态',
        'reply.branch' => '嵌套回复连接线',
        'reply.toggle' => '嵌套回复展开按钮',
    ];

    public const LAYERS = ['post.frame', 'post.body', 'attachment.document', 'wiki.card',
        'music.track', 'music.playlist', 'bounty.card', 'canvas.archive', 'canvas.archive.panel'];

    public static function selectors(): array
    {
        $selectors = [];
        foreach (array_keys(self::LABELS) as $key) {
            $selectors[$key] = match ($key) {
                'post.frame' => ':scope[data-ext-style-kind="post"]',
                'reply.branch' => ':scope[data-ext-style-kind="reply"]',
                default => ':scope[data-ext-style-kind] [data-style-part~="'.$key.'"]',
            };
        }

        return $selectors;
    }
}
