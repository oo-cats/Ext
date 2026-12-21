(() => {
  'use strict';
  const core = name => flarum.reg.get('core', name);
  const views = { latest: '最新', monthly: '按期', books: '全书', tags: '按标签' };
  const url = args => app.route('ext.wiki.publications', args);
  const link = (href, text, cls = '', attrs = {}) => m(core('common/components/Link'), { href, className: cls, ...attrs }, text);
  const button = (label, onclick, attrs = {}) => m('button.Button.Button--link[type=button]', { onclick, ...attrs }, label);
  const periodLabel = value => value.slice(0, 4) + ' 年 ' + Number(value.slice(-2)) + ' 月';
  const month = day => day.toISOString().slice(0, 7);
  const read = (version, entry) => app.route(entry ? 'ext.wiki.edition.page' : 'ext.wiki.edition', entry ? { version, entry } : { version });

  // Preserve ancestors as navigation context and include all descendants of a matched chapter.
  function branches(outline, matches) {
    const keep = new Map(), parents = [];
    let depth = Infinity;
    for (const chapter of outline) {
      parents.length = chapter.depth;
      if (chapter.depth <= depth) depth = Infinity;
      if (matches.has(chapter.id)) {
        for (const parent of parents) if (!keep.has(parent)) keep.set(parent, { ...parent, items: [] });
        depth = Math.min(depth, chapter.depth);
      }
      if (depth !== Infinity) keep.set(chapter, chapter);
      parents.push(chapter);
    }
    return [...keep.values()];
  }

  class Card {
    oninit({ attrs: { book, list } }) {
      this.book = book;
      this.list = list;
      const restoring = list.restore?.edition === book.editionId;
      this.filtered = !!book.chapters?.length && (!restoring || list.restore.filtered);
      if (restoring && list.restore.open) this.toggle();
      this.saved = new window.ExtWikiEditions.ReadingPosition(book.editionId).saved;
    }
    oncreate({ dom }) {
      const target = this.list.restore;
      if (target?.edition !== this.book.editionId || this.state?.returnTo) return;
      requestAnimationFrame(() => {
        if (!dom.isConnected) return;
        dom.querySelector('h2 a')?.focus({ preventScroll: true });
        window.scrollBy(0, dom.getBoundingClientRect().top - target.top);
      });
    }
    remember(event) {
      if (!event.target.closest('a')) return;
      const { query, data, viewName } = this.list;
      const params = { ...query };
      if (data.period) params.period = data.period;
      const name = data.period ? Number(data.period.slice(-2)) + ' 月刊物' : viewName === 'latest' ? '刊物' : views[viewName];
      const list = { params, name, edition: this.book.editionId, top: event.currentTarget.getBoundingClientRect().top,
        cursor: this.book.cursor, open: this.open, filtered: this.filtered };
      window.ExtWikiEditions.rememberOrigin(event, this.book, list, this.state);
    }
    onremove() { this.gone = true; }
    async toggle() {
      this.open = !this.open;
      if (!this.open || this.outline || this.loading) return;
      this.state = window.ExtPublicationState(this.book.editionId);
      if (this.list.restore?.edition !== this.book.editionId) this.state.returnTo = null;
      this.loading = true;
      this.error = false;
      try {
        this.outline = await window.ExtWikiEditions.request('/publications/' + this.book.editionId + '/outline');
        if (this.book.chapters?.length) {
          this.related = branches(this.outline, new Set(this.book.chapters));
          for (const c of this.related) {
            if (!this.state.expanded.has(c.id)) this.state.expanded.set(c.id, true);
          }
        }
      } catch { this.error = true; }
      finally { this.loading = false; if (!this.gone) m.redraw(); }
    }
    view() {
      const b = this.book;
      const resume = this.saved && !b.relatedEntry;
      const href = read(b.editionId, b.relatedEntry || this.saved?.entry) +
        (resume && this.saved.anchor ? '#' + encodeURIComponent(this.saved.anchor) : '');
      const version = window.ExtWikiEditions.versionLabel(b);
      const context = [this.saved?.position && b.articleCount > 0 && '上次读到第 ' + this.saved.position + ' 篇',
        b.chapters?.length === 0 && '整本关联此标签'].filter(Boolean);
      return m('article.ExtPress-card', { onclick: event => this.remember(event) }, [
        m('.ExtPress-line', [
          b.coverUrl ? m('img.ExtPress-cover', { loading: 'lazy', src: b.coverUrl, alt: b.cover?.alt || '' })
            : m('.ExtPress-cover[aria-hidden=true]', m('i.fas', { className: b.web === 'magazine' ? 'fa-newspaper' : 'fa-book' })),
          m('.ExtPress-name', [
            m('small', [version, b.articleCount > 0 && ' · ' + b.chapterCount + ' 章 · ' + b.articleCount + ' 篇']),
            m('h2', link(resume ? read(b.editionId) : href, b.title, '', resume ? { title: '从头阅读' } : {})),
            b.intro && m('p.ExtPress-intro', b.intro),
            b.highlights?.length > 0 && m('.ExtPress-picks', [
              m('small', b.relatedEntry ? '相关' : b.featured?.includes(b.highlights[0].id) ? '推荐' : '选读'),
              b.highlights.map(row => link(read(b.editionId, row.id), row.title)),
            ]),
            context.length > 0 && m('small', context.join(' · ')),
          ]),
          m('.ExtPress-actions', [
            link(href, b.relatedEntry ? '阅读相关章节' : resume ? '继续阅读' : '阅读', 'Button Button--primary'),
            button(this.open ? '收起' : this.filtered ? '相关章节' : '目录', () => this.toggle(), { 'aria-expanded': String(!!this.open) }),
            m('a.Button.Button--link', { href: app.forum.attribute('apiUrl') + '/ext/wiki/releases/' + b.editionId + '/pdf', download: true,
              'aria-label': '下载《' + b.title + '》PDF' }, 'PDF'),
          ]),
        ]),
        this.open && m('.ExtPress-outline', [
          m('.ExtPress-actions', [
            this.related && button(this.filtered ? '整本目录' : '相关章节', () => this.filtered = !this.filtered),
            link(url({ view: 'books', catalogueId: b.catalogueId }), '只看本刊', 'Button Button--link'),
            link(window.ExtWikiEditions.index(b.catalogueId, b.manuscriptId), '版本记录', 'Button Button--link'),
          ]),
          m(window.ExtWikiEditions.Archive, { catalogue: b.catalogueId, edition: b.editionId }),
          this.error ? m('p[role=alert]', ['目录暂不可用。', button('重试', () => { this.open = false; this.toggle(); })])
            : !this.outline ? m('p[role=status]', '正在读取目录…')
              : window.ExtPublicationOutline(b, this.filtered ? this.related : this.outline, this.state),
        ]),
      ]);
    }
  }

  // No presentation or requests for replies. Only the mounted first post owns the response.
  function registerInclusions(CommentPost) {
    const { extend } = core('common/extend');
    extend(CommentPost.prototype, 'oninit', function () {
      const post = this.attrs.post;
      if (post.number() !== 1 || post.isHidden()) return;
      const discussion = post.discussion();
      if (!discussion) return;
      const type = discussion.attribute('extDocumentType');
      if (type && !app.forum.attribute('extPrintableTypes')?.includes(type + '@' + discussion.attribute('extDocumentVersion'))) return;
      const actor = app.session.user;
      const entry = String(discussion.id());
      this.subtree.check(() => this.extPublications);
      this.subtree.check(() => app.session.user);
      this.extPressActor = actor;
      this.extPressLoad = () => {
        if (actor !== app.session.user || post.isHidden()) return;
        const controller = this.extPressAbort = new AbortController();
        app.request({
          url: app.forum.attribute('apiUrl') + '/ext/wiki/publications?entry=' + entry, background: true,
          signal: controller.signal, errorHandler() {},
        }).then(({ data }) => {
          if (controller.signal.aborted || actor !== app.session.user || !data.items.length) return;
          this.extPublications = data;
          m.redraw();
        }).catch(() => {});
      };
    });
    extend(CommentPost.prototype, 'oncreate', function (_, { dom }) {
      if (!this.extPressLoad) return;
      const footer = dom.querySelector('.Post-footer, .Post-actions') ?? dom;
      if (typeof IntersectionObserver !== 'function') return this.extPressLoad();
      this.extPressObserver = new IntersectionObserver(entries => {
        if (!entries.some(entry => entry.isIntersecting)) return;
        this.extPressObserver.disconnect();
        this.extPressLoad?.();
      }, { rootMargin: '400px 0px' });
      this.extPressObserver.observe(footer);
    });
    extend(CommentPost.prototype, 'onremove', function () {
      this.extPressLoad = null;
      this.extPressObserver?.disconnect();
      this.extPressAbort?.abort();
    });
    const slot = typeof CommentPost.prototype.footerItems === 'function' ? 'footerItems' : 'actionItems';
    extend(CommentPost.prototype, slot, function (items) {
      const data = this.extPublications;
      if (!data || this.extPressActor !== app.session.user || this.attrs.post.isHidden()) return;
      const entry = this.attrs.post.discussion().id();
      const [first, ...more] = data.items;
      const destination = row => link(read(row.editionId, entry), '《' + row.title + '》' + (row.issueLabel ? ' · ' + row.issueLabel : ''));
      items.add('ext-publications', m('.ExtPress-included', [
        m('span', ['收录于 ', destination(first)]),
        (more.length > 0 || data.next) && m('details', [
          m('summary', '更多收录'),
          ...more.map(destination),
          data.next && link(url({ view: 'books', entry }), '查看全部'),
        ]),
      ]), 8);
    });
  }

  app.initializers.add('local-ext-publications', () => {
    flarum.reg.onLoad('core', 'forum/components/CommentPost', mod => registerInclusions(mod.default ?? mod));
    class Publications extends core('common/components/Page') {
      oninit(vnode) {
        super.oninit(vnode);
        app.setTitle('刊物');
        this.query = {};
        for (const name of ['view', 'period', 'catalogueId', 'tagId', 'entry']) {
          const value = m.route.param(name);
          if (value) this.query[name] = value;
        }
        this.viewName = this.query.view || 'latest';
        const session = window.ExtPublicationState('list');
        const last = session.last;
        if (last?.params && ['view','period','catalogueId','tagId','entry'].every(k => this.query[k] === last.params[k] ||
            (k === 'period' && !this.query[k] && this.viewName === 'monthly'))) this.restore = last;
        session.last = null;
        this.items = [];
        this.load();
      }
      onremove(vnode) { this.gone = true; this.controller?.abort(); super.onremove?.(vnode); }
      async load() {
        if (this.loading) return;
        this.loading = true;
        this.error = false;
        this.controller = new AbortController();
        const args = new URLSearchParams(this.query);
        const cursor = this.data?.next || this.restore?.cursor;
        if (cursor) args.set('cursor', cursor);
        const period = this.data?.period || this.restore?.params.period;
        if (period) args.set('period', period);
        try {
          const { data } = await app.request({
            url: app.forum.attribute('apiUrl') + '/ext/wiki/publications?' + args, background: true,
            signal: this.controller.signal, errorHandler() {},
          });
          if (this.gone) return;
          if (this.data?.tags && data.tags) {
            const tags = new Map(this.data.tags.map(t => [t.id, t]));
            for (const tag of data.tags) tags.set(tag.id, tag);
            data.tags = [...tags.values()];
          }
          if (this.data?.titles) data.titles = { ...this.data.titles, ...data.titles };
          this.data = data;
          const seen = new Set(this.items.map(book => book.manuscriptId));
          for (const book of data.items) if (!seen.has(book.manuscriptId)) this.items.push({ ...book, cursor });
        } catch (e) {
          if (this.restore?.cursor && !this.data && Number(e.status) === 422) this.restore = null;
          this.error = true;
        }
        finally { this.loading = false; if (!this.gone) m.redraw(); }
      }
      months(data) {
        const current = data.period || month(new Date());
        const go = period => m.route.set(url({ ...this.query, period }));
        const shift = (n, label) => {
          const date = new Date(current + '-01T00:00:00Z');
          date.setUTCMonth(date.getUTCMonth() + n);
          return button(m('i.fas[aria-hidden=true]', { className: n < 0 ? 'fa-chevron-left' : 'fa-chevron-right' }),
            () => go(month(date)), { 'aria-label': label, disabled: !month(date).startsWith('20') });
        };
        const selected = this.query.catalogueId;
        return m('.ExtPress-filters', [
          m('.ExtPress-month', [shift(-1, '上月'), m('input.FormControl[type=month][aria-label=选择月份]', {
            min: '2000-01', max: '2099-12', value: current, onchange: e => {
              const value = e.target.value;
              if (/^20\d\d-(0[1-9]|1[0-2])$/.test(value)) go(value);
              else e.target.value = current;
            },
          }), shift(1, '下月')]),
          (selected || Object.keys(data.titles).length > 1) && m('select.FormControl[aria-label=选择刊物]', {
            value: selected || '', onchange: e => m.route.set(url({ view: 'monthly', period: current, ...(e.target.value && { catalogueId: e.target.value }) })),
          }, [m('option[value=""]', '全部刊物'), selected && !data.titles[selected] && m('option', { value: selected }, '所选刊物'),
            Object.entries(data.titles).map(([id, title]) => m('option', { value: id }, title))]),
        ]);
      }
      tags(data) {
        const selected = data.tags.find(t => t.id === this.query.tagId);
        return m('.ExtPress-filters', [
          data.tags.map(t => link(url({ view: 'tags', tagId: t.id }), t.name, 'Button' + (selected === t ? ' Button--primary' : ''),
            { 'aria-current': selected === t ? 'true' : undefined })),
          selected && link(app.route('tag', { tags: selected.slug }), '去标签讨论', 'Button Button--link'),
        ]);
      }
      view() {
        const data = this.data;
        return m('main.container.ExtPage.ExtPress', [
          m('header', [m('h1', '刊物'), data?.canManage && link(app.route('ext.wiki.desk'), '编务', 'Button')]),
          m('nav[aria-label=刊物分类]', Object.entries(views).map(([key,label]) => link(url(key === 'latest' ? {} : { view: key }), label,
            '', { 'aria-current': this.viewName === key ? 'page' : undefined }))),
          this.query.entry && link(app.route('discussion', { id: this.query.entry }), '返回收录原帖', 'Button Button--link'),
          this.viewName === 'books' && this.query.catalogueId && link(url({ view: 'books' }), '查看全部刊物', 'Button Button--link'),
          data && this.viewName === 'monthly' && this.months(data),
          data && this.viewName === 'tags' && this.tags(data),
          this.restore?.cursor && button('从第一页查看', () => {
            this.restore = this.data = null;
            this.items = [];
            this.load();
          }, { disabled: this.loading }),
          m('div', this.items.map(book => m(Card, { key: book.editionId, book, list: this }))),
          this.error ? m('p[role=alert]', ['未能读取刊物。', button('重试', () => this.load())])
            : this.loading ? m(core('common/components/LoadingIndicator'))
              : data.next ? button('加载更多', () => this.load())
                : !this.items.length && m('p.ExtPress-empty[role=status]', [
                  data.period ? periodLabel(data.period) + '暂无可读刊物。'
                    : data.tags?.length && !this.query.tagId ? '选择标签，查看相关章节。' : '暂无可读刊物。',
                  data.previous && link(url({ ...this.query, period: data.previous }), '查看 ' + periodLabel(data.previous), 'Button Button--link'),
                ]),
        ]);
      }
    }
    app.routes['ext.wiki.publications'] = { path: '/publications', component: Publications };
  });
})();
module.exports = {};
