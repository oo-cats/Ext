<?php

declare(strict_types=1);

use Flarum\Api\Resource\DiscussionResource;
use Flarum\Api\Resource\ForumResource;
use Local\Ext\Wiki\BangumiApi;
use Local\Ext\Wiki\CollectionApi;
use Local\Ext\Wiki\ForumFields;
use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Saving as DiscussionSaving;
use Flarum\Api\Schema;
use Flarum\Extend;
use Flarum\Post\Post;
use Local\Ext\Attachments\AttachmentScope;
use Local\Ext\Attachments\PostAccess;
use Local\Ext\Wiki\WikiImages;
use Local\Ext\Wiki\ArticleDocument;
use Local\Ext\Wiki\Defaults;
use Local\Ext\Wiki\EntryPolicy;
use Local\Ext\Wiki\Markup;
use Local\Ext\Wiki\Extend\NativeWiki;
use Local\Ext\Wiki\Extend\Wiki;
use Local\Ext\Wiki\Services;
use Local\Ext\Wiki\WikiApi;
use Local\Ext\Wiki\ProposalApi;
use Local\Ext\Wiki\WikiPost;
use Local\Ext\Wiki\WikiTags;

return [
    (new Extend\Notification())
        ->type(\Local\Ext\Wiki\ProposalNotice::class, ['alert'])
        ->type(\Local\Ext\Wiki\ProposalQueueNotice::class, ['alert']),
    (new Extend\ModelVisibility(\Local\Ext\Common\MemberNotice::class))
        ->scope(\Local\Ext\Wiki\ProposalNoticeVisibility::class),
    (new Extend\ApiResource(\Flarum\Api\Resource\NotificationResource::class))
        ->endpoint(['show', 'update'], \Local\Ext\Wiki\ProposalNoticeVisibility::guard(...)),
    (new Extend\ApiResource(\Flarum\Api\Resource\UserResource::class))
        ->field('unreadNotificationCount', static fn (Schema\Integer $field) => $field->serialize(
            static fn (int $count, \Flarum\Api\Context $ctx): int => \Local\Ext\Wiki\ProposalNoticeVisibility::checkedCount($count, $ctx, false)))
        ->field('newNotificationCount', static fn (Schema\Integer $field) => $field->serialize(
            static fn (int $count, \Flarum\Api\Context $ctx): int => \Local\Ext\Wiki\ProposalNoticeVisibility::checkedCount($count, $ctx, true))),
    (new Extend\Formatter())->configure([\Local\Ext\Wiki\Export\StableReferences::class, 'configure']),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/stable-references.js'),
    (new \Local\Ext\Common\Extend\Revisions())->type('wiki', 'Wiki', static function ($q, $actor): void {
        $q->whereIn('subject', \Local\Ext\Wiki\WikiPost::collaborativeDiscussions($actor)
            ->selectRaw("COALESCE(ext_wiki_history_key, CONCAT('discussion:', id))"));
        \Local\Ext\Wiki\WikiRevisionIndex::visible($q, $actor);
    }, unavailable: 'revision_use_proposal', describe: static function ($actor, $rows, $db): void {
        $sources = WikiPost::collaborativeDiscussions($actor)
            ->whereIn($db->raw("COALESCE(ext_wiki_history_key, CONCAT('discussion:', id))"), $rows->pluck('subject')->unique()->all())
            ->get(['id','ext_wiki_history_key','ext_document_type'])
            ->keyBy(static fn ($entry) => \Local\Ext\Wiki\WikiRevisions::subject($entry));
        $titles = $db->table('ext_wiki_revision_headers')->whereIntegerInRaw('commit_id', $rows->pluck('id')->all())
            ->pluck('title', 'commit_id');
        foreach ($rows as $row) {
            $entry = $sources[$row->subject] ?? null;
            if (!$entry) continue;
            $row->entryId = (string) $entry->id;
            $row->label = $titles[$row->id] ?? null;
            $row->typeName = WikiPost::isDiscussion($entry) ? 'Wiki' : '共编文章';
        }
    }),
    ...require __DIR__.'/library.php',
    ...require __DIR__.'/export.php',
    require __DIR__.'/bylines.php',
    (new Extend\User())->registerPreference('extAutoByline', static fn (mixed $value): bool => $value === true, false),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/bylines.js')->css(__DIR__.'/resources/bylines.css'),
    (new Extend\ServiceProvider())->register(Services::class),
    (new Wiki())->entryType(Defaults::entryType()),
    (new \Local\Ext\Posts\Extend\Documents())->type(ArticleDocument::class, ArticleDocument::definition()),
    new NativeWiki(),
    new AttachmentScope(WikiImages::SCOPE, PostAccess::class),
    new AttachmentScope(\Local\Ext\Wiki\WikiRevisionMedia::PENDING, \Local\Ext\Wiki\ProposalMediaAccess::class),
    new AttachmentScope(\Local\Ext\Wiki\WikiRevisionMedia::PUBLISHED, \Local\Ext\Wiki\WikiRevisionMedia::class),
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/forum.js')->css(__DIR__.'/resources/directory.css')
        ->css(__DIR__.'/resources/covers.css')
        ->route('/wiki', 'ext.wiki'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/review-content.js'),
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/review-panel.js')->css(__DIR__.'/resources/review-panel.css'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/reviews.js')
        ->route('/wiki/proposals', 'ext.wiki.proposals')
        ->route('/wiki/proposals/{id}', 'ext.wiki.proposal')
        ->route('/wiki/history/{entry}', 'ext.wiki.history'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/citations.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/bibliography.js')->css(__DIR__.'/resources/bibliography.css'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/bangumi.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/collection.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/content.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/autocomplete.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/field-editor.js')->css(__DIR__.'/resources/field-editor.css'),
    (new Extend\Frontend('admin'))->css(__DIR__.'/resources/directory.css'),
    (new Extend\Formatter())
        ->configure([Markup::class, 'configure'])
        ->parse([Markup::class, 'parse'])
        ->render([Markup::class, 'render']),
    (new Extend\ApiResource(ForumResource::class))->fields(ForumFields::class),
    (new Extend\ApiResource(DiscussionResource::class))->fields(static fn () => [
        Schema\Integer::make('extWikiBaseRevisionId')->property('ext_wiki_head_commit_id')->visible(WikiPost::isCollaborative(...)),
        Schema\Integer::make('extWikiRevision')->property('ext_wiki_revision')->visible(WikiPost::isCollaborative(...)),
    ]),
    (new Extend\Routes('api'))
        ->post('/ext/wiki/bangumi/{action:search|preview|apply}', 'ext.wiki.bangumi', BangumiApi::class)
        ->post('/ext/wiki/preview', 'ext.wiki.preview', \Local\Ext\Wiki\Preview::class)
        ->get('/ext/wiki/{resource:categories}', 'ext.wiki.categories', WikiApi::class)
        ->get('/ext/wiki/{search:suggestions|tag-suggestions}', 'ext.wiki.suggestions', WikiApi::class)
        ->get('/ext/wiki/proposals', 'ext.wiki.proposals.index', ProposalApi::class)
        ->get('/ext/wiki/proposals/{summary:summary}', 'ext.wiki.proposals.summary', ProposalApi::class)
        ->put('/ext/wiki/proposals/{proposalId:[0-9]+}/{assignee:assignee}', 'ext.wiki.proposals.assign', ProposalApi::class)
        ->delete('/ext/wiki/proposals/{proposalId:[0-9]+}/{assignee:assignee}', 'ext.wiki.proposals.release', ProposalApi::class)
        ->post('/ext/wiki/proposals/{joint:merge-together}', 'ext.wiki.proposals.joint', ProposalApi::class)
        ->post('/ext/wiki/proposals', 'ext.wiki.proposals.create', ProposalApi::class)
        ->get('/ext/wiki/proposals/{proposalId:[0-9]+}', 'ext.wiki.proposals.show', ProposalApi::class)
        ->patch('/ext/wiki/proposals/{proposalId:[0-9]+}', 'ext.wiki.proposals.update', ProposalApi::class)
        ->post('/ext/wiki/proposals/{proposalId:[0-9]+}/{action:merge|rebase|close|comment|request-changes|approve|request-review}', 'ext.wiki.proposals.action', ProposalApi::class)
        ->get('/ext/wiki/proposals/{proposalId:[0-9]+}/{activity:activity}', 'ext.wiki.proposals.activity', ProposalApi::class)
        ->get('/ext/wiki/proposals/{proposalId:[0-9]+}/candidates/{candidateId:[0-9]+}', 'ext.wiki.proposals.candidate', ProposalApi::class)
        ->post('/ext/wiki/entries/{entryId:[0-9]+}/{undo:revert}', 'ext.wiki.history.revert', ProposalApi::class)
        ->get('/ext/wiki/entries/{entryId:[0-9]+}/history', 'ext.wiki.history.index', ProposalApi::class)
        ->get('/ext/wiki/entries/{entryId:[0-9]+}/history/{revisionId:[0-9]+}', 'ext.wiki.history.show', ProposalApi::class)
        ->post('/ext/wiki/entries/{entryId:[0-9]+}/restore', 'ext.wiki.history.restore', ProposalApi::class)
        ->get('/ext/wiki/entries', 'ext.wiki.entries', WikiApi::class)
        ->get('/ext/wiki/entries/{id:[0-9]+}', 'ext.wiki.entries.show', WikiApi::class)
        ->get('/ext/wiki/entries/{id:[0-9]+}/{action:edit|content|headings}', 'ext.wiki.entries.read', WikiApi::class)
        ->get('/ext/wiki/entries/{id:[0-9]+}/collection', 'ext.wiki.collections.read', CollectionApi::class)
        ->patch('/ext/wiki/entries/{id:[0-9]+}/collection', 'ext.wiki.collections.update', CollectionApi::class)
        ->put('/ext/wiki/entries/{id:[0-9]+}/{action:rating}', 'ext.wiki.entries.rate', WikiApi::class),
    (new Extend\Event())
        ->listen(DiscussionSaving::class, [WikiTags::class, 'validate']),
    (new Extend\Policy())->modelPolicy(Post::class, EntryPolicy::class),
];
