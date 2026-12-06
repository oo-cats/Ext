<?php

declare(strict_types=1);

use Flarum\Extend;
use Flarum\Approval\Event\PostWasApproved;
use Flarum\Discussion\Event\Started;
use Flarum\Likes\Event\PostWasLiked;
use Flarum\Post\Event;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Local\Ext\Invitations\GraduatedCount;
use Local\Ext\Lua\Extend\Scripting;
use Local\Ext\Posts\SentTipCount;
use Local\Ext\Tasks\CurrencyCredit;
use Local\Ext\Tasks\Extend\Tasks;
use Local\Ext\Tasks\LuaCondition;
use Local\Ext\Tasks\LuaEvents;
use Local\Ext\Tasks\LuaFacts;
use Local\Ext\Tasks\PinnedPolicy;
use Local\Ext\Tasks\PostCount;
use Local\Ext\Tasks\PostRechecks;
use Local\Ext\Tasks\ReceivedLikeCount;
use Local\Ext\Tasks\ReceivedReplyCount;
use Local\Ext\Tasks\RegistrationDays;
use Local\Ext\Tasks\ReplyCount;
use Local\Ext\Tasks\TaskApi;
use Local\Ext\Tasks\TaskDefinitions;
use Local\Ext\Tasks\WorkCommand;

return [
    (new Tasks())->condition(PostCount::class)->condition(RegistrationDays::class)
        ->condition(ReceivedReplyCount::class)->condition(ReceivedLikeCount::class)->condition(SentTipCount::class)->condition(GraduatedCount::class)
        ->condition(ReplyCount::class)->condition(LuaCondition::class)->condition(PinnedPolicy::class)
        ->condition(\Local\Ext\Canvas\CanvasCondition::class)->condition(\Local\Ext\Canvas\CanvasLikesCondition::class)
        ->condition(\Local\Ext\Canvas\CanvasDanmakuLikersCondition::class)
        ->condition(\Local\Ext\Invitations\ConfirmedCount::class)->reward(CurrencyCredit::class),
    (new Scripting())->provider(LuaEvents::class)->provider(LuaFacts::class),
    (new Extend\Event())
        ->listen(Started::class, [PostRechecks::class, 'started'])
        ->listen(Event\Posted::class, [PostRechecks::class, 'post'])
        ->listen(Event\Restored::class, [PostRechecks::class, 'post'])
        ->listen(Event\Revised::class, [PostRechecks::class, 'post']),
    (new Extend\Conditional())
        ->whenExtensionEnabled('flarum-likes', fn () => [(new Extend\Event())->listen(PostWasLiked::class, [PostRechecks::class, 'liked'])])
        ->whenExtensionEnabled('flarum-approval', fn () => [(new Extend\Event())->listen(PostWasApproved::class, [PostRechecks::class, 'post'])]),
    (new Extend\Settings())->default(TaskDefinitions::TASK_GROUPS_SETTING, '{}')
        ->serializeToForum('extTaskGroupNames', TaskDefinitions::TASK_GROUPS_SETTING, static fn ($value): object =>
            (object) array_filter(array_map(static fn (array $group) => $group['name'], TaskDefinitions::readTaskGroups($value)),
                static fn (?string $name): bool => $name !== null))
        ->default('local-ext.achievement_group_names', '{}')
        ->serializeToForum('extAchievementGroupNames', 'local-ext.achievement_group_names', static function ($value): object {
            $decoded = json_decode((string) $value, true);
            $names = [];
            foreach (is_array($decoded) ? $decoded : [] as $key => $name) {
                if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_.-]{0,79}$/D', $key) || !is_string($name)) {
                    continue;
                }
                $name = trim($name);
                if ($name !== '' && mb_strlen($name) <= 80) {
                    $names[$key] = $name;
                }
            }

            return (object) $names;
        }),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/forum.js')->css(__DIR__.'/resources/forum.css')
        ->route('/activities', 'ext.activities')
        ->route('/activities/tasks/{id:[0-9]+}', 'ext.activities.task')
        ->route('/activities/achievements', 'ext.activities.achievements')
        ->route('/activities/achievements/{id:[0-9]+}', 'ext.activities.achievement'),
    (new Extend\Frontend('admin'))->js(__DIR__.'/js/admin.js')->css(__DIR__.'/resources/admin.css'),
    (new Extend\Console())->command(WorkCommand::class)
        ->schedule(WorkCommand::class, static fn (ScheduledEvent $event) => $event->everyMinute()),
    (new Extend\Routes('api'))
        ->get('/ext/{resource:tasks}/{action:pending-claims}', 'ext.tasks.pending-claims', TaskApi::class)
        ->get('/ext/{resource:tasks|achievements}', 'ext.task.index', TaskApi::class)
        ->get('/ext/{resource:tasks|achievements}/{id:[0-9]+}', 'ext.task.show', TaskApi::class)
        ->post('/ext/{resource:tasks}/{id:[0-9]+}/{action:check|claims|participations|completions}', 'ext.task.claim', TaskApi::class)
        ->get('/ext/{admin:admin}/{resource:tasks}/{action:capabilities}', 'ext.task.admin.capabilities', TaskApi::class)
        ->get('/ext/{admin:admin}/{resource:tasks}', 'ext.task.admin.index', TaskApi::class)
        ->post('/ext/{admin:admin}/{resource:tasks}', 'ext.task.admin.create', TaskApi::class)
        ->get('/ext/{admin:admin}/{resource:tasks}/{id:[0-9]+}', 'ext.task.admin.show', TaskApi::class)
        ->patch('/ext/{admin:admin}/{resource:tasks}/{id:[0-9]+}', 'ext.task.admin.update', TaskApi::class)
        ->delete('/ext/{admin:admin}/{resource:tasks}/{id:[0-9]+}', 'ext.task.admin.delete', TaskApi::class)
        ->put('/ext/{admin:admin}/{resource:tasks}/{id:[0-9]+}/{action:archival}', 'ext.task.admin.archival', TaskApi::class)
        ->get('/ext/{admin:admin}/{resource:task-groups}', 'ext.task.group.index', TaskApi::class)
        ->post('/ext/{admin:admin}/{resource:task-groups}', 'ext.task.group.create', TaskApi::class)
        ->patch('/ext/{admin:admin}/{resource:task-groups}/{group:[a-z0-9_.-]+}', 'ext.task.group.update', TaskApi::class)
        ->delete('/ext/{admin:admin}/{resource:task-groups}/{group:[a-z0-9_.-]+}', 'ext.task.group.delete', TaskApi::class)
        ->post('/ext/{admin:admin}/{resource:tasks}/{id:[0-9]+}/{action:publications|checks|rechecks}', 'ext.task.admin.publish', TaskApi::class)
        ->post('/ext/{admin:admin}/{resource:achievements}/{id:[0-9]+}/awards', 'ext.task.admin.award', TaskApi::class)
        ->patch('/ext/{admin:admin}/{resource:achievements}/{id:[0-9]+}/awards/{awardId:[0-9]+}', 'ext.task.admin.change-award', TaskApi::class),
];
