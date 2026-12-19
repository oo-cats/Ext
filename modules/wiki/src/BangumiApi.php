<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\User\User;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Common\Api;
use Local\Ext\Common\Input;

final class BangumiApi extends Api
{
    public function __construct(private readonly Bangumi $bangumi, private readonly Preview $preview,
        private readonly SearchTerms $terms) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        Input::fields($query, []);
        Input::fields($body, ['q', 'kind', 'page', 'entryId', 'proposalId', 'expectedCandidateId', 'tagIds', 'title', 'content'], ['q', 'kind']);
        [, $category, $type] = $this->preview->context($actor, $body);
        $q = trim(Input::text($body['q'], 'q', 300));
        $kind = $body['kind'];
        if (!in_array($kind, ['subject', 'character'], true)) {
            Input::bad('kind');
        }
        $source = Bangumi::parseLookup($q, $kind);
        if ($source === null) {
            if (($route['action'] ?? '') === 'preview') {
                Input::bad('q', 'bangumi_invalid_source');
            }
            $keyword = Input::text($q, 'q', 100);
            return $this->response($this->bangumi->search($kind, $keyword,
                Input::integer($body['page'] ?? 0, 'page', 0, 19), (string) $actor->id));
        }
        $content = Input::text($body['content'] ?? '', 'content', 63000, true);
        $values = Metadata::read($content) ?? [];
        Input::fields($values, Metadata::FIELDS);
        $proposal = Bangumi::proposal($source['kind'], $this->bangumi->detail($source, (string) $actor->id));
        $title = trim(Input::text($body['title'] ?? '', 'title', 200, true));
        $patch = $proposal['patch'];
        $display = $this->changes($values, $patch, $type, $title === '' ? $proposal['item']['title'] : $title);

        $primary = array_column(KeywordTags::read(['tags' => $proposal['metaTags']]), null, 'key');
        $alternative = array_column(KeywordTags::read(['tags' => $proposal['userTags']]), null, 'key');
        $scope = WikiPost::browsableDiscussions($actor);
        if ($category !== null) {
            $scope->whereHas('tags', static fn ($tags) => $tags->where('tags.id', $category['id']));
        }
        $known = $this->terms->existingTags($scope, array_keys($alternative));

        return $this->response(['item' => $proposal['item'], 'url' => 'https://bgm.tv/'.$source['kind'].'/'.$source['id'], 'patch' => $patch,
            'changes' => $display, 'referenceSummary' => $proposal['referenceSummary'],
            'suggestedTags' => array_values($primary), 'otherTags' => array_values(array_intersect_key($alternative, $known))]);
    }

    private function changes(array $values, array $patch, array $type, string $title): array
    {
        $schema = $type['fieldSchema'];
        $after = Preview::merge($values, $patch, $schema, $title);
        $before = $values['extra'] ?? [];
        $afterExtra = $after['extra'] ?? [];
        $added = [];
        $kept = [];
        foreach ($patch['extra'] as $key => $value) {
            if (!isset($schema['properties'][$key]) || !array_key_exists($key, $afterExtra)) {
                continue;
            }
            $label = $schema['properties'][$key]['title'] ?? $key;
            if (array_key_exists($key, $before) && $before[$key] === $afterExtra[$key]) {
                $kept[] = $label;
            } else {
                $added[] = ['label' => $label, 'value' => $value];
            }
        }

        return ['added' => $added, 'kept' => $kept, 'aliases' => array_values(array_diff($after['aliases'] ?? [], $values['aliases'] ?? [])),
            'existingTags' => array_column(KeywordTags::read($values), 'key')];
    }
}
