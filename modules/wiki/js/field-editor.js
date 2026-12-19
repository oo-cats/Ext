(() => {
  'use strict';

  const names = { summary: '简介', aliases: '别名', tags: '关键词', image: '主图', relatedIds: '关联条目' };
  const keyPattern = /^[a-zA-Z][a-zA-Z0-9_-]*$/;
  const hint = '请在源码中修改此项，以保留原有 YAML 格式。';

  function scalar(raw) {
    let quote, end = raw.length;
    for (let i = 0; i < raw.length; i++) {
      const char = raw[i];
      if (quote) {
        if (quote === '"' && char === '\\') i++;
        else if (quote === char) quote = null;
      } else if (char === '"' || char === "'") quote = char;
      else if (char === '#' && (!i || /\s/.test(raw[i - 1]))) { end = i; break; }
    }
    const token = raw.slice(0, end).trimEnd();
    const suffix = raw.slice(token.length);
    const locked = !!quote || /^[|>!&*]/.test(token) || (token.startsWith('[') && !token.endsWith(']'))
      || (token.startsWith('{') && token !== '{}');
    return { token, suffix: suffix.startsWith('#') ? ' ' + suffix : suffix, locked };
  }

  // Locate scalar fields and simple string lists here. The server is the authority for YAML and field types.
  function index(source) {
    const end = window.ExtWikiBodyStart(source);
    const newline = source.includes('\r\n') ? '\r\n' : '\n';
    if (end > source.length) throw new Error('请用独占一行的 --- 结束 Wiki 资料段。');
    const lines = end ? source.slice(0, end).split(newline) : ['---', '---', '', ''];
    const close = lines.findIndex((line, i) => i > 0 && /^---[ \t]*$/.test(line));
    if (close < 1) throw new Error(hint);
    const slots = new Map();
    let extra, last, indent;
    for (let i = 1; i < close; i++) {
      const line = lines[i];
      if (/^\s*(?:#.*)?$/.test(line)) continue;
      const hit = /^( *)([a-zA-Z][a-zA-Z0-9_-]*):(?=\s|$)([ \t]*)(.*)$/.exec(line);
      if (!hit || (hit[1] && !extra)) {
        if (!last || !/^ /.test(line)) throw new Error(hint);
        const item = /^( +)-[ \t]+(.+)$/.exec(line);
        const value = item && scalar(item[2]);
        if (value?.token && !last.token && !value.locked && !value.suffix.trim()
          && item[1].length > last.indent.length && item[1] === (last.listIndent ?? item[1])
          && last.i + (last.count ?? 0) + 1 === i && !/^(?:\{|\[)|:\s/.test(value.token)) {
          last.listIndent = item[1];
          last.count = i - last.i;
        } else last.locked = true;
        continue;
      }
      const [, spaces, key, gap, raw] = hit;
      if (!spaces) {
        if (extra) extra.end = i;
        extra = null;
      } else {
        indent ??= spaces;
        if (spaces !== indent) { last.locked = true; continue; }
      }
      const id = spaces ? 'extra.' + key : key;
      if (slots.has(id)) throw new Error(hint);
      const prefix = spaces + key + ':' + (gap || ' ');
      last = { i, prefix, indent: spaces, ...scalar(raw) };
      slots.set(id, last);
      if (id === 'extra') {
        extra = last;
        extra.end = close;
        extra.locked ||= !['', '{}', 'null', '~'].includes(extra.token);
      }
    }
    return { lines, slots, close, end, newline, indent: indent || '  ' };
  }

  function rewrite(source, layout, changes) {
    const { lines: original, slots, close, end, newline, indent } = layout;
    if (!changes.size) return source;
    const lines = [...original];
    const main = [], nested = [];
    for (const [key, value] of changes) {
      const row = slots.get(key);
      const child = key.startsWith('extra.');
      const name = child ? key.slice(6) : key;
      if (row?.locked || !keyPattern.test(name) || (child && slots.get('extra')?.locked)) throw new Error(hint);
      if (row?.count) {
        for (let i = 1; i <= row.count; i++) lines[row.i + i] = null;
        if (Array.isArray(value) && value.length) {
          lines[row.i] += newline + value.map(text => row.listIndent + '- ' + JSON.stringify(text)).join(newline);
          continue;
        }
      }
      if (value === null) {
        if (row) lines[row.i] = row.suffix.trim() ? row.indent + row.suffix.trimStart() : null;
      } else if (row) {
        lines[row.i] = row.prefix + JSON.stringify(value) + row.suffix;
      } else {
        (child ? nested : main).push((child ? indent : '') + name + ': ' + JSON.stringify(value));
      }
    }
    if (nested.length) {
      const extra = slots.get('extra');
      if (extra) {
        if (extra.token) lines[extra.i] = 'extra:' + extra.suffix;
        lines.splice(extra.end, 0, ...nested);
      } else main.push('extra:', ...nested);
    }
    lines.splice(close + (slots.has('extra') ? nested.length : 0), 0, ...main);
    return lines.filter(line => line !== null).join(newline) + source.slice(end);
  }

  function definitions(type, info, layout) {
    const data = { summary: info.summary ?? '', aliases: info.aliases ?? [], tags: info.tags ?? [] };
    const rows = [];
    function add(key, schema, initial) {
      const slot = layout.slots.get(key);
      const value = schema.type === 'array' ? (initial ?? []).join('\n') : String(initial ?? '');
      rows.push({ key, schema, title: names[key] ?? schema.title ?? key, slot, value, initial: value,
        locked: !!slot?.locked || key.startsWith('extra.') && !!layout.slots.get('extra')?.locked });
    }
    for (const [key, value] of Object.entries(data)) add(key, { type: Array.isArray(value) ? 'array' : 'string' }, value);
    const extra = new Map((info.facts ?? []).map(fact => [fact.key, fact.values]));
    for (const [key, schema] of Object.entries(type.fieldSchema?.properties ?? {})) {
      if (!keyPattern.test(key) || !['string', 'integer', 'array'].includes(schema.type)
        || schema.type === 'array' && schema.items?.type !== 'string') continue;
      const values = extra.get(key) ?? [];
      add('extra.' + key, schema, schema.type === 'array' ? values : values[0]);
    }
    return rows;
  }

  function changes(rows) {
    const patch = new Map();
    for (const row of rows) {
      if (row.locked || row.value === row.initial) continue;
      const raw = row.value.trim();
      let value = raw;
      if (!raw && row.key.startsWith('extra.')) value = null;
      else if (row.schema.type === 'array') value = raw.split(/\r?\n/).map(t => t.trim()).filter(Boolean);
      else if (row.schema.type === 'integer') {
        value = Number(raw);
        if (!Number.isSafeInteger(value)) throw new Error(row.title + '需要填写整数。');
      }
      patch.set(row.key, value);
    }
    return patch;
  }

  const current = composer => window.ExtWikiPostPreview(composer)?.wikiPreview;
  const same = (composer, before) => app.session.user === before.user && composer.fields === before.fields
    && composer.editor === before.editor && JSON.stringify(current(composer)) === before.signature;
  const button = (label, onclick, attrs = {}) => m('button.Button[type=button]', { onclick, ...attrs }, label);
  const message = error => error.detail && /[\u4e00-\u9fff]/.test(error.detail) ? error.detail
    : error.message && /[\u4e00-\u9fff]/.test(error.message) ? error.message : '请核对字段格式、值和编辑权限后重试。';

  let Panel;
  function panelClass() {
    const Modal = flarum.reg.get('core', 'common/components/Modal');
    return class WikiFields extends Modal {
      oninit(vnode) {
        super.oninit(vnode);
        this.composer = this.attrs.composer;
        this.base = this.attrs.base;
        this.source = this.base.view.content;
        this.query = '';
        this.load();
      }

      title() { return '编辑 Wiki 资料'; }
      className() { return 'ExtWiki-fieldsModal'; }
      hide() { this.closed = true; this.pending?.abort(); super.hide(); }
      onremove(vnode) {
        this.closed = true;
        this.pending?.abort();
        super.onremove?.(vnode);
        if (this.jump) requestAnimationFrame(() => {
          if (!app.modal.modal && same(this.composer, this.base)) window.ExtEditorCompletion.focusLine(this.composer, this.jump, this.source);
        });
      }

      async preview(content, draftPatch = {}) {
        if (!same(this.composer, this.base)) throw new Error('草稿已变化，请重新打开资料面板。');
        this.pending = new AbortController();
        const { data } = await window.ExtEditorCompletion.request('/wiki/preview', {
          method: 'POST', signal: this.pending.signal, body: { ...this.base.view, content, draftPatch },
        });
        if (this.closed || !same(this.composer, this.base)) throw new Error('草稿已变化，请重新打开资料面板。');
        return data;
      }

      async load() {
        this.busy = true;
        this.error = '';
        try {
          this.layout = index(this.source);
          const data = await this.preview(this.source);
          this.rows = definitions(this.base.type, data.infobox, this.layout);
        } catch (error) { this.error = message(error); }
        finally { this.busy = false; if (!this.closed) m.redraw(); }
      }

      async apply() {
        if (this.busy) return;
        this.busy = true;
        this.error = '';
        try {
          const updates = changes(this.rows);
          const local = new Map(updates);
          const draftPatch = {};
          if (!this.layout.slots.has('extra') && this.layout.end) {
            for (const [key, value] of updates) {
              if (key.startsWith('extra.') && value !== null) {
                (draftPatch.extra ??= {})[key.slice(6)] = value;
                local.delete(key);
              }
            }
          }
          const candidate = rewrite(this.source, this.layout, local);
          const data = await this.preview(candidate, draftPatch);
          const content = data.source;
          if (!content || (!draftPatch.extra && candidate !== content)
            || content.slice(window.ExtWikiBodyStart(content)) !== candidate.slice(window.ExtWikiBodyStart(candidate))) throw new Error(hint);
          if (content === this.source) { this.hide(); return; }
          const verified = definitions(this.base.type, data.infobox, index(content));
          const original = new Map(this.rows.map(row => [row.key, row.initial]));
          for (const row of verified) {
            const expected = updates.has(row.key) ? updates.get(row.key) : original.get(row.key);
            const value = Array.isArray(expected) ? expected.join('\n') : String(expected ?? '');
            if (row.initial !== value) throw new Error(row.title + '无法安全回写，请核对源码。');
          }
          const delta = content.length - this.source.length;
          const oldEnd = this.layout.end;
          const selection = this.base.selection.map(n => n < oldEnd ? Math.min(n, oldEnd + delta) : n + delta);
          if (!window.ExtWriting.replace(this.composer, { start: 0, end: oldEnd, text: content.slice(0, oldEnd + delta), selection })) {
            throw new Error('编辑器已切换，请重新打开资料面板。');
          }
          this.hide();
          app.alerts.show({ type: 'success' }, '资料已应用到草稿。');
        } catch (error) { this.error = message(error); }
        finally { this.busy = false; if (!this.closed) m.redraw(); }
      }

      locate(line) {
        if (this.rows?.some(row => row.initial !== row.value) && !window.confirm('放弃面板中尚未应用的修改，返回源码？')) return;
        this.jump = line;
        this.hide();
      }

      row(row) {
        const { key, title, schema, slot } = row;
        const list = schema.type === 'array';
        const multi = list || key === 'summary';
        const attrs = {
          id: 'ext-field-' + key, value: row.value, readOnly: row.locked,
          oninput: e => row.value = e.target.value,
          placeholder: row.locked ? hint : list ? '每行一项' : schema.format === 'month-day-or-date' ? 'YYYY-MM-DD 或 MM-DD' : '',
          ...(!multi && { type: schema.type === 'integer' ? 'number' : schema.format === 'date' ? 'date' : 'text' }),
          ...(schema.minimum && { min: schema.minimum }),
        };
        return m('.ExtWiki-field', { key }, [
          m('div', [m('label', { for: attrs.id }, title), slot && button(row.locked ? '在源码修改' : '定位', () => this.locate(slot.i + 1),
            { className: 'Button--link', title: '第 ' + (slot.i + 1) + ' 行' })]),
          m(multi ? 'textarea.FormControl[rows=2]' : 'input.FormControl', attrs),
        ]);
      }

      content() {
        const filter = this.query.trim().toLowerCase();
        const rows = this.rows?.filter(row => filter ? (row.title + ' ' + row.key).toLowerCase().includes(filter)
          : this.more || !row.key.startsWith('extra.') || row.slot || row.value);
        const extra = this.rows && this.rows.length - rows.length;
        return m('.Modal-body.ExtWiki-fieldsBody', [
          this.error && m('p[role=alert]', this.error),
          !this.rows ? (this.busy ? m('p[role=status]', '正在读取资料…')
            : [button('定位资料段', () => this.locate(1)), button('重试', () => this.load())]) : [
            m('input.FormControl[type=search][placeholder=按字段名查找][aria-label=查找资料字段]', {
              value: this.query, oninput: e => this.query = e.target.value,
            }),
            m('fieldset', { disabled: this.busy }, [
              m('.ExtWiki-fieldGrid', rows.map(row => this.row(row))),
              filter && !rows.length && m('p', '没有匹配的资料字段。'),
              !filter && !!extra && button('显示其他字段 · ' + extra, () => this.more = true, { className: 'Button--link' }),
              !filter && ['image', 'relatedIds'].map(key => {
                const slot = this.layout.slots.get(key);
                return slot && button('定位' + names[key], () => this.locate(slot.i + 1), { className: 'Button--link' });
              }),
            ]),
            m('.ExtWiki-fieldActions', [
              button('取消', () => this.hide()),
              button(this.busy ? '正在核对…' : '应用到草稿', () => this.apply(), {
                className: 'Button--primary', disabled: this.busy || !this.rows.some(row => row.initial !== row.value),
              }),
            ]),
          ],
        ]);
      }
    };
  }

  window.ExtWikiFields = {
    open(composer) {
      if (composer.extTemplateType || composer.extTemplateDisposed) return;
      const type = window.ExtDocumentTypes.forComposer(composer);
      const view = type?.typeKey === 'wiki' && current(composer);
      if (!view || !composer.editor) return;
      const base = { type, view, user: app.session.user, signature: JSON.stringify(view),
        fields: composer.fields, editor: composer.editor, selection: composer.editor.getSelectionRange() };
      Panel ??= panelClass();
      app.modal.show(Panel, { composer, base });
    },
  };
})();
module.exports = {};
