<?php

declare(strict_types=1);

namespace Local\Ext\Style;

use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Common\Tokens;
use Local\Ext\Posts\Documents\Types;
use Local\Ext\Posts\PostThemeTarget;

final class StyleApi extends Api
{
    public function __construct(private readonly Styles $styles, private readonly Tokens $tokens,
        private readonly Types $types, private readonly StyleTargets $targets) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        $actor->assertCan('viewForum');
        $id = isset($route['id']) ? Input::id($route['id'], 'id') : null;
        $resource = $route['resource'];
        if ($resource === 'for-sale') {
            self::authorize($actor, 'shop.manage');
            Input::fields($query, $id === null ? ['targetKey', 'targetVersion', 'q', 'cursor', 'limit'] : []);
            $key = isset($query['targetKey']) ? Input::typeKey($query['targetKey'], 'targetKey') : null;
            $version = isset($query['targetVersion'])
                ? Input::integer((int) Input::id($query['targetVersion'], 'targetVersion'), 'targetVersion') : null;
            if ($version !== null && $key === null) {
                Input::bad('targetKey', 'required_field');
            }
            if ($key !== null && $this->targets->find($key, $version) === null) {
                Input::bad('targetKey');
            }
            [$options, $next] = $this->styles->forSale($actor, $key, $id, $query, $this->tokens, $version);

            return $id === null ? $this->response($options, meta: ['nextCursor' => $next])
                : $this->response($options[0] ?? throw new ApiError('style_not_found', 404));
        }
        if ($resource === 'available') {
            self::authorize($actor);
            Input::fields($query, ['targetKey']);
            $key = isset($query['targetKey']) ? Input::typeKey($query['targetKey'], 'targetKey') : null;
            if ($key !== null && $this->targets->find($key) === null) {
                Input::bad('targetKey');
            }

            return $this->response($this->styles->options($actor, target: $key));
        }
        Input::fields($query, $resource === 'designs' && $method === 'GET' && $id === null ? ['summary', 'state', 'type', 'q', 'cursor', 'limit'] : []);
        if ($resource === 'targets') {
            $targets = $older = [];
            foreach ($this->targets->all(allVersions: true) as $target) {
                if (isset($targets[$target['key']])) {
                    $older[] = $target;
                } else {
                    $targets[$target['key']] = $target;
                }
            }
            return $this->response(array_values($targets), meta: [
                'devices' => StyleSheet::DEVICES, 'sectors' => StyleSheet::SECTORS,
                'showcaseColors' => ['limit' => ShowcaseColors::LIMIT, 'effects' => ShowcaseColors::EFFECTS],
                'showcaseTemplateVersions' => $older,
                'postThemeTypes' => PostThemeTarget::variantTypes($this->types),
            ]);
        }
        if ($resource === 'versions') {
            self::authorize($actor);

            return $this->response($this->styles->usable($actor, [$id])[$id] ?? throw new ApiError('style_not_found', 404));
        }
        self::authorize($actor, 'styles.design');
        $action = $route['action'] ?? null;
        if ($action === 'archive' || $method === 'DELETE') {
            Input::fields($body, $method === 'DELETE' ? ['revision'] : ['revision', 'archived'],
                $method === 'DELETE' ? ['revision'] : ['revision', 'archived']);
            $revision = Input::integer($body['revision'], 'revision');
            if ($method === 'DELETE') {
                $this->styles->delete($actor, $id, $revision);

                return $this->response(null);
            }
            return $this->response($this->styles->setArchived($actor, $id, $revision, Input::flag($body['archived'], 'archived')));
        }
        if ($action === 'publications') {
            Input::fields($body, ['revision', 'publishImage'], ['revision']);
            $publishImage = $body['publishImage'] ?? false;
            if (!is_bool($publishImage)) {
                Input::bad('publishImage');
            }

            return $this->response($this->styles->publish($actor, $id, Input::integer($body['revision'], 'revision'), $publishImage));
        }
        if ($method === 'GET') {
            if ($id !== null) {
                return $this->response(Styles::draft($this->styles->design($actor, $id)));
            }
            [$items, $next] = $this->styles->designs($actor, $query, $this->tokens);
            return $this->response($items, meta: ['nextCursor' => $next]);
        }
        Input::fields($body, $id === null ? Design::FIELDS : [...Design::FIELDS, 'revision'], ['name', 'targetKey']);
        $version = isset($body['targetVersion']) ? Input::integer($body['targetVersion'], 'targetVersion') : null;
        $target = $this->targets->find(Input::typeKey($body['targetKey'], 'targetKey'), $version)
            ?? Input::bad('targetKey', 'style_unavailable');
        $design = Design::normalize($body, $target);
        if ($resource === 'preview') {
            return $this->response($this->styles->preview($actor, $design));
        }
        return $this->response($this->styles->save($actor, $id, $id === null ? 0 : Input::integer($body['revision'] ?? null, 'revision'), $design),
            $id === null ? 201 : 200);
    }
}
