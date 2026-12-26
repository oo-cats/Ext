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

  // Shared by the post preview, bibliography, local tag picker and Bangumi.
  window.ExtWikiDraftTarget = composer => {
    const post = composer.body?.attrs?.post;
    if (post) return { entryId: post.discussion().id() };
    const ctx = proposal(composer);
    const tagIds = composer.extTemplateType ? [...composer.extTemplateTagIds] : (composer.fields.tags ?? []).map(tag => tag.id());
    return { tagIds, ...(ctx?.entryId && { entryId: ctx.entryId }),
      ...(ctx?.id && { proposalId: ctx.id, expectedCandidateId: ctx.expectedCandidateId }),
      ...(ctx?.fromRevision && !ctx.id && { fromRevision: ctx.fromRevision }) };
  };

  function snapshot(composer) {
    const { fields } = composer;
    const template = composer.extTemplateType;
    const post = composer.body?.attrs?.post;
    const discussion = post?.discussion();
    const target = window.ExtWikiDraftTarget(composer);
    return { fields, body: composer.body, editor: composer.editor, template, post, user: app.session.user, content: fields.content(),
      target, entryId: target.entryId, baseRevision: proposal(composer)?.baseRevisionId,
      book: template ? null : library().get(composer),
      title: discussion?.title() ?? fields.title?.() ?? '', tagIds: target.tagIds ?? [] };
  }

  function same(composer, base, checkTags = true) {
    if (composer.fields !== base.fields || app.session.user !== base.user || composer.extTemplateType !== base.template
      || (base.template ? composer.extTemplateDisposed || composer.extTemplateSaving || !composer.editor || composer.editor !== base.editor
        : !composer.body || composer.body !== base.body)) return false;
    const current = snapshot(composer);
    return current.fields === base.fields && current.post === base.post && current.user === base.user
      && current.content === base.content && current.title === base.title
      && current.entryId === base.entryId && current.baseRevision === base.baseRevision
      && current.target.proposalId === base.target.proposalId && current.target.expectedCandidateId === base.target.expectedCandidateId
      && current.target.fromRevision === base.target.fromRevision
      && (current.book === base.book || JSON.stringify(current.book) === JSON.stringify(base.book))
      && (!checkTags || (current.tagIds.length === base.tagIds.length
        && current.tagIds.every((id, index) => id === base.tagIds[index])));
  }

  const context = base => ({ ...base.target, content: base.content, title: base.title });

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
    bangumi_cover_changed: '来源封面已变化，请重新查找并核对。',
    bangumi_cover_too_large: '封面超出了图片大小限制。',
    bangumi_source_changed: '所选资料已变化，请重新核对。',
    bangumi_cover_invalid: '这张图片无法导入，请检查图片或取消导入封面。',
    bangumi_cover_unavailable: '来源封面暂时不可用。',
    bangumi_cover_saved: '封面已保存到我的附件，草稿未更新。请重试。',
    wiki_candidate_changed: '提案已经更新，请重新打开提案。',
    image_unavailable: '草稿中的图片不可用，请检查附件或版本。',
    permission_denied: '当前账号没有上传图片的权限。',
    wiki_tag_limit: '每条 Wiki 最多可保存 32 个标签。',
  };

  function button(label, onclick, options = {}) {
    return m('button.Button[type=button]', { onclick, ...options }, label);
  }

  function thumbnail(src, alt) {
    return src ? m('img.ExtWiki-importThumb', { src, alt, loading: 'lazy', decoding: 'async', referrerpolicy: 'no-referrer',
      onerror: e => { e.currentTarget.hidden = true; }, onload: e => { e.currentTarget.hidden = false; },
    }) : null;
  }

  const display = value => [].concat(value).join('、');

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
          this.onFailure?.(item);
        } finally {
          this.busy = false;
          if (!this.closed) m.redraw();
        }
      }

      async apply(patch) {
        const { source } = await request('/preview', { ...context(this.base), draftPatch: patch });
        await this.commit({ title: this.base.title, content: source, book: this.base.book });
      }

      async commit(next) {
        if (!await replace(this.composer, this.base, next, () => !this.closed && same(this.composer, this.base))) {
          const message = '草稿未更新。' + (this.coverNotice || '请重新核对。');
          if (!this.closed) this.error = message;
          else if (this.coverNotice && app.session.user === this.base.user) app.alerts.show({ type: 'warning' }, message);
          return;
        }
        if (!same(this.composer, this.base)) {
          undos.set(this.base.fields, { before: this.base, after: snapshot(this.composer), savedCover: !!this.coverNotice });
          const note = this.base.template ? '已更新模板正文。' : '已更新草稿。';
          app.alerts.show({ type: 'success' }, note + (this.coverNotice || '') + '可在工具栏撤销。');
        } else if (this.coverNotice) {
          app.alerts.show({ type: 'success' }, '封面与当前图片相同。');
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
        this.sources = (this.base.book?.bibliography ?? []).filter(row => row.bangumi);
        this.kind = 'subject';
        this.query = '';
        this.selected = new Map();
      }

      className() { return 'ExtWiki-import ExtWiki-bangumi'; }
      get updating() { return this.preview && (this.base.entryId || this.preview.currentImage || this.preview.changes.changed.length); }
      title() {
        if (this.base.template) return '选择 Bangumi 预览样本';
        return this.updating ? '从 Bangumi 更新' : '从 Bangumi 导入';
      }

      onready() {
        if (this.sources.length === 1) this.fromBook(this.sources[0]);
        else this.field?.focus();
      }

      fromBook(row) {
        const [kind, id] = row.bangumi.split(':');
        this.resetQuery('', kind);
        this.lookup(id, kind);
      }

      resetQuery(query, kind) {
        this.query = query;
        this.kind = kind;
        this.results = this.preview = this.issue = null;
        this.error = '';
      }

      back() {
        this.preview = this.issue = null;
        this.error = '';
        this.returning = true;
      }

      lookup(query, kind, page = 0, byName = false) {
        if (this.busy) return;
        const q = query.trim();
        const direct = !byName && /^(?:https?:\/\/|[0-9]+$)/i.test(q);
        const previous = this.preview;
        if (!previous) this.listTop = this.scroller?.scrollTop ?? 0;
        this.preview = this.issue = null;
        if (!direct) this.results = null;
        return this.run(async () => {
          const response = await request(direct ? '/bangumi/preview' : '/bangumi/search', {
            q, kind, ...(direct ? context(this.base) : { ...this.base.target, page }),
          });
          if (this.closed) return;
          if (!this.current()) {
            this.error = '草稿已变化，请关闭后重新打开。';
            return;
          }
          if (direct) this.selectEntry(response, previous);
          else {
            this.results = response;
            this.page = page;
            if (this.scroller) this.scroller.scrollTop = 0;
          }
        });
      }

      selectEntry(response, previous = null) {
        const { item, currentImage, changes, canUpload } = response;
        const refresh = previous?.item.kind === item.kind && previous.item.id === item.id;
        const old = new Map(refresh ? this.facts.map(f => [f.key, f.value]) : []);
        const checked = this.checked;
        this.preview = response;
        this.lastId = item.id;
        this.kind = item.kind;
        this.facts = [
          ...(!this.base.template && !this.base.entryId && !this.base.title.trim() && item.title
            ? [{ key: 'title', label: '标题', value: item.title }] : []),
          ...(changes.aliases.length ? [{ key: 'aliases', label: '别名', value: changes.aliases }] : []),
          ...changes.added, ...changes.changed,
        ];
        this.additions = this.facts.filter(f => f.before === undefined);
        this.checked = new Set(this.facts.filter(f => refresh
          ? checked.has(f.key) && JSON.stringify(old.get(f.key)) === JSON.stringify(f.value)
          : f.before === undefined).map(f => f.key));
        this.canChoose = !!item.cover && (!!this.base.template || canUpload);
        this.useCover = this.canChoose && (refresh ? this.useCover && previous.item.cover === item.cover : !currentImage);
        this.cite = refresh ? this.cite : true;
        this.expanded = refresh && this.expanded;
        this.failedArt = null;
        this.issue = null;
        const used = new Set(changes.existingTags);
        this.tags = [...(response.suggestedTags ?? []), ...(response.otherTags ?? [])].filter(tag => {
          if (used.has(tag.key)) return false;
          used.add(tag.key);
          return true;
        });
        if (refresh) {
          const keep = new Set(this.tags.map(t => t.key));
          for (const key of this.selected.keys()) if (!keep.has(key)) this.selected.delete(key);
        } else this.selected.clear();
      }

      async usePreview({ bookOnly = false, textOnly = false } = {}) {
        const { item, changes, requestId } = this.preview;
        const cover = this.useCover && !textOnly && !bookOnly;
        const selected = f => this.checked.has(f.key);
        const selection = {
          aliases: this.checked.has('aliases') ? changes.aliases : [],
          extra: Object.fromEntries([...changes.added, ...changes.changed].filter(selected).map(f => [f.key, f.value])),
          replaceExtra: changes.changed.filter(selected).map(f => f.key),
          addTags: [...this.selected.values()],
        };
        if (this.base.template) {
          const { fields, template, user, tagIds } = this.base;
          samples.set(fields, { template, user, tags: tagIds.join(','), data: {
            title: item.title, draftPatch: selection, item, url: this.preview.url, cover: cover ? item.thumbnail : null,
          } });
          this.showSample = true;
          this.hide();
          return;
        }
        this.coverNotice = '';
        this.issue = null;
        if (this.checked.has('title')) selection.title = item.title;
        const result = await request('/bangumi/apply', {
          ...context(this.base), ...this.base.book, kind: item.kind, q: item.id,
          ...(bookOnly ? { bookOnly } : { selection, cite: this.cite }),
          ...(cover && { expectedCover: item.cover, requestId }),
        });
        const file = result.file;
        if (file) {
          this.coverNotice = file.restored ? '已从回收站恢复封面。' : file.reused ? '已复用我的附件中的封面。'
            : file.folderId === '0' ? '封面已保存至我的附件根目录。' : '封面已保存至我的附件 / Bangumi。';
        }
        await this.commit({ title: result.title, content: result.source, book: result.book });
      }

      onFailure(item) {
        if (this.closed) {
          if (item?.meta?.file && app.session.user === this.base.user) app.alerts.show({ type: 'warning' }, this.error);
          return;
        }
        if (!this.preview) return;
        const code = item?.code;
        if (code === 'bangumi_cover_changed' || code === 'bangumi_source_changed') {
          this.issue = 'refresh';
        } else if (code === 'attachment_quota_exceeded') {
          this.issue = 'quota';
          this.error = (item.meta?.kind === 'total' ? '附件总空间' : '图片空间') + '不足，回收站仍占用空间。';
        } else if (item?.meta?.stage === 'cover') {
          this.issue = 'cover';
          this.error = item.meta.detail || (code === 'bangumi_unavailable' ? '暂时无法下载封面。' : this.error);
        } else if (!item && this.useCover) {
          this.error = '未收到导入结果，请重试或在我的附件中核对封面。';
        } else if (/^\/(bibliography|fieldCitations)/.test(item?.source?.pointer ?? '')) {
          this.error = '请检查书目和引用容量，或取消引用来源后再试。';
        }
      }

      setCover(enabled) {
        this.useCover = enabled;
        if (this.issue === 'quota' || this.issue === 'cover') {
          this.issue = null;
          this.error = '';
        }
      }

      artwork(src, label, source) {
        if (this.failedArt?.has(src)) {
          return button('重试', () => this.failedArt.delete(src), {
            className: 'Button ExtWiki-artRetry', 'aria-label': label + '加载失败，重试',
          });
        }
        return m('img.ExtWiki-importThumb', { src, alt: label, referrerpolicy: 'no-referrer', onerror: () => {
          this.failedArt ??= new Set();
          this.failedArt.add(src);
          if (source && !this.busy) this.setCover(false);
        } });
      }

      summary() {
        const { item, currentImage, url, referenceSummary, patch } = this.preview;
        const pair = currentImage && this.canChoose;
        const picture = () => this.artwork(item.thumbnail || item.cover, 'Bangumi 封面', true);
        const radio = (use, image, label) => m('.ExtWiki-importArt', [
          image, m('label.ExtWiki-importOption', [
            m('input[type=radio][name=wikiCover]', { checked: this.useCover === use, disabled: this.busy, onchange: () => this.setCover(use) }),
            m('span', [label, use && !this.base.template && m('small', '存入附件')]),
          ]),
        ]);
        const info = patch?.extra ?? {};
        return m('section', [
          m('.ExtWiki-importSummary', [
            item.cover && !pair ? picture() : null,
            m('.ExtWiki-importFacts', [
              m('.ExtWiki-importLine', [
                m('h4[tabindex=-1]', { oncreate: ({ dom }) => dom.focus({ preventScroll: true }) }, item.title),
                button('更换', () => this.back(), { className: 'Button Button--link', disabled: this.busy }),
              ]),
              item.original && item.original !== item.title ? m('small', item.original) : null,
              m('.ExtWiki-importMeta', [
                [info.format || item.type, item.date, info.episodes && info.episodes + ' 集'].filter(Boolean).join(' · '),
                m('a', { href: url, target: '_blank', rel: 'noopener noreferrer', title: '查看原条目' }, '#' + item.id + ' ↗'),
              ]),
            ]),
          ]),
          pair ? m('.ExtWiki-importPair', [
            radio(false, this.artwork(app.forum.attribute('apiUrl') + '/ext/attachments/images/' + currentImage + '/thumbnail', '当前封面', false), '保留当前'),
            radio(true, picture(), this.base.template ? '预览新图' : '使用新图'),
          ]) : item.cover && (this.canChoose ? m('label.ExtWiki-importOption.ExtWiki-importCover', [
            m('input[type=checkbox]', { checked: this.useCover, disabled: this.busy, onchange: e => this.setCover(e.target.checked) }),
            this.base.template ? '预览封面' : '导入封面', !this.base.template && m('small', '存入我的附件'),
          ]) : m('small', '无图片上传权限')),
          referenceSummary && m('details', [m('summary', '简介摘录'), m('p', referenceSummary)]),
        ]);
      }

      factRow({ key, label, value, before }) {
        const changed = before !== undefined;
        const stacked = changed && (Array.isArray(value) || Array.isArray(before) || (display(before) + display(value)).length > 12);
        return m('label.ExtWiki-importField', [
          m('input[type=checkbox]', { disabled: this.busy, checked: this.checked.has(key),
            onchange: e => e.target.checked ? this.checked.add(key) : this.checked.delete(key) }),
          m('span', label),
          stacked ? m('span.ExtWiki-importComparison', [
            m('span.ExtWiki-importBefore', [m('small', '当前'), display(before)]),
            m('span', [m('small', '来源'), display(value)]),
          ]) : m('span', [changed && m('span.ExtWiki-importBefore', display(before) + ' → '), display(value)]),
        ]);
      }

      newFields() {
        const fields = this.additions;
        if (!fields.length) return null;
        const count = fields.filter(f => this.checked.has(f.key)).length;
        const partial = ({ dom }) => { dom.indeterminate = count > 0 && count < fields.length; };
        return m('section.ExtWiki-importGroup', [
          m('.ExtWiki-importLine', [
            m('input[type=checkbox]', { 'aria-label': '全选补充资料', checked: fields.length === count, disabled: this.busy,
              oncreate: partial, onupdate: partial,
              onchange: e => fields.forEach(f => e.target.checked ? this.checked.add(f.key) : this.checked.delete(f.key)) }),
            button([this.updating ? '补充资料' : '基本资料', m('small', count + ' / ' + fields.length + ' 项'),
              m('i.fas', { className: this.expanded ? 'fa-chevron-down' : 'fa-chevron-right', 'aria-hidden': true })],
            () => { this.expanded = !this.expanded; }, { className: 'Button Button--link', 'aria-expanded': String(this.expanded) }),
          ]),
          this.expanded && fields.map(f => this.factRow(f)),
        ]);
      }

      choices(any, recorded) {
        const count = this.preview.changes.existingTags.length + this.selected.size;
        const primary = new Set(this.preview.suggestedTags.map(tag => tag.key));
        const tag = ({ key, label }) => {
          const pressed = this.selected.has(key);
          return button(label, () => pressed ? this.selected.delete(key) : this.selected.set(key, label), {
            className: 'Button ExtWiki-tagChip', 'aria-pressed': String(pressed), disabled: this.busy || (!pressed && count >= 32),
          });
        };
        const more = this.tags.filter(t => !primary.has(t.key));
        if (this.base.template && !this.tags.length) return null;
        return m('section', [
          this.tags.length ? [
            m('h5', '建议标签'),
            m('.ExtWiki-choiceRow', this.tags.filter(t => primary.has(t.key) || this.selected.has(t.key)).map(tag)),
            more.length && more.some(t => !this.selected.has(t.key)) ? m('details', [
              m('summary', '其他建议'), m('.ExtWiki-choiceRow', more.filter(t => !this.selected.has(t.key)).map(tag)),
            ]) : null,
            count >= 32 && m('small', '已达到 32 个标签的上限。'),
          ] : null,
          !this.base.template && m('.ExtWiki-importLine.ExtWiki-importCite', [
            any && m('label.ExtWiki-importOption', [
              m('input[type=checkbox]', { checked: this.cite, disabled: this.busy, onchange: e => { this.cite = e.target.checked; } }),
              '引用来源',
            ]),
            recorded ? m('small', any && this.cite ? '复用本篇书目' : '已在本篇书目中')
              : !any && button('仅加入本篇书目', () => this.run(() => this.usePreview({ bookOnly: true })), {
                className: 'Button Button--link', disabled: this.busy || this.issue === 'refresh',
              }),
          ]),
        ]);
      }

      footer(any) {
        const { item } = this.preview;
        const words = !!(this.checked.size || this.selected.size);
        const refresh = this.issue === 'refresh';
        const quota = this.issue === 'quota';
        const partial = (quota || this.issue === 'cover') && words;
        const totals = [this.checked.size && this.checked.size + ' 项资料', this.selected.size && this.selected.size + ' 个标签',
          this.useCover && !partial && '封面'].filter(Boolean);
        const submit = (label, fn, disabled = false) => button(label, fn, { className: 'Button Button--primary', disabled: this.busy || disabled });
        const onlyWords = () => this.run(() => this.usePreview({ textOnly: true }));
        const manage = quota && m('a.Button', { className: words ? 'Button--link' : 'Button--primary',
          href: app.route('ext.attachments'), target: '_blank', rel: 'noopener' }, '管理附件');
        const action = refresh ? submit('重新核对', () => this.lookup(item.id, item.kind))
          : partial ? submit('仅填入文字', onlyWords)
          : quota ? manage
          : submit(this.base.template ? '用此条目预览' : this.issue === 'cover' ? '重试封面' : '填入草稿',
            () => this.run(() => this.usePreview()), !any && !this.base.template);
        return m('.ExtWiki-importFooter', [
          this.feedback(),
          m('.ExtWiki-importActions', [
            partial ? (quota ? manage : button('重试封面', () => this.run(() => this.usePreview()), { disabled: this.busy }))
              : !refresh && m('small[aria-live=polite]', totals.join(' · ') || (this.base.template ? '仅预览' : '未选择内容')),
            action,
          ]),
        ]);
      }

      renderPreview() {
        const { item, changes } = this.preview;
        const recorded = this.sources.some(row => row.bangumi === item.kind + ':' + item.id);
        const any = !!(this.checked.size || this.selected.size || this.useCover);
        return [
          m('section.ExtWiki-importScroll', [
            this.summary(),
            this.newFields(),
            changes.changed.length ? m('section', [
              m('.ExtWiki-importLine', [m('h5', '资料差异'), m('small', '勾选后替换')]),
              ...changes.changed.map(f => this.factRow(f)),
            ]) : !this.additions.length && m('section', m('small', '没有可补充或替换的文字资料。')),
            this.choices(any, recorded),
          ]),
          this.footer(any),
        ];
      }

      searchView() {
        const page = number => this.lookup(this.query, this.kind, number, true);
        const list = this.results;
        return m('div.ExtWiki-importScroll.ExtWiki-importLookup', {
          oncreate: ({ dom }) => {
            this.scroller = dom;
            if (this.returning) {
              this.returning = false;
              dom.scrollTop = this.listTop || 0;
              (dom.querySelector('[data-result="' + this.lastId + '"]') ?? this.field)?.focus({ preventScroll: true });
            }
          },
        }, [
          m('form.ExtWiki-importQuery', { onsubmit: e => {
            e.preventDefault();
            if (!this.composing && this.query.trim()) this.lookup(this.query, this.kind);
          } }, [
            m('select.FormControl', { 'aria-label': 'Bangumi 对象类型', value: this.kind, disabled: this.busy,
              onchange: e => this.resetQuery(this.query, e.target.value) }, [m('option[value=subject]', '作品'), m('option[value=character]', '角色')]),
            m('input.FormControl[type=search]', {
              'aria-label': 'Bangumi 链接、ID 或名称', placeholder: '名称、链接或 ID', value: this.query, disabled: this.busy,
              maxlength: 300, oncreate: ({ dom }) => { this.field = dom; },
              oninput: event => this.resetQuery(event.target.value, this.kind), oncompositionstart: () => { this.composing = true; },
              oncompositionend: () => { this.composing = false; },
            }),
            m('button.Button.Button--primary[type=submit]', { disabled: this.busy || !this.query.trim() }, '查找'),
          ]),
          this.feedback(),
          !list && /^\d+$/.test(this.query.trim()) && button('按名称搜索「' + this.query.trim() + '」', () => page(0), {
            className: 'Button Button--link', disabled: this.busy }),
          !list && this.sources.length ? m('.ExtWiki-choiceRow', [
            m('small', '本篇来源'), ...this.sources.map(row => button(row.title + ' · ' + row.bangumi.replace('subject:', '作品 #').replace('character:', '角色 #'),
              () => this.fromBook(row), { className: 'Button ExtWiki-tagChip', disabled: this.busy })),
          ]) : null,
          list ? [
            list.items.length ? m('ul.ExtWiki-importResults', list.items.map(item =>
              m('li', { key: item.id }, button([
                thumbnail(item.thumbnail, ''),
                m('span', [m('strong', item.title),
                  m('small', [item.original === item.title ? '' : item.original, item.type, item.date, '#' + item.id].filter(Boolean).join(' · '))]),
              ], () => this.lookup(item.id, item.kind), { 'data-result': item.id, disabled: this.busy }))))
              : m('p[role=status]', '没有匹配条目。也可以直接粘贴 Bangumi 链接。'),
            (this.page > 0 || list.more) && m('.ExtWiki-importActions', [
              this.page > 0 && button('上一页', () => page(this.page - 1), { disabled: this.busy }),
              list.more && button('下一页', () => page(this.page + 1), { disabled: this.busy }),
            ]),
          ] : null,
        ]);
      }

      content() {
        return m('.Modal-body', this.preview ? this.renderPreview() : this.searchView());
      }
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
              if (undo.savedCover) app.alerts.show({ type: 'success' }, '已撤销回填，封面仍保留在我的附件中。');
            }
            m.redraw();
          }), 0);
        }
      });
    });
  });
})();

module.exports = {};
