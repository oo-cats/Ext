// This module is shared by the create page and the editor. Keep data only for the current page.
const endpoint = '/publication-presets';
const send = (...args) => window.ExtWikiEditions.request(...args);
const button = (label, onclick, disabled = false) =>
  m('button.Button.Button--link[type=button]', { onclick, disabled }, label);

class PresetDirectory {
  reset() {
    this.page = null;
  }
  current() {
    if (!this.page || this.page.actor !== app.session.user) {
      this.page = { actor: app.session.user, items: [], details: new Map() };
    }
    return this.page;
  }
  list(more = false) {
    const page = this.current();
    if (page.pending) return page.pending;
    if (page.loaded && (!more || !page.next)) return Promise.resolve(page.items);
    page.pending = send(endpoint + (page.next ? '?before=' + encodeURIComponent(page.next) : ''))
      .then(result => {
        const known = new Set(page.items.map(row => row.key));
        page.items.push(...result.items.filter(row => !known.has(row.key)));
        page.next = result.next;
        page.loaded = true;
        return page.items;
      }).finally(() => { page.pending = null; });
    return page.pending;
  }
  invalidate(key) {
    this.current().details.delete(key);
  }
  get(key) {
    const page = this.current();
    if (!page.details.has(key)) {
      const pending = send(endpoint + '/' + key).then(item => {
        if (page.details.get(key) !== pending) return item;
        const summary = page.items.find(row => row.key === key);
        if (summary) Object.assign(summary, { title: item.title, version: item.version });
        return item;
      }).catch(error => {
        if (page.details.get(key) === pending) page.details.delete(key);
        throw error;
      });
      page.details.set(key, pending);
    }
    return page.details.get(key);
  }
  async save(data, prior) {
    const page = this.current();
    const item = prior
      ? await send(endpoint + '/' + prior.key, { ...data, version: prior.version }, 'PUT')
      : await send(endpoint, data);
    const { key, title, version } = item;
    const summary = page.items.find(row => row.key === key);
    if (summary) Object.assign(summary, { title, version });
    else page.items.unshift({ key, title, version });
    page.details.set(key, Promise.resolve(item));
    return item;
  }
  async remove(item) {
    const page = this.current();
    await send(endpoint + '/' + item.key, { version: item.version }, 'DELETE');
    const index = page.items.findIndex(row => row.key === item.key);
    if (index !== -1) page.items.splice(index, 1);
    page.details.delete(item.key);
  }
}

const presets = new PresetDirectory();

function describe({ structure, layout, policy }) {
  const parts = [];
  if (structure) parts.push(structure.chapters.length + ' 个栏目');
  if (layout?.web) parts.push(layout.web === 'magazine' ? '杂志网页' : '标准网页');
  if (layout?.template) parts.push('PDF · ' + ({ v1: '标准', byline: '页边署名', magazine: '杂志版' }[layout.template] || layout.template));
  else if (layout?.style) parts.push('自定义排版');
  if (policy) {
    const unit = { day: '天', week: '周', month: '个月' }[policy.unit];
    if (unit) parts.push('建议每 ' + (policy.every || 1) + ' ' + unit +
      (policy.target === 'new' ? '开新一期' : '检查本册') + (policy.approval === 'auto' ? '，自动签发' : '，人工确认') + '，需另行启用');
    else parts.push(policy.unit === 'manual' ? '手动出版' : '含出版建议');
  }
  return parts.join(' · ');
}

