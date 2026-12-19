(() => {
  'use strict';

  const manuscripts = new WeakSet();
  const previews = new WeakMap();
  const supported = composer => composer && (composer.extTemplateType || manuscripts.has(composer.fields));

  const load = () => window.ExtCommunity.loadModule('ext-writing-editor.js', 'forum');

  function refresh(composer) {
    const driver = composer.editor;
    if (!driver?.view || driver.composing) return;
    clearTimeout(driver.timer);
    driver.deadline = null;
    for (const update of previews.get(composer) ?? []) update();
  }

  // The forum formatter runs synchronously. A deadline during continuous input
  // can block the next key for hundreds of milliseconds on a dense manuscript.
  function schedule(driver) {
    if (!previews.get(driver.composer)?.size || driver.composing) return;
    clearTimeout(driver.timer);
    const idleOnly = driver.waitForPause;
    const now = performance.now();
    driver.deadline ??= now + 1000;
    const delay = idleOnly ? 280 : Math.min(250, Math.max(0, driver.deadline - now));
    driver.timer = setTimeout(() => {
      if (driver.current()) refresh(driver.composer);
    }, delay);
  }

  // Building thousands of siblings in an already styled pane can invalidate
  // layout on each insertion. Only detach the empty, extension-owned root.
  // Keep its identity, the site's formatter, and all later in-place updates.
  function preview(source, root) {
    if (source.length < 10000 || root.firstChild || !root.isConnected || !root.parentElement?.closest('.ExtWriting-preview')) {
      return s9e.TextFormatter.preview(source, root);
    }
    const slot = root.ownerDocument.createComment('');
    root.replaceWith(slot);
    try {
      return s9e.TextFormatter.preview(source, root);
    } finally {
      slot.replaceWith(root);
    }
  }

  window.ExtWriting = {
    preview,
    refresh,
    transaction(composer, fn) {
      return composer.editor?.transaction ? composer.editor.transaction(fn) : fn();
    },
    replace(composer, edit) {
      const editor = composer.editor;
      if (!editor) return false;
      if (editor.replace) return editor.replace(edit);
      editor.insertBetween(edit.start, edit.end, edit.text);
      return true;
    },
    reset(composer) {
      window.ExtImagePaste?.cancel(composer);
      composer.editor?.reset?.();
    },
  };

  // Wrap the draft guard so both imports start before it awaits the target.
  app.initializers.add('local-ext-writing-preload', () => {
    if (!app.composer) return;
    const { override } = flarum.reg.get('core', 'common/extend');
    override(app.composer, 'load', function (original, ...args) {
      load().catch(() => {});
      return original(...args);
    });
  }, -100);

  app.initializers.add('local-ext-writing', () => {
    const registry = flarum.reg;
    const { extend, override } = registry.get('core', 'common/extend');
    const onLoad = (name, fn) => registry.onLoad('core', name, module => fn((module.default ?? module).prototype));

    onLoad('forum/components/DiscussionComposer', prototype => {
      override(prototype, 'onkeydown', function (original, event) {
        if (event.isComposing || event.keyCode === 229) return;
        if (event.key !== 'Enter' || this.composer.editor) return original(event);
        event.preventDefault();
        const { composer } = this, fields = composer.fields;
        composer.editorReady().then(() => {
          if (composer.fields === fields && composer.isVisible()) composer.editor?.moveCursorTo(0);
        });
      });
    });
    for (const name of ['DiscussionComposer', 'EditPostComposer', 'ReplyComposer']) {
      onLoad('forum/components/' + name, prototype => {
        extend(prototype, 'oninit', function () {
          manuscripts.add(this.composer.fields);
        });
        override(prototype, 'hasChanges', function (original) {
          return original() || !!window.ExtImagePaste?.pending(this.composer)
            || (!!this.attrs.originalContent && !this.composer.fields.content());
        });
      });
    }
    onLoad('forum/components/Composer', prototype => {
      // Composer.focus() normally chooses the title whenever its position changes.
      override(prototype, 'focus', function (original) {
        if (!this.state.body?.componentClass) return; // A slide-in animation can outlive a quick close.
        const driver = this.state.editor;
        if (driver?.resumeBody && driver.current()) return driver.focus();
        return original();
      });
    });
    onLoad('common/components/TextEditor', prototype => {
      extend(prototype, 'oninit', function () {
        const composer = this.attrs.composer;
        if (!supported(composer)) return;
        const fields = composer.fields;
        this._loaders.push(async () => {
          try {
            this.kernel = await load();
          } catch {
            if (this.element?.isConnected && fields === composer.fields) {
              app.alerts.show({ type: 'error' }, '写作工具加载失败，已保留正文。可继续纯文本输入，保存草稿后重新打开以重试。');
            }
          }
        });
        // Markdown builds handlers for BasicEditorDriver.el. Keep its icons and translations.
        if (this.markdownToolbarItems) extend(this, 'markdownToolbarItems', function (items) {
          if (!this.kernel) return;
          for (const key of this.kernel.formatKeys) {
            if (items.has(key)) items.get(key).attrs.onclick = () => this.driver?.format(key);
          }
        });
      });
      override(prototype, 'buildEditor', function (original, dom) {
        if (!this.kernel) return original(dom);
        const params = this.buildEditorParams();
        params.value = this.attrs.composer.fields.content();
        return this.driver = new this.kernel.Driver(this, dom, params, schedule);
      });
      extend(prototype, 'onbuild', function () {
        if (!this.driver) return;
        const driver = this.driver;
        this.element.closest('.Composer')?.addEventListener('focusin', e => {
          if (driver.el.contains(e.target)) driver.resumeBody = true;
          else if (e.target.matches('input, textarea, select') && !driver.view.dom.contains(e.target)) driver.resumeBody = false;
        }, { signal: driver.events.signal });
        refresh(this.attrs.composer);
      });
      extend(prototype, 'onupdate', function () { this.driver?.updateContext(this.attrs); });
      extend(prototype, 'onremove', function () { this.driver?.destroy(); });
      override(prototype, 'onsubmit', function (original, ...args) {
        if (this.driver?.composing || this.attrs.disabled || this.driver?.locked) return;
        if (window.ExtImagePaste?.guard(this.attrs.composer) === false) return;
        this.driver?.flush();
        return original(...args);
      });
    });

    onLoad('forum/components/ComposerPostPreview', prototype => {
      override(prototype, 'oncreate', function (original, vnode) {
        const composer = this.attrs.composer;
        if (!supported(composer) || composer.editor && !composer.editor.view) return original(vnode);
        Object.getPrototypeOf(prototype).oncreate.call(this, vnode);
        let listeners = previews.get(composer);
        if (!listeners) previews.set(composer, listeners = new Set());
        const root = vnode.dom;
        let previous, version;
        const update = () => {
          const driver = composer.editor;
          if (!driver?.view || !root.isConnected || !composer.isVisible() || driver.composing) return;
          if (driver === previous && version === driver.editRev) return;
          if (!root.getClientRects().length) return;
          const split = root.closest('.ExtWriting-preview');
          if (!split && driver.el.extRoom?.previewing) return;
          const source = driver.flush();
          const revision = driver.editRev;
          const start = performance.now();
          this.attrs.surround(() => {
            preview(source, root);
            registry.get('core', 'forum/utils/labelDiscussionLinks')(root);
          });
          previous = driver;
          version = revision;
          driver.slowPreview = performance.now() - start >= 50;
          if (split) {
            driver.previewRev = version;
            driver.el.extRoom?.draw();
          }
        };
        this.stopWriting = () => listeners.delete(update);
        this.visibility = new IntersectionObserver(entries => {
          if (!entries.at(-1)?.isIntersecting) return listeners.delete(update);
          listeners.add(update);
          update();
        });
        this.visibility.observe(root);
      });
      extend(prototype, 'onremove', function () {
        this.stopWriting?.();
        this.visibility?.disconnect();
      });
    });
  });
})();
module.exports = {};
