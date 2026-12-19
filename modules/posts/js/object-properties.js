(() => {
  'use strict';

  const imageOptions = {
    width: /^(?:auto|[1-9]\d{0,3}(?:px)?|(?:[1-9]\d?|100)%)$/,
    height: /^(?:auto|[1-9]\d{0,3}(?:px)?)$/,
    align: /^(?:left|center|right)$/, float: /^(?:left|right|none)$/, fit: /^(?:contain|cover)$/,
  };
  const musicOptions = { queue: /^(?:head|next|tail)$/, play: /^(?:manual|now)$/ };
  const image = /!\[((?:\\.|[^\[\]\\])*)]\((attachment:[a-f0-9]{32}|https?:\/\/(?:[^\s()\\]|\([^\s()]*\)|\\.)+)\)/g;
  const music = /\[\[music:(track|playlist):[^\s|\]]+\|([^\[\]\x60]{1,160})\]\]|\{\{music\.tracklist\}\}/gu;
  const labels = { image: '图片属性', track: '单曲播放设置', playlist: '歌单播放设置', tracklist: '曲目列表播放设置', wiki: 'Wiki 引用属性' };

  const wiki = /\[\[wiki:([1-9]\d{0,9}(?:#[a-zA-Z][\w-]{0,79})?)(?:\|(?!card\]\])([^\[\]|\r\n]{1,160}))?(\|card)?\]\]/gu;
  function wikiReference(raw) {
    const match = raw.matchAll(wiki).next().value;
    if (!match || match[0] !== raw) return;
    return { target: match[1], alt: match[2] || '', variant: match[3] ? 'card' : 'inline' };
  }

  function readOptions(raw, isImage) {
    const options = {};
    if (!raw || !raw.trim()) return options;
    if (raw.length > (isImage ? 120 : 64)) return;
    const rules = isImage ? imageOptions : musicOptions;
    for (const token of raw.trim().split(/[ \t]+/)) {
      const separator = token.indexOf('=');
      const key = token.slice(0, separator), value = token.slice(separator + 1);
      if (separator <= 0 || !Object.hasOwn(rules, key) || Object.hasOwn(options, key) || !rules[key].test(value)) return;
      if ((key === 'width' || key === 'height') && parseInt(value, 10) > 4096) return;
      options[key] = value;
    }
    return options;
  }

  function locate(composer, parser, left, right) {
    const value = parser.value, line = parser.lineAt(left);
    const base = parser.lines[line].start;
    const row = value.slice(base, parser.lineEnd(line));
    if (right > base + row.length || !row.includes('![') && !row.includes('music:') && !row.includes('music.tracklist') && !row.includes('[[wiki:')) return;
    const type = window.ExtDocumentTypes?.forComposer(composer);
    if (type?.typeKey === 'wiki' && window.ExtWikiMetadataAt?.(parser, left)) return;
    for (const match of row.matchAll(wiki)) {
      const start = base + match.index, end = start + match[0].length;
      if (left < start || right > end || !parser.canStartReference(start)) continue;
      const standalone = row.trim() === match[0] && /^ {0,3}\[/.test(row);
      const ref = wikiReference(match[0]);
      if (ref.variant === 'card' && !standalone) continue;
      return { start, end, kind: 'wiki', raw: match[0], suffix: '', options: { variant: ref.variant },
        target: ref.target, alt: ref.alt, standalone };
    }
    for (const pattern of [image, music]) {
      for (const match of row.matchAll(pattern)) {
        const start = base + match.index;
        if (start > left) break;
        const tail = start + match[0].length;
        const suffix = /^[ \t]*\{([^{}\r\n]*)}/.exec(row.slice(tail - base));
        const end = tail + (suffix?.[0].length ?? 0);
        if (right > end || (!suffix && /^[ \t]*\{(?!\{)/.test(row.slice(tail - base)))) continue;
        const kind = pattern === image ? 'image' : match[1] ?? 'tracklist';
        const expected = kind === 'image' || kind === 'tracklist' ? kind : 'reference';
        if (parser.braceOptionsTarget(tail) !== expected) continue;
        if (kind === 'tracklist' && (!type?.markers?.includes('music.tracklist') || row.slice(end - base).trim())) continue;
        if (window.ExtMusicTracklist?.isTrackRow({ start }, composer, parser)) continue;
        const options = readOptions(suffix?.[1], kind === 'image');
        if (!options) return;
        return { start, end, kind, options, raw: match[0], suffix: suffix?.[0] ?? '',
          alt: kind === 'image' ? match[1].replace(/\\([\\[\]<>*_~!])/g, '$1') : '', target: match[2] };
      }
    }
  }

  function at(composer) {
    const editor = composer?.editor;
    if (!editor?.parser || editor.locked || composer.extTemplateSaving) return null;
    const item = locate(composer, editor.parser, ...editor.getSelectionRange());
    if (!item) {
      const key = window.ExtDocumentBlocks?.anchorAt(composer, editor.parser, ...editor.getSelectionRange());
      if (!key) return null;
      return { label: '本篇引用', open: () => {
        if (!editor.current() || editor.composing) return;
        const matches = window.ExtDocumentBlocks.occurrences(composer, editor.parser, key);
        present(editor, new References({ editor, keyName: key, matches }));
      } };
    }
    const fields = composer.fields, user = app.session.user;
    return { label: labels[item.kind], open() {
      const target = editor.trackRange(item.start, item.end);
      const current = () => {
        if (!target.valid || composer.fields !== fields || composer.editor !== editor || !editor.el.isConnected
          || editor.locked || app.session.user !== user || composer.extTemplateSaving) return false;
        const live = locate(composer, editor.parser, target.start, target.end);
        if (!live || live.raw !== item.raw || live.suffix !== item.suffix || live.kind !== item.kind) return false;
        item.start = live.start;
        item.end = live.end;
        return true;
      };
      if (current()) present(editor, new Properties({ item, current, composer, target }));
      else target.release();
    } };
  }

  function serialize(item, options, alt, target) {
    if (item.kind === 'wiki') return '[[wiki:' + target + (alt ? '|' + alt : '') + (options.variant === 'card' ? '|card' : '') + ']]';
    let marker = item.raw;
    if (item.kind === 'image' && (alt !== item.alt || target !== item.target)) {
      const escaped = alt === item.alt ? item.raw.slice(2, -item.target.length - 3) : alt.replace(/[\\[\]<>*_~!]/g, '\\$&');
      marker = '![' + escaped + '](' + target + ')';
    }
    const keys = Object.keys(options).filter(key => options[key]);
    if (keys.length === Object.keys(item.options).length && keys.every(key => options[key] === item.options[key])) {
      return marker + item.suffix;
    }
    if (!keys.length) return marker;
    return marker + /^[ \t]*/.exec(item.suffix)[0] + '{' + keys.map(key => key + '=' + options[key]).join(' ') + '}';
  }

  function present(editor, form) {
    const room = editor.el.extRoom;
    if (room?.active) room.inspect(form);
    else app.modal.show(Dialog, { form });
  }

  let Properties, References, Dialog;
  window.ExtObjectProperties = { at, wikiReference };

  app.initializers.add('local-ext-object-properties', () => {
    const Modal = flarum.reg.get('core', 'common/components/Modal');
    const button = (text, onclick) => m('button.Button.Button--link[type=button]', { onclick }, text);
    // The compact composer uses Flarum's dialog. The writing room hosts
    // the same form and its mapped target alongside the source.
    Dialog = class extends Modal {
      oninit(vnode) {
        super.oninit(vnode);
        this.attrs.form.hide = () => this.hide();
      }
      title() { return this.attrs.form.title(); }
      className() { return 'ExtObjectProperties'; }
      content() { return this.attrs.form.content(); }
      onremove(vnode) {
        this.attrs.form.release?.();
        super.onremove(vnode);
      }
    };
    References = class {
      constructor(attrs) {
        this.attrs = attrs;
        const { editor, keyName } = attrs;
        this.next = keyName;
        const { epoch, editRev } = editor;
        const user = app.session.user;
        this.current = () => editor.current() && !editor.locked && !editor.composing && editor.epoch === epoch
          && editor.editRev === editRev && app.session.user === user;
      }
      title() { return '本篇引用 · #' + this.attrs.keyName; }
      content() {
        const { editor, keyName, matches: { definitions, results, unique } } = this.attrs;
        const changed = this.next !== keyName;
        const invalid = !/^[a-zA-Z][a-zA-Z0-9_-]{0,79}$/.test(this.next) || (changed && definitions.has(this.next));
        const check = () => {
          if (this.current()) return true;
          this.error = '文稿已变化，请重新查找引用。';
          return false;
        };
        const save = event => {
          event.preventDefault();
          if (!unique || invalid || !changed || !check()) return;
          const changes = results.map(({ start }) => ({ from: start, to: start + keyName.length, insert: this.next }))
            .sort((a, b) => a.from - b.from);
          if (editor.apply({ changes })) this.hide();
        };
        const count = this.count ?? 24;
        return m('form.Modal-body.ExtObject-form', { onsubmit: save }, [
          !unique && m('p', definitions.has(keyName) ? '有多个同名定义，请先分别修改。' : '未找到对应定义。'),
          m('.ExtObject-locations', results.slice(0, count).map(row => button(
            [
              (row.definition ? '定义' : '引用') + ' · 第 ' + (editor.parser.lineAt(Math.min(row.start, editor.parser.value.length)) + 1) + ' 行　' + row.label,
              changed && !invalid && unique && m('span.ExtObject-diff', [m('del', '#' + keyName), ' → ', m('ins', '#' + this.next)]),
            ],
            () => {
              if (!check()) return;
              this.hide();
              editor.el.extRoom.jump(row.start);
            }))),
          results.length > count && button('显示更多', () => { this.count = count + 24; }),
          unique && m('label', ['重命名本篇锚点', m('input.FormControl[type=text]', {
            value: this.next, maxlength: 80, oninput: e => { this.next = e.target.value; },
          })]),
          changed && m('small', invalid ? '名称已占用或无效。请用英文字母开头，可包含数字、下划线和短横线。'
            : '#' + keyName + ' → #' + this.next + '，共 ' + results.length + ' 处。其他文章的链接不会更新。'),
          this.error && m('p[role=alert]', this.error),
          m('.ExtObject-actions', [button('关闭', () => this.hide()),
            unique && m('button.Button.Button--primary[type=submit]', { disabled: invalid || !changed }, '应用改名')]),
        ]);
      }
    };
    Properties = class {
      constructor(attrs) {
        this.attrs = attrs;
        this.item = attrs.item;
        this.options = { ...this.item.options };
        this.alt = this.item.alt;
        this.target = this.item.target;
        this.units = { width: this.options.width?.endsWith('%') ? '%' : 'px', height: 'px' };
      }

      release() { this.attrs.target.release(); }
      title() { return labels[this.item.kind]; }

      select(name, key, choices) {
        return m('label', [name, m('select.FormControl', {
          value: this.options[key] || '', onchange: e => { this.options[key] = e.target.value; },
        }, Object.entries(choices).map(([value, title]) => m('option', { value }, title)))]);
      }

      size(name, key) {
        const value = this.options[key] && this.options[key] !== 'auto' ? this.options[key].replace(/(px|%)$/, '') : '';
        const unit = this.units[key];
        return m('.ExtObject-size', [
          m('label', [name, m('input.FormControl[type=number]', {
            min: 1, max: unit === '%' ? 100 : 4096, placeholder: '自动', value,
            oninput: e => { this.options[key] = e.target.value ? e.target.value + unit : ''; },
          })]),
          key === 'width' ? m('select.FormControl', {
            'aria-label': '宽度单位', value: unit, onchange: e => {
              this.units[key] = e.target.value;
              if (value) this.options[key] = value + this.units[key];
            },
          }, [m('option[value=px]', 'px'), m('option[value=%]', '%')]) : m('span', 'px'),
        ]);
      }

      illustration() {
        const o = this.options;
        const unit = size => parseInt(size, 10) ? (size.endsWith('%') ? size : parseInt(size, 10) + 'px') : 'auto';
        const owned = this.target.startsWith('attachment:');
        const src = owned ? app.forum.attribute('apiUrl') + '/ext/attachments/images/' + this.target.slice(11) : this.target;
        const layout = {
          'data-image-align': o.align || null, 'data-image-float': o.float || null, 'data-image-fit': o.fit || null,
          style: { '--ext-post-image-width': unit(o.width), '--ext-post-image-height': unit(o.height) },
        };
        return m('.ExtObject-demo.Post-body', [
          owned || this.remote ? m('img.ExtPosts-image', { ...layout,
            src, alt: this.alt, referrerpolicy: 'no-referrer',
          }) : m('button.ExtPosts-image.ExtObject-placeholder[type=button]', {
            ...layout, title: '显示外链图片', 'aria-label': '显示外链图片', onclick: () => { this.remote = true; },
          }, [m('i.far.fa-image[aria-hidden=true]'), m('span', '显示外链图片')]),
          m('span', '预览图片与正文的排列效果。'),
        ]);
      }

      imageFields() {
        const floating = ['left', 'right'].includes(this.options.float);
        return [
          this.illustration(),
          m('.ExtObject-replace', [
            m('label', ['替代文字', m('input.FormControl[type=text]', {
              value: this.alt, oninput: e => { this.alt = e.target.value; },
            })]),
            window.ExtAttachmentEditor?.pick && button('替换图片', () => {
              window.ExtAttachmentEditor.pick({
                kind: 'image', template: !!this.attrs.composer.extTemplateType,
                onpick: file => {
                  if (!this.attrs.current()) return;
                  this.target = 'attachment:' + file.id;
                  m.redraw();
                },
              });
            }),
          ]),
          m('.ExtObject-grid', [
            this.size('宽度', 'width'), this.size('高度', 'height'),
            this.select('文字环绕', 'float', { '': '默认', left: '图片居左', right: '图片居右', none: '不环绕' }),
            this.select(floating ? '窄屏对齐' : '对齐', 'align', { '': '默认', left: '左对齐', center: '居中', right: '右对齐' }),
            this.select('裁切方式', 'fit', { '': '默认', contain: '完整显示', cover: '裁切填满' }),
          ]),
          this.options.fit === 'cover' && (!parseInt(this.options.width, 10) || !parseInt(this.options.height, 10))
            && m('small', '同时设置宽高后可看到裁切效果。'),
        ];
      }

      musicFields() {
        const playlist = this.item.kind !== 'track';
        const implicit = playlist && !this.options.queue && !this.options.play;
        return [
          m('.ExtObject-demo', [
            m('i.fas.fa-fw[aria-hidden=true]', { className: playlist ? 'fa-list' : 'fa-music' }),
            ' ', m('strong', this.target || '曲目列表'),
          ]),
          m('.ExtObject-grid', [
            this.select('加入位置', 'queue', { '': '默认', tail: '队尾', head: '队首', next: '当前曲目之后' }),
            this.select('点击后', 'play', { '': '默认', manual: '只加入队列', now: '立即播放' }),
          ]),
          m('small', implicit ? '默认点击播放整张歌单，替换当前队列。'
            : ({ head: '加入队首', next: '插在当前曲目后', tail: '加入队尾' })[this.options.queue || 'tail']
              + (this.options.play === 'now' ? '并立即播放。' : '，继续当前播放状态。')),
        ];
      }

      save(event) {
        event.preventDefault();
        const { current, composer } = this.attrs;
        if (!current()) { this.error = '正文已变化，请回到正文重新选择。'; return; }
        if (this.item.kind === 'wiki' && (/[\[\]|\r\n]/.test(this.alt) || this.alt === 'card' || Array.from(this.alt).length > 160
            || (this.options.variant === 'card' && !this.item.standalone))) {
          this.error = '请使用有效名称。卡片需独占一行，名称不能包含方括号、竖线或仅为 card。';
          return;
        }
        if (this.item.kind === 'image') {
          for (const key of ['width', 'height']) {
            const value = this.options[key];
            if (value && (!imageOptions[key].test(value) || parseInt(value, 10) > 4096)) {
              this.error = '宽高支持 1 至 4096 像素，宽度也可填 1 至 100%。';
              return;
            }
          }
        }
        const { start, end } = this.item;
        const text = serialize(this.item, this.options, this.alt, this.target);
        if (text !== this.item.raw + this.item.suffix) {
          if (!window.ExtWriting.replace(composer, { start, end, text })) return;
        }
        this.hide();
      }

      content() {
        return m('form.Modal-body.ExtObject-form', { onsubmit: e => this.save(e) }, [
          ...(this.item.kind === 'image' ? this.imageFields() : this.item.kind === 'wiki' ? [
            m('.ExtObject-demo', [m('i.fas.fa-book[aria-hidden=true]'), ' ',
              this.options.variant === 'card' ? m('strong', this.alt || 'Wiki #' + this.target) : m('span', this.alt || 'Wiki #' + this.target)]),
            m('label', ['显示名称', m('input.FormControl[type=text]', {
              value: this.alt, placeholder: '默认条目名称', oninput: e => { this.alt = e.target.value; },
            })]),
            this.item.standalone ? this.select('展示方式', 'variant', { inline: '行内链接', card: '独立卡片' })
              : m('small', '将引用独占一行后可改为卡片。'),
          ] : this.musicFields()),
          this.error && m('p[role=alert]', this.error),
          m('.ExtObject-actions', [
            button('恢复默认', () => {
              this.options = this.item.kind === 'wiki' ? { variant: 'inline' } : {};
              this.units.width = 'px';
            }),
            button('取消', () => this.hide()),
            m('button.Button.Button--primary[type=submit]', '应用'),
          ]),
        ]);
      }
    };
  });
})();
module.exports = {};
