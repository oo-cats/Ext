<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema): void {
        if (!$schema->hasTable('ext_wiki_proposal_events')) {
            $schema->create('ext_wiki_proposal_events', static function (Blueprint $table): void {
                $table->bigIncrements('id');
                $table->unsignedBigInteger('proposal_id');
                $table->unsignedBigInteger('candidate_id');
                $table->unsignedBigInteger('base_id')->nullable();
                $table->unsignedInteger('actor_id')->nullable();
                $table->string('action', 20);
                $table->text('note')->nullable();
                $table->dateTime('created_at');
                $table->index(['proposal_id', 'id']);
                $table->index(['proposal_id', 'candidate_id']);
                $table->foreign('proposal_id')->references('id')->on('ext_wiki_proposals')->onDelete('cascade');
            });
        }
        $db = $schema->getConnection();
        $db->table('ext_wiki_proposals as p')->whereNotExists(static fn ($q) => $q->from('ext_wiki_proposal_events as e')
            ->selectRaw('1')->whereColumn('e.proposal_id', 'p.id'))->select('p.*')->chunkById(100, static function ($rows) use ($db): void {
                $events = [];
                foreach ($rows as $row) {
                    $events[] = ['proposal_id' => $row->id, 'candidate_id' => $row->candidate_id,
                        'base_id' => $row->base_id, 'actor_id' => $row->reviewer_id ?? $row->author_id,
                        'action' => $row->status === 'open' ? 'recorded' : $row->status,
                        'created_at' => $row->updated_at];
                }
                $db->table('ext_wiki_proposal_events')->insert($events);
            }, 'p.id', 'id');
    },
    'down' => static fn (Builder $schema) => $schema->dropIfExists('ext_wiki_proposal_events'),
];
