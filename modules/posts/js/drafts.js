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
    unwatch(previous);
    const attrs = composer.body.attrs;
    const originalContent = attrs.originalContent ?? '';
    editors.set(composer.fields, {
      id: draftId(),
      user: previous.user,
      component: previous.component,
      scene: replyLocation(attrs).scene,
      locate: replyLocation,
      initialContent: originalContent,
      dirty: composer.fields.content() !== originalContent,
      snapshot: JSON.stringify({ content: originalContent }),
    });
  }

  const contentHash = post => post?.attribute?.('extPostActivity')?.contentHash;
  function acceptBase(draft, hash) {
    if (draft.baseHash && draft.baseHash === hash) return true;
    return window.confirm('原帖已变化或无法确认原版本。要载入草稿进行核对吗？取消可保留当前内容。');
  }

  function readDraft({ component, scene, baseHash }, withText = true) {
    const content = withText ? component.composer.fields.content().replace(/\r\n?/g, '\n') : undefined;
    if (scene === 'edit') return baseHash ? { content, baseHash } : { content };
    const music = component.composer.fields.extMusic;
    const folder = music?.folderId ? { musicFolderId: music.folderId } : {};
    if (scene === 'playlist') return { content, musicRevision: music?.revision, ...(music?.title !== undefined ? { musicTitle: music.title } : {}), ...folder };
    if (scene !== 'wiki' && scene !== 'discussion') return { content };
    const wikiBylines = window.ExtWikiBylines?.serializeDraft(component.composer);
    const { extReviewSummary: reviewSummary, extWikiProposal: proposal, extBounty: bounty } = component.composer.fields;
    // Proposal identity and original tags are resolved again when the draft is
    // opened. Only persist the server's draft-target contract.
    const wikiProposal = proposal && {
      entryId: proposal.entryId ?? null, baseRevisionId: proposal.baseRevisionId ?? null,
      id: proposal.id, expectedCandidateId: proposal.expectedCandidateId, fromRevision: proposal.fromRevision,
    };
    const attribution = { ...(wikiProposal && { wikiProposal }), ...(reviewSummary && { reviewSummary }), ...window.ExtBibliography?.draft(component.composer), ...(wikiBylines && { wikiBylines }) };
    if (scene === 'wiki') {
      const revision = component.extWikiExpectedRevision;
      return Number.isInteger(revision) ? { content, ...attribution, wikiRevision: revision,
        ...(component.extWikiBaseRevisionId != null ? { wikiBaseRevisionId: component.extWikiBaseRevisionId } : {}) } : { content };
    }
    return {
      content,
      title: component.title(),
      selection: window.ExtDocumentTypes?.contextFor?.(component.composer)?.selection ?? undefined,
      ...attribution,
      tagIds: [...new Set((component.composer.fields.tags ?? []).map(tag => String(tag.id())))].sort(),
      ...(bounty ? { bounty: {
        currencyId: bounty.currencyId, amount: bounty.amount, expiresAt: bounty.expiresAt ?? null, criteria: bounty.criteria,
      } } : {}),
      ...folder,
    };
  }

  // The server checks selection on restore. Loading the type directory alone
  // must not look like an author edit or create a new draft revision.
  const comparable = draft => JSON.stringify({ ...draft, selection: undefined });
  const snapshot = state => comparable(readDraft(state));
  const context = state => state.target ?? state.locate(state.component.attrs);
  const active = state => !state.published && state.user === actor() && editors.get(state.component.composer.fields) === state;
  // Flarum reuses the composer (and sometimes even its fields) across different
  // drafts. This predicate expires on a retarget, restore, editor reset or logout.
  function session(state) {
    const { composer } = state.component;
    const { fields, body, editor } = composer;
    const epoch = editor?.epoch, id = state.id;
    return () => active(state) && state.id === id && composer.fields === fields && composer.body === body
      && composer.editor === editor && editor?.epoch === epoch;
  }

  function initialize(state) {
    const draft = readDraft(state);
    state.initialTitle = draft.title;
    state.initialSummary = draft.reviewSummary;
    state.initialTags = draft.tagIds?.join(',');
    state.initialContent = draft.content;
    state.snapshot = comparable(draft);
    state.savedContent = draft.content;
    state.dirty = false;
  }

  function templateBaseline(composer, previous, source) {
    const state = editors.get(composer.fields);
    if (!state || !active(state) || state.revision || state.deletedSnapshot || !state.snapshot
      || state.scene !== 'discussion' || state.initialContent !== previous || composer.fields.content() !== source) return;
    const initial = JSON.parse(state.snapshot);
    initial.content = state.initialContent = state.savedContent = source;
    state.snapshot = comparable(initial);
    state.dirty = unsaved(state);
  }

  // A blank new draft and an untouched template need not consume a slot.
  // An existing document may be deliberately cleared, indented or hard-wrapped.
  function shouldCreate(state, draft) {
    const { composer } = state.component;
    const original = window.ExtPostTemplates?.baseline(composer) ?? state.initialContent ?? '';
    return draft.content !== original && (original !== '' || draft.content.trim() !== '' || state.scene === 'edit'
        || state.scene === 'wiki' || state.scene === 'playlist' || draft.wikiProposal)
      || draft.title !== state.initialTitle
      || draft.reviewSummary !== state.initialSummary
      || (draft.wikiProposal && draft.tagIds?.join(',') !== state.initialTags)
      || (draft.wikiBylines && window.ExtWikiBylines.manualDirty(composer))
      || window.ExtBibliography?.dirty(composer) || draft.musicFolderId || draft.musicTitle !== undefined
      || draft.bounty?.amount || draft.bounty?.expiresAt || draft.bounty?.criteria;
  }

  function unsaved(state, draft = readDraft(state)) {
    if (comparable(draft) === state.snapshot) return false;
    if (state.revision || state.deletedSnapshot || shouldCreate(state, draft)) return true;
    // A whitespace-only first draft still needs explicit permission to discard.
    const { composer } = state.component;
    return draft.content !== (window.ExtPostTemplates?.baseline(composer) ?? state.initialContent)
      || draft.tagIds?.join(',') !== state.initialTags || !!window.ExtWikiBylines?.dirty?.(composer);
  }

  const notifyList = () => document.dispatchEvent(new CustomEvent('ext:drafts-changed'));
  function settled(state, draft, revision) {
    state.snapshot = comparable(draft);
    state.savedContent = draft.content;
    state.deletedSnapshot = null;
    state.dirty = false;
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

  // Keep only viewport coordinates. A different revision may have completely different offsets.
  const positionKey = state => 'ext.editor.' + state.user + '.' + state.id;
  function rememberPosition(state) {
    if (!state.revision || state.published || actor() !== state.user) return;
    const composer = state.component.composer, el = composer.editor?.el;
    if (!el || editors.get(composer.fields) !== state || composer.fields.content() !== state.savedContent) return;
    try {
      const selected = composer.editor.view?.state.selection.main;
      sessionStorage.setItem(positionKey(state), JSON.stringify({ revision: state.revision,
        start: selected?.from ?? el.selectionStart, end: selected?.to ?? el.selectionEnd,
        direction: selected ? (selected.anchor > selected.head ? 'backward' : 'forward') : el.selectionDirection,
        top: (composer.editor.view?.scrollDOM ?? el).scrollTop,
        left: (composer.editor.view?.scrollDOM ?? el).scrollLeft }));
    } catch {} // Private browsing may disable storage.
  }
  function restoreBody(state, record) {
    const { composer } = state.component;
    const { editor } = composer, text = record.draft.content;
    let position;
    try {
      const key = positionKey({ user: state.user, id: record.id });
      const p = JSON.parse(sessionStorage.getItem(key));
      if (p?.revision === record.revision && Number.isInteger(p.start) && Number.isInteger(p.end)
          && p.start >= 0 && p.start <= p.end && p.end <= text.length) position = p;
    } catch {} // Missing viewport state never prevents loading a draft.
    if (!position) {
      editor.insertBetween(0, composer.fields.content().length, text, false);
      return;
    }
    const { start, end, direction, top, left } = position;
    if (editor.view) {
      // Restore the selection with the text, avoiding a costly intermediate viewport at EOF.
      const selection = direction === 'backward' ? [end, start] : [start, end];
      editor.replace({ start: 0, end: editor.view.state.doc.length, text, selection });
      editor.focus();
    } else {
      editor.insertBetween(0, composer.fields.content().length, text, false);
      editor.el.setSelectionRange(start, end, direction);
    }
    const view = editor.view?.scrollDOM ?? editor.el;
    view.scrollTop = top;
    view.scrollLeft = left;
  }

  function reportFailure(state, error, automatic = false) {
    if (!active(state)) return;
    if (changed(error)) state.conflict = true;
    if (!showLimit(state, error)) {
      state.message = state.conflict ? conflictMessage : '草稿操作失败，请重试。当前输入已保留。';
    }
    if (!automatic || state.lastFailure !== state.message) app.alerts.show({ type: 'error' }, state.message);
    state.lastFailure = state.message;
  }

  // MySQL may reorder object keys when reading a JSON column. Arrays (e.g.
  // paragraphs) keep their order. This slow path only runs after lost replies.
  function sameJson(a, b) {
    if (a === b) return true;
    if (!a || !b || typeof a !== 'object' || typeof b !== 'object' || Array.isArray(a) !== Array.isArray(b)) return false;
    const keys = Object.keys(a);
    return keys.length === Object.keys(b).length && keys.every(key => Object.hasOwn(b, key) && sameJson(a[key], b[key]));
  }

  // A lost creation response must not lead to a second draft or an unconditional overwrite.
  async function put(id, target, draft, revision, current) {
    const headers = revision ? { 'If-Match': '"' + revision + '"' } : { 'If-None-Match': '*' };
    try {
      const result = await request('/' + id, { method: 'PUT', headers, body: revision ? { draft } : { ...target, draft } });
      return result.data.revision;
    } catch (error) {
      if (revision || (Number(error?.status) >= 400 && Number(error.status) < 500) || !current()) throw error;
      const result = await request('/' + id).catch(() => null);
      const row = result?.data;
      if (row?.revision !== 1 || row.id !== id || !['scene', 'discussionId', 'postId'].every(key => row[key] === target[key])
          || !sameJson(row.draft, draft)) throw error;
      return row.revision;
    }
  }

  async function writeLatest(state, current) {
    const composer = state.component.composer;
    if (state.scene === 'wiki') await window.ExtBibliography?.ready(composer);
    if (!current() || state.conflict || state.removing || composer.editor?.composing) return false;
    const draft = readDraft(state);
    const payload = comparable(draft);
    if (state.revision && payload === state.snapshot) {
      state.dirty = false;
      rememberPosition(state);
      return true;
    }
    const target = context(state);
    const frozen = JSON.parse(payload);
    if (draft.selection) frozen.selection = draft.selection;
    // A publication may finish before this write. It can only consume this
    // particular receipt, never the next save made while publication is pending.
    const flight = state.flight = put(state.id, target, frozen, state.revision, current);
    const revision = await flight;
    notifyList();
    if (!current()) return false;
    state.target = target;
    settled(state, frozen, revision);
    state.dirty = payload !== snapshot(state);
    rememberPosition(state);
    state.savedAt = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    return true;
  }

  // One writer per draft. More requests only mark that a newer snapshot is
  // wanted. Every caller awaits the same drain, including Ctrl+S and switching.
  function saveDraft(state, reason = 'manual') {
    if (!active(state) || state.removing || (state.reading && reason !== 'leave') || state.conflict || state.component.composer.editor?.composing) return false;
    state.manual ||= reason === 'manual';
    if (state.pending) {
      state.again = true;
      return state.pending;
    }
    const current = session(state);
    const drain = async () => {
      do {
        state.again = false;
        if (!await writeLatest(state, current)) return false;
      } while (state.again && current() && !state.removing);
      if (!current()) return false;
      state.lastFailure = null;
      state.message = state.dirty ? '已保存上一版草稿，最新修改尚未保存。'
        : window.ExtImagePaste?.pending?.(state.component.composer) ? '正文已保存，仍有图片待插入。'
        : state.manual ? '已保存草稿' : '已自动保存草稿';
      if (state.manual) app.alerts.show({ type: 'info' }, state.message);
      return true;
    };
    state.pending = drain().catch(error => {
      if (current()) reportFailure(state, error, reason === 'timer' && !state.manual);
      return false;
    }).finally(() => {
      state.pending = state.flight = null;
      state.manual = state.again = false;
      m.redraw();
    });
    m.redraw();
    return state.pending;
  }

  function autosave(state) {
    const driver = state.component.composer.editor;
    if (driver?.composing || state.component.loading || state.pending || state.reading || state.removing || state.deciding
      || state.conflict || state.atLimit || !active(state)) return;
    if (driver?.view && !state.dirty) {
      const meta = JSON.stringify(readDraft(state, false));
      if (state.checkedMeta === meta && driver.editRev === state.checkedRev) return;
      state.checkedRev = driver.editRev;
      state.checkedMeta = meta;
    }
    const draft = readDraft(state);
    const payload = comparable(draft);
    if (payload === state.snapshot || payload === state.deletedSnapshot || (!state.revision && !shouldCreate(state, draft))) {
      const dirty = unsaved(state, draft);
      if (dirty !== state.dirty) { state.dirty = dirty; m.redraw(); }
      return;
    }
    saveDraft(state, 'timer');
  }

  function draftTags(draft) {
    const tags = (draft.tagIds ?? []).map(id => app.store.getById('tags', id)).filter(Boolean);
    return [...new Set(tags.flatMap(tag => {
      const parent = tag.parent?.();
      return parent ? [parent, tag] : [tag];
    }))];
  }

  // New documents and unpublished proposals both use a discussion draft without a post or discussion ID.
  function sameDocument(state, current, saved, tags) {
    if (state.scene !== 'discussion' && state.scene !== 'wiki') return true;
    const proposal = current.wikiProposal, target = saved.wikiProposal;
    if (!!proposal !== !!target || !!current.wikiBylines?.conflictDraft !== !!saved.wikiBylines?.conflictDraft) return false;
    if (proposal && ['entryId', 'baseRevisionId', 'id', 'expectedCandidateId', 'fromRevision']
      .some(key => (proposal[key] ?? null) !== (target[key] ?? null))) return false;
    if (state.scene === 'wiki') {
      return current.wikiRevision === saved.wikiRevision && current.wikiBaseRevisionId === saved.wikiBaseRevisionId;
    }
    const types = window.ExtDocumentTypes;
    if (proposal) {
      const selected = types?.contextFor?.(state.component.composer)?.selection;
      if (selected && saved.wikiProposal.documentType) {
        return selected === saved.wikiProposal.documentType + '@' + saved.wikiProposal.documentVersion;
      }
      if (selected && saved.selection) return selected === saved.selection;
      // An incomplete directory cannot infer the identity of an existing proposal.
      return current.tagIds.join(',') === [...(saved.tagIds ?? [])].sort().join(',');
    }
    const active = types?.forComposer(state.component.composer)?.typeKey;
    const restored = types?.inferred({ fields: { tags } }).type?.typeKey;
    if (!active && !restored) {
      if (!proposal && !current.wikiBylines && !saved.wikiBylines) return true;
      return [...current.tagIds].sort().join(',') === [...(saved.tagIds ?? [])].sort().join(',');
    }
    return active === restored || ![active, restored].some(type => type === 'wiki' || type === 'article');
  }

  function applyDraft(state, record, tags) {
    const { draft, scene } = record;
    const component = state.component;
    const composer = component.composer;
    if (scene === 'discussion') {
      const digest = draft.wikiBylines?.templateDigest;
      // Explicit null means blank. Missing provenance must not make prefilled text eligible.
      window.ExtPostTemplates?.restore(composer, !draft.wikiProposal && digest === undefined ? '0'.repeat(64) : digest);
      component.title(draft.title ?? '');
      composer.fields.tags = tags ?? draftTags(draft);
      if (draft.bounty) composer.fields.extBounty = { ...draft.bounty };
      else delete composer.fields.extBounty;
    }
    if (scene === 'wiki') {
      component.extWikiExpectedRevision = draft.wikiRevision ?? 0;
      component.extWikiBaseRevisionId = draft.wikiBaseRevisionId ?? null;
      composer.fields.extWikiBaseRevisionId = component.extWikiBaseRevisionId;
    }
    if (scene === 'wiki' || scene === 'discussion') {
      if (draft.wikiProposal) composer.fields.extWikiProposal = draft.wikiProposal;
      else delete composer.fields.extWikiProposal;
      window.ExtBibliography?.load(composer, draft);
    }
    if (scene === 'playlist' || (scene === 'discussion' && (draft.musicFolderId || composer.fields.extMusic?.folderId))) {
      const fields = composer.fields.extMusic ??= {};
      if (draft.musicFolderId) fields.folderId = draft.musicFolderId;
      else delete fields.folderId;
      if (scene === 'playlist') {
        fields.revision = draft.musicRevision;
        fields.title = draft.musicTitle;
      }
    }
    restoreBody(state, record);
    if (scene === 'wiki' || scene === 'discussion') composer.fields.extReviewSummary = draft.reviewSummary || '';
    if (scene === 'discussion') window.ExtDocumentTypes?.restore?.(composer, draft.selection);
    if (scene === 'wiki' || scene === 'discussion') window.ExtWikiBylines?.restoreDraft(composer, draft.wikiBylines);
    state.id = record.id;
    state.target = { scene, discussionId: record.discussionId, postId: record.postId };
    const base = scene === 'wiki' ? draft.wikiRevision : draft.musicRevision;
    state.savedAt = state.lastFailure = null;
    const outdated = record.target.revision !== null && base !== record.target.revision;
    state.message = outdated ? '这份草稿基于较早的帖子版本。请先核对最新正文，再发布修改。' : '已载入草稿';
    settled(state, readDraft(state), record.revision);
    window.ExtWriting?.reset(composer);
    return outdated;
  }

  function chooseDraft(state, data, more) {
    const Modal = core('common/components/Modal');
    class DraftPicker extends Modal {
      className() { return 'ExtDraftPicker Modal--small'; }
      title() { return state.scene === 'discussion' && !state.component.composer.fields.extWikiProposal ? '最近的草稿' : '本篇草稿'; }
      content() {
        return m('.Modal-body.ExtDraft-picker', [
          data.map(row => m('button.Button.Button--link[type=button]', {
            key: row.id, 'aria-current': row.id === state.id ? 'true' : undefined, onclick: () => {
              this.hide();
              importDraft(state, row.id);
            },
          }, [m('span', row.summary || '无摘要'), m('small', new Date(row.updatedAt).toLocaleString())])),
          more && m('button.Button[type=button]', { onclick: () => {
            this.hide();
            importDraft(state, null, more);
          } }, '下一页'),
        ]);
      }
    }
    app.modal.show(DraftPicker);
  }

  async function importDraft(state, selected, page) {
    if (!active(state) || state.pending || state.reading || state.removing || state.component.loading) return;
    const intent = beginSwitch();
    const valid = session(state);
    state.reading = true;
    m.redraw();
    try {
      const message = await loadSavedDraft(state, selected, page, intent, () => valid() && intent.current());
      if (message && active(state) && intent.current()) {
        state.message = message;
        app.alerts.show({ type: 'info' }, message);
      }
    } catch (error) {
      if (valid() && intent.current()) reportFailure(state, error);
    } finally {
      state.reading = false;
      m.redraw();
    }
  }

  async function restoreTarget(record) {
    if (!record.draft.wikiProposal) return record;
    const draft = await window.ExtWikiReviews.restoreTarget(record.draft);
    return draft && { ...record, draft };
  }

  async function loadSavedDraft(state, selected, page, intent, valid) {
    const composer = state.component.composer;
    const current = readDraft(state);
    const before = comparable(current);
    let id = selected || (state.revision && state.conflict && !page ? state.id : null);
    if (!id) {
      const { scene, discussionId, postId } = context(state);
      const filters = new URLSearchParams({ scene, discussionId: discussionId ?? '0', postId: postId ?? '0', limit: '10' });
      const proposal = current.wikiProposal;
      if (proposal?.entryId) filters.set('entryId', proposal.entryId);
      if (proposal?.id) filters.set('proposalId', proposal.id);
      if (page) filters.set('cursor', page);
      const { data, meta } = await request('?' + filters);
      if (!valid()) return '';
      if (!data.length && page) return '没有更多草稿。';
      if (data.length > 1 || meta?.nextCursor || page) {
        chooseDraft(state, data, meta?.nextCursor);
        return '';
      }
      id = state.revision ? state.id : data[0]?.id;
    }
    if (!id) return '此处还没有草稿';
    const { data: row } = await request('/' + id);
    if (!valid()) return '';
    const data = await restoreTarget(row);
    if (!data || !valid()) return '';
    const target = context(state);
    if (data.scene !== target.scene || data.discussionId !== target.discussionId || data.postId !== target.postId
      || data.target.state !== 'ready') {
      return '请从草稿箱打开这份草稿，确认回复或编辑目标。';
    }
    if (data.draft.tagIds?.length) await app.tagList?.load(['parent']);
    if (!valid() || !composer.editor || state.component.loading || before !== snapshot(state)) {
      return '编辑内容已变化，请重新载入草稿。';
    }
    const tags = state.scene === 'discussion' ? draftTags(data.draft) : undefined;
    if (!sameDocument(state, current, data.draft, tags)) return '草稿的文档或版本与当前编辑器不同，请从草稿箱单独打开。';
    if (state.scene === 'edit' && !acceptBase(data.draft, state.baseHash)) return '';
    if (!await prepareLeave(state, intent, 'import', data) || !valid()) return '';
    applyDraft(state, data, tags);
    return state.message;
  }

  function markEdited(composer) {
    const state = editors.get(composer.fields);
    if (!state) return;
    if (!state.dirty) { state.dirty = true; m.redraw(); }
  }

  function watch(state, element) {
    state.timer ??= setInterval(() => autosave(state), 10000);
    const root = element?.closest('.Composer');
    if (!root || state.root === root) return;
    state.events?.abort();
    state.root = root;
    state.events = new AbortController();
    const { signal } = state.events;
    root.addEventListener('input', e => {
      if (!e.target?.closest?.('.cm-editor')) markEdited(state.component.composer);
    }, { signal });
    root.addEventListener('keydown', event => {
      if (event.defaultPrevented || event.isComposing || !(event.ctrlKey || event.metaKey) || event.altKey || event.shiftKey
          || event.key?.toLowerCase() !== 's' || actor() !== state.user) return;
      event.preventDefault();
      if (event.repeat || state.component.loading) return;
      saveDraft(state);
    }, { signal });
    window.addEventListener('pagehide', () => rememberPosition(state), { signal });
  }
  function unwatch(state) {
    rememberPosition(state);
    clearInterval(state.timer);
    state.events?.abort();
    state.root = state.timer = undefined;
  }
  function controls(state, TextEditorButton) {
    const start = node => watch(state, node?.dom);
    const disabled = Boolean(state.pending || state.reading || state.removing || state.component.loading);
    const button = (label, icon, onclick, title = label) => m(TextEditorButton, { title, 'aria-label': label, icon, type: 'button', onclick, disabled });
    const dirty = state.dirty;
    const status = state.pending ? '保存中' : state.reading || state.removing ? '处理中' : state.conflict ? '版本冲突' : state.lastFailure ? '未保存'
      : dirty ? '未保存' : state.revision ? '已保存' : '';
    return m('span.ExtDraft-actions', { oncreate: start, onupdate: start, onremove: () => unwatch(state) }, [
      status && m('small.ExtDraft-indicator', {
        title: state.lastFailure || (state.savedAt ? '上次保存 ' + state.savedAt : status), 'aria-hidden': 'true',
      }, status),
      button('保存草稿', state.pending ? 'fas fa-spinner fa-spin' : state.lastFailure ? 'fas fa-exclamation-triangle' : 'fas fa-save',
        () => saveDraft(state), state.lastFailure ?? (state.savedAt ? '保存草稿 · 上次保存 ' + state.savedAt : '保存草稿 · Ctrl / ⌘ S')),
      button('载入已保存的草稿', 'fas fa-file-import', () => importDraft(state)),
      state.revision ? button('删除已保存的草稿', 'fas fa-trash-alt', async () => {
        if (!active(state) || !window.confirm('删除这份草稿？编辑器中的内容会保留。')) return;
        try {
          await mutate({ id: state.id, revision: state.revision }, 'DELETE', state);
          if (active(state)) app.alerts.show({ type: 'info' }, '已删除草稿，编辑器中的内容仍然保留。');
        } catch (error) { reportFailure(state, error); }
      }) : null,
      state.conflict ? m('button.Button.Button--link[type=button]', { disabled, onclick: () => {
        if (disabled) return;
        state.id = draftId();
        state.revision = null;
        state.conflict = false;
        saveDraft(state);
      } }, '另存为草稿') : null,
      m('span.ExtDraft-status.sr-only', { role: 'status' }, state.message),
    ]);
  }

  // Deleting from the drafts page and from the toolbar must not race a save.
  // The page always uses the exact revision chosen by the user.
  async function mutate(record, method, editor = editors.get(app.composer?.fields)) {
    const state = editor?.id === record.id ? editor : null;
    const valid = state && session(state);
    if (state && (!valid() || state.removing || state.reading || state.component.loading)) throw new DraftOpenError('当前草稿正在处理，请稍后重试。');
    const clicked = state && snapshot(state);
    if (state) {
      state.removing = true;
      state.again = false;
      m.redraw();
    }
    try {
      if (state?.pending && !await state.pending) throw new DraftOpenError('草稿尚未保存，请重试。');
      if (state && (!valid() || state.revision !== record.revision || state.component.loading)) throw new DraftOpenError('草稿状态已变化，请重新确认。');
      await request('/' + record.id, { method, headers: { 'If-Match': '"' + record.revision + '"' } });
      if (state && valid()) {
        try { sessionStorage.removeItem(positionKey(state)); } catch {}
        state.id = draftId();
        state.deletedSnapshot = clicked;
        state.revision = state.savedAt = state.lastFailure = null;
        state.snapshot = null;
        state.dirty = true;
        state.atLimit = state.conflict = false;
      }
      notifyList();
    } finally {
      if (state) { state.removing = false; m.redraw(); }
    }
  }

  async function discardPublishedDraft({ state, id, revision, flight }) {
    if (state.id !== id || state.user !== actor()) return;
    state.published = true;
    const saved = flight ? await flight.catch(() => null) : revision;
    if (!saved || state.user !== actor()) return;
    try {
      await request('/' + id, { method: 'DELETE', headers: { 'If-Match': '"' + saved + '"' } });
      try { sessionStorage.removeItem(positionKey(state)); } catch {}
      notifyList();
    } catch (error) {
      if (!changed(error)) app.alerts.show({ type: 'warning' }, '帖子已提交。请到草稿箱确认草稿是否已删除。');
    }
  }

  // Composer loads, toolbar imports, reply retargets and closes share one intent.
  let latest = 0;
  function beginSwitch() {
    const token = ++latest, user = actor();
    return { current: () => token === latest && user === actor() };
  }

  function choose(title, detail, proceed, discard) {
    const Modal = core('common/components/Modal');
    return new Promise(resolve => {
      class LeaveDialog extends Modal {
        className() { return 'Modal--small ExtDraft-leave'; }
        title() { return title; }
        content() {
          const action = (label, value, style = '') => m('button.Button.Button--block[type=button]', {
            className: style, onclick: () => { this.hide(); resolve(value); },
          }, label);
          return m('.Modal-body', [
            m('p', detail),
            proceed && action(proceed, 'proceed', 'Button--primary'),
            action('继续编辑', 'stay'),
            action(discard, 'discard', 'Button--link'),
          ]);
        }
        onremove(vnode) {
          super.onremove?.(vnode);
          resolve('stay');
        }
      }
      app.modal.show(LeaveDialog);
    });
  }

  function finishComposition(editor) {
    return new Promise(resolve => {
      const done = () => {
        editor.el.removeEventListener('compositionend', done);
        clearTimeout(timeout);
        requestAnimationFrame(resolve);
      };
      const timeout = setTimeout(done, 1500);
      editor.el.addEventListener('compositionend', done, { once: true });
    });
  }

  async function prepareLeave(state, intent, action, record) {
    if (!intent.current()) return false;
    if (!state) return true;
    const { composer } = state.component;
    const owns = session(state);
    const valid = () => intent.current() && owns() && !state.component.loading && !state.removing;
    if (!valid()) return false;
    if (composer.editor?.composing) {
      await finishComposition(composer.editor);
      if (!valid() || composer.editor?.composing) return false;
    }
    const pending = () => window.ExtImagePaste?.pending?.(composer) ?? 0;
    if (pending()) {
      const decision = await choose('还有 ' + pending() + ' 张图片未插入', '取消插入会保留附件库中已上传的文件。',
        action === 'close' ? '等待后关闭' : '等待后切换', '取消这批插入');
      if (!valid() || decision === 'stay') return false;
      if (decision === 'discard') window.ExtImagePaste.cancel(composer);
      else if (!await window.ExtImagePaste.wait(composer)) return false;
      if (!valid() || pending()) return false;
    }
    const before = snapshot(state);
    const unchanged = () => valid() && !pending() && !composer.editor?.composing && before === snapshot(state);
    if (state.pending) {
      if (!await state.pending) return false;
      if (!unchanged()) {
        if (valid()) app.alerts.show({ type: 'info' }, '保存期间内容已变化，已留在当前稿。');
        return false;
      }
    }
    if (action === 'retarget') return unchanged();
    if (record?.id === state.id && state.revision > record.revision) {
      app.alerts.show({ type: 'info' }, '此草稿已保存更新，当前稿件已保留。');
      return false;
    }
    if (unsaved(state) || state.conflict) {
      const same = record?.id === state.id;
      const canSave = !same && !state.conflict;
      const target = record ? '将载入「' + (record.summary || '无摘要') + '」第 ' + record.revision + ' 版。' : '';
      state.deciding = true;
      const decision = await choose(state.conflict ? '草稿已在别处更新' : '当前修改尚未保存',
        target + (canSave ? '保存为草稿后可继续编辑。' : '放弃修改将丢弃本地未保存的内容。'),
        canSave && (action === 'close' ? '保存并关闭' : '保存并切换'), '放弃本次修改').finally(() => { state.deciding = false; });
      if (decision === 'stay' || !unchanged()) return false;
      if (decision === 'proceed') {
        if (!await saveDraft(state, 'leave')) return false;
        if (!unchanged() || state.snapshot !== before) {
          if (valid()) app.alerts.show({ type: 'info' }, '保存期间内容已变化，已留在当前稿。');
          return false;
        }
      }
    }
    if (state.pending || !unchanged()) return false;
    rememberPosition(state);
    return true;
  }

  async function prepareRetarget(composer) {
    return prepareLeave(editors.get(composer.fields), beginSwitch(), 'retarget');
  }

  function guardComposer(override) {
    const composer = app.composer;
    override(composer, 'load', async function (original, component, attrs = {}) {
      const intent = attrs.extDraftIntent ?? beginSwitch();
      const state = editors.get(this.fields);
      const fields = this.fields;
      const current = state && session(state);
      // Resolve the dependency before releasing the old document. Flarum can
      // now enter the new body synchronously, without an unguarded import gap.
      const Component = core('common/Component');
      const resolved = component.prototype instanceof Component ? component : await component();
      const loaded = resolved?.default ?? resolved;
      if (!intent.current() || this.fields !== fields || editors.get(fields) !== state || (current && !current())) return;
      if (!(loaded?.prototype instanceof Component)) throw new DraftOpenError('未能加载目标编辑器。');
      if (state) {
        if (!await prepareLeave(state, intent, 'switch', attrs.extDraftRecord) || !intent.current() || !active(state)) return;
        this.clear();
        m.redraw.sync();
      }
      return original(loaded, attrs);
    });
    override(composer, 'close', async function (original) {
      const intent = beginSwitch();
      const state = editors.get(this.fields);
      if (!state) return original();
      if (await prepareLeave(state, intent, 'close') && intent.current() && active(state)) {
        state.closing = true;
        try { this.hide(); } finally { state.closing = false; }
      }
    });
  }

  async function open(record, intent = beginSwitch()) {
    const user = actor();
    const composer = app.composer;
    if (!intent.current()) return false;
    const resume = editors.get(composer.fields);
    if (resume?.user === user && resume?.id === record.id && resume.revision === record.revision && !resume.published) {
      await composer.show();
      if (!intent.current() || !active(resume)) return false;
      if (record.discussionId) {
        const current = resume.component.attrs;
        const discussion = current.discussion ?? current.post?.discussion();
        if (discussion && !app.viewingDiscussion(discussion)) m.route.set(app.route.discussion(discussion, record.target.number ?? undefined));
      }
      return true;
    }

    record = await restoreTarget(record);
    if (!intent.current()) return false;
    if (!record) return null;
    const { scene, discussionId, postId } = record;
    const discussion = discussionId ? await app.store.find('discussions', discussionId, {}, { background: true }) : null;
    if (!intent.current()) return false;
    const post = postId ? await app.store.find('posts', postId, { include: 'user,discussion' }, { background: true }) : null;
    if (!intent.current()) return false;
    if (record.draft.tagIds?.length) await app.tagList?.load(['parent']);
    if (!intent.current()) return false;
    if (scene === 'edit' && !acceptBase(record.draft, contentHash(post))) return false;
    const isEdit = scene === 'wiki' || scene === 'playlist' || scene === 'edit';
    const name = scene === 'discussion' ? 'DiscussionComposer' : isEdit ? 'EditPostComposer' : 'ReplyComposer';
    const attrs = { extDraftId: record.id, extDraftIntent: intent,
      extDraftRecord: { id: record.id, revision: record.revision, summary: record.summary } };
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
    if (name === 'ReplyComposer') attrs.user = app.session.user;
    if (!await composer.load(() => registry.asyncModuleImport('flarum/forum/components/' + name), attrs)) return false;
    const body = composer.body;
    await composer.show();
    if (!intent.current() || composer.body !== body) return false;
    await composer.editorReady();
    const state = editors.get(composer.fields);
    if (!intent.current() || composer.body !== body || !state || state.user !== user || state.scene !== scene || state.id !== record.id) return false;
    if (unsaved(state)) {
      app.alerts.show({ type: 'info' }, '打开期间已有输入，已保留当前编辑内容。请重新载入草稿。');
      state.id = draftId();
      return false;
    }
    if (applyDraft(state, record)) app.alerts.show({ type: 'info' }, state.message);
    if (discussion) m.route.set(app.route.discussion(discussion, post?.number()));
    m.redraw();
    return true;
  }

  function checkpoint(fields) {
    const state = editors.get(fields);
    if (!state || state.atLimit) return;
    return saveDraft(state, 'checkpoint');
  }
  function submission(fields) {
    const state = editors.get(fields);
    if (!state || !active(state)) return null;
    return { state, id: state.id, revision: state.revision, flight: state.flight, current: session(state), sent: snapshot(state) };
  }
  window.ExtDrafts = { request, changed, markEdited, errorCode, open, beginSwitch, prepareRetarget, templateBaseline, checkpoint,
    retargetReply, mutate, DraftOpenError, submission, completed: discardPublishedDraft };

  // The native sidebar resolves immediately, before its async load can be
  // cancelled. flarum-tags then assigns tags to the previous draft. For a
  // managed switch, apply the route tags only to the new composer's fields.
  app.initializers.add('local-ext-draft-sidebar', () => {
    const { override } = core('common/extend');
    registry.onLoad('core', 'forum/components/IndexSidebar', module => {
      override((module.default ?? module).prototype, 'newDiscussionAction', async function (original) {
        const composer = app.composer, user = app.session.user;
        if (!user || !editors.has(composer.fields)) return original();
        const tag = app.currentTag?.(), parent = tag?.parent();
        const loaded = await composer.load(() => registry.asyncModuleImport('flarum/forum/components/DiscussionComposer'), { user });
        if (!loaded || user !== app.session.user) return;
        if (app.currentTag) composer.fields.tags = tag ? (parent ? [parent, tag] : [tag]) : [];
        await composer.show();
        return composer;
      });
    });
  }, -100);

  app.initializers.add('local-ext-drafts', () => {
    const { extend, override } = core('common/extend');
    const TextEditorButton = core('common/components/TextEditorButton');
    // Core hides the composer synchronously in its success callback. Suppress
    // only that callback when the request no longer describes the open draft.
    let preserve;
    if (app.composer) {
      guardComposer(override);
      override(app.composer, 'hide', function (original) {
        if (preserve) {
          preserve = null;
          return;
        }
        // DiscussionPage.onremove hides replies with an empty body. Empty text
        // can still represent a pending image, an edit or an in-flight request.
        const state = editors.get(this.fields);
        if (state && active(state) && !state.closing && (state.scene === 'reply' || state.scene === 'short')
            && !this.fields.content() && (state.component.loading || state.component.hasChanges())) {
          return this.minimize();
        }
        return original();
      });
    }
    extend(core('common/Model').prototype, 'save', function (promise, data) {
      const receipt = submitting.get(data);
      if (!receipt) return;
      submitting.delete(data);
      promise.then(() => {
        const { state, current, sent } = receipt;
        if (current() && snapshot(state) === sent) return discardPublishedDraft(receipt);
        preserve = receipt;
        queueMicrotask(() => { if (preserve === receipt) preserve = null; });
        if (current()) {
          state.component.loaded?.();
          if (state.scene === 'edit') state.baseHash = contentHash(state.component.attrs.post);
          checkpoint(state.component.composer.fields);
          app.alerts.show({ type: 'info' }, '已提交上一版，后续修改仍在编辑器中。');
        }
      }, () => {});
    });

    function register(composer, locate) {
      registry.onLoad('core', 'forum/components/' + composer, module => {
        const prototype = (module.default ?? module).prototype;
        extend(prototype, 'oninit', function () {
          const location = locate(this.attrs);
          if (!location || !actor()) return;
          const state = { id: this.attrs.extDraftId ?? draftId(), user: actor(), component: this, scene: location.scene, locate };
          if (state.scene === 'edit') state.baseHash = contentHash(this.attrs.post);
          editors.set(this.composer.fields, state);
        });
        extend(prototype, 'data', function (data) {
          const state = editors.get(this.composer.fields);
          if (!state) return;
          const target = context(state);
          if (target.scene === 'reply' && target.postId) data.extDraftReplyToPostId = Number(target.postId);
          submitting.set(data, submission(this.composer.fields));
        });
        if (override) {
          override(prototype, 'onsubmit', function (original, ...args) {
            const state = editors.get(this.composer.fields);
            if (this.loading || state?.removing || state?.reading || state?.published || this.composer.editor?.composing) return;
            return original(...args);
          });
          override(prototype, 'hasChanges', function (original) {
            const state = editors.get(this.composer.fields);
            if (!state || !active(state)) return original();
            return !!(state.pending || state.removing || state.conflict || window.ExtImagePaste?.pending?.(this.composer)
              || this.composer.editor?.composing || unsaved(state));
          });
        }
        if (composer === 'ReplyComposer') extend(prototype, 'headerItems', function (items) {
          const number = this.attrs.extDraftReplyNumber;
          if (number) items.add('ext-draft-reply-target', m('strong.ExtReply-target', '回复 #' + number), -20);
        });
      });
    }

    register('DiscussionComposer', () => ({ scene: 'discussion', discussionId: null, postId: null }));
    register('ReplyComposer', replyLocation);
    register('EditPostComposer', ({ post }) => {
      const discussion = post.discussion();
      if (!discussion) return null;
      let scene = 'edit';
      if (post.number() === 1) {
        if (['wiki', 'article'].includes(discussion.attribute('extDocumentType'))) scene = 'wiki';
        else if (Number.isInteger(discussion.attribute('extMusicPlaylistRevision'))) scene = 'playlist';
      }
      return { scene, discussionId: discussion.id(), postId: post.id() };
    });
    registry.onLoad('core', 'common/components/TextEditor', module => {
      extend((module.default ?? module).prototype, 'toolbarItems', function (items) {
        const state = editors.get(this.attrs.composer?.fields);
        if (state && actor() === state.user) {
          if (state.snapshot === undefined) initialize(state);
          items.add('ext-draft', controls(state, TextEditorButton), -40);
        }
      });
    });
  });
})();

module.exports = {};
