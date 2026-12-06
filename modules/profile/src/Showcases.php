<?php

declare(strict_types=1);

namespace Local\Ext\Profile;

use DOMDocument;
use DOMXPath;
use Flarum\Post\CommentPost;
use Flarum\Post\Post;
use Flarum\User\User;
use Local\Ext\Canvas\Showcase as Canvas;
use Local\Ext\Music\Playlist;
use Local\Ext\Tasks\Achievements;
use Local\Ext\Wiki\Collection;
use Local\Ext\Wiki\WikiApi;
use Local\Ext\Wiki\WikiTags;

final readonly class Showcases
{
    public const PAGE_SIZE = 25;

    public function __construct(private WikiApi $wiki, private Achievements $achievements, private Playlist $music,
        private Canvas $canvas, private Collection $collections) {}

    public function options(User $actor, string $type, string $scope, string $search, int $offset): array
    {
        if ($type === 'ownPosts') {
            return $this->ownPostOptions($actor, $scope, $search, $offset);
        }

        $limit = self::PAGE_SIZE + 1;
        $rows = match ($type) {
            'recent' => $this->posts($actor, null, null, $scope, $limit, $search, $offset),
            'wiki' => $this->wiki->showcaseCards($actor, null, $search, limit: $limit, offset: $offset),
            Templates::ANIME_GRID => $this->wiki->showcaseCards($actor, null, $search, WikiTags::ANIME_SLUG, $limit, $offset),
            'achievements' => $this->achievements->showcaseCards($actor, (int) $actor->id, null, $limit, $search, $offset),
            'music' => $this->music->showcaseCards($actor, null, $search, $limit, $offset),
            'canvas' => $this->canvas->archives($actor, null, $search, $limit, $offset),
        };

        return [array_slice($rows, 0, self::PAGE_SIZE), count($rows) > self::PAGE_SIZE];
    }

    public function ownPostOptions(User $actor, string $scope, string $search, int $offset): array
    {
        $limit = self::PAGE_SIZE;
        $rows = $this->ownPostQuery($actor, (int) $actor->id, $search)
            ->when($scope === 'topics', static fn ($q) => $q->where('posts.number', 1))
            ->when($scope === 'replies', static fn ($q) => $q->where('posts.number', '>', 1))
            ->orderByDesc('posts.created_at')->orderByDesc('posts.id')
            ->offset($offset)->limit($limit + 1)->get(['posts.id', 'posts.number', 'posts.discussion_id']);

        return [$rows->take($limit)->map(self::postChoice(...))->values()->all(), $rows->count() > $limit];
    }

    public function ownPostChoices(User $viewer, int $owner, array $ids, bool $titles = false): array
    {
        if ($ids === []) {
            return [];
        }

        $query = $this->ownPostQuery($viewer, $owner)->whereKey($ids);
        return $titles
            ? $query->get(['posts.id', 'posts.number', 'posts.discussion_id'])
                ->mapWithKeys(static fn ($post) => [$post->id => self::postChoice($post)])->all()
            : $query->pluck('posts.number', 'posts.id')->all();
    }

    private function ownPostQuery(User $viewer, int $owner, string $search = '')
    {
        return $this->postQuery($viewer, $search)->where('posts.user_id', $owner);
    }

    private static function postChoice(Post $post): array
    {
        return ['id' => (string) $post->id, 'discussionId' => (string) $post->discussion_id,
            'number' => (int) $post->number, 'title' => $post->discussion?->title ?? '帖子'];
    }

    public function project(array $cards, User $viewer, int $owner): array
    {
        $ids = $limits = $collectionLimits = [];
        foreach ($cards as $card) {
            $type = $card['type'];
            if ($type === Templates::CUSTOM_TYPE) {
                continue;
            }
            $config = $card['config'];
            if ($type === Templates::ANIME_GRID) {
                foreach ($config['slots'] as $slot) {
                    if (isset($slot['id'])) {
                        $ids['wiki'][] = $slot['id'];
                    }
                }
                continue;
            }
            if ($type === Templates::WIKI_COLLECTION) {
                $scope = $config['scope'];
                $collectionLimits[$scope] = max($collectionLimits[$scope] ?? 0, $config['count']);
                continue;
            }
            $selected = $config['ids'] ?? [];
            if ($selected !== [] && ($config['source'] ?? 'selected') === 'selected') {
                $ids[$type] ??= [];
                array_push($ids[$type], ...$selected);
            } elseif (($config['source'] ?? 'recent') === 'recent' && in_array($type, ['recent', 'achievements', 'canvas'], true)) {
                $group = $type.':'.($config['scope'] ?? 'all');
                $limits[$group] = max($limits[$group] ?? 0, $config['count'] ?? 4);
            }
        }
        $collectionIds = $this->collections->showcaseIds($viewer, $owner, $collectionLimits);
        foreach ($collectionIds as $matching) {
            if ($matching !== []) {
                $ids['wiki'] ??= [];
                array_push($ids['wiki'], ...$matching);
            }
        }
        $selected = [];
        foreach ($ids as $type => $keys) {
            $keys = array_values(array_unique($keys));
            $selected[$type] = array_column(match ($type) {
                'recent' => $this->posts($viewer, null, $keys, 'all', 0),
                'wiki' => $this->wiki->showcaseCards($viewer, $keys),
                'achievements' => $this->achievements->showcaseCards($viewer, $owner, $keys, 0),
                'music' => $this->music->showcaseCards($viewer, $keys),
                'canvas' => $this->canvas->archives($viewer, $keys),
            }, null, 'id');
        }
        $recent = [];
        foreach ($limits as $key => $max) {
            [$type, $scope] = explode(':', $key);
            $recent[$key] = match ($type) {
                'recent' => $this->posts($viewer, $owner, null, $scope, $max),
                'achievements' => $this->achievements->showcaseCards($viewer, $owner, null, $max),
                'canvas' => $this->canvas->layers($viewer, $owner, $max),
            };
        }
        foreach ($cards as &$card) {
            $type = $card['type'];
            $card['templateKey'] = Templates::template($card);
            if ($type === Templates::ANIME_GRID) {
                $card['items'] = [];
                foreach ($card['config']['slots'] as $index => $slot) {
                    $item = $selected['wiki'][$slot['id'] ?? ''] ?? null;
                    if (($item['categorySlug'] ?? null) === WikiTags::ANIME_SLUG) {
                        $card['items'][] = ['id' => $item['id'], 'title' => $item['title'], 'image' => $item['image'], 'slot' => $index];
                    }
                }
            } elseif ($type === Templates::WIKI_COLLECTION) {
                $scope = $card['config']['scope'];
                $limit = $card['config']['count'];
                $card['items'] = [];
                foreach ($collectionIds[$scope] as $id) {
                    $item = $selected['wiki'][$id] ?? null;
                    if ($item === null || ($scope !== Collection::FAVORITES && $item['categorySlug'] === WikiTags::CHARACTER_SLUG)) {
                        continue;
                    }
                    $card['items'][] = ['id' => $item['id'], 'title' => $item['title'], 'image' => $item['image'], 'meta' => $item['meta']];
                    if (count($card['items']) === $limit) {
                        break;
                    }
                }
            } elseif (!in_array($type, ['bio', 'gallery', Templates::CUSTOM_TYPE], true)) {
                $config = $card['config'];
                $card['items'] = (($config['source'] ?? (isset($config['ids']) ? 'selected' : 'recent')) === 'selected')
                    ? array_values(array_filter(array_map(static fn ($key) => $selected[$type][$key] ?? null, $config['ids'] ?? [])))
                    : array_slice($recent[$type.':'.($config['scope'] ?? 'all')] ?? [], 0, $config['count'] ?? 4);
                if ($type === 'recent') {
                    $card['posts'] = $card['items'];
                }
            }
        }
        unset($card);
        return $cards;
    }

    private function posts(User $viewer, ?int $owner, ?array $ids, string $scope, int $limit, string $search = '', int $offset = 0): array
    {
        $query = $this->postQuery($viewer, $search)->with(['user' => static fn ($user) => $user->whereVisibleTo($viewer)]);
        if ($ids !== null) {
            $query->whereKey($ids);
        } else {
            $query->when($owner !== null, static fn ($q) => $q->where('posts.user_id', $owner))
                ->when($scope === 'topics', static fn ($q) => $q->where('posts.number', 1))
                ->when($scope === 'replies', static fn ($q) => $q->where('posts.number', '>', 1))
                ->orderByDesc('posts.created_at')->orderByDesc('posts.id')->offset($offset)->limit($limit);
        }

        return $query->get(['posts.id', 'posts.discussion_id', 'posts.user_id', 'posts.number', 'posts.type', 'posts.content', 'posts.created_at'])
            ->filter(static fn (Post $post) => $post->discussion !== null)
            ->map(static fn (Post $post) => ['id' => (string) $post->id, 'discussionId' => (string) $post->discussion_id,
                'title' => $post->discussion->title, 'number' => (int) $post->number, 'time' => $post->created_at->toISOString(),
                'author' => $post->user?->display_name, 'description' => self::excerpt((string) $post->parsed_content)])
            ->values()->all();
    }

    private function postQuery(User $viewer, string $search)
    {
        return Post::query()->whereVisibleTo($viewer)->where('posts.type', CommentPost::$type)->whereNull('posts.hidden_at')
            ->whereHas('discussion', static fn ($q) => $q->whereVisibleTo($viewer)->whereNull('discussions.hidden_at')
                ->when($search !== '', static fn ($d) => $d->where('title', 'like', '%'.addcslashes($search, '\\%_').'%')))
            ->with('discussion:id,title');
    }

    private static function excerpt(string $content): string
    {
        $text = $content;
        if (str_starts_with($content, '<')) {
            $document = new DOMDocument();
            if (!$document->loadXML($content, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $document->doctype !== null) {
                return '';
            }
            // The formatter retains editing delimiters and the source of embeds in its XML.
            $nodes = (new DOMXPath($document))->query(<<<'XPATH'
                (//text() | //p | //br | //LI | //H1 | //H2 | //H3 | //H4 | //H5 | //H6)
                [not(ancestor-or-self::*[
                    self::s or self::e or self::i or self::QUOTE or self::IMG
                    or self::POSTMENTION or self::USERMENTION or self::GROUPMENTION or self::TAGMENTION
                    or (starts-with(name(), 'EXT') and not(self::EXTFONT or self::EXTSIZE))
                ])]
                XPATH);
            $text = '';
            foreach ($nodes as $node) {
                $text .= $node->nodeType === XML_TEXT_NODE ? $node->nodeValue : "\n";
            }
        }

        // Posts already stored with a plain-text formatter can still contain literal component markers.
        $text = preg_replace([
            '~\[\[(?:music|wiki|canvas):[^\r\n]*?\]\](?:\{[^{}\r\n]*\})?~iu',
            '~\{\{(?:music\.tracklist|infobox|cover|tags|related|ratings|backlinks|bounty)(?:\|[^{}\r\n]*)?\}\}(?:\{[^{}\r\n]*\})?~iu',
            '~(?<!\w)@["“][^"\r\n”]+["”]#(?:p|g)?\d+\b~u',
            '~^[ \t]{0,3}(?:#{1,6}[ \t]+|>[ \t]*|\[indent\]|\[toc\*?\][ \t]*$)~imu',
            '~[\s\p{Z}]+~u',
        ], ' ', $text) ?? '';

        return mb_strimwidth(trim($text), 0, 150, '…');
    }
}
