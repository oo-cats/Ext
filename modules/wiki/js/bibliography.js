(() => {
  'use strict';

  const completion = window.ExtEditorCompletion;
  const type = composer => window.ExtDocumentTypes.forComposer(composer)?.typeKey;
  const available = composer => !composer.extTemplateType && ['wiki', 'article'].includes(type(composer));
  const keyPattern = /^[A-Za-z][A-Za-z0-9_-]{0,79}$/;
  const matches = (row, query) => [row.key, row.title, row.author, row.publication]
    .some(text => text && text.toLocaleLowerCase().includes(query));
  const cite = (keys, locator = '') => '[[cite:' + keys.join(',') + locator + ']]';
  const label = row => [row.author, row.date, row.key].filter(Boolean).join(' · ');
  const button = (name, onclick, attrs = {}) => m('button.Button[type=button]', { onclick, ...attrs }, name);
  const action = (name, onclick) => button(name, onclick, { className: 'Button--link' });
  const primary = (name, onclick) => button(name, onclick, { className: 'Button--primary' });
  let Manager;

  // Only scan on opening the manager. Use the same Markdown contexts as the live editor.
  function occurrences(text, wiki) {
    const start = wiki ? window.ExtWikiBodyStart(text) : 0;
    const parser = new window.ExtCompletionParser();
    parser.update(text.slice(start));
    const rows = [];
    for (const hit of parser.value.matchAll(/\[\[cite:([A-Za-z0-9_,\-]+)(\|[^\[\]|\r\n]{1,160})?\]\]/gu)) {
      const keys = hit[1].split(',');
      if (keys.length > 16 || !keys.every(key => keyPattern.test(key))) continue;
      if (!parser.canStartReference(hit.index) || inDestination(parser, hit.index)) continue;
      rows.push({ start: start + hit.index, end: start + hit.index + hit[0].length, keys, locator: hit[2] });
    }
    return rows;
  }

  function inDestination(parser, pos) {
    const from = parser.lines[parser.lineAt(pos)].start;
    return /\]\([^\s)]*$/.test(parser.value.slice(from, pos));
  }

  // Rename/delete only parsed citations, retaining locators and other keys in a group.
  function rewrite(editor, rows, key, next, replacing) {
    if (!key || key === next) return;
    for (const row of [...rows].reverse()) {
      if (!row.keys.includes(key) || (replacing && row.start < replacing.end && row.end > replacing.start)) continue;
      const keys = new Set(row.keys.map(k => k === key ? next : k).filter(Boolean));
      editor.insertBetween(row.start, row.end, keys.size ? cite([...keys], row.locator) : '');
    }
  }

  function suggestions(composer, query) {
    const data = window.ExtBibliography.get(composer);
    if (!data) return;
    const keys = query.split(',');
    const typed = keys.pop().trim();
    const needle = typed.toLocaleLowerCase();
    if (keys.length >= 16 || keys.some(k => !keyPattern.test(k))) return [];
    const items = [];
    for (const row of data.bibliography) {
      if (keys.includes(row.key) || !matches(row, needle)) continue;
      items.push({ key: 'ref:' + row.key, label: row.title, detail: label(row), text: cite([...keys, row.key]) });
      if (items.length >= 16) break;
    }
    if (!data.bibliography.some(r => r.key === typed)) items.push({
      key: 'new', label: '新增并引用', icon: 'fas fa-plus', detail: typed,
      open: context => open(context, { typed, keys }),
    });
    items.push({ key: 'list', label: '管理本篇书目', detail: data.bibliography.length + ' 条', open: context => open(context, { keys }) });
    return items;
  }

  completion.register('cite:', {
    label: '引用出处', className: 'ExtWiki-suggestions', menu: { label: '引用出处', icon: 'fas fa-quote-right', order: 47 },
    hint: '正在读取本篇书目…', empty: '请检查引用键和分隔符',
    available: (composer, mark, parser) => available(composer) && mark.label === null && !inDestination(parser, mark.start),
    // Nonempty query also schedules the async loader when the initial request is still pending.
    query: value => value || ' ',
    localOptions: suggestions,
    async search(query, signal, composer) {
      await window.ExtBibliography.ready(composer);
      return signal.aborted ? [] : suggestions(composer, query) ?? [];
    },
  });
  completion.registerInsertAction('bibliography', {
    label: '管理本篇书目', icon: 'fas fa-book-open', order: 46,
    available: (composer, mark, text, parser) => available(composer) && !inDestination(parser, mark.start),
    open: context => open(context),
  });

  async function open(context, options = {}) {
    const { composer, source } = context;
    const fields = composer.fields, user = app.session.user, editor = composer.editor;
    const current = () => app.session.user === user && composer.fields === fields && composer.editor === editor
      && fields.content() === source && available(composer);
    try {
      await window.ExtBibliography.ready(composer);
      if (!current()) return;
      const data = window.ExtBibliography.get(composer);
      if (!data) throw new Error();
      app.modal.show(Manager, { ...context, ...options, data, current });
    } catch {
      if (current()) app.alerts.show({ type: 'error' }, '无法读取书目，请重试。');
    }
  }

  const formFields = [
    ['title', '题名', 300], ['key', '引用键', 80], ['author', '作者', 300], ['date', '日期或年份', 40],
    ['accessed', '访问日期', 40], ['publication', '出版信息', 300], ['url', '网址', 2048],
  ];

  app.initializers.add('local-ext-bibliography-editor', () => {
    const Modal = flarum.reg.get('core', 'common/components/Modal');
    Manager = class extends Modal {
      oninit(vnode) {
        super.oninit(vnode);
        const { composer, data, source, typed, match } = this.attrs;
        const wiki = type(composer) === 'wiki';
        this.data = data;
        this.limit = 24;
        this.query = this.error = '';
        this.rows = occurrences(source, wiki);
        this.uses = new Map();
        const use = (key, position) => {
          if (!this.uses.has(key)) this.uses.set(key, []);
          this.uses.get(key).push(position);
        };
        for (const row of this.rows) for (const k of new Set(row.keys)) use(k, row.start);
        for (const field of data.fieldCitations) use(field.key, null);
        this.records = new Map(data.bibliography.map(r => [r.key, r]));
        for (const key of this.uses.keys()) if (!this.records.has(key)) this.records.set(key, { key, title: '出处待补', missing: true });
        // Entering via an unfinished [[cite: leaves no stray source text after a management operation.
        const token = source.slice(match.start, match.end);
        this.incomplete = !!token && (token === '[[]]' || token === '[[cite:]]' || !token.endsWith(']]'));
        if (typed !== undefined) this.edit(this.records.get(typed)?.missing ? this.records.get(typed) : null, typed);
        if (wiki && (data.fieldCitations.length || data.bibliography.length)) this.loadFields();
      }

      async loadFields() {
        try {
          this.fieldInfo = await window.ExtBibliography.fields(this.attrs.composer);
        } catch { this.fieldError = true; }
        m.redraw();
      }

      title() { return this.form ? this.original ? '编辑出处' : '新增出处' : '本篇书目'; }
      className() { return 'ExtBibEditor'; }

      edit(row, typed = '') {
        this.error = '';
        this.original = row;
        let i = 1;
        while (this.records.has('ref' + i)) i++;
        this.form = row && !row.missing ? { ...row } : {
          key: row?.key ?? (keyPattern.test(typed) ? typed : 'ref' + i),
          title: keyPattern.test(typed) ? '' : typed.slice(0, 300),
        };
      }

      commit(data, key, next, insertKey) {
        const { current, composer, match, keys = [] } = this.attrs;
        if (!current() || JSON.stringify(window.ExtBibliography.get(composer)) !== JSON.stringify(this.data)) {
          this.error = '草稿已变化，请重新打开书目。';
          return;
        }
        if (data.bibliography.length > 512 || data.fieldCitations.length > 512 || new TextEncoder().encode(JSON.stringify(data)).length > 262144) {
          this.error = '书目超过容量，请精简条目后重试。';
          return;
        }
        const apply = () => {
          const replacing = insertKey || this.incomplete ? match : null;
          if (replacing) {
            const group = new Set([...keys, insertKey].map(k => key && k === key ? next : k).filter(Boolean));
            composer.editor.insertBetween(match.start, match.end, insertKey ? cite([...group]) : '');
          }
          rewrite(composer.editor, this.rows, key, next, replacing);
          window.ExtBibliography.set(composer, data);
        };
        if (window.ExtWriting) window.ExtWriting.transaction(composer, apply);
        else apply();
        this.hide();
        app.alerts.show({ type: 'success' }, insertKey ? '已插入引用。' : '书目已更新。');
      }

      save(insert) {
        const item = Object.fromEntries(Object.entries(this.form).map(([k, v]) => [k, v?.trim()]).filter(([, v]) => v));
        if (!item.title) { this.error = '请填写题名。'; return; }
        if (!keyPattern.test(item.key ?? '')) { this.error = '引用键以英文字母开头，只可包含英文字母、数字、下划线和短横线。'; return; }
        const key = this.original?.key;
        if (item.key !== key && this.records.has(item.key)) { this.error = '这个引用键已被使用。'; return; }
        if (item.url) {
          try {
            const url = new URL(item.url);
            if (!/^https?:\/\/[^\s]+$/i.test(item.url) || url.username || url.password) throw new Error();
          } catch { this.error = '请填写完整的 HTTP 或 HTTPS 地址。'; return; }
        }
        const data = this.replace(key, item.key);
        data.bibliography = this.original && !this.original.missing
          ? this.data.bibliography.map(r => r.key === key ? item : r)
          : [...this.data.bibliography, item];
        this.commit(data, key, item.key, insert ? item.key : null);
      }

      replace(key, next) {
        const fields = this.data.fieldCitations.map(f => key && f.key === key ? { ...f, key: next } : f);
        return { bibliography: this.data.bibliography.filter(r => r.key !== key),
          fieldCitations: mergeFields(fields.filter(f => f.key)) };
      }

      renderForm() {
        return m('form.ExtBibEditor-form', { onsubmit: e => {
          e.preventDefault();
          this.save(this.attrs.typed !== undefined && (!this.original || this.original.missing));
        } }, [
          ...formFields.map(([key, name, limit]) => m('label', { className: ['title', 'publication', 'url'].includes(key) ? 'ExtBibEditor-wide' : '' }, [
            name, m('input.FormControl', {
              value: this.form[key] || '', maxlength: limit, required: key === 'key' || key === 'title',
              type: key === 'url' ? 'url' : 'text', readonly: key === 'url' && !!this.form.bangumi,
              oninput: e => { this.form[key] = e.target.value; this.error = ''; },
              oncreate: key === 'title' ? ({ dom }) => dom.focus() : undefined,
            }),
          ])),
          this.original && this.original.key !== this.form.key
            ? m('small', '修改引用键也会更新正文和资料中使用它的位置。') : null,
          m('.ExtBibEditor-actions', [
            button('返回', () => { this.error = ''; this.form = null; }),
            !this.original && this.attrs.typed === undefined ? button('保存并引用', () => this.save(true)) : null,
            m('button.Button.Button--primary[type=submit]', (!this.original || this.original.missing) && this.attrs.typed !== undefined ? '新增并引用' : '保存'),
          ]),
        ]);
      }

      remove(row, count) {
        const options = this.data.bibliography.filter(other => row.key !== other.key);
        return m('div', [
          m('strong', row.title + ' · ' + row.key),
          m('p', count ? '这条出处已关联 ' + count + ' 处。可以改引其他文献，或同时移除这些引用。' : '确定从本篇书目移除这条记录？'),
          count && options.length ? m('select.FormControl', {
            value: this.next, 'aria-label': '替换出处', onchange: e => { this.next = e.target.value; },
          }, [m('option[value=""]', '同时移除引用'), ...options.map(r => m('option', { value: r.key }, r.title + ' · ' + r.key))]) : null,
          m('.ExtBibEditor-actions', [
            button('取消', () => { this.deleting = null; }),
            button(this.next ? '替换并移除' : '确认移除', () => this.commit(this.replace(row.key, this.next), row.key, this.next),
              { className: this.next ? 'Button--primary' : 'Button--danger' }),
          ]),
        ]);
      }

      fieldLinks() {
        if (this.fieldError) return m('p', '暂时无法核对资料引用，请检查资料段。');
        if (!this.fieldInfo?.linked?.length && !this.fieldInfo?.current?.length) return null;
        const { linked, current } = this.fieldInfo;
        const byTarget = new Map(current.map(f => [targetId(f), f]));
        const stale = linked.filter(f => !f.active).length;
        return m('details.ExtBibEditor-fields', { open: !!stale }, [
          m('summary', '资料引用 · ' + linked.length + (stale ? '（' + stale + ' 处资料已变化）' : '')),
          current.length > 0 && this.data.bibliography.length > 0 && m('.ExtBibEditor-row', [
            m('select.FormControl', { 'aria-label': '添加资料出处的字段', value: this.fieldTarget || '',
              onchange: e => { this.fieldTarget = e.target.value; } },
              [m('option[value=""]', '选择资料字段'), ...current.map((field, index) =>
                m('option', { value: String(index) }, field.target === 'image' ? field.label : field.label + ' · ' + String(field.value).slice(0, 50)))]),
            m('select.FormControl', { 'aria-label': '关联出处', value: this.fieldKey || '',
              onchange: e => { this.fieldKey = e.target.value; } },
              [m('option[value=""]', '选择出处'), ...this.data.bibliography.map(row => m('option', { value: row.key }, row.title))]),
            button('关联', () => {
              const { target, value } = current[this.fieldTarget];
              this.commit({ ...this.data, fieldCitations: mergeFields([...this.data.fieldCitations, { target, value, key: this.fieldKey }]) });
            }, { disabled: !this.fieldKey || !current[this.fieldTarget] }),
          ]),
          ...linked.map(field => {
            const replacement = byTarget.get(targetId(field));
            const change = key => {
              const fields = this.data.fieldCitations.filter(f => fieldId(f) !== fieldId(field));
              if (key) fields.push({ target: field.target, key, value: replacement.value });
              this.commit({ ...this.data, fieldCitations: mergeFields(fields) });
            };
            if (this.changing === field) return m('.ExtBibEditor-row', [
              m('select.FormControl', { 'aria-label': '选择' + field.label + '的出处', value: '',
                onchange: e => { if (e.target.value) change(e.target.value); },
              }, [m('option[value=""]', '选择出处'), ...this.data.bibliography.filter(r => r.key !== field.key)
                .map(r => m('option', { value: r.key }, r.title + ' · ' + r.key))]),
              action('取消', () => { this.changing = null; }),
            ]);
            return m('.ExtBibEditor-row', [
              m('div', [(field.target === 'image' ? '封面' : field.label) + ' · ' + field.key,
                field.target === 'image' ? !field.active && m('small', replacement ? '封面已更换' : '封面已移除')
                  : m('small', String(field.value) + (!field.active ? ' → ' + (replacement?.value ?? '已移除') : ''))]),
              !field.active && replacement ? action('仍引用', () => change(field.key)) : null,
              replacement && this.data.bibliography.length > 1 ? action('改选', () => { this.changing = field; }) : null,
              action('解除', () => change(null)),
            ]);
          }),
        ]);
      }

      record(row) {
        const uses = this.uses.get(row.key) ?? [];
        const positions = uses.filter(v => v !== null);
        return m('li.ExtBibEditor-row', { key: row.key }, [
          m('div', [
            m('strong', row.title), m('small', label(row) + ' · ' + (uses.length ? uses.length + ' 处引用' : '未引用')),
            positions.length ? m('details', [m('summary', '定位正文'), ...positions.map(at =>
              action(this.attrs.source.slice(at, at + 36), () => { this.jump = at; this.hide(); }))]) : null,
          ]),
          row.missing ? primary('补全', () => this.edit(row)) : button('引用', () => {
            if (!this.attrs.current()) { this.error = '草稿已变化，请重新打开书目。'; return; }
            this.attrs.insert(cite([...new Set([...(this.attrs.keys ?? []), row.key])]));
            this.hide();
          }),
          row.missing ? null : action('编辑', () => this.edit(row)),
          action('移除', () => { this.deleting = row; this.next = ''; }),
        ]);
      }

      onremove(vnode) {
        super.onremove?.(vnode);
        if (this.jump === undefined || !this.attrs.current()) return;
        const { editor } = this.attrs.composer;
        editor.moveCursorTo(this.jump);
        const field = document.activeElement;
        if (field?.matches('textarea')) field.scrollTop += editor.getCaretCoordinates(this.jump).top - field.clientHeight / 3;
      }

      list() {
        const query = this.query.trim().toLocaleLowerCase();
        const options = [...this.records.values()].filter(row => matches(row, query));
        return [
          m('.ExtBibEditor-tools', [
            m('input.FormControl[type=search]', { 'aria-label': '搜索本篇书目', placeholder: '搜索题名、作者或引用键',
              value: this.query, oninput: e => { this.query = e.target.value; this.limit = 24; } }),
            primary('新增出处', () => this.edit(null, this.query)),
          ]),
          m('small', '书目随修订共享。参考文献只列出实际引用的出处。'),
          this.fieldLinks(),
          options.length ? m('ul.ExtBibEditor-results', options.slice(0, this.limit).map(r => this.record(r)))
            : m('p', query ? '没有匹配的记录。' : '本篇还没有出处。添加后，输入 [[cite: 即可引用。'),
          options.length > this.limit ? action('显示更多', () => { this.limit += 24; }) : null,
        ];
      }

      content() {
        return m('.Modal-body', [
          this.error && m('p.Alert.Alert--error[role=alert]', this.error),
          this.form ? this.renderForm() : this.deleting ? this.remove(this.deleting, this.uses.get(this.deleting.key)?.length ?? 0) : this.list(),
        ]);
      }
    };
  });

  const targetId = ({ target, value }) => ['aliases', 'tags'].includes(target) ? target + ':' + value : target;
  const fieldId = ({ key, target, value }) => JSON.stringify([key, target, value]);
  const mergeFields = fields => [...new Map(fields.map(f => [fieldId(f), f])).values()];
})();

module.exports = {};
