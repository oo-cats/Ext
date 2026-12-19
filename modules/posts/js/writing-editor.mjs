import { EditorState, Compartment, StateEffect } from '@codemirror/state';
import { EditorView, keymap, lineNumbers, highlightActiveLine, drawSelection, placeholder } from '@codemirror/view';
import { history, historyKeymap, defaultKeymap, invertedEffects, isolateHistory } from '@codemirror/commands';
import { foldGutter, foldKeymap } from '@codemirror/language';
import { search, searchKeymap, openSearchPanel } from '@codemirror/search';
import { format, continueList } from './writing-commands.mjs';
import { inlineReferences } from './writing-inline.mjs';
export { formatKeys } from './writing-commands.mjs';

const labels = {
  'Find': '查找', 'Replace': '替换', 'next': '下一个', 'previous': '上一个', 'all': '全部',
  'match case': '区分大小写', 'by word': '全词', 'regexp': '正则表达式',
  'replace': '替换', 'replace all': '全部替换', 'close': '关闭', 'Go to line': '转到行',
  'Fold line': '折叠', 'Unfold line': '展开', 'Go': '前往', 'No matches': '没有匹配',
};

const metadata = composer => ({
  book: window.ExtBibliography?.get(composer),
  bylines: composer.fields.extWikiBylines,
  title: composer.fields.title?.(),
  musicTitle: composer.fields.extMusic?.title,
  musicFolder: composer.fields.extMusic?.folderId,
});
const patch = StateEffect.define();
const inverse = invertedEffects.of(tr => tr.effects.filter(e => e.is(patch))
  .map(({ value: { before, after } }) => patch.of({ before: after, after: before })));
const clamp = (pos, length) => Math.max(0, Math.min(length, pos));

// Opening another revision often leaves most lines intact. Replacing them
// all invalidates CodeMirror's viewport, syntax tree and line measurements.
// Limit this work to whole-document imports, never ordinary input or paste.
function replacement(doc, start, end, insert) {
  if (start !== 0 || end !== doc.length || Math.min(end, insert.length) < 10000) {
    return { from: start, to: end, insert };
  }
  const unchanged = (direction, limit) => {
    const a = doc.iter(direction), b = insert.iter(direction);
    let size = 0;
    while (size < limit) {
      a.next();
      b.next();
      if (a.done || b.done || a.value !== b.value || size + a.value.length > limit) break;
      size += a.value.length;
    }
    return size;
  };
  const limit = Math.min(end, insert.length);
  const from = unchanged(1, limit);
  const suffix = unchanged(-1, limit - from);
  return { from, to: end - suffix, insert: insert.slice(from, insert.length - suffix) };
}

export class Driver {
  history = new Compartment();
  access = new Compartment();
  tools = new Compartment();
  hint = new Compartment();
  language = new Compartment();
  visual = new Compartment();
  events = new AbortController();
  anchors = new Set();
  parser = new window.ExtCompletionParser();
  docRev = 0;
  editRev = 0;
  epoch = 0;
  snapshots = 0;

  constructor(component, parent, params, schedule) {
    this.component = component;
    this.composer = component.attrs.composer;
    this.fields = this.composer.fields;
    this.params = params;
    this.schedule = schedule;
    this.locked = params.disabled;
    this.label = params.placeholder;
    this.context = this.signature();
    this.parser.setPreamble(this.preamble());
    this.view = new EditorView({
      parent, doc: params.value,
      dispatchTransactions: (transactions, view) => {
        for (const tr of transactions) if (tr.docChanged) this.parser.updateDocument(tr.newDoc, tr.changes);
        view.update(transactions);
      },
      extensions: [
        EditorState.phrases.of(labels), EditorView.lineWrapping, drawSelection(),
        EditorView.editorAttributes.of({ class: params.classNames.join(' '), tabindex: '-1' }),
        EditorView.contentAttributes.of({ 'aria-label': this.composer.extTemplateType ? '模板正文' : '帖子正文', spellcheck: 'false' }),
        this.access.of(this.permissions()), this.hint.of(placeholder(this.label)), this.tools.of([]),
        this.visual.of([]), this.history.of(history()), inverse, search({ top: true }),
        keymap.of([
          { key: 'Mod-b', run: () => this.format('bold') },
          { key: 'Mod-i', run: () => this.format('italic') },
          { key: 'Mod-Enter', run: () => { if (!this.locked && !this.composing) params.onsubmit(); return true; } },
          { key: 'Enter', run: () => !this.composing && !this.locked && continueList(this) },
          ...searchKeymap, ...historyKeymap, ...foldKeymap,
        ]),
        this.language.of([]), keymap.of(defaultKeymap),
        EditorView.updateListener.of(update => this.changed(update)),
      ],
    });
    const { view } = this;
    this.el = view.contentDOM;
    this.parser.updateDocument(view.state.doc);
    this.setupProjection();
    this.listen();
    this.loadLanguage();
  }

