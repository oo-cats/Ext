<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Local\Ext\Common\Input;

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

    /** Keep the editorial choice and the published body independent of reply order. */
    public static function article(array $page): array
    {
        $page['assetIds'] = $page['mainAssetIds'];
        unset($page['replies'], $page['mainAssetIds']);
        return $page;
    }

    private static function digest(array $source, array $manifest): string
    {
        $files = [];
        foreach ($source['assetIds'] as $id) $files[$id] = $manifest['assets'][$id] ?? null;
        foreach ($source['borrowed'] ?? [] as $id => $fields) {
            $target = $manifest['pages'][$id] ?? [];
            if (isset($fields['title'])) $source['borrowed'][$id]['title'] = $target['title'] ?? $manifest['titles'][$id] ?? null;
            if (isset($fields['summary'])) $source['borrowed'][$id]['summary'] = $target['info']['summary'] ?? '';
        }
        return hash('sha256', Input::json([$source, $files]));
    }

    public static function basis(array $manifest): array
    {
        $review = $replies = [];
        foreach ($manifest['pages'] as $id => $page) {
            if ($page['head'] === null) {
                $review[$id] = self::digest(self::article($page), $manifest);
            }
            // Preserve list order even when a JSON column canonicalizes object keys.
            foreach ($page['replies'] as $reply) {
                $replies[$id][] = [$reply['post'], self::digest($reply, $manifest)];
            }
        }
        ksort($replies, SORT_NUMERIC);
        return compact('review', 'replies');
    }

    /** Both workers check the final proof. Only a matching automatic plan returns null. */
    public static function reviewReason(array $schedule, array $actual, bool $guest): ?string
    {
        if (($schedule['approval'] ?? null) !== 'auto') return 'manual';
        if (!$guest && $schedule['publicOnly']) return 'audience';
        $approved = $schedule['approvedContent'] ?? null;
        if (!$approved || !isset($approved['replies'], $approved['review'])) return 'unconfirmed';
        if ($approved['replies'] !== $actual['replies']) return 'replies';
        if ($schedule['target'] !== 'new' && !$schedule['follow'] && $approved['review'] != $actual['review']) {
            return 'articles';
        }
        return null;
    }
}
