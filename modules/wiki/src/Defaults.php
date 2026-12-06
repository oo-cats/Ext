<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

final class Defaults
{
    public static function entryType(): array
    {
        $text = ['type' => 'string', 'maxLength' => 240];
        $list = ['type' => 'array', 'maxItems' => 32, 'items' => $text];
        $date = ['type' => 'string', 'maxLength' => 10, 'format' => 'date'];
        $properties = [
            'originalName' => ['title' => '原名'] + $text,
            'format' => ['title' => '作品形式'] + $text,
            'airDate' => ['title' => '首播'] + $date,
            'episodes' => ['title' => '集数', 'type' => 'integer', 'minimum' => 1],
            'originalWork' => ['title' => '原作'] + $text,
            'directors' => ['title' => '导演'] + $list,
            'studios' => ['title' => '制作'] + $list,
            'releaseDate' => ['title' => '首次发行'] + $date,
            'platforms' => ['title' => '平台'] + $list,
            'gameType' => ['title' => '玩法类型'] + $text,
            'developers' => ['title' => '开发'] + $list,
            'publishers' => ['title' => '发行'] + $list,
            'gender' => ['title' => '性别'] + $text,
            'birthday' => ['title' => '生日', 'format' => 'month-day-or-date'] + $date,
            'heightCm' => ['title' => '身高（厘米）', 'type' => 'integer', 'minimum' => 1],
        ];

        return [
            'typeVersion' => 1,
            'fieldSchema' => ['type' => 'object', 'properties' => $properties, 'additionalProperties' => false],
            'publicFields' => array_keys($properties),
            'defaultTemplate' => <<<'POST'
---
summary: ""
aliases: []
tags: []
image: null
relatedIds: []
extra: {}
---

{{infobox}}

{{collection}}

{{tags}}

[toc]

## 简介

## 评分

{{ratings}}

## 关联条目

{{related}}

## 引用此条目

{{backlinks}}
POST,
        ];
    }
}
