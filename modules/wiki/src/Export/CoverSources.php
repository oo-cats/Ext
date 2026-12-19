<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Attachments\Kind;
use Local\Ext\Attachments\PublicationImages;
use Local\Ext\Attachments\References;
use Local\Ext\Canvas\CoverArtwork;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

/** An opaque, revocable cover grant binds one image to a member or a single catalogue. */
final readonly class CoverSources
{
    private const ASSETS = 'ext_wiki_cover_assets';
    private const USES = 'ext_wiki_cover_uses';
    private const SCOPE = 'document.cover';

    public function __construct(private ConnectionInterface $db, private CatalogueGrants $grants, private CoverArtwork $canvas,
        private PublicationImages $images, private References $refs) {}

    private static function id(mixed $value, string $field = 'assetId'): string
    {
        if (!is_string($value) || !preg_match('/^[0-9a-f]{32}$/D', $value)) Input::bad($field);
        return $value;
    }

    public static function normalize(mixed $input): array
    {
        $input = Input::object($input ?? [], 'cover');
        Input::fields($input, ['source', 'layout', 'assetId', 'boardId', 'fallback']);
        $source = Input::option($input['source'] ?? 'text', 'cover/source', ['text', 'asset', 'current', 'monthly']);
        if ($source === 'text') {
            $layout = Input::option($input['layout'] ?? 'none', 'cover/layout', ['none', 'plain']);
            return compact('source', 'layout');
        }
        $layout = Input::option($input['layout'] ?? 'banner', 'cover/layout', ['banner', 'contain', 'bleed', 'image']);
        if ($source === 'asset') return compact('source', 'layout') + ['assetId' => self::id($input['assetId'] ?? null)];
        return compact('source', 'layout') + [
            'boardId' => Input::id($input['boardId'] ?? '1', 'cover/boardId'),
            'fallback' => Input::option($input['fallback'] ?? 'wait', 'cover/fallback', ['wait', 'text']),
        ];
    }

    private function requireEditor(User $actor, ?int $catalogue): void
    {
        if ($actor->isGuest()) throw new ApiError('authentication_required', 401);
        if ($catalogue === null) return;
        $access = $this->grants->access($actor, $catalogue);
        if (!$access['edit'] && !$access['publish']) throw new ApiError('permission_denied', 403);
        if (!$this->db->table('ext_wiki_catalogues')->where('id', $catalogue)->exists()) throw new ApiError('catalogue_missing', 404);
    }

    public function choices(User $actor, ?int $catalogue, ?string $cursor, ?string $id): array
    {
        $this->requireEditor($actor, $catalogue);
        try {
            $options = $this->canvas->choices($actor, $catalogue, $cursor);
        } catch (ApiError $e) {
            if ($e->reason !== 'board_unavailable') throw $e;
            $options = ['current' => null, 'periods' => [], 'canManage' => false, 'canUse' => false,
                'monthly' => false, 'granted' => false, 'timezone' => null, 'nextCursor' => null];
        }
        $row = $id ? $this->db->table(self::ASSETS)->find(self::id($id)) : null;
        return $options + ['canRevoke' => $row && $this->canRevoke($actor, $row)];
    }

    public function grant(User $actor, int $catalogue, bool $allow): array
    {
        $this->requireEditor($actor, $catalogue);
        $this->canvas->grant($actor, $catalogue, $allow);
        return $this->choices($actor, $catalogue, null, null);
    }

    public function select(User $actor, array $body, ?string $boundaryUtc = null): array
    {
        $catalogue = isset($body['catalogueId']) ? (int) Input::id($body['catalogueId'], 'catalogueId') : null;
        $this->requireEditor($actor, $catalogue);
        $choice = $origin = $attachment = $png = null;
        if (isset($body['attachmentId'])) {
            Input::fields($body, ['attachmentId', 'consent', 'catalogueId'], ['attachmentId', 'consent']);
            if (!Input::flag($body['consent'], 'consent')) Input::bad('consent');
            $attachment = self::id($body['attachmentId'], 'attachmentId');
            $identity = $attachment;
        } else {
            Input::fields($body, ['boardId', 'periodId', 'revision', 'catalogueId'], ['boardId']);
            $choice = $this->canvas->choose($actor, Input::id($body['boardId'], 'boardId'), $catalogue,
                isset($body['periodId']) ? Input::id($body['periodId'], 'periodId') : null,
                isset($body['revision']) ? Input::id($body['revision'], 'revision') : null, $boundaryUtc);
            $identity = $choice[0];
        }
        // Stable across previews and retries. A revoked grant is never resurrected by a repeated selection.
        $fingerprint = hash('sha256', Input::json([$actor->id, $catalogue, $identity]));
        $prior = $this->db->table(self::ASSETS)->where('fingerprint', $fingerprint)->first();
        if ($prior && ($prior->expires_at === null || $prior->expires_at > gmdate('Y-m-d H:i:s', time() + 3600))) {
            $this->verified($prior);
            return self::receipt($prior);
        }
        if ($choice) {
            [$origin, $path] = $this->canvas->snapshot($choice);
            [$width, $height] = [$origin['width'], $origin['height']];
            $png = $this->images->prepare($path, $width, $height);
        } else {
            [$width, $height] = $this->images->ownedSize($actor, $attachment);
        }
        return $this->db->transaction(function () use ($actor, $catalogue, $fingerprint, $attachment, $png, $origin, $width, $height): array {
            $this->db->table('users')->where('id', $actor->id)->lockForUpdate()->first(['id']);
            $expiry = gmdate('Y-m-d H:i:s', time() + 86400);
            $row = $this->db->table(self::ASSETS)->where('fingerprint', $fingerprint)->lockForUpdate()->first();
            if ($row) {
                if ($row->expires_at !== null) $this->db->table(self::ASSETS)->where('id', $row->id)->update(['expires_at' => $expiry]);
                $this->verified($row);
                return self::receipt($row);
            }
            if ($this->db->table(self::ASSETS)->where('owner_id', $actor->id)->whereNotNull('expires_at')
                ->where('expires_at', '>', gmdate('Y-m-d H:i:s'))->count() >= 50) throw new ApiError('cover_preview_limit', 429);
            $id = bin2hex(random_bytes(16));
            $file = $attachment ?? $this->images->store($png);
            $this->refs->replace(self::SCOPE, $id, Kind::Image, [$file], $origin ? null : (int) $actor->id);
            $row = (object) ['id' => $id, 'owner_id' => $actor->id, 'catalogue_id' => $catalogue,
                'attachment_id' => $file, 'fingerprint' => $fingerprint, 'width' => $width, 'height' => $height,
                'canvas' => $origin ? Input::json($origin) : null, 'expires_at' => $expiry];
            $this->db->table(self::ASSETS)->insert((array) $row);
            $this->verified($row);
            return self::receipt($row);
        }, 3);
    }

    private static function receipt(object $row): array
    {
        return ['assetId' => $row->id, 'width' => (int) $row->width, 'height' => (int) $row->height, 'canRevoke' => true];
    }

    /** Capture before entering any database transaction. No live source is left in the manifest. */
    public function capture(User $actor, array $cover, ?int $catalogue, ?string $boundaryUtc = null, bool $allowFallback = false): array
    {
        $cover = self::normalize($cover);
        if (!isset($cover['boardId'])) return $cover;
        $monthly = $cover['source'] === 'monthly';
        if ($monthly && $boundaryUtc === null) throw new ApiError('cover_archive_missing');
        try {
            $asset = $this->select($actor, ['boardId' => $cover['boardId'], 'catalogueId' => $catalogue ? (string) $catalogue : null],
                $monthly ? $boundaryUtc : null);
        } catch (ApiError $error) {
            if ($allowFallback && $cover['fallback'] === 'text'
                && in_array($error->reason, ['renderer_pending', 'cover_archive_missing', 'board_unavailable'], true)) {
                return ['source' => 'text', 'layout' => 'plain'];
            }
            throw $error;
        }
        return ['source' => 'asset', 'assetId' => $asset['assetId'], 'layout' => $cover['layout']];
    }

    private function authorized(User $actor, string $id, ?int $catalogue, bool $lock = false): object
    {
        $this->requireEditor($actor, $catalogue);
        $row = $this->db->table(self::ASSETS)->where('id', self::id($id))->whereNull('withdrawn_at')
            ->when($lock, static fn ($query) => $query->lockForUpdate())->first();
        if (!$row || ($row->expires_at !== null && $row->expires_at <= gmdate('Y-m-d H:i:s'))
            || ($row->catalogue_id !== null ? (int) $row->catalogue_id !== $catalogue : (int) $row->owner_id !== (int) $actor->id)) {
            throw new ApiError('cover_unavailable', 404);
        }
        if ($row->catalogue_id === null && $catalogue !== null && $row->canvas) {
            $this->canvas->requireUse($actor, Input::decode($row->canvas)['boardId'], $catalogue);
        }
        return $row;
    }

    /** Check editorial grants independently of file ownership. Current content restrictions always win. */
    private function verified(object $row): array
    {
        $valid = $this->available([$row]);
        return $valid[$row->id] ?? throw new ApiError('cover_unavailable', 404);
    }

    private function available(iterable $rows): array
    {
        $origins = $images = $ids = [];
        foreach ($rows as $row) {
            $images[$row->id] = $row;
            $ids[$row->attachment_id] = true;
            if ($row->canvas !== null) {
                $source = $origins[$row->id] = Input::decode($row->canvas);
                foreach ($source['dependencies'] as $id) $ids[$id] = true;
            }
        }
        $active = $this->images->active(array_keys($ids));
        $allowed = $this->canvas->valid($origins, $active);
        $result = [];
        foreach ($images as $key => $row) {
            $file = $active[$row->attachment_id] ?? null;
            if (!$file || ($row->canvas !== null ? !isset($allowed[$key]) : (int) $file->user_id !== (int) $row->owner_id)) continue;
            $result[$key] = ['assetId' => $key, 'id' => $file->id, 'sha256' => $file->sha256,
                'mime' => $file->mime, 'bytes' => (int) $file->bytes, 'width' => (int) $row->width, 'height' => (int) $row->height];
        }
        return $result;
    }

    /** Input is the trusted image metadata of one or more edition scopes, never a user request. */
    public function permitted(array $images): array
    {
        if (!$images) return [];
        $rows = $this->db->table(self::ASSETS)->whereIn('id', array_unique(array_column($images, 'assetId')))
            ->whereNull('withdrawn_at')->get();
        $valid = $this->available($rows);
        $accepted = [];
        foreach ($images as $image) {
            if ($image && ($valid[$image['assetId']] ?? null) === $image) $accepted[$image['assetId']] = true;
        }
        return $accepted;
    }

    public function freeze(User $actor, array $cover, ?int $catalogue = null): array
    {
        if (isset($cover['boardId'])) throw new ApiError('cover_capture_required', 422);
        if (!isset($cover['assetId'])) return $cover;
        $row = $this->authorized($actor, $cover['assetId'], $catalogue);
        return $cover + ['catalogueId' => $catalogue, 'image' => $this->verified($row)];
    }

    public function open(User $actor, string $id, ?int $catalogue = null, bool $thumb = false): array
    {
        $row = $this->authorized($actor, $id, $catalogue);
        $this->verified($row);
        [$file, $stream] = $this->images->open(self::SCOPE, $id, $row->attachment_id, $thumb);
        $file->width = (int) $row->width;
        $file->height = (int) $row->height;
        return [$file, $stream];
    }

    /** Call within the subject's write transaction. Uses are independent of access grants. */
    public function hold(User $actor, string $key, ?array $cover, ?int $catalogue = null): void
    {
        $id = $cover['assetId'] ?? null;
        $old = $this->db->table(self::USES)->where('subject', $key)->lockForUpdate()->value('asset_id');
        if ($old === $id) return;
        if ($old !== null) $this->release($key);
        if ($id === null) return;
        $row = $this->authorized($actor, $id, $catalogue, true);
        $this->verified($row);
        $changes = ['expires_at' => null];
        if ($catalogue !== null && $row->catalogue_id === null) {
            // A pre-creation selection becomes a book-specific grant, never a reusable global image.
            $changes += ['catalogue_id' => $catalogue, 'fingerprint' => null];
        }
        $this->db->table(self::ASSETS)->where('id', $id)->update($changes);
        $this->db->table(self::USES)->insert(['subject' => $key, 'asset_id' => $id]);
    }

    public function release(string $key): void
    {
        $use = $this->db->table(self::USES)->where('subject', $key);
        $id = (clone $use)->lockForUpdate()->value('asset_id');
        if (!$id) return;
        $asset = $this->db->table(self::ASSETS)->where('id', $id);
        (clone $asset)->lockForUpdate()->first(['id']);
        $use->delete();
        if (!$this->db->table(self::USES)->where('asset_id', $id)->lockForUpdate()->first(['subject'])) {
            $asset->update(['expires_at' => gmdate('Y-m-d H:i:s', time() + 86400)]);
        }
    }

    private function canRevoke(User $actor, object $row): bool
    {
        return $actor->isAdmin() || (int) $actor->id === (int) $row->owner_id
            || ($row->canvas !== null && \Local\Ext\Canvas\Board::allow($actor, 'manage'));
    }

    public function withdraw(User $actor, string $id): void
    {
        $row = $this->db->table(self::ASSETS)->find($id);
        if (!$row || !$this->canRevoke($actor, $row)) throw new ApiError('cover_unavailable', 404);
        $this->db->table(self::ASSETS)->where('id', $id)->whereNull('withdrawn_at')
            ->update(['withdrawn_at' => gmdate('Y-m-d H:i:s'), 'fingerprint' => null]);
    }

    public function clean(): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $ids = $this->db->table(self::ASSETS)->where('expires_at', '<=', $now)
            ->orderBy('expires_at')->orderBy('id')->limit(250)->pluck('id');
        foreach ($ids as $id) {
            $this->db->transaction(function () use ($id, $now): void {
                $asset = $this->db->table(self::ASSETS)->where('id', $id)->where('expires_at', '<=', $now);
                if (!(clone $asset)->lockForUpdate()->first(['id'])) return;
                if ($this->db->table(self::USES)->where('asset_id', $id)->lockForUpdate()->first(['subject'])) return;
                $this->refs->replace(self::SCOPE, $id, Kind::Image, [], null);
                $asset->delete();
            }, 3);
        }
    }
}
