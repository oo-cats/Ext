(() => {
  'use strict';

  const registry = flarum.reg;
  const core = id => registry.get('core', id);
  const request = (path, body) => app.request({
    url: app.forum.attribute('apiUrl') + '/ext/wiki' + path,
    method: body === undefined ? 'GET' : 'POST', body, background: true, errorHandler: () => {},
  }).then(result => result.data);
  const undos = new WeakMap();
  const opening = new WeakSet();

  function snapshot(composer) {
    const { fields } = composer;
    const template = composer.extTemplateType;
    const post = composer.body?.attrs?.post;
    const discussion = post?.discussion();
    const tags = post ? discussion?.tags?.() : fields.tags;
    return { fields, body: composer.body, editor: composer.editor, template, post, user: app.session.user, content: fields.content(),
      title: discussion?.title() ?? fields.title?.() ?? '', tagIds: template
        ? [...composer.extTemplateTagIds] : (tags ?? []).map(tag => tag.id()) };
  }

  function same(composer, base, checkTags = true) {
    if (composer.fields !== base.fields || app.session.user !== base.user || composer.extTemplateType !== base.template
      || (base.template ? composer.extTemplateDisposed || composer.extTemplateSaving || !composer.editor || composer.editor !== base.editor
        : !composer.body || composer.body !== base.body)) return false;
    const current = snapshot(composer);
    return current.fields === base.fields && current.post === base.post && current.user === base.user
      && current.content === base.content && current.title === base.title
      && (!checkTags || (current.tagIds.length === base.tagIds.length
        && current.tagIds.every((id, index) => id === base.tagIds[index])));
  }

  function context(base) {
    const target = base.post ? { entryId: base.post.discussion().id() } : { tagIds: base.tagIds };
    return { ...target, content: base.content, title: base.title };
  }

  async function replace(composer, before, next, current) {
    if (!before.template) await composer.editorReady();
    if (!current() || !composer.editor) return false;
    if (typeof next.content !== 'string') throw new Error('无法读取更新后的 Wiki 正文。');
    if (!before.template) window.ExtPostTemplates.restore(composer);
    if (before.content !== next.content) composer.editor.insertBetween(0, before.content.length, next.content, false);
    if (!before.template && !before.post && before.title !== next.title) composer.fields.title(next.title);
    return true;
  }

  const messages = {
    bangumi_invalid_source: '请输入 Bangumi 条目链接、数字 ID 或名称。',
    bangumi_not_found: 'Bangumi 找不到这条公开资料。',
    bangumi_rate_limited: '请求过于频繁，请稍后重试。',
    bangumi_unavailable: '暂时无法读取 Bangumi，请重试。',
    wiki_tag_limit: '每条 Wiki 最多可保存 32 个标签。',
  };

  function button(label, onclick, options = {}) {
    return m('button.Button[type=button]', { onclick, ...options }, label);
  }

  app.initializers.add('local-ext-wiki-import', () => {
    const Modal = core('common/components/Modal');
    const { extend } = core('common/extend');
    class WikiDraftModal extends Modal {
      oninit(vnode) {
        super.oninit(vnode);
        this.composer = this.attrs.composer;
        this.base = snapshot(this.composer);
      }

      className() { return 'ExtWiki-import Modal--large'; }

      hide() {
        this.closed = true;
        super.hide();
      }

      onbeforeremove(vnode) {
        this.closed = true;
        return super.onbeforeremove(vnode);
      }

      onremove(vnode) {
        super.onremove?.(vnode);
        requestAnimationFrame(() => {
          if (this.attrs.trigger?.isConnected && !app.modal.modal) this.attrs.trigger.focus();
        });
      }

      async run(operation) {
        if (this.busy || this.closed) return;
        this.busy = true;
        this.error = '';
        try {
          if (!same(this.composer, this.base)) {
            this.error = '草稿已变化，请关闭后重新打开。';
            return;
          }
          await operation();
        } catch (error) {
          const item = error?.response?.errors?.[0];
          this.error = messages[item?.code] ?? '暂时无法完成 Wiki 操作，请重试。';
        } finally {
          this.busy = false;
          if (!this.closed) m.redraw();
        }
      }

      async apply(patch, title = this.base.title) {
        const result = await request('/preview', { ...context(this.base), title, draftPatch: patch });
        const next = { title, content: result.source };
        if (!await replace(this.composer, this.base, next, () => !this.closed && same(this.composer, this.base))) {
          if (!this.closed) this.error = '草稿已变化，请重新预览。';
          return;
        }
        if (!same(this.composer, this.base)) {
          undos.set(this.base.fields, { before: this.base, after: snapshot(this.composer) });
          app.alerts.show({ type: 'success' }, this.base.template ? '已更新模板正文。可在工具栏撤销。' : '已更新草稿。可在工具栏撤销。');
        }
        this.hide();
      }

      current() { return !this.closed && same(this.composer, this.base); }

      feedback() {
        return this.error ? m('p[role=alert].Alert.Alert--error', this.error)
          : this.busy ? m('p[role=status]', '正在处理…') : null;
      }
    }

    class BangumiModal extends WikiDraftModal {
      oninit(vnode) {
        super.oninit(vnode);
        this.kind = 'subject';
        this.query = '';
        this.page = 0;
        this.selected = new Map();
      }

      title() { return '从 Bangumi 导入'; }

      lookup(query, kind, page = 0) {
        this.run(async () => {
          const q = query.trim();
          const direct = /^(?:https?:\/\/|[0-9]+$)/i.test(q);
          const { content, title, ...target } = context(this.base);
          const response = await request(direct ? '/bangumi/preview' : '/bangumi/search', {
            ...target, q, kind, ...(direct ? { content, title } : { page }),
          });
          if (this.closed) return;
          if (!same(this.composer, this.base)) {
            this.error = '草稿已变化，请关闭后重新打开。';
            return;
          }
          this.preview = response.item ? response : null;
          if (this.preview) {
            this.selected.clear();
            requestAnimationFrame(() => this.previewHeading?.focus());
          } else {
            this.results = response;
            this.page = page;
            this.lastSearch = { query, kind };
          }
        });
      }

      renderPreview() {
        const preview = this.preview;
        const { item, changes } = preview;
        const currentTags = new Set(changes.existingTags);
        const count = currentTags.size + this.selected.size;
        const tagButtons = tags => tags.filter(tag => !currentTags.has(tag.key)).map(tag => {
          const pressed = this.selected.has(tag.key);
          return button(tag.label, () => pressed ? this.selected.delete(tag.key) : this.selected.set(tag.key, tag.label), {
            className: 'Button ExtWiki-tagChip', 'aria-pressed': String(pressed), disabled: this.busy || (!pressed && count >= 32), key: tag.key,
          });
        });
        const primary = tagButtons(preview.suggestedTags);
        const other = tagButtons(preview.otherTags.filter(tag => !preview.suggestedTags.some(item => item.key === tag.key)));
        const fillTitle = !this.base.template && !this.base.post && !this.base.title.trim() && item.title;
        const hasFields = fillTitle || changes.added.length || changes.aliases.length;
        const hasChanges = hasFields || this.selected.size;
        return [
          m('div.ExtWiki-importFacts', [
            m('h4[tabindex=-1]', { oncreate: ({ dom }) => { this.previewHeading = dom; } }, item.title),
            m('p', [item.type, '#' + item.id, item.date].filter(Boolean).join(' · ')),
            m('a', { href: preview.url, target: '_blank', rel: 'noopener noreferrer' }, '查看 Bangumi 原条目'),
            preview.referenceSummary ? m('details', [
              m('summary', 'Bangumi 简介摘录'), m('p', preview.referenceSummary),
            ]) : null,
          ]),
          m('.ExtWiki-importFacts', [
            hasFields ? [m('h4', '将填入'), m('ul', [
              fillTitle ? m('li', '标题 · ' + item.title) : null,
              ...changes.added.map(fact => m('li', fact.label + ' · ' + [].concat(fact.value).join('、'))),
              changes.aliases.length ? m('li', '别名 · ' + changes.aliases.join('、')) : null,
            ])] : m('p', '没有可补充的资料字段。'),
            changes.kept.length ? m('p', '已有资料 · ' + changes.kept.join('、')) : null,
          ]),
          primary.length || other.length ? m('.ExtWiki-importFacts', [
            m('h4', '建议标签'), m('.ExtWiki-choiceRow', primary),
            other.length ? m('details', [m('summary', '其他建议'), m('.ExtWiki-choiceRow', other)]) : null,
            count >= 32 ? m('p', '已达到 32 枚标签上限。') : null,
          ]) : null,
          m('.ExtWiki-importActions', [
            this.results ? button('返回结果', () => { this.preview = null; }, { disabled: this.busy }) : null,
            button(this.base.template ? '填入模板' : '填入草稿', () => this.run(() => this.apply({ ...preview.patch, addTags: [...this.selected.values()] },
              fillTitle || this.base.title)),
            { className: 'Button Button--primary', disabled: this.busy || !hasChanges }),
          ]),
        ];
      }

      content() {
        return m('.Modal-body', [
          m('form.ExtWiki-importQuery', { onsubmit: event => {
            event.preventDefault();
            if (!this.composing && this.query.trim()) this.lookup(this.query, this.kind);
          } }, [
            m('select.FormControl', { 'aria-label': 'Bangumi 对象类型', value: this.kind, disabled: this.busy,
              onchange: e => { this.kind = e.target.value; } }, [m('option[value=subject]', '作品'), m('option[value=character]', '角色')]),
            m('input.FormControl[type=search]', {
              'aria-label': 'Bangumi 链接、ID 或名称', placeholder: 'Bangumi 链接、ID 或名称',
              value: this.query, disabled: this.busy, maxlength: 300, oncreate: ({ dom }) => { this.field = dom; },
              oninput: event => { this.query = event.target.value; }, oncompositionstart: () => { this.composing = true; },
              oncompositionend: () => { this.composing = false; },
            }),
            m('button.Button[type=submit]', { disabled: this.busy || !this.query.trim() }, '查找'),
          ]),
          this.feedback(),
          this.preview ? this.renderPreview() : this.results ? [
            this.results.items.length ? m('ul.ExtWiki-importResults', this.results.items.map(item =>
              m('li', { key: item.id }, button([
                m('strong', item.title),
                m('small', [item.original === item.title ? '' : item.original, item.type, item.date, '#' + item.id].filter(Boolean).join(' · ')),
              ], () => this.lookup(item.id, item.kind), { disabled: this.busy }))))
              : m('p[role=status]', '没有匹配条目。也可以直接粘贴 Bangumi 链接。'),
            m('.ExtWiki-importActions', [
              this.page > 0 ? button('上一页', () => this.lookup(this.lastSearch.query, this.lastSearch.kind, this.page - 1), { disabled: this.busy }) : null,
              this.results.more ? button('下一页', () => this.lookup(this.lastSearch.query, this.lastSearch.kind, this.page + 1), { disabled: this.busy }) : null,
            ]),
          ] : null,
        ]);
      }

      onready() { this.field?.focus(); }
    }

    class TagsModal extends WikiDraftModal {
      oninit(vnode) {
        super.oninit(vnode);
        this.query = '';
        this.tags = [];
        this.suggestions = [];
        this.loadDraft();
      }

      title() { return 'Wiki 标签'; }
      onready() { this.field?.focus(); }

      loadDraft() {
        this.run(async () => {
          const view = await request('/preview', context(this.base));
          if (!this.current()) return;
          this.category = view.infobox.category?.id;
          this.tags = view.tags;
          this.loaded = true;
          await this.find();
        });
      }

      async find() {
        const params = new URLSearchParams({ q: this.query.trim() });
        if (this.category) params.set('categoryTagId', this.category);
        const suggestions = await request('/tag-suggestions?' + params);
        if (this.current()) this.suggestions = suggestions;
      }

      add(label, key = null) {
        const normalized = key ?? label.normalize('NFKC').toLowerCase();
        if (!this.tags.some(tag => tag.key === normalized) && this.tags.length < 32) this.tags.push({ key: normalized, label });
      }

      content() {
        return m('.Modal-body', [
          m('div.ExtWiki-choiceRow', this.tags.map(tag => button(tag.label + ' ×', () => {
            this.tags = this.tags.filter(item => item.key !== tag.key);
          }, { className: 'Button ExtWiki-tagChip', 'aria-label': '移除 ' + tag.label, disabled: this.busy, key: tag.key }))),
          m('form.ExtWiki-importQuery', { onsubmit: e => { e.preventDefault(); if (!this.composing) this.run(() => this.find()); } }, [
            m('input.FormControl[type=search]', { 'aria-label': '查找或新增 Wiki 标签', placeholder: '查找或新增标签', maxlength: 80,
              value: this.query, oncreate: ({ dom }) => { this.field = dom; },
              oninput: e => { this.query = e.target.value; }, oncompositionstart: () => { this.composing = true; },
              oncompositionend: () => { this.composing = false; } }),
            m('button.Button[type=submit]', { disabled: this.busy || !this.loaded }, '查找'),
            this.query.trim() ? button('添加「' + this.query.trim() + '」', () => {
              this.add(this.query.trim()); this.query = '';
            }, { disabled: this.busy || !this.loaded || this.tags.length >= 32 }) : null,
          ]),
          this.feedback(),
          this.error && !this.loaded ? button('重试读取草稿', () => this.loadDraft()) : null,
          m('.ExtWiki-choiceRow', this.suggestions.filter(tag => !this.tags.some(item => item.key === tag.key))
            .map(tag => button(tag.label, () => this.add(tag.label, tag.key), {
              className: 'Button ExtWiki-tagChip', disabled: this.busy || !this.loaded || this.tags.length >= 32, key: tag.key,
            }))),
          m('.ExtWiki-importActions', button('应用标签', () => this.run(() => this.apply({ tags: this.tags.map(tag => tag.label) })), {
            className: 'Button Button--primary', disabled: this.busy || !this.loaded,
          })),
        ]);
      }
    }

    registry.onLoad('core', 'common/components/TextEditor', module => {
      extend((module.default ?? module).prototype, 'toolbarItems', function (items) {
        const composer = this.attrs.composer;
        const template = composer?.extTemplateType;
        if ((!composer?.body && !template) || !app.session.user || this.attrs.disabled) return;
        const post = composer.body?.attrs?.post;
        if (post ? post.number() !== 1 || post.discussion()?.attribute('extDocumentType') !== 'wiki'
          : window.ExtDocumentTypes.forComposer(composer)?.editorKey !== 'wiki') return;
        const open = (label, name, ModalClass) => button(label, async e => {
          const { fields } = composer;
          if (opening.has(fields)) return;
          const trigger = e.currentTarget;
          const user = app.session.user;
          opening.add(fields);
          try {
            if (!post && !template) await window.ExtPostTemplates.load(composer);
            if (trigger.isConnected && !composer.extTemplateDisposed && !composer.extTemplateSaving
              && composer.fields === fields && app.session.user === user) {
              await app.modal.show(ModalClass, { composer, trigger });
            }
          } finally {
            opening.delete(fields);
          }
        }, { className: 'Button Button--link ExtWiki-editorAction', 'aria-label': name });
        items.add('ext-wiki-tags', open('标签', '编辑 Wiki 标签', TagsModal), 2);
        items.add('ext-wiki-bangumi', open([
          m('span.ExtWiki-importLabel', '从 Bangumi 导入'), m('span.ExtWiki-importLabelShort[aria-hidden=true]', '导入'),
        ], '从 Bangumi 导入', BangumiModal), 1);
        const undo = undos.get(composer.fields);
        if (undo && same(composer, undo.after, false)) {
          items.add('ext-wiki-undo', button('撤销回填', async () => {
            if (await replace(composer, undo.after, undo.before, () => same(composer, undo.after, false))) {
              undos.delete(composer.fields);
            }
            m.redraw();
          }, { className: 'Button Button--link ExtWiki-editorAction' }), 0);
        }
      });
    });
  });
})();

module.exports = {};
