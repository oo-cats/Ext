(() => {
  'use strict';

  const node = prefix => ({ prefix, children: new Map(), source: null });
  const sources = node('');
  const matchers = new Map([['reference', reference], ['brace-options', braceOptions]]);
  const optionSources = new Map();
  const referenceContexts = [];
  const insertActions = new Map();

  function register(prefix, source) {
    let current = sources;
    for (const part of prefix.toLowerCase()) {
      if (!current.children.has(part)) current.children.set(part, node(current.prefix + part));
      current = current.children.get(part);
    }
    if (current.source) throw new Error('Duplicate editor completion prefix ' + prefix);
    current.source = source;
  }

  function registerMatcher(kind, matcher) {
    if (matchers.has(kind)) throw new Error('Duplicate editor completion matcher ' + kind);
    matchers.set(kind, matcher);
  }

  function registerOptions(target, source) {
    if (optionSources.has(target)) throw new Error('Duplicate editor option target ' + target);
    optionSources.set(target, source);
  }

  async function request(path, { signal, method = 'GET', body } = {}) {
    const token = app.session.csrfToken;
    const response = await fetch(app.forum.attribute('apiUrl') + '/ext' + path, {
      signal, method, credentials: 'same-origin',
      headers: { Accept: 'application/json', ...(token ? { 'X-CSRF-Token': token } : {}),
        ...(body === undefined ? {} : { 'Content-Type': 'application/json' }) },
      body: body === undefined ? undefined : JSON.stringify(body),
    });
    if (!response.ok) throw new Error('Completion request failed.');
    return response.json();
  }

  window.ExtEditorCompletion = {
    register, registerMatcher, registerOptions, request,
    registerReferenceContext: matcher => referenceContexts.push(matcher),
    registerInsertAction(key, action) {
      if (insertActions.has(key)) throw new Error('Duplicate editor insert action ' + key);
      insertActions.set(key, action);
    },
  };

  const namespace = { className: 'ExtEditorCompletion-types', label: '插入内容', empty: '没有匹配的引用类型' };
  const completionKeys = new Set(['Escape', 'ArrowUp', 'ArrowDown', 'Enter', 'Tab']);

  function namespaceOptions(branch, listedOnly, composer, mark, text) {
    const pending = [branch];
    const options = [];
    for (let i = 0; i < pending.length; i++) {
      const { prefix, source, children } = pending[i];
      if (prefix && source && (!listedOnly || source.menu) && source.available?.() !== false) {
        const text = '[[' + prefix;
        options.push({ key: prefix, label: source.menu?.label ?? source.label,
          detail: source.menu?.detail ?? text, text, continue: true, order: source.menu?.order ?? 0 });
      }
      pending.push(...children.values());
    }
    if (listedOnly) {
      for (const [key, item] of insertActions) {
        if (item.available?.(composer, mark, text) !== false) options.push({ key, ...item });
      }
    }
    return options.sort((a, b) => b.order - a.order).slice(0, 8);
  }

  function reference(mark, composer, text, parser) {
    for (const match of referenceContexts) {
      const result = match(mark, composer, text, parser);
      if (result) return result;
    }
    let current = sources;
    let complete = sources;
    for (const char of mark.head) {
      current = current.children.get(char.toLowerCase());
      if (!current) break;
      if (current.source) complete = current;
    }
    if (mark.label === null && current && (!mark.head || (!current.source && current.children.size))) {
      const options = namespaceOptions(current, !mark.head, composer, mark, text);
      if (options.length) return { source: namespace, query: mark.head, options };
    }
    const source = complete.source;
    if (!source || source.available?.() === false) return null;
    const query = source.query(mark.label ?? mark.head.slice(complete.prefix.length));
    return query === null ? null : { source, query };
  }

  function braceOptions(mark, composer) {
    const source = optionSources.get(mark.target);
    if (!source || source.available?.(composer) === false) return null;
    const used = new Set(mark.used);
    const options = new Map();
    const choices = [...source.choices, ...(source.extraChoices?.(mark.query) ?? [])];
    for (const [name, value, label] of choices) {
      const text = name + '=' + value;
      if (!used.has(name) && text.startsWith(mark.query) && text !== mark.query && !options.has(text)) {
        options.set(text, { key: text, label, detail: text, text, continue: value === '' });
      }
    }
    return options.size ? { source, query: mark.query, options: [...options.values()], context: mark.used.join(' '),
      openOnSelection: true } : null;
  }

  const sameMatch = (first, second) => first && second && first.start === second.start
    && first.end === second.end && first.caret === second.caret && first.query === second.query
    && first.source === second.source && first.context === second.context && first.viewer === second.viewer;

  class EditorCompletion {
    constructor(composer, field, host) {
      this.composer = composer;
      this.editor = composer.editor;
      this.field = field;
      this.host = host;
      this.events = new AbortController();
      this.parser = new window.ExtCompletionParser();
      this.pairs = [];
      const { signal } = this.events;
      field.addEventListener('keydown', event => this.onKey(event), { capture: true, signal });
      field.addEventListener('beforeinput', event => this.onBeforeInput(event), { signal });
      const updateSelection = () => {
        const caret = this.match?.caret;
        if (field.selectionStart === caret && field.selectionEnd === caret) return;
        const match = this.readMatch();
        this.update(this.match || match?.openOnSelection ? match : null);
      };
      field.addEventListener('selectionchange', updateSelection, { signal });
      field.addEventListener('focus', updateSelection, { signal });
      field.addEventListener('blur', () => this.close(), { signal });
      field.addEventListener('compositionstart', () => { this.composing = true; this.close(); }, { signal });
      field.addEventListener('compositionend', () => { this.composing = false; this.update(); }, { signal });
      field.addEventListener('scroll', () => this.position(), { signal });
      window.addEventListener('resize', () => this.position(), { signal });
    }

    syncParser() {
      const hint = this.change;
      const change = this.parser.update(this.field.value, hint);
      this.change = null;
      if (!this.pairs.length) return;

      // Replacing a selected bracket with the same character also retires the automatic pair.
      const edit = change ?? (hint && hint.start < hint.end
        ? { start: hint.start, previousEnd: hint.end, delta: 0 } : null);
      if (!edit) return;
      const { start, previousEnd, delta } = edit;
      this.pairs = this.pairs.filter(pair => {
        if (start <= pair.open || previousEnd > pair.close) return false;
        pair.close += delta;
        return true;
      });
    }

    onBeforeInput(event) {
      this.syncParser();
      const [start, end] = this.editor.getSelectionRange();
      this.change = { value: this.field.value, start, end, type: event.inputType };
      if (event.defaultPrevented || !event.cancelable || this.composing || event.isComposing
        || event.inputType !== 'insertText' || event.data?.length !== 1 || start !== end
        || this.field.disabled || this.field.readOnly) return;

      const char = event.data;
      const close = this.parser.closingFor(char, start);
      if (close) {
        event.preventDefault();
        this.editor.insertBetween(start, start, char + close);
        this.editor.moveCursorTo(start + 1);
        this.syncParser();
        this.pairs.push({ open: start, close: start + 1, symbol: close });
        this.update();
        return;
      }
      const index = this.pairs.findIndex(pair => pair.close === start && pair.symbol === char);
      if (index !== -1 && this.parser.matchesPair(this.pairs[index].open, start)) {
        event.preventDefault();
        this.pairs.splice(index, 1);
        this.editor.moveCursorTo(start + 1);
        this.update();
      }
    }

    openReferences() {
      if (this.composing || this.field.disabled || this.field.readOnly) return;
      const [, caret] = this.editor.getSelectionRange();
      this.editor.moveCursorTo(caret);
      this.field.focus();
      this.dismissed = null;
      const current = this.readMatch();
      if (current?.kind === 'reference') { this.update(current); return; }
      if (!this.parser.canStartReference(caret)) return;
      this.referenceAnchor = { caret, value: this.parser.value };
      this.update();
    }

    readMatch() {
      this.syncParser();
      if (this.composing || this.field.disabled || this.field.readOnly || document.activeElement !== this.field) return null;
      const [start, end] = this.editor.getSelectionRange();
      if (start !== end) return null;
      let mark;
      if (this.referenceAnchor?.caret === end && this.referenceAnchor.value === this.parser.value) {
        mark = { kind: 'reference', start, end, caret: end, head: '', label: null };
      } else {
        this.referenceAnchor = null;
        mark = this.parser.read(end);
      }
      if (!mark) return null;
      if (mark.kind === 'reference' && this.pairs.some(pair => pair.open === mark.start && pair.symbol === ']')) return null;
      const match = matchers.get(mark.kind)?.(mark, this.composer, this.parser.value, this.parser);
      return match ? { ...mark, ...match, viewer: app.session.user?.id() } : null;
    }

    update(match = this.readMatch()) {
      if (sameMatch(match, this.dismissed)) return;
      this.dismissed = null;
      if (!match) { this.close(); return; }
      if (sameMatch(match, this.match)) { this.position(); return; }

      clearTimeout(this.timer);
      this.request?.abort();
      this.match = match;
      this.items = match.options ?? (!match.query ? match.source.emptyOptions?.(this.composer) : undefined) ?? [];
      this.index = 0;
      this.status = match.options ? match.source.empty : match.query ? '正在搜索…' : match.source.hint;
      this.draw();
      if (!match.options && match.query) this.timer = setTimeout(() => this.search(match), 200);
    }

    async search(match) {
      const request = this.request = new AbortController();
      const current = () => this.match === match && sameMatch(match, this.readMatch());
      try {
        const items = await match.source.search(match.query, request.signal, this.composer);
        if (!current()) return;
        this.items = items;
        this.status = match.source.empty;
      } catch {
        if (!current()) return;
        this.status = '搜索失败，请继续输入后重试';
      } finally {
        if (this.request === request) this.request = null;
      }
      this.draw();
    }

    draw() {
      const source = this.match.source;
      m.render(this.host, m('ul.Dropdown-menu', {
        className: source.className, 'aria-label': source.label, onmousedown: event => event.preventDefault(),
      }, this.items.length ? this.items.map((item, index) => m('li', {
        key: item.key, className: index === this.index ? 'active' : '',
      }, m('button[type=button][tabindex=-1]', { title: item.title, onclick: () => this.insert(item) }, [
        m('span', item.label), m('small', item.detail),
      ]))) : m('li.Dropdown-header', { role: 'status' }, this.status)));
      this.position();
    }

    position() {
      const menu = this.host.firstElementChild;
      if (!this.match || !menu) return;
      const caret = this.editor.getCaretCoordinates(this.match.start);
      const field = this.field.getBoundingClientRect();
      const host = this.host.getBoundingClientRect();
      const padding = 6;
      const left = Math.max(padding, Math.min(field.left + caret.left, window.innerWidth - menu.offsetWidth - padding));
      const below = field.top + caret.top + (parseFloat(getComputedStyle(this.field).lineHeight) || 20);
      const above = field.top + caret.top - menu.offsetHeight;
      const top = below + menu.offsetHeight <= window.innerHeight - padding ? below : Math.max(padding, above);
      menu.style.left = `${left - host.left}px`;
      menu.style.top = `${top - host.top}px`;
    }

    onKey(event) {
      if (!this.match || !completionKeys.has(event.key) || event.defaultPrevented || this.composing || event.isComposing
        || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
      const match = this.readMatch();
      if (!sameMatch(match, this.match)) { this.close(); return; }
      if (event.key === 'Escape') {
        this.dismissed = this.match;
        this.close();
      } else if (this.items.length && (event.key === 'ArrowUp' || event.key === 'ArrowDown')) {
        const step = event.key === 'ArrowUp' ? -1 : 1;
        this.index = (this.index + step + this.items.length) % this.items.length;
        this.draw();
        const menu = this.host.firstElementChild;
        const option = menu.children[this.index];
        menu.scrollTop = Math.min(option.offsetTop, Math.max(menu.scrollTop, option.offsetTop + option.offsetHeight - menu.clientHeight));
      } else if (this.items.length && (event.key === 'Enter' || event.key === 'Tab')) {
        this.insert(this.items[this.index], match);
      } else {
        return;
      }
      event.preventDefault();
      event.stopImmediatePropagation();
    }

    insert(item, match = this.readMatch()) {
      if (!sameMatch(match, this.match)) { this.close(); return; }
      this.close();
      const source = this.field.value;
      const insert = text => {
        if (!this.field.isConnected || this.field.disabled || this.field.readOnly || this.field.value !== source
          || this.composer.extTemplateSaving) return;
        const edit = match.source.replacement?.(text, match, this.parser)
          ?? { start: match.start, end: match.end, text };
        this.editor.insertBetween(edit.start, edit.end, edit.text);
        if (item.caretOffset !== undefined) this.editor.moveCursorTo(edit.start + item.caretOffset);
        if (item.continue || item.caretOffset !== undefined) this.update();
      };
      if (item.open) item.open({ composer: this.composer, match, source, insert });
      else insert(item.text);
    }

    close() {
      clearTimeout(this.timer);
      this.request?.abort();
      this.match = null;
      this.referenceAnchor = null;
      if (this.host.firstElementChild) m.render(this.host, null);
    }

    destroy() {
      this.events.abort();
      this.close();
      this.host.remove();
    }
  }

  app.initializers.add('local-ext-editor-completion', () => {
    const registry = flarum.reg;
    const { extend } = registry.get('core', 'common/extend');
    const TextEditorButton = registry.get('core', 'common/components/TextEditorButton');
    registry.onLoad('core', 'common/components/TextEditor', module => {
      const prototype = (module.default ?? module).prototype;
      extend(prototype, 'toolbarItems', function (items) {
        if (!this.attrs.composer || !app.session.user) return;
        items.add('ext-insert-reference', m(TextEditorButton, {
          icon: 'fas fa-plus', title: '插入', 'aria-label': '插入', type: 'button',
          onclick: () => this.extEditorCompletion?.openReferences(),
        }), 15);
      });
      extend(prototype, 'buildEditorParams', function (params) {
        params.inputListeners.push(() => this.extEditorCompletion?.update());
      });
      extend(prototype, 'onbuild', function () {
        const container = this.element.querySelector('.TextEditor-editorContainer');
        const field = container?.querySelector('.TextEditor-editor');
        if (!this.attrs.composer?.editor || !field) return;
        this.extEditorCompletion?.destroy();
        const host = document.createElement('div');
        host.className = 'ExtEditorCompletion';
        container.append(host);
        this.extEditorCompletion = new EditorCompletion(this.attrs.composer, field, host);
      });
      extend(prototype, 'onremove', function () { this.extEditorCompletion?.destroy(); });
    });
  });
})();

module.exports = {};