  current() {
    return !this.disposed && this.composer.fields === this.fields && this.composer.editor === this;
  }

  async loadLanguage() {
    try {
      const { language } = await import('./writing-language.mjs');
      if (!this.current()) return;
      this.configure(this.language, language);
    } catch {
      if (this.current()) app.alerts.show({ type: 'warning' }, 'Markdown 高亮未加载，正文仍可编辑。');
    }
  }

  // Keep the original Mithril stream and its subscriptions. Only consumers that
  // actually request the field need a string, including external quote handlers.
  setupProjection() {
    const stream = this.stream = this.fields.content;
    this.synced = 0;
    this.project = () => { this.flush(); return stream; };
    Object.defineProperty(this.fields, 'content', { enumerable: true, configurable: true, get: this.project });
  }

  flush() {
    if (this.synced !== this.docRev && this.current()) {
      const text = this.view.state.doc.toString();
      this.synced = this.docRev;
      this.snapshots++;
      this.params.oninput(text);
    }
    return this.stream();
  }

  get waitForPause() { return this.slowPreview || this.view.state.doc.length >= 10000; }
  get composing() { return this.inComposition || this.view.composing; }
  getSelectionRange() {
    const { from, to } = this.view.state.selection.main;
    return [from, to];
  }
  getLastNChars(n) {
    const end = this.view.state.selection.main.from;
    return this.view.state.doc.sliceString(Math.max(0, end - n), end);
  }
  getCaretCoordinates(at) {
    const box = this.view.coordsAtPos(clamp(at, this.view.state.doc.length));
    const root = this.view.dom.getBoundingClientRect();
    return box ? { left: box.left - root.left, top: box.top - root.top } : { top: -100, left: 0 };
  }
  focus() { if (this.current() && !this.locked) this.view.focus(); }
  select(a, b = a, direction, scrollIntoView = false) {
    if (!this.current()) return;
    const selection = direction === 'backward' ? { anchor: b, head: a } : { anchor: a, head: b };
    if (this.batch) this.batch.selection = selection;
    else this.view.dispatch({ selection, scrollIntoView });
  }
  moveCursorTo(at) {
    at = clamp(at, this.view.state.doc.length);
    this.select(at, at, undefined, true);
    this.focus();
  }
  reveal(at) { this.view.dispatch({ effects: EditorView.scrollIntoView(at, { y: 'start', yMargin: 36 }) }); }
  find() { openSearchPanel(this.view); }
  insertAtCursor(text) { this.insertBetween(...this.getSelectionRange(), text); }
  insertAt(at, text) { this.insertBetween(at, at, text); }
  replaceBeforeCursor(start, text) { this.insertBetween(start, this.getSelectionRange()[0], text); }
  insertBetween(start, end, text) {
    if (this.replace({ start, end, text }) && !this.batch) this.focus();
  }
  format(key) {
    if (!this.current() || this.locked || this.composing) return false;
    format(this, key);
    return true;
  }

  replace({ start, end, text, selection }) {
    if (!this.current() || this.locked || start < 0 || end < start || end > this.view.state.doc.length) return false;
    const insert = this.view.state.toText(text);
    const [anchor, head] = selection ?? [start + insert.length, start + insert.length];
    const changes = replacement(this.view.state.doc, start, end, insert);
    const spec = { changes, selection: { anchor, head }, scrollIntoView: !selection };
    if (this.batch) {
      this.batch.changes.push(spec.changes);
      this.batch.selection = selection ? spec.selection : undefined;
      this.batch.scrollIntoView ||= spec.scrollIntoView;
    } else this.apply(spec);
    return true;
  }

