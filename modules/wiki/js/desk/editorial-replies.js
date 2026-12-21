// Only an ordered selection persists. Opening or cancelling the picker never mutates the book.
const pageSize = 20;
const date = new Intl.DateTimeFormat('zh-CN', { year: 'numeric', month: 'short', day: 'numeric' });
const parseLink = text => text.match(/\/d\/([1-9]\d*)(?:-[^/?#]*)?\/([1-9]\d*)(?:[/?#]|$)/);
const button = (label, onclick, disabled = false, style = 'Button--link') =>
  m('button.Button[type=button]', { onclick, disabled, className: style }, label);
const icon = (label, name, onclick, disabled = false) =>
  m('button.Button.Button--link.Button--icon[type=button]', { title: label, 'aria-label': label, onclick, disabled },
    m('i.fas[aria-hidden=true]', { className: 'fa-' + name }));

function write(chapter, discussion, ids) {
  if (ids.length) (chapter.replies ??= {})[discussion] = ids;
  else if (chapter.replies) {
    delete chapter.replies[discussion];
    if (!Object.keys(chapter.replies).length) delete chapter.replies;
  }
}

function move(from, to, discussion) {
  const incoming = from.replies?.[discussion] || [];
  const existing = to.replies?.[discussion] || [];
  if (existing.length && !confirm('目标栏已保留 ' + existing.length + ' 条回复。按移入顺序合并并去重？')) return false;
  write(to, discussion, [...new Set([...incoming, ...existing])]);
  write(from, discussion, []);
  return true;
}

// Picks outside the current outline may be reduced, but not expanded or reordered.
function retained(previous = [], selected) {
  let index = 0;
  for (const id of previous) if (id === selected[index]) index++;
  return index === selected.length;
}

class Picker {
  oninit({ attrs }) {
    this.attrs = attrs;
    this.rows = new Map();
    this.ids = attrs.chapter.replies?.[attrs.discussion] || [];
    this.refresh = new Set(this.ids.filter(id => attrs.editor.refresh.has(id)));
    this.ordered = this.ids.length > 0;
    this.history = [];
    this.query = '';
    this.show(attrs.selected);
  }
  onremove() {
    this.gone = true;
    const { trigger } = this.attrs;
    requestAnimationFrame(() => { if (trigger?.isConnected) trigger.focus({ preventScroll: true }); });
  }
  update(ids, ordered = this.ordered) {
    if (this.history.length === 30) this.history.shift();
    this.history.push({ ids: this.ids, ordered: this.ordered });
    this.ids = ids;
    this.ordered = ordered;
    if (this.selected) this.loadSelected();
  }
  toggle(id) {
    if (this.ids.includes(id)) return this.update(this.ids.filter(other => other !== id));
    const ids = [...this.ids, id];
    if (!this.ordered) ids.sort((a, b) => this.rows.get(a).number - this.rows.get(b).number);
    this.update(ids);
  }
  insertParent({ id, parentId }) {
    const ids = this.ids.slice();
    if (!ids.includes(id)) ids.push(id);
    ids.splice(ids.indexOf(id), 0, parentId);
    this.update(ids, true);
  }
  reorder(from, to) {
    if (from === to || from < 0 || to < 0 || to >= this.ids.length) return;
    const ids = this.ids.slice();
    ids.splice(to, 0, ...ids.splice(from, 1));
    if (to >= this.limit) this.limit += pageSize;
    this.update(ids, true);
    this.focus = ids[to];
  }
  onupdate({ dom }) {
    if (this.focus) {
      const row = dom.querySelector('[data-post="' + this.focus + '"]');
      row?.focus({ preventScroll: true });
      row?.scrollIntoView({ block: 'nearest' });
      this.focus = null;
    }
  }
  commit() {
    const { chapter, discussion, editor, close } = this.attrs;
    editor.change(() => {
      for (const id of chapter.replies?.[discussion] || []) editor.refresh.delete(id);
      for (const id of this.ids) if (this.refresh.has(id)) editor.refresh.add(id);
      write(chapter, discussion, this.ids);
    });
    close();
  }
  async load(query, apply) {
    const { chapter, discussion, editor } = this.attrs;
    const token = this.loading = {};
    this.error = this.message = null;
    try {
      const result = await window.ExtEditorial.replies(editor.id, chapter.id, discussion, query);
      if (this.gone || this.loading !== token || editor.owner !== app.session.user) return;
      for (const row of result.items) this.rows.set(row.id, { ...this.rows.get(row.id), ...row });
      apply(result);
    } catch (error) {
      if (!this.gone && this.loading === token) {
        this.error = { message: window.ExtEditorial.failure(error), retry: () => this.load(query, apply) };
      }
    } finally {
      if (this.loading === token) this.loading = null;
      if (!this.gone) m.redraw();
    }
  }
  show(selected) {
    this.selected = !!selected;
    this.error = this.loading = this.open = this.parent = this.message = null;
    this.limit = pageSize;
    if (selected) this.loadSelected();
    else if (!this.page) this.browse();
  }
  loadSelected() {
    // Resolve one visible batch at a time. Deleted or moved posts must still be removable.
    const missing = this.ids.slice(0, this.limit).filter(id => !this.rows.has(id)).slice(0, pageSize);
    if (missing.length) this.load({ ids: missing.join(',') }, () => {
      for (const id of missing) if (!this.rows.has(id)) this.rows.set(id, { id, unavailable: true });
      this.loadSelected();
    });
  }
  browse(query = {}) {
    this.load(query, ({ items, next }) => {
      const ids = items.map(row => row.id);
      this.page = query.after ? this.page.concat(ids) : ids;
      this.next = next;
      this.located = !!query.number;
      this.open = this.parent = null;
    });
  }
  locate() {
    const text = this.query.trim();
    if (!text) return this.browse();
    const link = parseLink(text);
    const number = link?.[2] || text.replace(/^#/, '');
    if (link && link[1] !== this.attrs.discussion) this.message = '这个链接属于另一篇文章。';
    else if (!/^[1-9]\d*$/.test(number) || Number(number) < 2) this.message = '请输入回复楼号或对应的帖子链接。';
    else this.browse({ number });
  }
  inspect(row, parent) {
    const key = parent ? 'parent' : 'open';
    const id = parent ? row.parentId : row.id;
    if (this[key] === row.id) this[key] = null;
    else if (this.rows.get(id)?.content != null) this[key] = row.id;
    else this.load({ ids: id }, ({ items }) => {
      if (items.length) this[key] = row.id;
      else this.message = '该楼层已不可用。';
    });
  }
  row(id, index, selected) {
    const item = this.rows.get(id);
    const checked = selected.has(id);
    const sorting = this.selected;
    const { editor } = this.attrs;
    if (!item) return m('li', { key: id }, this.loading ? '正在读取…' : '暂时无法读取');
    const label = item.unavailable ? '来源不可用' : '第 ' + item.number + ' 楼';
    const parent = this.parent === id && this.rows.get(item.parentId);
    const expanded = this.open === id;
    return m('li.ExtReply-row', {
      key: id, 'data-post': id, tabindex: -1, className: checked && !sorting ? 'is-picked' : '',
      ondragover: e => { if (this.drag != null) e.preventDefault(); },
      ondrop: e => {
        if (this.drag == null) return;
        e.preventDefault();
        this.reorder(this.drag, index);
        this.drag = null;
      },
    }, [
      m('.ExtReply-bar', [
        sorting ? m('span.ExtReply-grip', {
          draggable: true, title: '拖动排序',
          ondragstart: e => { this.drag = index; e.dataTransfer.setData('text/plain', label); e.dataTransfer.effectAllowed = 'move'; },
          ondragend: () => this.drag = null,
        }, [m('i.fas.fa-grip-vertical[aria-hidden=true]'), index + 1]) :
          m('input[type=checkbox]', { checked, 'aria-label': '选取' + label, onchange: () => this.toggle(id) }),
        m('strong', label),
        !item.unavailable && m('span.ExtReply-author', item.author || '匿名'),
        item.createdAt && m('small', date.format(new Date(item.createdAt))),
        sorting && m('.ExtReply-actions', [
          icon('上移' + label, 'arrow-up', () => this.reorder(index, index - 1), index === 0),
          icon('下移' + label, 'arrow-down', () => this.reorder(index, index + 1), index === this.ids.length - 1),
          icon('移除' + label, 'minus', () => this.toggle(id)),
        ]),
      ]),
      !item.unavailable && [
        m('p', expanded ? item.content : item.excerpt),
        m('.ExtReply-actions', [
          button(expanded ? '收起' : '展开原文', () => this.inspect(item, false), !!this.loading),
          item.parentId && button(parent ? '收起上文' : '看上文', () => this.inspect(item, true), !!this.loading),
          sorting && editor.access.edit && editor.data.lockedAt &&
            m('label.ExtBook-check', [m('input[type=checkbox]', {
              checked: this.refresh.has(id), onchange: e => e.target.checked ? this.refresh.add(id) : this.refresh.delete(id),
            }), '采用原帖最新内容']),
        ]),
        parent && m('blockquote', [
          m('strong', '第 ' + parent.number + ' 楼 · ' + (parent.author || '匿名')),
          m('p', parent.content),
          selected.has(parent.id) ? m('small', '已收录上文') : button('一并收录', () => this.insertParent(item)),
        ]),
      ],
    ]);
  }
  view() {
    const selected = new Set(this.ids);
    const rows = this.selected ? this.ids.slice(0, this.limit) : this.page || [];
    const { close, title } = this.attrs;
    return m('dialog.ExtRead-dialog.ExtReply-picker[aria-labelledby=ExtReply-title]', {
      oncreate: ({ dom }) => dom.showModal(), oncancel: close,
    }, [
      m('header', [
        m('h2#ExtReply-title', '精选回复'),
        m('span', { title }, title),
        icon('关闭', 'times', close),
      ]),
      m('nav.ExtDesk-tabs[aria-label=选择回复]', [
        button('全部回复', () => this.show(false), false, this.selected ? '' : 'is-current'),
        button('已选 · ' + this.ids.length, () => this.show(true), false, this.selected ? 'is-current' : ''),
      ]),
      !this.selected && m('form.ExtRead-search', { onsubmit: e => { e.preventDefault(); this.locate(); } }, [
        m('input.FormControl[type=search][placeholder=楼号或回复链接][aria-label=楼号或回复链接]', {
          value: this.query, oninput: e => this.query = e.target.value,
        }),
        m('button.Button[type=submit]', '定位'),
        this.located && button('全部', () => { this.query = ''; this.browse(); }),
      ]),
      m('section.ExtReply-body', [
        this.attrs.editor.data.lockedAt && m('small.ExtBook-tip', '这里显示论坛原文。新增回复采用最新内容，已锁稿的回复默认保留原版，实际刊载内容请看试读。'),
        this.error && m('div[role=alert]', [this.error.message, button('重试', this.error.retry)]),
        this.message && m('p[role=status]', this.message),
        !this.error && !this.loading && !rows.length && m('p[role=status]', this.selected ? '还没有选取回复。'
          : this.located ? '找不到这个楼层，或你没有阅读权限。' : '暂无可收录的回复。'),
        m('ol', rows.map((id, i) => this.row(id, i, selected))),
        this.loading ? m('p[role=status]', '正在读取…') :
          this.selected ? this.ids.length > this.limit && button('查看更多已选', () => { this.limit += pageSize; this.loadSelected(); }) :
            this.next && button('加载更多回复', () => this.browse({ after: this.next })),
      ]),
      m('footer', [
        button('撤销', () => { Object.assign(this, this.history.pop()); if (this.selected) this.loadSelected(); }, !this.history.length),
        button('取消', close),
        button('确认选择 · ' + this.ids.length, () => this.commit(), false, 'Button--primary'),
      ]),
    ]);
  }
}

export default { Picker, parseLink, write, move, retained };
