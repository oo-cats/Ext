<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

use Flarum\User\Event\Deleted;

final readonly class Accounts
{
    public function __construct(private Board $boards, private Room $rooms) {}

    public function handle(Deleted $event): void
    {
        $user = (int) $event->user->id;
        foreach ($this->boards->table('boards')->orderBy('id')->pluck('id') as $boardId) {
            $this->boards->db->transaction(function () use ($user, $boardId) {
                $board = $this->boards->table('boards')->where('id', $boardId)->lockForUpdate()->first();
                if (!$board) {
                    return;
                }
                $layers = $this->boards->table('layers')->where('board_id', $boardId);
                $authored = (clone $layers)->where('author_id', $user);
                $likes = $this->boards->table('likes')->where('user_id', $user);
                $affected = (clone $layers)->whereIn('id', (clone $likes)->select('layer_id'))
                    ->pluck('author_id')->all();
                $changed = (clone $authored)->exists();
                $likes->whereIn('layer_id', (clone $layers)->select('id'))->delete();
                $authored->update(['author_id' => null]);
                $periods = $this->boards->table('periods')->where('board_id', $boardId)->select('id');
                $votes = $this->boards->table('danmaku_likes')->where('user_id', $user);
                $danmakuAuthors = $this->boards->table('danmaku as message')
                    ->join('ext_canvas_danmaku_likes as vote', fn ($join) => $join->on('vote.period_id', '=', 'message.period_id')
                        ->on('vote.seq', '=', 'message.seq'))
                    ->where('vote.user_id', $user)->whereIn('message.period_id', $periods)
                    ->whereNotNull('message.author_id')->distinct()->pluck('message.author_id')->all();
                $changed = $changed || $this->boards->table('danmaku')->whereIn('period_id', $periods)->where('author_id', $user)->exists();
                $votes->whereIn('period_id', $periods)->delete();
                $this->boards->table('danmaku')->where('author_id', $user)->whereIn('period_id', $periods)->update(['author_id' => null]);
                if ($seat = $this->boards->table('seats')->where('session_id', $board->session_id)->where('user_id', $user)->value('id')) {
                    $this->rooms->release($board, $seat);
                }
                foreach ($this->boards->table('drafts')->where('board_id', $boardId)->where('author_id', $user)->get() as $draft) {
                    $this->boards->deleteDraft($draft);
                }
                if ($changed || $affected || $danmakuAuthors) {
                    $this->boards->factsChanged($board, [...$affected, ...$danmakuAuthors, $user]);
                }
            }, 3);
        }
    }
}
