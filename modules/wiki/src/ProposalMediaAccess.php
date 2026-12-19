<?php

declare(strict_types=1);

namespace Local\Ext\Wiki;

use Flarum\User\User;
use Illuminate\Database\Query\Builder;
use Local\Ext\Attachments\ReferenceAccess;
use Local\Ext\Common\Input;

final class ProposalMediaAccess implements ReferenceAccess
{
    public function allows(User $actor, Builder $references): bool
    {
        if ($actor->isGuest()) {
            return false;
        }
        $visible = WikiPost::collaborativeDiscussions($actor)->select('discussions.id');
        $rows = $references->join('ext_wiki_proposals as wiki_pr', 'wiki_pr.id', '=', 'ext_attachment_refs.subject_id')
            ->where('wiki_pr.status', 'open')->when(!$actor->isAdmin(), fn ($q) => $q->where('wiki_pr.author_id', $actor->id))
            ->where(fn ($q) => $q->whereNull('wiki_pr.discussion_id')->orWhereIn('wiki_pr.discussion_id', $visible))
            ->select('wiki_pr.candidate_tag_ids')->cursor();
        foreach ($rows as $row) {
            if (WikiRevisions::canRead($actor, ['tagIds' => Input::decode($row->candidate_tag_ids)])) {
                return true;
            }
        }
        return false;
    }
}
