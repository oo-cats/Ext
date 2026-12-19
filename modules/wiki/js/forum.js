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

  function filterRow(label, choices) {
    const row = m('.ExtWiki-choiceRow', choices);
    return label ? m('.ExtWiki-filterRow', [m('span.ExtWiki-filterLabel', label), row]) : row;
  }

  async function openWikiComposer(directory, categoryId) {
    const intent = window.ExtDrafts?.beginSwitch();
    await app.tagList?.load(['parent']);
    if (intent && !intent.current()) return;
    const category = directory.items.find(item => item.id === categoryId && item.canCreate);
    const rootId = category?.parentId ?? directory.roots.find(item => item.canCreate)?.id;
    const root = rootId ? app.store.getById('tags', rootId) : null;
    if (!directory.canCreate || !root) {
      app.alerts.show({ type: 'warning' }, '没有可用的 Wiki 主标签。');
      return;
    }
    const component = await app.composer.load(() => registry.asyncModuleImport('flarum/forum/components/DiscussionComposer'), { extDraftIntent: intent });
    if (!component) return;
    const child = category ? app.store.getById('tags', category.id) : null;
    app.composer.fields.tags = child ? [root, child] : [root];
    return app.composer.show();
  }

  function previewSource(source) {
    const start = window.ExtWikiBodyStart(source);
    return start > source.length ? source : source.slice(start);
  }

  window.ExtWikiPostPreview = composer => {
    if (composerWikiType(composer)?.typeKey === 'article') return;
    const post = composer.body?.attrs.post;
    const content = composer.fields.content();
    if (post) {
      if (post.number() !== 1 || post.discussion()?.attribute('extDocumentType') !== 'wiki') return;
      const entry = post.discussion().id();
      return { entry, source: previewSource(content), wikiPreview: { entryId: entry, content } };
    }
    const proposal = composer.fields.extWikiProposal;
    if (composerWikiType(composer)?.typeKey !== 'wiki') return;
    const tagIds = (composer.fields.tags ?? []).map(tag => tag.id());
    const sample = window.ExtWikiBangumiSample?.(composer);
    return { entry: proposal?.entryId, source: previewSource(content), wikiPreview: {
      content, tagIds, title: composer.fields.title(), ...(sample && { title: sample.title, draftPatch: sample.draftPatch }), ...(proposal?.entryId ? { entryId: proposal.entryId } : {}),
      ...(proposal?.id && !proposal.entryId && { proposalId: proposal.id, expectedCandidateId: proposal.expectedCandidateId }),
    } };
  };

  const wikiHint = '输入正文，点「＋」插入链接或组件';
  function renderWikiComposer(component, render, args, preview = component.jumpToPreview) {
    const { className, submitLabel, titlePlaceholder, placeholder } = component.attrs;
    component.attrs.titlePlaceholder = composerWikiType(component.composer)?.typeKey === 'article' ? '文章标题' : '条目标题';
    component.attrs.placeholder = wikiHint;
    component.attrs.submitLabel = component.composer.fields.extWikiProposal?.id ? '更新提案' : '提交修订提案';
    const originalPreview = component.jumpToPreview;
    component.attrs.className = className ? className + ' ExtWiki-composer' : 'ExtWiki-composer';
    component.jumpToPreview = preview;
    try {
      return render(...args);
    } finally {
      component.attrs.className = className;
      component.attrs.submitLabel = submitLabel;
      component.attrs.titlePlaceholder = titlePlaceholder;
      component.attrs.placeholder = placeholder;
      component.jumpToPreview = originalPreview;
    }
  }

  function summaryField(fields) {
    return m('input.FormControl.ExtWiki-summary[type=text]', {
      maxlength: 160, placeholder: '修改说明（可选）', 'aria-label': '修改说明',
      value: fields.extReviewSummary || '', oninput: e => { fields.extReviewSummary = e.target.value; },
    });
  }

  function installComposer(extend, override) {
    whenLoaded('common/components/TextEditor', Component => {
      extend(Component.prototype, 'toolbarItems', function (items) {
        const composer = this.attrs.composer;
        if (composer && !composer.extTemplateType && app.session.user && composerWikiType(composer)) {
          items.add('ext-wiki-byline', m(window.ExtWikiBylines.Menu, { composer }), -11);
        }
      });
    });

    whenLoaded('forum/components/EditPostComposer', Component => {
      extend(Component.prototype, 'oninit', function () {
        const post = this.attrs.post;
        if (post.number() === 1 && ['wiki', 'article'].includes(post.discussion()?.attribute('extDocumentType'))) {
          this.extWikiExpectedRevision = post.discussion().attribute('extWikiRevision');
          this.extWikiBaseRevisionId = post.discussion().attribute('extWikiBaseRevisionId') ?? null;
          this.composer.fields.extWikiBaseRevisionId = this.extWikiBaseRevisionId;
        }
      });
      extend(Component.prototype, 'oncreate', function () {
        if (Number.isInteger(this.extWikiExpectedRevision) && !this.attrs.extDraftId) {
          window.ExtBibliography.ready(this.composer).catch(() => {}); // Retried on demand.
        }
      });
      override(Component.prototype, 'hasChanges', function (original) {
        const fields = this.composer.fields;
        return (fields.extReviewSummary || '') !== (fields.extInitialReviewSummary || '') || window.ExtWikiBylines.dirty(this.composer) || window.ExtBibliography.dirty(this.composer) || original();
      });
      override(Component.prototype, 'onsubmit', function (original, ...args) {
        return Number.isInteger(this.extWikiExpectedRevision) ? window.ExtWikiReviews.submit(this) : original(...args);
      });
      extend(Component.prototype, 'headerItems', function (items) {
        if (Number.isInteger(this.extWikiExpectedRevision)) items.add('ext-review-summary', summaryField(this.composer.fields), -20);
      });
      override(Component.prototype, 'view', function (original, ...args) {
        return Number.isInteger(this.extWikiExpectedRevision) ? renderWikiComposer(this, original, args) : original(...args);
      });
    });

    whenLoaded('forum/components/DiscussionComposer', Component => {
      extend(Component.prototype, 'oninit', function () {
        if (!this.attrs.extWikiProposal) return;
        const { fields } = this.composer;
        fields.extWikiProposal = this.attrs.extWikiProposal;
        // Set all initial fields before the first toolbar snapshot. The editor
        // may already accept input by the time editorReady() resolves.
        if (!this.attrs.extWikiInitial) return;
        const { snapshot, tags, summary, conflictDraft, bylineReason } = this.attrs.extWikiInitial;
        fields.title(snapshot.title);
        fields.tags = tags;
        fields.extInitialReviewSummary = fields.extReviewSummary = summary || '';
        if (conflictDraft || bylineReason) fields.extWikiBylines = { bylineReason, conflictDraft };
        window.ExtBibliography.load(this.composer, snapshot);
      });
      override(Component.prototype, 'hasChanges', function (original) {
        const fields = this.composer.fields;
        return (fields.extReviewSummary || '') !== (fields.extInitialReviewSummary || '') || window.ExtWikiBylines.dirty(this.composer) || window.ExtBibliography.dirty(this.composer) || original();
      });
      const proposing = component => !!window.ExtWikiReviews.inspectEditor(component) || !!composerWikiType(component.composer);
      extend(Component.prototype, 'headerItems', function (items) {
        if (!proposing(this)) return;
        items.add('ext-review-summary', summaryField(this.composer.fields), -20);
        const editing = window.ExtWikiReviews.inspectEditor(this);
        const label = composerWikiType(this.composer)?.typeKey === 'article' ? '新建共编文章' : '新建 Wiki 条目';
        const target = editing?.id ? '更新提案 #' + editing.id : '建议修改';
        items.setContent('title', m('h3', editing ? target + (editing.baseRevisionId ? ' · 基于 #' + editing.baseRevisionId : '') : label));
      });
      override(Component.prototype, 'onsubmit', function (original, ...args) {
        return proposing(this) ? window.ExtWikiReviews.submit(this) : original(...args);
      });
      override(Component.prototype, 'view', function (original, ...args) {
        if (!proposing(this)) return original(...args);
        return renderWikiComposer(this, original, args,
          this.jumpToPreview ?? (() => window.ExtCommunity.previewPost(this.composer)));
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

  function poster(item) {
    return m('span.ExtWiki-poster', { 'aria-hidden': true, 'data-color': Number(item.id) % 5 }, [
      m('i', { className: item.category?.icon || 'fas fa-book-open' }),
      m('span', Array.from(item.title.replace(/^[「『《【\s]+/u, '')).slice(0, 2).join('')),
      item.image?.src && m('img', {
        src: item.image.src, alt: '', loading: 'lazy', decoding: 'async',
        onerror: event => { event.currentTarget.hidden = true; },
      }),
    ]);
  }

  // No extra work on narrow layouts until the selection is near the viewport.
  class WikiSelection {
    oncreate({ dom }) {
      if (!window.IntersectionObserver) return this.load();
      this.observer = new IntersectionObserver(([entry]) => {
        if (!entry.isIntersecting) return;
        this.observer.disconnect();
        this.load();
      }, { rootMargin: '160px' });
      this.observer.observe(dom);
    }

    onremove() {
      this.observer?.disconnect();
      this.request?.abort();
    }

    async load() {
      const { signal } = this.request = new AbortController();
      this.failed = false;
      try {
        const result = await window.ExtEditorCompletion.request('/wiki/entries?view=covers&limit=6', { signal });
        if (signal.aborted) return;
        this.entries = result.data;
        this.tags = result.meta.suggestedTags;
      } catch {
        if (!signal.aborted) this.failed = true;
      } finally {
        if (!signal.aborted) m.redraw();
      }
    }

    view() {
      const Link = core('common/components/Link');
      const wiki = app.route('ext.wiki');
      return m('aside.ExtWiki-selection', [
        m('section', [
          m('header', [
            m('h2', [m('i.fas.fa-book-open[aria-hidden=true]'), 'Wiki 选读']),
            m(Link, { href: wiki }, '全部 ›'),
          ]),
          this.failed ? m('button.Button[type=button]', { onclick: () => this.load() }, '重新加载')
            : !this.entries ? m(core('common/components/LoadingIndicator'))
            : this.entries.length ? m('.ExtWiki-picks', this.entries.map(item =>
              discussionLink(item.id, [poster(item), m('strong', item.title)])))
            : m('p.ExtWiki-note', '暂无可见条目'),
          m(Link, { href: app.route('ext.wiki.publications'), className: 'Button Button--block' }, '浏览刊物'),
        ]),
        this.tags?.length > 0 && m('section', [
          m('h2', [m('i.fas.fa-tag[aria-hidden=true]'), 'Wiki 标签']),
          m('.ExtWiki-choiceRow', this.tags.map(tag => m(Link, {
            href: wiki + '?' + filterParams({ tags: [tag.key] }), className: 'Button ExtWiki-tagChip',
          }, tag.label))),
        ]),
      ]);
    }
  }

  function installPage(extend, override) {
    const Page = core('common/components/Page');
    class WikiPage extends Page {
      oninit(vnode) {
        super.oninit(vnode);
        app.setTitle('Wiki');
        this.layoutKey = 'ext.wiki.layout:' + app.forum.attribute('basePath');
        this.covers = true;
        try { this.covers = localStorage.getItem(this.layoutKey) !== 'list'; } catch { /* Keep the default view. */ }
        this.categories = [];
        this.labels = new Map();
        this.searchScope = 'titles';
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

      submitSearch(event) {
        event.preventDefault();
        if (this.composing) return;
        const q = this.query.trim();
        if (this.searchScope === 'body') {
          const { categoryTagId: tagId, tags } = this.filters;
          const url = app.route('ext.wiki') + (this.signature ? '?' + this.signature : '');
          window.ExtWikiSearch.directory = { user: app.session.user, url, scroll: window.scrollY };
          m.route.set(window.ExtWikiSearch.url({ from: 'wiki', type: 'wiki', q, tagId, tags }));
        } else if (Array.from(q).length > 80) {
          window.ExtCommunity.notifyError('标题或别名最多搜索 80 个字符。');
        } else {
          this.go({ q });
        }
      }

      async load(cursor = '') {
        this.entryRequest?.abort();
        const request = this.entryRequest = new AbortController();
        if (!cursor) {
          this.includeImages = this.covers;
          this.items = [];
          this.suggestions = [];
          this.cursor = '';
        }
        this.loading = true;
        this.retryCursor = null;
        const params = filterParams(this.filters);
        params.set('view', this.includeImages ? 'covers' : 'directory');
        if (cursor) params.set('cursor', cursor);
        try {
          const result = await window.ExtEditorCompletion.request(`/wiki/entries?${params}`, { signal: request.signal });
          if (!request.signal.aborted) {
            this.items = cursor ? [...this.items, ...result.data] : result.data;
            this.cursor = result.meta.nextCursor;
            if (!cursor) {
              this.suggestions = result.meta.suggestedTags ?? [];
              for (const [key, label] of Object.entries(result.meta.selectedLabels ?? {})) this.labels.set(key, label);
              const prior = window.ExtWikiSearch.directory;
              if (prior) {
                window.ExtWikiSearch.directory = null;
                const url = app.route('ext.wiki') + (this.signature ? '?' + this.signature : '');
                if (prior.user === app.session.user && url === prior.url) {
                  m.redraw();
                  requestAnimationFrame(() => { if (!request.signal.aborted) window.scrollTo(0, prior.scroll); });
                }
              }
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

      layoutToggle() {
        const label = this.covers ? '切换为列表' : '切换为封面';
        return m('button.Button.Button--icon[type=button]', {
          title: label, 'aria-label': label,
          onclick: () => {
            this.covers = !this.covers;
            try { localStorage.setItem(this.layoutKey, this.covers ? 'covers' : 'list'); } catch {
              app.alerts.show({ type: 'warning' }, '浏览器未允许保存目录视图，本次选择仅在当前页面有效。');
            }
            if (this.covers && !this.includeImages) this.load();
          },
        }, m('i.fas', { className: this.covers ? 'fa-list' : 'fa-th-large', 'aria-hidden': true }));
      }

      entry(item) {
        const title = this.covers ? [
          poster(item),
          m('strong', item.title),
        ] : item.title;
        return m('li', { key: item.id }, [
          categoryTag(item.category), discussionLink(item.id, title),
          item.tags.length > 0 && m('.ExtWiki-directoryTags', item.tags.map(tag => this.chip(tag))),
        ]);
      }

      tagField() {
        if (this.filters.tags.length >= maxFilters || (!this.items.length && !this.tagOpen)) return null;
        return m('div.ExtWiki-tagBrowse', { onkeydown: event => {
          if (event.key === 'Escape' && this.tagOpen && !event.isComposing) this.closeTags(true);
        } }, [
          filterRow(this.suggestions.length ? '标签' : '', [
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
          m('header.ExtPage-heading.ExtWiki-heading', [
            m('h1', 'Wiki'),
            m('.ExtWiki-headingActions', [
              app.session.user && m(core('common/components/LinkButton'), {
                className: 'Button Button--link', href: app.route('ext.wiki.library'), icon: 'fas fa-bookmark',
              }, '条目与关注'),
              app.session.user && m(core('common/components/LinkButton'), {
                className: 'Button Button--link', href: app.route('ext.wiki.proposals'), icon: 'fas fa-code-branch',
              }, '修订提案'),
              this.canCreate && m('button.Button.Button--primary', {
                onclick: () => openWikiComposer(this.directory, categoryTagId).catch(() =>
                  app.alerts.show({ type: 'error' }, '无法打开 Wiki 编辑器，请重试。')),
              }, '新建条目'),
            ]),
          ]),
          m('form.ExtWiki-search', { role: 'search', 'aria-label': 'Wiki 搜索', onsubmit: event => this.submitSearch(event) }, [
            m('select.FormControl', {
              'aria-label': '搜索范围', value: this.searchScope,
              onchange: event => { this.searchScope = event.target.value; this.queryInput.focus(); },
            }, [
              m('option', { value: 'titles' }, '标题或别名'),
              m('option', { value: 'body' }, '文档正文'),
            ]),
            m('input.FormControl#ExtWiki-query[type=search]', {
              'aria-label': this.searchScope === 'body' ? '搜索文档正文' : '搜索 Wiki 条目标题或别名',
              placeholder: '关键词', value: this.query, maxlength: this.searchScope === 'body' ? 100 : 80,
              oncompositionstart: () => { this.composing = true; },
              oncompositionend: event => { this.composing = false; this.query = event.target.value; },
              oninput: event => { this.query = event.target.value; },
              oncreate: ({ dom }) => { this.queryInput = dom; },
            }),
            m('button.Button.Button--icon[type=submit]', { 'aria-label': '搜索', title: '搜索' },
              m('i.fas.fa-search', { 'aria-hidden': true })),
            this.layoutToggle(),
          ]),
          this.categories.length ? (this.categories.length <= 4
            ? filterRow('分类', [{ id: '', name: '全部' }, ...this.categories].map(({ id, name }) =>
                m('button.Button[type=button]', {
                  className: id === categoryTagId ? 'Button--primary' : '',
                  'aria-pressed': String(id === categoryTagId), onclick: () => this.go({ categoryTagId: id }),
                }, name)))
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
            this.items.length ? m('ul.ExtWiki-directory', { className: this.covers ? 'ExtWiki-covers' : '' },
              this.items.map(item => this.entry(item))) : null,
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
      override(Component.prototype, 'sidebar', function (original) {
        const nav = original();
        if (!app.forum.attribute('extWikiDirectory') || !['ext.home', 'index'].includes(this.attrs.routeName)) return nav;
        return [nav, m(WikiSelection)];
      });
    });
  }

  app.initializers.add('local-ext-wiki', () => {
    const { extend, override } = core('common/extend');
    installComposer(extend, override);
    installPage(extend, override);
    whenLoaded('forum/components/DiscussionHero', Component => {
      override(Component.prototype, 'className', function (original) {
        const name = original();
        return this.attrs.discussion.attribute('extDocumentType') === 'wiki' ? name + ' ExtWiki-discussionHero' : name;
      });
    });
    whenLoaded('forum/components/DiscussionPage', Component => {
      override(Component.prototype, 'positionChanged', function (original, start, end) {
        if (window.ExtWikiReviews?.active?.()) return;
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
