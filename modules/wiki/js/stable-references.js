(() => {
  'use strict';
  const core = name => flarum.reg.get('core', name);
  const request = (suffix = '', body, method = body ? 'POST' : 'GET') => app.request({
    method, body, url: app.forum.attribute('apiUrl') + '/ext/wiki/references' + suffix,
    background: true, errorHandler() {},
  }).then(result => result.data);
  const notify = (type, text) => app.alerts.show({ type }, text);
  const viewer = () => app.session.user?.id() || 'guest';
  const syntax = code => '[[ref:' + code + ']]';

  window.ExtEditorCompletion.register('ref:', {
    className: 'ExtWiki-suggestions', label: '长期引用',
    menu: { label: '长期引用', detail: '跟随已登记的位置', icon: 'fas fa-bookmark', order: 48 },
    hint: '按短码、文章标题或锚点查找', empty: '没有找到可用的长期引用',
    query: value => value.length <= 100 && !value.includes('|') ? value.trim() : null,
    async search(query, signal, composer) {
      const params = new URLSearchParams({ q: query });
      if (composer?.extTemplateType) params.set('scope', 'public');
      const { data } = await window.ExtEditorCompletion.request('/wiki/references?' + params, { signal });
      return data.map(item => ({ key: item.code, label: item.label, detail: item.title + ' · ' + item.code, text: syntax(item.code) }));
    },
  });

  // Batch adjacent post renders and discard stale responses when the viewer or a preview changes.
  const rendered = new WeakMap();
  let waiting = new Map();
  let timer;
  function render(node, state, target) {
    if (state !== rendered.get(node) || state.viewer !== viewer() || node.dataset.code !== state.code || !node.isConnected) return;
    if (!target) { node.textContent = '引用不可用'; return; }
    const href = app.route('discussion', { id: target.entry }) + '#' + target.anchor;
    const a = document.createElement('a');
    a.href = href;
    a.title = target.title + ' · ' + target.code;
    a.textContent = node.dataset.label || target.label;
    a.onclick = event => {
      if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0) return;
      event.preventDefault();
      m.route.set(href);
    };
    node.replaceChildren(a);
  }
  async function resolve() {
    const queued = waiting;
    waiting = new Map();
    timer = null;
    const codes = [...new Set(Array.from(queued.values(), state => state.code))];
    const targets = new Map();
    try {
      for (let i = 0; i < codes.length; i += 50) {
        const items = await request('/resolve', { codes: codes.slice(i, i + 50) });
        for (const item of items) targets.set(item.code, item);
      }
    } catch {
      for (const [node, state] of queued) {
        if (state === rendered.get(node)) { rendered.delete(node); node.textContent = '暂时无法读取引用'; }
      }
      return;
    }
    for (const [node, state] of queued) render(node, state, targets.get(state.code));
  }
  document.addEventListener('ext:render-content', ({ detail: { root, preview } }) => {
    for (const node of root.querySelectorAll('.ExtWiki-stable[data-code]')) {
      if (node.closest('code,pre')) continue;
      const code = node.dataset.code;
      const prior = rendered.get(node);
      if (prior?.code === code && prior.viewer === viewer() && prior.label === node.dataset.label) continue;
      const state = { code, label: node.dataset.label, viewer: viewer() };
      rendered.set(node, state);
      waiting.set(node, state);
      if (!timer) timer = setTimeout(resolve, preview ? 160 : 0);
    }
  });

  app.initializers.add('local-ext-stable-references', () => {
    const button = (label, onclick, disabled, style) => m('button.Button[type=button]', { onclick, disabled, className: style }, label);
    class ReferenceManager extends core('common/components/Modal') {
      oninit(vnode) {
        super.oninit(vnode);
        this.load(this.attrs.entry);
      }
      className() { return 'ExtStableManager'; }
      title() { return '长期引用'; }
      onremove(vnode) { this.gone = true; super.onremove?.(vnode); }
      async load(entry) {
        if (this.busy || !entry) return;
        this.busy = true;
        this.error = null;
        try {
          const data = await request('?entry=' + encodeURIComponent(entry));
          if (this.gone) return;
          if (this.moving) this.destination = data;
          else this.data = data;
          this.anchor = data.targets[0]?.anchor;
        } catch {
          this.error = '找不到可用的 Wiki 条目，请核对编号。';
        } finally { this.busy = false; if (!this.gone) m.redraw(); }
      }
      move(row) {
        this.moving = row;
        this.destination = row ? this.data : null;
        this.entry = this.data.entry;
        this.anchor = this.data.targets[0]?.anchor;
        this.error = null;
      }
      async save(retire) {
        if (this.busy) return;
        const moving = this.moving;
        const source = retire || moving;
        const { entry, revisionId, title } = this.destination || this.data;
        let payload = { entry, anchor: this.anchor, revisionId };
        if (retire) {
          if (!window.confirm('停用 ' + syntax(retire.code) + '？该短码将永久保留，已出版的版本不变。')) return;
          payload = { version: retire.version, retire: true };
        } else if (moving) {
          if (!window.confirm('将 ' + syntax(moving.code) + ' 指向《' + title + '》的 #' + this.anchor + '？论坛上的引用会跟随新位置。')) return;
          payload.version = moving.version;
        }
        this.busy = true;
        this.error = null;
        try {
          const row = source ? await request('/' + source.code, payload, 'PATCH') : await request('', payload);
          notify('success', retire ? '短码已停用。' : (source ? '已转移 ' : '已登记 ') + syntax(row.code));
          for (const node of document.querySelectorAll('.ExtWiki-stable[data-code]')) {
            if (node.dataset.code !== row.code) continue;
            const state = rendered.get(node);
            if (state) waiting.set(node, state);
          }
          if (waiting.size && !timer) timer = setTimeout(resolve, 0);
          if (this.gone) return;
          this.move(null);
          this.busy = false;
          await this.load(this.attrs.entry);
        } catch (error) {
          const code = error?.response?.errors?.[0]?.code;
          this.error = code === 'reference_in_use' ? '目标位置已有短码，请另选位置。'
            : code === 'reference_changed' ? '条目或短码已更新，请重新打开管理窗口。' : '未能保存，请核对所选位置。';
        } finally { this.busy = false; if (!this.gone) m.redraw(); }
      }
      async copy(row) {
        try { await navigator.clipboard.writeText(syntax(row.code)); notify('success', '已复制长期引用。'); }
        catch { notify('warning', '请直接选中列表内的引用文本复制。'); }
      }
      content() {
        const data = this.destination || this.data;
        if (!data) return m('.Modal-body', this.error || '正在读取可用位置…');
        const labels = new Map(this.data.targets.map(t => [t.anchor, t.label]));
        return m('.Modal-body', [
          this.moving && m('.Form-group', [
            m('label', '将 ' + syntax(this.moving.code) + ' 转移到'),
            m('.ExtRead-search', [
              m('input.FormControl[type=text][inputmode=numeric][aria-label=目标条目编号]', { placeholder: '目标条目编号',
                value: this.entry, oninput: event => this.entry = event.target.value.trim() }),
              button('读取条目', () => this.load(this.entry), this.busy || !this.entry),
            ]),
          ]),
          m('.Form-group', [
            m('label[for=ExtRef-target]', data.title),
            data.targets.length ? m('select.FormControl#ExtRef-target', {
              value: this.anchor, onchange: event => this.anchor = event.target.value, disabled: this.busy,
            }, data.targets.map(t => m('option', { value: t.anchor }, t.label + ' · #' + t.anchor)))
              : m('p', '请先保存一处命名标题、内容块或正文段落。'),
          ]),
          this.error && m('p[role=alert]', this.error),
          m('.ExtEditions-actions', [
            button(this.moving ? '确认转移' : '登记引用', () => this.save(),
              this.busy || !this.anchor || !!(this.moving && this.entry !== data.entry), 'Button--primary'),
            this.moving && button('取消', () => this.move(null), this.busy),
          ]),
          !this.moving && data.existing.map(row => m('.ExtEditions-row', [
            m('div', [m('code', syntax(row.code)), m('small', labels.get(row.anchor) || '原位置已移除，请转移或停用')]),
            m('.ExtEditions-actions', [
              button('复制', () => this.copy(row), this.busy || !labels.has(row.anchor)),
              button('转移', () => this.move(row), this.busy),
              button('停用', () => this.save(row), this.busy, 'Button--link'),
            ]),
          ])),
        ]);
      }
    }
    flarum.reg.onLoad('core', 'forum/components/CommentPost', module => {
      core('common/extend').extend((module.default ?? module).prototype, 'actionItems', function (items) {
        const post = this.attrs.post;
        const discussion = post.discussion();
        if (!app.forum.attribute('extCanPublishDocuments') || post.number() !== 1 || post.isHidden()
            || !['wiki', 'article'].includes(discussion?.attribute('extDocumentType'))) return;
        items.add('ext-wiki-stable', m(core('common/components/Button'), {
          className: 'Button Button--icon ExtPosts-actionIcon', icon: 'fas fa-bookmark',
          title: '长期引用', 'aria-label': '长期引用', onclick: () => app.modal.show(ReferenceManager, { entry: discussion.id() }),
        }), -24);
      });
    });
  });
})();
module.exports = {};
