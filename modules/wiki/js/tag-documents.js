(() => {
  'use strict';
  const { reg } = flarum;
  const core = name => reg.get('core', name);
  const request = (...args) => window.ExtWikiEditions.request(...args);
  const link = (href, label, cls = '', attrs = {}) => m(core('common/components/Link'), { href, className: cls, ...attrs }, label);
  const button = (label, onclick, disabled = false, style = '') =>
    m('button.Button[type=button]', { onclick, disabled, className: style }, label);
  const address = (tag, book) => app.route.tag(tag) + '?view=documents' + (book ? '&book=' + book : '');
  const documentUrl = (book, entry) => app.route(entry ? 'ext.wiki.edition.page' : 'ext.wiki.edition',
    { version: book.editionId, ...(entry && { entry }) });
  const pdf = (book, page, cls = '') => m('a', {
    href: app.forum.attribute('apiUrl') + '/ext/wiki/releases/' + book.editionId + '/pdf?inline=1' + (page ? '#page=' + page : ''),
    className: cls, target: '_blank', rel: 'noopener',
  }, page ? 'PDF 第 ' + page + ' 页' : cls ? '查看 PDF' : 'PDF');
  const notify = (type, text) => app.alerts.show({ type }, text);
  const views = new WeakMap();
  // Retain only UI state across reader navigation. Always fetch the current authorized book again.
  const outlines = new Map();
  let outlineOwner;
  function readingState(actor, source, edition) {
    if (outlineOwner !== actor) {
      outlines.clear();
      outlineOwner = actor;
    }
    const key = source + '/' + edition;
    const state = outlines.get(key) || { expanded: new Map() };
    outlines.delete(key);
    outlines.set(key, state);
    if (outlines.size > 12) outlines.delete(outlines.keys().next().value);
    return state;
  }

  // The queue lives for one TagsPage and one actor. Never prefetch outlines or files.
  function queue(owner, tag) {
    const state = owner.extSummaries;
    const id = String(tag.id());
    if (state.done.has(id)) return;
    state.done.add(id);
    state.queue.push(id);
    if (state.timer) return;
    state.timer = requestAnimationFrame(async () => {
      state.timer = null;
      while (state.queue.length && state === owner.extSummaries && app.session.user === state.actor) {
        const ids = state.queue.splice(0, 20);
        try {
          const { items } = await request('/tag-documents?tagIds=' + ids.join(','));
          for (const book of items) state.books.set(book.tagId, book);
          m.redraw();
        } catch {
          ids.forEach(id => state.done.delete(id));
          state.failed = true;
          m.redraw();
        }
      }
    });
  }
  class Summary {
    oncreate({ attrs, dom }) {
      const { owner, model } = attrs;
      if (!window.IntersectionObserver) return queue(owner, model);
      this.observer = new IntersectionObserver(records => {
        if (!records.some(r => r.isIntersecting)) return;
        this.observer.disconnect();
        queue(owner, model);
      }, { rootMargin: '100px' });
      this.observer.observe(dom.parentElement);
    }
    onremove() { this.observer?.disconnect(); }
    view({ attrs: { owner, model } }) {
      if (!owner.extSummaries || owner.extSummaries.actor !== app.session.user) {
        owner.extSummaries = { actor: app.session.user, books: new Map(), done: new Set(), queue: [] };
      }
      const data = owner.extSummaries;
      const book = data.books.get(String(model.id()));
      return m('span.ExtTag-summary', book ? [
        m('i.fas.fa-book-open[aria-hidden=true]'),
        link(address(model, book.catalogueId), book.title + (book.issueLabel ? ' · ' + book.issueLabel : '')), pdf(book),
      ] : data.failed && !data.done.has(String(model.id())) ? button('重新加载文档', () => queue(owner, model)) : null);
    }
  }

  function outline(book, chapters, state) {
    const { expanded } = state;
    const remember = event => {
      if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
      const target = event.target.closest('.ExtTag-entry');
      if (target) state.returnTo = { href: target.href, top: target.getBoundingClientRect().top };
    };
    const restore = ({ dom }) => {
      const saved = state.returnTo;
      if (!saved) return;
      delete state.returnTo;
      requestAnimationFrame(() => {
        if (!dom.isConnected) return;
        const target = Array.from(dom.querySelectorAll('.ExtTag-entry')).find(node => node.href === saved.href);
        if (!target) return;
        target.focus({ preventScroll: true });
        window.scrollBy(0, target.getBoundingClientRect().top - saved.top);
      });
    };
    const tree = [], parents = [];
    for (const c of chapters) {
      const branch = { ...c, children: [] };
      (parents[c.depth - 1]?.children || tree).push(branch);
      parents[c.depth] = branch;
    }
    const section = (c, first) => {
      const open = expanded.get(c.id) ?? first;
      return m('section.ExtTag-chapter', { key: book.editionId + '/' + c.id }, [
        m('.ExtTag-chapterTitle', [
          m('button[type=button]', { 'aria-expanded': String(open), onclick: () => expanded.set(c.id, !open) },
            [m('i.fas[aria-hidden=true]', { className: open ? 'fa-caret-down' : 'fa-caret-right' }), c.title]),
          c.page && pdf(book, c.page),
        ]),
        open && m('div.ExtTag-list', [
          book.chapterFiles && c.ready && m('a', {
            href: app.forum.attribute('apiUrl') + '/ext/wiki/releases/' + book.editionId + '/chapters/' + c.id + '/pdf', download: true,
          }, '下载本章'),
          m('div', c.items.map(item => link(documentUrl(book, item.id), item.title, 'ExtTag-entry'))),
          m('div', c.children.map((child, i) => section(child, first && !i && !c.items.length))),
        ]),
      ]);
    };
    const only = tree.length === 1 && !tree[0].children.length && tree[0];
    return m('.ExtTag-outline', { oncreate: restore, onclick: remember }, only ? [
      book.chapterFiles && only.ready && m('a', {
        href: app.forum.attribute('apiUrl') + '/ext/wiki/releases/' + book.editionId + '/chapters/' + only.id + '/pdf', download: true,
      }, '下载本章'),
      ...only.items.map(item => link(documentUrl(book, item.id), item.title, 'ExtTag-entry')),
    ] : tree.map((c,i) => section(c, i === 0)));
  }
  window.ExtPublicationOutline = outline;
  window.ExtPublicationState = edition => readingState(app.session.user, 'publications', edition);
  class NewEdition {
    oncreate({ attrs: { ctx } }) {
      let checked = Date.now();
      this.refresh = async () => {
        if (Date.now() - checked < 60000 || ctx.actor !== app.session.user || !ctx.data?.chosen) return;
        checked = Date.now();
        try {
          const data = await request('/tags/' + ctx.tag.id() + '/documents?book=' + ctx.data.chosen.catalogueId
            + (ctx.period ? '&issue=' + encodeURIComponent(ctx.period) : ''));
          if (this.gone || ctx.actor !== app.session.user) return;
          if (!data.chosen) ctx.data = data;
          else if (data.chosen.editionId !== ctx.data.chosen.editionId) this.newer = true;
        } catch (err) {
          if ([403,404].includes(err?.status)) { ctx.data = null; ctx.error = true; }
        }
        m.redraw();
      };
      window.addEventListener('focus', this.refresh);
    }
    onremove() {
      this.gone = true;
      window.removeEventListener('focus', this.refresh);
    }
    view({ attrs: { ctx } }) {
      return this.newer && button('已有新版，点击查看', () => { this.newer = false; load(ctx); }, ctx.loading, 'Button--link');
    }
  }

  function load(ctx, after) {
    if (ctx.loading) return;
    ctx.loading = true;
    ctx.error = false;
    const query = new URLSearchParams();
    if (ctx.book && !after) query.set('book', ctx.book);
    if (ctx.book && ctx.period && !after) query.set('issue', ctx.period);
    if (after) query.set('after', after);
    request('/tags/' + ctx.tag.id() + '/documents?' + query).then(data => {
      if (ctx.actor !== app.session.user) return;
      if (after) {
        const ids = new Set(ctx.data.items.map(b => b.catalogueId));
        ctx.data.items.push(...data.items.filter(b => !ids.has(b.catalogueId)));
        ctx.data.next = data.next;
      } else {
        ctx.data = data;
        if (data.chosen) {
          ctx.reading = readingState(ctx.actor, ctx.tag.id(), data.chosen.editionId);
        }
      }
    }).catch(err => {
      if ([403, 404].includes(err?.status)) ctx.data = null;
      ctx.error = true;
    }).finally(() => { ctx.loading = false; m.redraw(); });
  }

  app.initializers.add('local-ext-tag-documents', () => {
    const { extend } = core('common/extend');
    const route = app.routes.tag;
    if (route && !route.resolverClass && core('common/resolvers/DefaultResolver')) {
      route.resolverClass = class extends core('common/resolvers/DefaultResolver') {
        makeKey() {
          const { view, book, issue, ...filters } = m.route.param();
          return this.routeName + JSON.stringify(filters);
        }
      };
    }
    class Settings extends core('common/components/Modal') {
      oninit(vnode) {
        super.oninit(vnode);
        this.ctx = this.attrs.ctx;
        this.path = '/tags/' + this.ctx.tag.id() + '/document-settings';
        this.fetch();
      }
      className() { return 'ExtTag-settings'; }
      title() { return this.ctx.tag.name() + ' · 文档管理'; }
      async fetch(before) {
        this.pending = true;
        this.error = false;
        try {
          const data = await request(this.path + (before ? '?before=' + before : ''));
          if (!before) this.form = data;
          else {
            Object.assign(this.form.available, data.available);
            this.form.next = data.next;
          }
        } catch { this.error = true; }
        finally { this.pending = false; m.redraw(); }
      }
      async save() {
        this.pending = true;
        const f = this.form;
        try {
          const body = { mode: f.mode, books: f.books.map(b => b.id), expectedVersion: f.version };
          if (this.ctx.data.admin) body.managers = f.managers;
          await request(this.path, body, 'PUT');
          notify('success', '标签文档已保存。');
          this.ctx.data = null;
          load(this.ctx);
          this.hide();
        } catch (err) {
          notify('error', err?.response?.errors?.[0]?.code === 'tag_settings_conflict'
            ? '其他管理者刚刚调整了书目，请重新打开后核对。' : '保存失败，请核对文档和管理者。');
        } finally { this.pending = false; m.redraw(); }
      }
      content() {
        const f = this.form;
        if (!f) return m('.Modal-body', this.error ? button('重新加载', () => this.fetch()) : '正在读取书目…');
        const edit = id => app.route('ext.wiki.desk', { catalogue: id });
        const move = (i, delta) => f.books.splice(i + delta, 0, ...f.books.splice(i, 1));
        const action = (label, icon, fn, disabled) => m('button.Button.Button--icon.Button--link[type=button]',
          { title: label, 'aria-label': label, onclick: fn, disabled }, m('i.fas.fa-' + icon));
        return m('fieldset.Modal-body.ExtTag-form', { disabled: this.pending }, [
          m('label', ['默认展示', m('select.FormControl', { value: f.mode, onchange: e => f.mode = e.target.value },
            [m('option[value=discussions]', '讨论优先'), m('option[value=mixed]', '讨论上方展示主文档'), m('option[value=documents]', '文档优先')])]),
          m('strong', '书目顺序'),
          m('small', '第一本为主文档。关联或移除入口不会改变原文的阅读权限。'),
          m('div', f.books.map((book, i) => m('.ExtTag-row', { key: book.id }, [
            this.ctx.data.admin ? link(edit(book.id), book.title, 'ExtTag-grow', { onclick: () => this.hide() }) : m('span.ExtTag-grow', book.title),
            action('上移', 'arrow-up', () => move(i, -1), i === 0),
            action('下移', 'arrow-down', () => move(i, 1), i === f.books.length - 1),
            action('移除关联', 'times', () => f.books.splice(i, 1)),
          ]))),
          m('select.FormControl[aria-label=关联文档]', { value: '', onchange: e => {
            const id = e.target.value;
            if (id) f.books.push({ id, title: f.available[id] });
          } }, [m('option[value=""]', '＋ 关联已有文档'), ...Object.entries(f.available)
            .filter(([id]) => !f.books.some(b => b.id === id)).map(([id, label]) => m('option', { value: id }, label))]),
          m('.ExtTag-row', [
            f.next && button('加载更多', () => this.fetch(f.next)),
            this.ctx.data.admin && link(app.route('ext.wiki.desk.new', { tagId: this.ctx.tag.id() }), '新建刊物', '', { onclick: () => this.hide() }),
          ]),
          this.ctx.data.admin && m('details', [m('summary', '委托管理'), m('label', ['管理者用户 ID（用逗号分隔）',
            m('input.FormControl', { defaultValue: f.managers.join(', '), oninput: e => f.managers = e.target.value.split(/[，,\s]+/).filter(Boolean) })])]),
          button('保存', () => this.save(), this.pending, 'Button--primary'),
        ]);
      }
    }

    reg.onLoad('flarum-tags', 'forum/components/TagsPage', mod => {
      const proto = (mod.default ?? mod).prototype;
      extend(proto, 'tagTileView', function (vnode, tag) {
        vnode.children.splice(1, 0, m(Summary, { model: tag, owner: this }));
      });
      extend(proto, 'cloudView', function (vnode, tags) {
        tags.forEach((model, i) => vnode?.children?.[i]?.children?.push(m(Summary, { model, owner: this })));
      });
    });
    reg.onLoad('core', 'forum/components/IndexPage', mod => {
      extend((mod.default ?? mod).prototype, 'contentItems', function (items) {
        const tag = app.currentTag?.();
        if (!tag || tag.slug() !== m.route.param('tags') || ['q','sort','page','filter'].some(k => m.route.param(k))) return;
        const book = m.route.param('book') || null;
        const view = m.route.param('view');
        const period = book && m.route.param('issue') || null;
        let ctx = views.get(this);
        if (ctx && ctx.tag === tag && ctx.actor === app.session.user && ctx.data?.chosen?.catalogueId === book) ctx.book = book;
        if (!ctx || ctx.tag !== tag || ctx.book !== book || ctx.period !== period || ctx.actor !== app.session.user) {
          ctx = { tag, book, period, actor: app.session.user };
          views.set(this, ctx);
          load(ctx);
        }
        const data = ctx.data;
        const active = data?.chosen;
        const show = active && (view === 'documents' || (!view && data.mode === 'documents'));
        const manage = data?.manage && button('管理标签书目', () => app.modal.show(Settings, { ctx }), ctx.loading, 'Button--link');
        if (show || (!data && !ctx.error && view === 'documents')) {
          if (items.has('toolbar')) items.remove('toolbar');
          if (items.has('discussionList')) items.remove('discussionList');
        }
        if (!data && !ctx.error && view !== 'documents') return;
        if (data && !active && !manage && !book) return;
        const tabs = active && m('nav.ExtTag-tabs[aria-label=标签内容]', [
          link(app.route.tag(tag) + '?view=discussions' + (book && active ? '&book=' + active.catalogueId : ''), '讨论', !show ? 'is-active' : ''),
          link(address(tag, active.catalogueId) + (period ? '&issue=' + encodeURIComponent(period) : ''), '刊物', show ? 'is-active' : ''),
        ]);
        const books = data?.items.slice() || [];
        if (active && !books.some(b => b.catalogueId === active.catalogueId)) books.unshift(active);
        items.add('ext-documents', m('section.ExtTag-docs', [
          m('.ExtTag-row.ExtTag-heading', [tabs, manage]),
          ctx.error && button('重新加载文档', () => load(ctx)),
          !data && ctx.loading && m('span[role=status]', '正在读取目录…'),
          data && book && !active && m('p', ['此文档暂不可用。', link(app.route.tag(tag), '返回标签')]),
          active && !show && data.mode === 'mixed' && m('.ExtTag-row.ExtTag-brief',
            [link(address(tag, active.catalogueId), active.title, 'ExtTag-grow'), pdf(active)]),
          show && m('.ExtTag-volume', {
            onclick: event => window.ExtWikiEditions.rememberOrigin(event, active, {
              url: address(tag, active.catalogueId) + (period ? '&issue=' + encodeURIComponent(period) : ''),
              name: '标签书目',
            }),
          }, [
            active.coverUrl && m('img.ExtPress-thumb', { src: active.coverUrl, alt: active.cover?.alt || '', loading: 'lazy' }),
            m('.ExtTag-row', [
              (books.length > 1 || data.next) ? m('select.FormControl.ExtTag-grow[aria-label=切换文档]', {
                value: active.catalogueId, onchange: e => m.route.set(address(tag, e.target.value)),
              }, books.map(b => m('option', { value: b.catalogueId }, b.title))) : m('h2.ExtTag-grow', active.title),
              data.next && button('更多书目', () => load(ctx, data.next), ctx.loading),
              m('small', window.ExtWikiEditions.versionLabel(active) + ' · ' + active.publishedAt.slice(0, 10)),
            ]),
            m('.ExtTag-row.ExtTag-actions', [
              link(documentUrl(active), '在线阅读', 'Button Button--primary'), pdf(active, null, 'Button'),
              m('details', [
                m('summary.Button.Button--link', '更多'),
                m('.ExtTag-menu', [
                  m('a', { href: app.forum.attribute('apiUrl') + '/ext/wiki/releases/' + active.editionId + '/pdf', download: true }, '下载 PDF'),
                  link(window.ExtWikiEditions.index(active.catalogueId, active.manuscriptId), '版本记录'),
                  active.canManage && link(app.route('ext.wiki.manuscript', { publication: active.catalogueId, manuscript: active.manuscriptId }), '前往稿本'),
                ]),
              ]),
            ]),
            m('div', m(window.ExtWikiEditions.Archive, { key: active.editionId, catalogue: active.catalogueId, edition: active.editionId })),
            m('div', m(NewEdition, { key: active.editionId, ctx })),
            outline(active, data.outline, ctx.reading),
          ]),
        ]), 110);
      });
    });
  }, -10);
})();
module.exports = {};
