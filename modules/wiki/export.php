<?php

declare(strict_types=1);

use Flarum\Extend;
use Illuminate\Console\Scheduling\Event;
use Local\Ext\Wiki\Export\ReaderApi;
use Local\Ext\Wiki\Export\BookDesignApi;
use Local\Ext\Wiki\Export\ManuscriptApi;
use Local\Ext\Wiki\Export\IssueNotice;

use Local\Ext\Wiki\Export\PublicationApi;
use Local\Ext\Wiki\Export\PublicationPresetApi;
use Local\Ext\Wiki\Export\ReferenceApi;
use Local\Ext\Wiki\Export\AssignmentApi;
use Local\Ext\Wiki\Export\CatalogueGrantApi;
use Local\Ext\Wiki\Export\Download;
use Local\Ext\Wiki\Export\Catalogues;
use Local\Ext\Wiki\Export\EditionApi;
use Local\Ext\Wiki\Export\IssueDesk;
use Local\Ext\Wiki\Export\WorkCommand;
use Local\Ext\Wiki\Export\CleanCommand;

return [
    (new \Local\Ext\Common\Extend\Revisions())->type(Catalogues::KIND, '刊物默认设置')->type(IssueDesk::KIND, '刊物稿本'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/assignments.js'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/grants.js')->css(__DIR__.'/resources/grants.css'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/publications.js')->css(__DIR__.'/resources/publications.css')
        ->route('/publications', 'ext.wiki.publications'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/editions.js')->css(__DIR__.'/resources/editions.css')
        ->route('/wiki/editions', 'ext.wiki.editions')
        ->route('/wiki/editions/{version}', 'ext.wiki.edition')
        ->route('/wiki/editions/{version}/{entry}', 'ext.wiki.edition.page'),
    (new Extend\Notification())->type(IssueNotice::class, ['alert']),
    (new Extend\Frontend('forum'))->css(__DIR__.'/resources/book-design.css'),
    (new Extend\Frontend('forum'))->css(__DIR__.'/resources/monthly.css'),
    (new Extend\Frontend('forum'))->css(__DIR__.'/resources/book.css'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/export.js')->css(__DIR__.'/resources/export.css')
        ->route('/publications/desk', 'ext.wiki.desk')
        ->route('/publications/desk/new', 'ext.wiki.desk.new')
        ->route('/publications/desk/{publication}/manuscripts/{manuscript}', 'ext.wiki.manuscript'),
    (new Extend\Frontend('forum'))->jsDirectory(__DIR__.'/js/desk'),
    (new Extend\Frontend('forum'))->css(__DIR__.'/resources/editorial-replies.css'),
    (new Extend\Frontend('forum'))->js(__DIR__.'/js/tag-documents.js')
        ->css(__DIR__.'/resources/tag-documents.css'),
    (new Extend\Routes('api'))
        ->get('/ext/wiki/publications', 'ext.wiki.publications.index', \Local\Ext\Wiki\Export\Publications::class)
        ->get('/ext/wiki/publications/{edition:[a-f0-9]{32}}/outline', 'ext.wiki.publications.outline', \Local\Ext\Wiki\Export\Publications::class)
        ->get('/ext/wiki/cover-sources', 'ext.wiki.covers.choices', \Local\Ext\Wiki\Export\CoverApi::class)
        ->put('/ext/wiki/cover-sources/{catalogue:[0-9]+}', 'ext.wiki.covers.grant', \Local\Ext\Wiki\Export\CoverApi::class)
        ->post('/ext/wiki/covers', 'ext.wiki.covers.select', \Local\Ext\Wiki\Export\CoverApi::class)
        ->delete('/ext/wiki/covers/{asset:[a-f0-9]{32}}', 'ext.wiki.covers.withdraw', \Local\Ext\Wiki\Export\CoverApi::class)
        ->get('/ext/wiki/covers/{asset:[a-f0-9]{32}}', 'ext.wiki.covers.image', \Local\Ext\Wiki\Export\CoverImage::class)
        ->get('/ext/wiki/releases/{edition:[a-f0-9]{32}}/cover', 'ext.wiki.covers.edition', \Local\Ext\Wiki\Export\CoverImage::class)
        ->get('/ext/wiki/pdf-templates', 'ext.wiki.templates', BookDesignApi::class)
        ->post('/ext/wiki/cover-previews', 'ext.wiki.covers.proof', BookDesignApi::class)
        ->post('/ext/wiki/catalogues/{catalogue:[0-9]+}/publication-plan/{trial:preview}', 'ext.wiki.plan.trial', PublicationApi::class)
        ->get('/ext/wiki/publication-targets', 'ext.wiki.publication-targets', \Local\Ext\Wiki\Export\PublicationTargets::class)
        ->get('/ext/wiki/publication-presets', 'ext.wiki.presets.list', PublicationPresetApi::class)
        ->post('/ext/wiki/publication-presets', 'ext.wiki.presets.create', PublicationPresetApi::class)
        ->get('/ext/wiki/publication-presets/{key:[a-f0-9]{32}}', 'ext.wiki.presets.read', PublicationPresetApi::class)
        ->put('/ext/wiki/publication-presets/{key:[a-f0-9]{32}}', 'ext.wiki.presets.update', PublicationPresetApi::class)
        ->delete('/ext/wiki/publication-presets/{key:[a-f0-9]{32}}', 'ext.wiki.presets.delete', PublicationPresetApi::class)
        ->put('/ext/wiki/catalogues/{catalogue:[0-9]+}/{work:subscription}', 'ext.wiki.subscribe', ManuscriptApi::class)
        ->get('/ext/wiki/catalogues/{catalogue:[0-9]+}/manuscripts', 'ext.wiki.manuscripts.list', ManuscriptApi::class)
        ->post('/ext/wiki/catalogues/{catalogue:[0-9]+}/manuscripts', 'ext.wiki.manuscripts.open', ManuscriptApi::class)
        ->get('/ext/wiki/manuscripts', 'ext.wiki.manuscripts.search', ManuscriptApi::class)
        ->get('/ext/wiki/manuscripts/{manuscript:[0-9]+}', 'ext.wiki.manuscripts.read', ManuscriptApi::class)
        ->get('/ext/wiki/manuscripts/{manuscript:[0-9]+}/{work:sources|candidates|chapter-impact}', 'ext.wiki.manuscripts.sources', ManuscriptApi::class)
        ->get('/ext/wiki/manuscripts/{manuscript:[0-9]+}/sources/{discussion:[0-9]+}/replies', 'ext.wiki.manuscripts.replies', ManuscriptApi::class)
        ->post('/ext/wiki/manuscripts/{manuscript:[0-9]+}/sources/{work:related}', 'ext.wiki.manuscripts.related', ManuscriptApi::class)
        ->post('/ext/wiki/manuscripts/{manuscript:[0-9]+}/{work:revisions|selections|move|preview|proofs|cancel|skip}', 'ext.wiki.manuscripts.write', ManuscriptApi::class)
        ->get('/ext/wiki/manuscripts/{manuscript:[0-9]+}/proofs/{proof:[a-f0-9]{32}}', 'ext.wiki.proofs.sample', ManuscriptApi::class)
        ->get('/ext/wiki/manuscripts/{manuscript:[0-9]+}/proofs/{proof:[a-f0-9]{32}}/pdf', 'ext.wiki.proofs.pdf', Download::class)
        ->post('/ext/wiki/manuscripts/{manuscript:[0-9]+}/proofs/{proof:[a-f0-9]{32}}/{work:approve|cancel}', 'ext.wiki.proofs.act', ManuscriptApi::class)
        ->post('/ext/wiki/releases/{edition:[a-f0-9]{32}}/withdraw', 'ext.wiki.issue.withdraw', ManuscriptApi::class)
        ->post('/ext/wiki/releases/{edition:[a-f0-9]{32}}/chapters/{chapter:[A-Za-z0-9_-]+}/retry', 'ext.wiki.chapter.retry', PublicationApi::class)
        ->get('/ext/wiki/releases/{edition:[a-f0-9]{32}}/chapters/{chapter:[A-Za-z0-9_-]+}/pdf', 'ext.wiki.chapter.pdf', Download::class)
        ->get('/ext/wiki/tag-documents', 'ext.wiki.tagDocuments', PublicationApi::class)
        ->get('/ext/wiki/tags/{tagId:[0-9]+}/documents', 'ext.wiki.tagBooks', PublicationApi::class)
        ->get('/ext/wiki/tags/{tagId:[0-9]+}/{settings:document-settings}', 'ext.wiki.tagSettings', PublicationApi::class)
        ->put('/ext/wiki/tags/{tagId:[0-9]+}/document-settings', 'ext.wiki.tagSettings.save', PublicationApi::class)
        ->get('/ext/wiki/catalogues/{catalogue:[0-9]+}/publication-plan', 'ext.wiki.plan', PublicationApi::class)
        ->put('/ext/wiki/catalogues/{catalogue:[0-9]+}/publication-plan', 'ext.wiki.plan.save', PublicationApi::class)
        ->post('/ext/wiki/catalogues/{catalogue:[0-9]+}/publication-plan/check', 'ext.wiki.plan.check', PublicationApi::class)
        ->get('/ext/wiki/assignments', 'ext.wiki.assignments.mine', AssignmentApi::class)
        ->get('/ext/wiki/manuscripts/{manuscript:[0-9]+}/assignments', 'ext.wiki.assignments.list', AssignmentApi::class)
        ->post('/ext/wiki/manuscripts/{manuscript:[0-9]+}/assignments', 'ext.wiki.assignments.invite', AssignmentApi::class)
        ->patch('/ext/wiki/assignments/{assignment:[0-9]+}', 'ext.wiki.assignments.submit', AssignmentApi::class)
        ->delete('/ext/wiki/assignments/{assignment:[0-9]+}', 'ext.wiki.assignments.remove', AssignmentApi::class)
        ->get('/ext/wiki/references', 'ext.wiki.references.list', ReferenceApi::class)
        ->get('/ext/wiki/references/{reference:[A-Z2-9]{6}}', 'ext.wiki.references.get', ReferenceApi::class)
        ->post('/ext/wiki/references', 'ext.wiki.references.create', ReferenceApi::class)
        ->post('/ext/wiki/references/{action:resolve}', 'ext.wiki.references.resolve', ReferenceApi::class)
        ->patch('/ext/wiki/references/{reference:[A-Z2-9]{6}}', 'ext.wiki.references.change', ReferenceApi::class)
        ->get('/ext/wiki/catalogues/{catalogue:[0-9]+}/grants', 'ext.wiki.grants.list', CatalogueGrantApi::class)
        ->put('/ext/wiki/catalogues/{catalogue:[0-9]+}/grants/{member:[0-9]+}', 'ext.wiki.grants.set', CatalogueGrantApi::class)
        ->delete('/ext/wiki/catalogues/{catalogue:[0-9]+}/grants/{member:[0-9]+}', 'ext.wiki.grants.remove', CatalogueGrantApi::class)
        ->get('/ext/wiki/releases/{edition:[0-9a-f]{32}}/{panel:references|corrections}', 'ext.wiki.reader.panel', ReaderApi::class)
        ->post('/ext/wiki/releases/{edition:[0-9a-f]{32}}/{panel:corrections}', 'ext.wiki.corrections.create', ReaderApi::class)
        ->patch('/ext/wiki/corrections/{correction:[0-9]+}', 'ext.wiki.corrections.review', ReaderApi::class)
        ->get('/ext/wiki/catalogues', 'ext.wiki.catalogues.list', EditionApi::class)
        ->post('/ext/wiki/catalogues', 'ext.wiki.catalogues.create', EditionApi::class)
        ->get('/ext/wiki/catalogues/{catalogue:[0-9]+}', 'ext.wiki.catalogues.draft', EditionApi::class)
        ->put('/ext/wiki/catalogues/{catalogue:[0-9]+}', 'ext.wiki.catalogues.revise', EditionApi::class)
        ->get('/ext/wiki/catalogues/{catalogue:[0-9]+}/{list:releases}', 'ext.wiki.editions.list', EditionApi::class)
        ->get('/ext/wiki/releases/{edition:[0-9a-f]{32}}', 'ext.wiki.editions.show', EditionApi::class)
        ->get('/ext/wiki/releases/{edition:[0-9a-f]{32}}/entries/{entry:[0-9]+}', 'ext.wiki.editions.article', EditionApi::class)
        ->get('/ext/wiki/releases/{edition:[0-9a-f]{32}}/pdf', 'ext.wiki.editions.pdf', Download::class)
        ->post('/ext/wiki/releases/{edition:[0-9a-f]{32}}/{action:promote}', 'ext.wiki.editions.change', EditionApi::class),
    (new Extend\Console())->command(WorkCommand::class)->schedule(WorkCommand::class, static fn (Event $event) => $event->everyMinute()->withoutOverlapping()),
    (new Extend\Console())->command(CleanCommand::class)->schedule(CleanCommand::class, static fn (Event $event) => $event->daily()->withoutOverlapping()),
];
