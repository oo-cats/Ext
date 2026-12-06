const describeModes = [['light', '白天'], ['dark', '黑夜']];
const layerHosts = ['post.frame', 'post.body', 'attachment.document', 'wiki.card', 'music.track',
  'music.playlist', 'bounty.card', 'canvas.archive', 'canvas.archive.panel'];
const measures = ['12px', '14px', '16px', '20px', '24px', '32px', '48px', '1rem', '1.5rem'];
const cssFields = [
  ['文字', [
    ['color', '文字颜色', 'color'], ['font-family', '字体栈', ['system-ui', 'sans-serif', 'serif', 'monospace']],
    ['font-size', '字号', measures], ['font-weight', '字重', ['normal', 'bold', '400', '500', '600', '700']],
    ['font-style', '字形', ['normal', 'italic']], ['line-height', '行高', ['normal', '1.2', '1.5', '1.8', '2']],
    ['text-align', '对齐', ['start', 'center', 'end', 'justify']], ['letter-spacing', '字距'],
    ['text-decoration', '装饰线', ['none', 'underline', 'line-through']], ['text-shadow', '文字阴影'],
  ]],
  ['背景', [
    ['background-color', '底色', 'color'], ['background-image', '图片或渐变'],
    ['background-position', '位置'], ['background-size', '尺寸', ['auto', 'cover', 'contain']],
    ['background-repeat', '平铺', ['no-repeat', 'repeat', 'repeat-x', 'repeat-y']], ['opacity', '整体透明度', 'range'],
  ]],
  ['边框与留白', [
    ['border', '边框'], ['border-color', '边框颜色', 'color'], ['border-width', '边框宽度'],
    ['border-style', '边框样式', ['none', 'solid', 'dotted', 'dashed', 'double']],
    ['border-radius', '圆角'], ['box-shadow', '阴影'], ['padding', '内边距'], ['margin', '外边距'],
  ]],
  ['布局', [
    ['display', '布局模式', ['block', 'flex', 'grid', 'inline', 'inline-flex', 'inline-grid']],
    ['gap', '间距'], ['width', '宽度'], ['max-width', '最大宽度'], ['height', '高度'], ['min-height', '最小高度'],
    ['align-items', '交叉轴对齐', ['start', 'center', 'end', 'stretch']],
    ['justify-content', '主轴对齐', ['start', 'center', 'end', 'space-between', 'space-around']],
    ['flex-direction', '排列方向', ['row', 'column', 'row-reverse', 'column-reverse']],
    ['grid-template-columns', '网格列'], ['object-fit', '媒体适配', ['cover', 'contain', 'fill', 'scale-down']],
  ]],
];
const knownFields = new Set(cssFields.flatMap(([, fields]) => fields.map(([name]) => name)));
const common = {
  text: ['color', 'font-size', 'font-family'],
  surface: ['background-color', 'border-radius', 'color'],
  media: ['width', 'object-fit', 'border-radius'],
};
const gradientPresets = [
  'linear-gradient(transparent, #152335b3)',
  'linear-gradient(135deg, #527ca0, #cba5bc)',
  'radial-gradient(circle, #d9edf4, transparent)',
];
const positions = [
  ['left top', '左上'], ['center top', '顶部居中'], ['right top', '右上'],
  ['left center', '左侧居中'], ['center', '居中'], ['right center', '右侧居中'],
  ['left bottom', '左下'], ['center bottom', '底部居中'], ['right bottom', '右下'],
];

const documentState = draft => ({ cssSource: draft.cssSource, layers: draft.layers, assets: draft.assets });

export class ThemeEditor {
  constructor(page, helpers, sourceTools) {
    this.page = page;
    Object.assign(this, helpers);
    this.sourceTools = sourceTools;
    this.undoStack = [];
    this.redoStack = [];
    this.selectedLayer = '';
    this.fieldIds = new Map();
    this.openGroups = new Set();
  }

  get document() {
    const source = this.page.appearanceDraft.cssSource;
    if (this.cachedSource !== source) {
      this.cachedSource = source;
      try { this.parsed = new this.sourceTools.ThemeStyleSource(source); }
      catch { this.parsed = undefined; }
    }
    return this.parsed;
  }

  snapshot() {
    return this.page.inheritedAppearance ? null : documentState(this.page.appearanceDraft);
  }

  apply(next) {
    const previous = this.snapshot();
    this.page.setAppearance(next);
    this.invalid = undefined;
    this.generated = undefined;
    this.page.error = '';
    this.page.message = '';
    if ((previous === null) !== (next === null)) {
      this.page.refreshAppearance();
    } else {
      if (next?.layers !== previous?.layers) this.page.show(this.page.theme);
      this.page.schedulePreview();
    }
  }

