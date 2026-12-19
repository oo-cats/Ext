<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Local\Ext\Common\Input;
use Local\Ext\Common\RevisionHistory;
use Local\Ext\Wiki\Export\{BookOutline, Catalogues, IssueDesk, PdfTemplates, PublicationPresets};

return [
    'up' => static function (Builder $schema): void {
        $db = $schema->getConnection();
        // Refuse to rewrite an in-flight publication or silently discard a development fixture.
        if ($db->table('ext_wiki_issues')->exists() || $db->table('ext_wiki_publication_plans')->exists()
            || $db->table('ext_wiki_catalogues')->whereNotNull('pending_id')->exists()) {
            throw new RuntimeException('Active legacy issues or plans need separate migration.');
        }
        $history = new RevisionHistory($db);
        $templates = new PdfTemplates();
        $books = [];
        foreach ($db->table('ext_wiki_catalogues')->get() as $book) {
            $old = $history->get(Catalogues::KIND, (string) $book->id, $book->head_id)['snapshot'];
            if (isset($old['signature'])) {
                $outline = Input::decode($db->table('ext_wiki_editions')->where('id',$book->current_id)->value('outline'));
                $groups = [];
                foreach ($old['chapters'] as $i => $group) {
                    $groups[] = ['id'=>'group-'.$i, 'title'=>$outline[$i]['title'] ?? '正文',
                        'entries'=>array_map(static fn ($id)=>['id'=>(string)$id], $group['ids'])];
                }
                $old = ['title'=>$book->title, 'template'=>$old['template'] ?? 'byline', 'chapters'=>$groups];
            }
            $draft = BookOutline::normalize($old);
            $books[] = [$book, $draft, $templates->freeze($draft['template'])];
        }

        $schema->rename('ext_wiki_issues', 'ext_wiki_manuscripts');
        $schema->table('ext_wiki_manuscripts', static function (Blueprint $t): void {
            $t->renameColumn('period_key', 'slot_key');
        });
        $schema->table('ext_wiki_manuscripts', static function (Blueprint $t): void {
            $t->char('slot_key', 10)->nullable()->change();
            $t->string('title', 200);
            $t->string('label', 150)->default('');
            $t->date('issue_date')->nullable();
            $t->unsignedBigInteger('head_id')->nullable();
            $t->unsignedInteger('plan_generation')->nullable();
            foreach (['starts_at', 'cutoff_at', 'release_at'] as $date) $t->dateTime($date)->nullable()->change();
            $t->index(['catalogue_id', 'issue_date', 'id'], 'ext_manuscript_archive');
            $t->index(['issue_date', 'id'], 'ext_manuscript_calendar');
            $t->index(['catalogue_id','id'], 'ext_manuscript_desk');
        });
        $schema->table('ext_wiki_publication_plans', static fn (Blueprint $t) => $t->char('period_key', 10)->nullable()->change());
        $schema->table('ext_wiki_editions', static function (Blueprint $t): void {
            $t->index(['catalogue_id','published_at','id'], 'ext_edition_archive');
            $t->dropForeign(['issue_id']);
            $t->dropUnique(['catalogue_id', 'number']);
            $t->dropUnique(['issue_id', 'issue_number']);
            $t->dropColumn(['issue_id', 'issue_number']);
            $t->unsignedBigInteger('manuscript_id')->nullable();
            $t->unsignedInteger('approved_by')->nullable();
            $t->dateTime('approved_at')->nullable();
            $t->char('approval',64)->nullable();
            $t->unique(['manuscript_id', 'number'], 'ext_edition_number');
        });
        $schema->table('ext_wiki_edition_pages', static fn (Blueprint $t) =>
            $t->index(['discussion_id', 'edition_id'], 'ext_edition_mentions'));
        $schema->table('ext_wiki_assignments', static function (Blueprint $t): void {
            $t->dropUnique('ext_issue_assignment');
            $t->dropColumn('period_key');
            $t->unsignedBigInteger('manuscript_id')->nullable();
            $t->unique(['manuscript_id','chapter_id','user_id','title'], 'ext_manuscript_assignment');
        });
        $schema->create('ext_wiki_candidates', static function (Blueprint $t): void {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('manuscript_id');
            $t->string('section_key',48)->collation('utf8mb4_bin');
            $t->unsignedInteger('discussion_id');
            $t->unsignedInteger('user_id');
            $t->dateTime('created_at');
            $t->unique(['manuscript_id','discussion_id'], 'ext_candidate_unique');
            $t->index(['manuscript_id','section_key','id'], 'ext_candidate_list');
            $t->foreign('manuscript_id')->references('id')->on('ext_wiki_manuscripts')->cascadeOnDelete();
            $t->foreign('discussion_id')->references('id')->on('discussions')->cascadeOnDelete();
        });
        $schema->create('ext_wiki_editorial_requests', static function (Blueprint $t): void {
            $t->unsignedInteger('user_id');
            $t->char('request_id', 32);
            $t->char('digest', 64);
            $t->text('result')->nullable();
            $t->dateTime('created_at')->index();
            $t->primary(['user_id','request_id']);
        });
        $schema->create('ext_wiki_publication_presets', static function (Blueprint $t): void {
            $t->string('key', 48)->primary();
            $t->string('title', 100);
            $t->mediumText('settings');
        });

        // The development site already contains a published book. Keep its original links and files.
        foreach ($books as [$book, $draft, $template]) {
            $editions = $db->table('ext_wiki_editions')->where('catalogue_id',$book->id);
            foreach ((clone $editions)->whereNull('published_at')->pluck('id') as $key) {
                $date = $db->table('ext_document_exports')->where(['id'=>$key,'status'=>'ready'])->value('created_at');
                if ($date) (clone $editions)->where('id',$key)->update(['published_at'=>$date]);
            }
            $defaults = PublicationPresets::defaults($draft);
            $base = $history->publish(Catalogues::KIND, (string)$book->id, $defaults);
            $db->table('ext_wiki_catalogues')->where('id',$book->id)->update(['head_id'=>$base]);
            $id = $db->table('ext_wiki_manuscripts')->insertGetId([
                'catalogue_id'=>$book->id, 'title'=>$book->title, 'revision_id'=>$base,
                'last_number'=>$book->last_number, 'current_id'=>$book->current_id,
                'issue_date'=>substr((clone $editions)->min('published_at') ?? '', 0, 10) ?: null, 'schedule'=>'{}',
                'template'=>Input::json($template), 'draft'=>Input::json(['selection'=>$draft]),
            ]);
            $head = $history->publish(IssueDesk::KIND, (string)$id, ['selection'=>$draft]);
            $db->table('ext_wiki_manuscripts')->where('id',$id)->update(['head_id'=>$head]);
            $editions->update(['manuscript_id'=>$id]);
            $db->table('ext_wiki_assignments')->where('catalogue_id',$book->id)->update(['manuscript_id'=>$id]);
        }
        foreach (['ext_wiki_editions','ext_wiki_assignments'] as $table) {
            $schema->table($table, static function (Blueprint $t): void {
                $t->unsignedBigInteger('manuscript_id')->nullable(false)->change();
                $t->foreign('manuscript_id')->references('id')->on('ext_wiki_manuscripts');
            });
        }
        $schema->table('ext_wiki_catalogues', static fn (Blueprint $t) => $t->dropColumn(['monthly','last_number','pending_id']));
    },
    'down' => static function (): void {
        throw new RuntimeException('Independent manuscripts cannot be collapsed into a single catalogue revision.');
    },
];
