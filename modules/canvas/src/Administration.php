<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

use DateTimeZone;
use Flarum\User\User;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final readonly class Administration
{
    public function __construct(private Board $boards, private Room $rooms, private Artwork $art, private Periods $periods) {}

    public function read(object $board, string $action, array $query, array $route): array
    {
        return match ($action) {
            'settings' => [...$this->displaySettings($board), 'settingsRevision' => (int) $board->settings_revision,
                'headRevision' => (string) $board->head_revision, 'currentPeriodId' => (string) $board->current_period_id,
                'currentPeriodNumber' => (string) $this->periods->current($board)->number,
                'nextRolloverAt' => Input::iso($board->next_rollover_at)],
            'render-status' => ['headRevision' => (string) $board->head_revision,
                'visibleRevision' => $board->visible_revision === null ? null : (string) $board->visible_revision,
                'state' => (string) $board->head_revision === (string) $board->visible_revision ? 'ready'
                    : ($board->render_error && $board->render_revision === $board->head_revision ? 'failed' : 'pending'),
                'reason' => $board->render_revision === $board->head_revision ? $board->render_error : null],
            'session-status' => ($room = $this->rooms->find($board)) ? ['id' => $room->id,
                'seats' => array_map(fn ($seat) => ['leaseId' => $seat->id, 'leaseRevision' => (int) $seat->revision,
                    'userId' => (string) $seat->user_id, 'layerId' => (string) $seat->layer_id, 'expiresAt' => Input::iso($seat->expires_at)],
                    $this->rooms->seats($room))] : ['id' => null, 'seats' => []],
            'history' => $this->boards->table('board_revisions')->where('board_id', $board->id)
                ->when(isset($query['cursor']), fn ($q) => $q->where('revision', '<', Input::id($query['cursor'], 'cursor')))
                ->orderByDesc('revision')->limit(31)->get()->map(fn ($row) => $this->history($row))->all(),
            'history-item' => $this->history($this->boards->revision($board, $route['version'])),
            default => throw new ApiError('route_unavailable', 404),
        };
    }

    private function history(object $row): array
    {
        return ['revision' => (string) $row->revision, 'periodId' => (string) $row->period_id,
            'operation' => $row->operation, 'createdAt' => Input::iso($row->created_at),
            'actorId' => $row->actor_id === null ? null : (string) $row->actor_id, 'settings' => Input::decode($row->settings),
            'layers' => count(Input::decode($row->manifest))];
    }

    public function write(object $board, User $actor, string $action, array $route, array $body): ?array
    {
        if ($action === 'unlock') {
            $seat = $this->boards->table('seats')->where('session_id', $board->session_id)
                ->where('id', Content::token($body['leaseId'] ?? null))->where('revision', Input::integer($body['leaseRevision'] ?? null, 'leaseRevision'))->first();
            if ($seat === null) {
                throw new ApiError('lease_expired');
            }
            $this->rooms->release($board, $seat->id);
            return null;
        }
        $scope = ['layerId' => $route['layer'] ?? null];
        if (isset($route['period'])) {
            $scope['periodId'] = $route['period'];
        }
        return $this->boards->receipt($board, $actor, $action, [...$body, ...$scope], function () use ($board, $actor, $action, $route, $body) {
            if ($action === 'archive' || $action === 'reset') {
                if (($action === 'archive' || isset($body['expectedPeriodId']))
                    && (string) $board->current_period_id !== Input::id($body['expectedPeriodId'] ?? null, 'expectedPeriodId')) {
                    throw new ApiError('period_changed');
                }
                $this->checkHead($board, $body);
                return $this->periods->archive($board, $actor);
            }
            if ($action === 'remove' && isset($route['period'])) {
                $period = $this->periods->period($board, Input::id($route['period'], 'periodId'), true);
                if ($period->closed_at !== null) {
                    return $this->periods->removeArchived($board, $period, $actor, $route['layer'],
                        Input::id($body['expectedHeadRevision'] ?? null, 'expectedHeadRevision'));
                }
            }
            return $this->change($board, $actor, $action, $route, $body);
        });
    }

    public function removeOwn(object $board, User $actor, string $layerId, array $body): array
    {
        Input::fields($body, ['expectedPeriodId', 'expectedLayerRevision', 'requestId'],
            ['expectedPeriodId', 'expectedLayerRevision', 'requestId']);
        return $this->boards->receipt($board, $actor, 'remove-own', [...$body, 'layerId' => $layerId],
            function () use ($board, $actor, $layerId, $body): array {
                $this->boards->assertWritable($board);
                if ((string) $board->current_period_id !== Input::id($body['expectedPeriodId'], 'expectedPeriodId')) {
                    throw new ApiError('period_changed');
                }
                $layer = $this->boards->layer($board, $layerId, $actor);
                if ($layer->active_revision === null || (string) $layer->period_id !== (string) $board->current_period_id) {
                    throw new ApiError('layer_unavailable', 404);
                }
                if ((string) $layer->active_revision !== Input::id($body['expectedLayerRevision'], 'expectedLayerRevision')) {
                    throw new ApiError('layer_revision_conflict');
                }
                $room = $this->rooms->find($board);
                if ($room !== null && array_any($this->rooms->seats($room), static fn ($seat) => (string) $seat->layer_id === $layerId)) {
                    throw new ApiError('layer_in_use');
                }
                return $this->change($board, $actor, 'remove', ['layer' => $layerId], ['expectedHeadRevision' => (string) $board->head_revision]);
            });
    }

    private function checkHead(object $board, array $body): void
    {
        if ((string) $board->head_revision !== ($body['expectedHeadRevision'] ?? null)) {
            throw new ApiError('board_revision_conflict');
        }
    }

    private function change(object $board, User $actor, string $action, array $route, array $body): array
    {
        $old = $this->displaySettings($board);
        $settings = $old;
        $before = $manifest = $this->boards->active($board);
        $source = null;
        $sizeChanged = false;
        if ($action === 'settings') {
            if ((int) $board->settings_revision !== ($body['expectedSettingsRevision'] ?? null)) {
                throw new ApiError('settings_revision_conflict');
            }
            $settings = $this->settings($old, Input::object($body['settings'] ?? null, 'settings'), $actor);
            $sizeChanged = $settings['width'] !== $old['width'] || $settings['height'] !== $old['height'];
            if ($sizeChanged && $manifest) {
                throw new ApiError('resize_requires_reset');
            }
            $next = $settings['periodSchedule'] !== $old['periodSchedule']
                ? $this->periods->nextBoundary($settings['periodSchedule'], $this->boards->databaseNow()) : $board->next_rollover_at;
            $changed = array_filter($settings, fn ($value, $name) => $value !== $old[$name], ARRAY_FILTER_USE_BOTH);
            if (!array_diff(array_keys($changed), ['danmakuEnabled', 'danmakuOrder', 'danmakuDensity', 'periodSchedule'])) {
                if ($changed) {
                    $this->boards->table('boards')->where('id', $board->id)->update(['settings' => Input::json($settings),
                        'settings_revision' => ++$board->settings_revision, 'next_rollover_at' => $next]);
                }
                return ['boardRevision' => (string) $board->head_revision, 'settingsRevision' => (int) $board->settings_revision,
                    'generation' => (int) $board->generation, 'nextRolloverAt' => Input::iso($next), 'settings' => $settings];
            }
            if ($next !== $board->next_rollover_at) {
                $this->boards->table('boards')->where('id', $board->id)->update(['next_rollover_at' => $next]);
                $board->next_rollover_at = $next;
            }
        } else {
            $this->checkHead($board, $body);
            if ($action === 'rollback') {
                $source = Input::id($body['targetRevision'] ?? null, 'targetRevision');
                $historical = $this->boards->revision($board, $source);
                if ((string) $historical->period_id !== (string) $board->current_period_id || $this->periods->hasRemovedLayers($historical)) {
                    throw new ApiError('board_revision_unavailable', 404);
                }
                $manifest = Input::decode($historical->manifest);
                $settings = array_replace($old, array_intersect_key(Input::decode($historical->settings), array_flip(['width', 'height', 'background'])));
            } elseif ($action === 'remove') {
                $layer = $this->boards->layer($board, $route['layer']);
                if ($layer->active_revision === null || (string) $layer->period_id !== (string) $board->current_period_id) {
                    throw new ApiError('layer_unavailable', 404);
                }
                $manifest = array_values(array_filter($manifest, fn ($row) => $row['layerId'] !== $route['layer']));
                $seat = $this->boards->table('seats')->where('session_id', $board->session_id)->where('layer_id', $route['layer'])->value('id');
                if ($seat) {
                    $this->rooms->release($board, $seat);
                }
                $this->boards->discardCurrentDrafts($board, $route['layer']);
            } else {
                throw new ApiError('route_unavailable', 404);
            }
        }
        $oldIds = array_column($before, 'layerId');
        $newIds = array_column($manifest, 'layerId');
        $coverageChanged = $old['enabled'] !== $settings['enabled'];
        $nextGeneration = $sizeChanged || $coverageChanged || $action === 'rollback';
        if ($nextGeneration) {
            $this->boards->discardCurrentDrafts($board);
        }
        $factLayers = $coverageChanged ? array_unique([...$oldIds, ...$newIds])
            : [...array_diff($oldIds, $newIds), ...array_diff($newIds, $oldIds)];
        if ($manifest !== $before) {
            $this->boards->table('layers')->where('board_id', $board->id)->whereNotNull('active_revision')
                ->whereNotIn('id', $newIds)->update(['active_revision' => null, 'position' => null]);
            foreach ($manifest as $index => $item) {
                $this->boards->table('layers')->where('board_id', $board->id)->where('id', $item['layerId'])
                    ->update(['active_revision' => $item['layerRevision'], 'position' => $index + 1]);
            }
        }
        if ($coverageChanged || $factLayers) {
            $this->boards->factsChanged($board, $this->boards->table('layers')->whereIn('id', $factLayers)->pluck('author_id')->all());
        }
        if ($settings !== $old) {
            ++$board->settings_revision;
            $this->boards->table('boards')->where('id', $board->id)->update(['settings_revision' => $board->settings_revision]);
        }
        $revision = $this->boards->saveRevision($board, $actor, $action, $settings, $manifest, $nextGeneration,
            $nextGeneration || $action === 'remove', $source);
        if ($action === 'remove') {
            $this->periods->recordRemoval($this->periods->current($board, true), $route['layer'], $actor, $revision);
        }
        if ($settings['background']['attachmentId'] !== null && $settings['background'] !== $old['background']) {
            $this->art->derivative('canvas.board_revision', $board->id.':'.$revision, $settings['background']['attachmentId']);
        }
        $this->boards->event($board, $actor, 'canvas.board.changed', $revision, null,
            ['board_revision' => $revision, 'operation' => $action, 'generation' => (int) $board->generation + (int) $nextGeneration]);
        $details = match ($action) {
            'settings' => ['settings' => $settings],
            'remove' => ['periodId' => (string) $board->current_period_id, 'headRevision' => $revision, 'renderState' => 'pending'],
            default => [],
        };
        return [...$details, 'boardRevision' => $revision, 'settingsRevision' => (int) $board->settings_revision,
            'generation' => (int) $board->generation + (int) $nextGeneration, 'nextRolloverAt' => Input::iso($board->next_rollover_at)];
    }

    private function displaySettings(object $board): array
    {
        $settings = Input::decode($board->settings);
        return [...$settings, 'danmakuOrder' => $settings['danmakuOrder'] ?? 'newest',
            'danmakuDensity' => $settings['danmakuDensity'] ?? 'medium', 'periodSchedule' => $this->periods->schedule($settings)];
    }

    private function settings(array $old, array $change, User $actor): array
    {
        Input::fields($change, array_keys($old));
        $settings = array_replace($old, $change);
        foreach (['enabled', 'danmakuEnabled'] as $name) {
            Input::flag($settings[$name], $name);
        }
        Input::option($settings['danmakuOrder'], 'danmakuOrder', ['newest', 'oldest', 'random']);
        Input::option($settings['danmakuDensity'], 'danmakuDensity', ['low', 'medium', 'high']);
        $schedule = Input::object($settings['periodSchedule'], 'periodSchedule');
        Input::fields($schedule, ['mode', 'timezone']);
        $settings['periodSchedule'] = $schedule = array_replace($old['periodSchedule'], $schedule);
        Input::option($schedule['mode'], 'periodSchedule/mode', ['manual', 'weekly', 'monthly']);
        if (!in_array($schedule['timezone'], DateTimeZone::listIdentifiers(), true)) {
            Input::bad('periodSchedule/timezone');
        }
        $settings['title'] = Input::text($settings['title'], 'title', 80);
        Input::integer($settings['width'], 'width', 320, 2400);
        Input::integer($settings['height'], 'height', 120, 800);
        Input::integer($settings['maxEditors'], 'maxEditors', 1, 200);
        $settings['displayOn'] = array_values(array_unique(array_map(fn ($name) => Input::option($name, 'displayOn', ['home', 'discussions', 'tags']),
            Input::list($settings['displayOn'], 'displayOn', 3))));
        $image = Input::object($settings['background'], 'background');
        Input::fields($image, ['color', 'attachmentId', 'layout']);
        $settings['background'] = $image = array_replace($old['background'], $image);
        Content::color($image['color']);
        Input::option($image['layout'], 'background/layout', ['cover', 'contain']);
        if ($image['attachmentId'] !== null && !$this->boards->refs->canUseImage(Content::token($image['attachmentId']),
            (int) $actor->id, $old['background']['attachmentId'])) {
            throw new ApiError('media_unavailable', 404);
        }
        return $settings;
    }
}