  commit(next, sourceInput = false) {
    const current = this.snapshot();
    if (!current) return;
    const after = { ...current, ...next };
    if (after.cssSource === current.cssSource && after.layers === current.layers && after.assets === current.assets) return;
    this.record(current, after, sourceInput);
  }

  replace(next) { this.record(this.snapshot(), next, false); }

  record(current, next, sourceInput) {
    if (!sourceInput || !this.typing) {
      this.undoStack.push(current);
      if (this.undoStack.length > 80) this.undoStack.shift();
    }
    this.typing = sourceInput;
    this.redoStack.length = 0;
    this.apply(next);
  }

  history() { return { undo: this.undoStack.length > 0, redo: this.redoStack.length > 0 }; }

  moveHistory(source, destination) {
    if (!source.length) return;
    destination.push(this.snapshot());
    this.typing = false;
    this.apply(source.pop());
  }

  undo() { this.moveHistory(this.undoStack, this.redoStack); }
  redo() { this.moveHistory(this.redoStack, this.undoStack); }

  context(selector, { device = this.page.device, mode = this.page.ruleMode, state = this.page.ruleState } = {}) {
    const deviceMax = this.page.editorConfig.devices[device]?.maxWidth;
    return {
      selector: this.sourceTools.themeSelector(selector, mode, state),
      media: deviceMax ? `@media (max-width: ${deviceMax})` : '',
    };
  }

  write(context, property, value) {
    const text = value.trim();
    const identity = JSON.stringify(context);
    if (!this.sourceTools.supportsDeclaration(property, text)) {
      this.invalid = { context: identity, property, text };
      return false;
    }
    const document = this.document;
    if (!document) return false;
    this.invalid = undefined;
    this.commit({ cssSource: document.set(context, { [property]: text }) });
    return true;
  }

  fieldControl(context, map, [property, label, kind], computed, role) {
    const { field } = this;
    const identity = JSON.stringify(context);
    const present = map.get(property)?.value ?? '';
    const invalid = this.invalid?.property === property && this.invalid.context === identity;
    const shown = invalid ? this.invalid.text : present;
    const apply = value => this.write(context, property, value);
    const applyVisual = value => apply(value + (/!\s*important$/i.test(present) ? ' !important' : ''));
    const suggested = Array.isArray(kind) ? kind : [];
    const key = identity + property;
    if (suggested.length && !this.fieldIds.has(key)) this.fieldIds.set(key, 'ext-theme-values-' + this.fieldIds.size);
    const id = this.fieldIds.get(key);
    const colorValue = /^#[0-9a-f]{6}$/i.test(present) ? present : '#495c75';
    const computedValue = computed?.getPropertyValue(property).trim();
    const focus = role ? vnode => this.page.focusPaletteField(vnode) : undefined;
    return m('.ExtStyle-sourceField', [
      m('.ExtStyle-sourceFieldMain', [
        field(label, m('input.FormControl', {
          type: 'text', value: shown, list: suggested.length ? id : undefined,
          placeholder: computedValue ? '预览值 ' + computedValue : '未单独设置',
          autocomplete: 'off', spellcheck: false, 'aria-invalid': invalid ? 'true' : undefined,
          'data-style-color-role': role, oncreate: focus, onupdate: focus,
          onchange: event => apply(event.target.value),
          onkeydown: event => { if (event.key === 'Enter' && !event.isComposing) { event.preventDefault(); event.target.blur(); } },
        })),
        kind === 'color' ? m('input.ExtStyle-sourceSwatch', {
          type: 'color', value: colorValue, 'aria-label': '选择' + label, onchange: event => applyVisual(event.target.value),
        }) : null,
      ]),
      suggested.length ? m('datalist', { id }, suggested.map(value => m('option', { value }))) : null,
      kind === 'range' ? m('input.ExtStyle-opacity', {
        type: 'range', min: 0, max: 1, step: .01, value: Number.isFinite(parseFloat(shown)) ? parseFloat(shown) : 1,
        'aria-label': label + '滑杆', onchange: event => applyVisual(event.target.value),
      }) : null,
      invalid ? m('small.ExtStyle-sourceError[role=alert]', '这个属性和值无法应用。') : null,
    ]);
  }

