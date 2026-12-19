<?php

declare(strict_types=1);

namespace Local\Ext\Tasks;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\DisplayAmount;
use Local\Ext\Common\Input;
use Local\Ext\Common\MemberNotices;

final readonly class ActivityNotices
{
    public function __construct(private ConnectionInterface $db) {}

    public function completed(object $completion, array $definition, string $now): void
    {
        $deadline = TaskPeriod::deadline($definition, Input::decode($completion->fact_window));
        $pending = $definition['rewards'] !== [] && ($deadline === null || $deadline > $now);
        $remindAt = null;
        if ($pending && $deadline !== null) {
            $cutoff = strtotime($deadline) - 86400;
            $remindAt = self::sqlTime($cutoff > strtotime($now) ? gmdate('Y-m-d\TH:i:s\Z', $cutoff) : $deadline);
        }

        MemberNotices::record($this->db, $completion->user_id, 'task', self::taskKey((array) $completion),
            $this->taskContent((array) $completion, $definition, $pending ? 'pending' : ($definition['rewards'] === [] ? 'completed' : 'expired'), $deadline),
            remindAt: $remindAt);
    }

    public function claimed(array $key, array $definition): void
    {
        MemberNotices::record($this->db, $key['user_id'], 'task', self::taskKey($key), $this->taskContent($key, $definition, 'claimed'),
            create: false, unread: false, cancelPending: true);
    }

    public function due(int $limit): void
    {
        $due = $this->db->table(MemberNotices::TABLE)->where('kind', 'task')->where('remind_at', '<=', gmdate('Y-m-d H:i:s'));
        $batch = (clone $due)->orderBy('remind_at')->orderBy('id')->limit($limit)->get(['id', 'user_id']);
        foreach ($batch as $candidate) {
            $this->db->transaction(function () use ($candidate, $due): void {
                // Claim, payout and reminder use the same order: recipient before notification.
                if ($this->db->table('users')->where('id', $candidate->user_id)->lockForUpdate()->first(['id']) === null) {
                    return;
                }
                $notice = (clone $due)->where('id', $candidate->id)->lockForUpdate()->first(['notice_key']);
                if ($notice === null) {
                    return;
                }
                [$id, $period] = explode(':', $notice->notice_key, 2);
                $key = ['user_id' => $candidate->user_id, 'task_id' => $id, 'period_key' => $period];
                $completion = $this->db->table('ext_task_completions as completion')
                    ->join('ext_task_revisions as revision', static fn ($join) => $join
                        ->on('revision.definition_id', '=', 'completion.task_id')->on('revision.revision', '=', 'completion.definition_revision'))
                    ->where(['completion.user_id' => $key['user_id'], 'completion.task_id' => $id, 'completion.period_key' => $period])
                    ->first(['completion.fact_window', 'revision.definition']);
                if ($completion === null) {
                    (clone $due)->where('id', $candidate->id)->update(['remind_at' => null]);

                    return;
                }
                $definition = Input::decode($completion->definition);
                if ($this->db->table('ext_task_claims')->where($key)->exists()) {
                    $this->claimed($key, $definition);

                    return;
                }
                $deadline = TaskPeriod::deadline($definition, Input::decode($completion->fact_window));
                $expiring = $deadline !== null && $deadline > Progress::now();
                MemberNotices::record($this->db, $key['user_id'], 'task', $notice->notice_key,
                    $this->taskContent($key, $definition, $expiring ? 'expiring' : 'expired', $deadline), create: false, unread: $expiring,
                    remindAt: $expiring ? self::sqlTime($deadline) : null, cancelPending: !$expiring);
            }, 3);
        }
    }

    public function achievement(array $award, array $definition, bool $refresh = false, ?array $paid = null): void
    {
        $revoked = $award['status'] === 'revoked';
        $title = $revoked ? '成就已撤销' : ((int) $award['revision'] === 1 ? '获得成就' : '成就已恢复');
        $detail = match ($award['reward_status']) {
            'pending', 'blocked' => '奖励处理中',
            'paused' => '奖励已暂停',
            'paid' => $paid === null ? '奖励已发放' : '奖励已发放 · '.$this->rewardText($paid, settled: true),
            default => '',
        };
        MemberNotices::record($this->db, $award['user_id'], 'achievement', 'award:'.$award['id'].':'.$award['revision'], [
            'title' => $title.' · '.$definition['title'], 'detail' => $revoked ? '' : $detail,
            'route' => 'ext.activities.achievement', 'routeParams' => ['id' => (string) $award['achievement_id']],
        ], create: !$refresh, unread: !$refresh);
    }

    private function taskContent(array $key, array $definition, string $state, ?string $deadline = null): array
    {
        $title = match ($state) {
            'claimed' => '已领取',
            'expired' => '已达成，领奖已截止',
            'expiring' => '即将截止领奖',
            default => '已达成',
        };
        $pending = in_array($state, ['pending', 'expiring'], true);
        $detail = $pending ? '可领 '.$this->rewardText($definition['rewards']) : '';
        if ($pending && $deadline !== null) {
            $date = (new DateTimeImmutable($deadline))->setTimezone(new DateTimeZone($definition['timeZone']));
            $detail .= ' · 截止 '.$date->format('m月d日 H:i');
        }

        return ['title' => $definition['title'].' · '.$title, 'detail' => $detail, 'route' => 'ext.activities.task',
            'routeParams' => ['id' => (string) $key['task_id'], 'periodKey' => $key['period_key'], ...($pending ? ['focus' => 'claim'] : [])]];
    }

    private static function taskKey(array $key): string
    {
        return $key['task_id'].':'.$key['period_key'];
    }

    private static function sqlTime(string $iso): string
    {
        return str_replace(['T', 'Z'], [' ', ''], $iso);
    }

    private function rewardText(array $rewards, bool $settled = false): string
    {
        $amounts = [];
        foreach ($rewards as $reward) {
            $params = (array) ($settled ? $reward['receipt'] : $reward['params']);
            $amounts[] = $reward['typeKey'] === 'currency.credit' ? $params : ['label' => $params['label'] ?? '奖励'];
        }
        $ids = array_column(array_slice($amounts, 0, 2), 'currencyId');
        $currencies = $ids === [] ? [] : $this->db->table('ext_currencies')->whereIn('id', $ids)->get(['id', 'name', 'scale'])->keyBy('id');
        $labels = [];
        foreach (array_slice($amounts, 0, 2) as $params) {
            $currency = isset($params['currencyId']) ? ($currencies[$params['currencyId']] ?? null) : null;
            $labels[] = $currency === null ? ($params['label'] ?? '奖励') : DisplayAmount::format((string) $params['amount'], (int) $currency->scale).' '.$currency->name;
        }

        return implode('、', $labels).(count($rewards) > 2 ? '等 '.count($rewards).' 项' : '');
    }
}
