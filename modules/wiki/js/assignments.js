(() => {
  'use strict';
  const note = (type, text) => app.alerts.show({ type }, text);
  const button = (label, onclick, disabled = false, style = '') =>
    m('button.Button[type=button]', { onclick, disabled, className: style }, label);
  const issue = error => ({
    assignment_missing: '约稿已撤销或稿件已收录，请刷新。',
    assignment_changed: '约稿已有变化，请刷新后再次确认。',
    assignment_exists: '已向该成员发出同名约稿。',
    assignment_user_missing: '没有找到该用户，请输入用户名。',
    assignment_entry_missing: '请填写可见、可收录的帖子编号。',
    permission_denied: '你没有此操作的权限。',
  })[error?.response?.errors?.[0]?.code] ?? window.ExtWikiEditions.failure(error);
  const request = (...args) => window.ExtWikiEditions.request(...args);

  class Queue {
    oninit({ attrs }) {
      this.attrs = attrs;
      this.items = [];
      this.username = this.title = this.source = '';
      this.path = attrs.book ? '/manuscripts/' + attrs.book.id + '/assignments' : '/assignments';
      this.load();
    }
    onremove() { this.gone = true; }
    async load(before) {
      this.loading = true;
      this.problem = null;
      const params = new URLSearchParams();
      if (before) params.set('before', before);
      if (this.attrs.chapter) params.set('chapterId', this.attrs.chapter.id);
      try {
        const data = await request(this.path + (params.size ? '?' + params : ''));
        this.items = before ? this.items.concat(data.items) : data.items;
        this.next = data.next;
        this.editing = null;
      } catch (e) { this.problem = issue(e); }
      finally { this.loading = false; if (!this.gone) m.redraw(); }
    }
    async send(row, method) {
      if (this.busy || this.loading) return;
      if (method === 'DELETE' && !window.confirm('撤销这项约稿？已发表的帖子和个人草稿会保留。')) return;
      let body;
      if (row) {
        body = { revision: row.revision };
        if (method === 'PATCH') {
          const match = this.source.trim().match(/^(?:(?:https?:\/\/[^/]+)?(?:\/[^/]+)*\/d\/|#)?([1-9][0-9]{0,9})(?:[-/?#].*)?$/);
          if (!match) return note('warning', '请填写帖子编号或讨论链接。');
          body.entryId = match[1];
        }
      } else {
        body = { chapterId: this.attrs.chapter.id, revisionId: this.attrs.book.revision,
          username: this.username.trim().replace(/^@/, ''), title: this.title.trim() };
      }
      this.busy = true;
      try {
        await request(row ? '/assignments/' + row.id : this.path, body, method);
        this.username = this.title = this.source = '';
        note('success', method === 'DELETE' ? '已撤销约稿。' : row ? '已提交稿件，等待编辑收录。' : '已加入对方的待稿列表。');
        if (!this.gone) await this.load();
      } catch (e) {
        note('error', issue(e));
        if (row && !this.gone && [404, 409].includes(Number(e.status))) await this.load();
      } finally { this.busy = false; if (!this.gone) m.redraw(); }
    }
    async write(row) {
      const composer = app.composer;
      try {
        if (!await composer.load(() => flarum.reg.asyncModuleImport('flarum/forum/components/DiscussionComposer'), { extEditorial: {
          assignment: row.id, revision: row.revision, title: row.book, owner: app.session.user,
        } })) return;
        const body = composer.body;
        await composer.show();
        await composer.editorReady();
        if (composer.body === body && !composer.fields.title()) composer.fields.title(row.title);
        m.redraw();
      } catch { note('error', '未能打开编辑器，请重试。'); }
    }
    include(source) {
      const { book, chapter, close } = this.attrs;
      if (!book.chapters.includes(chapter) || !book.can(chapter) || book.gone) return;
      if (book.chapters.some(c => c.entries.some(e => e.id === source.id))) return note('info', '该篇已在目录中。');
      book.selected = chapter.id;
      book.add([source]);
      if (chapter.entries.some(e => e.id === source.id)) {
        close();
        note('success', '已放入当前分组，保存目录后完成收录。');
      }
    }
    field(key, label, limit) {
      return m('input.FormControl[type=text]', { value: this[key], maxlength: limit, placeholder: label,
        'aria-label': label, disabled: this.busy, oninput: e => this[key] = e.target.value,
        onkeydown: e => { if (e.key === 'Enter') e.preventDefault(); } });
    }
    item(row) {
      const mine = !this.attrs.book;
      const blocked = this.busy || this.loading;
      const caption = (mine ? row.book : row.username ? '@' + row.username : '成员') + (row.issue ? ' · ' + row.issue : '');
      return m('.ExtEditions-row', { key: row.id }, [
        m('div', [
          m('strong', row.title),
          row.cutoffAt && m('small', [new Date(row.cutoffAt).toLocaleString() + ' 截稿',
            row.locked || Date.parse(row.cutoffAt) <= Date.now() ? ' · 迟交需编辑手动收录' : '']),
          m('small', [caption, ' · ', row.source
            ? m('a', { href: app.route('discussion', { id: row.source.id }), target: '_blank', rel: 'noopener' }, row.source.title)
            : row.submitted ? '稿件暂不可见' : '待稿']),
        ]),
        m('.ExtEditions-actions', [
          mine && !row.submitted && button('写一篇', () => this.write(row), blocked, 'Button--primary'),
          mine && this.editing !== row.id && button(row.submitted ? '更换稿件' : '提交帖子', () => {
            this.source = ''; this.editing = row.id;
          }, blocked),
          !mine && row.source && button('收录', () => this.include(row.source), blocked, 'Button--primary'),
          button(mine ? '退出' : '撤销', () => this.send(row, 'DELETE'), blocked, 'Button--link'),
        ]),
        this.editing === row.id && m('.ExtEditions-actions', [
          this.field('source', '已发表的帖子编号或链接', 500),
          button('确认提交', () => this.send(row, 'PATCH'), blocked || !this.source.trim(), 'Button--primary'),
          button('取消', () => this.editing = null, blocked),
        ]),
      ]);
    }
    view() {
      const editor = !!this.attrs.book;
      return m('section.ExtGrants', [
        editor ? [
          this.field('username', '用户名', 100), this.field('title', '稿件题目', 200),
          button('邀请撰稿', () => this.send(null, 'POST'),
            this.busy || this.loading || !this.username.trim() || !this.title.trim(), 'Button--primary'),
          m('small', '对方可在「待办 → 协作」查看约稿。邀请不会授予编排、改写原文或发布权限。'),
        ] : m('h2', '我的约稿'),
        this.items.length ? m('div', this.items.map(item => this.item(item)))
          : !editor && !this.loading && !this.problem && m('small', '暂无约稿。'),
        this.problem ? m('p[role=alert]', [this.problem, button('重试', () => this.load())])
          : this.loading ? m('small[role=status]', '正在读取…')
          : this.next && button('加载更多', () => this.load(this.next), this.busy),
      ]);
    }
  }

  app.initializers.add('local-ext-assignments', () => {
    // Attach an invitation to the composer's own submission, even if the editor has left the desk by the time it succeeds.
    const targets = new WeakMap();
    const { extend } = flarum.reg.get('core','common/extend');
    flarum.reg.onLoad('core','forum/components/DiscussionComposer', module => {
      extend((module.default ?? module).prototype, 'data', function (data) {
        const target = this.attrs.extEditorial;
        if (target) targets.set(data, { ...target, owner: app.session.user });
      });
    });
    extend(flarum.reg.get('core','common/Model').prototype, 'save', function (promise, data) {
      const target = targets.get(data);
      if (!target || this.data.type !== 'discussions') return;
      targets.delete(data);
      promise.then(discussion => {
        if (app.session.user !== target.owner || !discussion.id()) return;
        const entryId = String(discussion.id());
        const desk = window.ExtEditorial;
        let busy = false, alert, receipt;
        const send = async () => {
          if (busy || app.session.user !== target.owner) return;
          busy = true;
          try {
            if (target.assignment) {
              await request('/assignments/' + target.assignment, { entryId, revision: target.revision }, 'PATCH');
            } else {
              if (!receipt) {
                const d = await request('/manuscripts/' + target.manuscript);
                const action = d.proofId || d.auto || d.lockedAt ? 'suggest' : 'add';
                const body = { version: d.version, revisionId: d.revisionId, chapter: target.chapter, entries: [entryId], action };
                body.requestId = desk.retryKey(target, body);
                receipt = { id: target.manuscript, body };
              }
              await desk.submit(receipt, receipt.body);
            }
            app.alerts.dismiss(alert);
            const controls = target.assignment ? [] : [m(flarum.reg.get('core','common/components/Link'), {
              href: desk.route(target.publication, target.manuscript) + '?chapter=' + encodeURIComponent(target.chapter),
              className: 'Button Button--link',
            }, '查看目录')];
            app.alerts.show({ type: 'success', controls }, target.assignment ? '已交稿。' : receipt.body.action === 'suggest' ? '已送待选。' : '已加入栏目。');
          } catch (e) {
            if (Number(e.status) === 409) receipt = null;
            note('error', issue(e));
          } finally { busy = false; }
        };
        alert = app.alerts.show({ type: 'info', controls: [button(target.assignment ? '交稿' : '加入栏目', send, false, 'Button--link')] },
          '帖子已发表 · ' + target.title);
      }, () => {});
    });
    class Invite extends flarum.reg.get('core', 'common/components/Modal') {
      className() { return 'ExtBook-invite'; }
      title() { return '约稿 · ' + this.attrs.chapter.title + (this.attrs.book.data.label ? ' · ' + this.attrs.book.data.label : ''); }
      content() {
        return m('.Modal-body', m(Queue, { book: this.attrs.book, chapter: this.attrs.chapter, close: () => this.hide() }));
      }
    }
    window.ExtAssignments = {
      inbox: () => app.session.user && m(Queue),
      invite: (book, chapter) => button('约稿', () => {
        if (!book.savedRules.has(chapter.id)) {
          return note('info', '请先保存新分组，再邀请撰稿。');
        }
        app.modal.show(Invite, { book, chapter });
      }, book.busy, 'Button--link'),
    };
  });
})();
module.exports = {};
