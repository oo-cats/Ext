<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\Input;
use Local\Ext\Common\Tokens;
use Local\Ext\Style\Styles;

final readonly class PostThemeChoices
{
    public const SETTING = 'local-ext.postThemesEnabled';

    public function __construct(private ConnectionInterface $db, private Styles $styles,
        private SettingsRepositoryInterface $settings, private Tokens $tokens) {}

    public function enabled(): bool
    {
        return $this->settings->get(self::SETTING, '1') === '1';
    }

    public function choices(array $userIds): array
    {
        return $userIds === [] ? [] : $this->db->table('ext_post_theme_choices')
            ->whereIntegerInRaw('user_id', $userIds)->pluck('style_version_id', 'user_id')
            ->map(static fn ($version) => (string) $version)->all();
    }

    public function resolve(array $choices, array $variantsByVersion = []): array
    {
        return $this->styles->postThemePresentations($choices, $variantsByVersion);
    }

    public function read(int $userId): array
    {
        $choices = $this->choices([$userId]);
        $enabled = $this->enabled();

        $presentation = $enabled ? ($this->styles->postThemePresentations($choices, includeName: true)[$userId] ?? null) : null;
        $name = $presentation['name'] ?? null;
        unset($presentation['name']);

        return ['styleVersionId' => $choices[$userId] ?? null, 'enabled' => $enabled,
            'name' => $name, 'presentation' => $presentation];
    }

    public function save(int $userId, ?string $version): array
    {
        $table = $this->db->table('ext_post_theme_choices');
        if ($version === null) {
            $table->where('user_id', $userId)->delete();
        } else {
            $effect = $this->resolve([$userId => $version]);
            if (!isset($effect[$userId])) {
                Input::bad('/styleVersionId', 'style_unavailable');
            }
            $table->upsert([['user_id' => $userId, 'style_version_id' => $version]], ['user_id'], ['style_version_id']);
        }

        return $this->read($userId);
    }

    public function options(User $user, array $params): array
    {
        $current = $this->read((int) $user->id);
        [$options, $next] = $this->styles->postThemeOptions($user, $params, $current['styleVersionId'], $this->tokens);

        return [$options, ['current' => $current, 'nextCursor' => $next]];
    }
}