  apply(spec) {
    if (!this.current() || this.locked) return false;
    this.view.dispatch({ ...spec, annotations: isolateHistory.of('full'), userEvent: 'input.ext' });
    return true;
  }

  transaction(fn) {
    if (this.batch) return fn();
    if (!this.current() || this.locked) return false;
    const before = metadata(this.composer);
    const spec = this.batch = { changes: [] };
    try {
      const result = fn();
      const after = metadata(this.composer);
      if (Object.keys(before).some(k => before[k] !== after[k])) spec.effects = patch.of({ before, after });
      // All replacement ranges refer to the original document. A single transaction
      // maps all other positions, even between two distant citation occurrences.
      if (spec.changes.length || spec.effects) this.apply(spec);
      return result;
    } finally { this.batch = null; }
  }

  restore({ before, after }) {
    if (before.book !== after.book && after.book) window.ExtBibliography.set(this.composer, after.book);
    if (before.bylines !== after.bylines) this.fields.extWikiBylines = after.bylines;
    if (before.title !== after.title && this.fields.title?.() === before.title) this.fields.title(after.title);
    const music = this.fields.extMusic;
    if (music && (before.musicTitle !== after.musicTitle || before.musicFolder !== after.musicFolder)) {
      if (music.title === before.musicTitle && music.folderId === before.musicFolder) {
        music.title = after.musicTitle;
        music.folderId = after.musicFolder;
      } else {
        app.alerts.show({ type: 'warning' }, '歌单信息已另行修改，保留当前标题和来源目录。');
      }
    }
    m.redraw();
  }

  trackRange(start, end) {
    const target = { start, end, valid: true, release: () => this.anchors.delete(target) };
    this.anchors.add(target);
    return target;
  }

  changed(update) {
    if (this.disposed || !this.view) return;
    let meta = false;
    for (const tr of update.transactions) {
      for (const effect of tr.effects) if (effect.is(patch)) {
        meta = true;
        if (tr.isUserEvent('undo') || tr.isUserEvent('redo')) this.restore(effect.value);
      }
    }
    if (update.docChanged) {
      this.docRev++;
      for (const target of this.anchors) {
        const { start, end } = target;
        update.changes.iterChangedRanges((a, b) => {
          if (a < end && b > start) target.valid = false;
        });
        target.start = update.changes.mapPos(start, 1);
        target.end = start === end ? target.start : update.changes.mapPos(end, -1);
      }
      window.ExtImagePaste?.map(this.composer, update.changes);
    }
    if (update.docChanged || meta) {
      this.editRev++;
      window.ExtPostTemplates?.touch(this.composer);
      window.ExtDrafts?.markEdited(this.composer);
      this.schedule(this);
    }
    if (update.docChanged || update.selectionSet) {
      this.el.extRoom?.draw();
      this.el.extCompletion?.onChange(update);
      this.queueSuggestions();
    }
  }

  permissions() { return [EditorState.readOnly.of(this.locked), EditorView.editable.of(!this.locked)]; }
  disabled(value) {
    this.locked = value;
    this.view.dispatch({ effects: this.access.reconfigure(this.permissions()) });
    if (value) this.el.extCompletion?.close();
  }
  configure(part, extension) {
    if (this.composing) {
      (this.deferred ??= new Map()).set(part, extension);
      return;
    }
    this.view.dispatch({ effects: part.reconfigure(extension) });
  }
  layout(full, numbers) {
    this.configure(this.tools, full ? [foldGutter(), highlightActiveLine(), numbers ? lineNumbers() : []] : []);
    this.view.requestMeasure();
  }
  inline(enabled) {
    this.showInline = enabled;
    this.configure(this.visual, enabled ? inlineReferences(this) : []);
  }
  signature() {
    const context = window.ExtDocumentTypes?.contextFor(this.composer);
    return JSON.stringify([this.fields.title?.(), this.fields.tags?.map(t => t.id()), this.fields.extReviewSummary,
      context?.selection, context?.status]);
  }
  preamble() {
    return window.ExtDocumentTypes?.forComposer(this.composer)?.typeKey === 'wiki' ? window.ExtWikiBodyStart : undefined;
  }
  updateContext(attrs) {
    if (!this.current()) return;
    if (this.label !== attrs.placeholder) {
      this.label = attrs.placeholder;
      this.configure(this.hint, placeholder(this.label || ''));
    }
    const context = this.signature();
    if (context !== this.context) {
      this.context = context;
      this.editRev++;
      this.parser.setPreamble(this.preamble());
      if (this.showInline) this.inline(true);
      this.el.extCompletion?.close();
      this.el.extRoom?.draw();
      this.schedule(this);
    }
    if (this.tags && this.tags !== this.fields.tags && document.activeElement === document.body) this.focus();
    this.tags = this.fields.tags;
  }

