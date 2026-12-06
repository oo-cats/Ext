<?php

declare(strict_types=1);

namespace Local\Ext\Canvas;

use Flarum\User\User;
use Local\Ext\Common\ApiError;

final readonly class ArchiveAccess
{
    public function __construct(private Periods $periods, private ArchiveMarkup $markup) {}

    public function period(object $board, User $actor, string $periodId, ?string $postId): object
    {
        $period = $this->periods->period($board, $periodId);
        if ($postId !== null) {
            if ($period->closed_at === null) {
                throw new ApiError('period_unavailable', 404);
            }
            $this->markup->assertPostAccess($actor, $postId, (string) $board->id, $periodId);
        } elseif ($period->closed_at !== null && !Board::allow($actor, 'manage')) {
            throw new ApiError('period_unavailable', 404);
        }
        return $period;
    }

    public static function postPath(string $postId, string $boardId, string $periodId): string
    {
        return 'ext/canvas/posts/'.$postId.'/boards/'.$boardId.'/periods/'.$periodId;
    }
}
