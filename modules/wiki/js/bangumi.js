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
  const samples = new WeakMap();
  const library = () => window.ExtBibliography;
  const proposal = composer => composer.fields.extWikiProposal;

  // A template's sample is input to the preview only, never to the editor or template history.
  window.ExtWikiBangumiSample = composer => {
    const sample = samples.get(composer.fields);
    if (sample && composer.extTemplateType === sample.template && app.session.user === sample.user
      && !composer.extTemplateDisposed && sample.tags === composer.extTemplateTagIds.join(',')) return sample.data;
    return null;
  };
  window.ExtWikiBangumiSample.clear = composer => samples.delete(composer.fields);

  function reference({ item, url }, book, added) {
    const bangumi = item.kind + ':' + item.id;
    const { bibliography, fieldCitations } = book;
    const existing = bibliography.find(row => row.bangumi === bangumi);
    let key = existing?.key;
    if (!key) {
      const keys = new Set(bibliography.map(row => row.key));
      const stem = 'bgm-' + (item.kind === 'character' ? 'c' : 's') + item.id;
      key = stem;
      for (let n = 2; keys.has(key); n++) key = stem + '-' + n;
    }
    const row = existing ?? { key, title: item.title || 'Bangumi #' + item.id, publication: 'Bangumi',
      accessed: new Date().toISOString().slice(0, 10), bangumi, url };
    // Re-filling a previously cleared scalar supersedes its stale reference only.
    const slot = field => ['tags', 'aliases'].includes(field.target) ? field.target + ':' + field.value : field.target;
    const changes = new Map(added.map(field => [slot(field), { key, target: field.target, value: field.value }]));
    return {
      bibliography: existing ? bibliography : [...bibliography, row],
      fieldCitations: [...fieldCitations.filter(field => !changes.has(slot(field))), ...changes.values()],
    };
  }

  function snapshot(composer) {
    const { fields } = composer;
    const template = composer.extTemplateType;
    const post = composer.body?.attrs?.post;
    const discussion = post?.discussion();
    const tags = post ? discussion?.tags?.() : fields.tags;
    const ctx = proposal(composer);
    return { fields, body: composer.body, editor: composer.editor, template, post, user: app.session.user, content: fields.content(),
      entryId: discussion?.id() ?? ctx?.entryId, proposalId: ctx?.id, candidate: ctx?.expectedCandidateId,
      book: template ? null : library().get(composer),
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
      && current.entryId === base.entryId && current.proposalId === base.proposalId && current.candidate === base.candidate
      && (current.book === base.book || JSON.stringify(current.book) === JSON.stringify(base.book))
      && (!checkTags || (current.tagIds.length === base.tagIds.length
        && current.tagIds.every((id, index) => id === base.tagIds[index])));
  }

  function context(base) {
    const target = base.entryId ? { entryId: base.entryId } : { tagIds: base.tagIds };
    if (!base.entryId && base.proposalId) Object.assign(target, { proposalId: base.proposalId, expectedCandidateId: base.candidate });
    return { ...target, content: base.content, title: base.title };
  }

  async function replace(composer, before, next, current) {
    if (!before.template) await composer.editorReady();
    if (!current() || !composer.editor) return false;
    if (typeof next.content !== 'string') throw new Error('无法读取更新后的 Wiki 正文。');
    const apply = () => replaceFields(composer, before, next);
    return window.ExtWriting ? window.ExtWriting.transaction(composer, apply) : apply();
  }

  function replaceFields(composer, before, next) {
    if (!before.template) window.ExtPostTemplates.restore(composer);
    if (before.content !== next.content) {
      // The first front matter insertion adds a separating newline. Preserve the original Markdown on undo as well.
      const oldStart = window.ExtWikiBodyStart(before.content);
      const newStart = window.ExtWikiBodyStart(next.content);
      const bodyLength = !oldStart ? before.content.length : !newStart ? next.content.length : before.content.length - oldStart;
      const from = before.content.length - bodyLength, to = next.content.length - bodyLength;
      if (bodyLength < 0 || from < 0 || to < 0 || before.content.slice(from) !== next.content.slice(to)) return false;
      composer.editor.insertBetween(0, from, next.content.slice(0, to), false);
      const selection = next.selection ?? before.selection?.map(n => n < from ? Math.min(n, to) : n + to - from);
      if (selection) composer.editor.select?.(...selection);
    }
    if (!before.template && !before.entryId && before.title !== next.title) composer.fields.title(next.title);
    if (!before.template && next.book !== before.book) library().set(composer, next.book);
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
        this.base.selection = this.composer.editor?.getSelectionRange();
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
          if (app.modal.modal || !this.attrs.trigger?.isConnected) return;
          if (this.showSample && same(this.composer, this.base)) window.ExtCommunity.previewPost(this.composer);
          else this.attrs.trigger.focus();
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
          const detail = Number(item?.status) === 422 && /[\u4e00-\u9fff]/.test(item.detail) ? item.detail : null;
          this.error = messages[item?.code] ?? detail ?? '暂时无法完成 Wiki 操作，请重试。';
        } finally {
          this.busy = false;
          if (!this.closed) m.redraw();
        }
      }

      async apply(patch, title = this.base.title, cite = null) {
        const result = await request('/preview', { ...context(this.base), title, draftPatch: patch });
        const added = [...(result.addedFields ?? [])];
        if (title !== this.base.title) added.push({ target: 'title', value: title });
        const book = cite && added.length ? reference(cite, this.base.book, added) : this.base.book;
        await this.commit({ title, content: result.source, book });
      }

      async commit(next) {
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

      title() { return this.base.template ? '选择 Bangumi 预览样本' : '从 Bangumi 导入'; }

      usePreview(title, hasChanges) {
        const { item, url, patch } = this.preview;
        const draftPatch = { ...patch, addTags: [...this.selected.values()] };
        if (this.base.template) {
          const { fields, template, user, tagIds } = this.base;
          samples.set(fields, { template, user, tags: tagIds.join(','), data: { title: item.title, draftPatch, item, url } });
          this.showSample = true;
          this.hide();
          return;
        }
        if (!hasChanges) {
          const { content, book } = this.base;
          return this.commit({ title, content, book: reference(this.preview, book, []) });
        }
        return this.apply(draftPatch, title, this.cite ? this.preview : null);
      }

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
            this.cite = true;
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
        const fillTitle = !this.base.template && !this.base.entryId && !this.base.title.trim() && item.title;
        const recorded = this.base.book?.bibliography.some(row => row.bangumi === item.kind + ':' + item.id);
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
            hasFields ? [m('h4', this.base.template ? '仅预览' : '将填入'), m('ul', [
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
          this.base.template ? m('small', '样本仅用于预览，保存模板时不会写入。') : hasChanges ? m('label', [
            m('input[type=checkbox]', { checked: this.cite, disabled: this.busy, onchange: e => { this.cite = e.target.checked; } }),
            ' 引用这条资料', m('small', recorded ? ' · 复用本篇书目' : ' · 自动加入本篇书目'),
          ]) : null,
          m('.ExtWiki-importActions', [
            this.results ? button('返回结果', () => { this.preview = null; }, { disabled: this.busy }) : null,
            button(this.base.template ? '用此条目预览' : hasChanges ? '填入草稿' : recorded ? '已在本篇书目中' : '加入本篇书目',
              () => this.run(() => this.usePreview(fillTitle || this.base.title, hasChanges)),
              { className: 'Button Button--primary', disabled: this.busy || (!this.base.template && !hasChanges && recorded) }),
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

    const TextEditorButton = core('common/components/TextEditorButton');
    registry.onLoad('core', 'common/components/TextEditor', module => {
      extend((module.default ?? module).prototype, 'toolbarItems', function (items) {
        const composer = this.attrs.composer;
        const template = composer?.extTemplateType;
        if ((!composer?.body && !template) || !app.session.user || this.attrs.disabled) return;
        const post = composer.body?.attrs?.post;
        if (post ? post.number() !== 1 || post.discussion()?.attribute('extDocumentType') !== 'wiki'
          : window.ExtDocumentTypes.forComposer(composer)?.typeKey !== 'wiki') return;
        const tool = (name, icon, onclick) => m(TextEditorButton, {
          title: name, 'aria-label': name, icon, type: 'button', onclick,
        });
        const open = (icon, name, ModalClass) => tool(name, icon, async e => {
          const { fields } = composer;
          if (opening.has(fields)) return;
          const trigger = e.currentTarget;
          const user = app.session.user;
          opening.add(fields);
          try {
            if (!post && !template && !proposal(composer)) await window.ExtPostTemplates.load(composer);
            if (!template) {
              try {
                await library().ready(composer);
                if (!library().get(composer)) throw new Error();
              } catch {
                if (composer.fields === fields && app.session.user === user) {
                  app.alerts.show({ type: 'error' }, '暂时无法读取书目，请重试。');
                }
                return;
              }
            }
            if (trigger.isConnected && !composer.extTemplateDisposed && !composer.extTemplateSaving
              && composer.fields === fields && app.session.user === user) {
              await app.modal.show(ModalClass, { composer, trigger });
            }
          } finally {
            opening.delete(fields);
          }
        });
        items.add('ext-wiki-tags', open('fas fa-tags', '编辑 Wiki 标签', TagsModal), 2);
        items.add('ext-wiki-bangumi', open('fas fa-cloud-download-alt', template ? '选择 Bangumi 预览样本' : '从 Bangumi 导入', BangumiModal), 1);
        const sample = template && window.ExtWikiBangumiSample(composer);
        if (sample) {
          items.add('ext-wiki-sample', button('样本 #' + sample.item.id + ' ×', () => window.ExtWikiBangumiSample.clear(composer), {
            className: 'Button Button--link', title: sample.title, 'aria-label': '清除预览样本 ' + sample.title,
          }), 0);
        }
        const undo = undos.get(composer.fields);
        if (undo && same(composer, undo.after, false)) {
          items.add('ext-wiki-undo', tool('撤销回填', 'fas fa-undo', async () => {
            if (await replace(composer, undo.after, undo.before, () => same(composer, undo.after, false))) {
              undos.delete(composer.fields);
            }
            m.redraw();
          }), 0);
        }
      });
    });
  });
})();

module.exports = {};
