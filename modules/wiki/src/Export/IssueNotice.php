<?php

declare(strict_types=1);

namespace Local\Ext\Wiki\Export;

use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Local\Ext\Common\Input;
use Local\Ext\Common\MemberNoticeBlueprint;
use Local\Ext\Common\MemberNotices;

final readonly class IssueNotice extends MemberNoticeBlueprint
{
    public const KIND = 'wikiIssue';
    public static function getType(): string { return 'extWikiIssue'; }

    public static function editor(ConnectionInterface $db,object $row,string $message): void
    {
        $members = $db->table(CatalogueGrants::TABLE)->where(['catalogue_id' => $row->catalogue_id, 'can_publish' => true])
            ->pluck('user_id')->all();
        if ($row->publisher_id) $members[] = $row->publisher_id;
        foreach (array_unique($members) as $member) {
            MemberNotices::record($db, $member, self::KIND, 'edit-'.$row->id, [
                'title' => $message, 'route' => 'ext.wiki.manuscript',
                'routeParams' => ['publication' => (string) $row->catalogue_id, 'manuscript' => (string) $row->id],
                'proofId' => $row->proof_id,
            ], replace: true);
        }
    }

    /** Process a bounded subscriber page after publishing. Don't copy protected titles into the notification. */
    public static function distribute(ConnectionInterface $db): void
    {
        $db->transaction(static function () use ($db): void {
            $row = $db->table(IssuePlans::TABLE)->whereNotNull('notify_after')->orderBy('notify_after')
                ->lock('for update skip locked')->first(['id','catalogue_id','current_id','notify_after']);
            if (!$row) return;
            $date = $db->table('ext_wiki_editions')->where(['manuscript_id'=>$row->id,'number'=>1])->whereNotNull('published_at')->value('published_at');
            if (!$date || !$row->current_id) {
                $db->table(IssuePlans::TABLE)->where('id',$row->id)->update(['notify_after'=>null]);
                return;
            }
            $users = $db->table('ext_wiki_subscriptions')->where('catalogue_id',$row->catalogue_id)
                ->where('user_id','>',$row->notify_after)->where('created_at','<=',$date)->orderBy('user_id')->limit(50)->pluck('user_id');
            foreach ($users as $user) {
                MemberNotices::record($db,$user,self::KIND,'issue-'.$row->id,[
                    'title'=>'你订阅的刊物已发行','route'=>'ext.wiki.edition','routeParams'=>['version'=>$row->current_id],
                ]);
            }
            $db->table(IssuePlans::TABLE)->where('id',$row->id)->update(['notify_after'=>count($users)===50 ? $users->last() : null]);
        });
    }

    public static function allowed(User $actor,array $data): bool
    {
        if (!$actor->can('viewForum')) return false;
        $route = $data['routeParams'];
        // Author invitations point to the recipient's own assignments and carry no private manuscript data.
        if ($data['route'] === 'ext.wiki.editions' && !$route) return true;
        if (isset($route['version'])) {
            $db = $actor->getConnection();
            $row = $db->table('ext_wiki_editions as e')->join('ext_wiki_subscriptions as s','s.catalogue_id','=','e.catalogue_id')
                ->where(['e.id'=>$route['version'],'s.user_id'=>$actor->id])->whereNull('e.withdrawn_at')->whereNotNull('e.published_at')->first(['e.access_scope']);
            return $row && (bool)resolve(ExportJobs::class)->permitted($actor,[Input::decode($row->access_scope)]);
        }
        if (isset($route['publication'])) {
            $a = resolve(CatalogueGrants::class)->access($actor,(int)$route['publication']);
            return $a['edit'] || $a['publish'];
        }
        return false;
    }
}
