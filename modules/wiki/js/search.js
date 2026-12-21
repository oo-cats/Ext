(() => {
  'use strict';
  const { api, button, createPagedList, notifyError } = window.ExtCommunity;
  const core = name => flarum.reg.get('core', name);
  const request = path => api('/wiki' + path, 'GET', undefined, { showError: () => false });
  const params = ({ tags = [], ...values }) => {
    const query = new URLSearchParams();
    for (const [key, value] of Object.entries(values)) if (value) query.set(key, value);
    for (const tag of [...new Set(tags)].sort()) query.append('tags[]', tag);
    return query.toString();
  };
  window.ExtWikiSearch = (filters, cursor) => request('/search?' + params({ ...filters, cursor }));
  window.ExtWikiSearch.url = filters => app.route('ext.wiki.search') + '?' + params(filters);
  const viewer = () => app.session.user?.id() || 'guest';
  const choose = (label, value, options, change, disabled = false) => m('select.FormControl', {
    value, disabled, 'aria-label': label, onchange: e => change(e.target.value),
  }, options.map(([key, text]) => m('option', { value: key }, text)));
  const link = (href, text) => m(core('common/components/Link'), { href }, text);

  function highlight(text, q) {
    const start = text.toLowerCase().indexOf(q.toLowerCase());
    if (start < 0) return text;
    const end = start + q.length;
    return [text.slice(0, start), m('mark', text.slice(start, end)), text.slice(end)];
  }

  app.initializers.add('local-ext-wiki-search', () => {
    class DocumentSearch extends (core('common/components/Page')) {
      oninit(vnode) {
        super.oninit(vnode);
        app.setTitle('搜索文档');
        this.viewer = viewer();
        this.type = this.tagId = '';
        this.keywords = [];
        this.tags = [];
        this.books = { items: [] };
        this.versions = { items: [] };
        if (app.tagList) this.loadTags();
        this.syncRoute();
      }
      onbeforeupdate(vnode, old) {
        if (this.current()) this.syncRoute();
        return super.onbeforeupdate?.(vnode, old);
      }
      syncRoute() {
        if (this.route === window.location.search) return;
        this.route = window.location.search;
        const p = new URLSearchParams(this.route);
        const tags = p.getAll('tags[]');
        const type = p.get('type') || '';
        const tagId = p.get('tagId') || '';
        this.from = p.get('from');
        this.query = p.get('q')?.trim() ?? '';
        this.page = null;
        this.invalid = !['', 'wiki', 'article'].includes(type)
          || p.has('tags') || (tags.length && type !== 'wiki') || tags.length > 5
          || ['tagId', 'entryId', 'book'].some(key => p.has(key) && !/^[1-9]\d{0,18}$/.test(p.get(key)))
          || (p.has('edition') && (type || tagId || tags.length || !/^[a-f0-9]{32}$/.test(p.get('edition'))));
        if (this.invalid) return;
        this.mode = p.has('edition') ? 'edition' : 'current';
        if (this.mode === 'edition') {
          if (!this.books.items.length) this.loadOptions(this.books, '/catalogues');
          const book = p.get('book') ?? '';
          if (this.book !== book) this.selectBook(book);
          this.edition = p.get('edition');
        } else {
          this.type = type;
          this.tagId = tagId;
          this.keywords = tags;
        }
        this.entryId = p.get('entryId');
        this.submitted = params(this.conditions());
        if (this.query) this.search();
      }
      current() { return !this.removed && this.viewer === viewer(); }
      onremove(vnode) { this.removed = true; super.onremove(vnode); }

      async loadTags() {
        try {
          await app.tagList.load(['parent']);
          if (!this.current()) return;
          this.tags = app.store.all('tags').map(tag =>
            [String(tag.id()), (tag.parent() ? tag.parent().name() + ' / ' : '') + tag.name()]);
          this.tags.sort((a, b) => a[1].localeCompare(b[1], 'zh'));
          this.tagsReady = true;
          m.redraw();
        } catch {
          if (this.current()) notifyError('标签读取失败，仍可搜索正文。');
        }
      }

      async loadOptions(target, path) {
        if (target.loading) return;
        target.loading = true;
        target.failed = false;
        try {
          const { data } = await request(path + (target.next ? '?before=' + target.next : ''));
          if (!this.current()) return;
          target.items.push(...data.items);
          target.next = data.next;
        } catch {
          target.failed = true;
        } finally {
          target.loading = false;
          if (this.current()) m.redraw();
        }
      }
      selectBook(id) {
        this.reset();
        this.book = id;
        this.edition = '';
        this.versions = { items: [] };
        if (id) this.loadOptions(this.versions, '/catalogues/' + id + '/releases');
      }
      changeMode(mode) {
        if (mode === 'edition') {
          this.liveQuery = { q: this.query, entryId: this.entryId };
          this.reset();
          this.mode = mode;
          if (!this.books.items.length) this.loadOptions(this.books, '/catalogues');
        } else {
          this.mode = mode;
          this.query = this.liveQuery?.q ?? this.query;
          this.entryId = this.liveQuery?.entryId;
          this.submit();
        }
      }
      options(target, path) {
        if (target.loading) return m('small[role=status]', '正在读取…');
        if (target.failed || target.next) return button(target.failed ? '重试' : '加载更多', () => this.loadOptions(target, path));
        if (!target.items.length) return m('small[role=status]', '暂无可读版本');
      }
      filters() {
        if (this.mode === 'current') {
          return [
            choose('文档类型', this.type, [['', '全部类型'], ['wiki', 'Wiki'], ['article', '共编文章']], type => {
              if (type !== 'wiki' && this.keywords.length) {
                if (!window.confirm('切换类型会移除 Wiki 标签「' + this.keywords.join('」「') + '」。继续切换？')) return;
                this.keywords = [];
              }
              this.type = type;
              this.applyFilters();
            }),
            (this.tags.length || this.tagId) ? choose('原生标签', this.tagId, [
              ['', '全部标签'], ...this.tags,
              ...(this.tagId && !this.tags.some(([id]) => id === this.tagId)
                ? [[this.tagId, this.tagsReady ? '所选标签不可用' : '已选标签']] : []),
            ], tagId => { this.tagId = tagId; this.applyFilters(); }) : null,
          ];
        }
        return [
          choose('文档', this.book || '', [['', '选择文档'], ...this.books.items.map(b => [b.catalogueId, b.title]),
            ...(this.book && !this.books.items.some(b => b.catalogueId === this.book) ? [[this.book, '已选文档']] : [])],
            id => this.selectBook(id)),
          this.options(this.books, '/catalogues'),
          this.book && choose('发行版', this.edition, [['', '选择版本'],
            ...this.versions.items.map(v => [v.id, window.ExtWikiEditions.versionLabel(v) + (v.current ? '（当前）' : '（历史）')]),
            ...(this.edition && !this.versions.items.some(v => v.id === this.edition) ? [[this.edition, '已选版本']] : [])],
            id => { this.edition = id; this.reset(); }),
          this.book && this.options(this.versions, '/catalogues/' + this.book + '/releases'),
        ];
      }
      reset() { this.entryId = null; this.page = null; }
      applyFilters() {
        this.entryId = null;
        this.submit();
      }
      conditions() {
        return { q: this.query.trim(), entryId: this.entryId, ...(this.mode === 'edition' ? { edition: this.edition }
          : { type: this.type, tagId: this.tagId, tags: this.keywords }) };
      }
      submit() {
        if (this.composing || (this.mode === 'edition' && !this.edition)) return;
        const filters = this.conditions();
        if (this.submitted === params(filters)) {
          if (!this.page && filters.q) this.search();
          return;
        }
        m.route.set(window.ExtWikiSearch.url({ ...filters, from: this.from, book: this.mode === 'edition' && this.book }));
      }
      search() {
        const filters = this.conditions();
        const page = createPagedList(async cursor => {
          // SQL can reject impossible matches, inline markup still needs a rendered-text check.
          // Continue across a few empty candidate batches without starting an unbounded client loop.
          for (let round = 0; ; ++round) {
            const response = await window.ExtWikiSearch(filters, cursor);
            cursor = response.meta.nextCursor;
            if (!this.current() || this.page !== page) return;
            page.edition = response.meta.edition;
            if (response.data.length || !cursor || round >= 2) return response;
          }
        }, () => this.current() && this.page === page);
        page.term = filters.q;
        this.page = page;
        page.load().then(m.redraw);
      }
      results(page) {
        const edition = page.edition;
        const unavailable = [403, 404].includes(Number(page.failure?.error?.status));
        if (unavailable) return m('p[role=status]', '内容不可访问，请重新选择文档或版本。');
        if (Number(page.failure?.error?.status) === 422) return m('p[role=alert]', '搜索条件无效，请检查关键词、标签或版本。');
        return [
          edition && m('p.ExtDocumentSearch-version', edition.title + ' · 第 ' + edition.number + ' 版'),
          m('ul.ExtDocumentSearch-results', (page.items || []).map(hit => {
            const base = edition ? app.route('ext.wiki.edition.page', { version: edition.id, entry: hit.entryId })
              : app.route('discussion', { id: hit.entryId });
            const href = base + (hit.anchor ? '#' + encodeURIComponent(hit.anchor) : '');
            return m('li', { key: hit.id }, [
              m('.ExtDocumentSearch-title', [
                link(href, highlight(hit.title, page.term)),
                !edition && m('small', hit.type === 'article' ? '共编文章' : 'Wiki'),
                !this.entryId && m('button.Button.Button--link[type=button]', {
                  onclick: () => { this.entryId = hit.entryId; this.submit(); },
                }, '仅搜此篇'),
              ]),
              hit.replyCredit && hit.replyCredit !== hit.snippet && m('small.ExtEditions-meta', hit.replyCredit),
              hit.anchor && hit.title !== hit.snippet && m('p', link(href, highlight(hit.snippet, page.term))),
            ]);
          })),
          page.busy ? m('p[role=status]', '正在搜索…')
            : page.failure ? button('搜索失败，重试', () => page.retry().then(m.redraw))
              : page.nextCursor ? button(page.items?.length ? '更多结果' : '继续搜索', () => page.load(page.nextCursor).then(m.redraw))
                : !page.items?.length && m('p[role=status]', '没有匹配的标题或正文。'),
        ];
      }
      view() {
        if (!this.current()) return null;
        const dir = window.ExtWikiSearch.directory;
        const back = this.from === 'library' ? link(window.ExtWikiLibrary.url(), '返回收藏')
          : link(this.from === 'wiki' && dir && dir.user === app.session.user ? dir.url : app.route('ext.wiki'), 'Wiki 目录');
        return m('main.container.ExtPage.ExtDocumentSearch', [
          m('header.ExtPage-heading', [m('h1', '搜索文档'), back]),
          this.invalid ? m('p[role=alert]', ['搜索地址中的条件无效。', link(app.route('ext.wiki.search'), '重新搜索')])
            : m('form.ExtDocumentSearch-form[role=search]', { onsubmit: e => { e.preventDefault(); this.submit(); } }, [
            m('.ExtDocumentSearch-line.ExtDocumentSearch-query', [
              m('input.FormControl[type=search][maxlength=100][aria-label=搜索标题或正文]', {
                placeholder: '搜索标题或正文', value: this.query, oninput: e => { this.query = e.target.value; },
                oncompositionstart: () => { this.composing = true; },
                oncompositionend: e => { this.composing = false; this.query = e.target.value; },
              }),
              m('button.Button.Button--primary[type=submit]', {
                disabled: !this.query.trim() || (this.mode === 'edition' && !this.edition),
              }, '搜索'),
            ]),
            m('.ExtDocumentSearch-line', [
              choose('搜索范围', this.mode, [['current', '当前正文'], ['edition', '指定发行版']], mode => this.changeMode(mode)),
              ...this.filters(),
            ]),
            this.mode === 'current' && this.keywords.length > 0 && m('.ExtDocumentSearch-line.ExtDocumentSearch-tags',
              this.keywords.map(tag => m('button.Button[type=button]', {
                'aria-label': '移除标签 ' + tag, onclick: () => {
                  this.keywords = this.keywords.filter(key => key !== tag);
                  this.applyFilters();
                },
              }, [tag, m('i.fas.fa-times', { 'aria-hidden': true })]))),
            this.entryId && m('.ExtDocumentSearch-line', [
              m('strong', this.page?.items?.[0]?.title ?? '文档 #' + this.entryId),
              button('取消限定', () => this.applyFilters()),
            ]),
          ]),
          this.page && this.results(this.page),
        ]);
      }
    }
    class SearchResolver extends core('common/resolvers/DefaultResolver') {
      makeKey() { return this.routeName; }
    }
    app.routes['ext.wiki.search'] = { path: '/wiki/search', component: DocumentSearch, resolverClass: SearchResolver };
  });
})();
module.exports = {};
