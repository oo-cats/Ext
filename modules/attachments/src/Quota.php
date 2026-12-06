<?php

declare(strict_types=1);

namespace Local\Ext\Attachments;

use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use RuntimeException;

final readonly class Quota
{
    public const DEFAULTS = ['total' => 1073741824, 'image' => 536870912, 'audio' => 805306368, 'document' => 268435456];
    private const SETTING = 'local-ext.attachmentQuotas';

    public function __construct(private ConnectionInterface $db, private SettingsRepositoryInterface $settings) {}

    public function defaults(): array
    {
        $configured = json_decode($this->settings->get(self::SETTING, '{}'), true);
        $limits = self::DEFAULTS;
        foreach ($limits as $key => $fallback) {
            $value = $configured[$key] ?? null;
            if (is_int($value) && $value >= 0) {
                $limits[$key] = $value;
            }
        }

        return $limits;
    }

    public function configure(array $limits): array
    {
        $limits = $this->validate($limits, false);
        $this->settings->set(self::SETTING, json_encode($limits, JSON_THROW_ON_ERROR));

        return $limits;
    }

    public function configureUser(int $owner, array $overrides): array
    {
        $overrides = $this->validate($overrides, true);

        return $this->db->transaction(function () use ($owner, $overrides): array {
            $row = $this->lock($owner);
            $row->overrides = $overrides === [] ? null : json_encode($overrides, JSON_THROW_ON_ERROR);
            $this->record($owner)->update(['overrides' => $row->overrides]);

            return $this->view($row);
        }, 3);
    }

    private function validate(array $values, bool $allowDefault): array
    {
        $keys = array_keys(self::DEFAULTS);
        Input::fields($values, $keys, $allowDefault ? [] : $keys);
        $normalized = [];
        foreach ($values as $key => $value) {
            if ($allowDefault && $value === null) {
                continue;
            }
            $normalized[$key] = Input::integer($value, $key, 0, 9007199254740991);
        }

        return $normalized;
    }

    private function record(int $owner): Builder
    {
        return $this->db->table('ext_attachment_usage')->where('user_id', $owner);
    }

    public function lock(int $owner): object
    {
        $this->db->table('ext_attachment_usage')->insertOrIgnore(['user_id' => $owner]);

        return $this->record($owner)->lockForUpdate()->first() ?? throw new ApiError('attachment_owner_unavailable', 404);
    }

    public function read(int $owner): array
    {
        return $this->view($this->record($owner)->first());
    }

    private function view(?object $row): array
    {
        $used = [
            'image' => (int) ($row->image_bytes ?? 0),
            'audio' => (int) ($row->audio_bytes ?? 0),
            'document' => (int) ($row->document_bytes ?? 0),
        ];
        $used['total'] = array_sum($used);
        $overrides = json_decode($row->overrides ?? '{}', true) ?? [];

        return ['used' => $used, 'limits' => $overrides + $this->defaults(), 'overrides' => (object) $overrides];
    }

    public function check(object $row, Kind $kind, int $bytes): void
    {
        $quota = $this->view($row);
        foreach (['total', $kind->value] as $key) {
            if ($bytes > $quota['limits'][$key] - $quota['used'][$key]) {
                throw new ApiError('attachment_quota_exceeded', 409, meta: [
                    'kind' => $key, 'limit' => $quota['limits'][$key], 'used' => $quota['used'][$key],
                ]);
            }
        }
    }

    /** The owner row is already locked by the caller. */
    public function adjust(object $row, Kind $kind, int $change): void
    {
        $column = $kind->value.'_bytes';
        $bytes = (int) $row->$column + $change;
        if ($bytes < 0) {
            throw new RuntimeException('Attachment usage cannot be negative.');
        }
        $this->record((int) $row->user_id)->update([$column => $bytes]);
    }
}
