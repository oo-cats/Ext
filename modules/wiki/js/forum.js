(() => {
  'use strict';

  const registry = flarum.reg;
  const core = id => registry.get('core', id);
  const whenLoaded = (id, install) => registry.onLoad('core', id, module => install(module.default ?? module));
  const api = (path, options = {}, envelope = false) => app.request({
    url: app.forum.attribute('apiUrl') + '/ext/wiki' + path, background: true, ...options,
  }).then(response => envelope ? response : response.data);
  const composerWikiType = composer => {
    const type = window.ExtDocumentTypes.forComposer(composer);
    return type?.editorKey === 'wiki' ? type : null;
  };

  function categoryTag(category) {
    return m('span.ExtWiki-type', [m('i', { class: category?.icon || 'fas fa-book', 'aria-hidden': true }),
      category?.name ?? '未分类']);
  }

  function discussionLink(id, label) {
    return m(core('common/components/Link'), { href: app.route('discussion', { id }) }, label);
  }

  async function openWikiComposer(directory, categoryId) {
    await app.tagList?.load(['parent']);
    const category = directory.items.find(item => item.id === categoryId && item.canCreate);
    const root = directory.rootTagId ? app.store.getById('tags', directory.rootTagId) : null;
    if (!directory.canCreate || !root) {
      app.alerts.show({ type: 'warning' }, '没有可用的 Wiki 主标签。');
      return;
    }
    const component = await app.composer.load(() => registry.asyncModuleImport('flarum/forum/components/DiscussionComposer'), {});
    if (!component) return;
    const child = category ? app.store.getById('tags', category.id) : null;
    app.composer.fields.tags = child ? [root, child] : [root];
    return app.composer.show();
  }

  function previewSource(source) {
    const start = /^---[ \t]*\r?\n/.exec(source);
    if (!start) return source;
    const end = /^---[ \t]*(?:\r?\n|(?![\s\S]))/m.exec(source.slice(start[0].length));
    return end ? source.slice(start[0].length + end.index + end[0].length) : source;
  }

  window.ExtWikiPostPreview = composer => {
    const post = composer.body?.attrs.post;
    const content = composer.fields.content();
    if (post) {
      if (post.number() !== 1 || post.discussion()?.attribute('extDocumentType') !== 'wiki') return;
      const entry = post.discussion().id();
      return { entry, source: previewSource(content), wikiPreview: { entryId: entry, content } };
    }
    if (!composerWikiType(composer)) return;
    const tagIds = (composer.fields.tags ?? []).map(tag => tag.id());
    return { source: previewSource(content), wikiPreview: { content, tagIds, title: composer.fields.title() } };
  };

  function renderWikiComposer(component, render, args, preview = component.jumpToPreview) {
    const { className } = component.attrs;
    const originalPreview = component.jumpToPreview;
    component.attrs.className = className ? className + ' ExtWiki-composer' : 'ExtWiki-composer';
    component.jumpToPreview = preview;
    try {
      return render(...args);
    } finally {
      component.attrs.className = className;
      component.jumpToPreview = originalPreview;
    }
  }

  function installComposer(extend, override) {
    class WikiPreviewModal extends core('common/components/Modal') {
      className() { return 'ExtWiki-previewModal Modal--large'; }
      title() { return '预览'; }
      content() {
        return m('.Modal-body', m(core('forum/components/ComposerPostPreview'), {
          className: 'Post-body ExtWiki-draftPreview', composer: this.attrs.composer,
        }));
      }
    }

    extend(core('common/Model').prototype, 'save', function (promise, data) {
      if (!Number.isInteger(data?.extWikiExpectedRevision)) return;
      const entry = this.discussion().id();
      promise.then(() => document.dispatchEvent(new CustomEvent('ext:wiki-fields-saved', { detail: { entry } })), () => {});
    });
    whenLoaded('forum/components/EditPostComposer', Component => {
      extend(Component.prototype, 'oninit', function () {
        const post = this.attrs.post;
        if (post.number() === 1 && post.discussion()?.attribute('extDocumentType') === 'wiki') {
          this.extWikiExpectedRevision = post.discussion().attribute('extWikiRevision');
        }
      });
      extend(Component.prototype, 'data', function (data) {
        if (Number.isInteger(this.extWikiExpectedRevision)) data.extWikiExpectedRevision = this.extWikiExpectedRevision;
      });
      override(Component.prototype, 'view', function (original, ...args) {
        return Number.isInteger(this.extWikiExpectedRevision) ? renderWikiComposer(this, original, args) : original(...args);
      });
    });

    whenLoaded('forum/components/DiscussionComposer', Component => {
      override(Component.prototype, 'view', function (original, ...args) {
        if (!composerWikiType(this.composer)) return original(...args);
        return renderWikiComposer(this, original, args,
          this.jumpToPreview ?? (() => app.modal.show(WikiPreviewModal, { composer: this.composer })));
      });
    });
  }

  const maxFilters = 5;

  function filterParams({ q, categoryTagId, tags }) {
    const params = new URLSearchParams();
    if (q) params.set('q', q);
    if (categoryTagId) params.set('categoryTagId', categoryTagId);
    for (const tag of [...new Set(tags)].sort()) params.append('tags[]', tag);
    return params;
  }

  function routeFilters() {
    const params = new URLSearchParams(window.location.search);
    return {
      q: params.get('q') ?? '',
      categoryTagId: params.get('categoryTagId') ?? '',
      tags: [...new Set(params.getAll('tags[]'))],
    };
  }

  function installPage(extend) {
    const Page = core('common/components/Page');
    class WikiPage extends Page {
      oninit(vnode) {
        super.oninit(vnode);
        app.setTitle('Wiki');
        this.categories = [];
        this.labels = new Map();
        this.tagQuery = '';
        this.candidates = [];
        this.loadCategories();
        this.syncFilters();
      }

      onbeforeupdate(vnode, old) {
        this.syncFilters();
        return super.onbeforeupdate?.(vnode, old);
      }

      onremove(vnode) {
        this.entryRequest?.abort();
        this.closeTags();
        this.removed = true;
        super.onremove?.(vnode);
      }

      async loadCategories() {
        this.categoriesFailed = false;
        try {
          const directory = await api('/categories');
          this.directory = directory;
          this.categories = directory.items;
          this.canCreate = directory.canCreate;
        } catch {
          this.categoriesFailed = true;
        } finally {
          if (!this.removed) m.redraw();
        }
      }

      syncFilters() {
        const filters = routeFilters();
        const signature = filterParams(filters).toString();
        if (this.signature === signature) return;
        this.signature = signature;
        if (!this.filters || this.filters.q !== filters.q) this.query = filters.q;
        this.filters = filters;
        if (this.tagOpen) this.findTags();
        this.load();
      }

      go(changes) {
        const params = filterParams({ ...this.filters, ...changes }).toString();
        if (params === this.signature) return;
        m.route.set(app.route('ext.wiki') + (params ? '?' + params : ''));
      }

      async load(cursor = '') {
        this.entryRequest?.abort();
        const request = this.entryRequest = new AbortController();
        if (!cursor) {
          this.items = [];
          this.suggestions = [];
          this.cursor = '';
        }
        this.loading = true;
        this.retryCursor = null;
        const params = filterParams(this.filters);
        params.set('view', 'directory');
        if (cursor) params.set('cursor', cursor);
        try {
          const result = await window.ExtEditorCompletion.request(`/wiki/entries?${params}`, { signal: request.signal });
          if (!request.signal.aborted) {
            this.items = cursor ? [...this.items, ...result.data] : result.data;
            this.cursor = result.meta.nextCursor;
            if (!cursor) {
              this.suggestions = result.meta.suggestedTags ?? [];
              for (const [key, label] of Object.entries(result.meta.selectedLabels ?? {})) this.labels.set(key, label);
            }
          }
        } catch {
          if (!request.signal.aborted) this.retryCursor = cursor;
        } finally {
          if (!request.signal.aborted) {
            this.loading = false;
            m.redraw();
          }
        }
      }

      closeTags(restore = false) {
        clearTimeout(this.tagTimer);
        this.tagRequest?.abort();
        this.tagOpen = false;
        if (restore) requestAnimationFrame(() => (this.moreButton ?? this.queryInput)?.focus());
      }

      findTags(cursor = '', delay = 0) {
        clearTimeout(this.tagTimer);
        this.tagRequest?.abort();
        this.tagCursor = '';
        if (!cursor) this.candidates = [];
        this.tagError = null;
        this.tagLoading = true;
        const params = filterParams({ ...this.filters, q: '' });
        if (this.filters.q) params.set('entryQuery', this.filters.q);
        if (this.tagQuery.trim()) params.set('q', this.tagQuery.trim());
        if (cursor) params.set('cursor', cursor);
        const request = this.tagRequest = new AbortController();
        this.tagTimer = setTimeout(async () => {
          try {
            const { data, meta } = await window.ExtEditorCompletion.request(`/wiki/tag-suggestions?${params}`, { signal: request.signal });
            if (!request.signal.aborted) {
              this.candidates = cursor ? [...this.candidates, ...data] : data;
              this.tagCursor = meta.nextCursor;
            }
          } catch {
            if (!request.signal.aborted) this.tagError = cursor;
          } finally {
            if (!request.signal.aborted) {
              this.tagLoading = false;
              m.redraw();
            }
          }
        }, delay);
      }

      addTag(tag) {
        if (this.filters.tags.length >= maxFilters || this.filters.tags.includes(tag.key)) return;
        this.labels.set(tag.key, tag.label);
        const open = this.tagOpen;
        this.go({ tags: [...this.filters.tags, tag.key] });
        requestAnimationFrame(() => {
          const selected = Array.from(this.element.querySelectorAll('[data-wiki-selected]'))
            .find(button => button.dataset.wikiSelected === tag.key);
          (open && this.tagInput?.isConnected ? this.tagInput : selected)?.focus();
        });
      }

      chip(tag) {
        return m('button.Button.ExtWiki-tagChip[type=button]', {
          disabled: this.filters.tags.length >= maxFilters || this.filters.tags.includes(tag.key),
          onclick: () => this.addTag(tag),
        }, tag.label);
      }

      tagField() {
        if (this.filters.tags.length >= maxFilters || (!this.items.length && !this.tagOpen)) return null;
        return m('div.ExtWiki-tagBrowse', { onkeydown: event => {
          if (event.key === 'Escape' && this.tagOpen && !event.isComposing) this.closeTags(true);
        } }, [
          m('.ExtWiki-choiceRow', [
            this.suggestions.length ? m('span.ExtWiki-filterLabel', '标签') : null,
            ...this.suggestions.map(tag => this.chip(tag)),
            m('button.Button.Button--link[type=button]', {
              'aria-expanded': String(!!this.tagOpen), 'aria-controls': 'ExtWiki-tag-picker',
              oncreate: ({ dom }) => { this.moreButton = dom; },
              onremove: () => { this.moreButton = null; },
              onclick: () => {
                if (this.tagOpen) this.closeTags(true);
                else {
                  this.tagOpen = true;
                  this.findTags();
                  requestAnimationFrame(() => (this.tagInput?.isConnected ? this.tagInput : this.queryInput)?.focus());
                }
              },
            }, this.tagOpen ? '收起标签' : '更多标签'),
          ]),
          this.tagOpen ? m('#ExtWiki-tag-picker.ExtWiki-choicePanel', [
            m('input.FormControl[type=search]', {
              'aria-label': '查找 Wiki 标签', placeholder: '查找标签', value: this.tagQuery,
              oncreate: ({ dom }) => { this.tagInput = dom; },
              oninput: event => {
                this.tagQuery = event.target.value;
                if (!event.isComposing) this.findTags('', 180);
              },
              oncompositionend: () => this.findTags('', 180),
              onkeydown: event => { if (event.key === 'Enter' && !event.isComposing) event.preventDefault(); },
            }),
            m('.ExtWiki-choiceRow', this.candidates.map(tag => this.chip(tag))),
            this.tagLoading ? m('span[role=status]', '正在读取标签…') : null,
            this.tagError !== null ? m('button.Button[type=button]', { onclick: () => this.findTags(this.tagError) }, '标签读取失败，重试') : null,
            !this.tagLoading && this.tagError === null && !this.candidates.length ? m('span[role=status]', '没有匹配的标签。') : null,
            this.tagCursor ? m('button.Button[type=button]', { onclick: () => this.findTags(this.tagCursor) }, '加载更多标签') : null,
          ]) : null,
        ]);
      }

      view() {
        const { q, categoryTagId, tags } = this.filters;
        const filtered = q || categoryTagId || tags.length;
        return m('.ExtPage.ExtWiki-page.container', { oncreate: ({ dom }) => { this.element = dom; } }, [
          m('header.ExtPage-heading.ExtWiki-heading', [m('h1', 'Wiki'), this.canCreate ? m('button.Button.Button--primary', {
            onclick: () => openWikiComposer(this.directory, categoryTagId).catch(() =>
              app.alerts.show({ type: 'error' }, '无法打开 Wiki 编辑器，请重试。')),
          }, '新建条目') : null]),
          m('form.ExtWiki-search', { onsubmit: event => { event.preventDefault(); this.go({ q: this.query.trim() }); } }, [
            m('.ExtWiki-queryField', [
              m('label.ExtWiki-filterLabel[for=ExtWiki-query]', '标题或别名'),
              m('.ExtWiki-queryControls', [
                m('input.FormControl#ExtWiki-query[type=search]', {
                  'aria-label': '搜索 Wiki 条目', placeholder: '搜索 Wiki 条目', value: this.query,
                  oninput: event => { this.query = event.target.value; },
                  oncreate: ({ dom }) => { this.queryInput = dom; },
                }),
                m('button.Button[type=submit]', '搜索'),
              ]),
            ]),
          ]),
          this.categories.length ? (this.categories.length <= 4
            ? m('.ExtWiki-choiceRow', [
                m('span.ExtWiki-filterLabel', '分类'),
                ...[{ id: '', name: '全部' }, ...this.categories].map(({ id, name }) => m('button.Button[type=button]', {
                  className: id === categoryTagId ? 'Button--primary' : '',
                  'aria-pressed': String(id === categoryTagId), onclick: () => this.go({ categoryTagId: id }),
                }, name)),
              ])
            : m('label.ExtWiki-categoryField', [
                m('span.ExtWiki-filterLabel', '分类'),
                m('select.FormControl', { value: categoryTagId, onchange: event => this.go({ categoryTagId: event.target.value }) }, [
                  m('option', { value: '' }, '全部分类'),
                  ...this.categories.map(({ id, name }) => m('option', { value: id }, name)),
                ]),
              ])) : null,
          this.categoriesFailed ? m('p[role=status]', ['分类读取失败。', m('button.Button.Button--link[type=button]', {
            onclick: () => this.loadCategories(),
          }, '重试')]) : null,
          tags.length ? m('ul.ExtWiki-tags.ExtWiki-selectedTags', { 'aria-label': '已选标签' }, tags.map(key => {
            const label = this.labels.get(key) ?? key;
            return m('li', { key: 'tag:' + key }, m('button.Button.ExtWiki-tagChip[type=button]', {
              'aria-label': '移除标签 ' + label, 'data-wiki-selected': key,
              onclick: () => {
                this.go({ tags: tags.filter(tag => tag !== key) });
                requestAnimationFrame(() => (this.tagInput?.isConnected ? this.tagInput : this.queryInput)?.focus());
              },
            }, [m('span', label), m('i.fas.fa-times', { 'aria-hidden': 'true' })]));
          }).concat(tags.length > 1 ? [m('li', { key: 'action:clear' }, m('button.Button.Button--link[type=button]', {
            onclick: () => this.go({ tags: [] }),
          }, '清空标签'))] : [])) : null,
          this.tagField(),
          m('section', { 'aria-label': 'Wiki 条目列表', 'aria-busy': String(this.loading) }, [
            this.items.length ? m('ul.ExtWiki-directory', this.items.map(item => m('li', { key: item.id }, [
              categoryTag(item.category), discussionLink(item.id, item.title),
              m('.ExtWiki-directoryTags', item.tags.map(tag => this.chip(tag))),
            ]))) : null,
            this.loading ? m('p.ExtWiki-note[role=status]', '正在加载 Wiki…') : null,
            this.retryCursor !== null ? m('p[role=alert]', ['加载失败。', m('button.Button.Button--link[type=button]', {
              onclick: () => this.load(this.retryCursor),
            }, '重试')]) : null,
            !this.loading && this.retryCursor === null && !this.items.length ? m('p.ExtWiki-note[role=status]', [
              filtered ? '没有符合当前条件的条目。' : '还没有 Wiki 条目。',
              filtered ? m('button.Button.Button--link[type=button]', {
                onclick: () => { this.query = ''; this.go({ q: '', categoryTagId: '', tags: [] }); },
              }, '清除筛选') : null,
            ]) : null,
            this.cursor && !this.loading && this.retryCursor === null ? m('button.Button[type=button]', {
              onclick: () => this.load(this.cursor),
            }, '加载更多') : null,
          ]),
        ]);
      }
    }

    class WikiPageResolver extends core('common/resolvers/DefaultResolver') {
      makeKey() { return this.routeName; }
    }

    app.routes['ext.wiki'] = { path: '/wiki', component: WikiPage, resolverClass: WikiPageResolver };
    whenLoaded('forum/components/HeaderPrimary', Component => {
      extend(Component.prototype, 'items', function (items) {
        if (!app.forum.attribute('extWikiDirectory')) return;
        items.add('ext-wiki', m(core('common/components/LinkButton'), {
          className: 'Button Button--link', href: app.route('ext.wiki'), icon: 'fas fa-book',
        }, 'Wiki'), 6);
      });
    });
    whenLoaded('forum/components/IndexPage', Component => {
      extend(Component.prototype, 'sidebarItems', function (items) {
        if (!app.forum.attribute('extWikiDirectory')) return;
        items.add('ext-wiki', m(core('common/components/Link'), {
          className: 'Button Button--link', href: app.route('ext.wiki'),
        }, 'Wiki'));
      });
    });
  }

  app.initializers.add('local-ext-wiki', () => {
    const { extend, override } = core('common/extend');
    installComposer(extend, override);
    installPage(extend);
    whenLoaded('forum/components/DiscussionHero', Component => {
      override(Component.prototype, 'className', function (original) {
        const name = original();
        return this.attrs.discussion.attribute('extDocumentType') === 'wiki' ? name + ' ExtWiki-discussionHero' : name;
      });
    });
    whenLoaded('forum/components/DiscussionPage', Component => {
      override(Component.prototype, 'positionChanged', function (original, start, end) {
        if (this.discussion) {
          const address = app.route('discussion', { id: this.discussion.id() });
          const path = window.location.pathname;
          // A scroll from the outgoing page must not restore its URL after a link was clicked.
          if (path !== address && !path.startsWith(`${address}-`) && !path.startsWith(`${address}/`)) return;
        }
        return original(start, end);
      });
      extend(Component.prototype, 'show', function (_, discussion) {
        const stream = this.stream;
        if (discussion.attribute('extDocumentType') !== 'wiki' || !stream?.loadPromise) return;
        // Flarum can redraw before committing the loaded discussion during an in-app jump.
        stream.loadPromise.then(() => setTimeout(() => {
          if (app.current.get('stream') === stream) m.redraw.sync();
        }, 0));
      });
    });
  });
})();

module.exports = {};
