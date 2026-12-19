<?php

declare(strict_types=1);

namespace Local\Ext\Profile;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;

final readonly class ProfileModeration
{
    public function __construct(private ConnectionInterface $db) {}

    /** A layout change must not republish a hidden instance. */
    public static function version(string $type, array $content): string
    {
        $keys = match ($type) {
            'card' => ['id', 'type', 'config', 'title', 'content', 'storage', 'templateKey', 'templateVersion'],
            'tab' => ['id', 'title'],
            'profile' => ['cover', 'appearance', 'palette', 'customPalette', 'frame'],
        };

        return hash('sha256', Input::json(array_intersect_key($content, array_fill_keys($keys, true))));
    }

    /** Use the existing visibility filter for tabs, nested cards and their layout positions. */
    public static function publication(?object $row): array
    {
        $profile = ProfileDocument::stored($row?->publication);
        if ($row?->moderation === null) {
            return $profile;
        }
        $hidden = Input::decode($row->moderation);
        if (isset($hidden['profile']) && $hidden['profile'] === self::version('profile', $profile)) {
            $profile['visibility'] = 'private';
        }
        foreach (['tab', 'card'] as $type) {
            foreach ($profile[$type.'s'] ?? [] as $index => $item) {
                $key = $type.':'.$item['id'];
                if (isset($hidden[$key]) && $hidden[$key] === self::version($type, $item)) {
                    $profile[$type.'s'][$index]['visibility'] = 'private';
                }
            }
        }
        return $profile;
    }

    public function read(User $actor, string $type, string $id, bool $moderator, bool $lock): array
    {
        [$owner, $itemId] = array_pad(explode(':', $id, 2), 2, null);
        if (!preg_match('/^[1-9][0-9]{0,9}$/D', $owner) || ($type === 'profile') !== ($itemId === null)
            || !User::query()->whereVisibleTo($actor)->where('users.id', $owner)->exists()) {
            throw new ApiError('target_not_found', 404);
        }
        $query = $this->db->table('ext_profiles')->where('user_id', $owner)->where('is_public', true);
        $row = ($lock ? $query->lockForUpdate() : $query)->first(['publication', 'moderation']);
        if ($row?->publication === null) {
            throw new ApiError('target_not_found', 404);
        }
        $profile = ProfileDocument::visible($moderator ? ProfileDocument::stored($row->publication) : self::publication($row), false);
        $item = $itemId === null ? $profile : (array_column($profile[$type.'s'] ?? [], null, 'id')[$itemId] ?? null);
        if ($item === null) {
            throw new ApiError('target_not_found', 404);
        }

        $version = self::version($type, $item);
        $hidden = Input::decode($row->moderation ?? '{}');
        $key = $itemId === null ? $type : $type.':'.$itemId;
        return ['ownerId' => $owner, 'version' => $version, 'hidden' => ($hidden[$key] ?? null) === $version,
            'label' => match ($type) {
                'card' => '展柜 · '.$item['title'],
                'tab' => '栏目 · '.$item['title'],
                'profile' => '个人主页 #'.$owner,
            }];
    }

    public function change(string $type, string $id, string $version, bool $hidden): void
    {
        [$owner, $item] = array_pad(explode(':', $id, 2), 2, null);
        $key = $item === null ? $type : $type.':'.$item;
        $query = $this->db->table('ext_profiles')->where('user_id', $owner);
        $blocked = Input::decode((clone $query)->lockForUpdate()->value('moderation') ?? '{}');
        if ($hidden) {
            $blocked[$key] = $version;
        } else {
            unset($blocked[$key]);
        }
        $query->update(['moderation' => $blocked === [] ? null : Input::json($blocked)]);
    }
}
