(() => {
  'use strict';

  const openingTag = (name, value) => `[${name}=${value}]`;
  const closingTag = name => `[/${name}]`;
  const suggestionList = (label, empty) => ({ label, empty, className: 'ExtPosts-typographySuggestions' });
  let menuCount = 0;

  function registerCompletion(fonts, size, acceptsSize) {
    const tags = suggestionList('文字排版', '没有匹配的排版标签');
    const family = suggestionList('字体', '没有匹配的字体');
    const scale = suggestionList('字号', `请输入 ${size.min}–${size.max} px 的整数`);
    const choices = [['font', family], ['fontsize', scale]];

    window.ExtEditorCompletion.registerMatcher('option-tag', ({ name, value, closed, start, end }, composer, text, parser) => {
      if (window.ExtMusicTracklist?.isTrackRow({ start }, composer, parser)) return null;
      if (value === null && /^(?:to|in)/.test(name)) {
        const line = parser.lineAt(start);
        if (text.slice(parser.lines[line].start, start).trim() || text.slice(end, parser.lineEnd(line)).trim()) return null;
        const options = [['toc', '编号目录'], ['toc*', '无编号目录'], ['indent', '首行缩进']]
          .filter(([key]) => key.startsWith(name)).map(([key, label]) => {
            const detail = '[' + key + ']';
            return { key, label, detail, text: detail + (key === 'indent' ? ' ' : '') };
          });
        return options.length ? { source: tags, query: name, options } : null;
      }
      if (value === null) {
        if (closed) return null;
        const available = choices.filter(([tag]) => tag.startsWith(name));
        if (!available.length) return null;
        return { source: tags, query: name, options: available.map(([tag, source]) => {
          const text = `[${tag}=`;
          return { key: tag, label: source.label, detail: text, text, continue: true };
        }) };
      }
      if (name !== 'font' && name !== 'fontsize') return null;

      const query = value.toLowerCase();
      let matches;
      if (name === 'font') {
        matches = fonts.filter(([key, label]) => key.startsWith(query) || label.toLowerCase().startsWith(query));
      } else {
        const number = /^[0-9]+$/.test(query) ? Number(query) : null;
        const values = acceptsSize(number) ? [number] : size.presets.filter(n => String(n).startsWith(query));
        matches = values.map(n => [String(n), `${n} px`]);
      }

      return { source: name === 'font' ? family : scale, query, openOnSelection: closed, options: matches.map(([key, label]) => {
        const open = openingTag(name, key);
        return { key, label, detail: key, text: closed ? key : open + closingTag(name),
          caretOffset: closed ? key.length + 1 : open.length };
      }) };
    });
  }

  function addEditorTools() {
    const reg = flarum.reg;
    const { extend } = reg.get('core', 'common/extend');
    const TextEditorButton = reg.get('core', 'common/components/TextEditorButton');
    const typography = app.forum.attribute('extTypography');
    const fonts = Object.entries(typography?.fonts ?? {});
    const sizeOptions = typography?.size;
    const acceptsSize = value => Number.isInteger(value) && value >= sizeOptions.min && value <= sizeOptions.max;
    if (typography) registerCompletion(fonts, sizeOptions, acceptsSize);

    const stacks = window.ExtPostFontStacks = typography?.stacks ?? {};
    if (typography) {
      for (const [id, url] of Object.entries(typography.web ?? {})) {
        document.fonts.add(new FontFace('ExtWeb-' + id, 'url(' + JSON.stringify(url) + ')', { display: 'swap' }));
      }
      const sheet = document.createElement('style');
      sheet.id = 'ext-local-fonts';
      sheet.textContent = Object.entries(stacks).map(([key, value]) =>
        '.ExtPosts-font[data-font="' + key + '"]{font-family:' + value + '}').join('\n');
      document.head.append(sheet);
    }

    const key = 'ext.typography.last';
    const position = (menu, trigger) => {
      const { offsetLeft: x = 0, offsetTop: y = 0, width = innerWidth, height = innerHeight } = window.visualViewport ?? {};
      const box = trigger.getBoundingClientRect();
      menu.style.maxHeight = Math.max(80, height - 16) + 'px';
      const rect = menu.getBoundingClientRect();
      const above = box.top - rect.height - 8;
      const top = width < 520 ? y + height - rect.height - 8 : above >= y + 8 ? above : box.bottom + 8;
      menu.style.top = Math.max(y + 8, Math.min(top, y + height - rect.height - 8)) + 'px';
      menu.style.left = Math.max(x + 8, Math.min(width < 520 ? x + (width - rect.width) / 2 : box.left,
        x + width - rect.width - 8)) + 'px';
    };
    const action = (label, onclick, attrs = {}) => m('button.Button[type=button]', { onclick, ...attrs }, label);

    function open(state, composer, event) {
      if (state.open) return;
      const editor = composer.editor;
      try {
        if (!editor) { event.preventDefault(); return; }
        const content = composer.fields.content();
        const parser = new window.ExtCompletionParser();
        parser.update(content);
        const wiki = window.ExtDocumentTypes?.forComposer(composer)?.typeKey === 'wiki';
        const region = window.ExtTypeSelection(parser, editor.getSelectionRange(), typography,
          wiki ? window.ExtWikiBodyStart(content) : 0, (start, line, p) => {
            const prefix = /^ {0,3}\d{1,9}\.[ \t]+/.exec(line);
            return prefix && window.ExtMusicTracklist?.isTrackRow({ start: start + prefix[0].length }, composer, p);
          });
        let recent;
        try { recent = localStorage.getItem(key); } catch {}
        Object.assign(state, { region, trigger: event.currentTarget, editor, content, values: {},
          query: '', hover: null, expanded: false, recent, badSize: false, error: '',
          defaultSize: Math.round(parseFloat(getComputedStyle(document.querySelector('.Composer .TextEditor-editor') || document.documentElement).fontSize)) });
      } catch (error) {
        event.preventDefault();
        app.alerts.show({ type: 'warning' }, error.message);
      }
    }

    function apply(state, composer, menu) {
      if (state.editor !== composer.editor || state.content !== composer.fields.content()) {
        state.error = '正文已变更，请重新选择要排版的文字。';
        return;
      }
      if (state.values.size) state.values.size = String(Number(state.values.size));
      const edit = state.region.change(state.values);
      menu.hidePopover();
      if (edit) {
        window.ExtWriting.replace(composer, edit);
        if (state.values.font) {
          try { localStorage.setItem(key, state.values.font); } catch {}
        }
      }
      composer.editor.focus?.();
    }

    function fontList(state, font, select) {
      const search = state.query.trim().toLowerCase();
      const matches = fonts.filter(([id, label]) => !search || label.toLowerCase().includes(search) || id.includes(search));
      const recent = matches.findIndex(([id]) => id === state.recent);
      if (recent > 0) matches.unshift(...matches.splice(recent, 1));
      if (!search) matches.unshift(['', '默认字体']);

      return m('.ExtType-list', {
        oncreate({ dom }) {
          const target = dom.querySelector('input') ?? dom.querySelector('[aria-pressed=true]') ?? dom.querySelector('button');
          target?.focus();
        },
        onkeydown(event) {
          if (event.isComposing) return;
          if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            select();
          } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const rows = [...event.currentTarget.querySelectorAll('input,button')];
            const step = event.key === 'ArrowDown' ? 1 : -1;
            rows[Math.max(0, Math.min(rows.length - 1, rows.indexOf(event.target) + step))]?.focus();
          } else if (event.key === 'Enter' && event.target.type === 'search') {
            event.preventDefault();
            if (matches.length && search) select(matches[0][0]);
          }
        },
      }, [
        fonts.length > 5 && m('input.FormControl[type=search][aria-label=查找字体][placeholder=查找字体]', {
          value: state.query, oninput: e => { state.query = e.target.value; state.hover = null; },
        }),
        m('div', { onmouseleave: () => state.hover = null }, [
          matches.map(([id, label]) => m('button[type=button]', {
            key: id, 'aria-pressed': String(font === id), title: label,
            onfocus: () => state.hover = id, onmouseenter: () => state.hover = id,
            onclick: () => select(id),
          }, [m('span', { style: { fontFamily: typography.web?.[id] && font !== id ? '' : stacks[id] || '' } }, label),
            font === id && m('i.fas.fa-check[aria-hidden=true]')])),
          !matches.length && m('small', '没有匹配的字体'),
        ]),
      ]);
    }

    function panel(state, composer) {
      const { region, values } = state;
      const { font, size } = { ...region, ...values };
      const { min, max, presets } = sizeOptions;
      const menu = () => state.trigger.ownerDocument.getElementById(state.id);
      const change = next => {
        Object.assign(values, next);
        if (Object.hasOwn(next, 'size')) state.badSize = false;
        state.error = '';
        state.expanded = false;
        state.hover = null;
      };
      const select = value => {
        change(value === undefined ? {} : { font: value });
        menu()?.querySelector('.ExtType-family')?.focus({ preventScroll: true });
      };
      const toggle = () => {
        if (state.expanded) return select();
        state.expanded = true;
        state.query = '';
      };
      const step = amount => change({ size: String(Math.min(max, Math.max(min, (Number(size) || state.defaultSize) + amount))) });
      const invalid = state.badSize || !!size && !acceptsSize(Number(size));
      const fontName = font === null ? '混合字体' : typography.labels[font] || '默认字体';
      const icon = name => m('i.fas[aria-hidden=true]', { className: 'fa-' + name });
      const commit = () => { if (!invalid) apply(state, composer, menu()); };
      return [
        region.sample && m('.ExtType-preview', [
          m('.ExtType-sample', { style: {
            fontFamily: stacks[state.hover ?? font] || '', fontSize: (!invalid && size || state.defaultSize) + 'px',
          } }, region.sample),
          (region.font !== '' || region.size !== '') && action(icon('eraser'), () => change({ font: '', size: '' }), {
            className: 'Button--link Button--icon', title: '恢复默认', 'aria-label': '恢复默认',
          }),
        ]),
        state.expanded && fontList(state, font, select),
        m('.ExtType-fields', [
          action([m('span', { style: { fontFamily: stacks[font] || '' } }, fontName),
            icon(state.expanded ? 'chevron-up' : 'chevron-down')], toggle, {
            className: 'ExtType-family', 'aria-expanded': String(state.expanded), 'aria-label': '字体 ' + fontName, title: fontName,
          }),
          m('.ExtType-step', [
            action(icon('minus'), () => step(-1), { 'aria-label': '缩小字号', disabled: Number(size) === min }),
            m('input.FormControl[type=number][aria-label=字号]', {
              min, max, step: 1, inputmode: 'numeric', title: '字号（px）', value: size ?? '',
              placeholder: size === null ? '混合' : '字号', 'aria-invalid': String(invalid),
              oninput: e => {
                change({ size: e.target.value });
                state.badSize = e.target.validity.badInput;
              },
              onkeydown: e => {
                if (e.key === 'Enter' && !e.isComposing) { e.preventDefault(); e.stopPropagation(); commit(); }
              },
            }),
            action(icon('plus'), () => step(1), { 'aria-label': '增大字号', disabled: Number(size) === max }),
          ]),
          action(icon('check'), commit, {
            className: 'ExtType-apply Button--primary Button--icon', title: '应用', 'aria-label': '应用', disabled: invalid,
          }),
        ]),
        presets.length > 0 && m('.ExtType-presets', { role: 'group', 'aria-label': '字号（px）' }, [
          action('默认', () => change({ size: '' }), { 'aria-pressed': String(size === '' && !state.badSize), title: '清除字号', 'aria-label': '清除字号' }),
          ...presets.map(px => action(px, () => change({ size: String(px) }),
            { 'aria-pressed': String(Number(size) === px), 'aria-label': px + ' px' })),
        ]),
        (invalid || state.error) && m('small[role=alert]', state.error || '字号请填 ' + min + '–' + max + ' 的整数。'),
      ];
    }

    const TypographyMenu = {
      oninit({ state }) { state.id = 'ext-post-typography-' + ++menuCount; },
      onremove({ state }) { state.events?.abort(); },
      view({ attrs: { composer }, state }) {
        return [
          m(TextEditorButton, {
            title: '文字排版', 'aria-label': '文字排版', 'aria-controls': state.id,
            'aria-expanded': String(Boolean(state.open)), icon: 'fas fa-font', type: 'button',
            popovertarget: state.id, onclick: e => open(state, composer, e),
          }),
          m('.ExtPosts-typographyMenu.ExtType-panel', {
            id: state.id, popover: 'auto', role: 'group', 'aria-label': '文字排版',
            ontoggle({ currentTarget: menu, newState }) {
              state.events?.abort();
              state.open = newState === 'open';
              if (!state.open || !state.trigger) {
                menu.style.visibility = '';
                state.region = state.editor = state.content = null;
                return;
              }
              state.events = new AbortController();
              const { signal } = state.events;
              const update = () => {
                position(menu, state.trigger);
                // The native toggle event can precede Mithril's first render.
                if (!menu.style.visibility) {
                  const button = menu.querySelector('.ExtType-family');
                  if (!button) return;
                  menu.style.visibility = 'visible';
                  button.focus({ preventScroll: true });
                }
              };
              const observer = new ResizeObserver(update);
              observer.observe(menu);
              signal.addEventListener('abort', () => observer.disconnect());
              window.addEventListener('resize', update, { signal });
              window.visualViewport?.addEventListener('resize', update, { signal });
              window.visualViewport?.addEventListener('scroll', update, { signal });
            },
            onkeydown(event) {
              if (event.isComposing) return;
              if (event.key === 'Escape') {
                event.stopPropagation();
                event.preventDefault();
                event.currentTarget.hidePopover();
                composer.editor?.focus?.();
              }
            },
          }, state.region ? panel(state, composer) : []),
        ];
      },
    };

    function bodyPosition(composer) {
      const source = composer.fields.content();
      const [start, end] = composer.editor.getSelectionRange();
      const wiki = window.ExtDocumentTypes?.forComposer(composer)?.typeKey === 'wiki';
      const offset = wiki ? window.ExtWikiBodyStart(source) : 0;
      const parser = new window.ExtCompletionParser();
      parser.update(source);
      if (start < offset || !parser.canStartReference(start) || !parser.canStartReference(end)
        || window.ExtMusicTracklist?.isTrackRow({ start }, composer, parser)) {
        app.alerts.show({ type: 'warning' }, '请先将光标放在可排版的正文中。');
        return null;
      }
      return offset;
    }

    const ContentsMenu = {
      oninit({ state }) { state.id = 'ext-post-toc-' + ++menuCount; },
      view({ attrs: { composer }, state }) {
        return [
          m(TextEditorButton, {
            icon: 'fas fa-list-ol', title: '插入目录', 'aria-label': '插入目录', type: 'button',
            popovertarget: state.id, 'aria-expanded': String(Boolean(state.open)),
            onclick(event) {
              if (!composer.editor || bodyPosition(composer) === null) { event.preventDefault(); return; }
              state.trigger = event.currentTarget;
            },
          }),
          m('.ExtPosts-typographySizes', {
            id: state.id, popover: 'auto', role: 'group', 'aria-label': '插入目录',
            ontoggle({ currentTarget: menu, newState }) {
              state.open = newState === 'open';
              if (!state.open || !state.trigger) return;
              position(menu, state.trigger);
              menu.style.visibility = 'visible';
              menu.firstElementChild.focus({ preventScroll: true });
            },
            onkeydown(event) { if (event.key === 'Escape') event.stopPropagation(); },
          }, [['[toc]', '编号目录'], ['[toc*]', '无编号目录']].map(([marker, label]) => m('button[type=button]', {
            onclick(event) {
              event.currentTarget.parentElement.hidePopover();
              if (composer.editor) insertContents(composer.editor, composer.fields.content(), marker, composer);
            },
          }, label))),
        ];
      },
    };

    function insertIndent(editor, content, offset, composer) {
      const [start] = editor.getSelectionRange();
      const paragraphBreaks = content.slice(0, start).matchAll(/\n[ \t]*\n/g);
      let head = offset;
      for (const match of paragraphBreaks) head = Math.max(offset, match.index + match[0].length);
      const marker = content.slice(head).match(/^ {0,3}\[indent\] */);
      if (!marker) window.ExtWriting.replace(composer, { start: head, end: head, text: '[indent] ' });
      else window.ExtWriting.replace(composer, { start: head, end: head + marker[0].length, text: '' });
    }

    function insertContents(editor, content, marker, composer) {
      const [start] = editor.getSelectionRange();
      const before = content.slice(0, start);
      const after = content.slice(start);
      const prefix = before === '' || before.endsWith('\n\n') ? '' : before.endsWith('\n') ? '\n' : '\n\n';
      const suffix = after.startsWith('\n\n') ? '' : after.startsWith('\n') ? '\n' : '\n\n';
      window.ExtWriting.replace(composer, { start, end: start, text: prefix + marker + suffix });
    }

    reg.onLoad('core', 'common/components/TextEditor', module => {
      const prototype = (module.default ?? module).prototype;
      extend(prototype, 'controlItems', function (items) {
        if (!this.attrs.composer) return;
        if (items.has('submit')) {
          const { attrs, tag, children } = items.get('submit');
          if (this.attrs.composer.extTemplateType) {
            items.setContent('submit', m(tag, {
              ...attrs, icon: 'fas fa-save', title: this.attrs.submitLabel, 'aria-label': this.attrs.submitLabel,
            }, children));
          } else if (!attrs['data-ext-keep-label']) {
            const proposal = this.attrs.composer.fields?.extWikiProposal;
            const title = proposal
              ? (proposal?.id ? '更新提案' : '提交修订提案') : this.attrs.submitLabel;
            items.setContent('submit', m(TextEditorButton, {
              ...attrs, className: attrs.className + ' Button--icon', title, 'aria-label': title,
            }));
          }
        }
        const preview = () => {
          const room = this.attrs.composer.editor?.el?.extRoom;
          if (room?.expanded()) return room.togglePreview();
          if (this.attrs.preview) return this.attrs.preview();
          return window.ExtCommunity.previewPost(this.attrs.composer);
        };
        const control = m(TextEditorButton, {
          icon: 'far fa-eye', title: '预览', 'aria-label': '预览', onclick: preview,
        });
        if (items.has('preview')) items.setContent('preview', control);
        else items.add('preview', control);
      });
      extend(prototype, 'toolbarItems', function (items) {
        const composer = this.attrs.composer;
        if (!composer || !app.session.user) return;
        const add = (key, title, icon, action) => items.add(key, m(TextEditorButton, {
          title, 'aria-label': title, icon, type: 'button', onclick: () => {
            const editor = composer.editor;
            const offset = editor && bodyPosition(composer);
            if (editor && offset !== null) action(editor, composer.fields.content(), offset, composer);
          },
        }), -10);
        if (typography) {
          items.add('ext-post-typography', m(TypographyMenu, { composer }), -10);
        }
        add('ext-post-indent', '首行缩进', 'fas fa-indent', insertIndent);
        items.add('ext-post-toc', m(ContentsMenu, { composer }), -10);
      });
    });
  }

  app.initializers.add('local-ext-typography', () => app.beforeMount(addEditorTools));
})();

module.exports = {};
