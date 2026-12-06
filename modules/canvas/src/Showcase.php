<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

use Flarum\Http\UrlGenerator;
use Flarum\Post\CommentPost;
use Flarum\User\User;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final readonly class Showcase
{
    public function __construct(private Board $boards, private Periods $periods, private UrlGenerator $url) {}

    public function layers(User $viewer, int $owner, int $max): array
    {
        if (!$viewer->hasPermission('viewForum') || $max < 1) {
            return [];
        }

        $grammar = $this->boards->db->getQueryGrammar();
        $manifest = $grammar->wrap('r.manifest');
        $layerId = $grammar->wrap('l.id');
        // The head can contain work awaiting publication. Match the layer against the rendered manifest.
        $rows = $this->boards->table('layers as l')
            ->join('ext_canvas_boards as b', static fn ($join) => $join->on('b.id', '=', 'l.board_id')
                ->on('b.current_period_id', '=', 'l.period_id'))
            ->join('ext_canvas_board_revisions as r', static fn ($join) => $join->on('r.board_id', '=', 'b.id')
                ->on('r.revision', '=', 'b.visible_revision')->on('r.period_id', '=', 'b.current_period_id'))
            ->where('l.author_id', $owner)->whereNotNull('l.first_published_at')->whereNotNull('l.active_revision')
            ->where('b.settings->enabled', true)->whereRaw("JSON_CONTAINS($manifest, JSON_OBJECT('layerId', CAST($layerId AS CHAR)))")
            ->orderByDesc('l.first_published_at')->orderByDesc('l.id')->limit($max)
            ->get(['l.id', 'l.board_id', 'l.first_published_at', 'r.settings']);

        $api = $this->url->to('api');
        return $rows->map(static function ($layer) use ($api): array {
            $settings = Input::decode($layer->settings);
            $base = 'ext/canvas/boards/'.$layer->board_id.'/view/layers/'.$layer->id.'/';
            $thumbnail = $api->path($base.'thumb');
            return ['id' => (string) $layer->id, 'title' => $settings['title'], 'meta' => '图层 #'.$layer->id,
                'time' => Input::iso($layer->first_published_at), 'image' => $thumbnail, 'thumbnail' => $thumbnail,
                'fullImage' => $api->path($base.'raster'), 'width' => $settings['width'], 'height' => $settings['height']];
        })->all();
    }

    public function archives(User $viewer, ?array $ids, string $search = '', int $limit = 25, int $offset = 0): array
    {
        $posts = CommentPost::query()->whereVisibleTo($viewer)->whereNull('posts.hidden_at')
            ->whereHas('discussion', static fn ($d) => $d->whereVisibleTo($viewer)->whereNull('discussions.hidden_at')
                ->when($search !== '', static fn ($q) => $q->where('title', 'like', '%'.addcslashes($search, '\\%_').'%')))
            ->where('posts.content', 'like', '%<EXTCANVASARCHIVE%')->with('discussion:id,title')
            ->select('posts.id', 'posts.type', 'posts.discussion_id', 'posts.number', 'posts.content');
        $rows = $ids === null ? $posts->lazyByIdDesc(50, 'posts.id', 'id') : $posts->whereKey($ids)->get();
        $api = $this->url->to('api');
        $archives = [];
        $items = [];
        foreach ($rows as $post) {
            if ($post->discussion === null) {
                continue;
            }
            foreach (array_keys(ArchiveMarkup::references($post->parsed_content)) as $pair) {
                [$boardId, $periodId] = explode(':', $pair);
                if (!array_key_exists($pair, $archives)) {
                    $archives[$pair] = $this->archive($viewer, $boardId, $periodId);
                }
                $summary = $archives[$pair];
                if ($summary === null) {
                    continue;
                }

                if ($ids === null && $offset > 0) {
                    --$offset;
                    break;
                }
                $images = ArchiveAccess::postPath((string) $post->id, $boardId, $periodId)
                    .'/assets/'.$summary['visibleRevision'].'/';
                $image = $api->path($images.'desktop');
                $items[] = ['id' => (string) $post->id, 'title' => $post->discussion->title, 'meta' => $summary['title'].' · 往期展出',
                    'discussionId' => (string) $post->discussion_id, 'number' => (int) $post->number, 'image' => $image,
                    'thumbnail' => $api->path($images.'mobile'), 'fullImage' => $image,
                    'width' => $summary['width'], 'height' => $summary['height']];
                if ($ids === null && count($items) >= $limit) {
                    return $items;
                }
                break;
            }
        }
        return $items;
    }

    private function archive(User $viewer, string $boardId, string $periodId): ?array
    {
        try {
            $board = $this->boards->get($boardId, $viewer);
            $period = $this->periods->period($board, $periodId);
            if ($period->closed_at === null || $period->archive_visible_revision === null
                || (string) $period->archive_visible_revision !== (string) $period->archive_head_revision) {
                return null;
            }

            return $this->periods->summary($board, $period, $viewer);
        } catch (ApiError) {
            return null;
        }
    }
}
