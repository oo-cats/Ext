<?php

declare(strict_types=1);

use Flarum\Api\Resource\PostResource;
use Flarum\Api\Schema;
use Flarum\Extend;
use Flarum\Post\Event\Saving;
use Flarum\Settings\Event\Saving as SettingsSaving;
use Local\Ext\Posts\DraftController;
use Local\Ext\Posts\DraftTargets;

return [
    (new Extend\Settings())->default(DraftController::LIMIT_SETTING, (string) DraftController::DEFAULT_LIMIT),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/drafts.js'),
    (new Extend\Frontend('forum'))
        ->route('/drafts', 'ext.drafts')
        ->js(__DIR__.'/js/draft-box.js')
        ->css(__DIR__.'/resources/drafts.css'),
    (new Extend\Routes('api'))
        ->get('/ext/drafts', 'ext.drafts.list', DraftController::class)
        ->get('/ext/drafts/{id:[a-f0-9]{32}}', 'ext.drafts.show', DraftController::class)
        ->put('/ext/drafts/{id:[a-f0-9]{32}}', 'ext.drafts.save', DraftController::class)
        ->patch('/ext/drafts/{id:[a-f0-9]{32}}', 'ext.drafts.convert', DraftController::class)
        ->delete('/ext/drafts/{id:[a-f0-9]{32}}', 'ext.drafts.delete', DraftController::class),
    (new Extend\ApiResource(PostResource::class))->fields(static fn () => [
        Schema\Integer::make('extDraftReplyToPostId')->writableOnCreate()->visible(false)->set(static function (): void {}),
    ]),
    (new Extend\Event())
        ->listen(Saving::class, [DraftTargets::class, 'validateReply'])
        ->listen(SettingsSaving::class, [DraftController::class, 'validateLimit']),
];
