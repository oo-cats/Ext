(() => {
  'use strict';
  const ops = window.extOperations;
  const reg = flarum.reg;

  // Only a selected member or an explicit ID can be submitted by the containing form.
  let seq = 0;
  class MemberField {
    oninit({ attrs }) {
      this.uid = 'ext-member-' + ++seq;
      this.text = this.value = attrs.value;
      this.scope = attrs.options.scope;
    }
    onbeforeupdate({ attrs }) {
      if (attrs.value !== this.value || this.scope !== attrs.options.scope) {
        this.close();
        this.scope = attrs.options.scope;
        this.text = this.value = attrs.value;
      }
    }
    close() {
      clearTimeout(this.timer);
      this.request = this.matches = null;
      this.index = -1;
    }
    onremove() { this.close(); }
    search(query) {
      this.close();
      if (!query || this.value || /^#?\d+$/.test(query)) return;
      const request = this.request = {};
      const actor = app.session.user;
      this.timer = setTimeout(async () => {
        try {
          const users = await window.ExtCommunity.findMembers(query);
          if (this.request !== request || actor !== app.session.user) return;
          this.matches = users;
          this.index = users.length ? 0 : -1;
        } catch {
          if (this.request === request) window.ExtCommunity.notifyError('会员查询失败，请重试或输入编号。');
        } finally { if (this.request === request) m.redraw(); }
      }, 220);
    }
    view({ attrs: { label, change, options } }) {
      const choose = member => {
        this.close();
        this.text = member.label + ' · #' + member.id;
        change(this.value = member.id);
        options.onSelect?.(member);
      };
      const valid = el => el.setCustomValidity(this.text && !this.value ? '请选择匹配的会员或输入会员编号。' : '');
      const open = !!this.matches?.length;
      return m('.ExtMemberField', { onfocusout: e => {
        if (!e.currentTarget.contains(e.relatedTarget)) this.close();
      } }, [
        m(options.caption ? 'label.ExtCommunity-field' : 'label.ExtMemberField-input', [
          options.caption && label,
          m('input.FormControl[type=text][role=combobox][autocomplete=off]', {
            value: this.text, disabled: options.disabled, required: options.required, maxlength: 100,
            placeholder: options.placeholder || label + '名称或编号', 'aria-label': label, 'aria-autocomplete': 'list',
            'aria-expanded': String(open), 'aria-controls': open ? this.uid : undefined,
            'aria-activedescendant': open ? this.uid + '-' + this.index : undefined,
            onupdate: v => valid(v.dom),
            oninput: e => {
              this.text = e.target.value;
              const q = this.text.trim();
              this.value = /^#?([1-9]\d{0,18})$/.exec(q)?.[1] || '';
              valid(e.target);
              change(this.value);
              this.search(e.isComposing ? '' : q);
            },
            oncompositionend: e => this.search(e.target.value.trim()),
            onfocus: () => this.search(this.text.trim()),
            onkeydown: e => {
              if (e.isComposing) return;
              if (e.key === 'Escape') { this.close(); return; }
              if (!open) return;
              if (e.key === 'Enter') { e.preventDefault(); choose(this.matches[this.index]); }
              if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                const size = this.matches.length;
                this.index = (this.index + (e.key === 'ArrowDown' ? 1 : -1) + size) % size;
                document.getElementById(this.uid + '-' + this.index)?.scrollIntoView({ block: 'nearest' });
              }
            },
          }),
        ]),
        this.matches && m('.ExtMemberField-menu[role=listbox]', { id: this.uid, 'aria-label': label }, this.matches.length
          ? this.matches.map((member, i) => m('button[type=button][role=option]', {
              id: this.uid + '-' + i, tabindex: -1, 'aria-selected': String(i === this.index),
              onmousedown: e => e.preventDefault(), onclick: () => choose(member),
            }, member.label + ' · #' + member.id))
          : m('small[role=status]', '未找到会员')),
      ]);
    }
  }
  ops.memberField = (label, value, change, options = {}) => m(MemberField, { label, value: value || '', change, options });

  const saved = [['ext.bookmarks', '帖子书签'], ['ext.wiki.library', '条目与关注']];
  const date = new Intl.DateTimeFormat('zh-CN', { dateStyle: 'medium' });
  window.ExtCommunity.savedDate = iso => m('time', { datetime: iso }, date.format(new Date(iso)));
  window.ExtCommunity.savedLogin = () => m('.ExtSaved-empty', [
    m('button.Button.Button--primary[type=button]', {
      onclick: () => app.modal.show(() => reg.asyncModuleImport('flarum/forum/components/LogInModal')),
    }, '登录后查看书签与收藏'),
  ]);
  window.ExtCommunity.savedHeader = (active, actions) => m('header.ExtPage-header', [
    m('.ExtPage-heading', [m('h1', '书签与收藏'), actions && m('.ExtSaved-actions', actions)]),
    m('nav.ExtPage-tabs[aria-label=书签与收藏]', saved.map(([name, label]) =>
      m(m.route.Link, {
        className: 'Button', 'aria-current': active === name ? 'page' : undefined,
        href: name === 'ext.wiki.library' ? window.ExtWikiLibrary.url() : app.route(name),
      }, label))),
  ]);

  app.initializers.add('local-ext-members', () => {
    const { extend } = reg.get('core', 'common/extend');
    const LinkButton = reg.get('core', 'common/components/LinkButton');
    const menu = [
      ['ext.todo', '待办', 'tasks'],
      ['ext.bookmarks', '书签与收藏', 'bookmark'],
      ['ext.drafts', '草稿箱', 'file-alt'],
      ['ext.attachments', '我的附件', 'paperclip'],
    ];
    reg.onLoad('core', 'forum/components/SessionDropdown', module => {
      extend((module.default ?? module).prototype, 'items', items => {
        if (!app.session.user) return;
        menu.forEach(([name, label, icon], i) => {
          items.add(name.replace('.', '-'), m(LinkButton, { href: app.route(name), icon: 'fas fa-' + icon }, label), 55 - i);
        });
      });
    });
  });
})();
module.exports = {};
