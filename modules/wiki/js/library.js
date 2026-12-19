(() => {
  'use strict';
  const reg = flarum.reg;
  const { api, notifyError, notifySuccess, createPagedList, button } = window.ExtCommunity;
  const request = (path, method = 'GET', body) => api('/wiki' + path, method, body, { showError: () => false });
  const followUrl = id => '/entries/' + id + '/follow';
  const statuses = { planned: '计划中', watching: '进行中', completed: '已完成', paused: '搁置', dropped: '抛弃' };
  const filters = { all: '全部', favorite: '喜爱', rated: '已评分', following: '关注中', unread: '有更新', ...statuses };
  const controls = {
    watch: { ...statuses, planned: '想看', watching: '在看', completed: '看过' },
    play: { ...statuses, planned: '想玩', watching: '在玩', completed: '玩过' },
  };
  const grades = { '': '未评分' };
  const periods = { '': '全部时间', 7: '近 7 天更新', 30: '近 30 天更新', 365: '近一年更新' };
  for (let n = 1; n <= 10; n++) grades[n] = n + ' 分';
  const owner = () => app.session.user?.id();
  const diff = item => app.route('ext.wiki.history', { entry: item.id, revision: item.revisionId, from: item.readRevisionId });
  function choose(label, value, options, change, disabled = false) {
    // Numeric category IDs sort before the empty key. Keep the default option stable as categories arrive.
    const choices = [];
    const option = key => m('option', { key, value: key }, options[key]);
    if (Object.hasOwn(options, '')) choices.push(option(''));
    for (const key of Object.keys(options)) if (key) choices.push(option(key));
    return m('select.FormControl', {
      'aria-label': label, value: value ?? '', disabled, onchange: e => change(e.target.value),
    }, choices);
  }

  function episode(state, disabled, save) {
    if (!state.episodes) return null;
    return m('label.ExtLibrary-episode', ['第', m('input.FormControl[type=number]', {
      min: 1, max: state.episodes, step: 1, value: state.episode ?? '', disabled, 'aria-label': '观看进度',
      onkeydown: e => { if (e.key === 'Enter' && !e.isComposing) e.target.blur(); },
      onchange: e => {
        const input = e.target;
        if (!input.validity.valid) {
          input.value = state.episode ?? '';
          notifyError('请填写 1 到 ' + state.episodes + ' 的整数，或留空清除。');
          return;
        }
        const next = input.value === '' ? null : Number(input.value);
        if (next !== state.episode) save(next);
      },
    }), ' / ' + state.episodes + ' 集']);
  }

  // The header owns one response. Each first-post component may consume its part once.
  let current;
  function openContext(id) {
    const context = current = {
      id: String(id), user: app.session.user, fields: new Set(['follow', 'collection']),
      data: request('/entries/' + id + '/context').then(response => response.data),
      close() { if (current === context) current = null; },
    };
    return context;
  }
  function initial(id, field) {
    if (current?.id !== String(id) || current.user !== app.session.user || !current.fields.delete(field)) return;
    return current.data.then(data => data[field]);
  }

  const Follow = {
    oninit({ state, attrs }) {
      state.id = attrs.entryId;
      state.owner = owner();
      update(state, 'GET');
    },
    onremove({ state }) { state.removed = true; },
    view({ state }) {
      if (!state.value && !state.failed) return null;
      const follows = state.value?.following;
      return m('button.Button[type=button]', {
        disabled: state.busy, 'aria-pressed': String(!!follows),
        onclick: () => update(state, state.failed ? 'GET' : follows ? 'DELETE' : 'PUT'),
        title: state.failed ? '重试' : follows ? '取消关注' : '只在正式发布新版本时提醒',
      }, state.failed ? '重新读取关注' : follows ? '已关注' : '关注更新');
    },
  };
  async function update(state, method) {
    if (state.busy) return;
    state.busy = true;
    try {
      const value = method === 'GET'
        ? await (initial(state.id, 'follow') ?? request('/entries/' + state.id + '/context').then(response => response.data.follow))
        : (await request(followUrl(state.id), method)).data;
      if (state.removed || state.owner !== owner()) return;
      state.value = value;
      state.failed = false;
      if (method !== 'GET') notifySuccess(state.value.following ? '已关注文档更新。' : '已取消关注。');
    } catch {
      if (method === 'GET') state.failed = true;
      else if (!state.removed) notifyError('关注状态未能更新，请重试。');
    } finally {
      state.busy = false;
      if (!state.removed) m.redraw();
    }
  }
  const MarkRead = {
    view({ attrs, state }) {
      if (state.seen === attrs.revision) return m('span[role=status]', '已读');
      return button('标为已读', async () => {
        if (state.busy) return;
        state.busy = true;
        try {
          await request(followUrl(attrs.entryId), 'PATCH', { revisionId: String(attrs.revision) });
          state.seen = attrs.revision;
        } catch (error) {
          notifyError(error?.status === 409 ? '文档已有更新，请到条目与关注查看。' : '请检查是否仍在关注这篇文档。');
        } finally {
          state.busy = false;
          m.redraw();
        }
      }, state.busy);
    },
  };

  const base = 'ext.wiki.library';
  const libraryUrl = criteria => app.route(base, criteria);
  let lastVisit;
  function url() {
    if (lastVisit?.user !== app.session.user) lastVisit = null;
    return lastVisit?.url ?? libraryUrl({});
  }
  window.ExtWikiLibrary = { Follow, episode, MarkRead, url, openContext, initial };

  function matches(item, { filter, score }) {
    if (score && Number(score) !== item.score) return false;
    switch (filter) {
      case 'favorite': return item.collection.favorite;
      case 'rated': return item.score != null;
      case 'following': return item.following;
      case 'unread': return item.unread;
      case undefined: return item.collection.hasRecord || item.score != null || item.following;
      default: return item.collection.status === filter;
    }
  }

  function criteriaOf(values) {
    const criteria = {};
    for (const key of ['filter', 'categoryTagId', 'score', 'days', 'q']) {
      const value = values[key]?.trim();
      if (value && !(key === 'filter' && value === 'all')) criteria[key] = value;
    }
    return criteria;
  }

  app.initializers.add('local-ext-wiki-library', () => {
    const Page = reg.get('core', 'common/components/Page');
    const Link = reg.get('core', 'common/components/Link');
    const link = (href, text, className, icon) => m(Link, { href, className, title: icon ? text : undefined, 'aria-label': icon ? text : undefined },
      icon ? [m('i.fas.fa-' + icon, { 'aria-hidden': 'true' }), m('span', text)] : text);

    class Library extends Page {
      oninit(vnode) {
        super.oninit(vnode);
        app.setTitle('条目与关注 · 书签与收藏');
        this.sync();
      }
      onbeforeupdate(vnode, old) {
        this.sync();
        return super.onbeforeupdate?.(vnode, old);
      }
      onremove(vnode) {
        this.removed = true;
        super.onremove?.(vnode);
      }
      current() { return !this.removed && this.user === app.session.user; }

      sync() {
        const user = app.session.user;
        const switched = this.pending && this.user !== user;
        if (!this.pending || switched) {
          this.user = user;
          this.pending = new Set();
          this.refresh = false;
          this.categories = {};
          this.page = this.criteria = null;
          this.term = '';
          this.route = null;
          if (switched) {
            lastVisit = null;
            if (window.location.search) m.route.set(libraryUrl({}), {}, { replace: true });
          }
          if (user) this.loadCategories();
        }
        const route = switched ? '' : window.location.search;
        if (!user || this.route === route) return;
        this.route = route;
        const params = new URLSearchParams(route);
        this.criteria = criteriaOf(Object.fromEntries(params));
        lastVisit = { user, url: libraryUrl(this.criteria) };
        this.term = this.criteria.q ?? '';
        this.load();
      }

      async loadCategories() {
        const user = this.user;
        try {
          const { data } = await request('/categories');
          if (!this.current() || user !== this.user) return;
          this.categories = Object.fromEntries(data.items.map(item => [item.id, item.name]));
          m.redraw();
        } catch {
          if (this.current() && user === this.user) notifyError('分类读取失败，仍可按记录筛选。');
        }
      }

      submit(changes) {
        if (this.composing) return;
        const to = libraryUrl(criteriaOf({ ...this.criteria, q: this.term, ...changes }));
        if (to !== libraryUrl(this.criteria)) m.route.set(to);
      }

      load() {
        const criteria = this.criteria;
        const page = createPagedList(cursor => request('/library?' + new URLSearchParams({
          ...criteria, ...(cursor ? { cursor } : {}),
        })), () => this.current() && this.page === page);
        this.page = page;
        page.load().then(m.redraw);
      }

      restoreFocus(control, page) {
        const row = control.closest('.ExtLibrary-row');
        const next = row.nextElementSibling;
        const prev = row.previousElementSibling;
        const form = row.closest('.ExtLibrary').querySelector('.ExtLibrary-search');
        requestAnimationFrame(() => {
          if (!this.current() || page !== this.page || document.activeElement !== document.body) return;
          if (control.isConnected && !control.disabled) return control.focus({ preventScroll: true });
          const target = [row, next, prev].find(el => el?.isConnected);
          (target?.querySelector('.ExtLibrary-title a') ?? form.querySelector('select')).focus();
        });
      }

      async change(item, action, value) {
        const { page, pending } = this;
        if (!page || page.busy || pending.has(item.id) || page.find(item.id) !== item) return;
        const control = document.activeElement;
        const focused = control?.closest('.ExtLibrary-row')?.dataset.entry === item.id;
        pending.add(item.id);
        const method = action === 'rating' ? 'PUT' : action === 'follow' && !value ? (item.following ? 'DELETE' : 'PUT') : 'PATCH';
        try {
          const { data } = await request('/entries/' + item.id + '/' + action, method, value);
          if (!this.current() || pending !== this.pending) return;
          if (page !== this.page) {
            // Another query may have read this entry before the mutation committed.
            this.refresh = true;
          } else {
            if (action === 'rating') item.score = data.myScore;
            else if (action === 'follow') Object.assign(item, data);
            else item.collection = data;
            if (!matches(item, this.criteria)) page.replace(page.items.filter(row => row.id !== item.id));
          }
          notifySuccess('已更新。');
        } catch (error) {
          if (!this.current() || pending !== this.pending) return;
          const changed = error?.response?.errors?.[0]?.code === 'revision_changed';
          const unavailable = [401, 403, 404].includes(Number(error?.status));
          if (changed || unavailable) this.refresh = true;
          if (unavailable) this.page = null;
          notifyError(changed ? '文档已有更新，请重新查看差异。' : unavailable ? '条目已不可用，正在刷新列表。' : '更新失败，请重试。');
        } finally {
          pending.delete(item.id);
          if (this.current() && pending === this.pending) {
            if (!pending.size) {
              if (this.refresh) {
                this.refresh = false;
                this.load();
              } else if (this.page === page && !page.items.length && page.nextCursor) {
                page.load(page.nextCursor).then(m.redraw);
              }
            }
            m.redraw();
            if (focused && page === this.page && control.isConnected) this.restoreFocus(control, page);
          }
        }
      }

      row(item) {
        const c = item.collection;
        const wiki = item.type === 'wiki';
        const busy = this.page.busy || this.pending.has(item.id);
        const save = value => this.change(item, 'collection', value);
        return m('li.ExtLibrary-row', { key: item.id, 'data-entry': item.id }, [
          m('.ExtLibrary-title.ExtSaved-title', [
            link(app.route('discussion', { id: item.id }), item.title),
            m('small', [item.category?.name ?? (wiki ? 'Wiki' : '共编文章'), ' · 更新于 ', window.ExtCommunity.savedDate(item.updated)]),
          ]),
          item.unread && m('.ExtLibrary-updates', [
            link(diff(item), '查看差异', 'Button Button--link'),
            m('button.Button.Button--link.ExtLibrary-read[type=button]', {
              disabled: busy, 'aria-label': '标为已读', title: '标为已读',
              onclick: () => this.change(item, 'follow', { revisionId: item.revisionId }),
            }, [m('i.fas.fa-check', { 'aria-hidden': 'true' }), m('span', '标为已读')]),
          ]),
          m('.ExtLibrary-controls', [
            wiki && (c.kind || c.hasPreviousStatus) && m('.ExtLibrary-progress', [
              c.kind && choose('个人状态', c.status, { '': '未记录', ...controls[c.kind] }, status => save({ status: status || null }), busy),
              c.hasPreviousStatus && button('清除旧状态', () => save({ status: null }), busy),
              episode(c, busy, episode => save({ episode })),
            ]),
            wiki && m('.ExtLibrary-rating', [
              choose('我的评分', item.score, grades, score => this.change(item, 'rating', { score: score ? Number(score) : null }), busy),
              (c.enabled || c.favorite) && m('button.Button.Button--icon[type=button]', {
                title: c.favorite ? '取消喜爱' : '喜爱', 'aria-label': '喜爱 ' + item.title, 'aria-pressed': String(c.favorite),
                disabled: busy, onclick: () => save({ favorite: !c.favorite }),
              }, m('i', { className: (c.favorite ? 'fas' : 'far') + ' fa-heart', 'aria-hidden': 'true' })),
            ]),
            m('button.Button.ExtLibrary-follow[type=button]', {
              disabled: busy, onclick: () => this.change(item, 'follow'),
            }, item.following ? '取消关注' : '关注更新'),
          ]),
        ]);
      }

      searchForm() {
        const { filter, categoryTagId, score, days } = this.criteria;
        const options = { '': '全部分类', ...this.categories };
        if (categoryTagId && !Object.hasOwn(options, categoryTagId)) options[categoryTagId] = '已选分类';
        return m('form.ExtLibrary-search', { onsubmit: e => { e.preventDefault(); this.submit(); } }, [
          choose('记录筛选', filter ?? 'all', filters, filter => this.submit({ filter })),
          choose('分类', categoryTagId, options, categoryTagId => this.submit({ categoryTagId })),
          choose('本人评分', score, { ...grades, '': '全部评分' }, score => this.submit({ score })),
          choose('文档更新时间', days, periods, days => this.submit({ days })),
          m('.ExtLibrary-query', [
            m('input.FormControl[type=search]', { placeholder: '搜索标题', 'aria-label': '搜索标题', value: this.term,
              oncompositionstart: () => { this.composing = true; },
              oncompositionend: e => { this.composing = false; this.term = e.target.value; },
              oninput: e => { this.term = e.target.value; }, maxlength: 200 }),
            m('button.Button.Button--primary[type=submit]', '查询'),
          ]),
        ]);
      }

      results() {
        const p = this.page;
        const filtered = Object.keys(this.criteria).length > 0;
        if (!p) return m('p[role=status]', '正在刷新…');
        const status = Number(p.failure?.error?.status);
        if ([401, 403, 404].includes(status)) return m('p[role=status]', '目前无法查看此列表。');
        if (status === 422) return m('.ExtLibrary-empty.ExtSaved-empty', ['筛选条件已失效。', button('重置', () => m.route.set(libraryUrl({})))]);
        return [
          m('ul.ExtLibrary-list.ExtSaved-list', (p.items ?? []).map(item => this.row(item))),
          p.busy ? m('p[role=status]', '正在加载…')
            : p.failure ? button('重试', () => p.retry().then(m.redraw), !!this.pending.size)
              : p.nextCursor ? button('加载更多', () => p.load(p.nextCursor).then(m.redraw), !!this.pending.size)
                : !p.items?.length && m('.ExtLibrary-empty.ExtSaved-empty', [
                    m('span[role=status]', filtered ? '没有符合条件的条目。' : '还没有收藏、评分或关注的条目。'),
                    filtered && button('清除筛选', () => m.route.set(libraryUrl({}))),
                  ]),
        ];
      }

      view() {
        return m('.container.ExtPage.ExtSaved.ExtLibrary', [
          window.ExtCommunity.savedHeader(base, [
            link(app.route('ext.wiki.search', { from: 'library' }), '搜正文', 'Button Button--link', 'search'),
            link(app.route('ext.wiki'), 'Wiki 目录', 'Button Button--link', 'book'),
          ]),
          this.current() && this.user ? [this.searchForm(), this.results()] : window.ExtCommunity.savedLogin(),
        ]);
      }
    }

    class LibraryResolver extends reg.get('core', 'common/resolvers/DefaultResolver') {
      makeKey() { return this.routeName; }
    }
    app.routes[base] = { path: '/wiki/library', component: Library, resolverClass: LibraryResolver };
  });
})();
module.exports = {};
