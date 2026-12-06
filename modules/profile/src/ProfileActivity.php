<?php

declare(strict_types=1);

namespace Local\Ext\Profile;

use DOMDocument;
use DOMXPath;
use Flarum\Api\Client;
use Flarum\Http\SlugManager;
use Flarum\User\User;
use Local\Ext\Common\ApiError;

final readonly class ProfileActivity
{
    private const LIMIT = 5;

    public function __construct(private Client $client, private SlugManager $slugs) {}

    public function read(User $author, User $viewer, string $tab): array
    {
        if (!$viewer->can('viewForum') || !User::query()->whereVisibleTo($viewer)->whereKey($author->id)->exists()) {
            throw new ApiError('profile_activity_unavailable', 403);
        }

        $posts = $tab === 'posts';
        $query = [
            'filter' => ['author' => $this->slugs->forResource(User::class)->toSlug($author)],
            'sort' => '-createdAt',
            'page' => ['limit' => self::LIMIT, 'total' => 0],
        ];
        if ($posts) {
            $query['filter']['type'] = 'comment';
            $query['include'] = 'discussion';
            $query['fields'] = [
                'posts' => 'number,createdAt,hiddenAt,contentHtml,renderFailed,discussion',
                'discussions' => 'title,hiddenAt',
            ];
        } else {
            $query['include'] = '';
            $query['fields'] = ['discussions' => 'title,createdAt,commentCount,hiddenAt'];
        }

        $response = $this->client->withActor($viewer)->withQueryParams($query)->get('/'.$tab);
        $status = $response->getStatusCode();
        if ($status !== 200) {
            throw in_array($status, [401, 403, 404], true)
                ? new ApiError('profile_activity_unavailable', 403)
                : new ApiError('profile_activity_load_failed', 502);
        }
        $document = json_decode((string) $response->getBody(), true, 32);
        if (!is_array($document['data'] ?? null) || !array_is_list($document['data'])) {
            throw new ApiError('profile_activity_load_failed', 502);
        }

        return $posts ? self::posts($document) : array_map(self::discussion(...), $document['data']);
    }

    private static function posts(array $document): array
    {
        $discussions = [];
        foreach ($document['included'] ?? [] as $item) {
            if ($item['type'] === 'discussions') {
                $discussions[$item['id']] = $item['attributes'];
            }
        }
        $items = [];
        foreach ($document['data'] as $post) {
            $discussionId = $post['relationships']['discussion']['data']['id'] ?? null;
            if (!isset($discussions[$discussionId]['title'])) {
                continue;
            }
            $discussion = $discussions[$discussionId];
            $attributes = $post['attributes'];
            $hidden = isset($attributes['hiddenAt']) || isset($discussion['hiddenAt']);
            $items[] = [
                'id' => $post['id'],
                'discussionId' => $discussionId,
                'title' => $discussion['title'],
                'number' => $attributes['number'],
                'createdAt' => $attributes['createdAt'],
                'hidden' => $hidden,
                'excerpt' => $hidden || !empty($attributes['renderFailed']) ? '' : self::excerpt($attributes['contentHtml'] ?? ''),
            ];
        }

        return $items;
    }

    private static function discussion(array $item): array
    {
        $attributes = $item['attributes'];
        $hidden = isset($attributes['hiddenAt']);

        return [
            'id' => $item['id'],
            'title' => $attributes['title'],
            'createdAt' => $attributes['createdAt'],
            'hidden' => $hidden,
            'replyCount' => $hidden ? null : max(0, $attributes['commentCount'] - 1),
        ];
    }

    private static function excerpt(string $html): string
    {
        if ($html === '') {
            return '';
        }
        $document = new DOMDocument();
        if (!$document->loadHTML('<meta charset="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return '';
        }
        $nodes = (new DOMXPath($document))->query(<<<'XPATH'
            (//body//text() | //body//*[self::p or self::br or self::li or self::h1 or self::h2 or self::h3])
            [not(ancestor-or-self::*[
                self::blockquote or self::figure or self::script or self::style or self::button or self::details
                or @aria-hidden = 'true' or @data-entry or @data-component
                or contains(concat(' ', normalize-space(@class), ' '), ' ExtMusic-ref ')
                or contains(concat(' ', normalize-space(@class), ' '), ' ExtCanvas-archiveEmbed ')
            ])]
            XPATH);
        $text = '';
        foreach ($nodes as $node) {
            $text .= $node->nodeType === XML_TEXT_NODE ? $node->nodeValue : ' ';
        }

        return mb_strimwidth(trim(preg_replace('/[\s\p{Z}]+/u', ' ', $text) ?? ''), 0, 150, '…');
    }
}
