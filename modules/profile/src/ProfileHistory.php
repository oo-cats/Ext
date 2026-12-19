<?php

declare(strict_types=1);

namespace Local\Ext\Profile;

use Illuminate\Database\ConnectionInterface;
use Local\Ext\Attachments\Kind;
use Local\Ext\Attachments\References;
use Local\Ext\Common\RevisionHistory;

final readonly class ProfileHistory
{
    public function __construct(private ConnectionInterface $db, private RevisionHistory $history, private References $refs) {}

    /** The caller holds the owner's publication lock and transaction. */
    public function record(int $owner, int $revision, array $document): void
    {
        $commit = $this->history->publish('profile', (string) $owner, ['draftRevision' => $revision, 'document' => $document], $owner);
        $ids = array_unique([...ProfileDocument::images($document), ...ShowcaseContent::imageIds($document)]);
        if ($ids !== []) {
            // A private card may mention media removed before publication history existed.
            $available = $this->db->table('ext_attachments')->where('user_id', $owner)
                ->where('kind', Kind::Image->value)->whereIn('id', $ids)->whereNull('trashed_at')->whereNull('restricted_at')->orderBy('id')->lockForUpdate()->pluck('id')->all();
            $this->refs->replace('profile-history', $owner.':'.$commit, Kind::Image, $available, $owner);
        }
    }

    public function forget(int $owner): void
    {
        $this->db->table('ext_attachment_refs')->where('scope', 'profile-history')->where('subject_id', 'like', $owner.':%')->delete();
        $this->history->forget('profile', (string) $owner);
    }
}
