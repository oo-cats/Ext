<?php

declare(strict_types=1);

namespace Local\Ext\Bounties;

use Flarum\Tags\Tag;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\ApiError;
use Local\Ext\Common\Input;
use Local\Ext\Posts\Documents\Rules;
use Local\Ext\Posts\Documents\Templates;

final readonly class Policy
{
    private const DEFAULT_DAYS = 7;

    public function __construct(private ConnectionInterface $db, private Rules $rules, private Templates $templates) {}

    public function view(User $actor, array $tagIds): array
    {
        $canCreate = !$actor->isGuest() && $actor->hasPermission('local-ext.bounty.create') && $actor->can('startDiscussion');
        $limits = $canCreate ? $this->effectiveLimits($actor, $tagIds) : null;
        $currencies = [];
        if ($limits !== null) {
            $currencies = $this->db->table('ext_currencies')->where('enabled', true)->orderBy('id')
                ->get(['id', 'name', 'scale', 'enabled'])->map(static fn ($row): array => self::currency($row)
                    + ['min' => '1', 'max' => isset($limits[$row->id]) ? (string) $limits[$row->id] : null])->all();
        }

        return ['enabled' => $currencies !== [], 'canCreate' => $canCreate,
            'defaultCollectDays' => self::DEFAULT_DAYS, 'currencies' => $currencies];
    }

    public function adminConfig(): array
    {
        return ['currencies' => $this->db->table('ext_currencies')->orderBy('id')->get(['id', 'name', 'scale', 'enabled'])
            ->map(self::currency(...))->all()];
    }

    private static function currency(object $row): array
    {
        return ['id' => (string) $row->id, 'name' => $row->name, 'scale' => (int) $row->scale, 'enabled' => (bool) $row->enabled];
    }

    public static function normalizeLimits(ConnectionInterface $db, array $input): array
    {
        $limits = [];
        $known = null;
        foreach ($input as $index => $value) {
            $field = "bountyLimits/$index";
            $entry = Input::object($value, $field);
            Input::fields($entry, ['id', 'max'], ['id', 'max']);
            $id = Input::id($entry['id'], "$field/id");
            $max = Input::amount($entry['max'], "$field/max");
            $known ??= $db->table('ext_currencies')->pluck('id')->flip()->all();
            if (!isset($known[$id]) || isset($limits[$id])) {
                Input::bad("$field/id");
            }
            $limits[$id] = ['id' => $id, 'max' => (string) $max];
        }
        ksort($limits, SORT_NUMERIC);

        return array_values($limits);
    }

    public function check(User $actor, string $currency, int $amount, array $tagIds): void
    {
        $limits = $this->effectiveLimits($actor, $tagIds);
        if ($limits === null) {
            throw new ApiError('bounty_creation_disabled');
        }
        if (!$this->db->table('ext_currencies')->where(['id' => $currency, 'enabled' => true])->exists()) {
            throw new ApiError('currency_unavailable');
        }
        if ($amount < 1 || (isset($limits[$currency]) && $amount > $limits[$currency])) {
            Input::bad('amount', 'bounty_amount_out_of_range');
        }
    }

    private function effectiveLimits(User $actor, array $tagIds): ?array
    {
        if ($tagIds === [] || !$this->rules->tagsEnabled()) {
            return null;
        }
        $tags = Tag::query()->whereVisibleTo($actor)->whereIntegerInRaw('id', $tagIds)->get();
        if ($tags->count() !== count($tagIds)) {
            throw new ApiError('permission_denied', 403);
        }
        foreach ($tags as $tag) {
            $actor->assertCan('startDiscussion', $tag);
        }

        $rules = $this->rules->snapshot()['rules'];
        $type = $this->rules->resolve($tagIds, $rules);

        return ($type['typeKey'] ?? null) === BountyDocument::TYPE ? $this->templates->bountyLimits($tagIds, $rules, $type) : null;
    }
}
