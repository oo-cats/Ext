<?php

declare(strict_types=1);

use Flarum\Formatter\Formatter;
use Illuminate\Container\Container;
use Illuminate\Database\Schema\Builder;
use Local\Ext\Common\RevisionHistory;
use Local\Ext\Music\Playlist;
use Local\Ext\Music\PlaylistHistory;

return [
    'up' => static function (Builder $schema): void {
        $db = $schema->getConnection();
        $history = new PlaylistHistory($db, new RevisionHistory($db));
        $formatter = Container::getInstance()->make(Formatter::class);
        $db->table('discussions')->where('ext_document_type', Playlist::TYPE)->where('ext_music_playlist_revision', '>', 0)
            ->select('id')->eachById(static fn ($row) => $history->baseline((int) $row->id, $formatter), 100);
    },
    'down' => static function (): void {},
];