class PresetPicker {
  oninit({ attrs }) {
    this.actor = app.session.user;
    this.attrs = attrs;
    this.set(attrs.value);
    this.load();
  }
  onbeforeupdate({ attrs }, old) {
    this.attrs = attrs;
    if (attrs.value !== old.attrs.value && attrs.value !== this.item && !this.loading) this.set(attrs.value);
    if (this.page !== presets.current()) {
      this.set(null);
      this.loading = false;
      attrs.onchange(null, this.bindings, false);
      this.load();
    }
  }
  onremove() { this.closed = true; }
  set(item) {
    this.item = item;
    this.key = item?.key || '';
    this.bindings = Object.create(null);
    this.error = null;
  }
  async load(more = false) {
    const page = this.page = presets.current();
    this.listError = false;
    try { await presets.list(more); }
    catch { if (this.page === page) this.listError = true; }
    finally { if (!this.closed) m.redraw(); }
  }
  async choose(key) {
    const local = this.attrs.local;
    const page = this.page;
    const active = () => !this.closed && this.actor === app.session.user && page === presets.current() && this.key === key;
    this.set(null);
    this.key = key;
    this.loading = !!key;
    this.attrs.onchange(null, this.bindings, this.loading);
    if (!key) return;
    try {
      const item = key === local?.key ? local : await presets.get(key);
      if (!active()) return;
      this.item = item;
      this.attrs.onchange(item, this.bindings, false);
    } catch (e) {
      if (active()) this.error = window.ExtEditorial.failure(e);
    } finally {
      if (active()) { this.loading = false; m.redraw(); }
    }
  }
  async pickTags(chapter) {
    const current = this.item;
    try {
      await app.tagList.load(['parent']);
      if (this.closed || current !== this.item || this.actor !== app.session.user) return;
      app.modal.show(() => flarum.reg.asyncModuleImport('ext:flarum/tags/common/components/TagSelectionModal'), {
        title: '选择「' + chapter.title + '」的收稿标签', allowResetting: true,
        limits: { min: { total: 0 }, max: { total: 50 } },
        selectedTags: (this.bindings[chapter.id] || []).map(id => app.store.getById('tags',id)).filter(Boolean),
        onsubmit: tags => {
          if (this.closed || current !== this.item || this.actor !== app.session.user) return;
          if (tags.length) this.bindings[chapter.id] = tags.map(t => String(t.id()));
          else delete this.bindings[chapter.id];
          this.attrs.onchange(current, this.bindings, false);
        },
      });
    } catch { app.alerts.show({ type: 'error' }, '无法读取收稿标签。'); }
  }
  view({ attrs }) {
    if (this.actor !== app.session.user) return null;
    const page = this.page;
    const choices = attrs.local ? [attrs.local, ...page.items] : page.items;
    const settings = this.item?.settings;
    return m('.ExtDesk-stack.ExtDesk-choice', [
      choices.length > 0 && m('label', ['选择预设', m('select.FormControl', {
        disabled: attrs.disabled, value: this.key, onchange: e => this.choose(e.target.value),
      }, [m('option', { value: '' }, attrs.local ? '请选择' : '不使用预设'),
        choices.map(item => m('option', { value: item.key }, item.title))])]),
      this.listError ? button('列表读取失败，重试', () => this.load(true))
        : page.pending ? m('small[role=status]', '正在读取预设…')
        : page.next && button('更多预设', () => this.load(true)),
      this.loading && m('.ExtBook-actions[role=status]', ['正在读取配置…', button('取消选择', () => this.choose(''))]),
      this.error && m('.ExtBook-actions[role=alert]', [this.error, button('重试', () => this.choose(this.key)), button('清除选择', () => this.choose(''))]),
      settings && m('small[role=status]', describe(settings)),
      attrs.bindTags !== false && settings?.structure?.chapters.filter(c => c.rule?.requiresTags).map(chapter => {
        const ids = this.bindings[chapter.id] || [];
        const names = ids.map(id => app.store.getById('tags', id)?.name() || '#' + id);
        return m('.ExtBook-actions', { key: chapter.id }, [
          m('span', chapter.title),
          button(names.join('、') || '选择收稿标签', () => this.pickTags(chapter)),
          !ids.length && m('small', '未选择时跳过这条规则'),
        ]);
      }),
    ]);
  }
}

export default { presets, PresetPicker };
