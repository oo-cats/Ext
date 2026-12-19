(() => {
  'use strict';

  const { api, button, createPagedList, notifyError, notifySuccess } = window.ExtCommunity;
  const messages = {
    revision_restore_conflict: '草稿或已发布版本已更新。请重新载入草稿后再选择版本。',
    style_archived: '款式已归档。恢复草稿前请先取消归档。',
    revision_source_unavailable: '这个旧版本只保存了发布结果，缺少可编辑的源码。',
    style_unavailable: '这个版本使用的样式目标已不可用。',
    showcase_storage_unavailable: '这个版本的展柜存储与当前模板不符。',
    profile_background_unavailable: '这个版本使用的背景图片已不可用。',
  };
  const date = new Intl.DateTimeFormat('zh-CN', { dateStyle: 'medium', timeStyle: 'short' });
  const request = (path, method = 'GET', body) => api(path, method, body, { showError: () => false });
  const explain = error => messages[error?.response?.errors?.[0]?.code] ?? '读取或恢复版本失败，请重试。';

  const tagName = id => app.store.getById('tags', String(id))?.name() ?? '#' + id;

  function revisionButton(row, { current, selected, disabled, onclick, title }) {
    const iso = row.createdAt.replace(' ', 'T') + 'Z';
    const author = row.authorName || row.authorId && (app.store.getById('users', String(row.authorId))?.displayName() || '#' + row.authorId);
    return m('button.Button.Button--link.ExtRevision-toggle[type=button]', {
      disabled, 'aria-expanded': String(selected), onclick,
    }, [
      m('strong', (current ? '当前版本 #' : '版本 #') + row.id),
      m('span', { title: title || author }, title || author),
      m('small', [
        title && author && m('span', { title: author }, author),
        m('time', { datetime: iso }, date.format(new Date(iso))),
      ]),
      m('i.fas[aria-hidden=true]', { className: selected ? 'fa-chevron-up' : 'fa-chevron-down' }),
    ]);
  }
  window.ExtCommunity.revisionButton = revisionButton;

  // LCS for the changed region. Large replacements fall back to two complete text blocks.
  function lineDiff(before, after) {
    const a = before ? before.split('\n') : [], b = after ? after.split('\n') : [];
    let top = 0, tail = 0;
    while (top < a.length && top < b.length && a[top] === b[top]) top++;
    while (tail < a.length - top && tail < b.length - top && a[a.length - tail - 1] === b[b.length - tail - 1]) tail++;
    const h = a.length - top - tail, w = b.length - top - tail;
    const groups = [];
    const add = (kind, line) => {
      let group = groups[groups.length - 1];
      if (group?.kind !== kind) groups.push(group = { kind, lines: [] });
      group.lines.push(line);
    };
    for (let i = 0; i < top; i++) add('same', a[i]);
    if (h && w && (h + 1) * (w + 1) <= 250000) {
      const row = w + 1, lengths = new Uint32Array((h + 1) * row);
      for (let i = h - 1; i >= 0; i--) for (let j = w - 1; j >= 0; j--) {
        const n = i * row + j;
        lengths[n] = a[top + i] === b[top + j] ? lengths[n + row + 1] + 1 : Math.max(lengths[n + row], lengths[n + 1]);
      }
      let i = 0, j = 0;
      while (i < h || j < w) {
        if (i < h && j < w && a[top + i] === b[top + j]) { add('same', a[top + i++]); j++; }
        else if (i < h && (j === w || lengths[(i + 1) * row + j] >= lengths[i * row + j + 1])) add('remove', a[top + i++]);
        else add('add', b[top + j++]);
      }
    } else {
      for (let i = top; i < top + h; i++) add('remove', a[i]);
      for (let j = top; j < top + w; j++) add('add', b[j]);
    }
    for (let i = a.length - tail; i < a.length; i++) add('same', a[i]);
    return groups;
  }
  window.ExtCommunity.RevisionDiff = {
    view({ attrs, state }) {
      const { base, candidate } = attrs;
      if (base !== state.base || candidate !== state.candidate) {
        state.base = base;
        state.candidate = candidate;
        state.lines = lineDiff(base?.content ?? '', candidate.content);
      }
      const oldTags = new Set((base?.tagIds ?? []).map(String)), tags = new Set(candidate.tagIds.map(String));
      const removed = [...oldTags].filter(id => !tags.has(id)), added = [...tags].filter(id => !oldTags.has(id));
      return m('.ExtRevisionDiff', [
        base?.title !== candidate.title && m('p', [base?.title && m('del', base.title), ' ', m('ins', candidate.title)]),
        (removed.length + added.length > 0) && m('p.ExtWiki-reviewTags', [
          ...removed.map(id => m('del', '− ' + tagName(id))), ...added.map(id => m('ins', '+ ' + tagName(id))),
        ]),
        ...state.lines.map(({ kind, lines }) => {
          if (kind === 'same' && lines.length > 5) return m('details', [
            m('summary', lines.length + ' 行未修改'), m('pre', lines.join('\n')),
          ]);
          const sign = kind === 'add' ? '+ ' : kind === 'remove' ? '− ' : '  ';
          return m('pre', { className: 'ExtRevisionDiff-' + kind }, lines.map(line => sign + line).join('\n'));
        }),
      ]);
    },
  };

  app.initializers.add('local-ext-owner-revisions', () => {
    const Modal = flarum.reg.get('core', 'common/components/Modal');
    class History extends Modal {
      className() { return 'ExtOwnerHistory-modal Modal--large'; }
      oninit(vnode) {
        super.oninit(vnode);
        this.list = createPagedList(cursor => request(this.url('', cursor)),
          () => !this.removed && this.attrs.current());
        this.load();
      }
      onremove(vnode) { this.removed = true; super.onremove?.(vnode); }
      title() { return '历史版本'; }
      url(suffix, cursor = null) {
        const params = new URLSearchParams(this.attrs.params || {});
        if (cursor) params.set('before', cursor);
        const query = params.toString();
        return this.attrs.path + suffix + (query ? '?' + query : '');
      }
      hide() { if (!this.writing) super.hide(); }

      async load(cursor) {
        await this.list.load(cursor);
        if (this.removed) return;
        if (this.list.failure) notifyError(explain(this.list.failure.error));
        m.redraw();
      }

      async inspect(id) {
        this.selected = this.selected?.id === id ? null : { id };
        const selected = this.selected;
        if (!selected) return;
        try {
          const { data } = await request(this.url('/' + id));
          if (this.removed || this.selected !== selected) return;
          selected.detail = data;
          this.head = data.headId ?? data.restore?.expected?.headId ?? this.head;
          if (this.attrs.snapshot) {
            selected.base = this.attrs.original();
            selected.choice = this.attrs.snapshot(data);
          }
        } catch (error) {
          if (this.selected === selected && !this.removed) {
            this.selected = null;
            notifyError(explain(error));
          }
        } finally { m.redraw(); }
      }

      useText(detail) {
        if (!this.attrs.current()) return;
        if (this.attrs.dirty() && !window.confirm('用所选版本替换编辑器里尚未保存的修改？')) return;
        if (this.attrs.apply(detail) !== false) this.hide();
      }

      textDetail() {
        const selected = this.selected;
        const { detail, base, choice } = selected;
        if (!choice) return m('p', '此版本已删除模板。');
        const current = Number(detail.headId) === detail.id;
        const warning = this.attrs.warning?.(detail);
        if (this.attrs.renderText) {
          const mode = selected.mode || '阅读';
          return [
            m('nav.ExtOwnerHistory-actions[aria-label=版本视图]', ['阅读', ...(!current ? ['改动'] : []), '源码'].map(label =>
              m('button.Button[type=button]', { 'aria-pressed': String(mode === label), className: mode === label ? 'Button--primary' : '',
                onclick: () => selected.mode = label }, label))),
            mode === '阅读' ? this.attrs.renderText(detail)
              : m('.ExtOwnerHistory-preview', { tabindex: 0 }, mode === '改动'
                ? m(window.ExtCommunity.RevisionDiff, { base, candidate: choice }) : m('pre', choice.content)),
            warning && m('p', warning),
            !current && button('以此版本编辑', () => this.useText(detail), false, true),
          ];
        }
        const compare = !current && !selected.source;
        return [
          m('.ExtOwnerHistory-preview', { tabindex: 0, 'aria-label': compare ? '与打开编辑器时的版本对比' : '版本原文' },
            compare ? m(window.ExtCommunity.RevisionDiff, { base, candidate: choice }) : [
              choice.title && m('strong', choice.title),
              choice.content ? m('pre', choice.content) : m('p', '正文为空。'),
            ]),
          warning && m('p', warning),
          !current && m('.ExtOwnerHistory-actions', [
            button(compare ? '查看原文' : '查看差异', () => { selected.source = compare; }),
            button('以此版本编辑', () => this.useText(detail), false, true),
          ]),
        ];
      }

      async apply(reload) {
        if (this.writing || !this.attrs.current()) return;
        if (this.attrs.dirty() && !window.confirm(reload ? '重新载入草稿会替换尚未保存的修改。继续吗？'
          : '用这个版本替换当前草稿及尚未保存的修改？')) return;
        const { path, draftPath, applyDraft } = this.attrs;
        const { detail } = this.selected;
        this.writing = true;
        try {
          const { data } = reload ? await request(draftPath) : await request(path + '/' + detail.id + '/restore',
            'POST', { expected: detail.restore.expected });
          if (this.attrs.current()) applyDraft(data);
          if (!this.removed) super.hide();
          notifySuccess(reload ? '已重新载入草稿。' : '已恢复到草稿，可以继续编辑或发布。');
        } catch (error) {
          this.conflict = error?.response?.errors?.[0]?.code === 'revision_restore_conflict';
          notifyError(explain(error));
        } finally { this.writing = false; m.redraw(); }
      }

      draftDetail(detail) {
        const { document, design } = detail.snapshot;
        const { available, expected, reason } = detail.restore;
        const overview = document
          ? ['主页', ...(document.tabs ?? []).map(tab => tab.title)].join(' · ') + '，共 ' + document.cards.length + ' 个展柜。'
          : design?.name;
        const details = overview ? [m('p', overview)] : [];
        if (this.conflict || (available && expected.draftRevision !== this.attrs.revision())) {
          details.push(m('p', messages.revision_restore_conflict), button('重新载入草稿', () => this.apply(true), this.writing));
        } else if (!available) {
          details.push(m('p', messages[reason] ?? '这个版本暂时无法恢复。'));
        } else if (detail.id !== expected.headId) {
          details.push(
            m('p', this.attrs.dirty() ? '恢复将替换当前草稿及编辑器里尚未保存的修改。' : '恢复将用这个版本替换当前草稿。'),
            button('恢复为草稿', () => this.apply(false), this.writing, true),
          );
        }
        return details;
      }

      version(row) {
        const selected = this.selected?.id === row.id;
        const detail = selected && this.selected.detail;
        const current = row.id === (this.head ?? this.list.items[0].id);
        return m('li', { key: row.id }, [
          revisionButton(row, { current, selected, disabled: this.writing, onclick: () => this.inspect(row.id) }),
          selected && !detail && m('p[role=status]', '正在读取版本…'),
          detail && m('section.ExtOwnerHistory-detail', {
            oncreate: ({ dom }) => dom.parentElement.scrollIntoView({ block: 'nearest' }),
          }, this.attrs.snapshot ? this.textDetail() : this.draftDetail(detail)),
        ]);
      }

      content() {
        return m('.Modal-body.ExtOwnerHistory', [
          this.list.items?.length ? m('ul.ExtOwnerHistory-list', this.list.items.map(row => this.version(row))) : null,
          this.list.busy ? m('p[role=status]', '正在读取版本…') : null,
          !this.list.busy && !this.list.failure && this.list.items?.length === 0 ? m('p', '暂无已发布版本。') : null,
          this.list.failure ? button('重试', () => this.load(this.list.failure.cursor), this.writing)
            : this.list.nextCursor ? button('加载更多', () => this.load(this.list.nextCursor), this.list.busy || this.writing) : null,
        ]);
      }
    }
    window.ExtCommunity.openTextHistory = options => app.modal.show(History, options, true);
    window.ExtCommunity.openOwnerHistory = (options, nested = false) => app.modal.show(History, options, nested);
  });
})();
