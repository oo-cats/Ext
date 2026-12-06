(() => {
  'use strict';

  const registry = flarum.reg;
  const core = id => registry.get('core', id);
  const editors = new WeakMap();
  const submitting = new WeakMap();
  const actor = () => app.session.user?.id();
  const errorCode = error => error?.response?.errors?.[0]?.code;
  const changed = error => Number(error?.status) === 412 && errorCode(error) === 'draft_changed';
  const conflictMessage = '草稿已在别处更新。请载入已保存的草稿，或将当前内容另存为草稿。';
  const draftId = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), n => n.toString(16).padStart(2, '0')).join('');
  const firstMention = /^@"(?:[^"\\]|\\.)*"#p([1-9][0-9]{0,9})(?![0-9])[ \t]*/;
  class DraftOpenError extends Error {}

  function request(path = '', options = {}) {
    return app.request({
      url: app.forum.attribute('apiUrl') + '/ext/drafts' + path,
      background: true,
      errorHandler: () => {},
      ...options,
    });
  }

  function replyLocation(attrs) {
    const discussionId = attrs.discussion.id();
    if (attrs.extParentPostId) return { scene: 'short', discussionId, postId: String(attrs.extParentPostId) };
    const postId = attrs.extDraftReplyToPostId === undefined
      ? firstMention.exec(attrs.originalContent ?? '')?.[1] ?? null
      : attrs.extDraftReplyToPostId;
    return { scene: 'reply', discussionId, postId };
  }

  function retargetReply(composer) {
    const previous = editors.get(composer.fields);
    if (!previous) return;
    // A persisted draft belongs to its original target. Give the new target its own draft state.
    clearInterval(previous.timer);
    const attrs = composer.body.attrs;
    editors.set(composer.fields, {
      id: draftId(),
      user: previous.user,
      component: previous.component,
      scene: replyLocation(attrs).scene,
      locate: replyLocation,
      snapshot: JSON.stringify({ content: attrs.originalContent ?? '' }),
    });
  }

  function readDraft({ component, scene }) {
    const content = component.composer.fields.content();
    const music = component.composer.fields.extMusic;
    const folder = music?.folderId ? { musicFolderId: music.folderId } : {};
    if (scene === 'playlist') return { content, musicRevision: music?.revision, ...folder };
    if (scene === 'wiki') {
      const revision = component.extWikiExpectedRevision;
      return Number.isInteger(revision) ? { content, wikiRevision: revision } : { content };
    }
    if (scene !== 'discussion') return { content };
    const bounty = component.composer.fields.extBounty;
    return {
      content,
      title: component.title(),
      tagIds: (component.composer.fields.tags ?? []).map(tag => String(tag.id())),
      ...(bounty ? { bounty: { ...bounty } } : {}),
      ...folder,
    };
  }

  const snapshot = state => JSON.stringify(readDraft(state));
  const context = state => state.target ?? state.locate(state.component.attrs);
  const hasInput = (state, draft) => draft.title?.trim() || draft.musicFolderId || draft.bounty?.amount || draft.bounty?.criteria
    || (draft.content.trim() && draft.content.trim() !==
      (window.ExtPostTemplates?.baseline(state.component.composer) ?? state.component.attrs.originalContent ?? '').trim());
  const notifyList = () => document.dispatchEvent(new CustomEvent('ext:drafts-changed'));
  function settled(state, draft, revision) {
    state.snapshot = JSON.stringify(draft);
    state.revision = revision;
    state.conflict = false;
    state.atLimit = false;
  }

  function showLimit(state, error) {
    if (errorCode(error) !== 'draft_limit_reached') return false;
    const limit = error.response.errors[0]?.meta?.limit;
    const count = Number.isInteger(limit) ? `（${limit} 份）` : '';
    state.atLimit = true;
    state.message = limit === 0 ? '本站暂停新建草稿。当前内容仍可发表。'
      : `草稿数量已达到上限${count}。请在草稿箱腾出名额后再保存。`;
    return true;
  }

  async function persist(state) {
    const target = context(state);
    const draft = readDraft(state);
    const headers = state.revision ? { 'If-Match': '"' + state.revision + '"' } : { 'If-None-Match': '*' };
    const { data } = await request('/' + state.id, {
      method: 'PUT', headers, body: state.revision ? { draft } : { ...target, draft },
    });
    state.target = target;
    settled(state, draft, data.revision);
    notifyList();
  }

  function operate(state, work) {
    if (state.pending || state.published || actor() !== state.user) return;
    state.pending = work().then(message => { state.message = message; }, error => {
      state.conflict = changed(error);
      if (!showLimit(state, error)) {
        state.message = state.conflict ? conflictMessage : '草稿操作失败，请重试。';
      }
    }).finally(() => {
      state.pending = null;
      m.redraw();
    });
    m.redraw();
    return state.pending;
  }

  function saveDraft(state, automatic) {
    operate(state, async () => {
      await persist(state);
      return automatic ? '已自动保存草稿' : '已保存草稿';
    });
  }

  function autosave(state) {
    if (state.component.loading || state.pending || state.conflict || state.atLimit || state.published || actor() !== state.user) return;
    const draft = readDraft(state);
    if (JSON.stringify(draft) === state.snapshot || (!state.revision && !hasInput(state, draft))) return;
    saveDraft(state, true);
  }

  function applyDraft(state, record) {
    const { draft, scene } = record;
    const component = state.component;
    const composer = component.composer;
    window.ExtPostTemplates?.restore(composer);
    if (scene === 'discussion') {
      component.title(draft.title ?? '');
      const tags = (draft.tagIds ?? []).map(id => app.store.getById('tags', id)).filter(Boolean);
      composer.fields.tags = [...new Set(tags.flatMap(tag => {
        const parent = tag.parent?.();
        return parent ? [parent, tag] : [tag];
      }))];
      if (draft.bounty) composer.fields.extBounty = { ...draft.bounty };
      else delete composer.fields.extBounty;
    }
    if (scene === 'wiki') component.extWikiExpectedRevision = draft.wikiRevision ?? 0;
    if (scene === 'playlist' || (scene === 'discussion' && (draft.musicFolderId || composer.fields.extMusic?.folderId))) {
      const fields = composer.fields.extMusic ??= {};
      if (draft.musicFolderId) fields.folderId = draft.musicFolderId;
      else delete fields.folderId;
      if (scene === 'playlist') fields.revision = draft.musicRevision;
    }
    composer.editor.insertBetween(0, composer.fields.content().length, draft.content, false);
    state.id = record.id;
    state.target = { scene, discussionId: record.discussionId, postId: record.postId };
    const base = scene === 'wiki' ? draft.wikiRevision : draft.musicRevision;
    state.message = record.target.revision !== null && base !== record.target.revision
      ? '这份草稿基于较早的帖子版本。请先核对最新正文，再发布修改。' : '已载入草稿';
    settled(state, readDraft(state), record.revision);
  }

  async function loadSavedDraft(state) {
    const composer = state.component.composer;
    const editor = composer.editor;
    const before = snapshot(state);
    let id = state.revision ? state.id : null;
    if (!id) {
      const { scene, discussionId, postId } = context(state);
      const filters = new URLSearchParams({ scene, discussionId: discussionId ?? '0', postId: postId ?? '0', limit: '1' });
      const { data } = await request('?' + filters);
      id = data[0]?.id;
    }
    if (!id) return '此处还没有草稿';
    const { data } = await request('/' + id);
    const target = context(state);
    if (data.scene !== target.scene || data.discussionId !== target.discussionId || data.postId !== target.postId
      || data.target.state !== 'ready') {
      return '请从草稿箱打开这份草稿，确认回复或编辑目标。';
    }
    if (data.draft.tagIds?.length) await app.tagList?.load(['parent']);
    if (!editor || editor !== composer.editor || actor() !== state.user || editors.get(composer.fields) !== state
      || state.component.loading || state.published || before !== snapshot(state)) {
      return '编辑内容已变化，请重新载入草稿。';
    }
    if (before !== state.snapshot && !window.confirm('载入草稿会替换尚未保存的内容。要继续吗？')) return '';
    applyDraft(state, data);
    return state.message;
  }

  function controls(state, TextEditorButton) {
    const start = () => { state.timer ??= setInterval(() => autosave(state), 10000); };
    const disabled = Boolean(state.pending || state.component.loading);
    const button = (label, icon, onclick) => m(TextEditorButton, { title: label, 'aria-label': label, icon, type: 'button', onclick, disabled });
    return m('span.ExtDraft-actions', { oncreate: start, onupdate: start, onremove() {
      clearInterval(state.timer);
      state.timer = undefined;
    } }, [
      button('保存草稿', 'fas fa-save', () => saveDraft(state, false)),
      button('载入已保存的草稿', 'fas fa-file-import', () => operate(state, () => loadSavedDraft(state))),
      state.revision ? button('删除已保存的草稿', 'fas fa-trash-alt', () => operate(state, async () => {
        await request('/' + state.id, { method: 'DELETE', headers: { 'If-Match': '"' + state.revision + '"' } });
        state.id = draftId();
        settled(state, readDraft(state), null);
        notifyList();
        return '已删除草稿，编辑器中的内容仍然保留。';
      })) : null,
      state.conflict ? m('button.Button.Button--link[type=button]', { disabled, onclick: () => {
        if (disabled) return;
        state.id = draftId();
        state.revision = null;
        saveDraft(state, false);
      } }, '另存为草稿') : null,
      m('span.ExtDraft-status', { role: 'status' }, state.message),
    ]);
  }

  async function discardPublishedDraft(submission) {
    const { state, id, revision, pending } = submission;
    state.published = true;
    await pending;
    const saved = pending && state.id === id ? state.revision : revision;
    if (!saved || actor() !== state.user) return;
    try {
      await request('/' + id, { method: 'DELETE', headers: { 'If-Match': '"' + saved + '"' } });
      notifyList();
    } catch (error) {
      if (!changed(error)) app.alerts.show({ type: 'warning' }, '帖子已提交。请到草稿箱确认草稿是否已删除。');
    }
  }

  async function releaseEditor(user, record) {
    const composer = app.composer;
    const state = editors.get(composer.fields);
    if (!state || state.user !== user || state.published) return;
    if (state.component.loading) throw new DraftOpenError('当前帖子正在提交。请稍后再打开草稿。');
    const body = composer.body;
    await state.pending;
    if (composer.body !== body || actor() !== user) throw new DraftOpenError('编辑器已切换，请重新打开草稿。');
    const save = snapshot(state) !== state.snapshot && (state.revision || hasInput(state, readDraft(state)));
    if (save) {
      if (state.id === record.id && state.revision !== record.revision) state.conflict = true;
      if (state.conflict) throw new DraftOpenError(conflictMessage);
      try {
        state.pending = persist(state);
        await state.pending;
      } catch (error) {
        state.conflict = changed(error);
        if (showLimit(state, error)) throw new DraftOpenError(state.message);
        throw error;
      } finally {
        state.pending = null;
        m.redraw();
      }
    }
    if (composer.body !== body || actor() !== user || (save && snapshot(state) !== state.snapshot)) {
      throw new DraftOpenError('编辑器内容已变化，请重新打开草稿。');
    }
    composer.clear();
    m.redraw.sync();
  }

  async function open(record) {
    const user = actor();
    const composer = app.composer;
    const resume = editors.get(composer.fields);
    if (resume?.id === record.id && resume.revision === record.revision && !resume.published) {
      await composer.show();
      if (record.discussionId) {
        const current = resume.component.attrs;
        const discussion = current.discussion ?? current.post?.discussion();
        if (discussion && !app.viewingDiscussion(discussion)) m.route.set(app.route.discussion(discussion, record.target.number ?? undefined));
      }
      return true;
    }

    const { scene, discussionId, postId } = record;
    const discussion = discussionId ? await app.store.find('discussions', discussionId, {}, { background: true }) : null;
    const post = postId ? await app.store.find('posts', postId, { include: 'user,discussion' }, { background: true }) : null;
    if (record.draft.tagIds?.length) await app.tagList?.load(['parent']);
    if (user !== actor()) return false;
    const isEdit = scene === 'wiki' || scene === 'playlist';
    const name = scene === 'discussion' ? 'DiscussionComposer' : isEdit ? 'EditPostComposer' : 'ReplyComposer';
    const attrs = { extDraftId: record.id };
    if (isEdit) attrs.post = post;
    else if (discussion) {
      attrs.discussion = discussion;
      if (scene === 'short') {
        attrs.extParentPostId = Number(postId);
      } else if (post) {
        attrs.extDraftReplyToPostId = postId;
        attrs.extDraftReplyNumber = post.number();
      }
    }
    await releaseEditor(user, record);
    if (user !== actor()) return false;
    if (name === 'ReplyComposer') attrs.user = app.session.user;
    if (!await composer.load(() => registry.asyncModuleImport('flarum/forum/components/' + name), attrs)) return false;
    const body = composer.body;
    await composer.show();
    if (composer.body !== body || actor() !== user) return false;
    await composer.editorReady();
    const state = editors.get(composer.fields);
    if (composer.body !== body || !state || actor() !== user) return false;
    applyDraft(state, record);
    if (discussion) m.route.set(app.route.discussion(discussion, post?.number()));
    m.redraw();
    return true;
  }

  window.ExtDrafts = { request, changed, errorCode, open, retargetReply, DraftOpenError };

  app.initializers.add('local-ext-drafts', () => {
    const { extend } = core('common/extend');
    const TextEditorButton = core('common/components/TextEditorButton');
    extend(core('common/Model').prototype, 'save', function (promise, data) {
      const submission = submitting.get(data);
      if (submission) {
        submitting.delete(data);
        promise.then(() => discardPublishedDraft(submission), () => {});
      }
    });

    function register(composer, locate) {
      registry.onLoad('core', 'forum/components/' + composer, module => {
        const prototype = (module.default ?? module).prototype;
        extend(prototype, 'oninit', function () {
          const location = locate(this.attrs);
          if (!location || !actor()) return;
          const state = { id: this.attrs.extDraftId ?? draftId(), user: actor(), component: this, scene: location.scene, locate };
          editors.set(this.composer.fields, state);
        });
        extend(prototype, 'data', function (data) {
          const state = editors.get(this.composer.fields);
          if (!state) return;
          const target = context(state);
          if (target.scene === 'reply' && target.postId) data.extDraftReplyToPostId = Number(target.postId);
          submitting.set(data, { state, id: state.id, revision: state.revision, pending: state.pending });
        });
        if (composer === 'ReplyComposer') extend(prototype, 'headerItems', function (items) {
          const number = this.attrs.extDraftReplyNumber;
          if (number) items.add('ext-draft-reply-target', m('strong.ExtReply-target', '回复 #' + number), -20);
        });
      });
    }

    register('DiscussionComposer', () => ({ scene: 'discussion', discussionId: null, postId: null }));
    register('ReplyComposer', replyLocation);
    register('EditPostComposer', ({ post }) => {
      if (post.number() !== 1) return null;
      const discussion = post.discussion();
      const scene = discussion?.attribute('extDocumentType') === 'wiki' ? 'wiki'
        : Number.isInteger(discussion?.attribute('extMusicPlaylistRevision')) ? 'playlist' : null;
      return scene ? { scene, discussionId: discussion.id(), postId: post.id() } : null;
    });
    registry.onLoad('core', 'common/components/TextEditor', module => {
      extend((module.default ?? module).prototype, 'toolbarItems', function (items) {
        const state = editors.get(this.attrs.composer?.fields);
        if (state && actor() === state.user) {
          state.snapshot ??= snapshot(state);
          items.add('ext-draft', controls(state, TextEditorButton), -40);
        }
      });
    });
  });
})();

module.exports = {};
