<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\Discussion\Discussion;
use Flarum\User\User;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Wiki\Registry;

final readonly class PrintComponents
{
    public function __construct(private Registry $registry) {}

    public function collect(array &$groups, Discussion $entry, ?array $type, string $marker): void
    {
        [$key, $arguments] = array_pad(explode('|', $marker, 2), 2, '');
        $version = ($type['components'] ?? Registry::COMMON_COMPONENTS)[$key] ?? null;
        $component = $version === null ? null : $this->registry->find('components', $key, $version);
        if (!($component['provider'] ?? null) instanceof PrintableWikiComponent) return;
        $params = [];
        foreach (array_filter(explode('|', $arguments)) as $arg) {
            [$name, $value] = array_pad(explode('=', $arg, 2), 2, '');
            $params[$name] = $value;
        }
        try {
            $params = Input::schema($params, $component['definition']['paramsSchema'], 'params');
        } catch (ApiError) {
            return;
        }
        $group = $key.'@'.$version;
        $requestKey = $entry->id.'|'.$marker;
        $groups[$group]['provider'] = $component['provider'];
        $groups[$group]['requests'][$requestKey] = compact('entry', 'marker', 'params', 'requestKey');
    }

    public function freeze(User $actor, array $groups, array &$pages, array &$assets, array &$sources): void
    {
        foreach ($groups as $group) {
            $requests = $group['requests'];
            $results = $group['provider']->printMany($actor, array_values($requests));
            foreach ($requests as $key => $request) {
                $result = $results[$key] ?? null;
                if ($result === null) continue;
                $page = &$pages[$request['entry']->id];
                $blocks = Input::list($result['blocks'] ?? null, 'blocks', 256);
                foreach (Input::list($result['sources'] ?? [], 'sources', ExportPlan::MAX_REFERENCES) as $source) {
                    $sources[(int) Input::id((string) $source, 'source')] = true;
                }
                foreach ($blocks as $block) {
                    if (isset($block['discussion'])) $sources[(int) Input::id((string) $block['discussion'], 'discussion')] = true;
                    if (isset($block['image'])) {
                        if (!is_string($block['image']) || !preg_match('/^[0-9a-f]{32}$/D', $block['image'])) Input::bad('image');
                        $assets[$block['image']] = true;
                        $page['assetIds'][] = $block['image'];
                    }
                }
                $page['components'][$request['marker']] = $blocks;
                unset($page);
            }
        }
    }
}
