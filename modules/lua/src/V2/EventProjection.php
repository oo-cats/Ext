<?php

declare(strict_types=1);

namespace Local\Ext\Lua\V2;

use Flarum\Discussion\Discussion;
use Flarum\User\User;
use Local\Ext\Canvas\Board;
use Local\Ext\Common\ApiError;
use Local\Ext\Wiki\WikiPost;

final class EventProjection
{
    private const FIELDS = [
        'wiki.fields.updated' => ['discussion_id', 'contribution_id', 'fields_changed', 'related_added', 'related_removed'],
        'posts.acknowledgement.updated' => ['discussion_id', 'accepted', 'topic_id'],
        'eligibility.changed' => ['user_id', 'action', 'key'],
        'tasks.completed' => ['task_id', 'completion_id', 'period_key'],
        'tasks.claimed' => ['task_id', 'claim_id', 'period_key'],
        'achievements.awarded' => ['achievement_id', 'award_id'],
        'shop.order.completed' => ['order_id', 'product_id'],
        'canvas.layer.published' => ['board_id', 'board_revision', 'layer_id', 'layer_revision', 'first_publication'],
        'canvas.layer.like_changed' => ['board_id', 'layer_id', 'liked', 'facts_revision'],
        'canvas.board.changed' => ['board_id', 'board_revision', 'operation', 'generation'],
        'shop.order.refunded' => ['order_id', 'product_id'],
    ];

    public static function forActor(array $event, User $actor, array $grant, ?Board $canvas = null): ?array
    {
        $subject = isset($event['subject_id']) ? (string) $event['subject_id'] : null;
        if ((isset($grant['user_ids']) && ($subject === null || !in_array($subject, $grant['user_ids'], true)))
            || ($subject !== null && !User::query()->whereVisibleTo($actor)->whereKey($subject)->exists())) {
            return null;
        }
        [$kind, $id] = array_pad(explode(':', $event['scope'], 2), 2, null);
        if ($kind === 'wiki' && ((isset($grant['wiki_ids']) && !in_array($id, $grant['wiki_ids'], true))
                || !WikiPost::browsableDiscussions($actor)->whereKey($id)->exists())) {
            return null;
        }
        if ($kind === 'topic' && ((isset($grant['discussion_ids']) && !in_array($id, $grant['discussion_ids'], true))
                || !Discussion::query()->whereVisibleTo($actor)->whereKey($id)->exists())) {
            return null;
        }
        if ($kind === 'eligibility' && !in_array($id, $grant['eligibility_keys'] ?? [], true)) {
            return null;
        }

        if ($kind === 'canvas') {
            if (!in_array($id, $grant['canvas_ids'] ?? [], true)) {
                return null;
            }
            if ($canvas === null) {
                return null;
            }
            try {
                $canvas->get($id, $actor, disabled: $event['kind'] === 'canvas.board.changed' && Board::allow($actor, 'manage'));
            } catch (ApiError) {
                return null;
            }
        }

        $fields = (int) $event['version'] === 1 ? (self::FIELDS[$event['kind']] ?? null) : null;
        if ($fields !== null) {
            $event['data'] = (object) array_intersect_key((array) $event['data'], array_flip($fields));
        }

        return [...$event, 'subject_id' => $subject];
    }
}
