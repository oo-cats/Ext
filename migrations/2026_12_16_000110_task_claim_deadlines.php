<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Local\Ext\Common\Input;
use Local\Ext\Tasks\TaskPeriod;

$indexes = [
    'ext_task_completions' => ['pending_until', 'ext_pending_claims', 'id'],
    'ext_task_claims' => ['period_ends_at', 'ext_current_claims', 'task_id'],
];

return [
    'up' => static function (Builder $schema) use ($indexes): void {
        foreach ($indexes as $name => [$column]) {
            if (!$schema->hasColumn($name, $column)) {
                $schema->table($name, static fn (Blueprint $t) => $t->dateTime($column)->nullable());
            }
        }
        $db = $schema->getConnection();
        // Use the original terms and PHP time zones even if the MySQL time zone tables are empty.
        $write = static function (string $name, string $column, array $dates) use ($db): void {
            if (!$dates) return;
            $table = $db->getQueryGrammar()->wrapTable($name);
            $bindings = [];
            foreach ($dates as $id => $date) {
                $bindings[] = $id;
                $bindings[] = $date === null ? '9999-12-31 23:59:59' : str_replace(['T', 'Z'], [' ', ''], $date);
            }
            $cases = str_repeat(' WHEN ? THEN ?', count($dates));
            $ids = implode(',', array_fill(0, count($dates), '?'));
            $db->update("UPDATE $table SET $column = CASE id $cases END WHERE id IN ($ids)", [...$bindings, ...array_keys($dates)]);
        };
        $db->table('ext_task_completions as c')
            ->join('ext_task_revisions as r', static fn ($join) => $join->on('r.definition_id', '=', 'c.task_id')
                ->on('r.revision', '=', 'c.definition_revision'))
            ->leftJoin('ext_task_claims as p', static fn ($join) => $join->on('p.user_id', '=', 'c.user_id')
                ->on('p.task_id', '=', 'c.task_id')->on('p.period_key', '=', 'c.period_key'))
            ->select('c.id', 'c.period_key', 'c.fact_window', 'c.confirmed_at', 'r.definition', 'p.id as claim_id')
            ->chunkById(250, static function ($rows) use ($write): void {
                $pending = $claimed = [];
                foreach ($rows as $row) {
                    $terms = Input::decode($row->definition);
                    if ($row->claim_id !== null) {
                        $end = TaskPeriod::byKey($terms, $row->period_key, Input::iso($row->confirmed_at))[3];
                        $claimed[$row->claim_id] = $end ? TaskPeriod::utc($end) : null;
                    } elseif ($terms['rewards']) {
                        $pending[$row->id] = TaskPeriod::deadline($terms, Input::decode($row->fact_window));
                    }
                }
                $write('ext_task_completions', 'pending_until', $pending);
                $write('ext_task_claims', 'period_ends_at', $claimed);
            }, 'c.id', 'id');
        foreach ($indexes as $name => [$column, $index, $last]) {
            if (!$schema->hasIndex($name, $index)) {
                $schema->table($name, static fn (Blueprint $t) => $t->index(['user_id', $column, $last], $index));
            }
        }
    },
    'down' => static function (Builder $schema) use ($indexes): void {
        foreach ($indexes as $name => [$column, $index]) {
            $schema->table($name, static function (Blueprint $t) use ($column, $index): void {
                $t->dropIndex($index);
                $t->dropColumn($column);
            });
        }
    },
];
