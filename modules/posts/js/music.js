(() => {
  'use strict';

  const marker = '{{music.tracklist}}';
  const markerLine = /^ {0,3}\{\{music\.tracklist\}\}(?:\{[^{}\r\n]*\})?[ \t]*$/;
  const rowPrefix = /^ {0,3}[0-9]{1,9}\.(?:[ \t]+|$)/;
  const reference = /^\[\[music:track:[a-f0-9]{32}\|[^\[\]\r\n]{1,160}\]\]$/u;
  const prefix = '[[music:track:';
  const incomplete = content => content.startsWith('[[') && !content.includes(']]');
  class TracklistError extends Error {}
  const revision = post => post?.number() === 1 ? post.discussion()?.attribute('extMusicPlaylistRevision') : null;
  const selectedMusic = composer => {
    if (!composer?.body && !composer?.extTemplateType) return null;
    const type = window.ExtDocumentTypes.forComposer(composer);
    return type?.editorKey === 'music' ? type : null;
  };
  const lines = (parser, i) => {
    const start = parser.lines[i].start;
    const end = parser.lineEnd(i);
    return { start, end, text: parser.value.slice(start, end) };
  };
  const isMarker = (line, parser) => markerLine.test(line.text) && parser.canStartReference(line.start);
  const separate = text => !text || /\n[ \t]*\n$/.test(text) ? '' : text.endsWith('\n') ? '\n' : '\n\n';
  const warn = message => app.alerts.show({ type: 'warning' }, message);
  const warnOnPlaylistError = (_, error) => {
    const message = ({
      playlist_changed: '歌单已有更新。可保存草稿，再打开首帖对照当前内容。',
      folder_playlist_exists: '该文件夹已有歌单。可从我的附件打开原歌单。',
      attachment_folder_not_found: '来源文件夹已移除。可在我的附件重新选择。',
    })[error?.response?.errors?.[0]?.code];
    if (message) warn(message);
  };

  function locate(text) {
    const parser = new window.ExtCompletionParser();
    parser.update(text);
    let block;
    for (let i = 0; i < parser.lines.length; i++) {
      const line = lines(parser, i);
      if (!isMarker(line, parser)) continue;
      if (block) throw new TracklistError('请在正文中保留一个曲目列表。');
      block = { start: line.end, end: line.end, rows: [] };
      let blanks = 0;
      for (let j = i + 1; j < parser.lines.length; j++) {
        const row = lines(parser, j);
        if (!row.text.trim()) {
          blanks++;
          if (block.rows.length && blanks > 1) break;
          continue;
        }
        const match = rowPrefix.exec(row.text);
        if (!match) break;
        blanks = 0;
        block.rows.push({ ...row, content: row.text.slice(match[0].length).trim() });
        block.end = row.end;
      }
    }
    return block;
  }

  function insertBlock(composer, rowText, replace = false, limit = 40) {
    const { editor, fields } = composer;
    const text = fields.content();
    const block = locate(text);
    if (!block) {
      editor.insertBetween(text.length, text.length, separate(text) + marker + '\n\n' + rowText(1));
      return;
    }

    if (replace) {
      if (block.rows.some(row => row.content && !reference.test(row.content) && !incomplete(row.content))) {
        throw new TracklistError('请先整理曲目列表，每项只保留一个单曲引用。');
      }
      insertRows(block.start, block.end, '\n\n' + rowText(1));
      return;
    }

    const last = block.rows.at(-1);
    if (last && (!last.content || incomplete(last.content))) {
      insertRows(last.start, last.end, rowText(block.rows.length));
    } else if (block.rows.length < limit) {
      const join = block.rows.length ? '\n' : '\n\n';
      insertRows(block.end, block.end, join + rowText(block.rows.length + 1));
    } else {
      throw new TracklistError('歌单最多收录 40 首曲目。');
    }

    function insertRows(start, end, rows) {
      const tail = text.slice(end);
      const needsBreak = tail.trim() && !/^\n[ \t]*\n/.test(tail);
      editor.insertBetween(start, end, rows + (needsBreak ? '\n' : ''));
      if (needsBreak) editor.moveCursorTo(start + rows.length);
    }
  }

  window.ExtMusicTracklist = {
    isTrackRow(mark, composer, parser) {
      if (!selectedMusic(composer)) return false;
      const index = parser.lineAt(mark.start);
      const line = lines(parser, index);
      if (!/^ {0,3}[0-9]{1,9}\.[ \t]+$/.test(parser.value.slice(line.start, mark.start))) return false;
      let blanks = 0;
      for (let i = index - 1; i >= 0; i--) {
        const previous = lines(parser, i);
        if (isMarker(previous, parser)) return true;
        if (!previous.text.trim()) { blanks++; continue; }
        if (blanks > 1 || !rowPrefix.test(previous.text)) break;
        blanks = 0;
      }
      return false;
    },
  };

  app.initializers.add('local-ext-post-music', () => {
    const registry = flarum.reg;
    const { extend, override } = registry.get('core', 'common/extend');
    const TextEditorButton = registry.get('core', 'common/components/TextEditorButton');
    const { api } = window.ExtCommunity;

    if (app.extMusicTracks) app.extMusicTracks.openFolder = async (folder, playlist) => {
      const user = app.session.user?.id();
      let items;
      try { items = await app.extMusicTracks.folderTracks(folder.id); }
      catch (error) {
        const message = ({
          folder_playlist_too_large: '当前文件夹超过 40 首音频。可选择较小的文件夹。',
          attachment_folder_not_found: '文件夹已移除。可重新选择。',
        })[error?.response?.errors?.[0]?.code];
        return message ?? '读取文件夹失败，请重试。';
      }
      if (items.length < 2) return '请先在当前文件夹添加至少两首音频。';

      let tags;
      let attrs = {};
      if (playlist) {
        attrs = { post: await app.store.find('posts', playlist.postId, { include: 'user,discussion' }, { background: true }) };
      } else {
        const { data } = await api('/document-types');
        await app.tagList?.load(['parent']);
        for (const rule of data.rules) {
          if (!rule.enabled || rule.typeKey !== 'music.playlist') continue;
          const required = rule.tagIds.map(id => app.store.getById('tags', id));
          if (required.some(tag => !tag)) continue;
          const selected = [...new Set(required.flatMap(tag => tag.parent?.() ? [tag.parent(), tag] : [tag]))];
          if (window.ExtDocumentTypes.resolve(data.rules, selected.map(tag => tag.id()), data.types).type?.typeKey === 'music.playlist') {
            tags = selected;
            break;
          }
        }
        if (!tags) return '本站暂未设置可用的歌单标签，请联系管理员。';
      }
      if (app.session.user?.id() !== user) return;
      const name = playlist ? 'EditPostComposer' : 'DiscussionComposer';
      const { composer } = app;
      if (!await composer.load(() => registry.asyncModuleImport('flarum/forum/components/' + name), attrs)) return;
      const body = composer.body;
      if (tags) composer.fields.tags = tags;
      await composer.show();
      await composer.editorReady();
      if (!playlist && composer.body === body) await window.ExtPostTemplates?.load(composer);
      if (composer.body !== body || app.session.user?.id() !== user) return;
      if (!playlist && !composer.fields.title()) composer.fields.title(Array.from(folder.name).slice(0, 80).join(''));
      const writeRows = () => items.map((item, index) =>
        (index + 1) + '. ' + window.ExtMusicReference('track', item.id, item.title)).join('\n');
      try { insertBlock(composer, writeRows, true); }
      catch (error) {
        if (error instanceof TracklistError) return error.message;
        throw error;
      }
      (composer.fields.extMusic ??= {}).folderId = folder.id;
      m.redraw();
    };

    function composer(name, install) {
      registry.onLoad('core', 'forum/components/' + name, module => install((module.default ?? module).prototype));
    }
    composer('DiscussionComposer', prototype => {
      extend(prototype, 'loaded', warnOnPlaylistError);
      extend(prototype, 'data', function (data) {
        const folderId = this.composer.fields.extMusic?.folderId;
        if (folderId && selectedMusic(this.composer)?.typeKey === 'music.playlist') {
          data.extDocumentFields = { sourceFolderId: folderId };
        }
      });
      override(prototype, 'onsubmit', function (original, ...args) {
        if (this.composer.fields.extMusic?.folderId && selectedMusic(this.composer)?.typeKey !== 'music.playlist') {
          warn('从文件夹发歌单时，请保留歌单标签。');
          return;
        }
        return original(...args);
      });
    });
    composer('EditPostComposer', prototype => {
      extend(prototype, 'oninit', function () {
        const expected = revision(this.attrs.post);
        if (Number.isInteger(expected)) (this.composer.fields.extMusic ??= {}).revision = expected;
      });
      extend(prototype, 'data', function (data) {
        const fields = this.composer.fields.extMusic;
        if (!Number.isInteger(fields?.revision)) return;
        data.extMusicExpectedRevision = fields.revision;
        if (fields.folderId) data.extMusicSourceFolderId = fields.folderId;
      });
      extend(prototype, 'loaded', warnOnPlaylistError);
      override(prototype, 'hasChanges', function (original) {
        return Boolean(this.composer.fields.extMusic?.folderId) || original();
      });
    });
    registry.onLoad('core', 'common/components/TextEditor', module => {
      extend((module.default ?? module).prototype, 'toolbarItems', function (items) {
        const { composer } = this.attrs;
        const type = selectedMusic(composer);
        if (!type || !app.session.user) return;
        const post = composer.body?.attrs.post;
        if (post && (!Number.isInteger(revision(post)) || post.user()?.id() !== app.session.user.id())) return;
        const title = '添加曲目';
        items.add('ext-music-tracklist', m(TextEditorButton, {
          title, 'aria-label': title, icon: 'fas fa-music', type: 'button',
          onclick: () => {
            try {
              insertBlock(composer, number => number + '. ' + prefix, false, type.trackLimit);
              this.extEditorCompletion?.openReferences();
            } catch (error) { warn(error instanceof TracklistError ? error.message : '无法添加曲目，请重试。'); }
          },
        }), 14);
      });
    });
  });
})();

module.exports = {};
