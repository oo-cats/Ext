export default function createStudio({
  POST_THEME, STYLE_PAGE_PATH, headSamples, postExamples, templates, homePalettes,
  field, select, icon, themes, themeSelect, mode, frameTarget, sample, loadEditor,
}) {
  const Modal = flarum.reg.get('core', 'common/components/Modal');
  const api = (path, method = 'GET', body) => app.request({
    url: app.forum.attribute('apiUrl') + '/ext/styles/' + path, method, body, background: true, errorHandler() {},
  });
  const button = (label, action, disabled = false, primary = false) =>
    m('button.Button', { className: primary ? 'Button--primary' : '', type: 'button', onclick: action, disabled }, label);
  const tool = (label, glyph, onclick, { disabled, pressed } = {}) => m('button.Button.ExtStyle-iconButton', {
    type: 'button', title: label, 'aria-label': label, 'aria-pressed': pressed === undefined ? undefined : String(pressed), onclick, disabled,
  }, icon(glyph));
  const targetChoice = target => target.assetUrl ? target.key + '@' + target.version : target.key;
  const sourceDocument = ({ cssSource, layers = [], assets = {} }) => ({ cssSource, layers, assets });

  function openDesign(design) {
    if (typeof design.cssSource !== 'string') return design;
    const variants = Object.fromEntries(Object.entries(design.variants ?? {})
      .map(([key, appearance]) => [key, sourceDocument(appearance)]));
    return { ...design, ...sourceDocument(design), variants };
  }

  const blank = (targetKey = 'showcase.frame') => targetKey === POST_THEME
    ? { name: '新帖子主题', targetKey, cssSource: '', layers: [], assets: {} }
    : { name: '新展柜样式', targetKey, rules: [], palette: null, imageId: null };
  const postPartGroups = [
    ['楼层外壳', id => ['post.frame', 'post.author', 'post.footer'].includes(id) || id.startsWith('post.author.')],
    ['正文排版', id => id === 'post.body' || id.startsWith('markdown.')],
    ['业务卡片', id => postPartExample(id) === 'cards'],
    ['回复与互动', id => id === 'post.action' || id.startsWith('post.action.') || id.startsWith('reply.')],
  ];
  function postPartExample(id) {
    if (id.startsWith('post.')) return undefined;
    if (id.startsWith('markdown.')) return 'layout';
    if (id.startsWith('reply.')) return 'branch';
    return 'cards';
  }
  const paintBinding = /^var\(--ext-showcase-(line|wash|stripes|dots)-(c[0-9a-f]{8})\)$/;
  const states = [['', '普通'], ['hover', '悬停'], ['focus-within', '焦点']];
  const devices = [['base', '桌面', 'desktop'], ['tablet', '平板', 'tablet-alt'], ['phone', '手机', 'mobile-alt']];
  const paletteLabels = {
    surface: '展柜底色', header: '标题栏底色',
    heading: '标题文字', text: '正文文字', muted: '次要文字', link: '链接', border: '边框',
  };
  const postPaletteLabels = { ...paletteLabels, surface: '正文底色', header: '作者栏底色' };
  function editableSample(style, theme, template, homePalette) {
    if (!style.showcaseTemplate?.assetUrl) return sample(style, theme, template, homePalette);
    const part = name => ({ 'data-style-part': name });
    const special = new Set(['frame', 'header', 'title', 'body', 'action']);
    return m('.ExtProfile.ExtShowcase-sample', { 'data-theme': theme === 'forum' ? undefined : theme },
      m('article.ExtProfile-card', { 'data-style-version': style.id, 'data-template': template, ...part('frame') }, [
        m('header.ExtProfile-cardHeader', part('header'), [m('h2', part('title'), style.showcaseTemplate.name), m('span', part('action'))]),
        m('.ExtProfile-cardBody', part('body'), [
          m('p', '选中部位编辑样式，再切到预览查看实际模板。'),
          ...Object.entries(style.showcaseTemplate.parts).filter(([key]) => !special.has(key)).map(([key, label]) =>
            m('.ExtStyle-templatePart', part(key), label)),
        ]),
      ]));
  }
  function declarationText(style) {
    return Object.entries(style).map(([key, value]) => key + ': ' + value + ';').join('\n');
  }

  function readDeclarations(text) {
    const result = Object.create(null);
    for (const match of text.matchAll(/[^;]+/g)) {
      const declaration = match[0].trim();
      if (!declaration) continue;
      const colon = declaration.indexOf(':');
      const key = colon < 0 ? '' : declaration.slice(0, colon).trim().toLowerCase();
      const value = declaration.slice(colon + 1).trim();
      if (!/^[-a-z]+$/.test(key) || !CSS.supports(key, value)) {
        const start = match.index + match[0].indexOf(declaration);
        const error = new Error(key ? '请检查 ' + key + ' 的属性名和取值。' : '请按「属性名: 值」填写 CSS 声明。');
        error.selection = [start, start + declaration.length];
        throw error;
      }
      result[key] = value;
    }
    return result;
  }

  function slot(rule) {
    return [rule.part, rule.device, rule.mode, rule.state].join('/');
  }

  const sourceFingerprints = new WeakMap();

  function sourceFingerprint(design) {
    if (!sourceFingerprints.has(design)) {
      const { cssSource, layers, assets } = design;
      sourceFingerprints.set(design, [cssSource, layers.map(({ key, part }) => [key, part]),
        Object.entries(assets).sort(([a], [b]) => a.localeCompare(b))]);
    }
    return sourceFingerprints.get(design);
  }

  function fingerprint(design) {
    if (typeof design.cssSource === 'string') {
      const { name, targetKey, variants } = design;
      return JSON.stringify([name, targetKey, sourceFingerprint(design), Object.keys(variants ?? {}).sort()
        .map(key => [key, sourceFingerprint(variants[key])])]);
    }
    // MySQL reorders the fields of JSON objects. The compiler already sorts declaration names.
    const rules = design.rules.map(rule => [slot(rule), Object.entries(rule.style).sort(([a], [b]) => a.localeCompare(b))]);
    rules.sort(([a], [b]) => a.localeCompare(b));
    return JSON.stringify({ ...design, rules });
  }

  function readScratch(key) {
    if (!key) return undefined;
    try { return JSON.parse(sessionStorage.getItem(key) ?? 'null') ?? undefined; }
    catch { return undefined; }
  }

  function writeScratch(key, value) {
    if (!key) return false;
    try {
      if (value === undefined) sessionStorage.removeItem(key);
      else sessionStorage.setItem(key, value);
      return true;
    } catch { return false; }
  }

  const Canvas = {
    oncreate({ dom, attrs }) { attrs.page.mount(dom); },
    onremove({ dom, attrs }) { attrs.page.unmount(dom); },
    view({ attrs: { page } }) {
      const stylePanel = page.panel === 'style';
      const sourcePanel = page.sourceTheme && page.panel === 'source' && !page.inheritedAppearance;
      const interactive = page.target.assetUrl && (page.previewOnly || page.panel === 'template');
      return m('.ExtStyle-editor', {
        className: page.previewOnly ? 'ExtStyle-editor--preview' : sourcePanel ? 'ExtStyle-editor--source' : '',
        'data-mobile-pane': page.mobilePane,
        inert: page.busy || undefined,
      }, [
        m('.ExtStyle-canvas', { hidden: !!interactive, 'aria-label': '样式画布' }),
        interactive ? m('.ExtStyle-canvas.ExtStyle-interactiveCanvas',
          page.preview ? sample({ ...page.preview, templateOptions: { ...page.preview.templateOptions, ...page.draft.templateOptions },
            previewWidth: page.previewDevice === 'phone' ? 'narrow' : page.previewDevice === 'tablet' ? 720 : 'full' },
          page.theme, page.draft.targetKey, page.homePalette) : m('p[role=status]', '正在加载模板预览…')) : null,
        m('aside.ExtStyle-sidebar', { hidden: page.previewOnly, 'aria-label': '样式设计面板' }, [
          page.inheritedAppearance ? page.inheritedAppearancePanel() : page.panelNav(),
          m('.ExtStyle-panel', { hidden: !stylePanel || page.inheritedAppearance }, [
            stylePanel && !page.inheritedAppearance ? page.ruleHeader() : null,
            !page.sourceTheme && !page.code && stylePanel ? page.colorBindings() : null,
            m('.ExtStyle-inspector', { hidden: page.code || page.sourceTheme, 'aria-label': 'GrapesJS 样式属性' }),
            page.sourceTheme ? (stylePanel && !page.inheritedAppearance ? page.themeEditor.inspect() : null)
              : page.code ? page.codePanel() : null,
          ]),
          sourcePanel ? page.themeEditor.sourceView() : null,
          page.panel === 'parts' && !page.inheritedAppearance ? page.partsPanel() : null,
          page.panel === 'template' ? page.templatePanel() : null,
          page.panel === 'assets' && !page.inheritedAppearance
            ? (page.sourceTheme ? page.themeEditor.assetsView() : page.assetsPanel()) : null,
          page.scopeKey && !page.inheritedAppearance ? m('.ExtStyle-appearanceReset',
            m('button.Button.Button--link[type=button]', { onclick: () => page.themeEditor.replace(null) }, '恢复通用外观')) : null,
        ]),
      ]);
    },
  };
  class DesignSettings extends Modal {
    oninit(vnode) {
      super.oninit(vnode);
      this.filters = { q: '', type: 'all', state: 'active' };
      this.rows = [];
      this.read();
      if (!this.attrs.page.attrs.onReturn) this.list();
    }
    read() {
      const page = this.attrs.page;
      this.name = page.draft.name;
      this.target = page.target;
      this.newDesign = false;
      this.error = '';
    }
    title() { return '款式设置'; }
    className() { return 'ExtStyle-designSettings'; }
    async list(cursor) {
      if (this.opening) return;
      const request = this.listRequest = {};
      this.listing = true;
      this.listError = false;
      try {
        const query = new URLSearchParams(this.filters);
        if (cursor) query.set('cursor', cursor);
        const { data, meta } = await api('designs?' + query);
        if (request !== this.listRequest) return;
        this.rows = cursor ? [...this.rows, ...data] : data;
        this.nextCursor = meta?.nextCursor;
      } catch { if (request === this.listRequest) this.listError = true; }
      finally {
        if (request === this.listRequest) this.listing = false;
        m.redraw();
      }
    }

    filter(name, value) {
      if (this.opening) return;
      this.filters[name] = value;
      this.rows = [];
      this.nextCursor = null;
      this.list();
    }
    async open(id) {
      const page = this.attrs.page;
      if (this.opening || !page.confirmSwitch()) return;
      const modal = app.modal.modal;
      this.opening = true;
      try {
        const { data } = await api('designs/' + id);
        if (app.modal.modal !== modal || page.removed) return;
        page.choose(data);
        this.hide();
      } catch {
        if (app.modal.modal === modal) app.alerts.show({ type: 'error' }, '款式草稿加载失败，请重试。');
      } finally {
        this.opening = false;
        m.redraw();
      }
    }

    async manage(row, action) {
      const page = this.attrs.page;
      if (this.opening || this.listing || (row.id === page.active?.id && page.dirty())) return;
      const deleting = action === 'delete';
      const archived = action === 'archive';
      if (deleting && !window.confirm('删除「' + row.design.name + '」的草稿？')) return;
      if (archived && !window.confirm('归档「' + row.design.name + '」？已关联商品可继续按原版本销售。')) return;
      this.opening = true;
      try {
        const { data } = deleting
          ? await api('designs/' + row.id, 'DELETE', { revision: row.revision })
          : await api('designs/' + row.id + '/archive', 'PUT', { revision: row.revision, archived });
        if (page.active?.id === row.id) {
          if (deleting) writeScratch(page.recoveryKey());
          page.choose(data ?? undefined, action === 'restore');
          this.read();
        }
        this.rows = this.rows.filter(item => item.id !== row.id);
        app.alerts.show({ type: 'success' }, deleting ? '草稿已删除。' : archived ? '款式已归档。' : '款式已恢复。');
      } catch (error) {
        const code = error.response?.errors?.[0]?.code;
        const message = { style_in_use: '有商品引用此草稿。解除商品引用后即可删除。', style_published: '已发布的款式可以归档。',
          style_revision_conflict: '款式已有更新，请刷新列表后重试。' }[code];
        app.alerts.show({ type: 'error' }, message ?? '操作失败，请重试。');
      } finally {
        this.opening = false;
        m.redraw();
      }
    }

    picker(page) {
      return m('.ExtStyle-setup', [
        m('form.ExtStyle-actions', { onsubmit: event => { event.preventDefault(); this.filter('q', this.query ?? ''); } }, [
          m('input.FormControl.ExtStyle-designSearch', { type: 'search', value: this.query ?? '', maxlength: 80,
            placeholder: '搜索名称或 #编号', 'aria-label': '搜索款式', disabled: this.opening,
            oninput: e => { this.query = e.target.value; } }),
          m('button.Button[type=submit]', { disabled: this.opening }, '搜索'),
        ]),
        m('.ExtStyle-designFilters', [
          field('类型', select(this.filters.type, [['all', '全部'], ['posts', '帖子主题'], ['showcase', '展柜样式']],
            value => this.filter('type', value), this.opening)),
          field('状态', select(this.filters.state, [['active', '未归档'], ['archived', '已归档']],
            value => this.filter('state', value), this.opening)),
        ]),
        this.rows.length ? m('ul.ExtStyle-designList', this.rows.map(row => {
          const busy = this.opening || this.listing || (row.id === page.active?.id && page.dirty());
          return m('li', { key: row.id }, [
            m('div.ExtStyle-designTitle', [m('strong', row.design.name),
              m('small', '#' + row.id + (row.publishedVersionId ? ' · 已发布' : ' · 草稿'))]),
            m('.ExtStyle-actions', [
              button(row.archived ? '查看' : '打开', () => this.open(row.id), this.opening),
              row.publishedVersionId && window.extOperations?.can('style.suspend')
                ? m(m.route.Link, { className: 'Button Button--link', href: window.extOperations.path('styles', row.publishedVersionId) }, '查看影响') : null,
              button(row.archived ? '恢复' : '归档', () => this.manage(row, row.archived ? 'restore' : 'archive'), busy),
              !row.publishedVersionId ? button('删除', () => this.manage(row, 'delete'), busy) : null,
            ]),
          ]);
        })) : !this.listing && !this.listError && !this.nextCursor ? m('p', '没有符合条件的款式。') : null,
        this.listing ? m('span[role=status]', '正在读取款式…') : null,
        this.listError ? button('重试读取款式', () => this.list(), this.opening) : null,
        this.nextCursor && !this.listing ? button('加载更多', () => this.list(this.nextCursor), this.opening) : null,
      ]);
    }

    content() {
      const page = this.attrs.page;
      const current = this.newDesign ? undefined : page.target;
      const targets = current && !page.availableTargets.includes(current)
        ? [...page.availableTargets, current] : page.availableTargets;
      return m('.Modal-body.ExtStyle-setup', [
        !page.attrs.onReturn ? this.picker(page) : page.active ? m('.ExtStyle-actions',
          button(page.active.archived ? '恢复款式' : '归档款式', () => this.manage(page.active, page.active.archived ? 'restore' : 'archive'),
            this.opening || page.dirty())) : null,
        !page.attrs.onReturn ? m('.ExtStyle-actions', [
          button('新建款式', () => {
            this.newDesign = true;
            const draft = blank(page.attrs.targetKey);
            this.name = draft.name;
            this.target = page.availableTargets.find(target => target.key === draft.targetKey);
          }, this.newDesign || this.opening),
        ]) : null,
        page.active?.archived && !this.newDesign ? m('p', '已归档。恢复后即可编辑并发布。') : [
          field('款式名称', m('input.FormControl', { value: this.name, maxlength: 80, oninput: e => { this.name = e.target.value; } })),
          page.attrs.targetKey ? null : field('适用模板', select(this.target ? targetChoice(this.target) : '', [
            ...(!this.target ? [['', '选择可用模板']] : []),
            ...targets.map(target => [targetChoice(target), target.name
              + (target.assetUrl ? ' · 契约 ' + target.version : '') + (target.archived ? ' · 已归档' : '')]),
          ], value => { this.target = targets.find(target => targetChoice(target) === value); })),
        ],
        this.error ? m('p[role=alert]', this.error) : null,
        m('.ExtStyle-actions', [
          page.attrs.onReturn ? m('a.Button', {
            href: app.forum.attribute('baseUrl') + STYLE_PAGE_PATH, target: '_blank', rel: 'noopener',
            'aria-label': '管理全部款式，在新标签页打开',
          }, '管理全部款式') : null,
          button('取消', () => this.hide()),
          button('应用设置', () => {
            const name = this.name.trim();
            if (!name) { this.error = '请填写款式名称。'; return; }
            if (this.newDesign) {
              if (!page.confirmSwitch()) return;
              page.choose(undefined);
            }
            if (!page.configure(name, this.target)) return;
            this.hide();
          }, this.opening || !this.target || page.active?.archived && !this.newDesign, true),
        ]),
      ]);
    }
  }

  class Studio {
    oninit({ attrs }) {
      this.attrs = attrs;
      attrs.onReady?.(this);
      this.actor = app.session.user?.id();
      this.theme = 'forum';
      this.previewDevice = matchMedia('(max-width: 760px)').matches ? 'phone' : 'base';
      this.panel = 'style';
      this.previewOnly = false;
      this.generation = 0;
      this.targets = [];
      this.availableTargets = [];
      this.draft = blank(attrs.targetKey);
      this.unload = event => {
        if (this.dirty() && !this.writeRecovery()) { event.preventDefault(); event.returnValue = ''; }
      };
      if (app.forum.attribute('extCanDesignStyles')) {
        window.addEventListener('beforeunload', this.unload);
        this.load();
      }
    }

    async load() {
      this.error = '';
      try {
        const [targets, first, editor] = await Promise.all([api('targets'), this.initialDraft(), loadEditor()]);
        if (this.removed || this.actor !== app.session.user?.id()) return;
        if (first && this.attrs.targetKey && first.design.targetKey !== this.attrs.targetKey) {
          throw new Error('款式目标不匹配');
        }
        this.createCanvas = editor.createCanvas;
        this.ThemeEditor = editor.ThemeEditor;
        this.themeSource = editor.source;
        this.editorConfig = targets.meta;
        this.postThemeTypes = new Map((targets.meta.postThemeTypes ?? [])
          .map(({ typeKey, label }) => [typeKey, label + '首帖']));
        this.targets = [...targets.data, ...(targets.meta.showcaseTemplateVersions ?? [])];
        const available = new Map();
        for (const target of this.targets) {
          if (!target.archived && !available.has(target.key)) available.set(target.key, target);
        }
        this.availableTargets = [...available.values()];
        this.choose(first);
      } catch { this.error = '样式工作台加载失败，请重试。'; }
      finally { m.redraw(); }
    }

    async initialDraft() {
      let id = this.attrs.designId;
      if (!this.attrs.onReturn && !id) {
        const selected = readScratch(this.scratchKey('selection'));
        if (selected) id = selected.id;
        else id = (await api('designs?limit=1')).data[0]?.id;
      }
      if (!id) return undefined;
      try { return (await api('designs/' + id)).data; }
      catch (error) {
        if (this.attrs.onReturn || error.status !== 404) throw error;
        return undefined;
      }
    }

    scratchKey(key) { return this.actor ? 'ext.styles.scratch:' + this.actor + ':' + key : undefined; }
    recoveryKey() {
      return this.scratchKey(this.active ? 'design:' + this.active.id : 'new:' + (this.attrs.recoveryKey ?? this.attrs.targetKey ?? 'standalone'));
    }

    recoveryEntry() {
      const pending = this.sourceDraft === undefined ? undefined
        : { text: this.sourceDraft, selection: this.sourceSelection, part: this.part, device: this.device,
            ruleMode: this.ruleMode, ruleState: this.ruleState };
      return { design: this.payload(), revision: this.active?.revision ?? null, pending };
    }

    writeRecovery() {
      clearTimeout(this.recoveryTimer);
      this.recoveryTimer = undefined;
      if (!this.loaded || this.actor !== app.session.user?.id() || this.recoveryConflict) return false;
      const key = this.recoveryKey();
      const dirty = this.dirty();
      if (!dirty && !this.recoveryStored) return true;
      const entry = dirty ? this.recoveryEntry() : undefined;
      const value = entry ? JSON.stringify(entry) : undefined;
      if (dirty && this.recoverySnapshot?.key === key && this.recoverySnapshot.value === value) return true;
      if (!writeScratch(key, value)) return false;
      this.recoverySnapshot = dirty ? { key, value } : undefined;
      this.recoveryStored = dirty;
      return true;
    }

    onupdate() {
      if (this.loaded && !this.recoveryConflict && (this.needsRecovery || this.recoveryStored) && this.recoveryTimer === undefined) {
        this.recoveryTimer = setTimeout(() => this.writeRecovery(), 300);
      }
    }

    onbeforeremove() { this.writeRecovery(); }

    restore(entry) {
      this.draft = openDesign(entry.design);
      this.resetCanvas();
      if (entry.pending && !this.sourceTheme) {
        const { text, selection, part, device, ruleMode, ruleState } = entry.pending;
        Object.assign(this, { part, device, ruleMode, ruleState, sourceDraft: text, sourceSelection: selection });
        this.revealSource();
      }
      this.message = '已恢复本标签页的编辑。';
    }

    resolveRecovery(copy) {
      const entry = this.recoveryConflict;
      if (!entry) return;
      const oldKey = this.recoveryKey();
      this.recoveryConflict = undefined;
      if (!copy) {
        writeScratch(oldKey);
        return;
      }
      this.choose(undefined, false);
      this.restore(entry);
      this.message = '已恢复为新款式草稿。';
      if (this.writeRecovery()) writeScratch(oldKey);
    }

    get target() {
      const { targetKey, targetVersion } = this.draft;
      return this.targets.find(target => target.key === targetKey
        && (!target.assetUrl || !targetVersion || target.version === targetVersion));
    }
    get sourceTheme() { return typeof this.draft.cssSource === 'string'; }
    get appearanceDraft() { return this.scopeKey && !this.inheritedAppearance ? this.draft.variants[this.scopeKey] : this.draft; }
    get inheritedAppearance() { return !!this.scopeKey && !Object.hasOwn(this.draft.variants, this.scopeKey); }
    get previewScope() { return this.inheritedAppearance ? '' : this.scopeKey; }
    get hasHeadSample() { return this.postThemeTypes.has(this.scopeKey) && headSamples.has(this.scopeKey); }
    get previewHead() { return this.template === 'head' && this.hasHeadSample ? this.scopeKey : undefined; }
    get parts() { return this.sourceTheme ? this.target.sourceParts : this.target.parts; }
    get spec() { return { part: this.part, device: this.device, mode: this.ruleMode, state: this.ruleState }; }
    get appearance() {
      const targetKey = this.draft.targetKey;
      return { targetKey, template: frameTarget(targetKey) || targetKey === POST_THEME ? this.template : targetKey,
        theme: this.theme, palette: this.draft.palette, colorOptions: this.draft.colorOptions,
        followPalette: this.draft.followPalette, homePalette: this.homePalette,
        ...(this.target?.assetUrl ? { showcaseTemplate: this.target } : {}),
        ...(this.sourceTheme ? { targetVersion: 2, layers: this.appearanceDraft.layers, documentType: this.previewHead } : {}) };
    }

    payload() {
      if (this.sourceTheme) {
        const { name, targetKey, variants } = this.draft;
        return { name, targetKey, ...sourceDocument(this.draft), ...(Object.keys(variants).length ? { variants } : {}) };
      }
      return { ...this.draft, rules: this.surface?.snapshot() ?? this.draft.rules };
    }

    previewPayload() {
      return this.sourceTheme
        ? { name: this.draft.name, targetKey: this.draft.targetKey, ...sourceDocument(this.appearanceDraft) }
        : this.payload();
    }

    dirty() {
      if (this.sourceDraft !== undefined) return true;
      if (this.saved === undefined) return false;
      if (this.sourceTheme) {
        if (this.sourceDraftChecked !== this.draft) {
          this.sourceDraftChecked = this.draft;
          this.sourceDraftKey = fingerprint(this.draft);
        }
        return this.sourceDraftKey !== this.saved;
      }
      return fingerprint(this.payload()) !== this.saved;
    }

    choose(row, restore = true) {
      this.active = row;
      this.loaded = true;
      this.recoveryConflict = undefined;
      this.recoverySnapshot = undefined;
      this.draft = openDesign(row ? structuredClone(row.design) : {
        ...blank(this.attrs.targetKey),
        ...(this.attrs.targetVersion ? { targetVersion: this.attrs.targetVersion } : {}),
        ...(this.attrs.name ? { name: this.attrs.name } : {}),
      });
      this.saved = fingerprint(this.draft);
      this.resetCanvas();
      if (!this.attrs.onReturn) writeScratch(this.scratchKey('selection'), JSON.stringify({ id: row?.id ?? null }));
      const entry = restore && !row?.archived && readScratch(this.recoveryKey());
      this.recoveryStored = !!entry;
      if (entry?.design && (entry.design.targetKey === this.draft.targetKey || !this.active && !this.attrs.targetKey)) {
        if (entry.revision === (this.active?.revision ?? null)) this.restore(entry);
        else this.recoveryConflict = entry;
      }
      if (this.draft.palette) this.loadColors();
    }

    confirmSwitch() { return !this.dirty() || this.writeRecovery() || window.confirm('本标签页无法暂存。放弃尚未保存的样式修改？'); }

    configure(name, target) {
      const targetKey = target.key;
      const contract = target.assetUrl ? { targetVersion: target.version } : {};
      if (this.attrs.targetKey && targetKey !== this.attrs.targetKey) return false;
      if (target === this.target) {
        this.draft = { ...this.draft, name, ...contract };
        this.schedulePreview();
        return true;
      }
      const design = this.payload();
      if ((this.sourceDraft !== undefined || design.rules?.length || design.cssSource?.trim()
        || design.layers?.length || Object.keys(design.variants ?? {}).length || Object.keys(design.templateOptions ?? {}).length)
        && !window.confirm('切换适用模板会清空当前样式规则和模板参数。继续切换？')) return false;
      this.draft = this.sourceTheme || targetKey === POST_THEME
        ? openDesign({ ...blank(targetKey), name })
        : { ...this.draft, name, targetKey, rules: [] };
      delete this.draft.targetVersion;
      delete this.draft.templateOptions;
      Object.assign(this.draft, contract);
      this.resetCanvas();
      return true;
    }

    resetCanvas() {
      clearTimeout(this.timer);
      this.stamp = null;
      this.previewKey = undefined;
      this.preview = undefined;
      this.paintedSource = undefined;
      this.paletteWarning = undefined;
      this.paletteOpen = false;
      this.paletteFocus = undefined;
      this.previewRequests = new Map();
      this.previewCache = new Map();
      this.previewWanted = new Map();
      this.appearanceEditors = new Map();
      this.appearanceViews = new Map();
      this.scopeKey = '';
      this.generation++;
      this.surface = undefined;
      this.part = this.draft.targetKey === POST_THEME ? 'post.frame' : 'frame';
      this.device = 'base';
      this.ruleMode = 'all';
      this.ruleState = '';
      this.template = this.draft.targetKey === POST_THEME ? 'layout' : 'wiki.covers';
      this.homePalette = '';
      this.colorSectionOpen = false;
      this.colorOption = undefined;
      this.panel = this.target?.assetUrl ? 'template' : 'style';
      this.code = false;
      this.scopeOpen = false;
      this.previewSettingsOpen = false;
      this.assetsOpen = false;
      this.previewOnly = !!this.active?.archived;
      this.mobilePane = 'canvas';
      this.error = this.message = this.previewError = '';
      this.clearSource();
      this.themeEditor = this.sourceTheme ? this.editorForAppearance('') : undefined;
    }

    editorForAppearance(key) {
      if (!this.appearanceEditors.has(key)) {
        this.appearanceEditors.set(key, new this.ThemeEditor(this, { button, field, mode, select, tool }, this.themeSource));
      }
      return this.appearanceEditors.get(key);
    }

    switchAppearance(key) {
      if (key === this.scopeKey || (key && !this.postThemeTypes.has(key) && !Object.hasOwn(this.draft.variants, key))) return;
      const { template, part, device, ruleMode, ruleState, panel } = this;
      this.appearanceViews.set(this.scopeKey, { template, part, device, ruleMode, ruleState, panel });
      this.scopeKey = key;
      this.themeEditor = this.editorForAppearance(key);
      Object.assign(this, this.appearanceViews.get(key) ?? {
        template: this.hasHeadSample ? 'head' : 'layout',
        part: 'post.frame', device: 'base', ruleMode: 'all', ruleState: '', panel: 'style',
      });
      if (this.inheritedAppearance) this.mobilePane = 'properties';
      this.error = this.message = '';
      this.refreshAppearance();
    }

    setAppearance(document) {
      if (this.scopeKey) {
        const variants = { ...this.draft.variants };
        if (document) variants[this.scopeKey] = document;
        else delete variants[this.scopeKey];
        this.draft = { ...this.draft, variants };
      } else {
        this.draft = { ...this.draft, ...document };
      }
    }

    refreshAppearance() {
      this.stamp = null;
      this.previewKey = this.preview = this.paintedSource = this.paletteWarning = undefined;
      this.previewError = '';
      clearTimeout(this.timer);
      const draft = this.previewPayload();
      const key = fingerprint(draft);
      const scope = this.previewScope;
      this.previewWanted.set(scope, key);
      const cached = this.cachedPreview(scope, key);
      if (!cached) this.surface?.paint(this.previewCache.get(scope)?.preview.css ?? '');
      this.show(this.theme);
      this.selectRule();
      this.surface?.showSelection(!this.previewOnly && !this.inheritedAppearance);
      if (cached) this.paintPreview(key, cached.preview, draft);
      else this.schedulePreview();
    }

    appearanceLabel(key) { return this.postThemeTypes.get(key) ?? `${key}（类型不可用）`; }

    appearancePicker() {
      if (!this.sourceTheme) return null;
      const types = new Set([...this.postThemeTypes.keys(), ...Object.keys(this.draft.variants)]);
      if (this.scopeKey) types.add(this.scopeKey);
      if (!types.size) return null;
      const choices = [...types].map(key => [key, this.appearanceLabel(key)]);
      return m('.ExtStyle-appearancePicker', [
        field('编辑外观', select(this.scopeKey, [['', '通用楼层'], ...choices], key => this.switchAppearance(key))),
        this.scopeKey && !this.hasHeadSample ? m('small.ExtStyle-note', '通用样例') : null,
      ]);
    }

    inheritedAppearancePanel() {
      if (!this.postThemeTypes.has(this.scopeKey)) {
        return m('section.ExtStyle-setup.ExtStyle-assets', [
          m('h2', '已移除不可用类型的外观'),
          m('p.ExtStyle-note', '如需恢复这份草稿，可点“撤销”。'),
        ]);
      }
      return m('section.ExtStyle-setup.ExtStyle-assets', [
        m('h2', '正在使用通用外观'),
        m('.ExtStyle-actions', [
          button('复制通用外观', () => this.themeEditor.replace(structuredClone(sourceDocument(this.draft))), false, true),
          button('从站点外观开始', () => this.themeEditor.replace({ cssSource: '', layers: [], assets: {} })),
        ]),
      ]);
    }

    mount(dom) {
      try {
        const target = this.target;
        const surface = this.createCanvas(dom.querySelector('.ExtStyle-canvas'), dom.querySelector('.ExtStyle-inspector'), {
          ...this.editorConfig, parts: this.parts, properties: target.properties, fields: target.fields, sample: editableSample,
          rules: this.draft.rules, appearance: this.appearance, sourceTheme: this.sourceTheme,
          onPart: part => { this.pickPart(part); m.redraw(); },
          onChange: () => { if (!this.sourceTheme) { this.schedulePreview(); m.redraw(); } },
        });
        dom.extStyleSurface = surface;
        this.surface = surface;
        surface.device(this.previewDevice);
        this.selectRule();
        surface.showSelection(!this.previewOnly && !this.inheritedAppearance);
        this.schedulePreview();
      } catch {
        this.error = 'GrapesJS 画布无法打开。';
      }
    }

    unmount(dom) {
      const surface = dom.extStyleSurface;
      surface?.destroy();
      if (this.surface === surface) this.surface = undefined;
    }

    onremove() {
      clearTimeout(this.timer);
      clearTimeout(this.recoveryTimer);
      this.stamp = null;
      this.removed = true;
      window.removeEventListener('beforeunload', this.unload);
    }

    selectRule() {
      this.surface?.select(this.spec);
    }

    changeRule(values) {
      if (Object.entries(values).every(([key, value]) => this[key] === value)) return true;
      if (this.sourceDraft !== undefined && !window.confirm('放弃尚未应用的 CSS？')) return false;
      this.clearSource();
      Object.assign(this, values);
      this.selectRule();
      return true;
    }

    pickPart(part) {
      if (this.inheritedAppearance || !this.changeRule({ part })) return;
      if (this.draft.targetKey === POST_THEME && !this.previewHead) {
        const example = postPartExample(part);
        if (example && example !== this.template) this.show(this.theme, example);
      }
      this.mobilePane = 'properties';
      this.panel = 'style';
    }

    openSource() {
      this.panel = 'source';
      this.mobilePane = 'properties';
    }

    setPreviewDevice(device) {
      this.previewDevice = device;
      this.surface?.device(device);
    }

    togglePreview() {
      this.previewOnly = !this.previewOnly;
      this.surface?.showSelection(!this.previewOnly && !this.inheritedAppearance);
    }

    show(theme, template = this.template) {
      this.theme = theme;
      this.template = template;
      this.surface?.show(this.appearance);
    }

    showPostExample(example) {
      const current = postPartExample(this.part);
      if (current && current !== example && !this.changeRule({ part: 'post.frame' })) return;
      this.show(this.theme, example);
    }

    cachedPreview(scope, key) {
      const local = this.previewCache.get(scope);
      if (local?.key === key) return local;
      const shared = this.previewCache.get('');
      return shared?.key === key ? shared : undefined;
    }

    requestPreview(draft, key) {
      const scope = this.previewScope;
      const requests = this.previewRequests;
      const cache = this.previewCache;
      const wanted = this.previewWanted;
      wanted.set(scope, key);
      const cached = this.cachedPreview(scope, key);
      if (cached) return Promise.resolve(cached.preview);
      let request = requests.get(key);
      if (!request) {
        request = api('preview', 'POST', draft).then(({ data }) => data).finally(() => requests.delete(key));
        requests.set(key, request);
      }
      return request.then(preview => {
        if (wanted.get(scope) === key) cache.set(scope, { key, preview });
        return preview;
      });
    }

    paintPreview(key, preview, draft) {
      this.previewCache.set(this.previewScope, { key, preview });
      this.previewKey = key;
      this.preview = preview;
      this.paintedSource = draft.cssSource;
      const warning = preview.contrastWarning;
      this.paletteWarning = warning ? { key: this.paletteKey(draft), warning } : undefined;
      this.previewError = '';
      this.surface?.paint(preview.css);
      if (this.sourceTheme && draft.cssSource.includes('--ext-palette-') && !this.colors && !this.loadingColors) {
        this.loadingColors = this.loadColors().finally(() => { this.loadingColors = undefined; });
      }
    }

    get contrastWarning() {
      if (this.inheritedAppearance) return undefined;
      if (this.sourceTheme && this.appearanceDraft.cssSource === this.paintedSource && this.paintedSource?.includes('--ext-palette-')) {
        return this.themeEditor?.paletteAdvice();
      }
      return this.paletteWarning?.key === this.paletteKey(this.appearanceDraft) ? this.paletteWarning.warning : undefined;
    }

    paletteKey(draft) { return this.sourceTheme ? draft.cssSource : JSON.stringify(draft.palette); }

    contrastMessage({ mode, role, background, ratio }) {
      const measurement = ratio >= 4.495 ? '低于 4.5∶1' : '为 ' + ratio.toFixed(2) + '∶1';
      return (mode === 'light' ? '白天' : '黑夜') + ' · ' + this.paletteLabels[role] + '与' + this.paletteLabels[background]
        + '对比度' + measurement + '。为便于阅读，建议至少达到 4.5∶1。';
    }

    get paletteLabels() { return this.draft.targetKey === POST_THEME ? postPaletteLabels : paletteLabels; }

    reviewPalette(issue) {
      this.panel = 'assets';
      this.mobilePane = 'properties';
      this.paletteOpen = true;
      this.paletteFocus = issue.role;
      this.previewOnly = false;
      if (this.sourceTheme) this.themeEditor.paletteMode = issue.mode;
      this.surface?.showSelection(true);
      this.show(issue.mode);
    }

    focusPaletteField({ dom }) {
      if (dom.dataset.styleColorRole !== this.paletteFocus) return;
      this.paletteFocus = undefined;
      dom.focus();
    }

    schedulePreview() {
      clearTimeout(this.timer);
      const stamp = this.stamp = {};
      this.timer = setTimeout(async () => {
        const draft = this.sourceTheme ? this.previewPayload() : structuredClone(this.payload());
        const key = fingerprint(draft);
        this.previewWanted.set(this.previewScope, key);
        if (key === this.previewKey) {
          if (this.previewError) {
            this.previewError = '';
            m.redraw();
          }
          return;
        }
        try {
          const preview = await this.requestPreview(draft, key);
          if (stamp === this.stamp) this.paintPreview(key, preview, draft);
        } catch (error) {
          if (stamp === this.stamp) this.previewError = this.describe(error);
        } finally {
          if (stamp === this.stamp) m.redraw();
        }
      }, 120);
    }

    describe(error) {
      const details = error.response?.errors?.[0];
      const property = details?.source?.pointer?.split('/').at(-1);
      const variant = details?.meta?.variant;
      const description = ({
        style_declaration_invalid: '该 CSS 值超出可用范围。' + (property ? ' 属性：' + property : ''),
        style_property_invalid: '这个属性暂不可用。' + (property ? ' 属性：' + property : ''),
        style_color_binding_invalid: '配色项只可绑定到工作台列出的部位和属性。',
        style_color_duplicate: '每个配色项需要一个不同的名称。',
        style_sheet_too_large: '样式规则超出大小限制。',
        style_source_invalid: (details?.meta?.line ? 'CSS 第 ' + details.meta.line + ' 行 · ' : 'CSS · ')
          + (details?.meta?.message ?? '请检查源码的语法与资源。'),
        style_revision_conflict: '另一处已更新此款式。请先保留修改，再重新进入工作台。',
        style_image_publication_required: '请确认该背景图可随主题公开。',
      }[details?.code] ?? '操作失败，请检查设置后重试。');
      return variant ? `${this.appearanceLabel(variant)} · ${description}` : description;
    }

    clearSource() {
      this.sourceDraft = this.sourceSelection = this.sourceError = undefined;
      this.focusSource = false;
    }

    revealSource() {
      if (this.previewOnly) this.togglePreview();
      if (this.device !== 'base' && this.previewDevice !== this.device) this.setPreviewDevice(this.device);
      if (this.ruleMode !== 'all' && this.theme !== this.ruleMode) this.show(this.ruleMode);
      this.panel = 'style';
      this.mobilePane = 'properties';
      this.code = this.focusSource = true;
    }

    async applySource() {
      if (this.busy || !this.surface || this.sourceDraft === undefined || this.recoveryConflict) return;
      const surface = this.surface;
      const spec = this.spec;
      const text = this.sourceDraft;
      let style;
      try { style = readDeclarations(text); }
      catch (error) {
        this.sourceError = error.message;
        this.sourceSelection = error.selection;
        this.revealSource();
        return;
      }

      clearTimeout(this.timer);
      this.stamp = null;
      this.busy = '正在应用 CSS…';
      this.error = '';
      this.sourceError = undefined;
      const current = () => !this.removed && this.actor === app.session.user?.id()
        && surface === this.surface && this.sourceDraft === text && slot(this.spec) === slot(spec);
      try {
        const draft = structuredClone(this.payload());
        const rules = draft.rules.filter(rule => slot(rule) !== slot(spec));
        if (Object.keys(style).length) rules.push({ ...spec, style });
        draft.rules = rules;
        const key = fingerprint(draft);
        const preview = key === this.previewKey ? this.preview : await this.requestPreview(draft, key);
        if (!current()) return;
        surface.setStyle(spec, style);
        this.paintPreview(key, preview, draft);
        this.clearSource();
      } catch (error) {
        if (current()) window.ExtCommunity.notifyError(this.describe(error));
      }
      finally { this.busy = false; m.redraw(); }
    }

    publicationAssets() {
      const images = new Map();
      if (this.draft.targetKey !== POST_THEME) return images;
      if (this.draft.imageId) return images.set(this.draft.imageId, ['背景图片']);
      for (const [type, appearance] of [['', this.draft], ...Object.entries(this.draft.variants ?? {})]) {
        const label = type ? this.appearanceLabel(type) : '通用楼层';
        for (const [name, id] of Object.entries(appearance.assets ?? {})) {
          if (!images.has(id)) images.set(id, []);
          images.get(id).push(label + ' · ' + name);
        }
      }
      return images;
    }

    openHistory() {
      const id = this.active.id;
      const draftPath = '/styles/designs/' + id;
      window.ExtCommunity.openOwnerHistory({
        path: draftPath + '/history', draftPath,
        current: () => !this.removed && this.active?.id === id && this.actor === app.session.user?.id() && !this.busy,
        revision: () => this.active.revision, dirty: () => this.dirty() || !!this.recoveryConflict,
        applyDraft: data => {
          writeScratch(this.recoveryKey());
          this.choose(data, false);
          this.attrs.onSave?.(data);
        },
      }, !!this.attrs.onPublish);
    }

    async save(publish, thenReturn = false) {
      if (this.busy || this.active?.archived || this.recoveryConflict || this.sourceDraft !== undefined) return;
      const draft = structuredClone(this.payload());
      const key = fingerprint(draft);
      const publishImage = publish && this.publicationAssets().size > 0;
      this.busy = publish ? '正在发布…' : '正在保存草稿…';
      this.error = this.message = '';
      let savedDraft = false;
      try {
        if (key !== this.saved || !this.active) {
          const oldKey = this.recoveryKey();
          const { data } = await api(this.active ? 'designs/' + this.active.id : 'designs', this.active ? 'PATCH' : 'POST',
            { ...draft, ...(this.active ? { revision: this.active.revision } : {}) });
          if (this.removed || this.actor !== app.session.user?.id()) return;
          this.active = data;
          this.saved = key;
          savedDraft = true;
          if (!this.attrs.onReturn) writeScratch(this.scratchKey('selection'), JSON.stringify({ id: data.id }));
          if (oldKey !== this.recoveryKey()) writeScratch(oldKey);
          this.writeRecovery();
          this.attrs.onSave?.(data);
        }
        if (publish) {
          if (this.dirty()) {
            app.alerts.show({ type: 'error' }, '草稿已保存。编辑器中还有新的修改，请确认后再次发布。');
            return;
          }
          const result = await api('designs/' + this.active.id + '/publications', 'POST',
            { revision: this.active.revision, ...(publishImage ? { publishImage: true } : {}) });
          if (this.removed || this.actor !== app.session.user?.id()) return;
          this.active.publishedVersionId = result.data.id;
          this.message = '已发布 · 版本 #' + result.data.id;
          app.alerts.show({ type: 'success' }, '样式已发布。');
          this.attrs.onPublish?.(result.data);
        } else {
          this.message = '草稿已保存。';
          app.alerts.show({ type: 'success' }, '草稿已保存。');
          if (thenReturn && !this.dirty()) this.attrs.onSavedReturn?.();
        }
      } catch (error) {
        const action = publish ? '发布失败。' : '保存草稿失败。';
        app.alerts.show({ type: 'error' }, action + (savedDraft ? '草稿已保存。' : '') + this.describe(error));
        if (error.response?.errors?.[0]?.code === 'style_revision_conflict' && this.active) {
          this.writeRecovery();
          const entry = structuredClone(this.recoveryEntry());
          try {
            const { data } = await api('designs/' + this.active.id);
            if (!this.removed && this.actor === app.session.user?.id()) {
              this.choose(data, false);
              this.recoveryConflict = entry;
            }
          } catch { this.error = '未能读取服务器上的新版本。当前编辑仍然保留。'; }
        }
      }
      finally { this.busy = false; m.redraw(); }
    }

    async loadColors() {
      try { this.colors ??= await window.ExtShowcases.paletteTools(); }
      catch { this.error = '配色工具加载失败。'; }
      finally { m.redraw(); }
    }

    async palette(primary) {
      const draft = this.draft;
      if (!this.colors) await this.loadColors();
      if (draft !== this.draft || !this.colors) return;
      this.bases ??= this.colors.readBases();
      draft.palette = this.colors.generate(primary ?? this.bases.light.primary, this.bases, draft.palette, false);
      this.show(this.theme);
      this.schedulePreview();
      m.redraw();
    }

    paletteFields() {
      const palette = this.draft.palette;
      if (!palette) return button('生成明暗配色', () => this.palette());
      if (!this.colors) return button('加载配色工具', () => this.loadColors());
      const currentMode = mode(this.theme);
      const current = palette[currentMode];
      const focus = vnode => this.focusPaletteField(vnode);
      return [field('主色', m('input', { type: 'color', value: palette.primary, onchange: e => this.palette(e.target.value) })),
        m('details', { open: this.paletteOpen, ontoggle: event => { this.paletteOpen = event.currentTarget.open; } },
          [m('summary', currentMode === 'light' ? '白天颜色' : '黑夜颜色'), ...Object.entries(current.colors).map(([key, value]) =>
            m('.ExtProfile-colorRole', [field(this.paletteLabels[key], m('input', {
              type: 'color', value, 'data-style-color-role': key, oncreate: focus, onupdate: focus,
              onchange: e => {
                current.colors[key] = e.target.value;
                if (!current.locked.includes(key)) current.locked.push(key);
                this.palette(palette.primary);
              },
            })), current.locked.includes(key) ? button('恢复自动', () => {
              current.locked = current.locked.filter(name => name !== key);
              this.palette(palette.primary);
            }) : null]))]),
        button(this.draft.targetKey === POST_THEME ? '继承站点配色' : '继承展柜配色',
          () => { this.draft.palette = null; this.show(this.theme); this.schedulePreview(); }),
      ];
    }

    addColor(value) {
      const options = this.draft.colorOptions ??= [];
      const id = 'c' + crypto.randomUUID().slice(0, 8);
      const names = new Set(options.map(option => option.label));
      const label = ['强调色', '边饰色', '纹理色', '配色 4', '配色 5', '配色 6']
        .find(name => !names.has(name)) ?? '配色 ' + (options.length + 1);
      const palette = this.draft.palette;
      const current = /^#[0-9a-f]{6}$/i.test(value);
      const option = { id, label, light: current ? value : palette?.light.colors.link ?? '#386c9b',
        dark: current ? value : palette?.dark.colors.link ?? '#81acd3', followHome: true, editable: true };
      options.push(option);
      return option;
    }

    bindColor(property, effect, value) {
      if (!this.surface) return;
      const style = { ...this.surface.getStyle(this.spec) };
      if (!value) {
        delete style[property];
      } else {
        const option = value === 'new' ? this.addColor(style[property]) : null;
        style[property] = `var(--ext-showcase-${effect}-${option?.id ?? value})`;
        if (option) this.openColor(option.id);
      }
      this.surface.setStyle(this.spec, style);
      this.show(this.theme);
    }

    openColor(id) {
      this.colorOption = id;
      this.panel = 'assets';
    }

    colorBindings() {
      if (this.draft.targetKey === POST_THEME || !this.editorConfig.showcaseColors) return null;
      const { effects, limit } = this.editorConfig.showcaseColors;
      const options = this.draft.colorOptions ?? [];
      const style = this.surface?.getStyle(this.spec) ?? {};
      const fields = [['border-color', '边线', ['line']], ['background-color', '标题栏浅染', ['wash']],
        ['background-image', '纹理', ['stripes', 'dots']]];
      const rows = fields.filter(([, , kinds]) => effects[kinds[0]].parts.includes(this.part));
      if (!rows.length) return null;
      return m('details.ExtStyle-colorBindings', {
        open: this.colorSectionOpen, ontoggle: event => { event.redraw = false; this.colorSectionOpen = event.currentTarget.open; },
      }, [m('summary', '绑定配色项'), m('.ExtStyle-setup', rows.map(([property, label, kinds]) => {
        const binding = paintBinding.exec(style[property] ?? '');
        const id = binding?.[2] ?? '';
        const effect = binding?.[1] ?? kinds[0];
        const choices = [['', '常规样式'], ...options.map(option => [option.id, option.label]),
          ...(options.length < limit ? [['new', '新建可调颜色…']] : [])];
        return m('.ExtStyle-binding', { key: property }, [
          field(label, select(id, choices, value => this.bindColor(property, effect, value))),
          id && kinds.length > 1 ? field('纹理样式', select(effect, [['stripes', '细斜纹'], ['dots', '点纹']],
            value => this.bindColor(property, value, id))) : null,
          id ? button('设置此颜色', () => this.openColor(id)) : null,
        ]);
      }))]);
    }

    colorOptionFields() {
      const options = this.draft.colorOptions;
      if (!options?.length) return null;
      const usage = new Map();
      for (const rule of this.payload().rules) {
        for (const value of Object.values(rule.style)) {
          const id = paintBinding.exec(value)?.[2];
          if (id) usage.set(id, (usage.get(id) ?? 0) + 1);
        }
      }
      const flag = (label, option, key) => m('label.ExtStyle-colorFlag', [
        m('input', { type: 'checkbox', checked: option[key], onchange: e => { option[key] = e.target.checked; this.show(this.theme); } }), label,
      ]);
      return m('section.ExtStyle-setup', [m('h2', '可调颜色'), options.map(option => m('details.ExtStyle-colorOption', {
        key: option.id, open: this.colorOption === option.id, ontoggle: event => {
          event.redraw = false;
          if (event.currentTarget.open) this.colorOption = option.id;
          else if (this.colorOption === option.id) this.colorOption = undefined;
        },
      }, [
        m('summary', [m('span', option.label || '未命名颜色'), m('small', usage.has(option.id) ? `${usage.get(option.id)} 处绑定` : '待绑定')]),
        m('.ExtStyle-setup', [
          field('名称', m('input.FormControl', { maxlength: 24, value: option.label, oninput: e => { option.label = e.target.value; } })),
          m('.ExtStyle-colorPair', [['light', '白天原色'], ['dark', '黑夜原色']].map(([mode, label]) => field(label,
            m('input', { type: 'color', value: option[mode], onchange: e => { option[mode] = e.target.value; this.show(this.theme); } })))),
          flag('跟随主页主色', option, 'followHome'),
          flag('允许使用者调整', option, 'editable'),
          button('返回部位样式', () => { this.panel = 'style'; this.colorSectionOpen = true; }),
        ]),
      ]))]);
    }

    panelNav() {
      const choices = this.sourceTheme ? [['style', '部位与属性'], ['assets', '配色'], ['source', 'CSS 源码']]
        : [['style', '样式'], ['parts', '部位'], ['assets', '配色与素材']];
      if (this.target.assetUrl) choices.unshift(['template', '模板设置']);
      return m('nav.ExtStyle-panelNav', { 'aria-label': '设计工具' },
        choices.map(([id, name]) =>
          m('button.Button', { type: 'button', 'aria-pressed': String(this.panel === id), onclick: () => { this.panel = id; } }, name)));
    }

    templatePanel() {
      const schema = this.target.optionsSchema;
      const values = this.draft.templateOptions ?? {};
      const update = () => {
        this.draft.templateOptions = values;
        this.schedulePreview();
      };
      return m('.ExtStyle-setup', { onchange: update, oninput: update }, [
        window.ExtCommunity.schemaFields(schema, values),
        Object.keys(schema?.properties ?? {}).length ? null : m('p.ExtStyle-note', '此模板没有可调参数。'),
      ]);
    }

    ruleHeader() {
      const parts = this.parts;
      return m('.ExtStyle-ruleHeader', [
        m('.ExtStyle-ruleTitle', [
          this.sourceTheme ? this.partPicker() : m('h2', parts[this.part]),
          !this.sourceTheme ? tool('编辑 CSS', 'code', () => { this.code = !this.code; }, { pressed: this.code }) : null,
        ]),
        this.ruleScope(),
      ]);
    }

    ruleScope() {
      const ruleDevices = [['base', '全部尺寸'], ...devices.slice(1).map(([id, name]) => [id, name])];
      const ruleModes = [['all', '亮暗通用'], ...themes.slice(1)];
      const choices = (options, value) => options.find(([key]) => key === value)[1];
      const scope = [choices(ruleDevices, this.device), choices(ruleModes, this.ruleMode),
        choices(states, this.ruleState)].join(' · ');
      return m('details.ExtStyle-scope', { open: this.scopeOpen, ontoggle: event => { this.scopeOpen = event.currentTarget.open; } }, [
          m('summary', { 'aria-label': '规则范围' }, scope),
          m('.ExtStyle-scopeFields', [
            field('作用设备', select(this.device, ruleDevices, device => {
              if (this.changeRule({ device }) && device !== 'base') this.setPreviewDevice(device);
            })),
            field('作用配色', select(this.ruleMode, ruleModes, ruleMode => {
              if (this.changeRule({ ruleMode }) && ruleMode !== 'all') this.show(ruleMode);
            })),
            field('交互状态', select(this.ruleState, states, ruleState => this.changeRule({ ruleState }))),
            this.sourceTheme && (this.previewDevice !== 'base' || this.theme !== 'forum') ? button('按当前预览新增覆盖', () => {
              this.changeRule({ device: this.previewDevice, ruleMode: this.theme === 'forum' ? 'all' : this.theme });
            }) : null,
            this.ruleState === 'hover' ? m('p.ExtStyle-note', '将指针移到画布上的部位查看效果。') : null,
          ]),
      ]);
    }

    partPicker() {
      const visibleParts = this.surface?.visibleParts();
      const parts = Object.entries(this.parts).filter(([key]) => !visibleParts || visibleParts.has(key));
      return m('select.FormControl.ExtStyle-partPicker', {
        'aria-label': '编辑部位', value: this.part,
        onchange: event => { this.pickPart(event.target.value); },
      }, postPartGroups.flatMap(([label, matches]) => {
        const options = parts.filter(([key]) => matches(key)).map(([value, name]) => m('option', { value }, name));
        return options.length ? [m('optgroup', { label }, options)] : [];
      }));
    }

    partsPanel() {
      const parts = Object.entries(this.parts);
      const partList = entries => m('ul.ExtStyle-parts', entries.map(([id, name]) =>
        m('li', m('button.Button', {
          type: 'button', 'aria-current': this.part === id ? 'true' : undefined, onclick: () => this.pickPart(id),
        }, [icon(id === 'frame' || id === 'post.frame' ? 'vector-square' : 'layer-group'), m('span', name)]))));
      if (this.draft.targetKey !== POST_THEME) return partList(parts);
      return m('.ExtStyle-partGroups', postPartGroups.map(([title, matches]) =>
        m('section.ExtStyle-partGroup', [m('h3', title), partList(parts.filter(([id]) => matches(id)))])));
    }

    assetsPanel() {
      return m('.ExtStyle-assets', [
        this.colorOptionFields(),
        m('section.ExtStyle-setup', [m('h2', '配色'), this.paletteFields(),
          this.draft.palette && this.draft.colorOptions?.some(option => option.followHome) ? m('label.ExtStyle-colorFlag', [
            m('input', { type: 'checkbox', checked: this.draft.followPalette !== false, onchange: e => {
              if (e.target.checked) delete this.draft.followPalette;
              else this.draft.followPalette = false;
              this.show(this.theme);
            } }), '底色与正文也跟随主页',
          ]) : null,
        ]),
        m('section.ExtStyle-setup', [m('h2', this.draft.targetKey === POST_THEME ? '帖子背景图' : '外框图片'),
          this.draft.imageId ? m('img.ExtStyle-backgroundThumbnail', {
            alt: '当前外框图片', src: app.forum.attribute('apiUrl') + '/ext/attachments/images/' + this.draft.imageId,
          }) : null,
          m('.ExtStyle-actions', [
            button(this.draft.imageId ? '更换图片' : '从附件选择', () => window.ExtAttachmentEditor.pickImage(
              { title: '选择样式图片', upload: true, onpick: id => { this.draft.imageId = id; this.schedulePreview(); } }, !!this.attrs.onPublish)),
            this.draft.imageId ? button('移除图片', () => { this.draft.imageId = null; this.schedulePreview(); }) : null,
          ]),
        ]),
      ]);
    }

    codePanel() {
      const remember = ({ target }) => {
        this.sourceSelection = [target.selectionStart, target.selectionEnd, target.selectionDirection];
      };
      const focus = ({ dom }) => {
        if (!this.focusSource) return;
        this.focusSource = false;
        dom.focus();
        if (this.sourceSelection) dom.setSelectionRange(...this.sourceSelection);
      };
      return m('.ExtStyle-codePanel.ExtStyle-setup', [
        field('CSS 声明', m('textarea.FormControl', {
          rows: 9, maxlength: 12000, spellcheck: false,
          value: this.sourceDraft ?? declarationText(this.surface?.getStyle(this.spec) ?? {}),
          placeholder: 'border-radius: 12px;',
          'aria-invalid': this.sourceError ? 'true' : undefined,
          'aria-describedby': this.sourceError ? 'ext-style-source-error' : undefined,
          oninput: event => {
            this.sourceDraft = event.target.value;
            this.sourceError = undefined;
            remember(event);
          },
          onblur: remember, onselect: remember, oncreate: focus, onupdate: focus,
        })),
        this.sourceError && m('small.ExtStyle-error#ext-style-source-error[role=alert]', this.sourceError),
        m('.ExtStyle-actions', [
          button('应用 CSS', () => this.applySource(), this.sourceDraft === undefined || !this.surface, true),
          this.sourceDraft !== undefined ? button('还原输入', () => this.clearSource()) : null,
        ]),
      ]);
    }

    toolbar() {
      const archived = this.active?.archived;
      const history = (this.themeEditor ?? this.surface)?.history();
      const ready = !!this.surface;
      const canUndo = history?.undo && this.sourceDraft === undefined;
      const canRedo = history?.redo && this.sourceDraft === undefined;
      return m('.ExtStyle-toolbar', { role: 'group', 'aria-label': '画布工具' }, [
        archived ? null : m('.ExtStyle-toolGroup', [
          tool('撤销', 'undo', () => { (this.themeEditor ?? this.surface).undo(); this.selectRule(); }, { disabled: !canUndo }),
          tool('重做', 'redo', () => { (this.themeEditor ?? this.surface).redo(); this.selectRule(); }, { disabled: !canRedo }),
        ]),
        m('button.Button.ExtStyle-previewSettings', {
          type: 'button', 'aria-expanded': String(this.previewSettingsOpen),
          onclick: () => { this.previewSettingsOpen = !this.previewSettingsOpen; },
        }, '预览设置'),
        archived ? null : tool('纯预览', this.previewOnly ? 'eye-slash' : 'eye', () => this.togglePreview(),
          { pressed: this.previewOnly, disabled: !ready }),
        m('.ExtStyle-toolbarOptions', { 'data-open': this.previewSettingsOpen ? '' : undefined }, [
          m('.ExtStyle-deviceGroup', { role: 'group', 'aria-label': '预览设备' }, devices.map(([id, label, glyph]) =>
            tool(label + '预览', glyph, () => this.setPreviewDevice(id), { pressed: this.previewDevice === id, disabled: !ready }))),
          m('.ExtStyle-compactField', themeSelect(this.theme, value => this.show(value))),
          this.draft.colorOptions?.some(option => option.followHome) ? m('.ExtStyle-compactField',
            field('搭配主页', select(this.homePalette, homePalettes, value => { this.homePalette = value; this.show(this.theme); }))) : null,
          this.draft.targetKey === POST_THEME ? m('.ExtStyle-compactField.ExtStyle-example',
            field('样例', select(this.template,
              this.hasHeadSample ? [['head', this.appearanceLabel(this.scopeKey)], ...postExamples] : postExamples,
              value => this.showPostExample(value)))) : null,
          frameTarget(this.draft.targetKey) ? m('.ExtStyle-compactField.ExtStyle-example',
            field('样例模板', select(this.template, templates().map(item => [item.key, item.name]), value => this.show(this.theme, value)))) : null,
        ]),
        !archived && !this.previewOnly
          ? m('.ExtStyle-mobileView', { role: 'group', 'aria-label': '窄屏工作区' },
            [['canvas', '画布'], ['properties', '属性']].map(([pane, label]) =>
              m('button.Button', {
                type: 'button', 'aria-pressed': String(this.mobilePane === pane), onclick: () => { this.mobilePane = pane; },
              }, label)))
          : null,
      ]);
    }

    view() {
      const fullscreen = !!this.attrs.onReturn;
      const back = fullscreen ? m('button.Button.ExtStyle-return', {
        type: 'button', onclick: this.attrs.onReturn, disabled: this.busy,
      }, [icon('arrow-left'), m('span', '返回商品')]) : null;
      if (!app.forum.attribute('extCanDesignStyles')) return m('.container', [back, '需要样式设计权限。']);
      const target = this.target;
      const dirty = this.dirty();
      this.needsRecovery = dirty;
      const status = this.busy || (this.sourceDraft !== undefined
        ? m('button.Button.Button--link[type=button]', { onclick: () => this.revealSource() }, [icon('code'), ' CSS 待应用'])
        : this.message || (dirty ? '有未保存的修改' : this.active ? '草稿已保存。' : ''));
      const error = this.error || (this.previewError ? '预览未更新。' + this.previewError : '');
      const warning = this.active?.archived ? undefined : this.contrastWarning;
      const readyToSave = target && this.surface && !this.active?.archived && this.sourceDraft === undefined && !this.recoveryConflict;
      const assets = this.publicationAssets();
      return m('.container.ExtStyle-studio', { className: fullscreen ? 'ExtStyle-studio--fullscreen' : '' }, [
        !this.loaded ? m('.ExtStyle-empty', [
          back,
          m('h1', '样式设计'),
          error ? m('p[role=alert]', error) : m('p[role=status]', '正在加载样式编辑器…'),
          error ? button('重试', () => this.load()) : null,
        ]) : m('fieldset.ExtStyle-workspace', { disabled: this.busy }, m('.ExtStyle-layout', [
          m('header.ExtStyle-heading', [
            m('.ExtStyle-headingMain', [
              back,
              m('.ExtStyle-identity', [
                m('h1', { title: fullscreen ? this.draft.name : undefined }, this.draft.name || '展柜样式'),
                target?.name && target.name !== this.draft.name ? m('p', target.name) : null,
              ]),
              target ? this.appearancePicker() : null,
            ]),
            m('.ExtStyle-actions.ExtStyle-headerActions', [
              this.active ? tool('历史版本', 'history', () => this.openHistory(), { disabled: !!this.recoveryConflict }) : null,
              tool('款式设置', 'cog', () => app.modal.show(DesignSettings, { page: this }, !!this.attrs.onPublish),
                { disabled: !!this.recoveryConflict }),
              button(fullscreen ? '保存并返回' : '保存草稿', () => this.save(false, fullscreen), !readyToSave || (!!this.active && !dirty)),
              button(assets.size ? '公开素材并发布' : fullscreen ? '发布样式并选用' : '发布样式',
                () => this.save(true), !readyToSave, true),
            ]),
          ]),
          m('div.ExtStyle-status[role=status]', this.active?.archived ? '已归档' : status || ''),
          this.recoveryConflict ? m('.ExtStyle-notice.ExtStyle-actions', [
            m('p[role=status]', '服务器有较新的版本，本标签页的修改还在。'),
            button('恢复到新草稿', () => this.resolveRecovery(true)),
            button('使用服务器版本', () => this.resolveRecovery(false)),
          ]) : null,
          assets.size ? m('details.ExtStyle-notice', {
            open: this.assetsOpen, ontoggle: ({ currentTarget }) => { this.assetsOpen = currentTarget.open; },
          }, [
            m('summary', '随主题公开 ' + assets.size + ' 张图片'),
            this.assetsOpen ? m('.ExtStyle-publishAssets', [...assets].map(([id, names]) => m('span', { key: id }, [
              m('img', { alt: '', loading: 'lazy', src: app.forum.attribute('apiUrl') + '/ext/attachments/images/' + id }),
              m('small', names.join(' / ')),
            ]))) : null,
          ]) : null,
          warning ? m('details.ExtStyle-notice', [
            m('summary', '配色建议'),
            m('.ExtStyle-actions', [m('span', this.contrastMessage(warning)), button('调整配色', () => this.reviewPalette(warning))]),
          ]) : null,
          error ? m('p.ExtStyle-error[role=alert]', error) : null,
          target ? m('.ExtStyle-surface', { inert: this.recoveryConflict ? true : undefined }, [
            this.toolbar(),
            m('.ExtStyle-canvasHost', m(Canvas, { key: this.generation, page: this })),
          ]) : m('p.ExtStyle-notice[role=status]', '当前模板没有可用的发布版本，暂时无法预览。'),
        ])),
      ]);
    }
  }

  return Studio;
}
