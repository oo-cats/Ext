(() => {
  'use strict';
  const reg = flarum.reg;
  const core = name => reg.get('core', name);
  const api = () => window.ExtWikiEditions;
  const request = (...args) => api().request(...args);
  const replies = (manuscript, chapter, discussion, query = {}) =>
    request('/manuscripts/' + manuscript + '/sources/' + discussion + '/replies?' + new URLSearchParams({ chapter, ...query }));
  const uid = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), n => n.toString(16).padStart(2, '0')).join('');
  const route = (publication, manuscript) => app.route('ext.wiki.manuscript', { publication, manuscript });
  const link = (href, text, kind = '') => m(core('common/components/Link'), { href, className: kind }, text);
  const button = (label, onclick, disabled = false, style = '') =>
    m('button.Button[type=button]', { onclick, disabled, className: style }, label);
  const note = (type, text, controls = []) => app.alerts.show({ type, controls }, text);
  const printable = discussion => {
    const key = discussion.attribute('extDocumentType');
    return !key || app.forum.attribute('extPrintableTypes')?.includes(key + '@' + discussion.attribute('extDocumentVersion'));
  };
  const status = { editing: '组稿中', rendering: '制作校样中', ready: '待签发', scheduled: '已排期',
    published: '已发行', failed: '排版失败', skipped: '已跳过', held: '待处理' };
  async function loadPresets() {
    const { default: parts } = await window.ExtCommunity.loadModule('publication-presets.js', 'forum');
    Object.assign(window.ExtEditorial, parts);
    return parts;
  }
  const caption = row => row.label || row.title || '第 ' + row.id + ' 册';
  const messages = {
    preset_missing: '预设已被删除，请选择其他配置或清除选择。',
    preset_conflict: '其他人已修改这份预设，请重新查看后再使用。',
    tag_unavailable: '部分收稿标签不可用，请重新选择。',
    issue_changed: '稿件刚刚更新，请核对最新编排。',
    issue_conflict: '稿本已在其他页面更新，请重新核对。',
    manuscript_conflict: '稿本已在其他页面更新，请重新核对。',
    manuscript_missing: '找不到这份稿本，或你没有访问权限。',
    issue_period_started: '这一期与已有稿本重叠，或已过截稿日期，请调整起始日期。',
    issue_missing: '找不到这份稿本，或你没有访问权限。',
    issue_empty: '先收录一篇文章，再制作校样。',
    issue_locked: '稿本已锁定，请先核对校样和签发状态。',
    issue_not_ready: '校样尚未就绪，请稍后刷新。',
    issue_review_required: '请核对稿件后手动签发。',
    issue_restricted: '有稿件或图片对访客不可见，请核对阅读范围。',
    issue_overdue: '原定发行日已过，请核对后决定何时补发。',
    issue_move_locked: '仅处于组稿状态的两册之间可以移稿。',
    issue_chapter_missing: '目标稿本没有同一栏目，请手动收录。',
    duplicate_document_entry: '这篇文章已收录。',
    invalid_chapter_tree: '栏目最多五层，请调整层级。',
    export_scope_required: '请先收录至少一篇文章。',
    export_render_failed: '排版失败，可重试或检查模板和素材。',
    export_asset_changed: '图片已更改，请重新选择。',
    export_template_unavailable: '打印模板不可用，请更换模板。',
    cover_board_forbidden: '请联系画板管理员授权本刊，或更换封面。',
    cover_archive_unavailable: '画板归档暂不可用，请稍后再试。',
    cover_archive_missing: '没有找到匹配的月末画板归档，请改用文字封面或选择其他图片。',
    cover_unavailable: '封面暂不可用，请选用其他图片或文字封面。',
    cover_pending: '画板正在生成，稍后可再试。',
    permission_denied: '没有执行此操作的权限。',
  };
  const failure = e => messages[e?.response?.errors?.[0]?.code] || api().failure(e);
  const submit = async (target, body) => {
    const result = await request('/manuscripts/' + target.id + '/selections', body);
    document.dispatchEvent(new CustomEvent('ext:manuscript-changed', { detail: String(target.id) }));
    return result;
  };

  // Keep only target ids for this signed-in session, never the content of a manuscript.
  const recent = new WeakMap();
  const showReceipt = (target, body, result) => {
    const { manuscript: row, chapter, publication: p } = target;
    const added = result.added || [];
    const replyCount = Object.values(result.addedReplies || {}).reduce((sum, ids) => sum + ids.length, 0);
    const counts = [added.length && added.length + ' 篇', replyCount && replyCount + ' 条回复'].filter(Boolean).join('、');
    const controls = [link(route(p.id, row.id) + '?chapter=' + encodeURIComponent(chapter.id), '查看目录', 'Button Button--link')];
    let alert, busy = false;
    if (counts) {
      const undo = { version: result.version, revisionId: result.revisionId, requestId: uid(), undoId: body.requestId,
        chapter: chapter.id, entries: added, action: 'undo' };
      controls.unshift(button('撤销', async () => {
        if (busy) return;
        busy = true;
        try {
          await submit(row, undo);
          app.alerts.dismiss(alert);
          note('success', '已撤销本次新增的 ' + counts + '。');
        } catch (e) { note('error', failure(e)); }
        finally { busy = false; }
      }, false, 'Button--link'));
    }
    const text = counts ? (body.action === 'add' ? '已收录 ' : '已送待选 ') + counts + ' · ' + target.text
      : '没有新增稿件，请查看目录或待选。';
    alert = note(counts ? 'success' : 'info', text, controls);
  };
  function retryKey(owner, body) {
    const signature = JSON.stringify(body);
    if (owner.last?.signature !== signature) owner.last = { signature, id: uid() };
    return owner.last.id;
  }
  app.initializers.add('local-ext-editorial', () => {
    const Page = core('common/components/Page');
    const Modal = core('common/components/Modal');
    const { extend } = core('common/extend');

    class Collect extends Modal {
      className() { return 'ExtCollect'; }
      title() { return this.attrs.move ? '移至其他稿本' : this.selecting ? '批量收录' : '收录到…'; }
      oninit(vnode) {
        super.oninit(vnode);
        this.actor = app.session.user;
        this.selected = new Set(this.attrs.entries);
        this.selecting = !!this.attrs.rows;
        this.query = '';
        if (!this.selecting) this.search();
      }
      onremove(vnode) {
        this.closed = true;
        clearTimeout(this.timer);
        this.controller?.abort();
        super.onremove?.(vnode);
        if (this.attrs.trigger?.isConnected) this.attrs.trigger.focus({ preventScroll: true });
      }
      search(delay = 0) {
        this.choice = null;
        clearTimeout(this.timer);
        this.controller?.abort();
        this.selecting = false;
        const controller = this.controller = new AbortController();
        const params = new URLSearchParams();
        const q = this.query.trim();
        if (q) params.set('q', q);
        if (this.attrs.move) {
          params.set('from', this.attrs.from);
          params.set('chapter', this.attrs.chapter);
        }
        const names = new Map();
        const active = () => !this.closed && !controller.signal.aborted && this.actor === app.session.user;
        const fetch = async cursor => {
          if (cursor) params.set('cursor', cursor);
          else params.delete('cursor');
          const page = await app.request({
            url: app.forum.attribute('apiUrl') + '/ext/wiki/publication-targets?' + params,
            signal: controller.signal, background: true, errorHandler() {},
          });
          for (const target of page.data) {
            const { publication, manuscript, chapter } = target;
            const issue = manuscript.label || manuscript.issueDate || '稿本 #' + manuscript.id;
            target.text = [publication.title, issue, chapter.title].join(' · ');
            const prior = names.get(target.text);
            if (prior && prior.id !== target.id) prior.duplicate = target.duplicate = true;
            else names.set(target.text, target);
          }
          const last = recent.get(this.actor);
          const index = cursor || this.attrs.move ? -1 : page.data.findIndex(row => row.id === last);
          if (index > 0) page.data.unshift(page.data.splice(index, 1)[0]);
          return page;
        };
        this.page = window.ExtCommunity.createPagedList(fetch, active);
        if (delay) this.timer = setTimeout(() => this.load(), delay);
        else this.load();
      }
      async load() {
        const page = this.page;
        if (page.failure) await page.retry();
        else await page.load(page.nextCursor);
        if (!this.closed && this.page === page) m.redraw();
      }
      async inspectReply(target) {
        const { manuscript, chapter } = target;
        const { discussion, id } = this.attrs.reply;
        this.working = target.id;
        try {
          const found = await replies(manuscript.id, chapter.id, discussion, { ids: id });
          if (this.closed || this.actor !== app.session.user) return;
          if (!found.items.length) return note('error', '这条回复已不可用，请回原帖核对。');
          if (found.chapter && found.chapter !== chapter.id) {
            target = { ...target, chapter: { id: found.chapter }, text: [target.publication.title,
              manuscript.label || manuscript.issueDate || '稿本 #' + manuscript.id, found.chapterTitle].join(' · ') };
          }
          this.choice = { target, row: found.items[0], inside: !!found.chapter, selected: found.selected.includes(id) };
        } catch (e) { if (!this.closed) note('error', failure(e)); }
        finally { this.working = null; if (!this.closed) m.redraw(); }
      }
      replyChoice() {
        const { target, row, inside, selected } = this.choice;
        const busy = !!this.working;
        return m('.Modal-body.ExtDesk-stack', [
          m('strong', (inside ? '已收录首帖 · ' : '') + target.text),
          m('div', [m('small', '第 ' + row.number + ' 楼 · ' + (row.author || '匿名')), m('p', row.excerpt)]),
          m('.ExtBook-actions', [
            selected ? link(route(target.publication.id, target.manuscript.id), '已收录，查看目录', 'Button')
              : button(inside ? '加入精选回复' : '收录首帖和这条回复', () => this.select(target, false, true), busy, 'Button--primary'),
            !inside && button('只收首帖', () => this.select(target, false), busy),
            button('返回', () => this.choice = null, busy, 'Button--link'),
          ]),
        ]);
      }
      async select(target, pending, includeReply = false) {
        if (this.working || this.actor !== app.session.user) return;
        const { manuscript, chapter } = target;
        if (this.attrs.move) {
          if (this.attrs.move(manuscript)) this.hide();
          return;
        }
        if (this.attrs.reply && !pending && !this.choice) return this.inspectReply(target);
        this.working = target.id;
        const payload = { version: manuscript.version, revisionId: manuscript.revisionId,
          chapter: chapter.id, entries: [...this.selected], action: pending ? 'suggest' : 'add' };
        if (includeReply) {
          const { discussion, id } = this.attrs.reply;
          payload.replies = { [discussion]: [id] };
          if (this.choice.inside) delete payload.entries;
        }
        payload.requestId = retryKey(this, [manuscript.id, payload]);
        try {
          const result = await submit(manuscript, payload);
          if (this.actor !== app.session.user) return;
          recent.set(this.actor, target.id);
          this.hide();
          showReceipt(target, payload, result);
        } catch (e) {
          note('error', failure(e));
          if (!this.closed && [409,403,404].includes(Number(e.status))) {
            this.search();
          }
        } finally { this.working = null; if (!this.closed) m.redraw(); }
      }
      checkRows() {
        const rows = this.attrs.rows;
        const first = rows.filter(row => Number(row.number || 1) === 1);
        return [
          m('.ExtCollect-options', [
            button('全选首帖', () => this.selected = new Set(first.map(r => r.discussionId)), !first.length, 'Button--link'),
            button('清空', () => this.selected.clear(), !this.selected.size, 'Button--link'),
          ]),
          m('.ExtCollect-list', rows.map(row => m('label.ExtCollect-check', [
            m('input[type=checkbox]', { checked: this.selected.has(row.discussionId),
              onchange: e => e.target.checked ? this.selected.add(row.discussionId) : this.selected.delete(row.discussionId) }),
            m('span', [row.title, row.number > 1 && m('small', ' · 书签在 #' + row.number + '，改收首帖')]),
          ]))),
          button('选择目标 · ' + this.selected.size + ' 篇', () => this.search(), !this.selected.size, 'Button--primary'),
        ];
      }
      content() {
        if (this.actor !== app.session.user) return null;
        if (this.selecting) return m('.Modal-body', this.checkRows());
        if (this.choice) return this.replyChoice();
        const { items, nextCursor, busy, failure: problem } = this.page;
        const moving = !!this.attrs.move;
        const placeholder = moving ? '搜索稿本或期号' : '搜索刊物、期号或栏目';
        return m('.Modal-body', [
          this.attrs.rows && button('重选 · ' + this.selected.size + ' 篇', () => this.selecting = true, this.working || busy, 'Button--link'),
          m('input.FormControl[type=search]', {
            placeholder, 'aria-label': placeholder, value: this.query, maxlength: 120, disabled: !!this.working,
            oninput: e => { this.query = e.target.value; if (!e.isComposing) this.search(220); },
            oncompositionend: e => { this.query = e.target.value; this.search(220); },
            onkeydown: e => { if (e.key === 'Enter' && !e.isComposing) { e.preventDefault(); this.search(); } },
          }),
          m('.ExtCollect-list', (items ?? []).map(target => {
            const onlySuggest = target.manuscript.quick === 'suggest';
            const addLabel = this.attrs.reply ? '选择栏目' : '加入';
            const suggestLabel = this.attrs.reply ? '首帖送待选' : '送待选';
            const suffix = target.duplicate ? ' · 稿本 #' + target.manuscript.id + ' · 第 ' + target.chapter.position + ' 栏' : '';
            return m('.ExtCollect-row', { key: target.id }, [
              button([m('strong', moving ? '移入' : onlySuggest ? suggestLabel : addLabel), m('span', target.text + suffix)],
                () => this.select(target, onlySuggest), !!this.working, 'Button--link'),
              !moving && !onlySuggest && !this.attrs.reply && button('送待选', () => this.select(target, true), !!this.working, 'Button--link'),
            ]);
          })),
          problem ? m('p[role=alert]', [failure(problem.error), button('重试', () => this.load())])
            : busy || !items ? m('p[role=status]', '正在读取可写栏目…')
            : !items.length && m('p', this.query.trim() ? '没有匹配的栏目。' : moving ? '暂无可移入的稿本。' : '暂无可收录的栏目。'),
          nextCursor && !busy && !problem && button('加载更多', () => this.load(), !!this.working),
          !moving && !this.query && items?.length === 0 && !problem && link(app.route('ext.wiki.desk'), '前往编务台'),
        ]);
      }
    }

    class Open extends Modal {
      className() { return 'ExtCollect'; }
      title() { return '开新一期 · ' + this.attrs.publication.title; }
      oninit(vnode) {
        super.oninit(vnode);
        this.name = this.date = '';
      }
      async create(scheduled) {
        if (this.busy) return;
        this.busy = true;
        const body = scheduled ? { scheduled: true } : { label: this.name.trim(), issueDate: this.date || undefined };
        body.requestId = retryKey(this, body);
        try {
          const id = this.attrs.publication.id;
          const data = await request('/catalogues/' + id + '/manuscripts', body);
          this.hide();
          m.route.set(route(id, data.manuscriptId));
          note('success', scheduled ? '已打开计划期。' : '已开新稿。');
        } catch (e) { note('error', failure(e)); }
        finally { this.busy = false; m.redraw(); }
      }
      content() {
        return m('fieldset.Modal-body.ExtDesk-stack', { disabled: this.busy }, [
          this.attrs.scheduled && button('打开计划期', () => this.create(true)),
          m('label', ['期名', m('input.FormControl[maxlength=100]', {
            placeholder: 'Lorem ipsum',
            value: this.name, oninput: e => this.name = e.target.value,
          })]),
          m('label', ['归属日期（可选）', m('input.FormControl[type=date]', { value: this.date, oninput: e => this.date = e.target.value })]),
          m('small', '沿用刊物默认栏目和排版，不会复制已入选的文章与约稿。'),
          button('手动开稿', () => this.create(false), !this.name.trim(), 'Button--primary'),
        ]);
      }
    }

    const open = (publication, scheduled) => app.modal.show(Open, { publication, scheduled });
    const tasks = { all: '全部刊物', ready: '待我签发', held: '待处理', failed: '排版失败' };
    const deskReturn = new WeakMap();

    class Desk extends Page {
      oninit(vnode) {
        super.oninit(vnode);
        app.setTitle('编务台');
        this.focus = m.route.param('catalogue');
        this.actor = app.session.user;
        this.items = [];
        this.restore = !this.focus && deskReturn.get(this.actor);
        deskReturn.delete(this.actor);
        this.task = this.restore?.task || 'all';
        this.term = this.restore?.term || '';
        this.load(this.restore?.before);
      }
      onremove(vnode) { this.closed = true; clearTimeout(this.debounce); super.onremove(vnode); }
      get filtered() { return this.task !== 'all' || !!this.term.trim(); }
      filter(task, term, delay = 0) {
        clearTimeout(this.debounce);
        this.request = null;
        this.restore = null;
        this.task = task;
        this.term = term;
        this.items = [];
        this.next = this.problem = null;
        this.loading = true;
        this.debounce = setTimeout(() => this.load(), delay);
      }
      async load(before) {
        const token = this.request = {};
        this.loading = true;
        this.problem = null;
        try {
          if (this.filtered) {
            const params = new URLSearchParams({ task: this.task, q: this.term.trim() });
            if (before) params.set('before', before);
            if (!this.tasks) params.set('counts', '1');
            const result = await request('/manuscripts?' + params);
            if (this.request !== token || this.closed || this.actor !== app.session.user) return;
            if (result.tasks) this.tasks = result.tasks;
            this.admin = result.admin;
            for (const item of result.items) this.items.push({ ...item, before });
            this.next = result.next;
            return;
          }
          const result = await request(this.focus ? '/catalogues/' + this.focus + (before ? '/manuscripts?before=' + before : '')
            : '/catalogues?manage=1' + (before ? '&before=' + before : ''));
          if (this.request !== token || this.closed || this.actor !== app.session.user) return;
          if (result.tasks) this.tasks = result.tasks;
          if (!before) this.admin = result.admin ?? result.access?.admin;
          if (this.focus && before) {
            this.items[0].manuscripts.push(...result.items);
            this.next = result.next;
          } else if (this.focus) {
            this.items = [result];
            this.next = result.manuscripts.length === 24 ? result.manuscripts.at(-1).id : null;
          } else {
            this.items = before ? this.items.concat(result.items) : result.items;
            this.next = result.next;
          }
        } catch (e) { if (this.request === token) this.problem = failure(e); }
        finally { if (this.request === token) this.loading = false; if (!this.closed) m.redraw(); }
      }
      filters() {
        return m('.ExtDesk-filters', [
          m('nav.ExtDesk-tabs[aria-label=编务任务]', Object.entries(tasks).map(([key, label]) =>
            m('button.Button.Button--link[type=button]', {
              'aria-current': this.task === key ? 'page' : null, onclick: () => this.filter(key, this.term),
            }, [m('span', key === 'all' && this.term.trim() ? '全部稿本' : label),
              this.tasks?.[key] > 0 && m('span.ExtDesk-count', this.tasks[key])]))),
          m('input.FormControl[type=search][maxlength=120][aria-label=查找稿本][placeholder=刊名、期名或日期]', {
            value: this.term, oninput: e => {
              if (e.isComposing) { e.redraw = false; return; }
              this.filter(this.task, e.target.value, 220);
            },
            oncompositionend: e => this.filter(this.task, e.target.value, 220),
            onkeydown: e => { if (e.key === 'Enter' && !e.isComposing) this.filter(this.task, e.target.value); },
          }),
        ]);
      }
      manuscript(row, publication, label) {
        const state = row.state === 'ready' && row.automatic ? '等待自动签发' : status[row.state];
        return m('.ExtDesk-manuscript', { key: row.id,
          onclick: event => {
            if (!this.actor || !this.filtered || event.button !== 0 || event.ctrlKey || event.metaKey ||
                event.shiftKey || event.altKey || !event.target.closest('a')) return;
            deskReturn.set(this.actor, { task: this.task, term: this.term, id: row.id, before: row.before,
              top: event.currentTarget.getBoundingClientRect().top });
          },
          oncreate: ({ dom }) => {
            const target = this.restore;
            if (target?.id !== row.id) return;
            requestAnimationFrame(() => {
              if (!dom.isConnected) return;
              dom.querySelector('a')?.focus({ preventScroll: true });
              window.scrollBy(0, dom.getBoundingClientRect().top - target.top);
            });
          },
        }, [
          link(route(publication, row.id), label),
          row.editionId && link(app.route('ext.wiki.edition', { version: row.editionId }),
            '已发行 · 第 ' + row.editionNumber + ' 版', 'ExtDesk-live'),
          (row.state !== 'published' || !row.editionId) &&
            m('small.ExtDesk-state', { 'data-state': row.state }, state || '草案'),
        ]);
      }
      row(p) {
        const manuscripts = p.manuscripts || [];
        const first = manuscripts[0];
        const page = '?catalogue=' + p.id;
        return m('section.ExtDesk-publication', { key: p.id }, [
          m('.ExtBook-actions', [
            m('h2', first ? link(route(p.id, first.id), p.title) : p.title),
            p.access.edit && button('开新一期', () => open(p, p.canOpenNext)),
            link(api().index(p.id), '版本记录', 'Button Button--link'),
          ]),
          m('div', manuscripts.slice(0, this.focus ? manuscripts.length : 3).map(row =>
            this.manuscript(row, p.id, row.label || (manuscripts.length > 1 || row.title !== p.title ? caption(row) : '打开稿本')))),
          !this.focus && manuscripts.length > 3 && link(app.route('ext.wiki.desk') + page, '其他稿本'),
        ]);
      }
      view() {
        if (this.actor !== app.session.user) return null;
        return m('main.container.ExtPage.ExtBook.ExtDesk', [
          m('header.ExtBook-head', [
            link(app.route(this.focus ? 'ext.wiki.desk' : 'ext.wiki.publications'), this.focus ? '全部刊物' : '返回刊物'),
            m('h1', '编务台'),
            this.admin && link(app.route('ext.wiki.desk.new'), '新建刊物', 'Button Button--primary'),
          ]),
          !this.focus && this.filters(),
          this.restore?.before && button('从第一页查看', () => this.filter(this.task, this.term), this.loading, 'Button--link'),
          m('div', this.items.map(p => this.filtered ? this.manuscript(p, p.catalogueId,
            [p.publication, p.label || (p.title !== p.publication && p.title) || p.issueDate || '稿本 #' + p.id].join(' · ')) : this.row(p))),
          this.loading ? m('p[role=status]', '正在读取刊物…')
            : this.problem ? m('p[role=alert]', [this.problem, button('重试', () => this.load(this.next || this.restore?.before))])
            : this.next ? button('加载更多', () => this.load(this.next))
            : !this.items.length && m('p.ExtBook-empty', this.filtered
              ? [this.term.trim() ? '没有符合条件的稿本。' : '当前没有' + tasks[this.task] + '的稿本。',
                button('查看全部', () => this.filter('all', ''), false, 'Button--link')]
              : this.admin ? '新建第一份刊物，开始收录帖子。' : '暂时没有可管理的刊物。'),
        ]);
      }
    }

    class Create extends Page {
      oninit(vnode) {
        super.oninit(vnode);
        app.setTitle('新建刊物');
        this.actor = app.session.user;
        const tag = m.route.param('tagId');
        this.tagId = /^[1-9]\d*$/.test(tag) ? tag : null;
        this.title = '';
        this.load();
      }
      onremove(vnode) {
        this.closed = true;
        if (this.reviewAlert) app.alerts.dismiss(this.reviewAlert);
        window.ExtEditorial.presets?.reset();
        super.onremove(vnode);
      }
      async load() {
        this.problem = null;
        try {
          const { presets, PresetPicker } = await loadPresets();
          if (this.closed || this.actor !== app.session.user) return;
          this.Picker = PresetPicker;
          this.items = await presets.list();
        } catch { this.problem = '暂时无法读取预设，仍可直接建刊。'; }
        finally { if (!this.closed) m.redraw(); }
      }
      select(item, bindings, pending) {
        if (this.reviewAlert) {
          app.alerts.dismiss(this.reviewAlert);
          this.reviewAlert = null;
        }
        this.selected = item;
        this.bindings = bindings;
        this.pending = pending;
        this.conflict = null;
      }
      async refresh() {
        const key = this.selected.key;
        const directory = window.ExtEditorial.presets;
        directory.invalidate(key);
        this.busy = true;
        try {
          const current = await directory.get(key);
          if (this.closed || this.actor !== app.session.user) return;
          this.select(current, {}, false);
          this.reviewAlert = note('success', '已载入最新配置，请核对收稿标签和其他设置。');
        } catch (error) { this.conflict = failure(error); }
        finally { this.busy = false; if (!this.closed) m.redraw(); }
      }
      async create() {
        if (this.busy || this.pending || this.conflict || !this.title.trim() || this.actor !== app.session.user) return;
        this.busy = true;
        const body = { title: this.title.trim() };
        if (this.tagId) body.tagId = this.tagId;
        if (this.selected) {
          const { key, version } = this.selected;
          body.preset = { key, version };
          if (Object.keys(this.bindings).length) body.tagBindings = this.bindings;
        }
        body.requestId = retryKey(this, body);
        try {
          const data = await request('/catalogues', body);
          if (this.closed || this.actor !== app.session.user) return;
          const suffix = this.tagId ? '?tagId=' + this.tagId : '';
          m.route.set(route(data.id, data.manuscriptId) + suffix, null, { replace: true });
        } catch (e) {
          if (this.closed) return;
          if (['preset_missing','preset_conflict'].includes(e?.response?.errors?.[0]?.code)) this.conflict = failure(e);
          else note('error', failure(e));
        } finally { this.busy = false; if (!this.closed) m.redraw(); }
      }
      view() {
        const tag = this.tagId && app.store.getById('tags', this.tagId);
        return m('main.container.ExtPage.ExtBook.ExtDesk.ExtDesk-create', [
          m('header.ExtBook-head', [link(app.route('ext.wiki.desk'), '编务台'), m('h1', '新建刊物')]),
          m('form.ExtDesk-stack', { onsubmit: e => { e.preventDefault(); this.create(); } }, [
            m('label', ['刊名', m('input.FormControl[name=title][required][maxlength=200]', {
              placeholder: 'Lorem ipsum',
              value: this.title, disabled: this.busy, oninput: e => this.title = e.target.value,
              oncreate: v => v.dom.focus(),
            })]),
            this.tagId && m('small', '关联到标签「' + (tag?.name() || '#' + this.tagId) + '」。收稿规则可在编排时设置。'),
            this.problem && m('.ExtBook-actions', [this.problem, button('重试', () => this.load(), this.busy, 'Button--link')]),
            this.items?.length > 0 && m('details.ExtDesk-preset', [
              m('summary', this.selected ? '使用已有配置 · ' + this.selected.title : '使用已有配置'),
              m('fieldset.ExtDesk-inset', { disabled: this.busy }, m(this.Picker, {
                value: this.selected, onchange: (...args) => this.select(...args),
              })),
            ]),
            this.pending && m('small', '等待预设详情。可展开「使用已有配置」取消选择。'),
            this.conflict && m('.ExtBook-actions[role=alert]', [
              this.conflict, button('重看预设', () => this.refresh(), this.busy), button('清除选择', () => this.select(null, {}, false), this.busy, 'Button--link'),
            ]),
            m('.ExtBook-actions', [
              m('button.Button.Button--primary[type=submit]', {
                disabled: !!(this.busy || this.pending || this.conflict || !this.title.trim()),
              }, this.busy ? '正在创建…' : '创建并编排'),
              link(app.route('ext.wiki.desk'), '取消', 'Button Button--link'),
            ]),
          ]),
        ]);
      }
    }

    const BookEditor = window.ExtCommunity.lazyComponent('刊物编辑器', async () => {
      const parts = ['book.js', 'book-design.js', 'proof.js', 'publication-plan.js', 'editorial-replies.js'];
      const [create, design, proof, plan, replyTools] = await Promise.all([
        ...parts.map(name => window.ExtCommunity.loadModule(name, 'forum').then(module => module.default)),
        loadPresets(),
      ]);
      return create(design, proof, plan, replyTools);
    });

    class Manuscript extends Page {
      oninit(vnode) { super.oninit(vnode); app.setTitle('编排稿本'); }
      onremove(vnode) { window.ExtEditorial.presets?.reset(); super.onremove(vnode); }
      view() {
        const publication = m.route.param('publication'), id = m.route.param('manuscript');
        return m(BookEditor, { key: publication + '/' + id, id, publication });
      }
    }

    const batch = rows => api().manage() && button([m('i.icon.fas.fa-book-medical[aria-hidden=true]'), ' 批量收录'], e => {
      const list = (typeof rows === 'function' ? rows() : rows).filter(row => row.discussionId);
      if (!list.length) return note('info', '没有可收录的首帖。');
      app.modal.show(Collect, { rows: list, trigger: e.currentTarget });
    }, false, 'Button--link');
    const move = (from, chapter, trigger, move) => app.modal.show(Collect, { from, chapter, trigger, move });
    window.ExtEditorial = { batch, route, open, move, status, caption, failure, retryKey, submit, replies };
    app.routes['ext.wiki.desk'] = { path: '/publications/desk', component: Desk };
    app.routes['ext.wiki.desk.new'] = { path: '/publications/desk/new', component: Create };
    app.routes['ext.wiki.manuscript'] = { path: '/publications/desk/:publication/manuscripts/:manuscript', component: Manuscript };
    reg.onLoad('core', 'forum/components/IndexPage', module => {
      extend((module.default ?? module).prototype, 'contentItems', function (items) {
        if (!api().manage() || !items.has('discussionList') || !(m.route.param('q') || app.currentTag?.())) return;
        items.add('ext-editorial-batch', m('.ExtCollect-options', batch(() => {
          const records = app.discussions.getAllItems();
          return records.filter(printable).map(row => ({ discussionId: row.id(), title: row.title(), number: 1 }));
        })), 95);
      });
    });
    reg.onLoad('core', 'forum/components/CommentPost', module => {
      extend((module.default ?? module).prototype, 'actionItems', function (items) {
        const post = this.attrs.post;
        if (!app.session.user || !api().manage() || post.isHidden() || post.attribute('isApproved') === false) return;
        const discussion = post.discussion();
        if (!discussion || !printable(discussion)) return;
        items.add('ext-document-collect', m(core('common/components/Button'), {
          className: 'Button Button--icon ExtPosts-actionIcon', icon: 'fas fa-book-medical',
          title: '收录到…', 'aria-label': '收录到…',
          onclick: e => app.modal.show(Collect, {
            entries: [String(discussion.id())], trigger: e.currentTarget,
            reply: post.number() > 1 ? { discussion: String(discussion.id()), id: String(post.id()) } : null,
          }),
        }), -26);
      });
    });
  });
})();
module.exports = {};
