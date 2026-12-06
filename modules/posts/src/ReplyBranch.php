<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\Api\Client;
use Flarum\Api\Context;
use Flarum\Discussion\Discussion;
use Flarum\Http\RequestUtil;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\User\User;
use Illuminate\Database\Eloquent\Builder;
use Laminas\Diactoros\Response\JsonResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class ReplyBranch implements RequestHandlerInterface
{
    private const PAGE_SIZE = 20;

    public function __construct(private readonly Client $api) {}

    /** @param iterable<Post> $posts */
    public static function addVisibility(Context $context, iterable $posts): void
    {
        $ids = [];
        $parents = [];
        $comments = [];
        foreach ($posts as $post) {
            if ($post instanceof CommentPost && $post->hidden_at === null) {
                $comments[] = $post;
                $ids[] = $post->id;
                if ($post->ext_parent_post_id !== null) {
                    $parents[] = $post->ext_parent_post_id;
                }
            }
        }
        if ($ids === []) {
            return;
        }

        $visible = self::visibleComments($context->getActor());
        $branches = (clone $visible)->whereIn('posts.ext_parent_post_id', $ids)
            ->distinct()->pluck('posts.ext_parent_post_id')->flip();
        $visibleParents = $parents === [] ? [] : $visible->whereIn('posts.id', array_unique($parents))
            ->pluck('posts.id')->flip()->all();
        foreach ($comments as $post) {
            $post->setAttribute('ext_has_visible_nested_replies', $branches->has($post->id));
            if ($post->ext_parent_post_id !== null) {
                $post->setAttribute('ext_nested_parent_visible', isset($visibleParents[$post->ext_parent_post_id]));
            }
        }
    }

    private static function visibleComments(User $actor, ?Discussion $discussion = null): Builder
    {
        $query = Post::query()->whereNull('posts.hidden_at')->where('posts.type', 'comment');

        return $discussion === null ? $query->whereVisibleTo($actor) : $query
            ->where('posts.discussion_id', $discussion->id)
            ->whereVisibleToInDiscussion($actor, $discussion);
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $actor = RequestUtil::getActor($request);
        $id = (int) $request->getAttribute('routeParameters')['id'];
        $parent = Post::query()->whereVisibleTo($actor)->whereNull('hidden_at')->findOrFail($id);
        $params = $request->getQueryParams();
        $after = max(0, (int) ($params['after'] ?? 0));
        $before = max(0, (int) ($params['before'] ?? 0));
        $near = max(0, (int) ($params['near'] ?? 0));
        $native = ($params['format'] ?? null) === 'posts';
        $idsOnly = $native || ($params['ids'] ?? null) === '1';
        $query = self::visibleComments($actor, $parent->discussion)
            ->where('ext_parent_post_id', $parent->id)
            ->limit(self::PAGE_SIZE + 1);
        $read = static fn (Builder $window) => $idsOnly ? $window->get(['id', 'number']) : $window->with('user')->get();
        $moreBefore = $moreAfter = false;
        if ($near > 0) {
            $older = $read((clone $query)->where('number', '<', $near)->orderByDesc('number'));
            $newer = $read($query->where('number', '>=', $near)->orderBy('number'));
            $left = min($older->count(), max(intdiv(self::PAGE_SIZE, 2), self::PAGE_SIZE - $newer->count()));
            $right = self::PAGE_SIZE - $left;
            $rows = $older->take($left)->reverse()->concat($newer->take($right));
            $moreBefore = $older->count() > $left;
            $moreAfter = $newer->count() > $right;
        } elseif ($before > 0) {
            $older = $read($query->where('number', '<', $before)->orderByDesc('number'));
            $rows = $older->take(self::PAGE_SIZE)->reverse();
            $moreBefore = $older->count() > self::PAGE_SIZE;
        } else {
            $newer = $read($query->where('number', '>', $after)->orderBy('number'));
            $rows = $newer->take(self::PAGE_SIZE);
            $moreAfter = $newer->count() > self::PAGE_SIZE;
        }

        $page = [
            'next' => $moreAfter ? (int) $rows->last()->number : null,
            'previous' => $moreBefore ? (int) $rows->first()->number : null,
        ];
        if ($native) {
            return $this->nativePage($request, $rows->pluck('id')->all(), $page);
        }

        $items = $rows->map(static function (Post $reply) use ($idsOnly, $request): array {
            $item = ['id' => (int) $reply->id, 'number' => (int) $reply->number];
            if (!$idsOnly && $reply instanceof CommentPost) {
                $item['author'] = $reply->user?->display_name;
                $item['html'] = $reply->formatContent($request);
            }

            return $item;
        })->values();

        $result = [
            'items' => $items->all(),
            'next' => $page['next'],
        ];
        if ($before > 0 || $near > 0) {
            $result['previous'] = $page['previous'];
        }

        return new JsonResponse($result, 200, ['Cache-Control' => 'private, no-store']);
    }

    private function nativePage(ServerRequestInterface $request, array $ids, array $page): ResponseInterface
    {
        $headers = ['Cache-Control' => 'private, no-store', 'Content-Type' => 'application/vnd.api+json'];
        $document = (object) ['data' => [], 'included' => []];
        if ($ids !== []) {
            $response = $this->api->withoutErrorHandling()->withParentRequest($request)
                ->withQueryParams([
                    'filter' => ['id' => implode(',', $ids)],
                    'page' => ['limit' => count($ids), 'total' => 0],
                ])->get('/posts');
            if ($response->getStatusCode() !== 200) {
                return $response->withHeader('Cache-Control', $headers['Cache-Control']);
            }
            $document = json_decode((string) $response->getBody(), false, 512, JSON_THROW_ON_ERROR);
        }
        $document->meta = (object) ($document->meta ?? []);
        $document->meta->extReplyBranch = $page;

        return new JsonResponse($document, 200, $headers);
    }
}
