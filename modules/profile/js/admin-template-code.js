(() => {
  'use strict';

  let resources;

  function chunk(name) {
    const path = 'local-ext/common/' + name;
    const manifest = JSON.parse(document.getElementById('flarum-rev-manifest')?.textContent || '{}');
    return app.forum.attribute('jsChunksBaseUrl') + '/' + path + '?v=' + (manifest['js/' + path] ?? '1');
  }

  function loadCodeEditor() {
    resources ??= Promise.all([
      window.grapesjs || new Promise((resolve, reject) => {
        const script = document.createElement('script');
        script.src = chunk('grapes.min.js');
        script.onload = () => window.grapesjs ? resolve(window.grapesjs) : reject(new Error('Code editor unavailable'));
        script.onerror = () => { script.remove(); reject(new Error('Code editor unavailable')); };
        document.head.append(script);
      }),
      import(chunk('grapes-css.js')),
    ]).then(([grapesjs, { default: css }]) => {
      if (!document.getElementById('ext-template-code-styles')) {
        document.head.append(Object.assign(document.createElement('style'), { id: 'ext-template-code-styles', textContent: css }));
      }
      return grapesjs;
    }).catch(error => { resources = undefined; throw error; });
    return resources;
  }

  function setLocation(state) {
    const jump = state.attrs.jump;
    if (!jump || jump === state.jump) return;
    state.jump = jump;
    const { editor, textarea } = state;
    const line = Math.max(0, (jump.line || 1) - 1);
    const ch = Math.max(0, (jump.column || 1) - 1);
    if (editor) {
      editor.refresh();
      editor.setCursor({ line, ch });
      editor.focus();
      return;
    }
    const lines = textarea.value.split('\n');
    const row = Math.min(line, lines.length - 1);
    const offset = lines.slice(0, row).reduce((length, text) => length + text.length + 1, 0);
    const position = offset + Math.min(ch, lines[row].length);
    textarea.setSelectionRange(position, position);
    textarea.focus();
    textarea.scrollTop = row * parseFloat(getComputedStyle(textarea).lineHeight);
  }

  function updateEditor(state, attrs) {
    const previous = state.attrs;
    state.attrs = attrs;
    if (state.editor) {
      if (attrs.readonly !== previous?.readonly) state.editor.setOption('readOnly', !!attrs.readonly);
      if (attrs.label !== previous?.label) state.editor.setOption('screenReaderLabel', attrs.label);
      if (attrs.value !== previous?.value && state.value !== attrs.value) {
        state.syncing = true;
        state.editor.setValue(attrs.value);
        state.syncing = false;
        state.value = state.editor.getValue();
      }
    } else {
      state.textarea.readOnly = !!attrs.readonly;
      state.textarea.setAttribute('aria-label', attrs.label);
      if (attrs.value !== previous?.value && state.textarea.value !== attrs.value) state.textarea.value = attrs.value;
    }
    setLocation(state);
  }

  function enhance(state, grapesjs, dom) {
    const { textarea, attrs } = state;
    const focused = textarea === document.activeElement;
    const start = textarea.selectionStart;
    const end = textarea.selectionEnd;
    state.grapes = grapesjs.init({ headless: true, storageManager: false, telemetry: false, noticeOnUnload: false });
    const viewer = state.grapes.CodeManager.getViewer('CodeMirror').clone();
    const mode = attrs.language === 'json' ? { name: 'javascript', json: true } : attrs.language ?? 'javascript';
    const run = () => {
      if (state.attrs.readonly || !state.attrs.onrun) return;
      state.attrs.onrun();
      m.redraw();
    };
    viewer.set({
      mode, theme: 'default', readOnly: !!attrs.readonly, screenReaderLabel: attrs.label,
      lineNumbers: true, lineWrapping: true, tabSize: 2, indentUnit: 2,
      extraKeys: { 'Ctrl-Enter': run, 'Cmd-Enter': run },
    });
    viewer.init(textarea);
    const editor = state.editor = viewer.getEditor();
    state.value = editor.getValue();
    editor.on('change', cm => {
      const value = cm.getValue();
      if (state.syncing || value === state.value) return;
      state.value = value;
      state.attrs.oninput(value);
      m.redraw();
    });
    let escape = false;
    editor.on('keydown', (_, event) => {
      if (escape && event.key === 'Tab') event.codemirrorIgnore = true;
      escape = event.key === 'Escape';
    });
    state.resize = new ResizeObserver(() => { if (dom.clientWidth) editor.refresh(); });
    state.resize.observe(dom);
    if (focused) {
      editor.setSelection(editor.posFromIndex(start), editor.posFromIndex(end));
      editor.focus();
    }
  }

  window.ExtTemplateCodeEditor = {
    oncreate({ dom, state, attrs }) {
      const textarea = state.textarea = document.createElement('textarea');
      textarea.className = 'FormControl ExtShowcaseStudio-code';
      textarea.rows = attrs.rows ?? 17;
      textarea.spellcheck = false;
      textarea.autocapitalize = 'off';
      textarea.oninput = () => { state.attrs.oninput(textarea.value); m.redraw(); };
      textarea.onkeydown = event => {
        if (event.key === 'Enter' && (event.ctrlKey || event.metaKey) && state.attrs.onrun && !state.attrs.readonly) {
          event.preventDefault();
          state.attrs.onrun();
          m.redraw();
        }
      };
      dom.append(textarea);
      updateEditor(state, attrs);
      loadCodeEditor().then(grapesjs => { if (!state.removed) enhance(state, grapesjs, dom); }).catch(() => {
        state.editor?.toTextArea();
        state.editor = null;
        state.grapes?.destroy();
        state.grapes = null;
        textarea.hidden = false;
      });
    },
    onupdate({ state, attrs }) { updateEditor(state, attrs); },
    onremove({ state }) {
      state.removed = true;
      state.resize?.disconnect();
      state.editor?.toTextArea();
      state.grapes?.destroy();
    },
    view({ attrs }) {
      return m('.ExtTemplateCode', { style: { '--ext-template-code-height': ((attrs.rows ?? 17) * 1.45 + 1) + 'em' } });
    },
  };
})();