  inspect() {
    const document = this.document;
    if (!document) return this.invalidSource();
    const page = this.page;
    const selector = page.target.selectors[page.part];
    if (!selector) return null;
    const context = this.context(selector);
    const { styles } = document.style(context);
    const computed = page.surface?.computed(selector);
    const hasLayers = (page.target.layerParts ?? layerHosts).includes(page.part);
    const featured = page.part === 'attachment.image' || page.part.endsWith('.cover') ? common.media
      : hasLayers && page.part !== 'post.body' ? common.surface : common.text;
    const control = field => this.fieldControl(context, styles, field, computed);
    return m('.ExtStyle-sourceFields', [
      m('.ExtStyle-fieldGrid.ExtStyle-commonFields', cssFields.flatMap(([, fields]) =>
        fields.filter(([name]) => featured.includes(name)).map(control))),
      ...cssFields.map(([label, fields]) => this.group(label, () => [
        m('.ExtStyle-fieldGrid', fields.filter(([name]) => !featured.includes(name)).map(control)),
        label === '背景' && hasLayers ? this.layersView(page.part) : null,
      ])),
      this.group('其他 CSS 属性', () => [
        ...[...styles.values()].filter(declaration => !knownFields.has(declaration.name))
          .map(declaration => control([declaration.name, declaration.name])),
        m('form.ExtStyle-setup', {
          onsubmit: event => {
            event.preventDefault();
            const form = event.currentTarget;
            if (this.write(context, form.elements.namedItem('property').value.trim(), form.elements.namedItem('value').value)) form.reset();
          },
        }, [
          this.field('属性名', m('input.FormControl', { name: 'property', placeholder: 'filter', required: true, spellcheck: false })),
          this.field('属性值', m('input.FormControl', { name: 'value', placeholder: 'saturate(.8)', required: true, spellcheck: false })),
          m('button.Button[type=submit]', '添加声明'),
          this.invalid && !styles.has(this.invalid.property) ? m('small.ExtStyle-sourceError[role=alert]', '这个属性和值无法应用。') : null,
        ]),
      ]),
    ]);
  }

  group(label, render) {
    const open = this.openGroups.has(label);
    return m('details.ExtStyle-propertyGroup', {
      open,
      ontoggle: event => {
        const next = event.currentTarget.open;
        if (next === this.openGroups.has(label)) { event.redraw = false; return; }
        if (next) this.openGroups.add(label);
        else this.openGroups.delete(label);
      },
    }, [m('summary', label), open ? render() : null]);
  }

  invalidSource() {
    return m('.ExtStyle-sourceFields', [
      m('p[role=status]', '请修正 CSS 源码中的未闭合规则，再继续用控件编辑。'),
      this.button('打开 CSS 源码', () => this.page.openSource()),
    ]);
  }

  sourceView() {
    const page = this.page;
    const selector = this.context(page.target.selectors[page.part]).selector;
    return m('.ExtStyle-codePanel.ExtStyle-sourcePanel', [
      this.field('当前部位选择器', m('input.FormControl', { value: selector, readonly: true, onfocus: event => event.currentTarget.select() })),
      this.field('完整 CSS 源码', m('textarea.FormControl.ExtStyle-sourceInput', {
        rows: 20, spellcheck: false, autocapitalize: 'off', autocomplete: 'off',
        value: page.appearanceDraft.cssSource,
        placeholder: ':scope {\n  --accent: #346f83;\n}\n\n.Post-body > h2 {\n  color: var(--accent);\n  font-size: clamp(1.5rem, 3vw, 3rem);\n}',
        oninput: event => this.commit({ cssSource: event.target.value }, true),
        onblur: () => { this.typing = false; },
      })),
      m('p.ExtStyle-note', '规则作用于当前楼层。用 :scope 选择外壳。'),
    ]);
  }

  layerKey() {
    let n = 1;
    const draft = this.page.appearanceDraft;
    const keys = new Set(draft.layers.map(layer => layer.key));
    while (keys.has('bg' + n) || Object.hasOwn(draft.assets, 'bg' + n) || draft.cssSource.includes('"bg' + n + '"')) n++;
    return 'bg' + n;
  }

  editImage(layer, part) {
    const page = this.page;
    app.modal.show(window.ExtShowcases.ImagePicker, {
      title: '选择背景图片',
      upload: true,
      onpick: id => {
        if (page.removed || page.themeEditor !== this) return;
        const document = this.document;
        if (!document) return;
        const key = layer?.key ?? this.layerKey();
        const style = { 'background-image': `var(--theme-asset-${key})` };
        if (!layer) Object.assign(style, { 'background-size': 'cover', 'background-position': 'center', 'background-repeat': 'no-repeat' });
        const cssSource = document.set(this.context(this.sourceTools.layerSelector(key), { device: 'base', mode: 'all', state: '' }), style);
        const assets = { ...page.appearanceDraft.assets, [key]: id };
        const layers = layer ? page.appearanceDraft.layers : [...page.appearanceDraft.layers, { part, key }];
        this.commit({ cssSource, assets, layers });
        this.selectedLayer = key;
        m.redraw();
      },
    }, !!page.attrs.onPublish);
  }

