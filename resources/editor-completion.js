(() => {
  'use strict';

  const node = prefix => ({ prefix, children: new Map(), source: null });
  const sources = node('');
  const matchers = new Map([['reference', reference], ['brace-options', braceOptions]]);
  const optionSources = new Map();
  const fieldMatchers = new Map();
  const referenceContexts = [];
  const insertActions = new Map();
  let nextListId = 0;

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
    if (!response.ok) {
      const error = new Error('Completion request failed.');
      if (response.status === 422) {
        const result = await response.json().catch(() => null);
        error.detail = result?.errors?.[0]?.detail;
      }
      throw error;
    }
    return response.json();
  }

  function reveal(composer, start) {
    const editor = composer.editor;
    if (!editor) return;
    const focus = () => {
      if (composer.editor !== editor) return;
      editor.moveCursorTo(start);
      editor.reveal?.(start);
    };
    const modal = document.querySelector('.ExtWiki-previewModal');
    if (modal) {
      app.modal.close();
      // Focus only when the modal's focus trap has been removed.
      const observer = new MutationObserver(() => {
        if (!modal.isConnected) { observer.disconnect(); focus(); }
      });
      if (!modal.isConnected) return focus();
      observer.observe(document.body, { subtree: true, childList: true });
      setTimeout(() => observer.disconnect(), 2000);
    } else focus();
  }

  window.ExtEditorCompletion = {
    register, registerMatcher, registerOptions, request,
    focusLine(composer, line, source) {
      if (!composer?.editor || source !== composer.fields.content()) return;
      let start = 0;
      for (let i = 1; i < line; i++) {
        start = source.indexOf('\n', start) + 1;
        if (!start) return;
      }
      reveal(composer, start);
    },
    registerFieldMatcher(editorKey, matcher) {
      if (fieldMatchers.has(editorKey)) throw new Error('Duplicate editor field matcher ' + editorKey);
      fieldMatchers.set(editorKey, matcher);
    },
    registerReferenceContext: matcher => referenceContexts.push(matcher),
    registerInsertAction(key, action) {
      if (insertActions.has(key)) throw new Error('Duplicate editor insert action ' + key);
      insertActions.set(key, action);
    },
  };

  const namespace = { className: 'ExtEditorCompletion-types', label: '插入内容', empty: '没有匹配的引用类型' };
  const completionKeys = new Set(['Escape', 'ArrowUp', 'ArrowDown', 'Enter', 'Tab']);

  function namespaceOptions(branch, listedOnly, composer, mark, text, parser) {
    const pending = [branch];
    const options = [];
    for (let i = 0; i < pending.length; i++) {
      const { prefix, source, children } = pending[i];
      if (prefix && source && (!listedOnly || source.menu) && source.available?.(composer, mark, parser) !== false) {
        const text = '[[' + prefix;
        options.push({ key: prefix, label: source.menu?.label ?? source.label, icon: source.menu?.icon,
          detail: source.menu?.detail ?? text, text, continue: true, order: source.menu?.order ?? 0 });
      }
      pending.push(...children.values());
    }
    if (listedOnly) {
      for (const [key, item] of insertActions) {
        if (item.available?.(composer, mark, text, parser) !== false) options.push({ key, ...item });
      }
    }
    return options.sort((a, b) => b.order - a.order);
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
      const options = namespaceOptions(current, !mark.head, composer, mark, text, parser);
      if (options.length) return { source: namespace, query: mark.head, options };
    }
    const source = complete.source;
    if (!source || source.available?.(composer, mark, parser) === false) return null;
    const query = source.query(mark.label ?? mark.head.slice(complete.prefix.length));
    if (query === null) return null;
    return { source, query, options: source.localOptions?.(composer, query, parser, mark) };
  }

  function braceOptions(mark, composer, text, parser) {
    const source = optionSources.get(mark.target);
    if (!source || source.available?.(composer, mark, parser) === false) return null;
    const used = new Set(mark.used);
    const options = new Map();
    const choices = [...source.choices, ...(source.extraChoices?.(mark.query) ?? [])];
    for (const [name, value, label] of choices) {
      const text = name + '=' + value;
      if (!text.split(' ').some(part => used.has(part.split('=', 1)[0])) && text.startsWith(mark.query) && text !== mark.query && !options.has(text)) {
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
      this.listId = 'ext-completion-' + ++nextListId;
      this.events = new AbortController();
      this.parser = this.editor.parser;
      this.pairs = [];
      const { signal } = this.events;
      field.addEventListener('keydown', event => this.onKey(event), { capture: true, signal });
      field.addEventListener('beforeinput', event => this.onBeforeInput(event), { capture: true, signal });
      field.addEventListener('focus', () => this.selectionChanged(), { signal });
      field.addEventListener('blur', () => this.close(), { signal });
      field.addEventListener('compositionstart', () => { this.composing = true; this.close(); }, { signal });
      field.addEventListener('compositionend', () => { this.composing = false; }, { signal });
      const reposition = () => {
        if (!this.match || this.frame) return;
        this.frame = requestAnimationFrame(() => {
          this.frame = null;
          this.position();
        });
      };
      this.reposition = reposition;
      this.editor.view.scrollDOM.addEventListener('scroll', reposition, { signal });
      window.addEventListener('resize', reposition, { signal });
      window.visualViewport?.addEventListener('resize', reposition, { signal });
      window.visualViewport?.addEventListener('scroll', reposition, { signal });
      this.resize = new ResizeObserver(reposition);
      this.resize.observe(field);
    }

    selectionChanged() {
      const [start, end] = this.editor.getSelectionRange();
      if (this.match && start === this.match.caret && end === start) return;
      const match = this.readMatch();
      this.update(this.match || match?.openOnSelection ? match : null);
    }

    onChange(update) {
      if (!update.docChanged) return this.selectionChanged();
      this.pairs = this.pairs.filter(pair => {
        const { changes } = update;
        if (changes.touchesRange(pair.open, pair.open + 1) === 'cover' || changes.touchesRange(pair.close, pair.close + 1) === 'cover') return false;
        pair.open = changes.mapPos(pair.open, 1);
        pair.close = changes.mapPos(pair.close, 1);
        return pair.open < pair.close && this.parser.value.charAt(pair.close) === pair.symbol;
      });
      if (update.transactions.some(tr => tr.isUserEvent('input.type') || tr.isUserEvent('delete'))) this.update();
      else this.close();
    }

    reset() {
      this.close();
      this.dismissed = null;
      this.pairs = [];
    }

    onBeforeInput(event) {
      const [start, end] = this.editor.getSelectionRange();
      if (event.defaultPrevented || !event.cancelable || this.composing || event.isComposing || start !== end
        || this.editor.locked) return;

      if (event.inputType === 'deleteContentBackward' && this.pairs.some(pair => pair.open === start - 1
        && pair.close === start && pair.symbol === this.parser.value.charAt(start))) {
        event.preventDefault();
        this.editor.insertBetween(start - 1, start + 1, '');
        this.update();
        return;
      }
      if (event.inputType !== 'insertText' || event.data?.length !== 1) return;
      const char = event.data;
      const close = this.parser.closingFor(char, start);
      if (close) {
        event.preventDefault();
        this.editor.replace({ start, end: start, text: char + close, selection: [start + 1, start + 1] });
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
      if (this.composing || this.editor.locked) return;
      const [start, caret] = this.editor.getSelectionRange();
      this.editor.focus();
      this.selectedRange = start !== caret ? [start, caret] : null;
      this.dismissed = null;
      this.explicitAt = caret;
      const current = this.readMatch();
      if (current) { this.update(current); return; }
      if (!this.parser.canStartReference(caret)) return;
      this.referenceAnchor = { caret, value: this.parser.value };
      this.update();
    }

    readMatch() {
      if (this.composing || this.editor.locked || !this.editor.view.hasFocus || this.editor.composing) return null;
      const [start, end] = this.editor.getSelectionRange();
      if (start !== end && (this.selectedRange?.[0] !== start || this.selectedRange[1] !== end)) return null;
      if (this.explicitAt !== end) this.explicitAt = null;
      const viewer = app.session.user?.id();
      const type = window.ExtDocumentTypes?.forComposer(this.composer);
      if (start !== end) {
        if (!this.parser.canStartReference(end) || (type?.typeKey === 'wiki' && window.ExtWikiMetadataAt?.(this.parser, end))) return null;
        const mark = { kind: 'reference', start: end, end, caret: end, head: '', label: null };
        return { ...mark, ...reference(mark, this.composer, this.parser.value, this.parser), viewer };
      }
      const fieldMatch = fieldMatchers.get(type?.editorKey)?.(end, this.composer, this.parser, this.explicitAt === end);
      if (fieldMatch) return { ...fieldMatch, viewer };
      if (type?.typeKey === 'wiki' && window.ExtWikiMetadataAt?.(this.parser, end)) return null;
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
      return match ? { ...mark, ...match, viewer } : null;
    }

    update(match = this.readMatch()) {
      if (sameMatch(match, this.dismissed)) return;
      this.dismissed = null;
      if (!match) { this.close(); return; }
      if (sameMatch(match, this.match)) return;

      clearTimeout(this.timer);
      this.request?.abort();
      this.editor.closeNative();
      this.submenu = null;
      this.match = match;
      this.items = match.options ?? (!match.query ? match.source.emptyOptions?.(this.composer) : undefined) ?? [];
      this.index = 0;
      this.status = match.options ? match.source.empty : match.query ? '正在搜索…' : match.source.hint;
      this.draw();
      if (!match.options && match.query) this.timer = setTimeout(() => this.search(match), 150);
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
        this.status = '搜索失败';
        this.items = [{ key: 'retry', label: '重试搜索', detail: match.query, retry: true }];
      } finally {
        if (this.request === request) this.request = null;
      }
      this.draw();
    }

    draw(resetPosition = true) {
      const source = this.submenu ?? this.match.source;
      m.render(this.host, m('ul.Dropdown-menu', {
        id: this.listId, role: 'listbox',
        className: source.className, 'aria-label': source.label, onmousedown: event => event.preventDefault(),
      }, this.items.length ? this.items.map((item, index) => m('li', {
        key: item.key, role: 'option', id: this.listId + '-' + index, 'aria-selected': String(index === this.index),
        className: index === this.index ? 'active' : '',
      }, m('button[type=button][tabindex=-1]', { title: item.title ?? [item.label, item.detail].filter(Boolean).join(' · '), onclick: () => this.insert(item) }, [
        item.icon && m('i.fa-fw', { className: item.icon, 'aria-hidden': true }),
        m('span', item.label), item.detail ? m('small', item.detail) : null,
      ]))) : m('li.Dropdown-header', { role: 'status' }, this.status)));
      const active = this.field;
      active.setAttribute('aria-controls', this.listId);
      active.setAttribute('aria-autocomplete', 'list');
      if (this.items.length) active.setAttribute('aria-activedescendant', this.listId + '-' + this.index);
      else active.removeAttribute('aria-activedescendant');
      if (resetPosition) {
        this.host.firstElementChild.scrollTop = 0;
        // CodeMirror can only measure the caret once its current transaction has finished.
        this.reposition();
      }
    }

    position() {
      const menu = this.host.firstElementChild;
      if (!this.match || !menu) return;
      const caret = this.editor.getCaretCoordinates(this.match.caret);
      const field = this.editor.view.dom.getBoundingClientRect();
      const host = this.host.getBoundingClientRect();
      const padding = 6;
      const viewport = window.visualViewport;
      const x = viewport?.offsetLeft ?? 0;
      const y = viewport?.offsetTop ?? 0;
      const right = x + (viewport?.width ?? document.documentElement.clientWidth) - padding;
      const bottom = y + (viewport?.height ?? window.innerHeight) - padding;
      const lineTop = field.top + caret.top;
      const lineBottom = lineTop + (parseFloat(getComputedStyle(this.field).lineHeight) || 20);
      if (lineBottom <= Math.max(field.top, y) || lineTop >= Math.min(field.bottom, bottom)) {
        menu.style.visibility = 'hidden';
        return;
      }
      menu.style.visibility = '';
      const above = lineTop - y - padding;
      const below = bottom - lineBottom;
      const upward = above > below && below < Math.min(260, menu.scrollHeight + 2);
      menu.style.maxHeight = Math.max(0, Math.min(260, upward ? above : below)) + 'px';
      menu.style.maxWidth = Math.max(0, right - x - padding) + 'px';
      const left = Math.max(x + padding, Math.min(field.left + caret.left, right - menu.offsetWidth));
      const top = upward ? lineTop - menu.offsetHeight : lineBottom;
      menu.style.left = `${left - host.left}px`;
      menu.style.top = `${top - host.top}px`;
    }

    onKey(event) {
      if (this.editor.composing || event.isComposing) return;
      if (event.key === 'Backspace' && !event.ctrlKey && !event.altKey && !event.metaKey) {
        const [start, end] = this.editor.getSelectionRange();
        if (start === end && this.pairs.some(p => p.open === start - 1 && p.close === start)) {
          event.preventDefault();
          event.stopImmediatePropagation();
          this.editor.insertBetween(start - 1, start + 1, '');
          return;
        }
      }
      if (event.ctrlKey && event.code === 'Space' && !event.altKey && !event.metaKey && !event.shiftKey
        && !event.defaultPrevented && !this.composing && !event.isComposing) {
        event.preventDefault();
        this.openReferences();
        return;
      }
      if (!this.match || !completionKeys.has(event.key) || event.defaultPrevented || this.composing || event.isComposing
        || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
      const match = this.readMatch();
      if (!sameMatch(match, this.match)) { this.close(); return; }
      if (event.key === 'Escape') {
        this.dismissed = this.match;
        this.close();
      } else if (this.host.firstElementChild.style.visibility === 'hidden') {
        this.close();
        return;
      } else if (this.items.length && (event.key === 'ArrowUp' || event.key === 'ArrowDown')) {
        const step = event.key === 'ArrowUp' ? -1 : 1;
        this.index = (this.index + step + this.items.length) % this.items.length;
        this.draw(false);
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
      if (item.retry) {
        this.close();
        this.update(match);
        return;
      }
      if (item.submenu) {
        this.submenu = item.submenu(this.composer);
        this.items = this.submenu.options;
        this.index = 0;
        this.draw();
        return;
      }
      const provider = this.submenu ?? match.source;
      this.close();
      const source = item.open ? this.editor.flush() : null;
      const epoch = this.editor.epoch;
      const insert = text => {
        if (!this.field.isConnected || this.editor.locked || this.editor.epoch !== epoch || (source !== null && this.editor.flush() !== source)
          || this.composer.extTemplateSaving) return;
        const edit = item.edit?.(match, this.parser) ?? provider.replacement?.(text, match, this.parser)
          ?? { start: match.start, end: match.end, text };
        if (edit.changes) this.editor.apply(edit);
        else {
          const caret = edit.caret ?? (item.caretOffset === undefined ? null : edit.start + item.caretOffset);
          this.editor.replace({ ...edit, selection: caret === null ? undefined : [caret, caret] });
        }
        this.editor.focus();
        if (item.continue || item.caretOffset !== undefined) this.update();
      };
      if (item.open) item.open({ composer: this.composer, match, source, insert });
      else insert(item.text);
    }

    close() {
      clearTimeout(this.timer);
      this.request?.abort();
      this.match = null;
      this.submenu = null;
      this.explicitAt = null;
      this.referenceAnchor = null;
      this.selectedRange = null;
      if (this.host.firstElementChild) {
        m.render(this.host, null);
        const active = this.field;
        active.removeAttribute('aria-controls');
        active.removeAttribute('aria-autocomplete');
        active.removeAttribute('aria-activedescendant');
      }
    }

    destroy() {
      this.events.abort();
      this.resize.disconnect();
      cancelAnimationFrame(this.frame);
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
        if (!this.kernel || !app.session.user) return;
        items.add('ext-insert-reference', m(TextEditorButton, {
          icon: 'fas fa-plus', title: '插入', 'aria-label': '插入', type: 'button',
          onclick: () => this.extEditorCompletion?.openReferences(),
        }), 15);
        const active = !!this.driver?.showInline;
        const label = '行内预览';
        items.add('ext-media-source', m(TextEditorButton, {
          icon: 'fas fa-images', title: label, 'aria-label': label, type: 'button', 'aria-pressed': String(active),
          onclick: () => {
            if (!this.driver) return;
            this.driver.inline(!this.driver.showInline);
            this.driver.focus();
          },
        }), 14);
      });
      extend(prototype, 'onbuild', function () {
        const container = this.element.querySelector('.TextEditor-editorContainer');
        const field = this.driver?.el;
        if (!field) return;
        this.extEditorCompletion?.destroy();
        const host = document.createElement('div');
        host.className = 'ExtEditorCompletion';
        container.append(host);
        this.extEditorCompletion = new EditorCompletion(this.attrs.composer, field, host);
        field.extCompletion = this.extEditorCompletion;
      });
      extend(prototype, 'onremove', function () { this.extEditorCompletion?.destroy(); });
    });
  });
})();

module.exports = {};
