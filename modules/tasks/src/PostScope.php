<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use Flarum\Discussion\Discussion;
use Flarum\Extension\ExtensionManager;
use Flarum\Tags\Tag;
use Flarum\User\Guest;
use Illuminate\Database\Query\Builder;
use Local\Ext\Common\Input;
use Local\Ext\Wiki\WikiPost;

final readonly class PostScope
{
    public function __construct(private ExtensionManager $extensions) {}

    public static function fields(): array
    {
        $id = ['type' => 'string', 'maxLength' => 19];

        return ['scope' => ['enum' => ['forum', 'tags', 'discussion'], 'default' => 'forum'],
            'tagIds' => ['type' => 'array', 'maxItems' => 16, 'items' => $id],
            'tagMatch' => ['enum' => ['any', 'all']], 'discussionId' => $id];
    }

    public static function normalize(array $params): array
    {
        $scope = ['scope' => $params['scope']];
        if ($params['scope'] === 'tags') {
            if (empty($params['tagIds'])) {
                Input::bad('condition/tagIds', 'required_field');
            }
            $tagIds = array_unique(array_map(static fn ($id) => Input::id($id, 'condition/tagIds'), $params['tagIds']));
            sort($tagIds, SORT_STRING);
            $scope['tagIds'] = $tagIds;
            $scope['tagMatch'] = $params['tagMatch'] ?? 'any';
        }
        if ($params['scope'] === 'discussion') {
            $scope['discussionId'] = Input::id($params['discussionId'] ?? null, 'condition/discussionId');
        }

        return $scope;
    }

    public function query(array $params): ?Builder
    {
        $guest = new Guest();
        $posts = WikiPost::publishedPosts($guest)->join('discussions', 'discussions.id', '=', 'posts.discussion_id')
            ->whereNull('discussions.hidden_at')->where('discussions.is_private', false)->where('posts.is_private', false)->toBase();
        if ($params['scope'] === 'discussion') {
            $visible = Discussion::query()->whereVisibleTo($guest)->whereNull('discussions.hidden_at')
                ->where('discussions.is_private', false)->whereKey($params['discussionId'])->exists();

            return $visible ? $posts->where('posts.discussion_id', $params['discussionId']) : null;
        }
        if ($params['scope'] === 'tags') {
            if (!$this->extensions->isEnabled('flarum-tags')
                || Tag::query()->whereVisibleTo($guest)->whereIn('tags.id', $params['tagIds'])->count() !== count($params['tagIds'])) {
                return null;
            }
            // Matching several tags must never produce several rows for the same post.
            $sets = $params['tagMatch'] === 'all' ? array_chunk($params['tagIds'], 1) : [$params['tagIds']];
            foreach ($sets as $tagIds) {
                $posts->whereExists(static fn (Builder $query) => $query->selectRaw('1')->from('discussion_tag')
                    ->whereColumn('discussion_tag.discussion_id', 'posts.discussion_id')->whereIn('discussion_tag.tag_id', $tagIds));
            }
        }

        return $posts;
    }
}
