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

    window.ExtEditorCompletion.registerMatcher('option-tag', ({ name, value, closed }) => {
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
        matches = fonts.filter(([key, label]) => key.startsWith(query) || label.startsWith(query));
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

    const sizes = sizeOptions ? Array.from({ length: sizeOptions.max - sizeOptions.min + 1 }, (_, index) => sizeOptions.min + index) : [];
    const option = (value, label) => m('option', { value }, label);

    function positionMenu(menu, trigger) {
      const anchor = trigger.getBoundingClientRect();
      const { width, height } = menu.getBoundingClientRect();
      menu.style.left = Math.max(8, Math.min(anchor.left, window.innerWidth - width - 8)) + 'px';
      const above = anchor.top - height - 6;
      const top = above >= 8 ? above : anchor.bottom + 6;
      menu.style.top = Math.max(8, Math.min(top, window.innerHeight - height - 8)) + 'px';
    }

    function sizePicker(state) {
      const id = state.id + '-sizes';
      const selected = state.size ?? '';
      const label = value => value ? `${value} px` : '字号';
      return [
        m('button.FormControl.ExtPosts-typographySize', {
          type: 'button', popovertarget: id, 'aria-controls': id,
          'aria-label': selected ? '字号 ' + label(selected) : '字号',
          'aria-haspopup': 'listbox',
        }, [label(selected), m('i.fas.fa-caret-down', { 'aria-hidden': 'true' })]),
        m('.ExtPosts-typographySizes', {
          id, popover: 'auto', role: 'listbox', 'aria-label': '字号',
          ontoggle({ currentTarget: menu, newState }) {
            if (newState !== 'open') {
              menu.style.visibility = '';
              return;
            }
            const trigger = menu.previousElementSibling;
            menu.style.minWidth = trigger.offsetWidth + 'px';
            positionMenu(menu, trigger);
            menu.style.visibility = 'visible';
            menu.querySelector('[aria-selected="true"]')?.focus();
          },
          onkeydown(event) {
            const { currentTarget: menu, target } = event;
            const next = {
              ArrowUp: target.previousElementSibling ?? target,
              ArrowDown: target.nextElementSibling ?? target,
              Home: menu.firstElementChild,
              End: menu.lastElementChild,
            }[event.key];
            if (!next) return;
            event.preventDefault();
            next.focus();
          },
        }, ['', ...sizes.map(String)].map(value => m('button', {
          type: 'button', role: 'option', tabindex: -1, 'aria-selected': String(value === selected),
          onclick(event) {
            state.size = value;
            event.currentTarget.parentElement.hidePopover();
          },
        }, label(value)))),
      ];
    }

    const TypographyMenu = {
      oninit({ state }) {
        state.id = 'ext-post-typography-' + ++menuCount;
      },
      onremove({ state }) {
        state.layout?.abort();
      },
      view({ attrs: { composer }, state }) {
        return [
          m(TextEditorButton, {
            title: '文字排版', 'aria-label': '文字排版', 'aria-controls': state.id,
            'aria-expanded': String(Boolean(state.open)), icon: 'fas fa-font', type: 'button',
            popovertarget: state.id,
            onclick(event) {
              const editor = composer.editor;
              if (!editor) { event.preventDefault(); return; }
              if (state.open) return;
              state.trigger = event.currentTarget;
              state.selection = { editor, range: editor.getSelectionRange(), content: composer.fields.content() };
              state.font = state.size = state.error = '';
            },
          }),
          m('.ExtPosts-typographyMenu', {
            id: state.id, popover: 'auto', role: 'group', 'aria-label': '文字排版',
            ontoggle({ currentTarget: menu, newState }) {
              state.layout?.abort();
              state.open = newState === 'open';
              if (state.open && state.trigger) {
                const position = () => {
                  positionMenu(menu, state.trigger);
                  const sizes = menu.querySelector('.ExtPosts-typographySizes:popover-open');
                  if (sizes) positionMenu(sizes, sizes.previousElementSibling);
                };
                position();
                menu.style.visibility = 'visible';
                menu.querySelector('select').focus({ preventScroll: true });
                state.layout = new AbortController();
                window.addEventListener('resize', position, { signal: state.layout.signal });
                window.addEventListener('scroll', position, { capture: true, passive: true, signal: state.layout.signal });
              } else {
                menu.style.visibility = '';
              }
            },
            onkeydown(event) {
              if (event.key === 'Escape') event.stopPropagation();
            },
          }, [
            m('select.FormControl', {
              'aria-label': '字体', value: state.font ?? '', onchange: event => { state.font = event.target.value; },
            }, [option('', '字体'), ...fonts.map(([key, label]) => option(key, label))]),
            ...sizePicker(state),
            m(TextEditorButton, {
              type: 'button', className: 'Button Button--icon Button--primary', icon: 'fas fa-check',
              title: '应用排版', 'aria-label': '应用排版', disabled: !state.font && !state.size,
              onclick(event) {
                const { editor, range: [start, end], content } = state.selection;
                if (composer.editor !== editor || composer.fields.content() !== content) {
                  state.error = '正文已变更，请重新选择要排版的文字。';
                  return;
                }
                const size = state.size ? Number(state.size) : null;
                if (size !== null && !acceptsSize(size)) return;
                const prefix = (state.font ? openingTag('font', state.font) : '') + (size === null ? '' : openingTag('fontsize', size));
                const suffix = (size === null ? '' : closingTag('fontsize')) + (state.font ? closingTag('font') : '');
                event.currentTarget.closest('[popover]').hidePopover();
                editor.insertBetween(start, end, prefix + content.slice(start, end) + suffix);
                if (start === end) editor.moveCursorTo(start + prefix.length);
              },
            }),
            state.error ? m('small[role=alert]', state.error) : null,
          ]),
        ];
      },
    };

    function insertIndent(editor, content) {
      const [start] = editor.getSelectionRange();
      const paragraphBreaks = content.slice(0, start).matchAll(/\n[ \t]*\n/g);
      let head = 0;
      for (const match of paragraphBreaks) head = match.index + match[0].length;
      const marker = content.slice(head).match(/^ {0,3}\[indent\] */);
      if (!marker) editor.insertBetween(head, head, '[indent] ');
      else editor.insertBetween(head, head + marker[0].length, '');
    }

    function insertContents(editor, content) {
      const [start] = editor.getSelectionRange();
      const before = content.slice(0, start);
      const after = content.slice(start);
      const prefix = before === '' || before.endsWith('\n\n') ? '' : before.endsWith('\n') ? '\n' : '\n\n';
      const suffix = after.startsWith('\n\n') ? '' : after.startsWith('\n') ? '\n' : '\n\n';
      editor.insertBetween(start, start, prefix + '[toc]' + suffix);
    }

    reg.onLoad('core', 'common/components/TextEditor', module => {
      const prototype = (module.default ?? module).prototype;
      extend(prototype, 'controlItems', function (items) {
        if (!this.attrs.composer) return;
        if (items.has('submit')) {
          const { attrs, tag, children } = items.get('submit');
          if (this.attrs.submitIcon) {
            items.setContent('submit', m(tag, {
              ...attrs, icon: this.attrs.submitIcon,
              itemClassName: this.attrs.composer.extTemplateType ? 'ExtPostTemplate-submit' : attrs.itemClassName,
            }, children));
          } else if (!this.attrs.composer.extTemplateType && !attrs['data-ext-keep-label']) {
            const title = this.attrs.submitLabel;
            items.setContent('submit', m(TextEditorButton, {
              ...attrs, className: attrs.className + ' Button--icon', title, 'aria-label': title,
            }));
          }
        }
        if (items.has('preview')) {
          const title = this.attrs.previewLabel ?? app.translator.trans('core.forum.composer.preview_tooltip');
          items.setContent('preview', m(TextEditorButton, {
            icon: 'far fa-eye', title, 'aria-label': title, onclick: this.attrs.preview,
          }));
        }
      });
      extend(prototype, 'toolbarItems', function (items) {
        const composer = this.attrs.composer;
        if (!composer || !app.session.user) return;
        const add = (key, title, icon, action) => items.add(key, m(TextEditorButton, {
          title, 'aria-label': title, icon, type: 'button', onclick: () => {
            const editor = composer.editor;
            if (editor) action(editor, composer.fields.content());
          },
        }), -10);
        if (typography) {
          items.add('ext-post-typography', m(TypographyMenu, { composer }), -10);
        }
        add('ext-post-indent', '首行缩进', 'fas fa-indent', insertIndent);
        add('ext-post-toc', '插入目录', 'fas fa-list-ol', insertContents);
      });
    });
  }

  app.initializers.add('local-ext-typography', () => app.beforeMount(addEditorTools));
})();

module.exports = {};
