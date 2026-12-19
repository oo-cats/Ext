(() => {
  'use strict';

  const core = name => flarum.reg.get('core', name);
  const button = (text, onclick, disabled = false, style = '') =>
    m('button.Button[type=button]', { onclick, disabled, className: style }, text);
  const notify = (type, text) => app.alerts.show({ type }, text);
  const send = (path, method, body, signal) => app.request({
    url: app.forum.attribute('apiUrl') + path, method, body, signal, background: true, errorHandler() {},
  }).then(r => r.data);

  app.initializers.add('local-ext-catalogue-grants', () => {
    class Members extends core('common/components/Modal') {
      oninit(vnode) {
        super.oninit(vnode);
        this.path = '/ext/wiki/catalogues/' + this.attrs.catalogue + '/grants';
        this.reset();
        this.update();
      }
      className() { return 'ExtGrantMembers'; }
      title() { return '刊物成员'; }
      onremove(vnode) {
        this.closed = true;
        this.reset();
        super.onremove?.(vnode);
      }
      reset() {
        clearTimeout(this.timer);
        this.search?.abort();
        this.query = '';
        this.matches = [];
        this.message = '';
        this.member = null;
      }
      find(query) {
        this.reset();
        this.query = query;
        if (!query.trim()) return;
        const search = this.search = new AbortController();
        this.timer = setTimeout(async () => {
          const params = new URLSearchParams({ 'filter[q]': query.trim(), 'page[limit]': '6', 'fields[users]': 'username' });
          try {
            const users = await send('/users?' + params, 'GET', undefined, search.signal);
            if (search.signal.aborted) return;
            this.matches = users.map(u => ({ id: String(u.id), username: u.attributes.username }));
            if (!this.matches.length) this.message = '没有找到匹配的用户。';
          } catch {
            if (!search.signal.aborted) this.message = '暂时无法查找用户。';
          } finally { if (!this.closed) m.redraw(); }
        }, 220);
      }
      open(user) {
        this.reset();
        const record = this.data.items.find(item => item.id === user.id);
        this.member = { ...user, edit: false, publish: false, version: null, ...record, chapters: new Set(record?.chapters) };
      }
      async update(method = 'GET') {
        if (this.busy) return;
        const member = this.member;
        const write = method !== 'GET';
        if (method === 'DELETE' && !window.confirm('移除 @' + member.username + ' 的刊物权限？')) return;
        this.busy = true;
        try {
          const body = write ? { revisionId: this.data.revisionId, version: member.version } : undefined;
          if (method === 'PUT') Object.assign(body, {
            edit: member.edit, publish: member.publish, chapters: member.edit ? [] : Array.from(member.chapters),
          });
          this.data = await send(this.path + (write ? '/' + member.id : ''), method, body);
          this.reset();
          this.stale = false;
          if (write) notify('success', method === 'DELETE' ? '已移除刊物权限。' : '已保存刊物权限。');
        } catch (error) {
          const code = error?.response?.errors?.[0]?.code;
          if (code === 'grant_conflict' || code === 'catalogue_conflict') this.stale = true;
          if (!this.closed) notify('error', this.stale ? '成员或章节已有变动，请重新载入后核对。'
            : code === 'grant_member_invalid' ? '用户不存在或已是站点管理员。' : '无法更新成员列表，请重试。');
        } finally { this.busy = false; if (!this.closed) m.redraw(); }
      }
      edit() {
        const user = this.member;
        const check = (label, checked, change) => m('label.ExtGrants-check', [
          m('input[type=checkbox]', { disabled: this.busy, checked, onchange: e => change(e.target.checked) }), label,
        ]);
        return [
          m('strong', '@' + user.username),
          check('整刊编排', user.edit, value => { user.edit = value; }),
          !user.edit && this.data.chapters.length > 0 && m('fieldset.ExtGrants-chapters', [
            m('legend', '仅编排指定栏目，不含下级栏目'),
            ...this.data.chapters.map(chapter => check(chapter.title, user.chapters.has(chapter.id),
              value => value ? user.chapters.add(chapter.id) : user.chapters.delete(chapter.id))),
          ]),
          check('发布、重试和切换版本', user.publish, value => { user.publish = value; }),
          m('small', '刊物成员可查看目录。编排与发布互相独立，原帖的编辑与审核权限保持不变。'),
          m('.ExtGrants-actions', [
            button('保存', () => this.update('PUT'), this.busy || this.stale || !(user.edit || user.publish || user.chapters.size), 'Button--primary'),
            button('取消', () => this.reset(), this.busy),
            user.version && button('移除权限', () => this.update('DELETE'), this.busy || this.stale, 'Button--danger'),
          ]),
        ];
      }
      content() {
        const data = this.data;
        return m('.Modal-body.ExtGrants', [
          this.busy && !data && m(core('common/components/LoadingIndicator')),
          (this.stale || !data) && !this.busy && button('重新载入', () => this.update()),
          data && (this.member ? this.edit() : [
            m('input.FormControl[type=search]', { placeholder: '按用户名添加成员', 'aria-label': '查找用户', value: this.query,
              oninput: e => this.find(e.target.value), disabled: this.busy,
              onkeydown: e => { if (e.key === 'Enter') e.preventDefault(); } }),
            this.message && m('small[role=status]', this.message),
            ...this.matches.map(user => button('@' + user.username, () => this.open(user), this.busy, 'Button--link')),
            !this.query && !data.items.length && m('small', '还没有协作成员。管理员始终拥有全部权限。'),
            !this.query && data.items.map(user => m('.ExtGrants-member', { key: user.id }, [
              m('div', [m('strong', '@' + user.username), m('small', [
                user.edit ? '整刊编排' : user.chapters.length ? user.chapters.length + ' 个栏目' : '',
                user.publish ? '发布版本' : '',
              ].filter(Boolean).join(' · '))]),
              button('调整', () => this.open(user), this.busy),
            ])),
          ]),
        ]);
      }
    }

    window.ExtCatalogueGrants = catalogue =>
      catalogue && catalogue !== 'new' && button('刊物成员', () => app.modal.show(Members, { catalogue }));
  });
})();