  reset() {
    this.epoch++;
    for (const target of this.anchors) target.valid = false;
    this.anchors.clear();
    this.el.extCompletion?.reset();
    this.el.extRoom?.reset();
    // Remove only the history field. Keep the view, live syntax index and editor settings.
    this.view.dispatch({ effects: this.history.reconfigure([]) });
    this.view.dispatch({ effects: this.history.reconfigure(history()) });
  }

  queueSuggestions() {
    if (this.pending) return;
    this.pending = true;
    queueMicrotask(() => {
      this.pending = false;
      if (!this.current() || this.composing) return;
      const { main } = this.view.state.selection;
      const active = this.el.extCompletion?.match;
      const token = this.getLastNChars(32);
      if (!this.view.hasFocus || !main.empty || active || !/[@:#][^\s]*$/.test(token)
        || !this.parser.canStartReference(main.head)) {
        this.closeNative();
        return;
      }
      for (const listener of this.params.inputListeners) listener();
    });
  }

  closeNative() {
    for (const menu of [this.component.mentionsDropdown, this.component.emojiDropdown]) {
      if (menu?.active) menu.hide();
    }
  }

  listen() {
    const { dom } = this.view;
    const { signal } = this.events;
    const listen = (name, fn) => dom.addEventListener(name, fn, { capture: true, signal });
    listen('focus', event => { if (event.target === dom) this.focus(); });
    listen('click', () => this.queueSuggestions());
    listen('compositionstart', () => { this.inComposition = true; this.closeNative(); });
    listen('compositionend', () => {
      this.inComposition = false;
      requestAnimationFrame(() => {
        if (!this.current() || this.composing) return;
        for (const [part, exts] of this.deferred ?? []) this.configure(part, exts);
        this.deferred?.clear();
        this.schedule(this);
        this.el.extCompletion?.update();
      });
    });
    listen('beforeinput', event => {
      if (event.inputType === 'historyUndo' && window.ExtImagePaste?.undo(this.composer, event)) event.stopImmediatePropagation();
    });
    listen('keydown', event => {
      if (event.target !== this.el || event.defaultPrevented) return;
      if (event.isComposing || this.composing || event.keyCode === 229) {
        if (['Enter', 'Tab', 'Escape', 'ArrowUp', 'ArrowDown'].includes(event.key)) event.stopPropagation();
        return;
      }
      if ((event.metaKey || event.ctrlKey) && !event.shiftKey && event.key.toLowerCase() === 'z'
        && window.ExtImagePaste?.undo(this.composer, event)) {
        event.stopImmediatePropagation();
        return;
      }
      if (this.el.extCompletion?.match || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
      const menu = [this.component.mentionsDropdown, this.component.emojiDropdown].find(d => d?.active && d.items?.length);
      if (!menu) return;
      switch (event.key) {
        case 'ArrowDown': menu.navigate(1); break;
        case 'ArrowUp': menu.navigate(-1); break;
        case 'Tab': case 'Enter': menu.complete(); break;
        case 'Escape': menu.hide(); break;
        default: return;
      }
      event.preventDefault();
      event.stopImmediatePropagation();
    });
  }

  destroy() {
    if (this.disposed) return;
    if (this.current()) this.flush();
    this.disposed = true;
    clearTimeout(this.timer);
    this.events.abort();
    this.anchors.clear();
    if (Object.getOwnPropertyDescriptor(this.fields, 'content')?.get === this.project) {
      Object.defineProperty(this.fields, 'content', { value: this.stream, writable: true, enumerable: true, configurable: true });
    }
    this.view.destroy();
  }
}
