(() => {
  'use strict';
  const registry = flarum.reg;
  const core = name => registry.get('core', name);
  const api = (path, options = {}) => app.request({
    url: app.forum.attribute('apiUrl') + '/ext/wiki' + path, background: true, errorHandler() {}, ...options,
  });
  const alert = (type, text) => app.alerts.show({ type }, text);
  const route = (name, args = {}) => app.route('ext.wiki.' + name, args);
  const link = (href, label, icon) => m(core('common/components/LinkButton'), {
    href, icon, className: 'Button Button--link',
  }, label);
  const button = (label, action, attrs = {}) => m('button.Button[type=button]', { onclick: action, ...attrs }, label);
  const labels = { open: '待审核', merged: '已合并', closed: '已关闭' };
  const errorText = error => {
    const detail = error?.response?.errors?.[0];
    if (detail?.code === 'document_creation_paused') return '该栏目已暂停新建。请保留稿件或更换标签。';
    if (detail?.code === 'document_type_changed') return '标签对应的文档类型或版本已变化。请在编辑器中核对后再提交。';
    if (detail?.code === 'wiki_byline_user_unavailable') return '署名人无法查看这份修订，请检查署名与标签。';
    if (detail?.code === 'wiki_assignee_changed') return '审核负责人已变动，已刷新当前分工。';
    if (detail?.code === 'wiki_review_changed') return '审阅意见已更新，请核对后再合并。';
    if (detail?.code === 'wiki_joint_changed') return '提案已有变动或已单独处理，请重新核对后再联合合并。';
    if (detail?.code === 'wiki_byline_reason_required') return '请在「段落署名」中说明调整原署名的理由。';
    if (detail?.code === 'wiki_paragraph_ambiguous') return '有多段文字同时更改，请打开「段落署名」核对原段落。';
    if (detail?.code === 'wiki_byline_confirmation_required') return '仍有共同作者尚未确认署名。';
    if (Number(error?.status) === 409) return '修订已变化，请重新载入并核对差异。';
    if (Number(error?.status) === 403) return '当前账户没有此操作的权限。';
    return detail?.detail || error?.message || '请求失败，请重试。';
  };
  let panel;
  // A read-only body receives the same formatter HTML, typography and post decorators as a live post.
  // Never push old content into the post store or mount a second interactive CommentPost.
  class Preview {
    oninit({ attrs }) {
      this.reading = attrs.reading;
      if (!this.reading) this.load(attrs);
    }
    onbeforeupdate({ attrs }, old) {
      if (attrs.commit !== old.attrs.commit || attrs.proposal !== old.attrs.proposal) {
        this.controller?.abort();
        this.reading = attrs.reading;
        if (!this.reading) this.load(attrs);
      }
    }
    async load(attrs) {
      const controller = this.controller = new AbortController();
      this.error = false;
      try {
        const { data } = await api('/proposals/' + attrs.proposal + '/candidates/' + attrs.commit + '?view=read', { signal: controller.signal });
        if (!controller.signal.aborted) this.reading = data.reading;
      } catch {
        if (!controller.signal.aborted) this.error = true;
      } finally { if (!controller.signal.aborted) m.redraw(); }
    }
    onremove() { this.controller?.abort(); }
    bylines(root, { snapshot, commit }) {
      const reading = this.reading;
      if (reading.anchored) {
        const prefix = 'rev-' + commit + '-';
        for (const node of root.querySelectorAll('[id^="p-"]')) node.id = prefix + node.id;
        const rows = Object.fromEntries(snapshot.paragraphs.map(p => [p.id, p]));
        window.ExtWikiBylines.render(root, rows, prefix, location.href);
        if (location.hash.startsWith('#' + prefix)) document.getElementById(location.hash.slice(1))?.scrollIntoView();
      }
    }
    view({ attrs }) {
      if (!this.reading) return this.error ? m('p[role=alert]', ['此稿暂不可读。', button('重试', () => this.load(attrs))])
        : m('p[role=status]', '正在读取正文…');
      const post = app.store.getById('discussions', String(attrs.entryId))?.firstPost?.();
      const { snapshot, entryId, commit } = attrs;
      const reading = this.reading;
      const isWiki = snapshot.documentType !== 'article';
      const book = { ...snapshot, fieldCitations: reading.fields?.linked || [] };
      return [
        !reading.anchored && bylines().review(snapshot),
        window.ExtCommunity.readingPost({
          post: isWiki ? null : post, revision: commit, title: snapshot.title, html: reading.html,
          context: { reading, isWiki, isArticle: !isWiki, book, entry: isWiki ? entryId : null },
          ready: root => this.bylines(root, attrs),
        }),
      ];
    }
  }
  const candidateView = (record, old) => m(Preview, {
    commit: old?.id ?? record.candidateId, proposal: record.id,
    snapshot: old?.snapshot ?? record.candidate, entryId: record.entryId,
  });

  const Diff = window.ExtCommunity.RevisionDiff;
  const bylines = () => window.ExtWikiBylines;

  const sameProposal = (a, b) => !!a && !!b && ['entryId','id','baseRevisionId','fromRevision','expectedCandidateId']
    .every(key => String(a[key]) === String(b[key]));

  async function openEditor(context, snapshot, bylineReason = '', summary = '', conflictDraft = false, intent = window.ExtDrafts?.beginSwitch()) {
    const composer = app.composer;
    const user = app.session.user;
    context.documentType ??= snapshot.typeKey ?? snapshot.documentType;
    context.documentVersion ??= snapshot.typeVersion ?? snapshot.documentVersion;
    if (context.entryId && !context.fromRevision && !context.id) context.originalTagIds = snapshot.tagIds;
    if (!context.documentType || !context.documentVersion) throw new Error('无法确认文档类型。请刷新后再试。');
    if (context.fromRevision) bylineReason ||= '恢复修订 #' + context.fromRevision;
    await app.tagList?.load(['parent']);
    if ((intent && !intent.current()) || user !== app.session.user) return;
    const tags = snapshot.tagIds.map(id => app.store.getById('tags', String(id)));
    if (tags.some(tag => !tag)) throw new Error('部分标签已不可访问。');
    const existing = composer.fields?.extWikiProposal;
    if (sameProposal(existing, context)) {
      await composer.show();
      return;
    }
    if (!await composer.load(() => registry.asyncModuleImport('flarum/forum/components/DiscussionComposer'), {
      originalContent: snapshot.content, extWikiProposal: context, extDraftIntent: intent,
      extWikiInitial: { snapshot, tags, summary, conflictDraft, bylineReason },
    })) return;
    const body = composer.body;
    await composer.show();
    if (composer.body !== body || user !== app.session.user) return;
    await composer.editorReady();
  }
  function inspectEditor(component) {
    return component.composer.fields.extWikiProposal;
  }
  const contextOf = record => ({
    entryId: record.entryId, id: record.id, baseRevisionId: record.baseRevisionId, expectedCandidateId: record.candidateId,
    documentType: record.candidate.documentType, documentVersion: record.candidate.documentVersion,
    originalTagIds: record.current?.tagIds ?? record.base?.tagIds,
  });

  function conflictRange(record, meta, id) {
    const merged = window.ExtWikiReviewContent.mergeDraft(record.base, record.candidate, record.current, meta, id);
    return window.ExtWikiReviewContent.liveRange(merged.content, app.composer.fields.content(), merged.selection);
  }
  function chooseResolution(record, meta, id, text) {
    const composer = app.composer;
    if (sameProposal(composer.fields?.extWikiProposal, { ...contextOf(record), baseRevisionId: record.currentRevisionId })) {
      const range = conflictRange(record, meta, id);
      if (!range) return alert('info', '该段已手动改写或移动。请在编辑器中核对，已保留你的输入。');
      if (composer.fields.content().slice(...range) !== text) composer.editor.insertBetween(...range, text, false);
    }
    meta.resolutions.set(id, text);
  }

  // Preserve the latest public text. Apply only independent edits to stable paragraphs.
  async function openConflict(record, meta, paragraph) {
    const { base, candidate, current, currentRevisionId } = record;
    if (!record.canEdit || !base || !current || currentRevisionId !== meta.currentRevisionId) return;
    const merged = window.ExtWikiReviewContent.mergeDraft(base, candidate, current, meta, paragraph?.id);
    const ctx = { ...contextOf(record), baseRevisionId: currentRevisionId };
    // A manual resolution starts from the current book, adding independent records from the candidate.
    for (const field of ['bibliography', 'fieldCitations']) {
      const identity = item => field === 'bibliography' ? item.key : JSON.stringify([item.target, item.key, item.value]);
      const rows = data => new Map((data[field] ?? []).map(item => [identity(item), item]));
      const before = rows(base), mine = rows(candidate), head = rows(current);
      for (const [key, row] of mine) {
        if (JSON.stringify(head.get(key)) === JSON.stringify(before.get(key))) head.set(key, row);
      }
      merged[field] = [...head.values()];
    }
    await openEditor(ctx, merged, record.bylineReason, record.summary, true);
    if (sameProposal(app.composer.fields.extWikiProposal, ctx)) {
      if (merged.selection) {
        const range = window.ExtWikiReviewContent.liveRange(merged.content, app.composer.fields.content(), merged.selection);
        if (!range) return alert('info', '该段已手动改写或移动。请在编辑器中核对，已保留你的输入。');
        const editor = app.composer.editor;
        editor.moveCursorTo(range[0]);
        editor.select?.(...range);
      }
      if (app.composer.fields.extWikiProposal !== ctx) return;
      alert('info', '已从最新公开版起草，并保留可独立合入的原段文字。请对照候选稿补齐冲突、增删、资料和署名。');
    }
  }

  // Only a pending, unpublished proposal can explicitly adopt a newer definition.
  function submissionType(composer) {
    const current = window.ExtDocumentTypes.contextFor(composer);
    if (current.status === 'ready') return current.selection;
    if (current.status === 'review' && current.action === 'proposal'
        && current.inferredSelection?.split('@')[0] === current.definition?.typeKey
        && !composer.fields.extWikiProposal?.entryId && composer.fields.extWikiProposal?.id) {
      if (!window.confirm('文档版本已从 ' + current.selection + ' 变为 ' + current.inferredSelection
          + '。按新版本提交并重新审核？取消可继续编辑原稿。')) return null;
      return current.inferredSelection;
    }
    throw new Error(current.reason || '尚未确认文档类型，请核对标签后重试。');
  }

  async function submit(component) {
    if (component.loading) return;
    const composer = component.composer, fields = composer.fields, post = component.attrs.post, body = composer.body;
    component.loading = true;
    const draft = window.ExtDrafts?.submission(fields);
    const user = app.session.user, text = fields.content(), byline = fields.extWikiBylines, summary = fields.extReviewSummary;
    const originalTitle = fields.title?.(), target = fields.extWikiProposal;
    const tags = () => (fields.tags ?? []).map(tag => String(tag.id()));
    const selected = tags();
    const unchanged = () => composer.body === body && composer.fields === fields && app.session.user === user
      && text === fields.content() && fields.extWikiBylines === byline && fields.extReviewSummary === summary
      && fields.extWikiProposal === target && originalTitle === fields.title?.() && selected.join() === tags().join();
    try {
      const selection = submissionType(composer);
      if (!selection) return;
      let context = inspectEditor(component), title, tagIds;
      if (post && context?.id) {
        const { data } = await api('/proposals/' + context.id);
        if (!data.canEdit || String(data.entryId) !== String(post.discussion().id()) || data.candidateId !== context.expectedCandidateId) {
          throw new Error('提案已变化。请先核对最新稿，当前输入仍保留。');
        }
        ({ title, tagIds } = data.candidate);
      } else if (post) {
        const entryId = String(post.discussion().id());
        let { data: baseline } = await api('/entries/' + entryId + '/edit');
        const expected = component.extWikiExpectedRevision;
        if (baseline.revision !== expected) {
          const baseId = component.extWikiBaseRevisionId;
          if (!baseId) throw new Error('草稿基于较早的正文。请从修订历史核对当前版本，再提交修改。');
          const { data: previous } = await api('/entries/' + entryId + '/history/' + baseId);
          baseline = { ...previous.snapshot, baseRevisionId: baseId };
        }
        context = { entryId, baseRevisionId: baseline.baseRevisionId };
        title = baseline.title;
        tagIds = baseline.tagIds;
      } else {
        title = component.title();
        tagIds = selected;
      }
      if (!unchanged()) throw new Error('稿件已变化，请再次提交。');
      if (!title.trim() || !fields.content().trim()) throw new Error('请填写标题和正文。');
      await window.ExtBibliography.ready(composer);
      const book = window.ExtBibliography.get(composer);
      if (!book || composer.fields !== fields) throw new Error('书目载入失败，请重试。');
      const content = fields.content();
      const changes = { title, tagIds, content, ...book, summary: (fields.extReviewSummary || '').trim(), ...await bylines().submission(composer, content) };
      if (book !== window.ExtBibliography.get(composer)) throw new Error('书目已变化，请再次提交。');
      if (!unchanged()) throw new Error('稿件已变化，请再次提交。');
      const update = context?.id != null;
      if (!context?.entryId && (!update || selection !== context.documentType + '@' + context.documentVersion)) {
        changes.expectedSelection = selection;
      }
      const result = await api(update ? '/proposals/' + context.id : '/proposals', {
        method: update ? 'PATCH' : 'POST',
        body: update ? { ...changes, expectedCandidateId: context.expectedCandidateId, baseRevisionId: context.baseRevisionId }
          : { ...changes, entryId: context?.entryId ?? null, baseRevisionId: context?.baseRevisionId ?? null,
            ...(context?.fromRevision ? { fromRevision: context.fromRevision } : {}) },
      });
      document.dispatchEvent(new CustomEvent('ext:wiki-proposals-changed'));
      if (app.session.user !== user) return;
      const href = route('proposal', { id: result.data.id, tab: 'preview', ...(context?.entryId && { entryId: context.entryId }) });
      if (!unchanged() || book !== window.ExtBibliography.get(composer) || window.ExtImagePaste?.pending(composer)) {
        // Later keystrokes belong to the next candidate. A second submit must update
        // this very proposal, never POST a duplicate or PATCH the previous candidate.
        if (composer.body === body && composer.fields === fields && fields.extWikiProposal === target) {
          fields.extWikiProposal = contextOf(result.data);
          if (fields.extWikiBylines?.conflictDraft) fields.extWikiBylines = { ...fields.extWikiBylines, conflictDraft: false };
          document.dispatchEvent(new CustomEvent('ext:wiki-submitted', { detail: { id: result.data.id, entry: result.data.entryId } }));
          window.ExtDrafts?.checkpoint?.(fields);
        }
        app.alerts.show({ type: 'warning', controls: [link(href, '核对提案')] },
          '提案已保存，后续修改仍在编辑器中。请先核对已提交的版本。');
        return;
      }
      if (draft) window.ExtDrafts.completed(draft).catch(() => alert('warning', '提案已保存。请到草稿箱确认旧草稿是否已清理。'));
      composer.hide();
      composer.clear();
      const message = update ? '提案已更新。' : '修订提案已提交。';
      document.dispatchEvent(new CustomEvent('ext:wiki-submitted', { detail: { id: result.data.id, entry: context?.entryId } }));
      const review = context?.entryId && document.querySelector('.ExtWiki-entryTabs, .ExtEditions-article, .ExtReview-layer')
        ? panel.entry(href, '查看提案', 'Button Button--link') : link(href, '查看提案');
      app.alerts.show({ type: result.data.autoReason ? 'info' : 'success', controls: [review] }, message + (result.data.autoReason || ''));
    } catch (error) {
      if (['document_type_changed', 'document_creation_paused'].includes(error?.response?.errors?.[0]?.code)) {
        window.ExtDocumentTypes.reload();
      }
      alert('error', error?.response ? errorText(error) : error.message || '提交失败，请重试。');
    } finally { component.loaded(); }
  }

  async function restoreTarget(draft) {
    const target = draft.wikiProposal;
    if (!target?.id && !target?.entryId) return draft;
    let data;
    try {
      ({ data } = await api(target.id ? '/proposals/' + target.id : '/entries/' + target.entryId + '/edit'));
    } catch (error) {
      alert('error', errorText(error));
      return null;
    }
    if (target.id && (!data.canEdit || String(data.entryId) !== String(target.entryId)
        || data.candidateId !== target.expectedCandidateId)) {
      alert('warning', '提案已变化或无法继续编辑。可从草稿箱查看正文，再核对最新提案。');
      return null;
    }
    // Keep the draft's base revision. Refreshing identity must never silently rebase text.
    const documentType = target.id ? data.candidate.documentType : data.typeKey;
    const documentVersion = target.id ? data.candidate.documentVersion : data.typeVersion;
    const originalTagIds = target.id ? data.current?.tagIds ?? data.base?.tagIds : data.tagIds;
    return { ...draft, wikiProposal: { ...target, documentType, documentVersion, originalTagIds } };
  }

  window.ExtWikiReviews = { submit, inspectEditor, restoreTarget, active: () => panel?.active(), cleanup: () => panel?.cleanup(),
    entry: (...args) => panel.entry(...args), async suggest(entryId, published) {
      const intent = window.ExtDrafts?.beginSwitch();
      try {
        const { data } = await api('/entries/' + entryId + '/edit');
        if (intent && !intent.current()) return;
        if (published && data.baseRevisionId && Number(published) !== Number(data.baseRevisionId)) {
          panel.open(route('history', { entry: entryId, published }), document.activeElement);
          alert('info', '原帖已更新。请核对改动，再基于最新正文建议修改。');
          return;
        }
        await openEditor({ entryId: String(entryId), baseRevisionId: data.baseRevisionId }, data, '', '', false, intent);
      } catch (error) { alert('error', errorText(error)); }
    },
  };
  app.initializers.add('local-ext-wiki-reviews', () => {
    const { extend } = core('common/extend');
    const Page = core('common/components/Page');
    // Only keep reviewed revision IDs and labels while navigating this session.
    const joint = { items: new Map(), busy: false };
    const eventLabels = {
      submitted: '提交修订', updated: '更新内容', rebased: '同步基准', merged: '合并修订', closed: '关闭提案',
      assigned: '指派审核', released: '释放审核', 'confirm-byline': '确认署名', comment: '留言',
      'request-changes': '要求修改', 'request-review': '请求复核', approve: '认可本稿',
    };
    const refreshPost = async entry => {
      document.dispatchEvent(new CustomEvent('ext:wiki-fields-saved', { detail: { entry } }));
      const current = app.store.getById('discussions', String(entry));
      const first = current?.firstPost?.();
      if (!first || !panel.active()) return;
      try {
        await app.store.find('posts', first.id(), { include: 'user,discussion' }, { background: true });
        m.redraw();
      } catch { alert('warning', '提案已合并，原帖暂未能更新。'); }
    };
    const changed = () => document.dispatchEvent(new CustomEvent('ext:wiki-proposals-changed'));
    const timeFormat = new Intl.DateTimeFormat('zh-CN', { dateStyle: 'medium', timeStyle: 'short' });
    const time = iso => iso && m('time', { datetime: iso }, timeFormat.format(new Date(iso)));
    const positive = value => /^[1-9]\d*$/.test(value || '') && Number.isSafeInteger(Number(value)) ? Number(value) : null;
    const tagNames = ids => ids.map(id => app.store.getById('tags', String(id))?.name() || '#' + id).join('、');
    const selection = (label, value, options, select, disabled = false) => m('select.FormControl', {
      'aria-label': label, value, disabled, onchange: e => select(e.target.value),
    }, options.map(([key, title]) => m('option', { value: key }, title)));
    function focusElement(id) {
      requestAnimationFrame(() => requestAnimationFrame(() => {
        const el = document.getElementById(id);
        el?.focus({ preventScroll: true });
        el?.scrollIntoView({ block: 'nearest' });
      }));
    }
    const paragraphText = (s, p) => s.content.slice(p.start, p.end);

    const { changedParagraphs } = window.ExtWikiReviewContent;

    // Keep one bounded line diff for the entire source, including headings, whitespace and metadata.
    const ReviewDiff = {
      view({ attrs: { base, candidate, comment }, state }) {
        if (state.base !== base || state.candidate !== candidate) {
          state.base = base;
          state.candidate = candidate;
          state.changes = changedParagraphs(base, candidate);
          state.limit = 30;
        }
        const rows = state.changes;
        return m('.ExtWiki-changeGrid', { className: rows.length ? 'hasChanges' : '' }, [
          rows.length > 0 && m('aside.ExtWiki-changeIndex', [
            m('strong', '正文变动 · ' + rows.length),
            m('ul', rows.slice(0, state.limit).map(({ p, removed, label }) => {
              const text = paragraphText(p ? candidate : base, p || removed).slice(0, 80);
              return m('li', [
                m('small', label),
                m('p', text),
                p && comment && button('对此段留言', () => comment(p), { className: 'Button--link' }),
              ]);
            })),
            rows.length > state.limit && button('更多段落', () => { state.limit += 30; }),
          ]),
          m('.ExtWiki-changeBody', [
            m(Diff, { base, candidate }),
            base.content === candidate.content && m('p.ExtWiki-reviewStatus', '正文没有变化。'),
          ]),
        ]);
      },
    };

    // Keep unfinished feedback in this SPA and recheck access before restoring it.
    const unfinished = new Map();
    let backToList;
    document.addEventListener('ext:wiki-proposals-changed', () => { backToList = null; });

    class ReviewPanel {
      get rows() { return this.pages.items ?? []; }
      get openOnly() { return this.box === 'todo' || this.box === 'unassigned'; }

      openProposal(event, row) {
        if (event.button !== 0 || event.ctrlKey || event.shiftKey || event.altKey || event.metaKey) return;
        event.preventDefault();
        backToList = this.error || this.loading ? null : {
          id: row.id, owner: app.session.user, panel: history.state?.extPanel, expires: Date.now() + 60000,
          url: route('proposals', this.filters()), top: panel.scrollTop() ?? window.scrollY,
          pages: this.pages, cursor: this.cursor, meta: this.meta,
        };
        panel.navigate(route('proposal', { id: row.id, ...this.filters() }));
      }

      restoreList() {
        const saved = backToList;
        if (this.id || this.entry) return false;
        backToList = null;
        if (!saved || saved.expires <= Date.now() || saved.owner !== app.session.user
          || saved.panel !== history.state?.extPanel || saved.url !== route('proposals', this.filters())) return false;
        this.pages = saved.pages;
        this.cursor = saved.cursor;
        this.meta = saved.meta;
        if (!this.embedded) app.setTitle('修订提案');
        requestAnimationFrame(() => requestAnimationFrame(() => {
          if (this.gone || saved.owner !== app.session.user) return;
          const row = document.getElementById('ext-proposal-' + saved.id);
          if (!row) return;
          const target = row.closest('.ExtReview-layer') ?? window;
          target.scrollTo({ top: saved.top, behavior: 'instant' });
          row.focus({ preventScroll: true });
        }));
        return true;
      }

      oninit(vnode) {
        this.embedded = !!vnode.attrs.params;
        this.param = name => this.embedded ? vnode.attrs.params[name] : m.route.param(name);
        this.submitted = ({ detail }) => {
          if (this.id && String(detail.id) !== String(this.id)) return;
          if (this.entry || (this.scope && String(detail.entry) !== String(this.scope))) return;
          if (this.id) this.tab = 'preview';
          this.load();
        };
        document.addEventListener('ext:wiki-submitted', this.submitted);
        if (joint.user !== app.session.user?.id()) {
          joint.items.clear();
          unfinished.clear();
          backToList = null;
          joint.user = app.session.user?.id();
        }
        this.viewer = joint.user;
        this.id = positive(this.param('id'));
        this.entry = positive(this.param('entry'));
        this.scope = positive(this.param('entryId'));
        this.box = ['todo', 'mine', 'unassigned'].includes(this.param('box')) ? this.param('box') : 'visible';
        this.status = ['merged', 'closed', 'all'].includes(this.param('status')) ? this.param('status') : 'open';
        this.tab = ['discussion', 'preview', 'source', 'history'].includes(this.param('tab')) ? this.param('tab') : 'diff';
        this.events = [];
        this.selected = new Set();
        this.pages = window.ExtCommunity.createPageRows();
        this.meta = {};
        this.note = '';
        this.opinion = 'comment';
        if (!this.restoreList()) this.load();
        app.tagList?.load(['parent'])?.then(() => m.redraw(), () => {});
      }
      onremove(vnode) {
        this.gone = true;
        const r = this.record;
        if (this.id && this.viewer === joint.user && r?.status === 'open' && r.canViewActivity && (this.note || this.conflict)) {
          this.parked = { note: this.note, opinion: this.opinion, reply: this.reply?.id, anchor: this.anchor?.id,
            stale: this.staleNote, candidateId: r.candidateId, revision: r.currentRevisionId, conflict: this.conflict };
          unfinished.set(this.id, this.parked);
        }
        this.comparison?.abort();
        this.request?.abort();
        this.activityRequest?.abort();
        document.removeEventListener('ext:wiki-submitted', this.submitted);
      }
      filters(box = this.box, status = this.status) {
        return { ...(this.scope && { entryId: this.scope }), box, status };
      }
      listUrl() {
        return this.param('box') || this.scope ? route('proposals', this.filters())
          : route('proposals', this.record.entryId ? { entryId: this.record.entryId } : { box: 'mine' });
      }
      async load(before) {
        this.request?.abort();
        const request = this.request = new AbortController();
        this.error = null;
        this.loading = true;
        const { id, entry } = this;
        const params = new URLSearchParams(id || entry ? {} : this.filters());
        if (!id && !entry && this.openOnly) params.set('status', 'open');
        else if (params.get('status') === 'all') params.delete('status');
        if (before) params.set('before', before);
        const path = entry ? '/entries/' + entry + '/history' : id ? '/proposals/' + id : '/proposals';
        try {
          const { data, meta } = await api(path + (params.size ? '?' + params : ''), { signal: request.signal });
          if (request.signal.aborted) return;
          if (id) {
            if (this.embedded && this.scope && String(data.entryId) !== String(this.scope)) throw new Error('提案不属于此篇文章。');
            this.apply(data);
            if (data.canConfirm) focusElement('ext-review-first-invite');
            const old = positive(this.param('candidate'));
            if (data.canViewActivity && old && old !== data.candidateId) {
              this.old = { id: old };
              await this.readCandidate(old);
            } else if (data.canViewActivity && ['discussion', 'history'].includes(this.tab)) {
              await this.activity(null, positive(this.param('event')));
            }
          } else {
            this.meta = before ? { ...this.meta, ...meta } : meta ?? {};
            this.cursor = meta?.nextCursor;
            if (!entry) data.forEach(row => this.checkJoint(row));
            this.pages.merge(data, !before);
            if (entry && !before && positive(this.param('published')) && this.meta.headId) {
              const published = positive(this.param('published'));
              this.sameEdition = published === Number(this.meta.headId);
              this.compare(this.meta.headId, this.sameEdition ? 'read' : 'pair', this.sameEdition ? null : published);
            } else if (entry && !before && positive(this.param('revision'))) {
              const from = positive(this.param('from'));
              const mode = ['source','parent'].includes(this.param('mode')) ? this.param('mode') : 'read';
              this.compare(positive(this.param('revision')), from ? 'pair' : mode, from);
            }
          }
          if (!this.embedded && !request.signal.aborted) app.setTitle(id ? data.title : entry ? '修订历史' : '修订提案');
        } catch (error) {
          if (request.signal.aborted) return;
          this.error = errorText(error);
          this.retry = before;
          if (!before || [403, 404].includes(Number(error.status))) {
            backToList = null;
            this.pages.merge([], true);
            this.meta = {};
            this.cursor = null;
            this.record = this.historyDiff = null;
            if (id) joint.items.delete(String(id));
          }
        } finally {
          if (!request.signal.aborted) { this.loading = false; m.redraw(); }
        }
      }
      async work(fn) {
        if (this.busy || this.gone || this.loading) return;
        this.busy = true;
        try { await fn(); } catch (error) { if (!this.gone) alert('error', errorText(error)); }
        finally { this.busy = false; if (!this.gone) m.redraw(); }
      }
      apply(row) {
        const listed = backToList?.pages.find(row.id);
        if (listed && ['updatedAt', 'status', 'candidateId', 'assigneeId', 'reviewState', 'canConfirm', 'canMerge']
          .some(key => listed[key] !== row[key])) backToList = null;
        this.checkJoint(row);
        if (this.record && this.record.candidateId !== row.candidateId) {
          this.clearTarget();
          this.staleNote = !!this.note;
          this.conflict = null;
        }
        this.record = row;
        this.closing = false;
        this.selected.clear();
        const saved = unfinished.get(this.id);
        unfinished.delete(this.id);
        this.old = null;
        if (!row.canEdit || this.conflict?.currentRevisionId !== row.currentRevisionId) this.conflict = null;
        if (saved && row.status === 'open' && row.canViewActivity && this.viewer === joint.user) {
          const same = saved.candidateId === row.candidateId;
          if (same && row.canEdit && saved.revision === row.currentRevisionId) this.conflict = saved.conflict;
          if (saved.note && !this.note) {
            this.note = saved.note;
            this.staleNote = !same || saved.stale;
            if (!this.staleNote) {
              this.anchor = row.candidate.paragraphs.find(p => p.id === saved.anchor);
              if (saved.reply) this.reply = { id: saved.reply, note: '意见 #' + saved.reply };
              if ((saved.opinion === 'request-review' && row.canEdit && row.reviewState !== 'request-review')
                  || (row.canMerge && ['request-changes','approve'].includes(saved.opinion))) this.opinion = saved.opinion;
            }
          }
        }
        this.original = null;
        this.activityRequest?.abort();
        this.events = [];
        this.activityLoaded = this.activityBusy = false;
        this.nextEvent = this.activityError = null;
      }
      checkJoint(row) {
        const picked = joint.items.get(row.id);
        if (!picked || joint.busy) return;
        if (!row.canMerge || row.baseRevisionId !== picked.baseRevisionId || row.candidateId !== picked.expectedCandidateId
          || row.reviewEventId !== picked.expectedReviewEventId
          || ('currentRevisionId' in row && row.currentRevisionId !== picked.baseRevisionId)) picked.stale = true;
      }
      addToJoint(row) {
        if (joint.busy || this.old || !row.entryId || !row.canMerge) return;
        if (!joint.items.has(row.id) && joint.items.size >= 12) return alert('warning', '一次最多联合合并 12 篇。');
        if ([...joint.items.values()].some(item => item.entryId === row.entryId && item.id !== row.id)) {
          return alert('warning', '该篇已有一份提案入选，请先移除原提案。');
        }
        joint.items.set(row.id, { id: row.id, entryId: row.entryId, expectedCandidateId: row.candidateId,
          expectedReviewEventId: row.reviewEventId, baseRevisionId: row.baseRevisionId, title: row.title });
      }
      mergeJoint() {
        if (this.old || joint.busy || this.busy || joint.items.size < 2 || [...joint.items.values()].some(i => i.stale)) return;
        const members = [...joint.items.values()].map(({ title, ...item }) => item);
        if (!window.confirm('确认合并已核对的 ' + members.length + ' 篇修订？所有提案将一起生效。')) return;
        return this.work(async () => {
          joint.busy = true;
          try {
            const { data } = await api('/proposals/merge-together', { method: 'POST', body: { members } });
            joint.items.clear();
            for (const row of data) refreshPost(row.entryId);
            app.discussions.refresh();
            changed();
            alert('success', '已联合合并 ' + data.length + ' 篇修订。');
            if (!this.gone) await this.load();
          } catch (error) {
            joint.busy = false;
            if ([403, 404, 409].includes(Number(error.status))) {
              await Promise.all(members.map(async item => {
                const picked = joint.items.get(item.id);
                try {
                  const { data } = await api('/proposals/' + item.id);
                  if (picked === joint.items.get(item.id)) this.checkJoint(data);
                } catch (e) {
                  if (picked && picked === joint.items.get(item.id)) {
                    if ([403, 404].includes(Number(e.status))) joint.items.delete(item.id);
                    else picked.stale = true;
                  }
                }
              }));
              if (!this.gone) await this.load();
            }
            throw error;
          } finally { joint.busy = false; m.redraw(); }
        });
      }
      jointSelection() {
        if (!joint.items.size || this.old) return null;
        const disabled = joint.busy || this.busy || this.loading;
        const items = [...joint.items.values()];
        return m('section.ExtWiki-reviewCard[aria-label="联合合并"]', [
          m('.ExtWiki-reviewTools', [
            m('strong', '联合合并 · ' + items.length + ' 篇'),
            button('确认合并', () => this.mergeJoint(), { disabled: disabled || items.length < 2 || items.some(i => i.stale), className: 'Button--primary' }),
            button('清空', () => joint.items.clear(), { disabled, className: 'Button--link' }),
          ]),
          m('ul.ExtWiki-reviewList', items.map(item => m('li', { key: item.id }, [
            link(route('proposal', { id: item.id }), item.title),
            m('small', (item.stale ? '需重新核对 · ' : '') + '#' + item.expectedCandidateId),
            button('移除', () => joint.items.delete(item.id), { disabled, className: 'Button--link' }),
          ]))),
        ]);
      }
      mutate(action, extra = {}, method = 'POST') {
        const before = this.record;
        if (this.old || before.status !== 'open') return;
        const body = { expectedCandidateId: before.candidateId, ...extra };
        const opinion = ['comment', 'request-changes', 'approve', 'request-review'].includes(action);
        if (action === 'merge') Object.assign(body, { baseRevisionId: before.baseRevisionId, expectedReviewEventId: before.reviewEventId });
        if (opinion && this.note.trim()) body.note = this.note.trim();
        if (['comment', 'request-changes'].includes(action)) {
          if (this.anchor) body.paragraphId = this.anchor.id;
          if (this.reply) body.replyTo = this.reply.id;
        }
        return this.work(async () => {
          try {
            const { data } = await api('/proposals/' + before.id + '/' + action, { method, body });
            changed();
            if (data.entryId && action === 'merge') {
              refreshPost(data.entryId);
              app.discussions.refresh();
            }
            if (data.status !== 'open') joint.items.delete(before.id);
            if (opinion && this.parked && unfinished.get(this.id) === this.parked) {
              this.parked.note = '';
              if (!this.parked.conflict) unfinished.delete(this.id);
            }
            if (!this.gone) {
              this.apply(data);
              if (opinion) {
                this.note = '';
                this.clearTarget();
                this.tab = 'discussion';
              }
              if (data.canViewActivity && ['discussion', 'history'].includes(this.tab)) await this.activity();
            }
            alert('success', {
              'confirm-byline': '已确认所选段落的署名。', merge: '修订已合并。', close: '提案已关闭。', rebase: '提案已同步至最新基准。',
              comment: '留言已保存。', 'request-changes': '已要求作者修改。', 'request-review': '已请求复核。',
              approve: '已认可当前候选稿。', assignee: method === 'DELETE' ? '已放回待认领队列。' : '已更新审核负责人。',
            }[action]);
          } catch (error) {
            if (this.gone) return;
            const issue = error.response?.errors?.[0];
            if (action === 'rebase' && issue?.code === 'wiki_rebase_conflict'
              && issue.meta?.currentRevisionId === before.currentRevisionId) {
              this.conflict = { ...issue.meta, resolutions: new Map() };
              this.tab = 'diff';
              focusElement('ext-review-conflict');
              return;
            }
            if ([403, 404, 409].includes(Number(error.status))) {
              await this.load();
              if (this.record && this.record.candidateId !== before.candidateId) {
                this.tab = 'diff';
                if (!this.old && this.record.canViewActivity) await this.compareCandidate(before.candidateId);
              }
            }
            throw error;
          }
        });
      }
      async readCandidate(id) {
        if (this.embedded) panel.replace({ candidate: id });
        const value = this.old = { id };
        try {
          const { data } = await api('/proposals/' + this.record.id + '/candidates/' + id, { signal: this.request.signal });
          if (!this.gone && this.old === value) value.snapshot = data.snapshot;
        } catch (error) {
          if (!this.gone) value.error = errorText(error);
        }
      }
      async compareCandidate(id) {
        const record = this.record;
        const { data } = await api('/proposals/' + record.id + '/candidates/' + id, { signal: this.request.signal });
        if (!this.gone && record === this.record) this.original = { id, kind: 'previous', snapshot: data.snapshot };
      }
      async activity(before = null, target = null) {
        this.activityRequest?.abort();
        const request = this.activityRequest = new AbortController();
        this.activityError = null;
        this.activityBusy = true;
        if (!before) this.events = [];
        try {
          do {
            const query = before ? '?before=' + encodeURIComponent(before) : '';
            const result = await api('/proposals/' + this.record.id + '/activity' + query, { signal: request.signal });
            if (request.signal.aborted) return;
            this.events.push(...result.data);
            this.nextEvent = before = result.meta?.nextCursor;
            this.activityLoaded = true;
            // A notification may point to an older page. Stop once the descending cursor passes it.
          } while (target && before && Number(before) > target && this.events.length < 200);
          if (target) focusElement('ext-review-event-' + target);
        } catch (error) {
          if (!request.signal.aborted) this.activityError = errorText(error);
        } finally {
          if (!request.signal.aborted) { this.activityBusy = false; m.redraw(); }
        }
      }
      switchTab(tab) {
        this.tab = tab;
        if (this.embedded) panel.replace({ tab });
        if (['discussion', 'history'].includes(tab) && !this.activityLoaded && !this.activityBusy) this.activity();
      }
      clearTarget() {
        this.reply = this.anchor = null;
        this.opinion = 'comment';
      }
      discuss(p = null, reply = null) {
        this.anchor = p;
        this.reply = reply;
        this.opinion = 'comment';
        this.switchTab('discussion');
        focusElement('ext-review-note');
      }
      opinionForm(r) {
        const options = [['comment', '留言']];
        if (r.canMerge) options.push(['request-changes', '要求修改'], ['approve', '认可本稿']);
        if (r.canEdit && r.reviewState !== 'request-review') options.push(['request-review', '请求复核']);
        const linked = ['comment', 'request-changes'].includes(this.opinion);
        const disabled = this.busy || this.loading;
        return m('section.ExtWiki-reviewCard', [
          this.staleNote && m('p[role=status]', '已切换到新稿，以下是你针对旧稿未发出的意见。请先核对。'),
          linked && (this.reply || this.anchor) && m('.ExtWiki-reviewTools', [
            m('small', this.reply ? '回复 · ' + this.reply.note.slice(0, 100)
              : '针对本段 · ' + paragraphText(r.candidate, this.anchor).slice(0, 100)),
            button('取消定位', () => this.clearTarget(), { className: 'Button--link', disabled }),
          ]),
          m('textarea.FormControl#ext-review-note', { 'aria-label': '审核意见', maxlength: 2000, rows: 3,
            placeholder: linked ? '写下意见或问题…' : '补充说明（可选）', value: this.note, disabled,
            oninput: e => { this.note = e.target.value; this.staleNote = false; } }),
          m('.ExtWiki-reviewTools', [
            selection('意见类型', this.opinion, options, value => { this.opinion = value; }, disabled),
            button(this.staleNote ? '已核对新稿' : '提交意见', () => {
              if (this.staleNote) this.staleNote = false;
              else this.mutate(this.opinion);
            }, { className: 'Button--primary', disabled: disabled || (linked && !this.note.trim()) }),
          ]),
        ]);
      }
      activityView(r) {
        const discussion = this.tab === 'discussion';
        const items = discussion ? this.events : this.events.filter(event => !['comment', 'request-changes', 'approve', 'request-review'].includes(event.action));
        const paragraphs = new Map(r.candidate.paragraphs.map(p => [p.id, p]));
        return [
          discussion && r.status === 'open' && this.opinionForm(r),
          m('ol.ExtWiki-events', items.map(event => {
            const current = event.candidateId === r.candidateId;
            const paragraph = current && paragraphs.get(event.paragraphId);
            return m('li', { key: event.id, id: 'ext-review-event-' + event.id, tabindex: -1 }, [
              m('.ExtWiki-reviewHeading', [
                m('strong', [event.actorName || '成员', ' · ', eventLabels[event.action] || '记录', event.assigneeName && ' → ' + event.assigneeName]),
                time(event.createdAt),
              ]),
              paragraph && m('blockquote', paragraphText(r.candidate, paragraph).slice(0, 180)),
              event.replyTo && m('small', '回复意见 #' + event.replyTo),
              event.note && m('p', event.note),
              m('.ExtWiki-reviewTools', [
                current ? m('small', '当前稿 #' + event.candidateId) :
                  button('查看旧稿 #' + event.candidateId, () => this.work(async () => {
                    await this.readCandidate(event.candidateId);
                    focusElement('ext-review-old');
                  }),
                    { disabled: this.busy, className: 'Button--link' }),
                discussion && event.note && r.status === 'open' && button('回复 #' + event.id,
                  () => this.discuss(paragraph || null, event), { disabled: this.busy, className: 'Button--link' }),
              ]),
            ]);
          })),
          this.activityBusy && m('p[role=status]', '正在读取活动…'),
          this.activityError && m('p[role=alert]', [this.activityError, button('重试', () => this.activity(this.nextEvent))]),
          !this.activityBusy && !this.activityError && this.nextEvent && button('更早的活动', () => this.activity(this.nextEvent)),
        ];
      }
      confirmation(r) {
        if (!r.canConfirm) return null;
        const pending = new Set((r.pendingBylines || []).filter(p => p.userId === joint.user).map(p => p.paragraphId));
        const rows = r.invitedParagraphs?.length ? r.invitedParagraphs
          : r.candidate.paragraphs.filter(p => pending.has(p.id)).map(p => ({ id: p.id, text: paragraphText(r.candidate, p) }));
        return m('section.ExtWiki-reviewCard', [
          m('strong', '请核对以下段落的署名 · 候选 #' + r.candidateId),
          rows.map((item, index) => m('label.ExtWiki-confirmCredit', { key: item.id }, [
            m('input[type=checkbox]', { id: index ? null : 'ext-review-first-invite', checked: this.selected.has(item.id), disabled: this.busy,
              onchange: e => e.target.checked ? this.selected.add(item.id) : this.selected.delete(item.id) }),
            m('span', item.text),
          ])),
          r.invitedSources?.length ? m('ul', r.invitedSources.map(row => m('li', [
            m('code', row.key), ' · ', row.url ? m('a', { href: row.url, target: '_blank', rel: 'noopener noreferrer' }, row.title) : row.title,
            row.author && ' · ' + row.author,
          ]))) : null,
          button('确认所选署名（' + this.selected.size + ' 段）',
            () => this.mutate('confirm-byline', { paragraphIds: [...this.selected] }),
            { disabled: !this.selected.size || this.busy, className: 'Button--primary' }),
        ]);
      }
      assignment(r) {
        if (r.status !== 'open') return null;
        if (!r.canMerge) return r.assigneeName && m('p.ExtWiki-reviewStatus', '审核人 · ' + r.assigneeName);
        const assign = id => this.mutate('assignee', {
          expectedAssigneeId: r.assigneeId, ...(id && { assigneeId: id }),
        }, id ? 'PUT' : 'DELETE');
        const others = (r.reviewers || []).filter(user => user.id !== (r.assigneeId || joint.user));
        return m('.ExtWiki-reviewTools', [
          m('span', r.assigneeId ? '审核人 · ' + r.assigneeName : '待认领'),
          !r.assigneeId && button('认领审核', () => assign(joint.user), { disabled: this.busy }),
          others.length > 0 && selection('指派审核人', '', [['', r.assigneeId ? '转交…' : '指派…'],
            ...others.map(user => [user.id, user.name])], id => { if (id) assign(id); }, this.busy),
          r.assigneeId && button('放回队列', () => assign(null), { className: 'Button--link', disabled: this.busy }),
        ]);
      }
      resolveFields(r) {
        const state = this.conflict;
        const old = new Map(r.base.paragraphs.map(p => [p.id, p.hash]));
        const mine = new Map(r.candidate.paragraphs.map(p => [p.id, p]));
        const edits = [];
        for (const p of r.current.paragraphs) {
          const proposed = mine.get(p.id);
          if (!proposed || proposed.hash === p.hash || old.get(p.id) === p.hash || old.get(p.id) === proposed.hash) continue;
          const latest = paragraphText(r.current, p);
          const draft = paragraphText(r.candidate, proposed);
          const set = text => chooseResolution(r, state, p.id, text);
          edits.push(m('div.ExtWiki-fieldConflict', { key: p.id }, [
            m('.ExtWiki-reviewTools', [
              m('strong', '冲突段落 ' + (edits.length + 1)),
              button('采用候选稿', () => set(draft)), button('采用公开版', () => set(latest)),
            ]),
            m('small', !state.resolutions.has(p.id) ? '待核对 · 当前显示公开版'
              : state.resolutions.get(p.id) === draft ? '已选候选稿' : '已选公开版'),
            m('pre', state.resolutions.get(p.id) ?? latest),
            button('手动改写', () => this.work(() => openConflict(r, state, p)), { disabled: this.busy }),
          ]));
        }
        return [
          state.fields.includes('title') && m('label', ['合并标题', m('input.FormControl[maxlength=200]', {
            value: state.title ?? r.current.title, oninput: e => { state.title = e.target.value; },
          })]),
          state.fields.includes('tagIds') && selection('合并标签', state.tagIds === r.candidate.tagIds ? 'mine' : 'current',
            [['current', '采用公开版标签'], ['mine', '采用候选稿标签']], key => {
              state.tagIds = key === 'mine' ? r.candidate.tagIds : r.current.tagIds;
            }),
          edits,
          m('p.ExtWiki-reviewStatus', '以最新公开版为底稿。请在编辑器中核对增删、排序、资料和署名。'),
        ];
      }
      conflictPanel(r) {
        if (!this.conflict || !r.base || !r.current) return null;
        const fields = this.conflict.fields || [];
        const ids = new Set(fields.map(field => field.split('.')[1]));
        const blocks = snapshot => snapshot.paragraphs.filter(p => ids.has(p.id));
        const names = { content: '正文', tagIds: '标签', title: '标题', 'content.format': '格式', 'paragraphs.order': '段落顺序' };
        return m('section#ext-review-conflict.ExtWiki-reviewCard', { tabindex: -1 }, [
          m('strong', '存在冲突 · ' + fields.map(field => names[field] || field).join('、')),
          m('.ExtWiki-conflictGrid', [['共同基准', r.base], ['候选稿', r.candidate], ['最新公开版', r.current]].map(([name, snapshot]) => {
            const found = blocks(snapshot);
            return m('div', [m('strong', name), m('p', snapshot.title), m('small', tagNames(snapshot.tagIds)),
              m('pre', found.length ? found.map(p => paragraphText(snapshot, p)).join('\n') : snapshot.content),
              bylines().review(snapshot)]);
          })),
          r.canEdit && this.resolveFields(r),
          r.canEdit ? button('在编辑器中核对合并稿', () => this.work(() => openConflict(r, this.conflict)), { disabled: this.busy, className: 'Button--primary' })
            : button('请作者解决', () => { this.discuss(); this.opinion = 'request-changes'; }),
        ]);
      }
      actions(r, stale) {
        if (!r.canMerge && !r.canEdit) return null;
        const disabled = this.loading || this.busy || joint.busy;
        const pending = r.pendingBylines?.length > 0;
        const picked = joint.items.get(r.id);
        return [
          stale && m('p[role=status]', '原文已有新修订，请先同步基准。'),
          pending && m('p[role=status]', '还有 ' + r.pendingBylines.length + ' 项段落署名待确认。'),
          r.reviewState === 'request-changes' && m('p[role=status]', '审核人提出了修改要求，请在讨论中核对。'),
          m('.ExtWiki-reviewTools.ExtWiki-reviewActions', [
            r.canEdit && button('编辑提案', () => this.work(() => openEditor(contextOf(r), r.candidate, r.bylineReason, r.summary)), { disabled }),
            this.tab !== 'discussion' && button('提交意见', () => { this.switchTab('discussion'); focusElement('ext-review-note'); }, { disabled }),
            stale && button('同步基准', () => this.mutate('rebase'), { disabled, className: 'Button--primary' }),
            r.canMerge && !stale && (!picked || picked.stale) &&
              button('合并修订', () => this.mutate('merge'), { disabled: disabled || pending, className: 'Button--primary' }),
            r.canMerge && r.entryId && r.baseRevisionId && !stale && (!picked || picked.stale) &&
              button(picked ? '重新加入联合合并' : '加入联合合并', () => this.addToJoint(r), { disabled: disabled || pending, className: 'Button--link' }),
            !this.closing && button('关闭提案', () => {
              this.closing = true;
              this.closeNote = '';
              focusElement('ext-review-close');
            }, { disabled, className: 'Button--link' }),
          ]),
          this.closing && m('section.ExtWiki-reviewCard', [
            m('strong', '确认关闭这份修订提案？'),
            m('textarea.FormControl#ext-review-close[aria-label=关闭原因][rows=2][maxlength=2000]', {
              placeholder: '说明原因（可选）', value: this.closeNote, oninput: e => this.closeNote = e.target.value,
            }),
            m('.ExtWiki-reviewTools', [
              button('确认关闭', () => this.mutate('close', { note: this.closeNote.trim() }), { disabled, className: 'Button--danger' }),
              button('取消', () => { this.closing = false; }, { disabled }),
            ]),
          ]),
        ];
      }
      diff(r, stale) {
        if (!r.baseRevisionId && !this.original && (!r.lastReviewedCandidateId || r.lastReviewedCandidateId === r.candidateId)) return [
          m('p.ExtWiki-reviewStatus', '首次提交 · 候选 #' + r.candidateId),
          window.ExtBibliography.changes(r.candidate, null),
          candidateView(r),
        ];
        const base = this.original?.snapshot || r.base;
        const options = [['base', r.baseRevisionId ? '基准 #' + r.baseRevisionId : '首次提交']];
        if (stale && r.current) options.push(['current', '当前公开版 #' + r.currentRevisionId]);
        const previous = this.original?.kind === 'previous' ? this.original.id : r.lastReviewedCandidateId;
        if (previous && previous !== r.candidateId) options.push(['previous', '上次审阅后 #' + previous]);
        const compare = value => {
          if (value === 'previous') return this.work(() => this.compareCandidate(previous));
          this.original = value === 'current' ? { id: r.currentRevisionId, kind: 'current', snapshot: r.current } : null;
        };
        return [
          m('.ExtWiki-reviewTools', [
            selection('比较起点', this.original?.kind || 'base', options, compare, this.busy),
            m('span', '→ 候选 #' + r.candidateId),
          ]),
          !base && !r.baseRevisionId ? candidateView(r)
            : !base ? m('p[role=status]', '此版本已不可访问，请选择其他比较起点。') : [
            window.ExtBibliography.changes(r.candidate, base),
            bylines().review(r.candidate, base, r),
            m(ReviewDiff, { base, candidate: r.candidate, comment: r.status === 'open' ? p => this.discuss(p) : null }),
          ],
        ];
      }
      detail() {
        const r = this.record;
        const stale = r.status === 'open' && !!r.entryId && r.currentRevisionId != null && r.baseRevisionId !== r.currentRevisionId;
        const header = [
          m('nav.ExtWiki-reviewTools', [
            link(this.listUrl(), '修订提案', 'fas fa-chevron-left'),
            !this.embedded && r.entryId && link(app.route('discussion', { id: r.entryId }), '原文', 'fas fa-book'),
            r.entryId && link(route('history', { entry: r.entryId, ...(r.status === 'merged' && { revision: r.candidateId }) }), '修订历史', 'fas fa-history'),
          ]),
          m('header.ExtWiki-reviewHeading', [
            m('h1', '#' + r.id + '  ' + (r.title || '署名确认')),
            m('span.ExtWiki-reviewStatus', r.nextAction || labels[r.status]),
          ]),
        ];
        if (r.canViewActivity === false) return [header, this.confirmation(r), !r.canConfirm && m('p[role=status]', '没有待你确认的段落。')];
        if (this.old) return [header,
          m('#ext-review-old.ExtWiki-reviewTools.ExtWiki-reviewCard', { tabindex: -1 }, [
            m('strong', '正在查看旧稿 #' + this.old.id + ' · 只读'),
            button('返回最新稿 #' + r.candidateId, () => {
              this.old = null;
              if (this.embedded) panel.replace({ candidate: null });
              else if (this.param('candidate')) panel.navigate(route('proposal', { ...this.filters(), id: r.id }), { replace: true });
            }, { disabled: this.busy, className: 'Button--primary' }),
          ]),
          this.old.error ? m('p[role=alert]', this.old.error) :
            this.old.snapshot ? candidateView(r, this.old)
              : m('p[role=status]', '读取旧稿中…'),
        ];
        return [header,
          m('p.ExtWiki-reviewStatus', [r.authorName || '成员', ' · ', time(r.updatedAt), ' · 候选 #' + r.candidateId]),
          r.summary && m('p', r.summary),
          this.assignment(r), this.confirmation(r),
          this.note && r.status === 'open' && this.tab !== 'discussion' && button('继续写未发意见', () => {
            this.switchTab('discussion');
            focusElement('ext-review-note');
          }, { className: 'Button--link' }),
          m('nav.ExtWiki-reviewTabs[aria-label="提案视图"]',
            [['diff','改动'], ['preview','阅读'], ['source','源码'], ['discussion','讨论'], ['history','修订记录']].map(([key, label]) =>
              button(label, () => this.switchTab(key), { 'aria-pressed': String(this.tab === key), disabled: this.busy }))),
          this.conflictPanel(r),
          this.tab === 'preview'
            ? candidateView(r)
            : this.tab === 'source' ? m('pre.ExtWiki-historyPreview', r.candidate.content)
            : this.tab === 'diff' ? this.diff(r, stale) : this.activityView(r),
          this.jointSelection(),
          r.status === 'open' && this.actions(r, stale),
        ];
      }

      async compare(id, mode = 'read', from = null) {
        if (id !== this.meta.headId) this.sameEdition = false;
        if (!this.historyDiff && this.embedded) this.listTop = panel.scrollTop();
        if (this.embedded) panel.replace({ published: null, revision: id, from: mode === 'pair' ? from : null,
          mode: ['source','parent'].includes(mode) ? mode : null });
        this.comparison?.abort();
        const request = this.comparison = new AbortController();
        const read = (revision, render = false) => api('/entries/' + this.entry + '/history/' + revision + (render ? '?view=read' : ''), { signal: request.signal });
        const old = this.historyDiff;
        const choice = this.historyDiff = { id, mode, from };
        try {
          const prior = old?.id === id && old.version;
          const render = mode === 'read';
          const version = prior && (!render || prior.reading) ? prior : (await read(id, render)).data;
          if (request.signal.aborted) return;
          if (!this.rows.some(row => row.id === id)) this.pinned = { ...version, title: version.snapshot.title };
          if (mode === 'parent') from = version.parentId;
          if (mode === 'restore') from = this.meta.headId;
          if (from) {
            try {
              const before = (await read(from)).data;
              choice.base = before.snapshot;
              choice.from = before.id;
            } catch (error) {
              if (![403, 404].includes(Number(error.status))) throw error;
              choice.unavailable = true;
            }
          }
          choice.version = version;
        } catch (error) {
          if (!request.signal.aborted) choice.error = Number(error.status) === 404 ? '此修订已不可访问。' : errorText(error);
        } finally {
          if (!request.signal.aborted) m.redraw();
        }
      }
      revert(id) {
        if (!window.confirm('为撤销本次修改创建一份新提案？')) return;
        return this.work(async () => {
          const { data } = await api('/entries/' + this.entry + '/revert', {
            method: 'POST', body: { revisionId: id, baseRevisionId: this.meta.headId },
          });
          changed();
          panel.navigate(route('proposal', { id: data.id, entryId: this.entry }));
        });
      }
      historyDetail() {
        const { id, version, base, mode, from, unavailable, error } = this.historyDiff;
        if (error) return m('p[role=alert]', [error, button('重试', () => this.compare(id, mode, from))]);
        if (!version) return m('p[role=status]', '正在读取修订…');
        const edit = this.meta.canEdit && this.meta.headId;
        const restore = mode === 'restore';
        return m('section.ExtWiki-historyDetail', {
          oncreate: ({ dom }) => {
            if (this.embedded) panel.top();
            else dom.parentElement.scrollIntoView({ block: 'nearest' });
          },
        }, [
          this.sameEdition && m('p[role=status]', '本版与最新正文一致。'),
          unavailable && m('p[role=status]', '比较起点已不可访问，仅显示所选版本。'),
          base && m('strong', (restore ? '恢复预览 · 当前 ' : '') + '#' + from + ' → #' + id),
          m('nav.ExtWiki-reviewTabs[aria-label=版本视图]', [
            button('阅读', () => this.compare(id), { 'aria-pressed': String(mode === 'read') }),
            version.parentId && button('改动', () => this.compare(id, 'parent'), { 'aria-pressed': String(!!base) }),
            button('源码', () => this.compare(id, 'source'), { 'aria-pressed': String(mode === 'source') }),
            !version.parentId && m('small', '首次发布'),
          ]),
          mode === 'read' ? m(Preview, { snapshot: version.snapshot, entryId: this.entry, reading: version.reading, commit: id })
            : base ? [
              window.ExtBibliography.changes(version.snapshot, base),
              bylines().review(version.snapshot, base),
              m('.ExtWiki-historyPreview', { tabindex: 0, 'aria-label': '版本差异' }, m(Diff, { base, candidate: version.snapshot })),
            ] : m('pre.ExtWiki-historyPreview', version.snapshot.content),
          m('.ExtWiki-reviewTools', [
            mode === 'pair' && positive(this.param('from')) === from && positive(this.param('revision')) === id
              && app.session.user && m(window.ExtWikiLibrary.MarkRead, { entryId: this.entry, revision: id }),
            link(route('history', { entry: this.entry, revision: id }), '永久链接', 'fas fa-link'),
            edit && version.parentId && button('提案撤销这次修改', () => this.revert(id), { disabled: this.busy }),
            edit && id !== this.meta.headId && (!restore ? button('恢复预览', () => this.compare(id, 'restore'))
              : base && button('以此版起草', () => this.work(() => openEditor({
                entryId: String(this.entry), baseRevisionId: this.meta.headId, fromRevision: id,
                documentType: this.meta.typeKey, documentVersion: this.meta.typeVersion,
                originalTagIds: base.tagIds,
              }, version.snapshot)), { disabled: this.busy, className: 'Button--primary' })),
          ]),
        ]);
      }
      historyList() {
        const selected = this.historyDiff;
        if (this.embedded && selected) {
          const index = this.rows.findIndex(row => row.id === selected.id);
          const row = this.rows[index] || this.pinned;
          const previous = selected.version?.parentId;
          const newer = index > 0 && this.rows[index - 1].id;
          return [
            m('nav.ExtReview-navigation[aria-label=浏览版本]', [
              button('版本列表', () => {
                this.comparison?.abort();
                this.historyDiff = null;
                panel.replace({ revision: null, from: null, mode: null });
                requestAnimationFrame(() => panel.restoreList(this.listTop, selected.id));
              }, { className: 'Button--link' }),
              m('strong', '#' + selected.id),
              this.meta.canEdit && button('建议修改', () => window.ExtWikiReviews.suggest(this.entry), { className: 'Button--primary' }),
              previous && button('上一版', () => this.compare(previous), { className: 'Button--link' }),
              newer && button('下一版', () => this.compare(newer), { className: 'Button--link' }),
            ]),
            row && m('.ExtWiki-reviewStatus', [row.authorName, row.authorName && ' · ', time(row.createdAt && row.createdAt.replace(' ', 'T') + 'Z'), row.summary && ' · ' + row.summary,
              row.proposalId && link(route('proposal', { id: row.proposalId, entryId: this.entry, status: 'merged' }), '提案 #' + row.proposalId)]),
            this.historyDetail(),
          ];
        }
        const rows = this.pinned && !this.rows.some(row => row.id === this.pinned.id) ? [this.pinned, ...this.rows] : this.rows;
        const ids = [...this.selected].sort((a, b) => a - b);
        return [
          rows.length > 1 && m('.ExtWiki-reviewTools', [
            button(ids.length === 2 ? '比较 #' + ids[0] + ' → #' + ids[1] : '选择两版比较',
              () => this.compare(ids[1], 'pair', ids[0]), { disabled: ids.length !== 2 || this.busy }),
            ids.length > 0 && button('清空选择', () => this.selected.clear(), { className: 'Button--link' }),
          ]),
          selected && !rows.some(row => row.id === selected.id) && this.historyDetail(),
          m('ul.ExtWiki-history', rows.map(row => m('li', { key: row.id, 'data-revision': row.id }, [
            m('.ExtWiki-historyRow', [
              rows.length > 1 && m('input[type=checkbox]', {
                'aria-label': '选择版本 #' + row.id, checked: this.selected.has(row.id), disabled: ids.length === 2 && !this.selected.has(row.id),
                onchange: e => e.target.checked ? this.selected.add(row.id) : this.selected.delete(row.id),
              }),
              window.ExtCommunity.revisionButton(row, {
                current: row.id === this.meta.headId, selected: selected?.id === row.id, title: row.summary || row.title || '无标题',
                disabled: this.busy, onclick: () => {
                  if (selected?.id !== row.id) return this.compare(row.id);
                  this.comparison?.abort();
                  this.historyDiff = null;
                  if (this.embedded) panel.replace({ revision: null, from: null, mode: null });
                },
              }),
            ]),
            selected?.id === row.id && row.proposalId && link(route('proposal', { id: row.proposalId, entryId: this.entry, status: 'merged' }), '查看提案 #' + row.proposalId),
            selected?.id === row.id && this.historyDetail(),
          ]))),
        ];
      }
      proposalList() {
        const summary = this.meta.summary || {};
        const filters = [['visible', '全部可见'], ['todo', '待我处理', summary.todo], ['mine', '我提交的']];
        if (summary.canReview) filters.push(['unassigned', '待认领', summary.unassigned]);
        const navigate = (box, status) => panel.navigate(route('proposals', this.filters(box, status)));
        return [
          m('nav.ExtWiki-reviewTabs.ExtWiki-inboxTabs[aria-label="提案范围"]', [
            ...filters.map(([box, label, count]) => button(label + (count ? ' ' + count : ''),
              () => { if (box !== this.box) navigate(box, this.status); }, { 'aria-pressed': String(box === this.box) })),
            !this.openOnly && selection('提案状态', this.status,
              [['open', '开放中'], ['merged', '已合并'], ['closed', '已关闭'], ['all', '全部状态']],
              status => navigate(this.box, status)),
          ]),
          this.jointSelection(),
          m('ul.ExtWiki-proposals', this.rows.map(row => m('li', { key: row.id },
            m('a[data-proposal-row]', {
              id: 'ext-proposal-' + row.id, href: route('proposal', { id: row.id, ...this.filters() }),
              onclick: event => this.openProposal(event, row),
            }, [
              m('strong', '#' + row.id + '  ' + (row.summary || row.title || '署名确认')),
              m('span.ExtWiki-reviewStatus', { 'data-status': row.status }, row.nextAction || labels[row.status]),
              m('small', [
                !row.entryId && (row.documentType === 'article' ? '新建共编文章 · ' : '新建 Wiki · '),
                !this.scope && row.summary && (row.entryTitle || row.title) && (row.entryTitle || row.title) + ' · ',
                row.authorName && row.authorName + ' · ', time(row.updatedAt),
              ]),
            ])))),
        ];
      }
      listing() {
        const entry = this.entry || this.scope;
        return [
          !(this.embedded && this.historyDiff) && m('header.ExtWiki-reviewHeading', [
            m('h1', [(this.meta.entryTitle || (entry ? '#' + entry : '')) + (entry ? ' / ' : ''), this.entry ? '修订历史' : '修订提案']),
            m('.ExtWiki-reviewTools', [
              !this.embedded && entry && link(app.route('discussion', { id: entry }), '原文', 'fas fa-book'),
              this.entry && app.session.user && link(route('proposals', { entryId: entry }), '本篇提案', 'fas fa-code-branch'),
              this.scope && link(route('history', { entry }), '修订历史', 'fas fa-history'),
              entry && this.meta.canEdit && button('建议修改', () => this.work(() => window.ExtWikiReviews.suggest(entry)),
                { disabled: this.busy, className: 'Button--primary' }),
            ]),
          ]),
          this.entry ? this.historyList() : this.proposalList(),
          !this.rows.length && !this.loading && !this.error && m('div.ExtWiki-reviewEmpty', [
            m('span', this.entry ? '暂无可查看的修订。' : this.box === 'todo' ? '目前没有需要你处理的提案。'
              : this.box === 'unassigned' ? '目前没有待认领的提案。'
              : this.status === 'open' ? '目前没有开放的提案。' : '没有符合条件的提案。'),
            !this.entry && !this.openOnly && this.status !== 'all'
              && link(route('proposals', this.filters(this.box, 'all')), '查看全部状态'),
            this.box === 'todo' && link(route('proposals', this.filters('mine')), '查看我提交的'),
          ]),
          !(this.embedded && this.historyDiff) && this.cursor && !this.loading && !this.error && button('加载更多', () => this.load(this.cursor)),
        ];
      }
      view() {
        return m('.container.ExtPage.ExtWiki-reviews', [
          this.id ? this.record && this.detail() : this.listing(),
          this.loading && m('p[role=status]', '正在载入…'),
          this.error && m('p[role=alert]', [this.error, button('重试', () => this.load(this.retry))]),
        ]);
      }
    }

    panel = window.ExtReviewPanel(ReviewPanel);
    class ReviewsPage extends Page {
      view() { return m(ReviewPanel); }
    }
    for (const [name, path] of Object.entries({ proposals: '/wiki/proposals', proposal: '/wiki/proposals/:id', history: '/wiki/history/:entry' })) {
      app.routes['ext.wiki.' + name] = { path, component: ReviewsPage };
    }
    const refreshEvent = 'ext:wiki-proposals-changed';
    const Summary = {
      oninit(vnode) {
        this.context = window.ExtWikiLibrary.openContext(vnode.attrs.entryId);
        this.load = async event => {
          this.controller?.abort();
          const controller = this.controller = new AbortController();
          this.counts = null;
          const id = vnode.attrs.entryId;
          try {
            const counts = event
              ? (await api('/proposals/summary?entryId=' + id, { signal: controller.signal })).data
              : (await this.context.data).summary;
            if (!controller.signal.aborted && this.context.user === app.session.user) this.counts = counts;
          } catch {
            // A failed count must not block navigation or look like an empty inbox.
          } finally { if (!controller.signal.aborted) m.redraw(); }
        };
        document.addEventListener(refreshEvent, this.load);
        this.load();
      },
      onremove() {
        this.controller.abort();
        this.context.close();
        document.removeEventListener(refreshEvent, this.load);
      },
      view({ attrs: { entryId } }) {
        const count = this.counts;
        const todo = count?.todo;
        return panel.entry(route('proposals', { entryId }), [
          m('span.ExtWiki-wideLabel', '修订'), '提案', !!count?.open && m('span.ExtWiki-count', count.open),
          !!todo && m('span.ExtWiki-todo', '待处理'),
        ]);
      },
    };
    registry.onLoad('core', 'forum/components/DiscussionPage', module => {
      extend((module.default ?? module).prototype, 'onremove', () => panel.cleanup());
    });
    registry.onLoad('core', 'forum/components/DiscussionHero', module => {
      extend((module.default ?? module).prototype, 'bodyItems', function (items) {
        const d = this.attrs.discussion;
        if (!['wiki', 'article'].includes(d?.attribute('extDocumentType')) || d.isHidden?.()) return;
        const entryId = d.id();
        items.add('ext-revisions', m('nav.ExtWiki-entryTabs[aria-label="文稿协作"]', [
          m('span[aria-current=page].ExtWiki-wideLabel', '正文'),
          app.session.user && m('span', m(Summary, { key: entryId + ':' + app.session.user.id(), entryId })),
          panel.entry(route('history', { entry: entryId }), '历史'),
          app.session.user && m('span', m(window.ExtWikiLibrary.Follow, { key: entryId + ':' + app.session.user.id(), entryId })),
          app.session.user && d.canReply() && button([m('i.fas.fa-pen[aria-hidden=true]'), ' 建议修改'], async event => {
            const target = event.currentTarget;
            target.disabled = true;
            try {
              const intent = window.ExtDrafts?.beginSwitch();
              const { data } = await api('/entries/' + entryId + '/edit');
              if (target.isConnected) await openEditor({ entryId, baseRevisionId: data.baseRevisionId }, data, '', '', false, intent);
            } catch (error) { alert('error', errorText(error)); }
            finally { target.disabled = false; }
          }, { className: 'Button--primary' }),
        ]), 5);
      });
    });
  });
})();
module.exports = {};