  addLayer(part, kind) {
    if (kind === 'image') { this.editImage(undefined, part); return; }
    const key = this.layerKey();
    const style = kind === 'gradient' ? { 'background-image': gradientPresets[0] } : { 'background-color': '#ffffff4d' };
    const cssSource = this.document.set(this.context(this.sourceTools.layerSelector(key), { device: 'base', mode: 'all', state: '' }), style);
    this.commit({ cssSource, layers: [...this.page.appearanceDraft.layers, { part, key }] });
    this.selectedLayer = key;
  }

  removeLayer(layer) {
    const draft = this.page.appearanceDraft;
    const cssSource = this.document.removeLayer(layer.key);
    const layers = draft.layers.filter(row => row.key !== layer.key);
    const assets = { ...draft.assets };
    if (!cssSource.includes('--theme-asset-' + layer.key)) delete assets[layer.key];
    this.commit({ cssSource, layers, assets });
  }

  moveLayer(layer, sibling) {
    if (!sibling) return;
    const layers = this.page.appearanceDraft.layers.slice();
    const index = layers.indexOf(layer);
    const other = layers.indexOf(sibling);
    [layers[other], layers[index]] = [layers[index], layers[other]];
    this.commit({ layers });
  }

  layersView(part) {
    const page = this.page;
    const draft = page.appearanceDraft;
    const layers = draft.layers.filter(layer => layer.part === part);
    const full = draft.layers.length >= 16;
    return m('section.ExtStyle-setup.ExtStyle-layers', [
      m('h3', '背景图层'),
      m('.ExtStyle-actions', [
        this.button('图片', () => this.addLayer(part, 'image'), full || Object.keys(draft.assets).length >= 24),
        this.button('纯色', () => this.addLayer(part, 'color'), full),
        this.button('渐变', () => this.addLayer(part, 'gradient'), full),
      ]),
      m('.ExtStyle-layerList', layers.map((layer, index) => this.layerRow(layer, layers[index - 1], layers[index + 1]))),
    ]);
  }

  layerRow(layer, behind, ahead) {
    const draft = this.page.appearanceDraft;
    const key = layer.key;
    const image = Object.hasOwn(draft.assets, key);
    const context = this.context(this.sourceTools.layerSelector(key));
    const { styles } = this.document.style(context);
    const base = this.context(this.sourceTools.layerSelector(key), { device: 'base', mode: 'all', state: '' });
    const imageValue = styles.get('background-image')?.value ?? this.document.style(base).styles.get('background-image')?.value;
    const hasImage = image || (imageValue && imageValue !== 'none');
    const position = styles.get('background-position')?.value ?? 'center';
    const plainPosition = position.replace(/\s*!\s*important$/i, '');
    const focus = plainPosition === '50% 50%' ? 'center' : plainPosition;
    const thumbnail = image ? m('img.ExtStyle-layerThumb', {
      alt: '', loading: 'lazy', src: app.forum.attribute('apiUrl') + '/ext/attachments/images/' + draft.assets[key],
    }) : null;
    const tools = this.tool;
    return m('details.ExtStyle-layerRow', {
      key, open: this.selectedLayer === key,
      ontoggle: event => {
        event.redraw = false;
        if (event.currentTarget.open) this.selectedLayer = key;
        else if (this.selectedLayer === key) this.selectedLayer = '';
      },
    }, [
      m('summary', [thumbnail, m('span', (image ? '图片' : '色彩') + ' · ' + key)]),
      m('.ExtStyle-layerBody', [
        m('.ExtStyle-actions', [
          tools('下移一层', 'arrow-down', () => this.moveLayer(layer, behind), { disabled: !behind }),
          tools('上移一层', 'arrow-up', () => this.moveLayer(layer, ahead), { disabled: !ahead }),
          image ? this.button('更换图片', () => this.editImage(layer)) : null,
          tools('移除背景层', 'trash-alt', () => this.removeLayer(layer)),
        ]),
        this.fieldControl(context, styles, ['opacity', '图层透明度', 'range']),
        hasImage ? ['background-position', 'background-size', 'background-repeat'].map((property, index) =>
          this.fieldControl(context, styles, [property, ['位置', '尺寸', '平铺'][index],
            [[...positions.map(([value]) => value), '50% 25%'], ['auto', 'cover', 'contain', '100% 100%'],
              ['no-repeat', 'repeat', 'repeat-x', 'repeat-y']][index]])) : null,
        hasImage ? m('.ExtStyle-layerPosition', { role: 'group', 'aria-label': '图片位置预设' }, positions.map(([value, label]) =>
          m('button.Button[type=button]', {
            'aria-label': label, 'aria-pressed': String(value === focus), title: label,
            onclick: () => this.write(context, 'background-position', value + (/!\s*important$/i.test(position) ? ' !important' : '')),
          }, '·'))) : null,
        this.fieldControl(context, styles, ['background-color', '底色', 'color']),
        this.fieldControl(context, styles, ['background-image', '图片或渐变', gradientPresets]),
        this.fieldControl(context, styles, ['border-radius', '图层圆角']),
        this.fieldControl(context, styles, ['clip-path', '裁切', ['none', 'inset(8%)', 'circle(45%)']]),
      ]),
    ]);
  }

