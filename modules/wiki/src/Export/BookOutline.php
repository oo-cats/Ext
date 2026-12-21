<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Local\Ext\Common\Input;

/** Ordered chapters in preorder. An article's discussion id is its identity within a book. */
final class BookOutline
{
    public static function normalize(array $body): array
    {
        Input::fields($body, ['title', 'template', 'introduction', 'web', 'numbering', 'numberHeadings', 'numberBlocks', 'chapters','accessTags','chapterFiles','cover','style'], ['title', 'chapters']);
        $mode = $body['numbering'] ?? 'none';
        if (!in_array($mode, ['none', 'continuous', 'chapter'], true)) Input::bad('numbering');
        $seen = $sources = $path = $chapters = [];
        foreach (Input::list($body['chapters'], 'chapters', ExportPlan::MAX_ENTRIES) as $chapter) {
            $chapter = Input::object($chapter, 'chapter');
            Input::fields($chapter, ['id', 'parentId', 'title', 'numbered', 'entries', 'rule', 'displayTags', 'replies'], ['id','title','entries']);
            $id = Input::text($chapter['id'], 'id', 48);
            if (!preg_match('/^[a-zA-Z0-9_-]+$/D', $id) || isset($seen[$id])) Input::bad('id');
            $parent = $chapter['parentId'] ?? null;
            while ($path && end($path) !== $parent) array_pop($path);
            if (($parent !== null && !$path) || count($path) >= 5) Input::bad('parentId', 'invalid_chapter_tree');
            $seen[$id] = true;
            $path[] = $id;
            $entries = [];
            foreach (Input::list($chapter['entries'], 'entries', ExportPlan::MAX_ENTRIES) as $item) {
                $item = Input::object($item, 'entry');
                Input::fields($item, ['id', 'title', 'numbered','recommendation','credit','editorId'], ['id']);
                $ref = Input::id($item['id'], 'id');
                if (isset($sources[$ref])) Input::bad('entries', 'duplicate_document_entry');
                if (count($sources) >= ExportPlan::MAX_ENTRIES) Input::bad('entries', 'export_scope_too_large');
                $sources[$ref] = true;
                $entries[] = ['id' => $ref, 'title' => trim(Input::text($item['title'] ?? '', 'title', 200, true)),
                    'recommendation' => trim(Input::text($item['recommendation'] ?? '', 'recommendation', 500, true)),
                    'credit' => Input::flag($item['credit'] ?? false, 'credit'),
                    'numbered' => Input::flag($item['numbered'] ?? true, 'numbered')];
            }
            $extra = [];
            $replies = self::replies($chapter['replies'] ?? []);
            if ($replies) $extra['replies'] = $replies;
            $display = self::idsList($chapter['displayTags'] ?? [], 'displayTags', 50);
            if ($display) $extra['displayTags'] = $display;
            if (isset($chapter['rule'])) {
                $rule = Input::object($chapter['rule'], 'rule');
                Input::fields($rule, ['tagIds','children','types','window','order','exclude','collect'], ['tagIds']);
                $tags = self::idsList($rule['tagIds'], 'tagIds', 50);
                $types = array_map(static fn ($key) => Input::typeKey($key, 'types'), Input::list($rule['types'] ?? [],'types',50));
                $extra['rule'] = ['tagIds' => $tags, 'children' => Input::flag($rule['children'] ?? false, 'children'),
                    'types' => array_values(array_unique($types)),
                    'window' => Input::option($rule['window'] ?? 'all', 'window', ['period','all']),
                    'collect' => Input::option($rule['collect'] ?? 'suggest', 'collect', ['auto','suggest']),
                    'order' => Input::option($rule['order'] ?? 'created', 'order', ['created','title']),
                    'exclude' => self::idsList($rule['exclude'] ?? [], 'exclude', 500)];
            }
            $chapters[] = $extra + ['id' => $id, 'parentId' => $parent, 'title' => trim(Input::text($chapter['title'], 'title', 200)),
                'numbered' => Input::flag($chapter['numbered'] ?? true, 'numbered'), 'entries' => $entries];
        }
        $access = self::idsList($body['accessTags'] ?? [], 'accessTags', 50);
        $files = Input::flag($body['chapterFiles'] ?? false, 'chapterFiles');
        $design = [];
        if (isset($body['cover'])) $design['cover'] = CoverSources::normalize($body['cover']);
        if (isset($body['style'])) $design['style'] = PdfTemplates::style($body['style']);
        $design['introduction'] = trim(Input::text($body['introduction'] ?? '', 'introduction', 2000, true));
        $design['web'] = Input::option($body['web'] ?? 'reader', 'web', ['reader','magazine']);
        return $design + ($files ? ['chapterFiles' => true] : []) + ($access ? ['accessTags' => $access] : []) + ['title' => trim(Input::text($body['title'], 'title', 200)), 'template' => Input::typeKey($body['template'] ?? 'byline'),
            'numbering' => $mode, 'numberHeadings' => Input::flag($body['numberHeadings'] ?? false, 'numberHeadings'),
            'numberBlocks' => Input::flag($body['numberBlocks'] ?? false, 'numberBlocks'), 'chapters' => $chapters];
    }

