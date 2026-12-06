<?php

declare(strict_types=1);

namespace Local\Ext\Profile;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use JsonException;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use stdClass;

final readonly class ShowcaseStorage
{
    private const TABLE = 'ext_showcase_storage';
    public const MAX_KEYS = 16;
    private const KEY_BYTES = 8192;
    private const INSTANCE_BYTES = 32768;
    private const JSON_DEPTH = 16;

    public function __construct(private ConnectionInterface $db) {}

    public function read(int $owner, array $card, array $definition): array
    {
        return self::view($this->row($owner, $card)->first(['revision', 'values_json']), $definition);
    }

    public function drafts(int $owner, array $cards, array $targets): array
    {
        $wanted = [];
        foreach ($targets as $index => $definition) {
            if ((array) ($definition['storageKeys'] ?? []) !== []) {
                $wanted[$cards[$index]['id']] = $definition;
            }
        }
        if ($wanted === []) {
            return [];
        }

        $rows = [];
        foreach ($this->db->table(self::TABLE)->where('user_id', $owner)->whereIn('card_id', array_keys($wanted))->get() as $row) {
            $definition = $wanted[$row->card_id];
            if ($row->template_key === $definition['key'] && (int) $row->template_version === $definition['version']) {
                $rows[$row->card_id] = $row;
            }
        }

        $result = [];
        foreach ($wanted as $id => $definition) {
            $result[$id] = self::view($rows[$id] ?? null, $definition);
        }

        return $result;
    }

    /** The caller holds the account and profile locks while checking the current card and writing. */
    public function write(int $owner, array $card, array $definition, int $expectedRevision, array $changes, array $remove): array
    {
        $query = $this->row($owner, $card);
        $current = self::view($query->lockForUpdate()->first(['revision', 'values_json']), $definition);
        if ($current['revision'] !== $expectedRevision) {
            throw new ApiError('showcase_storage_conflict', 409, '/expectedRevision', ['currentRevision' => $current['revision']]);
        }

        $declared = (array) $definition['storageKeys'];
        $values = (array) $current['values'];
        foreach ($remove as $index => $key) {
            if (!is_string($key) || !isset($declared[$key])) {
                Input::bad('remove/'.$index, 'showcase_storage_key_unavailable');
            }
            if (array_key_exists($key, $changes)) {
                Input::bad('remove/'.$index);
            }
            unset($values[$key]);
        }
        foreach ($changes as $key => $value) {
            if (!isset($declared[$key])) {
                Input::bad('changes', 'showcase_storage_key_unavailable');
            }
            $values[$key] = self::jsonValue($value, 'changes/'.$key);
        }
        if (array_sum(array_map('strlen', $values)) > self::INSTANCE_BYTES) {
            Input::bad('changes', 'showcase_storage_limit');
        }
        ksort($values);
        if ($values === (array) $current['values']) {
            return $current;
        }

        $revision = $expectedRevision + 1;
        $key = self::identity($owner, $card);
        $this->db->table(self::TABLE)->upsert([$key + ['revision' => $revision, 'values_json' => Input::json((object) $values)]],
            array_keys($key), ['revision', 'values_json']);

        return ['revision' => $revision, 'values' => (object) $values];
    }

    public static function published(array|object $values, array $definition): array
    {
        $keys = array_filter((array) ($definition['storageKeys'] ?? []), static fn ($key): bool => $key['publish'] === true);
        $published = array_intersect_key((array) $values, $keys);
        ksort($published);

        return $published;
    }

    public function prune(int $owner, array $cards): void
    {
        $keep = [];
        foreach ($cards as $card) {
            if (str_starts_with(Templates::template($card), 'custom.')) {
                $keep[$card['id'].'/'.Templates::identity($card)] = self::identity($owner, $card);
            }
        }

        $this->db->table(self::TABLE)->where('user_id', $owner)
            ->when($keep !== [], static fn (Builder $query) => $query->whereNot(static function (Builder $kept) use ($keep): void {
                foreach ($keep as $key) {
                    $kept->orWhere(static fn (Builder $card) => $card->where($key));
                }
            }))->delete();
    }

    private static function jsonValue(mixed $value, string $field): string
    {
        if (!is_string($value)) {
            Input::bad($field, 'showcase_storage_value_invalid');
        }
        if (strlen($value) > self::KEY_BYTES) {
            Input::bad($field, 'showcase_storage_limit');
        }
        try {
            $json = Input::json(self::normalizeJson(json_decode($value, false, self::JSON_DEPTH, JSON_THROW_ON_ERROR)));
        } catch (JsonException) {
            Input::bad($field, 'showcase_storage_value_invalid');
        }
        if (strlen($json) > self::KEY_BYTES) {
            Input::bad($field, 'showcase_storage_limit');
        }

        return $json;
    }

    private static function normalizeJson(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            ksort($properties, SORT_STRING);

            return (object) array_map(self::normalizeJson(...), $properties);
        }

        return is_array($value) ? array_map(self::normalizeJson(...), $value) : $value;
    }

    private static function view(?object $row, array $definition): array
    {
        $values = array_intersect_key(Input::decode($row?->values_json), (array) ($definition['storageKeys'] ?? []));
        ksort($values);

        return ['revision' => (int) ($row?->revision ?? 0), 'values' => (object) $values];
    }

    private static function identity(int $owner, array $card): array
    {
        return ['user_id' => $owner, 'card_id' => $card['id'], 'template_key' => Templates::template($card),
            'template_version' => $card['templateVersion'] ?? Templates::VERSION];
    }

    private function row(int $owner, array $card): Builder
    {
        return $this->db->table(self::TABLE)->where(self::identity($owner, $card));
    }
}