  paletteContext(mode) { return this.context(':scope', { device: 'base', mode, state: '' }); }

  paletteAdvice() {
    const page = this.page;
    if (!page.colors || !page.appearanceDraft.cssSource.includes('--ext-palette-')) return undefined;
    const style = page.surface?.computed(':scope[data-ext-style-kind="post"]');
    if (!style) return undefined;
    const read = name => style.getPropertyValue(name).trim();
    const colors = {};
    for (const role of Object.keys(page.paletteLabels)) {
      const value = read(`--ext-palette-${role}`);
      if (/^#[0-9a-f]{6}$/i.test(value)) colors[role] = value;
    }
    if (!colors.surface || !colors.header) return undefined;
    const mode = this.mode(page.theme);
    const [issue] = page.colors.conflicts({ [mode]: { colors } }, mode);
    if (issue) return { ...issue, mode };
    const heading = page.colors.conflicts({ [mode]: { colors: { heading: colors.heading, header: colors.surface } } }, mode)[0];
    return heading ? { ...heading, mode, background: 'surface' } : undefined;
  }

  async generateColors() {
    const page = this.page;
    if (!page.colors) await page.loadColors();
    if (page.removed || page.themeEditor !== this || !page.colors || !this.document) return;
    page.bases ??= page.colors.readBases();
    const colors = page.colors.generate(this.primary ?? page.bases.light.primary, page.bases, undefined, false);
    const base = page.appearanceDraft.cssSource;
    let source = base;
    for (const [mode] of describeModes) {
      const document = new this.sourceTools.ThemeStyleSource(source);
      const context = this.paletteContext(mode);
      const { styles } = document.style(context);
      const inherited = document.style(this.paletteContext('all')).styles;
      const changes = Object.fromEntries(Object.entries(colors[mode].colors).map(([role, value]) => [`--ext-palette-${role}`, value])
        .filter(([property]) => !styles.has(property) && !inherited.has(property)));
      source = document.set(context, changes);
    }
    this.generated = { base, cssSource: source, colors };
    m.redraw();
  }

  assetsView() {
    if (!this.document) return this.invalidSource();
    const page = this.page;
    const mode = this.paletteMode ?? this.mode(page.theme);
    const context = this.paletteContext(mode);
    const { styles } = this.document.style(context);
    const generated = this.generated;
    return m('.ExtStyle-assets', [
      m('section.ExtStyle-setup', [
        m('h2', '主题配色'),
        this.field('编辑配色', this.select(mode, describeModes, value => {
          this.paletteMode = value;
          page.show(value);
        })),
        m('.ExtStyle-actions', [
          this.field('生成主色', m('input', { type: 'color', value: this.primary ?? '#486e9b', onchange: event => {
            this.primary = event.target.value;
            this.generated = undefined;
          } })),
          this.button('预览新配色', () => this.generateColors()),
        ]),
        generated ? m('.ExtStyle-colorPreview', [
          ...describeModes.map(([key, label]) => m('.ExtStyle-colorPreviewRow', [
            m('span', label),
            ...Object.entries(generated.colors[key].colors).map(([role, value]) =>
              m('span', { className: 'ExtStyle-colorPreviewSwatch', style: { background: value }, title: page.paletteLabels[role] + ' ' + value })),
          ])),
          this.button('应用到未设置的颜色', () => {
            if (generated.base === page.appearanceDraft.cssSource) this.commit({ cssSource: generated.cssSource });
            this.generated = undefined;
          }),
        ]) : null,
        m('.ExtStyle-fieldGrid', Object.entries(page.paletteLabels).map(([key, label]) =>
          this.fieldControl(context, styles, [`--ext-palette-${key}`, label, 'color'], undefined, key))),
      ]),
    ]);
  }
}
