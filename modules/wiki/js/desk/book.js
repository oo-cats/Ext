export default function createBookEditor(Design, Proof, Plan, Replies) {
  const editions = () => window.ExtWikiEditions;
  const { reg } = flarum;
  const action = (label, onclick, disabled = false, style = '') =>
    m('button.Button[type=button]', { onclick, disabled, className: style }, label);
  const tool = (label, icon, onclick, disabled = false) =>
    m('button.Button.Button--icon.Button--link[type=button]', { onclick, disabled, title: label, 'aria-label': label },
      m('i.fas.fa-' + icon, { 'aria-hidden': true }));
  const option = (value, text) => m('option', { value }, text);
  const note = (type, message) => app.alerts.show({ type }, message);
  const uid = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), n => n.toString(16).padStart(2, '0')).join('');
  const group = (title, parentId = null) => ({ id: uid(), title, parentId, numbered: true, entries: [] });
  const entry = id => ({ id: String(id), numbered: true, title: '' });
  // Only this running SPA can offer recovery. Reloads and account changes never share editor data.
  const interrupted = new WeakMap();
  const desk = () => window.ExtEditorial;
  const failure = e => desk().failure(e);
  const sameIds = (a, b) => a.size === b.size && [...a].every(id => b.has(id));
  const types = [['post', '普通帖'], ['wiki', 'Wiki'], ['article', '共编文章'], ['music.playlist', '歌单']];
  const rule = ids => ({ tagIds: ids.map(String), collect: 'suggest', types: [], window: 'all', children: false, order: 'created', exclude: [] });
  const tabs = [['content', '内容'], ['design', '样式'], ['settings', '设置'], ['history', '历史']];

  return class BookEditor {
    oninit({ attrs }) {
      this.id = attrs.id;
      this.publication = attrs.publication;
      this.origin = desk().route(this.publication, this.id);
      this.path = '/manuscripts/' + this.id;
      this.owner = app.session.user;
      this.selectionId = m.route.param('chapter');
      this.collapsed = new Set();
      const tag = m.route.param('tagId');
      this.tags = /^[1-9]\d*$/.test(tag) ? [tag] : [];
      this.titles = {};
      this.undos = [];
      this.term = '';
      this.sequence = 0;
      this.tab = 'content';
      this.warn = e => { if (this.dirty || this.planEditor?.dirty) { e.preventDefault(); e.returnValue = ''; } };
      this.remote = e => {
        if (e.detail !== this.id) return;
        this.stale = true;
        m.redraw();
      };
      this.visible = () => {
        clearTimeout(this.timer);
        if (!document.hidden && this.polling) this.reload(true);
      };
      window.addEventListener('beforeunload', this.warn);
      document.addEventListener('visibilitychange', this.visible);
      document.addEventListener('ext:manuscript-changed', this.remote);
      this.open();
    }
    dismissPresetNotice() {
      if (this.presetNotice) app.alerts.dismiss(this.presetNotice);
      this.presetNotice = null;
    }
    onupdate() {
      // The previous pane may be shorter and can clamp scrollTo before Mithril has patched the DOM.
      const action = this.afterRender;
      this.afterRender = null;
      action?.();
    }
    onremove() {
      this.dismissPresetNotice();
      this.gone = true;
      if (this.owner && (this.writable && this.dirty || this.planEditor?.dirty)) {
        interrupted.set(this.owner, {
          origin: this.origin, revision: this.revision, access: JSON.stringify(this.access), version: this.data.version,
          book: this.book, meta: this.meta, titles: this.titles, selected: this.selected, refresh: this.refresh, note: this.note,
          removals: this.removals, schedule: this.planEditor?.dirty ? this.planEditor.schedule : null,
        });
      }
      clearTimeout(this.timer);
      clearTimeout(this.debounce);
      window.removeEventListener('beforeunload', this.warn);
      document.removeEventListener('visibilitychange', this.visible);
      document.removeEventListener('ext:manuscript-changed', this.remote);
    }
    get chapters() { return this.book.chapters; }
    get selected() { return this.selectionId; }
    set selected(id) {
      if (id === this.selectionId) return;
      this.selectionId = id;
      this.candidates();
    }
    can(group) { return group && (this.access.edit || this.access.chapters.includes(group.id)); }
    get active() { return this.chapters.find(c => c.id === this.selected); }
    get writable() { return this.access && (this.access.edit || this.access.chapters.length > 0); }
    get locked() {
      return this.data.auto || ['rendering', 'scheduled'].includes(this.data.state) || this.data.state === 'published' && !this.correcting;
    }
    optionsSnapshot() {
      const { chapters, ...options } = this.book;
      return JSON.stringify(options);
    }
    get dirty() {
      if (!this.book) return false;
      // Layout controls and polling redraw frequently. Only compare articles after editing the outline.
      this.chaptersDirty ??= this.savedChapters !== JSON.stringify(this.chapters);
      return this.chaptersDirty || !sameIds(this.refresh, this.savedRefresh) || this.savedMeta !== JSON.stringify(this.meta) ||
        this.note !== this.savedNote || this.savedOptions !== this.optionsSnapshot();
    }
    editField(item, field, value) {
      item[field] = value;
      if (item !== this.book) this.chaptersDirty = this.invalidTitles = undefined;
    }
    get polling() { return this.data?.state === 'rendering' && this.checks < 60; }
    async open() {
      this.problem = null;
      try {
        const [data, publication] = await Promise.all([editions().request(this.path), editions().request('/catalogues/' + this.publication)]);
        if (this.gone) return;
        if (String(data.catalogueId) !== this.publication) {
          this.problem = '稿本不属于当前刊物。';
          return;
        }
        this.catalogue = publication;
        this.accept(data);
        const draft = this.owner && interrupted.get(this.owner);
        if (draft && draft.origin === this.origin && draft.revision === this.revision &&
            draft.version === data.version && draft.access === JSON.stringify(this.access)) this.recoverable = draft;
        if (this.writable) {
          this.search('');
          window.ExtDocumentTypes?.creationTags('article').then(tags => {
            if (!this.gone) { this.articleTags = tags; m.redraw(); }
          }).catch(() => {});
        }
      } catch (e) { this.problem = failure(e); }
      finally { if (!this.gone) m.redraw(); }
    }
    accept(data, polling = false) {
      this.dismissPresetNotice();
      if (this.access && JSON.stringify(this.access) !== JSON.stringify(data.access)) {
        desk().presets.reset();
        this.planEditor = null;
      }
      this.data = data;
      this.access = data.access;
      this.revision = data.revisionId;
      this.book = data.selection;
      this.meta = { label: data.label || '', issueDate: data.issueDate || '',
        windowStart: data.windowStart?.slice(0,10) || '', windowEnd: data.windowEnd?.slice(0,10) || '' };
      this.savedMeta = JSON.stringify(this.meta);
      const row = this.catalogue.manuscripts?.find(item => String(item.id) === this.id);
      if (row) Object.assign(row, { state: data.state, version: data.version, label: data.label,
        title: data.title, revisionId: data.revisionId, issueDate: data.issueDate, editionId: data.editionId });
      this.titles = { ...data.titles };
      this.savedOptions = this.optionsSnapshot();
      this.savedChapters = JSON.stringify(this.chapters);
      this.chaptersDirty = false;
      this.invalidTitles = false;
      this.savedRules = new Map(this.chapters.map(c => [c.id, JSON.stringify(c.rule)]));
      this.removals = new Map();
      this.removal = null;
      this.note = this.savedNote = data.note || '';
      this.refresh = new Set(data.refreshPostIds);
      this.savedRefresh = new Set(this.refresh);
      this.undos.length = 0;
      this.summary = this.correcting = this.conflict = this.stale = false;
      if (!this.active) this.selectionId = (this.chapters.find(c => this.can(c)) || this.chapters[0])?.id;
      this.checks = polling ? this.checks + 1 : 0;
      clearTimeout(this.timer);
      if (this.polling && !document.hidden) this.timer = setTimeout(() => this.reload(true), 5000);
      this.candidates();
    }
    async reload(polling = false) {
      if (this.busy || this.gone || this.dirty && (polling || !confirm('重新载入将放弃当前未保存的修改，继续吗？'))) return;
      this.busy = true;
      try {
        const data = await editions().request(this.path);
        if (!this.gone) this.accept(data, polling);
      } catch (e) {
        if (!this.gone) note('error', failure(e));
      } finally { this.busy = false; if (!this.gone) m.redraw(); }
    }
    async candidates(before) {
      const chapter = this.selected;
      const token = this.candidateToken = {};
      this.candidateError = null;
      if (!before) {
        this.pending = [];
        this.pendingNext = null;
        this.pendingTotal = 0;
      }
      if (!this.savedRules?.has(chapter) || !this.can(this.active) || this.locked) {
        this.collecting = false;
        return;
      }
      this.collecting = true;
      try {
        const query = new URLSearchParams({ chapter });
        if (before) query.set('before', before);
        const data = await editions().request(this.path + '/candidates?' + query);
        if (this.gone || this.candidateToken !== token) return;
        this.pending.push(...data.items);
        if (!before) this.pendingTotal = data.total;
        this.pendingNext = data.next;
      } catch (e) { if (this.candidateToken === token) this.candidateError = failure(e); }
      finally { if (this.candidateToken === token) this.collecting = false; if (!this.gone) m.redraw(); }
    }
    async dismiss(row) {
      const token = this.candidateToken;
      this.collecting = true;
      try {
        await editions().request(this.path + '/selections', { chapter: row.chapter, entries: [row.id], version: this.data.version,
          revisionId: this.revision, action: 'dismiss', requestId: uid() });
        if (this.gone || this.candidateToken !== token) return;
        this.pending = this.pending.filter(item => item.id !== row.id);
        this.pendingTotal--;
        note('success', '已从共享待选中移除。');
      } catch (e) { note('error', failure(e)); }
      finally { if (this.candidateToken === token) this.collecting = false; if (!this.gone) m.redraw(); }
    }
    recover(apply) {
      const draft = this.recoverable;
      interrupted.delete(this.owner);
      this.recoverable = null;
      if (!apply) return;
      this.change(() => {
        this.book = draft.book;
        this.selected = draft.selected;
        this.refresh = draft.refresh;
        this.note = draft.note;
        this.meta = draft.meta;
        this.removals = draft.removals;
        this.chaptersDirty = undefined;
        this.correcting = this.writable && this.data.state === 'published' && this.dirty;
        Object.assign(this.titles, draft.titles);
      }, [...new Set([...Object.keys(this.book), ...Object.keys(draft.book)])]);
      if (draft.schedule) {
        Plan.restore(this, draft.schedule);
        this.tab = 'settings';
      }
    }
    change(fn, keys = ['chapters']) {
      const snapshot = () => JSON.stringify(Object.fromEntries(keys.map(key => [key, this.book[key]])));
      const prior = snapshot();
      const refresh = keys.includes('chapters') ? new Set(this.refresh) : null;
      const removals = refresh && new Map(this.removals);
      const selected = this.selected;
      fn();
      if (prior === snapshot() && (!refresh || sameIds(refresh, this.refresh))) return;
      if (refresh) this.chaptersDirty = this.invalidTitles = undefined;
      if (this.undos.length === 30) this.undos.shift();
      this.undos.push({ keys, prior, refresh, removals, selected });
      this.summary = null;
    }
    undo() {
      this.dismissPresetNotice();
      const { keys, prior, refresh, removals, selected } = this.undos.pop();
      const before = JSON.parse(prior);
      for (const key of keys) {
        if (Object.hasOwn(before, key)) this.book[key] = before[key];
        else delete this.book[key];
      }
      if (refresh) {
        this.refresh = refresh;
        this.removals = removals;
        this.selected = selected;
        this.chaptersDirty = this.invalidTitles = undefined;
      }
      if (!this.active) this.selected = this.chapters.find(c => this.can(c))?.id;
      this.more = null;
    }
    async search(term, before) {
      this.term = term;
      const seq = ++this.sequence;
      clearTimeout(this.debounce);
      this.searching = true;
      this.next = this.results = this.linkedReply = null;
      this.issue = null;
      this.debounce = setTimeout(async () => {
        try {
          const target = Replies.parseLink(term.trim());
          const params = new URLSearchParams({ q: target ? '#' + target[1] : term.trim() });
          if (this.tags.length) params.set('tagIds', this.tags.join(','));
          if (this.children) params.set('children', '1');
          if (before) params.set('before', before);
          const res = await editions().request(this.path + '/sources?' + params);
          if (target && Number(target[2]) > 1 && res.items.length && seq === this.sequence) {
            const row = res.items[0];
            const data = await desk().replies(this.id, this.selected || 'main', row.id, { number: target[2] });
            if (seq !== this.sequence || this.gone) return;
            if (!data.items.length) {
              this.issue = '找不到这个楼层，或你没有阅读权限。';
              return;
            }
            this.linkedReply = data.items[0];
          }
          if (seq === this.sequence && !this.gone) {
            this.results = res.items;
            this.next = res.next;
          }
        } catch (e) { if (seq === this.sequence) this.issue = failure(e); }
        finally { if (seq === this.sequence) this.searching = false; if (!this.gone) m.redraw(); }
      }, term ? 220 : 0);
    }
    async related(scope) {
      this.openPicker();
      clearTimeout(this.debounce);
      const seq = ++this.sequence;
      this.next = null;
      this.searching = true;
      this.issue = null;
      try {
        const response = await editions().request(this.path + '/sources/related', scope);
        if (seq !== this.sequence || this.gone) return;
        this.linkedReply = null;
        this.results = response.chapters.flatMap(c => c.items);
        this.pickerTab = 'sources';
      } catch (error) { if (seq === this.sequence) this.issue = failure(error); }
      finally { if (seq === this.sequence) this.searching = false; if (!this.gone) m.redraw(); }
    }
    async fromTags(childrenOnly, ids = this.tags) {
      try {
        await app.tagList.load(['parent']);
        if (this.gone) return;
        const children = app.store.all('tags').filter(t => childrenOnly ? t.parent()?.id?.() === ids[0] : ids.includes(t.id()))
          .sort((a,b) => a.position() - b.position() || Number(a.id()) - Number(b.id()));
        if (!children.length) return note('info', '此标签没有可用的子标签。');
        const titles = new Set(this.chapters.map(c => c.title));
        const rows = children.filter(t => !titles.has(t.name())).map(t => ({
          ...group(t.name()), displayTags: [t.id()],
          rule: rule([t.id()]),
        }));
        if (!rows.length) return note('info', '目录已包含这些栏目。');
        if (rows.length + this.chapters.length > 150) return note('error', '栏目过多，请分卷编排。');
        this.change(() => { this.chapters.push(...rows); this.selected = rows[0].id; });
        this.showDirectory();
        note('success', '已添加 ' + rows.length + ' 个栏目，可继续选稿或撤销。');
      } catch { note('error', '无法读取子标签。'); }
    }
    async tagsPicker(access = false, chapter = null, build = false, rules = false) {
      try {
        await app.tagList.load(['parent']);
        const ids = rules ? chapter.rule?.tagIds || [] : build ? [] : chapter ? chapter.displayTags || [] : access ? this.book.accessTags || [] : this.tags;
        const selectedTags = ids.map(id => app.store.getById('tags', id)).filter(Boolean);
        if (access && selectedTags.length !== ids.length) {
          note('error', '有阅读限制标签不可见，已保留原设置。');
          return;
        }
        app.modal.show(() => reg.asyncModuleImport('ext:flarum/tags/common/components/TagSelectionModal'), {
          title: rules ? '选择收稿标签' : build ? '按标签建立栏目' : chapter ? '刊物首页的展示标签' : access ? '读者需要同时可见这些标签' : '按标签选稿', allowResetting: true, limits: { min: { total: 0 }, max: { total: 50 } },
          selectedTags,
          onsubmit: tags => {
            if (rules) return this.change(() => {
              chapter.rule = { ...(chapter.rule || rule([])), tagIds: tags.map(t => String(t.id())) };
            });
            if (build) return tags.length && this.fromTags(false, tags.map(t => String(t.id())));
            if (chapter) {
              this.change(() => chapter.displayTags = tags.map(t => String(t.id())));
              return;
            }
            if (access) {
              this.change(() => this.book.accessTags = tags.map(t => String(t.id())), ['accessTags']);
              return;
            }
            this.tags = tags.map(t => String(t.id()));
            this.term = '';
            this.search('');
          },
        });
      } catch { note('error', '无法选择标签。'); }
    }
    async write(tag) {
      if (!this.active || !this.can(this.active)) return;
      try {
        if (tag) await app.tagList.load(['parent']);
        const root = tag && app.store.getById('tags', tag.id);
        if (tag && !root) return note('warning', '标签已不可用，请刷新目录。');
        const component = await app.composer.load(() => reg.asyncModuleImport('flarum/forum/components/DiscussionComposer'), {
          extEditorial: { publication: this.publication, manuscript: this.id, title: this.active.title, chapter: this.active.id },
        });
        if (!component) return;
        if (root) app.composer.fields.tags = [root];
        await app.composer.show();
      } catch { note('error', '无法打开编辑器。'); }
    }
    add(items, reply) {
      if (this.locked || this.busy || (this.active && !this.can(this.active))) return;
      const selected = new Set(this.chapters.flatMap(c => c.entries.map(e => String(e.id))));
      const fresh = [...new Map(items.filter(i => !selected.has(String(i.id))).map(i => [String(i.id), i])).values()];
      if (!fresh.length || (!this.active && !this.access.edit)) return;
      if (selected.size + fresh.length > 150) return note('warning', '每本文档最多收录 150 篇。');
      this.change(() => {
        if (!this.active) {
          const c = group('正文');
          this.chapters.push(c);
          this.selected = c.id;
        }
        const target = this.active;
        this.collapsed.delete(target.id);
        if (target.rule) {
          const ids = new Set(fresh.map(item => String(item.id)));
          target.rule.exclude = (target.rule.exclude || []).filter(id => !ids.has(String(id)));
        }
        for (const item of fresh) {
          this.titles[item.id] = item.title;
          target.entries.push(entry(item.id));
          if (reply) this.appendReply(target, item.id, reply);
        }
      });
    }
    appendReply(chapter, discussion, reply) {
      const ids = chapter.replies?.[discussion] || [];
      if (!ids.includes(reply.id)) Replies.write(chapter, discussion, [...ids, reply.id]);
    }
    clearReplies(c, id) {
      for (const post of c.replies?.[id] || []) this.refresh.delete(post);
      Replies.write(c, id, []);
    }
    removeEntry(c, id) {
      this.refresh.delete(this.data.firstPostIds?.[id]);
      this.clearReplies(c, id);
    }
    chooseReplies(chapter, item, trigger, selected = false) {
      this.replyPicker = {
        chapter, discussion: String(item.id), title: item.title || this.titles[item.id] || '#' + item.id,
        editor: this, trigger, selected, close: () => this.replyPicker = null,
      };
    }
    latest(id) {
      const post = this.data.firstPostIds?.[id];
      if (!post || !this.data.lockedAt || !this.access.edit) return;
      return m('label.ExtBook-check', [m('input[type=checkbox]', {
        checked: this.refresh.has(post), onchange: e => e.target.checked ? this.refresh.add(post) : this.refresh.delete(post),
      }), '采用最新首帖']);
    }
    replyCount(c, item, enabled) {
      const count = c.replies?.[item.id]?.length;
      if (!count) return;
      return enabled ? action(count + ' 条回复', e => this.chooseReplies(c, item, e.currentTarget, true), false, 'Button--link ExtReply-count')
        : m('small.ExtReply-count', count + ' 条回复');
    }
    newGroup(parent) {
      const item = group('新栏目', parent?.id);
      this.change(() => {
        const position = parent ? this.subtreeEnd(parent) : this.chapters.length;
        this.chapters.splice(position, 0, item);
        this.selected = item.id;
      });
      this.afterRender = () => {
        const field = document.getElementById('book-title-' + item.id);
        field?.focus();
        field?.select();
      };
    }
    subtreeEnd(item) {
      const ids = new Set([item.id]);
      let n = this.chapters.indexOf(item) + 1;
      while (n < this.chapters.length && ids.has(this.chapters[n].parentId)) ids.add(this.chapters[n++].id);
      return n;
    }
    reorder(c, delta) {
      const siblings = this.chapters.filter(x => x.parentId === c.parentId);
      const target = siblings[siblings.indexOf(c) + delta];
      if (!target) return;
      this.change(() => {
        const i = this.chapters.indexOf(c);
        const branch = this.chapters.splice(i, this.subtreeEnd(c) - i);
        const dest = delta < 0 ? this.chapters.indexOf(target) : this.subtreeEnd(target);
        this.chapters.splice(dest, 0, ...branch);
      });
    }
    move(from, index, to, dest) {
      if (!this.can(from) || !this.can(to) || !from?.entries[index] || !to) return;
      this.change(() => {
        if (from !== to && !Replies.move(from, to, from.entries[index].id)) return;
        const [item] = from.entries.splice(index, 1);
        to.entries.splice(dest, 0, item);
        this.selected = to.id;
      });
    }
    async reviewRemoval(c, automatic) {
      if (this.busy || !this.access.edit) return;
      this.busy = true;
      try {
        const impact = this.savedRules.has(c.id)
          ? await editions().request(this.path + '/chapter-impact?chapter=' + encodeURIComponent(c.id))
          : { chapter: c.id, assignments: 0, candidates: 0 };
        if (this.gone || !this.chapters.includes(c)) return;
        const replies = Object.values(c.replies || {}).reduce((sum, ids) => sum + ids.length, 0);
        this.removal = { impact, title: c.title, automatic, replies, rule: !!c.rule };
        if (!impact.assignments && !impact.candidates && !c.rule && !replies) this.removeChapter();
      } catch (e) { if (!this.gone) note('error', failure(e)); }
      finally { this.busy = false; if (!this.gone) m.redraw(); }
    }
    removeChapter() {
      const { impact, title, choice } = this.removal;
      const { chapter, stamp } = impact;
      const target = choice === '!remove' ? null : choice;
      const attached = impact.assignments || impact.candidates;
      if (attached && !choice) return;
      this.change(() => {
        if (attached) this.removals.set(chapter, { chapter, stamp, target, title });
        const removed = this.chapters.find(c => c.id === chapter);
        for (const id of Object.keys(removed?.replies || {})) this.clearReplies(removed, id);
        this.book.chapters = this.chapters.filter(c => c.id !== chapter);
        if (this.selected === chapter) this.selected = target ?? this.chapters[0]?.id;
      });
      this.settings = this.removal = null;
    }
    removalDialog() {
      const row = this.removal;
      if (!row) return;
      const { assignments, candidates, submitted, chapter } = row.impact;
      const attached = assignments + candidates > 0;
      const deleting = row.choice === '!remove';
      return m('dialog.ExtRead-dialog[aria-labelledby=ExtBook-remove]', {
        oncreate: ({ dom }) => dom.showModal(), oncancel: () => this.removal = null,
      }, m('.ExtDesk-stack.ExtBook-removal', [
        m('h2#ExtBook-remove', '移除「' + row.title + '」'),
        row.warning && m('strong.ExtBook-warning[role=alert]', row.warning),
        row.rule && m('span', '将移除本栏选稿规则' + (row.automatic ? '及自动收录的 ' + row.automatic + ' 篇文章' : '') + '。'),
        row.replies > 0 && m('span', '将同时移除 ' + row.replies + ' 条精选回复。'),
        attached && [
          m('span', '约稿 ' + assignments + ' 份（已交 ' + submitted + ' 份） · 共享待选 ' + candidates + ' 篇'),
          m('label', ['约稿与共享待选', m('select.FormControl', {
            value: row.choice || '', onchange: e => row.choice = e.target.value,
          }, [
            option('', '选择处理方式…'),
            ...this.chapters.filter(c => c.id !== chapter).map(c => option(c.id, '转移到「' + c.title + '」')),
            option('!remove', '同时撤销约稿并移除待选'),
          ])]),
        ],
        m('small', '下次保存稿本时生效。原帖和作者草稿不受影响。'),
        m('.ExtBook-actions', [
          action('取消', () => this.removal = null),
          action(deleting ? '一并移除' : attached ? '转移并移除栏目' : '移除栏目',
            () => this.removeChapter(), attached && !row.choice, deleting ? 'Button--danger' : 'Button--primary'),
        ]),
      ]));
    }
    pendingSources() {
      if (this.chaptersDirty === false) return { refresh: this.refresh };
      const { owners } = this.placements();
      // Only prune visible entries that left the outline. The server may hold other refresh requests.
      const dropped = new Set();
      for (const rows of Object.values(this.data.automaticEntries || {})) {
        for (const { id } of rows) if (!owners.has(String(id))) dropped.add(this.data.firstPostIds?.[id]);
      }
      let saved;
      for (const chapter of this.chapters) {
        for (const [id, ids] of Object.entries(chapter.replies || {})) {
          if (owners.get(id) === chapter) continue;
          saved ??= new Map(JSON.parse(this.savedChapters).map(c => [c.id, c.replies]));
          if (!Replies.retained(saved.get(chapter.id)?.[id], ids)) {
            const title = this.titles[id] || '#' + id;
            return { error: '「' + title + '」已不在「' + chapter.title + '」中。请先恢复篇目或撤销新增、重排的回复。修改已保留。' };
          }
          for (const post of ids) dropped.add(post);
        }
      }
      // A second chapter can hold a dormant selection for the same discussion.
      for (const [id, chapter] of owners) {
        for (const post of chapter.replies?.[id] || []) dropped.delete(post);
      }
      return { refresh: new Set([...this.refresh].filter(post => !dropped.has(post))) };
    }
    async save(preview = false) {
      if (this.busy) return;
      const dirty = this.dirty;
      const { refresh, error } = this.pendingSources();
      if (error) return note('warning', error);
      if (dirty && this.data.proofId && this.data.state === 'ready' &&
        !confirm('保存后旧校样将失效，需重新制作。继续保存吗？')) return;
      let saved = false;
      this.busy = true;
      try {
        if (dirty) {
          const body = { version: this.data.version, revisionId: this.revision, selection: this.book };
          if (this.access.edit) {
            body.note = this.note;
            if (!sameIds(refresh, this.savedRefresh)) body.refreshPostIds = [...refresh];
            if (this.removals.size) {
              const kept = new Set(this.chapters.map(c => c.id));
              body.removals = [...this.removals.values()].filter(r => !kept.has(r.chapter))
                .map(({ chapter, stamp, target }) => ({ chapter, stamp, target }));
            }
            const original = JSON.parse(this.savedMeta);
            for (const key of ['label','issueDate']) if (this.meta[key] !== original[key]) body[key] = this.meta[key];
            if (!this.data.planned && (this.meta.windowStart !== original.windowStart || this.meta.windowEnd !== original.windowEnd)) {
              body.windowStart = this.meta.windowStart;
              body.windowEnd = this.meta.windowEnd;
            }
          }
          body.requestId = desk().retryKey(this, body);
          const result = await editions().request(this.path + '/revisions', body);
          if (this.gone) return;
          if (this.recoverable) this.recover(false);
          this.accept(result);
          saved = true;
          if (!preview) note('success', '已保存稿本。');
        }
        if (!preview) return;
        const data = await editions().request(this.path + '/preview', { revisionId: this.revision });
        if (this.gone) return;
        const first = data.outline.find(c => c.items.length)?.items[0];
        if (!first) return note('warning', '先收录一篇文章再试读。');
        this.samples = new Map([[String(first.id), data.sample], ...Object.entries(data.samples || {})]);
        this.proofItem = first;
        this.summary = { ...data, publishing: preview === 'release' };
        this.afterRender = () => document.querySelector('.ExtBook-proof h2')?.focus();
      } catch (e) {
        const error = e?.response?.errors?.[0];
        if (['chapter_impact_changed', 'chapter_assignment_duplicate'].includes(error?.code)) {
          const impact = error.meta;
          const title = this.removals.get(impact.chapter)?.title ||
            JSON.parse(this.savedChapters).find(c => c.id === impact.chapter)?.title;
          this.removal = { impact, title, warning: error.code === 'chapter_assignment_duplicate'
            ? '目标栏目已有同一作者的同名约稿，请另选栏目。'
            : '约稿、待选或转移目标已变化。请重新确认后保存。' };
          return;
        }
        this.conflict = Number(e.status) === 409;
        if (!this.gone) note('error', (saved ? '稿本已保存，试读失败。' : '') + failure(e));
      } finally { this.busy = false; if (!this.gone) m.redraw(); }
    }
    async sample(item, replies = false) {
      if (this.busy) return;
      this.busy = true;
      try {
        const key = String(item.id);
        if (!this.samples.has(key)) {
          const result = await editions().request(this.path + '/preview', {
            entry: item.id, revisionId: this.revision, signature: this.summary.signature,
          });
          this.samples.set(key, result.sample);
        }
        this.proofItem = item;
        this.afterRender = () => {
          const sample = document.querySelector('.ExtBook-sample');
          const target = replies && sample?.querySelector('[id^="doc-' + key + '-reply-"]');
          if (target) target.scrollIntoView({ block: 'center' });
          else sample?.querySelector('h3')?.focus();
        };
      } catch (e) {
        if (Number(e.status) === 409) this.summary = null;
        if (!this.gone) note('error', failure(e));
      } finally { this.busy = false; if (!this.gone) m.redraw(); }
    }
    async transfer(entry, target) {
      if (this.dirty || this.gone || this.busy) return;
      this.busy = true;
      try {
        const data = await editions().request(this.path + '/move', { entry: entry.id, version: this.data.version,
          target: target.id, targetVersion: target.version });
        if (!this.gone) {
          this.accept(data);
          this.catalogue = await editions().request('/catalogues/' + this.publication);
          note('success', '稿件已移至「' + desk().caption(target) + '」。');
        }
      } catch (e) { if (!this.gone) note('error', failure(e)); }
      finally { this.busy = false; if (!this.gone) m.redraw(); }
    }
    waiting(owners) {
      const selected = this.active;
      if (!selected) return;
      const rows = new Map();
      for (const item of this.data.suggestions ?? []) {
        if (item.chapter === selected.id && !owners.has(String(item.id))) rows.set(item.id, item);
      }
      for (const item of this.pending ?? []) {
        if (item.chapter === selected.id && !owners.has(String(item.id))) rows.set(item.id, { ...item, pending: true });
      }
      const values = [...rows.values()];
      return m('.ExtBook-result', [
        this.collecting && m('p[role=status]', '读取待选…'),
        this.candidateError && m('p[role=alert]', [this.candidateError, action('重试', () => this.candidates(this.pendingNext))]),
        !rows.size && !this.pendingNext && !this.collecting && !this.candidateError && m('p', '这个栏目还没有待选稿件。'),
        this.pendingNext && m('small', '本栏共享待选 ' + this.pendingTotal + ' 篇，已加载 ' + this.pending.length + ' 篇。'),
        values.length > 1 && action('收录已显示的 ' + values.length + ' 篇', () => this.add(values), false, 'Button--link'),
        m('div', values.map(item => m('.ExtBook-resultItem', { key: item.id }, [
          m('a', { href: app.route('discussion', { id: item.id }), target: '_blank', rel: 'noopener' }, item.title),
          m('small', item.pending ? '共享' : '规则推荐'),
          tool('收录「' + item.title + '」', 'plus', () => this.add([item])),
          item.pending && tool('从共享待选移除', 'times', () => this.dismiss(item), this.collecting),
        ]))),
        this.pendingNext && !this.candidateError && action('加载更多待选', () => this.candidates(this.pendingNext), this.collecting),
      ]);
    }
    recommendTags() {
      const chapter = this.active;
      if (!chapter || !this.access.edit || !this.tags.length || this.locked) return;
      const old = chapter.rule;
      const describe = r => {
        const names = r.tagIds.map(id => app.store.getById('tags', id)?.name() || '#' + id).join('、');
        return (r.collect === 'auto' ? '自动收录' : '推荐') + ' · ' + (names || '全部标签') + (names && r.children ? '（含子标签）' : '');
      };
      const next = { ...(old || rule([])), tagIds: [...this.tags], children: !!this.children, collect: 'suggest' };
      if (old && !confirm('修改「' + chapter.title + '」的收稿规则？\n' + describe(old) + ' → ' + describe(next) +
          '\n保留原有类型、时间范围、排序和排除项。')) return;
      this.change(() => chapter.rule = next);
      this.settings = chapter.id;
    }
    openPicker(focus = false) {
      this.pickerTab = 'sources';
      this.switchPane(true);
      if (focus) this.afterRender = () => document.querySelector('.ExtBook-picker input[type=search]')?.focus();
    }
    switchPane(picker) {
      if (!matchMedia('(max-width: 767px)').matches || !!this.inPicker === picker) return;
      this.positions ??= {};
      this.positions[this.inPicker ? 'picker' : 'outline'] = window.scrollY;
      this.inPicker = picker;
      const y = this.positions[picker ? 'picker' : 'outline'] || 0;
      this.afterRender = () => window.scrollTo(0, y);
    }
    showDirectory(owner, entryId) {
      this.switchPane(false);
      if (owner) {
        this.selected = owner.id;
        this.collapsed.delete(owner.id);
      }
      this.afterRender = () => {
        const item = document.getElementById(entryId ? 'book-entry-' + entryId : 'book-title-' + this.selected);
        item?.focus({ preventScroll: true });
        item?.scrollIntoView({ block: 'center' });
      };
    }
    picker(owners, targets) {
      const candidates = (this.results ?? []).filter(i => !owners.has(String(i.id)));
      const waiting = this.pickerTab === 'pending';
      const pending = new Set([...(this.pending || []), ...(this.data.suggestions || [])]
        .filter(row => row.chapter === this.selected && !owners.has(String(row.id))).map(row => String(row.id))).size;
      return m('aside.ExtBook-picker', [
        m('.ExtBook-row', [
          targets.length > 1 ? m('select.FormControl[aria-label=收录至栏目]', {
            value: this.selected, onchange: e => this.selected = e.target.value,
          }, targets.map(c => option(c.id, '收录至 · ' + c.title))) : m('h2', this.active?.title || '选稿'),
          tool('刷新选稿', 'sync', () => waiting ? this.candidates() : this.search(this.term), waiting && this.collecting),
        ]),
        m('nav.ExtDesk-tabs[aria-label=稿源]', [
          action('查找', () => this.pickerTab = 'sources', false, waiting ? 'Button--link' : 'is-current'),
          action('待选' + (pending || this.pendingNext ? ' ' + pending + (this.pendingNext ? '+' : '') : ''),
            () => this.pickerTab = 'pending', false, waiting ? 'is-current' : 'Button--link'),
          this.active && window.ExtAssignments?.invite(this, this.active),
        ]),
        waiting ? this.waiting(owners) : [
        m('input.FormControl[type=search][aria-label=搜索帖子][placeholder="标题、帖子 ID 或链接"]', {
          value: this.term, maxlength: 200, oninput: e => {
            this.term = e.target.value;
            if (!e.isComposing) this.search(this.term);
          },
          oncompositionend: e => this.search(e.target.value),
        }),
        m('.ExtBook-row', [
          this.tags.length > 0 && this.access.edit && this.active &&
            action('在本栏推荐' + (this.tags.length === 1 ? '该标签' : '这些标签') + '的稿件', () => this.recommendTags()),
          this.tags.length > 0 && this.access.edit && action('按标签建章', () => this.fromTags(false), false, 'Button--link'),
          this.tags.length === 1 && this.access.edit && action('按子标签建章', () => this.fromTags(true), false, 'Button--link'),
          this.tags.length > 0 && action('清除标签筛选', () => { this.tags = []; this.search(this.term); }, false, 'Button--link'),
          this.tags.length > 0 && m('small', this.tags.map(id => app.store.getById('tags',id)?.name() || '#' + id).join('、')),
          this.tags.length > 0 && m('label.ExtBook-check', [m('input[type=checkbox]', { checked: this.children,
            onchange: e => { this.children = e.target.checked; this.search(this.term); } }), '含子标签']),
          app.tagList && action('按标签', () => this.tagsPicker(), false, 'Button--link'),
          action('写一篇', () => this.write(), false, 'Button--link'),
          this.articleTags?.map(tag => action(this.articleTags.length === 1 ? '写共编文章' : '共编 · ' + tag.name,
            () => this.write(tag), false, 'Button--link')),
          candidates.length > 1 && action('收录本页', () => this.add(candidates), this.searching, 'Button--link'),
        ]),
        m('.ExtBook-result[role=status]', this.searching ? '正在查找…' : this.issue || (
          this.results?.length ? this.results.map(item => {
            const owner = owners.get(String(item.id));
            if (this.linkedReply) return this.linkedChoice(item, owner);
            return m('.ExtBook-resultItem', { key: item.id }, [
              m('a', { href: app.route('discussion', { id: item.id }), target: '_blank', rel: 'noopener' }, item.title),
              owner ? tool('定位已收录篇目', 'check', () => this.showDirectory(owner, item.id))
                : tool('收录「' + item.title + '」', 'plus', () => this.add([item])),
            ]);
          }) : '没有匹配的文章。'
        )),
        this.next && action('下一页', () => this.search(this.term, this.next), this.searching),
        ],
      ]);
    }
    linkedChoice(item, owner) {
      const reply = this.linkedReply;
      const picked = owner?.replies?.[item.id]?.includes(reply.id);
      return m('section.ExtReply-linked', { key: item.id }, [
        m('strong', item.title),
        m('small', '第 ' + reply.number + ' 楼 · ' + (reply.author || '匿名')),
        m('p', reply.excerpt),
        m('.ExtBook-actions', owner ? [
          action(picked ? '已收录，定位篇目' : '加入精选回复', () => {
            if (!picked) this.change(() => this.appendReply(owner, item.id, reply));
            this.showDirectory(owner, item.id);
          }, !picked && !this.can(owner), 'Button--primary'),
          m('small', '已收首帖 · ' + owner.title),
        ] : [
          action('收录首帖和这条回复', () => this.add([item], reply), false, 'Button--primary'),
          action('只收首帖', () => this.add([item]), false, 'Button--link'),
        ]),
      ]);
    }
    titleField(item, label, attrs = {}) {
      return m('input.FormControl.ExtBook-inline', {
        'aria-label': label, title: item.title || attrs.placeholder, maxlength: 200, value: item.title,
        oninput: e => this.editField(item, 'title', e.target.value), ...attrs,
      });
    }
    numbered(item, disabled) {
      if (this.book.numbering === 'none') return;
      return m('label.ExtBook-check', [m('input[type=checkbox]', { checked: item.numbered, disabled,
        onchange: e => this.change(() => item.numbered = e.target.checked) }), '编号']);
    }
    drawEntry(c, item, i, targets) {
      const enabled = this.can(c) && !this.locked;
      const title = this.titles[item.id] || '#' + item.id;
      return m('.ExtBook-entry', { key: item.id, draggable: enabled, tabindex: -1, id: 'book-entry-' + item.id,
        ondragstart: e => {
          this.drag = { c, i };
          e.dataTransfer.setData('text/plain', title);
          e.dataTransfer.effectAllowed = 'move';
        },
        ondragend: () => this.drag = null,
        ondragover: e => { if (this.drag && enabled) e.preventDefault(); },
        ondrop: e => {
          if (!this.drag || !enabled) return;
          e.stopPropagation();
          e.preventDefault();
          this.move(this.drag.c, this.drag.i, c, i);
          this.drag = null;
        },
      }, [
        m('.ExtBook-row', [
          m('a.Button.Button--link.Button--icon', { href: app.route('discussion', { id: item.id }), target: '_blank', rel: 'noopener',
            title: '查看原帖 · ' + title, 'aria-label': '查看原帖 · ' + title }, m('i.far.fa-file-alt')),
          this.titleField(item, '刊内标题 · ' + title, { placeholder: title, disabled: !enabled }),
          this.replyCount(c, item, enabled),
          enabled && tool('篇目操作', 'ellipsis-h', () => this.more = this.more === item.id ? null : item.id),
        ]),
        this.more === item.id && enabled && m('.ExtBook-options', [
          m('strong.ExtDesk-wide.ExtBook-originalTitle', title),
          m('label.ExtDesk-wide', ['编辑推荐', m('textarea.FormControl[rows=2][maxlength=500][placeholder=写一段推荐语，选填]', {
            value: item.recommendation || '', oninput: e => this.editField(item, 'recommendation', e.target.value),
          })]),
          item.recommendation && m('label.ExtBook-check', [m('input[type=checkbox]', {
            checked: !!item.credit, onchange: e => this.editField(item, 'credit', e.target.checked),
          }), '署上编者姓名']),
          this.latest(item.id),
          action('选择回复', e => this.chooseReplies(c, item, e.currentTarget)),
          action(this.dirty ? '先保存再移稿' : '移至其他稿本…', event => {
            desk().move(this.id, c.id, event.currentTarget, target => {
              const count = c.replies?.[item.id]?.length;
              if (!confirm('将本篇' + (count ? '及 ' + count + ' 条精选回复' : '') + '移入「' + desk().caption(target) + '」的同一栏目？')) return false;
              this.transfer(item, target);
              return true;
            });
          }, !!this.dirty || this.busy),
          this.numbered(item, !enabled),
          targets.length > 1 && m('select.FormControl', { 'aria-label': '移入栏目', value: c.id,
            onchange: e => this.move(c, i, targets.find(g => g.id === e.target.value), Infinity),
          }, targets.map(g => option(g.id, g.title))),
          tool('上移篇目', 'arrow-up', () => this.move(c, i, c, i - 1), i === 0),
          tool('下移篇目', 'arrow-down', () => this.move(c, i, c, i + 1), i === c.entries.length - 1),
          tool('从目录撤下', 'minus', () => this.change(() => { c.entries.splice(i, 1); this.removeEntry(c, item.id); })),
          action('查找出链', () => this.related({ entryId: item.id, depth: 1 }), false, 'Button--link'),
        ]),
      ]);
    }
    drawAutomatic(c, item, enabled) {
      return m('.ExtBook-entry', { id: 'book-entry-' + item.id, tabindex: -1, key: item.id }, [
        m('.ExtBook-row', [
          m('a.ExtReply-autoTitle', { href: app.route('discussion', { id: item.id }), target: '_blank', rel: 'noopener' }, item.title),
          m('small', '自动收录'),
          this.replyCount(c, item, enabled),
          enabled && tool('篇目操作', 'ellipsis-h', () => this.more = this.more === item.id ? null : item.id),
        ]),
        this.more === item.id && enabled && m('.ExtBook-options', [
          action('选择回复', e => this.chooseReplies(c, item, e.currentTarget)),
          this.latest(item.id),
          action('固定到本栏', () => { this.selected = c.id; this.add([item]); }),
          action('排除本篇', () => this.change(() => {
            c.rule.exclude.push(String(item.id));
            this.removeEntry(c, item.id);
          }), false, 'Button--link'),
        ]),
      ]);
    }
    async restoreEntry(c, id) {
      if (this.busy) return;
      this.busy = true;
      try {
        const page = await editions().request(this.path + '/sources?q=%23' + id);
        if (this.gone || !this.chapters.includes(c)) return;
        const item = page.items.find(item => item.id === id);
        if (!item) return note('warning', '原帖已不可用。可保留选择，也可清除。');
        this.selected = c.id;
        this.busy = false;
        this.add([item]);
      } catch (e) { if (!this.gone) note('error', failure(e)); }
      finally { this.busy = false; if (!this.gone) m.redraw(); }
    }
    inactiveReplies(c, owners, enabled) {
      const ids = Object.keys(c.replies || {}).filter(id => owners.get(id) !== c);
      if (!ids.length) return;
      return m('details.ExtDesk-lead', [
        m('summary', '本次未入选 · ' + ids.length + ' 篇保留了回复选择'),
        m('div', ids.map(id => m('.ExtBook-resultItem', { key: id }, [
          m('span', (this.titles[id] || '#' + id) + ' · ' + c.replies[id].length + ' 条回复'),
          enabled && !owners.has(id) && action('固定到本栏', () => this.restoreEntry(c, id)),
          enabled && action('清除', () => this.change(() => this.clearReplies(c, id)), false, 'Button--link'),
        ]))),
      ]);
    }
    displayTags(c) {
      if (!this.access.edit || !app.tagList) return;
      const names = c.displayTags?.map(id => app.store.getById('tags', String(id))?.name() || '#' + id) || [];
      return action('展示标签' + (names.length ? ' · ' + names.join('、') : ''), () => this.tagsPicker(false, c), false, 'Button--link');
    }
    chapter(c, depth, targets, automatic, siblings, hasChildren, owners) {
      const enabled = this.can(c) && !this.locked;
      const selected = this.selected === c.id;
      const count = c.entries.length + automatic.length;
      const collapsed = count > 0 && this.collapsed.has(c.id);
      return m('section.ExtBook-chapter', { key: c.id, className: selected ? 'is-selected' : '',
        style: { '--level': depth }, onclick: e => { if (!e.target.closest('button,select') && enabled && this.chapters.includes(c)) this.selected = c.id; },
        ondragover: e => { if (this.drag && enabled) e.preventDefault(); },
        ondrop: e => {
          if (this.drag && enabled) {
            e.preventDefault();
            this.move(this.drag.c, this.drag.i, c, Infinity);
            this.drag = null;
          }
        },
      }, [
        m('.ExtBook-row.ExtBook-group', [
          tool(selected ? '当前收录栏目' : '选择收录栏目', selected ? 'folder-open' : 'folder', () => this.selected = c.id, !enabled),
          this.titleField(c, '栏目名称', { id: 'book-title-' + c.id, disabled: !enabled, placeholder: '栏目名称',
            onfocus: () => { this.selected = c.id; } }),
          count ? m('button.Button.Button--link.ExtBook-fold[type=button]', {
            'aria-expanded': String(!collapsed), title: collapsed ? '展开本栏篇目' : '收起本栏篇目',
            onclick: () => collapsed ? this.collapsed.delete(c.id) : this.collapsed.add(c.id),
          }, [count + ' 篇', m('i.fas[aria-hidden=true]', { className: collapsed ? 'fa-angle-right' : 'fa-angle-down' })])
            : m('small', '0 篇'),
          enabled && tool('栏目操作', 'ellipsis-h', () => this.settings = this.settings === c.id ? null : c.id),
        ]),
        this.settings === c.id && enabled && m('.ExtBook-options.ExtBook-chapterOptions', [
          this.displayTags(c),
          this.access.edit && this.rules(c),
          this.book.numbering === 'chapter' && this.numbered(c, !enabled),
          this.access.edit && [
            tool('上移栏目', 'arrow-up', () => this.reorder(c, -1), siblings[0] === c),
            tool('下移栏目', 'arrow-down', () => this.reorder(c, 1), siblings.at(-1) === c),
            action('添加子组', e => { e.stopPropagation(); this.newGroup(c); }, depth >= 4, 'Button--link'),
            tool('移除栏目', 'trash-alt', () => this.reviewRemoval(c, automatic.length),
              !!c.entries.length || hasChildren),
          ],
        ]),
        !collapsed && m('div', c.entries.map((item, i) => this.drawEntry(c, item, i, targets))),
        !collapsed && m('div', automatic.map(item => this.drawAutomatic(c, item, enabled))),
        !collapsed && c.replies && this.inactiveReplies(c, owners, enabled),
        c.rule && m('small.ExtBook-tip', this.savedRules.get(c.id) !== JSON.stringify(c.rule)
          ? '规则已变更，保存后刷新匹配结果。' : c.rule.collect === 'auto'
          ? '按规则收录，手选优先。固定后可改题、推荐和排序。' : '按规则推荐，采用后才会进入目录。'),
        !c.rule && !c.entries.length && selected && enabled && action('收录帖子', () => this.openPicker(true),
          false, this.chapters.length === 1 ? 'Button--primary' : 'Button--link'),
      ]);
    }
    rules(c) {
      const r = c.rule;
      const tags = r?.tagIds.map(id => app.store.getById('tags', String(id))?.name() || '#' + id) || [];
      return [
        m('select.FormControl[aria-label=选稿方式]', {
          value: r?.collect || 'manual', onchange: e => this.change(() => {
            if (e.target.value === 'manual') delete c.rule;
            else c.rule = { ...(r || rule(this.tags)), collect: e.target.value };
          }),
        }, [option('manual', '手选'), option('suggest', '规则推荐'), option('auto', '自动收录')]),
        r && [
          action('收稿标签 · ' + (tags.join('、') || '全部'), () => this.tagsPicker(false, c, false, true), false, 'Button--link'),
          tags.length > 0 && m('label.ExtBook-check', [m('input[type=checkbox]', {
            checked: r.children, onchange: e => this.editField(r, 'children', e.target.checked),
          }), '含子标签']),
          m('select.FormControl[aria-label=收稿范围]', { value: r.window || 'all', onchange: e => this.editField(r, 'window', e.target.value) },
            [option('all', '不限时间'), option('period', '本期发表')]),
          m('select.FormControl[aria-label=排序]', { value: r.order, onchange: e => this.editField(r, 'order', e.target.value) },
            [option('created', '按发表时间'), option('title', '按标题')]),
          m('div.ExtBook-options.ExtDesk-wide', [
            m('small', r.types?.length ? '收稿类型' : '全部可打印类型'),
            types.map(([key, title]) => m('label.ExtBook-check', [m('input[type=checkbox]', {
              checked: r.types?.includes(key), onchange: e => {
                const chosen = new Set(r.types);
                if (e.target.checked) chosen.add(key); else chosen.delete(key);
                this.editField(r, 'types', [...chosen]);
              },
            }), title])),
          ]),
          r.exclude?.length > 0 && m('details.ExtDesk-wide', [
            m('summary', '已排除 ' + r.exclude.length + ' 篇'),
            r.exclude.map(id => action('恢复 ' + (this.titles[id] || '#' + id),
              () => this.change(() => r.exclude = r.exclude.filter(other => other !== id)), false, 'Button--link')),
          ]),
        ],
      ];
    }
    placements() {
      const owners = new Map();
      for (const c of this.chapters) {
        for (const item of c.entries) owners.set(String(item.id), c);
      }
      // The server owns membership. Reflect only pending manual placements and local exclusions here.
      const automatic = new Map();
      for (const c of this.chapters) {
        if (c.rule?.collect !== 'auto') continue;
        const exclude = new Set(c.rule.exclude);
        const rows = [];
        for (const item of this.data.automaticEntries?.[c.id] || []) {
          const id = String(item.id);
          if (owners.has(id) || exclude.has(id)) continue;
          owners.set(id, c);
          rows.push(item);
        }
        automatic.set(c.id, rows);
      }
      return { owners, automatic };
    }
    content() {
      const { owners, automatic } = this.placements();
      const levels = new Map(), groups = new Map(), targets = [];
      for (const c of this.chapters) {
        if (this.can(c)) targets.push(c);
        if (!groups.has(c.parentId)) groups.set(c.parentId, []);
        groups.get(c.parentId).push(c);
      }
      const picker = this.writable && !this.locked;
      return m('.ExtBook-columns.ExtBook-work', { className: picker && this.inPicker ? 'is-picking' : '' }, [
        m('.ExtBook-outline', [
          m('.ExtBook-row', [
            m('h2', '目录'), m('small', owners.size + ' 篇'),
            this.access.edit && !this.locked && [
              action('添加栏目', () => this.newGroup(), false, 'Button--link'),
              app.tagList && tool('按标签建栏', 'tags', () => this.tagsPicker(false, null, true)),
            ],
          ]),
          this.access.edit && !this.locked && m('details.ExtDesk-lead.ExtReply-introduction', [
            m('summary', this.book.introduction?.trim() ? '编者按' : '写编者按'),
            m('textarea.FormControl[rows=4][maxlength=2000][aria-label=编者按][placeholder=写给整册读者的话，位于目录之前]', {
              value: this.book.introduction || '', oninput: e => this.book.introduction = e.target.value,
            }),
          ]),
          this.access.edit && !this.locked && m('details.ExtDesk-lead', [
            m('summary', '编号与预设'),
            m('.ExtDesk-fields.ExtDesk-numbering', [
              m('label', ['目录编号', m('select.FormControl', { value: this.book.numbering, onchange: e => this.book.numbering = e.target.value },
                [option('none', '不编号'), option('continuous', '全书连续'), option('chapter', '按章编号')])]),
              [['numberHeadings', '文内标题编号'], ['numberBlocks', '图表与块编号']].map(([key, label]) =>
                m('label.ExtBook-check', [m('input[type=checkbox]', { checked: !!this.book[key], onchange: e => this.book[key] = e.target.checked }), label])),
            ]),
            Plan.structure(this),
          ]),
          this.chapters.length ? m('div', this.chapters.map(c => {
            const depth = c.parentId ? (levels.get(c.parentId) || 0) + 1 : 0;
            levels.set(c.id, depth);
            return this.chapter(c, depth, targets, automatic.get(c.id) || [], groups.get(c.parentId), groups.has(c.id), owners);
          })) : m('p.ExtBook-empty', '直接收录第一篇文章，或先添加栏目。'),
        ]),
        picker && this.picker(owners, targets),
      ]);
    }
    design() {
      const b = this.book;
      return m('.ExtDesk-stack', [
        m('.ExtDesk-fields', [
          m('label', ['网页阅读', m('select.FormControl', { value: b.web || 'reader', onchange: e => b.web = e.target.value },
            [option('reader', '标准'), option('magazine', '杂志')])]),
        ]),
        this.access.edit && Plan.layout(this),
        Design({ editor: this, value: b, catalogueId: this.publication, open: true,
          label: this.meta.label, number: this.data.number, period: this.data.issueDate?.slice(0, 7), disabled: !this.access.edit || this.busy || this.locked,
          onchange: patch => this.change(() => Object.assign(b, patch), Object.keys(patch)) }),
      ]);
    }
    history() {
      const list = this.catalogue.manuscripts;
      return m('section.ExtDesk-stack', [
        m('.ExtBook-actions', [
          m('h2', '稿本与版次'),
          this.access.edit && action('开新一期', () => desk().open(this.catalogue, this.catalogue.canOpenNext), !!this.dirty),
          m(reg.get('core','common/components/Link'), { href: editions().index(this.publication), className: 'Button' }, '版本记录'),
        ]),
        m('div', list.map(row => m('.ExtDesk-manuscript', { key: row.id }, [
          String(row.id) === this.id ? m('strong', desk().caption(this.data) + ' · 当前')
            : m(reg.get('core','common/components/Link'), { href: desk().route(this.publication, row.id) }, desk().caption(row)),
          m('small', [row.issueDate && row.issueDate + ' · ', 'r' + row.revisionId, ' · ', desk().status[row.state]]),
          row.editionId && m(reg.get('core','common/components/Link'), { href: app.route('ext.wiki.edition', { version: row.editionId }) }, '阅读'),
        ]))),
        list.length >= 6 && m(reg.get('core','common/components/Link'), {
          href: app.route('ext.wiki.desk') + '?catalogue=' + this.publication,
        }, '查看全部稿本'),
      ]);
    }
    fields() {
      const attrs = this.meta;
      const field = (name, label, type = 'date') => m('label', [label,
        m('input.FormControl', { type, disabled: name === 'issueDate' && this.data.issued, maxlength: 100, value: attrs[name], oninput: e => attrs[name] = e.target.value })]);
      return m('fieldset.ExtDesk-stack', { disabled: !this.access.edit || this.locked }, [
        m('h2', '当前稿本'),
        m('div.ExtDesk-fields', [
          m('label', ['标题', this.titleField(this.book, '稿本标题')]),
          field('label', '期名（可选）', 'text'), field('issueDate', '归属日期'),
        ]),
        m('details', { open: !!this.data.needsWindow }, [
          m('summary', '选稿日期范围'),
          m('fieldset.ExtDesk-fields', { disabled: this.data.planned }, [field('windowStart','起始日期'), field('windowEnd','截止日期（不含）')]),
          m('small', this.data.planned ? '由出版计划确定 · ' + this.data.zone : '用于「本期发表」规则，按 UTC 计算。手选稿件不受日期限制。'),
        ]),
        m('label.ExtBook-check', [m('input[type=checkbox]', {
          checked: !!this.book.chapterFiles, onchange: e => {
            if (e.target.checked) this.book.chapterFiles = true;
            else delete this.book.chapterFiles;
          },
        }), '制作独立章 PDF']),
        app.tagList && action('阅读限制' + (this.book.accessTags?.length ? ' · ' + this.book.accessTags.length : ''), () => this.tagsPicker(true)),
      ]);
    }
    proof() {
      const s = this.summary;
      const entries = s.outline.flatMap(c => c.items);
      const byId = new Map(entries.map(item => [String(item.id), item]));
      return m('section.ExtBook-proof', [
        m('h2[tabindex=-1]', s.publishing ? '发布前核对' : '网页试读'),
        m('p', [s.title || this.book.title, s.number && ' · 第 ' + s.number + ' 版', ' · ',
          entries.length + ' 篇 · ' + (s.replyCount || 0) + ' 条精选回复', s.credits ? ' · ' + s.credits + ' 处署名或来源' : '']),
        this.book.accessTags?.length > 0 && m('p', '阅读需同时可见 · ' + this.book.accessTags.map(id => app.store.getById('tags', id)?.name() || '#' + id).join('、')),
        Proof.difference(s.changes, id => this.sample(byId.get(id), true), this.busy),
        s.warnings?.length > 0 && m('p.ExtBook-warning', '这些引用未能定位，可继续制作校样或返回修订。' + s.warnings.join('、')),
        m('.ExtBook-actions', [
          action('返回编排', () => this.summary = null, this.busy),
          s.publishing && action(this.data.state === 'failed' ? '重试制样' : '制作校样',
            () => Proof.create(this), this.busy || this.data.overflow, 'Button--primary'),
        ]),
        m('.ExtBook-columns', [
          m('aside.ExtBook-picker', s.outline.map(c => m('div', { style: { paddingLeft: c.depth * 12 + 'px' } },
            [m('strong', c.title), ...c.items.map(item =>
              m('button.Button.Button--link[type=button]', { disabled: this.busy, 'aria-current': item.id === this.proofItem.id ? 'page' : null,
                onclick: () => this.sample(item) }, item.title))]))),
          m('section.ExtBook-sample', [
            this.proofItem === entries[0] && Proof.intro(s.introduction),
            m('h3[tabindex=-1]', this.proofItem.title),
            m('.Post-body', { inert: true }, m.trust(this.samples.get(String(this.proofItem.id)) || ''))]),
        ]),
      ]);
    }
    view() {
      if (this.owner !== app.session.user) return null;
      if (!this.book || this.problem) return m('main.container.ExtPage.ExtBook[role=status]',
        this.problem ? [this.problem, action('重新加载', () => this.open())] : '正在读取稿本…');
      const { access, data, catalogue } = this;
      this.invalidTitles ??= this.chapters.some(c => !c.title.trim());
      const invalid = !this.book.title.trim() || this.invalidTitles;
      const dirty = !!this.dirty;
      const busy = !!this.busy || !!this.planEditor?.busy;
      const showingProof = ['ready', 'scheduled', 'rendering'].includes(data.state) && !dirty;
      const publication = catalogue.title || catalogue.selection?.title;
      return m('main.container.ExtPage.ExtBook.ExtDesk-editor', [
        m('header.ExtBook-head', {
          oncreate: ({ dom }) => {
            this.headerSize = new ResizeObserver(([size]) =>
              dom.parentElement?.style.setProperty('--book-bar', size.borderBoxSize[0].blockSize + 'px'));
            this.headerSize.observe(dom);
          },
          onremove: () => this.headerSize.disconnect(),
        }, [
          m(reg.get('core','common/components/Link'), { href: app.route('ext.wiki.desk') }, '编务台'),
          m('h1', { title: publication }, [publication, data.label && ' · ' + data.label]),
          m('small[role=status]', dirty ? '稿本未保存' : this.planEditor?.dirty ? '排期未应用' : this.correcting ? '正在更正' : desk().status[data.state]),
          !this.summary && m('.ExtBook-actions', [
            this.writable && !this.locked && tool('撤销编排', 'undo', () => this.undo(), busy || !this.undos.length),
            this.writable && !this.locked && action('保存', () => this.save(), invalid || !dirty || busy),
            !showingProof && action(dirty ? '保存并试读' : '试读', () => this.save('preview'), invalid || busy),
            data.state === 'published' && access.edit && !this.correcting &&
              action('更正本册', () => { this.correcting = true; this.candidates(); this.tab = 'content'; }, busy),
            !this.locked && !showingProof && (access.publish || access.edit)
              && action(dirty ? '保存并核对' : '发布前核对', () => this.save('release'), invalid || busy, 'Button--primary'),
          ]),
        ]),
        this.removalDialog(),
        this.replyPicker && m(Replies.Picker, this.replyPicker),
        this.recoverable && m('.ExtBook-actions[role=status]', [
          '上次离开时有未保存的修改。', action('恢复', () => this.recover(true)),
          action('忽略', () => this.recover(false), false, 'Button--link'),
        ]),
        (this.stale || this.conflict) && m('p.ExtBook-warning', [
          '稿本已有新变化，本地修改仍保留。', action('载入最新', () => this.reload(), busy, 'Button--link'),
          m('a', { href: this.origin, target: '_blank', rel: 'noopener' }, '在新标签页核对'),
        ]),
        this.summary ? this.proof() : [
          m('nav.ExtDesk-tabs[aria-label=编务]', tabs.map(([key, label]) =>
            key === 'design' && !access.edit && !access.publish ? null :
              m('button.Button.Button--link[type=button]', { 'aria-current': this.tab === key ? 'page' : null,
                disabled: busy, onclick: () => this.tab = key }, [label,
                key === 'settings' && this.planEditor?.dirty && m('span.ExtBook-dot[aria-label=计划尚未应用]')]))),
          !this.summary && this.tab === 'content' && this.writable && !this.locked && m('nav.ExtBook-switch[aria-label=组稿视图]', [
            m('button.Button[type=button]', { 'aria-pressed': String(!this.inPicker), onclick: () => this.switchPane(false) }, '目录'),
            m('button.Button[type=button]', { 'aria-pressed': String(!!this.inPicker), onclick: () => this.switchPane(true) },
              ['选稿', this.active && m('span', ' · ' + this.active.title)]),
          ]),
          Proof.panel(this),
          m('fieldset', { disabled: busy }, [
            data.needsWindow && this.tab === 'content' && m('p.ExtBook-warning', [
              '按本期筛选的栏目需要先指定收稿范围。', action('设置日期', () => this.tab = 'settings', false, 'Button--link'),
            ]),
            data.overflow && m('p.ExtBook-warning', '规则命中超过单册容量，请缩小收稿范围后再制样。'),
            data.lockedAt && this.writable && !this.locked && m('small', '已冻结的文章保留原稿，打开篇目操作可更新正文。'),
            this.correcting && access.edit && m('label.ExtDesk-wide', ['更正说明', m('input.FormControl[maxlength=500]', {
              value: this.note, placeholder: '简述本次更正，供读者查看', oninput: e => this.note = e.target.value,
            })]),
            this.tab === 'content' && this.content(),
            this.tab === 'design' && m('fieldset', { disabled: !access.edit || this.locked }, this.design()),
            this.tab === 'settings' && m('.ExtDesk-stack', [
              this.fields(),
              access.admin && window.ExtCatalogueGrants(this.publication),
              (access.edit || access.publish) && Plan(this),
            ]),
            this.tab === 'history' && this.history(),
          ]),
        ],
      ]);
    }
  };
}
