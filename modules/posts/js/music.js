(() => {
  'use strict';

  const marker = '{{music.tracklist}}';
  const markerLine = /^ {0,3}\{\{music\.tracklist\}\}(?:[ \t]*\{[^{}\r\n]*\})?[ \t]*$/;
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
    lineNumber(source, n) {
      try {
        const row = locate(source)?.rows[n - 1];
        return row ? source.slice(0, row.start).split('\n').length : null;
      } catch { return null; }
    },
    isTrackRow(mark, composer, parser) {
      if (!selectedMusic(composer)) return false;
      const index = parser.lineAt(mark.start);
      const line = lines(parser, index);
      const row = rowPrefix.exec(line.text);
      if (!row || mark.start < line.start + row[0].length) return false;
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
      const writeRows = () => items.map((item, index) =>
        (index + 1) + '. ' + window.ExtMusicReference('track', item.id, item.title)).join('\n');
      try {
        window.ExtWriting.transaction(composer, () => {
          insertBlock(composer, writeRows, true);
          if (!playlist && !composer.fields.title()) composer.fields.title(Array.from(folder.name).slice(0, 80).join(''));
          (composer.fields.extMusic ??= {}).folderId = folder.id;
        });
      }
      catch (error) {
        if (error instanceof TracklistError) return error.message;
        throw error;
      }
      m.redraw();
    };

    function composer(name, install) {
      registry.onLoad('core', 'forum/components/' + name, module => install((module.default ?? module).prototype));
    }
    // A rename dialog keeps the revision it opened with even if the store updates in the meantime.
    const submitting = new WeakMap();
    composer('RenameDiscussionModal', prototype => {
      extend(prototype, 'oninit', function () {
        this.extMusicRevision = this.discussion.attribute('extMusicPlaylistRevision');
      });
      override(prototype, 'onsubmit', function (original, ...args) {
        if (!Number.isInteger(this.extMusicRevision)) return original(...args);
        submitting.set(this.discussion, this.extMusicRevision);
        try { return original(...args); }
        finally { submitting.delete(this.discussion); }
      });
    });
    registry.onLoad('core', 'common/models/Discussion', module => {
      override((module.default ?? module).prototype, 'save', function (original, attrs, ...args) {
        if (attrs && Object.hasOwn(attrs, 'title') && !Object.hasOwn(attrs, 'extMusicExpectedRevision')) {
          const expected = submitting.get(this) ?? this.attribute('extMusicPlaylistRevision');
          if (Number.isInteger(expected)) attrs = { ...attrs, extMusicExpectedRevision: expected };
        }
        return original(attrs, ...args);
      });
    });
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
        if (fields.title !== undefined) data.extMusicTitle = fields.title;
        if (fields.folderId) data.extMusicSourceFolderId = fields.folderId;
      });
      extend(prototype, 'headerItems', function (items) {
        const fields = this.composer.fields.extMusic;
        if (fields?.title === undefined) return;
        items.add('ext-music-restored-title', m('input.FormControl', { value: fields.title,
          'aria-label': '歌单标题', maxlength: 80, oninput: event => { fields.title = event.target.value; } }));
      });
      extend(prototype, 'loaded', warnOnPlaylistError);
      override(prototype, 'hasChanges', function (original) {
        const fields = this.composer.fields.extMusic;
        return !!fields?.folderId || fields?.title !== undefined || original();
      });
    });
    registry.onLoad('core', 'common/components/TextEditor', module => {
      extend((module.default ?? module).prototype, 'toolbarItems', function (items) {
        const { composer } = this.attrs;
        const type = selectedMusic(composer);
        if (!type || !app.session.user) return;
        const post = composer.body?.attrs.post;
        if (post && (!Number.isInteger(revision(post)) || post.user()?.id() !== app.session.user.id())) return;
        if (post && type.typeKey === 'music.playlist') {
          const path = '/music/discussions/' + post.discussion().id() + '/history';
          items.add('ext-music-history', m(TextEditorButton, {
            title: '历史版本', 'aria-label': '歌单历史版本', icon: 'fas fa-history', type: 'button',
            onclick: () => {
              const owner = composer.fields;
              const current = () => composer.fields === owner && composer.body?.attrs.post === post;
              const original = () => ({ title: post.discussion().title(), content: post.content(), tagIds: [] });
              window.ExtCommunity.openTextHistory({
                path, current, original, snapshot: detail => ({ ...detail.snapshot, tagIds: [] }),
                dirty: () => owner.content() !== original().content || owner.extMusic.title !== undefined || !!owner.extMusic.folderId,
                warning: detail => [
                  !detail.canRename && detail.snapshot.title !== original().title ? '标题将保留为「' + original().title + '」。' : '',
                  detail.unavailableRows.length ? '曲目列表第 ' + detail.unavailableRows.join('、') + ' 项已不可用，请在保存前替换或删除。' : '',
                ].filter(Boolean).join(' '),
                apply: detail => {
                  if (owner.extMusic.revision !== detail.revision) {
                    warn('歌单已有更新，请保存草稿后重新打开首帖。');
                    return false;
                  }
                  return window.ExtWriting.transaction(composer, () => {
                    owner.extMusic.title = detail.canRename && detail.snapshot.title !== original().title ? detail.snapshot.title : undefined;
                    delete owner.extMusic.folderId;
                    composer.editor.insertBetween(0, owner.content().length, detail.snapshot.content, false);
                    return true;
                  });
                },
              });
            },
          }), 13);
        }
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
