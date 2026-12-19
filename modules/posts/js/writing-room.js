(() => {
  'use strict';
  const tool = (label, glyph, onclick, pressed, more = {}) => m('button.Button.Button--link[type=button]', {
    'aria-label': label, title: label, 'aria-pressed': pressed == null ? undefined : String(pressed),
    onclick, ...more,
  }, [m('i.fas.fa-fw[aria-hidden=true]', { className: 'fa-' + glyph }), m('span', label)]);
  const pref = () => 'ext.writing.' + app.session.user?.id() + '.' + app.forum.attribute('apiUrl');
  function options() {
    try { return JSON.parse(localStorage.getItem(pref()) || '{}') ?? {}; } catch { return {}; }
  }
  function part(root, name) {
    const el = document.createElement('div');
    el.className = 'ExtWriting-' + name;
    root.append(el);
    return el;
  }

  class Room {
    constructor(composer, field) {
      this.composer = composer;
      this.editor = composer.editor;
      this.field = field;
      this.host = field.closest('.TextEditor-editorContainer');
      this.frame = field.closest('.Composer');
      this.settings = options();
      this.events = new AbortController();
      const { signal } = this.events;
      this.bar = part(this.host, 'bar');
      this.outline = part(this.host, 'outline');
      this.preview = part(this.host, 'preview');
      this.panel = part(this.host, 'panel');
      this.panel.hidden = true;
      this.panel.tabIndex = -1;
      this.panel.setAttribute('role', 'region');
      // Trial input must not mark the draft dirty or submit the composer.
      this.panel.addEventListener('input', e => e.stopPropagation(), { signal });
      this.panel.addEventListener('submit', e => e.stopPropagation(), { signal });
      this.bar.setAttribute('role', 'toolbar');
      this.bar.setAttribute('aria-label', '写作工具');
      this.narrow = window.matchMedia('(max-width: 767px)');
      this.narrow.addEventListener('change', () => this.refresh(), { signal });
      const fit = () => this.fitPanel();
      window.visualViewport?.addEventListener('resize', fit, { signal });
      window.visualViewport?.addEventListener('scroll', fit, { signal });
      this.observer = new MutationObserver(() => this.refresh());
      this.observer.observe(this.frame, { attributes: true, attributeFilter: ['class'] });
      this.draw = () => {
        if (this.raf) return;
        this.raf = requestAnimationFrame(() => {
          this.raf = 0;
          if (this.active) this.render();
          else this.compactTools();
        });
      };
      document.addEventListener('ext:render-content', ({ detail }) => {
        if (!this.previewing || !this.preview.contains(detail.root)) return;
        this.targets = [...detail.root.querySelectorAll('h1,h2,h3,h4,h5,h6')].filter(heading =>
          !heading.closest('blockquote, .ExtPosts-toc, .ExtWiki-component, .ExtMusic-tracklist'));
        this.follow(this.followOnMount);
        this.followOnMount = false;
      }, { signal });
      this.preview.addEventListener('click', e => {
        if (e.target.closest('a,button,summary,input') || window.getSelection()?.toString()) return;
        const heading = e.target.closest('h1,h2,h3,h4,h5,h6');
        if (!heading) return;
        const index = this.targets?.indexOf(heading);
        const row = this.headings?.[index];
        if (this.matchesHeading(row, heading)) this.jump(row.line.start);
      }, { signal });
      this.host.addEventListener('keydown', e => {
        const inside = this.panel.contains(e.target);
        if (inside) e.stopPropagation();
        if (e.isComposing || e.keyCode === 229 || e.defaultPrevented || this.editor.composing) return;
        if (inside) {
          if (e.key === 'Escape') {
            e.preventDefault();
            this.closePanel();
          } else if ((e.ctrlKey || e.metaKey) && ['s', 'Enter'].includes(e.key)) e.preventDefault();
          return;
        }
        if (e.target.closest('.cm-panel,.ExtEditorCompletion') || this.field.extCompletion?.match) return;
        if (e.altKey && !e.ctrlKey && !e.metaKey && !e.shiftKey && e.key === 'Enter' && e.target === field) {
          const action = this.action();
          if (!action) return;
          e.preventDefault();
          e.stopPropagation();
          if (!e.repeat) action.open();
          return;
        }
        if (!this.active) return;
        if ((e.ctrlKey || e.metaKey) && e.shiftKey && e.key.toLowerCase() === 'p') {
          e.preventDefault();
          this.togglePreview();
        } else if (e.key === 'Escape') {
          if (this.inspecting) this.closePanel();
          else if (this.previewing && this.small) this.togglePreview();
          else if (this.nav) this.toggleNav();
          else return;
          e.preventDefault();
          e.stopPropagation();
        }
      }, { capture: false, signal });
      this.refresh();
    }
    compactTools() {
      const button = this.quick;
      if (!button || this.events.signal.aborted) return;
      const label = this.active ? null : this.action()?.label;
      if (button.hidden === !label && (!label || button.getAttribute('aria-label') === label)) return;
      button.hidden = !label;
      if (label) {
        button.title = label + ' · Alt + Enter';
        button.setAttribute('aria-label', label);
      }
    }
    save() {
      try { localStorage.setItem(pref(), JSON.stringify(this.settings)); } catch {}
    }
    expanded() {
      return !this.frame.classList.contains('minimized') && (this.narrow.matches || this.frame.classList.contains('fullScreen'));
    }
    refresh() {
      const state = this.expanded();
      if (state === this.active && this.small === this.narrow.matches) return;
      this.small = this.narrow.matches;
      this.active = state;
      this.host.classList.toggle('ExtWriting-active', state);
      this.nav = state && !this.small && !!this.settings.nav;
      this.previewing = state && !this.small && !!this.settings.preview;
      this.editor.layout(state && !this.small, !!this.settings.numbers);
      this.compactTools();
      this.render();
      this.fitPanel();
    }
    reset() {
      this.closePanel(false);
      this.returnAt = this.renderedHeadings = null;
      this.draw();
    }
    action() {
      if (this.form) return { label: this.form.attrs.keyName ? '本篇引用' : this.form.title(), open: () => this.revealPanel() };
      return window.ExtObjectProperties?.at(this.composer);
    }
    inspect(form) {
      if (this.form) {
        form.release?.();
        this.revealPanel();
        return;
      }
      this.form = form;
      form.hide = () => { if (this.form === form) this.closePanel(); };
      const title = form.title();
      this.panel.setAttribute('aria-label', title);
      m.mount(this.panel, { view: () => [
        m('.ExtWriting-panelHead', [
          m('strong', title),
          tool('关闭属性面板', 'times', form.hide),
        ]),
        form.content(),
      ] });
      this.panel.scrollTop = 0;
      this.revealPanel();
    }
    revealPanel() {
      if (!this.active) this.composer.fullScreen();
      this.inspecting = true;
      if (this.small) this.nav = this.previewing = false;
      this.render();
      this.fitPanel();
      const target = !this.small && this.panel.querySelector('input:not([disabled]),select:not([disabled])');
      (target || this.panel).focus({ preventScroll: true });
    }
    fitPanel() {
      if (this.panel.hidden || !this.small) return;
      const viewport = window.visualViewport;
      const height = viewport?.height ?? window.innerHeight;
      const inset = Math.max(0, window.innerHeight - height - (viewport?.offsetTop ?? 0));
      this.panel.style.setProperty('--visible-height', height + 'px');
      this.panel.style.setProperty('--keyboard', inset + 'px');
    }
    closePanel(focus = true) {
      if (!this.form) return;
      this.form.release?.();
      this.form = null;
      this.inspecting = false;
      m.mount(this.panel, null);
      if (this.events.signal.aborted) return;
      this.draw();
      if (focus) this.editor.focus();
    }
    toggleNumbers() {
      this.settings.numbers = !this.settings.numbers;
      this.save();
      this.composer.editor.layout(true, this.settings.numbers);
      this.draw();
    }
    toggleNav() {
      this.nav = !this.nav;
      if (!this.small) { this.settings.nav = this.nav; this.save(); }
      if (this.nav && this.small) this.previewing = this.inspecting = false;
      this.render();
    }
    togglePreview() {
      if (this.inspecting) {
        this.inspecting = false;
        this.previewing = true;
        this.render();
        return;
      }
      this.previewing = !this.previewing;
      if (!this.small) { this.settings.preview = this.previewing; this.save(); }
      if (this.small) this.nav = false;
      this.render();
      if (!this.previewing) this.composer.editor.focus();
    }
    matchesHeading(row, heading) {
      if (!row || !heading || row.depth !== Number(heading.tagName[1])) return false;
      return row.anchor ? heading.dataset.extAnchor === row.anchor : row.label.includes(heading.textContent.trim());
    }
    follow(scroll) {
      if (!this.previewing || !this.targets) return;
      if (this.inspecting) {
        this.followAfterPanel ||= scroll;
        return;
      }
      const heading = this.targets[this.section];
      const match = this.matchesHeading(this.headings?.[this.section], heading);
      if (this.highlight && this.highlight !== heading) this.highlight.classList.remove('ExtWriting-current');
      this.highlight = match ? heading : null;
      heading?.classList.toggle('ExtWriting-current', match);
      if (!scroll) return;
      if (match) {
        this.preview.scrollTop += heading.getBoundingClientRect().top - this.preview.getBoundingClientRect().top - 24;
      } else if (this.section < 0) this.preview.scrollTop = 0;
    }
    jump(position) {
      if (this.small) {
        this.nav = this.previewing = false;
        this.render();
      }
      const { editor } = this.composer;
      this.returnAt?.release();
      const at = editor.getSelectionRange()[0];
      this.returnAt = editor.trackRange(at, at);
      position = Math.min(position, editor.view.state.doc.length);
      editor.moveCursorTo(position);
      editor.reveal(position);
      this.jumpPending = true;
      this.draw();
    }
    render() {
      if (this.events.signal.aborted) return;
      const { composer, active, small, previewing, nav } = this;
      const inspecting = active && !!this.inspecting;
      const reading = previewing && !inspecting;
      this.host.classList.toggle('ExtWriting-split', !!reading);
      this.host.classList.toggle('ExtWriting-inspecting', inspecting);
      if (this.panel.hidden !== !inspecting) this.panel.hidden = !inspecting;
      this.host.classList.toggle('ExtWriting-navigation', !!nav);
      if (previewing !== this.mounted) {
        this.mounted = previewing;
        if (previewing) {
          this.followOnMount = true;
          this.mountPreview();
        } else {
          m.mount(this.preview, null);
          this.targets = this.highlight = null;
          this.followAfterPanel = false;
          this.preview.scrollTop = 0;
          composer.editor?.schedule?.(composer.editor);
        }
      }
      const parser = composer.editor?.parser;
      if (!active || !parser) {
        this.renderedHeadings = this.outlineRows = this.activeRow = null;
        m.render(this.bar, []);
        m.render(this.outline, []);
        return;
      }
      const index = window.ExtDocumentBlocks.structure(composer, parser);
      this.headings = index.headings;
      this.issues = index.issues;
      const cursor = composer.editor.getSelectionRange()[0];
      let lo = 0, hi = this.headings.length;
      while (lo < hi) {
        const mid = (lo + hi) >>> 1;
        if (this.headings[mid].line.start <= cursor) lo = mid + 1;
        else hi = mid;
      }
      const moved = this.section !== lo - 1 || this.jumpPending;
      this.section = lo - 1;
      this.jumpPending = false;
      const current = this.headings[this.section];
      if (moved || (reading && this.followAfterPanel)) {
        this.followAfterPanel = false;
        this.follow(true);
      }
      const object = this.action();
      const wiki = window.ExtDocumentTypes?.forComposer(composer)?.typeKey === 'wiki';
      const button = (text, icon, fn, pressed) => tool(text, icon, fn, pressed, { key: icon });
      m.render(this.bar, [
        button('大纲', 'list-ul', () => this.toggleNav(), nav),
        this.returnAt?.valid && button('返回编辑点', 'arrow-left', () => this.jump(this.returnAt.start)),
        !small && button('行号', 'list-ol', () => this.toggleNumbers(), !!this.settings.numbers),
        !small && button('查找替换', 'search', () => composer.editor.find()),
        wiki && window.ExtWikiFields && button('资料', 'address-card', () => window.ExtWikiFields.open(composer)),
        object && tool(object.label, 'sliders-h', () => this.action()?.open(), inspecting, {
          key: 'sliders-h', title: object.label + ' · Alt + Enter', 'aria-keyshortcuts': 'Alt+Enter',
        }),
        m('small.ExtWriting-line', { key: 'position' }, (!small && current?.label ? current.label + ' · ' : '') + '第 ' + (parser.lineAt(cursor) + 1) + ' 行'),
        reading && !small && this.editor.waitForPause && tool('刷新预览', 'sync-alt', () => {
          window.ExtWriting.refresh(composer);
          this.editor.focus();
        }, null, { key: 'refresh', className: 'ExtWriting-refresh', disabled: this.editor.previewRev === this.editor.editRev }),
        button(reading && small ? '写作' : '预览', 'eye', () => this.togglePreview(), reading),
      ].filter(Boolean));
      if (!nav) return;
      if (this.renderedHeadings !== this.headings) this.renderOutline();
      // Cursor motion only changes the old and new rows, even in a long outline.
      const next = current ? this.outlineRows[this.section] : null;
      if (this.activeRow !== next) {
        this.activeRow?.removeAttribute('aria-current');
        next?.setAttribute('aria-current', 'location');
        this.activeRow = next;
      }
    }
    renderOutline() {
      this.renderedHeadings = this.headings;
      const row = h => m('button.Button.Button--link[type=button]', {
        title: h.label, style: { paddingInlineStart: (10 + Math.max(0, (h.depth ?? 1) - 1) * 12) + 'px' },
        onclick: () => this.jump(h.line.start),
      }, h.label);
      m.render(this.outline, [
        m('strong', '本篇大纲'),
        this.headings.length ? this.headings.map(row) : m('p', '使用 # 标题创建章节。'),
        this.issues.length > 0 && [m('strong', '写作建议'), this.issues.map(row)],
      ]);
      this.outlineRows = this.outline.querySelectorAll('button');
    }
    async mountPreview() {
      const registry = flarum.reg;
      try {
        await registry.asyncModuleImport('flarum/forum/components/ComposerPostPreview');
        if (!this.previewing || this.events.signal.aborted) return;
        const component = registry.get('core', 'forum/components/ComposerPostPreview');
        m.mount(this.preview, { view: () => m(component, { composer: this.composer, className: 'Post-body ExtWiki-draftPreview' }) });
      } catch { this.preview.textContent = '预览暂时不可用，请关闭后重试。'; }
    }
    destroy() {
      this.events.abort();
      this.closePanel(false);
      this.observer.disconnect();
      cancelAnimationFrame(this.raf);
      this.returnAt?.release();
      m.mount(this.preview, null);
      m.render(this.bar, []);
      m.render(this.outline, []);
      for (const item of [this.preview, this.bar, this.outline, this.panel]) item.remove();
      delete this.field.extRoom;
    }
  }

  app.initializers.add('local-ext-writing-room', () => {
    const roomFor = composer => composer?.editor?.el?.extRoom;
    window.ExtEditorCompletion.registerInsertAction('edit-current-object', {
      label: '属性与引用', detail: 'Alt + Enter', icon: 'fas fa-sliders-h', order: 100,
      available: (composer, mark) => mark.start === mark.caret && !!roomFor(composer)?.action(),
      open: ({ composer }) => roomFor(composer)?.action()?.open(),
    });
    window.ExtEditorCompletion.registerInsertAction('return-to-source', {
      label: '返回编辑点', icon: 'fas fa-arrow-left', order: 99,
      available: (composer, mark) => mark.start === mark.caret && !!roomFor(composer)?.returnAt?.valid,
      open: ({ composer }) => {
        const room = roomFor(composer);
        if (room?.returnAt?.valid) room.jump(room.returnAt.start);
      },
    });
    const registry = flarum.reg;
    const { extend } = registry.get('core', 'common/extend');
    registry.onLoad('core', 'common/components/TextEditor', module => {
      const prototype = (module.default ?? module).prototype;
      extend(prototype, 'toolbarItems', function (items) {
        if (!this.kernel || this.attrs.composer.extTemplateType || !app.session.user) return;
        const bind = ({ dom }) => {
          this.quick = dom;
          if (this.room) {
            this.room.quick = dom;
            this.room.compactTools();
          }
        };
        items.add('ext-object', m('button.Button.Button--icon.Button--link.ExtWriting-quick[type=button]', {
          hidden: true, oncreate: bind, onupdate: bind,
          'aria-keyshortcuts': 'Alt+Enter', onclick: () => this.room?.action()?.open(),
        }, m('i.fas.fa-sliders-h[aria-hidden=true]')), 16);
      });
      extend(prototype, 'onbuild', function () {
        const composer = this.attrs.composer, field = composer?.editor?.el;
        if (!composer?.editor?.view || composer.extTemplateType || !app.session.user) return;
        field.extRoom = this.room = new Room(composer, field);
        this.room.quick = this.quick;
        this.room.draw();
      });
      extend(prototype, 'onremove', function () { this.room?.destroy(); });
    });
  });
})();
module.exports = {};
