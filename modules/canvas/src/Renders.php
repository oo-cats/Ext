<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

use Local\Ext\Common\Input;

/** The desired head revision is durable. One renewable claim fences each promotion. */
final readonly class Renders
{
    public function __construct(private Board $boards, private Artwork $art) {}

    public function run(string $boardId, bool $rebuild): bool
    {
        $claimed = $this->boards->db->transaction(function () use ($boardId, $rebuild): ?array {
            $query = $this->boards->table('boards')->where('id', $boardId);
            $board = $query->lockForUpdate()->first();
            if (!$board || !Input::decode($board->settings)['enabled']
                || ($board->render_revision === $board->head_revision && $board->render_due !== null && $board->render_due > Board::now())) {
                return null;
            }
            $version = $this->boards->revision($board, $board->head_revision);
            if (!$rebuild && $board->visible_revision === $board->head_revision && $this->art->complete($version)) {
                return null;
            }
            $token = Board::token();
            $query->update(['render_revision' => $board->head_revision, 'render_token' => $token,
                'render_due' => Board::now(120), 'render_error' => null]);
            return [$board, $version, $token];
        }, 3);
        if (!$claimed) {
            return true;
        }
        [$board, $version, $token] = $claimed;
        $owned = fn () => $this->boards->table('boards')->where('id', $boardId)->where('generation', $board->generation)
            ->where('current_period_id', $board->current_period_id)
            ->where('head_revision', $version->revision)->where('render_revision', $version->revision)->where('render_token', $token);
        return $this->finish($version, $owned);
    }

    public function runArchives(): bool
    {
        $id = $this->boards->table('periods')->whereNotNull('closed_at')->whereNotNull('archive_render_due')
            ->where('archive_render_due', '<=', $this->boards->databaseNow())->orderBy('archive_render_due')->orderBy('id')->value('id');
        return $id === null || $this->runArchive((string) $id);
    }

    public function runArchive(string $periodId): bool
    {
        $claimed = $this->boards->db->transaction(function () use ($periodId): ?array {
            $query = $this->boards->table('periods')->where('id', $periodId);
            $period = $query->lockForUpdate()->first();
            if (!$period || $period->closed_at === null || $period->archive_render_due === null
                || $period->archive_render_due > $this->boards->databaseNow()) {
                return null;
            }
            $version = $this->boards->table('board_revisions')->where('board_id', $period->board_id)->where('period_id', $period->id)
                ->where('revision', $period->archive_head_revision)->first();
            if (!$version) {
                throw new \RuntimeException('Missing canvas archive revision.');
            }
            $token = Board::token();
            $query->update(['archive_render_token' => $token, 'archive_render_due' => Board::now(120), 'archive_render_error' => null]);
            return [$version, $token];
        }, 3);
        if (!$claimed) {
            return true;
        }
        [$version, $token] = $claimed;
        $owned = fn () => $this->boards->table('periods')->where('id', $periodId)->where('board_id', $version->board_id)
            ->where('archive_head_revision', $version->revision)->where('archive_render_token', $token);
        return $this->finish($version, $owned, 'archive_');
    }

    private function finish(object $version, callable $owned, string $prefix = ''): bool
    {
        $due = $prefix.'render_due';
        $nextRenewal = 0;
        $renew = static function () use ($owned, $due, &$nextRenewal): void {
            if (time() < $nextRenewal) {
                return;
            }
            $query = $owned()->where($due, '>', Board::now());
            if ($query->update([$due => Board::now(120)]) === 0 && !$query->exists()) {
                throw new \RuntimeException('Canvas render claim expired.');
            }
            $nextRenewal = time() + 15;
        };
        try {
            if ($prefix === '' || !$this->art->complete($version)) {
                $this->art->render($version, $renew);
            }
            $owned()->where($due, '>', Board::now())->update([
                $prefix.'visible_revision' => $version->revision, $prefix.'render_token' => null, $due => null,
            ]);
            return true;
        } catch (\Throwable $error) {
            $stillOwned = $owned()->update([$prefix.'render_error' => 'render_failed', $prefix.'render_token' => null, $due => Board::now(15)]);
            return $stillOwned === 0;
        }
    }
}
