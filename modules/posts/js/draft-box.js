(() => {
  'use strict';

  const { request, changed, errorCode, beginSwitch, mutate, open, DraftOpenError } = window.ExtDrafts;
  const { button, createPagedList, notifySuccess, notifyError } = window.ExtCommunity;
  const viewer = () => app.session.user?.id();
  const labels = { discussion: '新主题', reply: '普通回复', short: '嵌套回复', wiki: 'Wiki 编辑', playlist: '歌单编辑', edit: '修改楼层' };
  const status = {
    discussion_unavailable: '讨论不可用', target_unavailable: '回复目标不可用',
    reply_unavailable: '此讨论目前无法回复', edit_unavailable: '此楼层目前无法编辑',
  };
  const path = row => '/' + row.id;

  app.initializers.add('local-ext-draft-box', () => {
    const registry = flarum.reg;
    const Modal = registry.get('core', 'common/components/Modal');
    const Page = registry.get('core', 'common/components/Page');

    class DraftRecovery extends Modal {
      className() { return 'ExtDraft-text'; }
      title() { return '草稿正文'; }
      content() {
        const { record, convert } = this.attrs;
        return m('.Modal-body', [
          m('p', status[record.target.state] ?? '暂时无法恢复提案，可以复制以下草稿正文。'),
          record.draft.content.trim() === '' && m('p', record.draft.content === '' ? '已清空正文' : '仅含空白'),
          m('textarea.FormControl[readonly][rows=9]', {
            'aria-label': '草稿正文', value: record.draft.content, onfocus: event => event.currentTarget.select(),
          }),
          record.target.canConvert && convert ? m('.ExtDraft-recoveryActions', button('转为普通回复', () => {
            this.hide();
            convert();
          }, false, true)) : null,
        ]);
      }
    }

    class DraftBox extends Page {
      oninit(vnode) {
        super.oninit(vnode);
        app.setTitle('草稿箱');
        this.onDraftChange = () => this.load();
        document.addEventListener('ext:drafts-changed', this.onDraftChange);
        this.syncViewer();
      }

      onbeforeupdate(vnode) {
        this.syncViewer();
        return super.onbeforeupdate?.(vnode);
      }

      syncViewer() {
        const actor = viewer();
        if (this.list && this.actor === actor) return;
        this.actor = actor;
        const list = createPagedList(cursor => {
          const params = new URLSearchParams({ limit: '20' });
          if (cursor !== null) params.set('cursor', cursor);
          return request('?' + params);
        }, () => !this.removed && viewer() === actor && this.list === list);
        this.list = list;
        if (actor) this.load();
      }

      onremove(vnode) {
        this.removed = true;
        document.removeEventListener('ext:drafts-changed', this.onDraftChange);
        super.onremove(vnode);
      }

      async load(cursor = null, retry = false) {
        const list = this.list;
        if (!this.actor) return;
        if (list.busy) {
          if (cursor === null && !retry) list.refreshPending = true;
          return;
        }
        const response = await (retry ? list.retry() : list.load(cursor));
        if (this.removed || this.list !== list) return;
        if (list.refreshPending) {
          list.refreshPending = false;
          return this.load();
        }
        m.redraw();
        return response;
      }

      async work(row, action) {
        if (this.busy) return;
        this.busy = row.id;
        const list = this.list;
        try {
          await action(() => !this.removed && viewer() === this.actor && this.list === list);
        } catch (error) {
          if (this.removed || viewer() !== this.actor || this.list !== list) return;
          if (changed(error) || errorCode(error) === 'draft_not_found') {
            const response = await this.load();
            if (!this.removed && this.list === list && viewer() === this.actor) {
              notifyError(response ? '草稿状态已变化，已刷新列表。' : '草稿状态已变化。');
            }
          } else if (errorCode(error) === 'draft_reply_unavailable') {
            await this.load();
            if (!this.removed && this.list === list && viewer() === this.actor) notifyError('此讨论目前无法回复。');
          } else {
            notifyError(error instanceof DraftOpenError ? error.message : '草稿操作失败，请重试。');
          }
        } finally {
          this.busy = null;
          m.redraw();
        }
      }

      resume(row, convert = false) {
        return this.work(row, async current => {
          const intent = beginSwitch();
          if (convert) {
            await mutate(row, 'PATCH');
            if (!current()) return;
          }
          const { data } = await request(path(row));
          if (!current() || !intent.current()) return;
          if (data.target.state !== 'ready') {
            app.modal.show(DraftRecovery, { record: data, convert: () => this.resume(data, true) });
            return;
          }
          if (await open(data, intent) === null && current() && intent.current()) {
            app.modal.show(DraftRecovery, { record: data });
          }
        });
      }

      view() {
        const list = this.list;
        const disabled = this.busy || list.busy;
        const rows = (list.items ?? []).map(row => {
          const ready = row.target.state === 'ready';
          const discussion = row.target.title;
          const floor = row.target.number ? ' · #' + row.target.number : '';
          return m('li.ExtDraft-row', { key: row.id }, [
            m('.ExtDraft-info', [
              m('strong', row.summary || '无摘要'),
              m('small', [labels[row.scene], discussion ? ' · ' + discussion + floor : '', ' · ', new Date(row.updatedAt).toLocaleString()]),
              ready ? null : m('span.ExtDraft-targetStatus', status[row.target.state]),
            ]),
            m('.ExtDraft-rowActions', [
              button(ready ? '继续编辑' : '查看草稿正文', () => this.resume(row), disabled, true),
              m('button.Button.Button--icon.Button--link[type=button]', {
                disabled, title: '删除草稿', 'aria-label': '删除草稿：' + (row.summary || labels[row.scene]),
                onclick: () => {
                  if (!window.confirm('删除这份草稿？')) return;
                  this.work(row, async current => {
                    await mutate(row, 'DELETE');
                    if (!current()) return;
                    list.replace(list.items.filter(draft => draft.id !== row.id));
                    notifySuccess('草稿已删除。');
                  });
                },
              }, m('i.icon.fas.fa-trash-alt', { 'aria-hidden': 'true' })),
            ]),
          ]);
        });

        return m('.ExtPage.ExtDraft-box.container', [
          m('header.ExtPage-heading', m('h1', '草稿箱')),
          app.session.user ? [
            list.busy ? m('p[role=status]', '正在读取草稿…') : null,
            list.failure ? m('p[role=alert]', ['读取草稿失败。 ', button('重试', () => this.load(null, true), disabled)]) : null,
            rows.length ? m('ul.ExtDraft-rows', rows) : list.items && !list.busy && !list.failure ? m('p', '草稿箱是空的。') : null,
            list.nextCursor && !list.failure ? button('加载更多', () => this.load(list.nextCursor), disabled) : null,
          ] : m('p', '登录后可查看自己的草稿。'),
        ]);
      }
    }

    app.routes['ext.drafts'] = { path: '/drafts', component: DraftBox };
  });
})();

module.exports = {};