    private static function idsList(mixed $raw, string $field, int $max): array
    {
        return array_values(array_unique(array_map(static fn ($id) => Input::id($id, $field), Input::list($raw, $field, $max))));
    }

    /** Sparse by discussion. The order of posts carries editorial meaning. */
    public static function replies(mixed $input): array
    {
        $result = [];
        foreach (Input::object($input, 'replies') as $discussion => $posts) {
            $key = Input::id((string) $discussion, 'replies');
            $ids = self::idsList($posts, 'replies/'.$key, ExportPlan::MAX_REFERENCES);
            if ($ids) $result[$key] = $ids;
        }
        ksort($result, SORT_NUMERIC);
        return $result;
    }

    public static function ids(array $selection): array
    {
        $ids = [];
        foreach ($selection['chapters'] as $chapter) {
            foreach ($chapter['entries'] as $item) $ids[] = (int) $item['id'];
        }
        return $ids;
    }

    /** Keep only ancestors of selected entries. Number after pruning so empty groups leave no gaps. */
    public static function compose(array $selection, array $originalTitles): array
    {
        $keep = $chapters = $prefix = $depth = $counters = $titles = [];
        foreach (array_reverse($selection['chapters']) as $chapter) {
            if ($chapter['entries'] || isset($keep[$chapter['id']])) {
                $keep[$chapter['id']] = true;
                if ($chapter['parentId'] !== null) $keep[$chapter['parentId']] = true;
            }
        }
        $mode = $selection['numbering'];
        $serial = 0;
        foreach ($selection['chapters'] as $chapter) {
            $key = $chapter['id'];
            if (!isset($keep[$key])) continue;
            $parent = $chapter['parentId'];
            $depth[$key] = $parent === null ? 0 : $depth[$parent] + 1;
            $base = $prefix[$parent] ?? '';
            $number = '';
            if ($mode === 'chapter' && $chapter['numbered']) {
                $counters[$base] = ($counters[$base] ?? 0) + 1;
                $number = $base.$counters[$base];
            }
            $prefix[$key] = $number === '' ? $base : $number.'.';
            $ids = [];
            foreach ($chapter['entries'] as $item) {
                $id = (int) $item['id'];
                $ids[] = $id;
                $label = '';
                if ($item['numbered'] && $mode !== 'none') {
                    $start = $prefix[$key];
                    if ($mode === 'continuous') {
                        $label = (++$serial).'　';
                    } else {
                        $counters[$start] = ($counters[$start] ?? 0) + 1;
                        $label = $start.$counters[$start].'　';
                    }
                }
                $titles[$id] = $label.($item['title'] !== '' ? $item['title'] : $originalTitles[$id]);
            }
            $chapters[] = array_intersect_key($chapter, ['displayTags'=>true]) + ['id' => $key, 'depth' => $depth[$key], 'number' => $number, 'ids' => $ids,
                'title' => ($number === '' ? '' : $number.'　').$chapter['title']];
        }
        return [$chapters, $titles];
    }
}
