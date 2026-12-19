<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Local\Ext\Common\Input;
use Local\Ext\Common\ApiError;

/** Publication equality is independent of the preview proof, job identity and edition number. */
final class PublicationContent
{
    public static function hashes(array $manifest): array
    {
        unset($manifest['at'], $manifest['number'], $manifest['catalogueRevision']);
        // A manuscript without an issue date acquires one on first release. Its display label is the printed field.
        unset($manifest['issue']['revision'], $manifest['issue']['period']);
        foreach (['scopeTags','authors'] as $key) if (isset($manifest[$key])) sort($manifest[$key], SORT_NUMERIC);
        foreach (['titles','assets','blockTypes'] as $key) if (isset($manifest[$key])) ksort($manifest[$key]);
        // Arrays carrying order (chapters, bylines, field citations) must not be recursively sorted.
        $ratings = [];
        foreach ($manifest['pages'] as $id => $page) {
            unset($page['head']);
            if (isset($page['bibliography'])) ksort($page['bibliography']);
            foreach ($page['components'] ?? [] as $marker => $value) {
                if (explode('|', (string) $marker, 2)[0] !== 'ratings') continue;
                $ratings[$id][$marker] = $value;
                $page['components'][$marker] = [];
            }
            $manifest['pages'][$id] = $page;
        }
        $hash = hash('sha256', Input::json(['print-v1', $manifest]));
        return ['content_hash' => $hash, 'stats_hash' => hash('sha256', $hash.Input::json($ratings))];
    }

    public static function pin(array $manifest, array $ids, bool $allTypes = false): array
    {
        if (!$ids) return [];
        $pages = array_intersect_key($manifest['pages'], array_flip($ids));
        if (count($pages) !== count($ids)) Input::bad('locked');
        $assets = $targets = [];
        foreach ($pages as $page) {
            if (!$allTypes && $page['head'] === null) Input::bad('locked');
            foreach ($page['refs'] as $ref) $targets[$ref['id']] = true;
            foreach ($page['related'] as $id) $targets[$id] = true;
            foreach ($page['components'] ?? [] as $blocks) {
                foreach ($blocks as $block) if (isset($block['discussion'])) $targets[$block['discussion']] = true;
            }
            $assets += array_intersect_key($manifest['assets'], array_flip($page['assetIds']));
        }
        // Keep the original visibility dependencies even if a link later disappears.
        $titles = array_intersect_key($manifest['titles'], $targets);
        return compact('pages', 'assets', 'titles') + array_intersect_key($manifest, array_flip(['scopeTags','authors']));
    }

    public static function restore(array $manifest, array $pins): array
    {
        foreach ($pins['pages'] as $id => $page) {
            if (!isset($manifest['pages'][$id])) throw new ApiError('publication_review_required');
            foreach (['title','recommendation','editor'] as $field) {
                if (isset($manifest['pages'][$id][$field])) $page[$field] = $manifest['pages'][$id][$field];
                else unset($page[$field]);
            }
            $manifest['pages'][$id] = $page;
        }
        $used = [];
        foreach ($manifest['pages'] as $page) $used += array_flip($page['assetIds']);
        $manifest['assets'] = array_intersect_key($pins['assets'] + $manifest['assets'], $used);
        $manifest['titles'] = $pins['titles'] + $manifest['titles'];
        foreach (['authors','scopeTags'] as $key) {
            $manifest[$key] = array_values(array_unique([...$manifest[$key], ...$pins[$key]]));
        }
        if (count($manifest['assets']) > 150 || array_sum(array_column($manifest['assets'], 'bytes')) > 64 * 1024 * 1024
            || count($manifest['titles']) > ExportPlan::MAX_REFERENCES || strlen(Input::json($manifest)) > ExportPlan::MAX_SOURCE_BYTES) {
            throw new ApiError('export_scope_too_large', 422);
        }
        return $manifest;
    }

    public static function basis(array $manifest): array
    {
        $review = [];
        foreach ($manifest['pages'] as $id => $page) {
            if ($page['head'] !== null) continue;
            $files = array_intersect_key($manifest['assets'], array_flip($page['assetIds']));
            $review[$id] = hash('sha256', Input::json([$page, $files]));
        }
        return ['review' => $review, 'ids' => array_keys($manifest['pages']), 'links' => array_keys($manifest['titles'])];
    }
}
