<?php

declare(strict_types=1);

namespace Local\Ext\Posts;

use Flarum\Extension\ExtensionManager;
use Flarum\Mentions\Notification\GroupMentionedBlueprint;
use Flarum\Mentions\Notification\PostMentionedBlueprint;
use Flarum\Mentions\Notification\UserMentionedBlueprint;
use Flarum\Notification\AlertableInterface;
use Flarum\Notification\Blueprint\BlueprintInterface;
use Flarum\Notification\Event\Sent;
use Flarum\Notification\Notification;
use Flarum\Post\Post;
use Flarum\Queue\AbstractJob;
use Flarum\Subscriptions\Notification\NewPostBlueprint;
use Flarum\User\User;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Collection;
use s9e\TextFormatter\Utils;

final class ReplyAlertJob extends AbstractJob
{
    /** @param User[] $users */
    public function __construct(private readonly BlueprintInterface&AlertableInterface $blueprint, private readonly array $users)
    {
        parent::__construct();
    }

    public static function reply(BlueprintInterface $blueprint): ?Post
    {
        return match (true) {
            $blueprint instanceof PostMentionedBlueprint => $blueprint->reply,
            $blueprint instanceof NewPostBlueprint,
            $blueprint instanceof UserMentionedBlueprint,
            $blueprint instanceof GroupMentionedBlueprint => $blueprint->post,
            $blueprint instanceof ShortReplyNotification => $blueprint->getSubject(),
            default => null,
        };
    }

    public function handle(ExtensionManager $extensions, Dispatcher $events): void
    {
        $reply = self::reply($this->blueprint);
        $db = $reply->getConnection();
        $db->transaction(function () use ($reply, $db, $extensions, $events): void {
            $post = Post::query()->with('discussion')->lockForUpdate()->find($reply->id);
            if (!$post || $post->hidden_at !== null) {
                return;
            }

            $recipients = User::query()->whereIn('id', array_map(static fn (User $user) => $user->id, $this->users))
                ->where('id', '!=', $post->user_id)->with('groups')->get();
            if ($recipients->isEmpty()) {
                return;
            }
            $type = $this->blueprint::getType();
            $mentionsEnabled = $extensions->isEnabled('flarum-mentions');
            $mentions = $mentionsEnabled ? $post->parsed_content ?? '' : '';
            $postIds = Utils::getAttributeValues($mentions, 'POSTMENTION', 'id');
            $userIds = array_map('intval', Utils::getAttributeValues($mentions, 'USERMENTION', 'id'));
            $groupIds = array_map('intval', Utils::getAttributeValues($mentions, 'GROUPMENTION', 'id'));
            $postsByAuthor = $postIds === [] ? collect() : Post::query()->whereIn('id', $postIds)
                ->whereIn('user_id', $recipients->modelKeys())->with('discussion')->orderBy('id')->get()->groupBy('user_id');
            $parent = $postIds === [] && $userIds === [] && $post->ext_parent_post_id
                ? Post::query()->find($post->ext_parent_post_id) : null;
            $quoteType = $mentionsEnabled ? 'postMentioned' : 'extShortReply';
            $existing = $this->existingAlerts($post, $recipients);
            $users = [];
            foreach ($recipients as $user) {
                if (!self::enabled($user, $type) || !$post->isVisibleTo($user) || isset($existing[$user->id])) {
                    continue;
                }
                $target = ($postsByAuthor[$user->id] ?? collect())->first(
                    static fn (Post $candidate) => $candidate->isVisibleTo($user)
                );
                if (!$target && $parent && $parent->user_id === $user->id && $parent->isVisibleTo($user)) {
                    $target = $parent;
                }
                $preferred = match (true) {
                    $target !== null && self::enabled($user, $quoteType) => $quoteType,
                    in_array($user->id, $userIds, true) && self::enabled($user, 'userMentioned') => 'userMentioned',
                    $groupIds !== [] && self::enabled($user, 'groupMentioned')
                        && array_intersect($groupIds, $user->groups->modelKeys()) !== [] => 'groupMentioned',
                    default => 'newPost',
                };
                if ($preferred === $type && ($type !== 'postMentioned' || $target->id === $this->blueprint->post->id)) {
                    $users[] = $user;
                }
            }

            if ($users !== []) {
                // Native deletion leaves a matching record when an alert is temporarily hidden.
                $ids = array_map(static fn (User $user) => $user->id, $users);
                $known = Notification::matchingBlueprint($this->blueprint)->whereIn('user_id', $ids)
                    ->pluck('user_id')->all();
                $users = array_values(array_filter($users, static fn (User $user) => !in_array($user->id, $known, true)));
            }
            if ($users !== []) {
                Notification::notify($users, $this->blueprint);
                $db->afterCommit(function () use ($events, $users): void {
                    $cache = resolve('cache.store');
                    foreach ($users as $user) {
                        $cache->forget("user.{$user->id}.unread_notification_count");
                        $cache->forget("user.{$user->id}.new_notification_count");
                    }
                    $events->dispatch(new Sent($this->blueprint, $users));
                });
            }
        }, 3);
    }

    private static function enabled(User $user, string $type): bool
    {
        return $user->shouldAlert($type);
    }

    private function existingAlerts(Post $post, Collection $recipients): array
    {
        if ($recipients->isEmpty()) {
            return [];
        }

        $alerts = Notification::query()->whereIn('user_id', $recipients->modelKeys())
            ->where('is_deleted', false)->where(function ($query) use ($post): void {
                $query->where(fn ($query) => $query->whereIn('type', ['userMentioned', 'groupMentioned', 'extShortReply'])
                    ->where('subject_id', $post->id))
                    ->orWhere(fn ($query) => $query->where('type', 'postMentioned')
                        ->where('data->discussionId', (int) $post->discussion_id)->where('data->replyNumber', (int) $post->number))
                    ->orWhere(fn ($query) => $query->where('type', 'newPost')
                        ->where('subject_id', $post->discussion_id)->where('data->postNumber', (int) $post->number));
            })->get(['user_id', 'type'])->groupBy('user_id');

        return $recipients->filter(static fn (User $user) => isset($alerts[$user->id])
            && $alerts[$user->id]->contains(static fn (Notification $alert) => self::enabled($user, $alert->type)))
            ->keyBy('id')->all();
    }
}
