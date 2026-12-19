<?php

declare(strict_types=1);

namespace Local\Ext\Common;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Laminas\Diactoros\Response\JsonResponse;
use Local\Ext\Wallet\Ledger;

final class OperationsOverview extends Api
{
    public function __construct(private readonly ConnectionInterface $db, private readonly Ledger $ledger,
        private readonly Tokens $tokens) {}

    protected function dispatch(User $actor, string $method, array $route, array $query, array $body): JsonResponse
    {
        self::authorize($actor, 'operations.view');
        $detail = isset($route['detail']);
        if ($detail) self::authorize($actor, 'wallet.audit');
        $fields = ['from', 'until'];
        Input::fields($query, $detail ? [...$fields, 'currencyId', 'cursor', 'limit'] : $fields,
            $detail ? [...$fields, 'currencyId'] : $fields);
        $from = Input::time($query['from'], 'from');
        $until = Input::time($query['until'], 'until');
        // Allow one extra hour for local calendars spanning the end of daylight saving time.
        if (!$from || !$until || $from >= $until || strtotime($until) - strtotime($from) > 31 * 86400 + 3600) {
            Input::bad('until');
        }
        $entries = $this->entries($from, $until);
        if ($detail) {
            $entries->where('currency_id', Input::id($query['currencyId'], 'currencyId'));
            [$rows, $next] = $this->tokens->page($entries, $query, 'ledger-check:'.$actor->id, true, 'transaction_id');
            return $this->response($rows->map(static fn ($row) => self::amounts($row) + [
                'id' => (string) $row->transaction_id, 'postedAt' => Input::iso($row->posted_at),
            ])->all(), meta: ['nextCursor' => $next]);
        }

        $totals = $this->db->query()->fromSub($entries, 'entries')->select('currency_id')
            ->selectRaw('SUM(issued) AS issued, SUM(redeemed) AS redeemed, SUM(circulation) AS circulation,
                SUM(imbalance) AS imbalance, SUM(imbalance <> 0) AS anomalies, COUNT(*) AS transactions')
            ->groupBy('currency_id')->orderBy('currency_id')->get();
        $currencies = $this->ledger->currencyMetadata($totals->pluck('currency_id')->all());
        return $this->response([
            'workers' => $this->workers(),
            'currencies' => $totals->map(static fn ($row) => self::amounts($row) + [
                'currency' => $currencies->{$row->currency_id}, 'anomalies' => (int) $row->anomalies,
                'transactions' => (int) $row->transactions,
            ])->all(),
        ]);
    }

    // Group before adding totals so two opposite errors cannot conceal each other.
    private function entries(string $from, string $until): Builder
    {
        return $this->db->table('ext_ledger_lines')
            ->where('posted_at', '>=', gmdate('Y-m-d H:i:s', strtotime($from)))
            ->where('posted_at', '<', gmdate('Y-m-d H:i:s', strtotime($until)))
            ->groupBy('currency_id', 'transaction_id')->select('currency_id', 'transaction_id')
            ->selectRaw("MIN(posted_at) AS posted_at,
                -SUM(IF(account_key = 'system:issue', amount, 0)) AS issued,
                SUM(IF(account_key = 'system:sink', amount, 0)) AS redeemed,
                SUM(IF(account_key NOT IN ('system:issue','system:sink'), amount, 0)) AS circulation,
                SUM(amount) AS imbalance");
    }

    private static function amounts(object $row): array
    {
        return ['issued' => (string) $row->issued, 'redeemed' => (string) $row->redeemed,
            'circulation' => (string) $row->circulation, 'imbalance' => (string) $row->imbalance];
    }

    private function workers(): array
    {
        $db = $this->db;
        $last = $db->table('ext_worker_runs')->pluck('finished_at', 'worker');
        $queues = [
            'invitations' => [$db->table('ext_invitations')->whereNotNull('next_run_at')->orWhere('reward_status', 'blocked'),
                'next_run_at', "reward_status = 'blocked'"],
            'achievements' => [$db->table('ext_achievement_awards')->whereIn('reward_status', ['pending', 'blocked']),
                'retry_at', "reward_status = 'blocked'"],
            'rechecks' => [$db->table('ext_task_rechecks')->whereIn('state', ['pending', 'running', 'blocked']),
                "IF(state = 'running', lease_until, due_at)", "state = 'blocked'"],
            'bounties' => [$db->table('ext_bounties')->where('status', 'open')->where(static fn ($q) =>
                $q->where('next_run_at', '<=', gmdate('Y-m-d H:i:s'))->orWhereNotNull('last_error_code')),
                'next_run_at', 'last_error_code IS NOT NULL'],
            'exports' => [$db->table('ext_document_exports')->whereIn('status', ['queued', 'rendering', 'failed']),
                "IF(status = 'rendering', lease_until, created_at)", "status = 'failed'"],
            'notices' => [$db->table(MemberNotices::TABLE)->whereNotNull('next_run_at'), 'next_run_at', 'attempts > 0'],
            'canvas' => [$db->table('ext_canvas_boards')->whereColumn('head_revision', '<>', 'visible_revision')
                ->orWhereNull('visible_revision')->orWhereNotNull('render_error'), 'render_due', 'render_error IS NOT NULL'],
            'followers' => [$db->table('ext_wiki_follow_updates'), 'NULL', 'FALSE'],
        ];
        $rows = [];
        foreach ($queues as $key => [$query, $due, $error]) {
            $row = $query->selectRaw("COUNT(*) AS total, SUM($error) AS failed,
                MIN(IF(NOT ($error) AND $due <= UTC_TIMESTAMP(), $due, NULL)) AS oldest")->first();
            $rows[] = ['key' => $key, 'pending' => $row->total - (int) $row->failed,
                'failed' => (int) $row->failed, 'oldest' => Input::iso($row->oldest),
                'last' => Input::iso($last[$key === 'rechecks' ? 'achievements' : $key] ?? null)];
        }
        return $rows;
    }
}
