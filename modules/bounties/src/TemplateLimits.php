<?php

declare(strict_types=1);

namespace Local\Ext\Bounties;

use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\Input;

final class TemplateLimits
{
    /** Validate only submitted currencies. Disabled currencies remain editable by administrators. */
    public static function normalize(ConnectionInterface $db, array $input): array
    {
        if ($input === []) {
            return [];
        }

        $limits = $fields = [];
        foreach ($input as $index => $value) {
            $field = "bountyLimits/$index";
            $entry = Input::object($value, $field);
            Input::fields($entry, ['id', 'max'], ['id', 'max']);
            $id = Input::id($entry['id'], "$field/id");
            $max = Input::amount($entry['max'], "$field/max");
            if (isset($limits[$id])) {
                Input::bad("$field/id");
            }
            $fields[$id] = "$field/id";
            $limits[$id] = ['id' => $id, 'max' => (string) $max];
        }
        $known = $db->table('ext_currencies')->whereIntegerInRaw('id', array_keys($limits))->pluck('id')->flip()->all();
        foreach ($fields as $id => $path) {
            if (!isset($known[$id])) {
                Input::bad($path);
            }
        }
        ksort($limits, SORT_NUMERIC);

        return array_values($limits);
    }

    /** Apply the strictest ceiling per currency across the winning tag combinations. */
    public static function merge(iterable $groups): array
    {
        $limits = [];
        foreach ($groups as $group) {
            foreach ($group as $entry) {
                $id = $entry['id'];
                $amount = (int) $entry['max'];
                $limits[$id] = isset($limits[$id]) ? min($limits[$id], $amount) : $amount;
            }
        }

        return $limits;
    }
}
