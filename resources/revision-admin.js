(() => {
  'use strict';

  const {api, tab, work, button, field, select} = window.ExtCommunity;
  const RevisionHistory = {
    oninit({ attrs }) {
      Object.assign(this, {types: {}, items: [], kind: attrs.kind ?? '', subject: attrs.subject ?? '', detail: null});
      this.load();
    },
    load(before) {
      return work(this, async () => {
        const query = new URLSearchParams();
        if (this.kind) query.set('kind', this.kind);
        if (this.subject.trim()) query.set('subject', this.subject.trim());
        if (before) query.set('before', before);
        const response = await api('/admin/revisions?' + query);
        this.items = before ? [...this.items, ...response.data] : response.data;
        this.types = response.meta.types;
        this.next = response.meta.next;
        this.detail = null;
      });
    },
    inspect(row) {
      if (this.detail?.id == row.id) { this.detail = null; return; }
      return work(this, async () => {
        const query = new URLSearchParams({kind: row.kind, subject: row.subject});
        const response = await api('/admin/revisions/' + row.id + '?' + query);
        this.detail = response.data;
      });
    },
    restoreDraft(row, attrs) {
      if (!window.confirm(attrs.confirmRestore || '用这个版本替换当前草稿？发布中的内容会继续显示。')) return;
      return work(attrs.editorState ?? this, async () => {
        await api('/admin/revisions/' + row.id + '/restore', 'POST', {expected: this.detail.restore.expected}, {
          messages: {revision_restore_conflict: '草稿或发布版本已更新。请重新打开版本再恢复。'},
        });
        this.detail = null;
        if (attrs.afterRestore) await attrs.afterRestore();
        app.alerts.show({type: 'success'}, '已将所选版本写入草稿。可在原编辑器中查看和发布。');
      });
    },
    view({ attrs }) {
      const scoped = Boolean(attrs.kind && attrs.subject);
      const busy = this.busy || attrs.editorState?.busy;
      const expected = this.detail?.restore?.expected;
      const stale = scoped && expected && attrs.draftRevision !== expected.draftRevision;
      return m('section.ExtRevisionPanel', [
        !scoped && m('header.ExtRevisionPanel-heading', [m('h2', '版本历史'),
          m('a.Button.Button--link', {href: app.forum.attribute('baseUrl') + '/wiki/proposals'}, '审核修订提案')]),
        !scoped && m('form.ExtRevisionPanel-filter', {onsubmit: event => { event.preventDefault(); this.load(); }}, [
          select('模块', this.kind, [['', '全部'], ...Object.entries(this.types)], value => { this.kind = value; }),
          field('对象标识', this.subject, value => { this.subject = value; }),
          m('button.Button.Button--primary[type=submit]', {disabled: this.busy}, '查询'),
        ]),
        this.items.map(row => m('section.ExtRevisionPanel-row', {key: row.id}, [
          m('button.Button.Button--link', {disabled: busy, onclick: () => this.inspect(row),
            'aria-expanded': String(this.detail?.id == row.id)}, (row.typeName || this.types[row.kind] || row.kind) + ' · ' + (row.label || row.subject) + ' · #' + row.id),
          m('small', [row.authorName && row.authorName + ' · ',
            m('time', {datetime: row.created_at.replace(' ', 'T') + 'Z'}, row.created_at + ' UTC')]),
          this.detail?.id == row.id ? m('div.ExtRevisionPanel-detail', [
            attrs.renderPreview && this.detail.preview ? attrs.renderPreview(this.detail.preview)
              : [
                row.entryId && m('.ExtRevisionPanel-actions', [
                  m('a.Button.Button--link', { href: app.forum.attribute('baseUrl') + '/d/' + row.entryId }, '原文'),
                  m('a.Button.Button--link', { href: app.forum.attribute('baseUrl') + '/wiki/history/' + row.entryId + '?revision=' + row.id }, '版本对比'),
                  m('a.Button.Button--link', { href: app.forum.attribute('baseUrl') + '/wiki/proposals?entryId=' + row.entryId }, '本篇提案'),
                ]),
                m('details', [m('summary', '技术详情'), m('pre', JSON.stringify(this.detail.preview ?? this.detail.snapshot, null, 2))]),
              ],
            stale ? m('p[role=status]', '草稿已更新，请重新载入后再恢复。')
              : expected && (scoped ? attrs.canRestore(this.detail) : this.detail.id !== expected.headId)
                ? button('恢复为草稿', () => this.restoreDraft(row, attrs), busy) : null,
          ]) : null,
        ])),
        this.busy ? m('p[role=status]', '正在读取版本…') : null,
        !this.busy && !this.error && !this.items.length ? m('p', '没有符合条件的已发布版本。') : null,
        this.next ? button('加载更多', () => this.load(this.next), busy) : null,
      ]);
    },
  };
  window.ExtCommunity.RevisionHistory = RevisionHistory;
  tab('admin', 'revision-history', '版本历史', RevisionHistory);
})();
