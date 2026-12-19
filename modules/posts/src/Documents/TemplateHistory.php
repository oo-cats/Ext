<?php

declare(strict_types=1);

namespace Local\Ext\Posts\Documents;

use Flarum\User\User;
use Illuminate\Database\Query\Builder;
use Local\Ext\Attachments\Kind;
use Local\Ext\Attachments\ReferenceAccess;
use Local\Ext\Attachments\References;
use Local\Ext\Common\Input;
use Local\Ext\Common\RevisionHistory;

final readonly class TemplateHistory implements ReferenceAccess
{
    public const KIND = 'post.template';
    public const SCOPE = 'post-template-history';

    public function __construct(private RevisionHistory $history, private References $refs) {}

    public static function subject(array $tagIds): string
    {
        return hash('sha256', implode(',', Rules::tagIds($tagIds)));
    }

    /** The current template owns these validated attachment refs; published history retains its own references. */
    public function record(array $tagIds, ?string $source, ?string $limits, ?string $revision, ?int $actor): void
    {
        $media = $revision === null ? [] : $this->refs->forSubjects(TemplateMedia::SCOPE, [$revision], true);
        $snapshot = ['tagIds' => $tagIds, 'source' => $source, 'bountyLimits' => Input::decode($limits), 'media' => $media];
        $id = $this->history->publish(self::KIND, self::subject($tagIds), $snapshot, $actor);
        foreach ($media as $kind => $ids) {
            $this->refs->replace(self::SCOPE, (string) $id, Kind::from($kind), $ids, $actor, shared: $ids);
        }
    }

    public function allows(User $actor, Builder $references): bool
    {
        return !$actor->isGuest() && $actor->can('viewForum') && $actor->hasPermission('local-ext.posts.types.manage')
            && $references->exists();
    }

    public function head(array $tagIds): ?int
    {
        return $this->history->head(self::KIND, self::subject($tagIds));
    }
}
