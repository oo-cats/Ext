const send = (...args) => window.ExtWikiEditions.request(...args);
const desk = () => window.ExtEditorial;
const notify = (type, text) => app.alerts.show({ type }, text);
const button = (label, onclick, disabled = false, style = '') =>
  m('button.Button[type=button]', { onclick, disabled, className: style }, label);
const select = (label, value, items, choose) => m('label', [label, m('select.FormControl', {
  value, onchange: e => choose(e.target.value),
}, items.map(([key, title]) => m('option', { value: key }, title)))]);
const check = (text, value, change) => m('label.ExtBook-check', [
  m('input[type=checkbox]', { checked: !!value, onchange: e => change(e.target.checked) }), text,
]);
const numbering = ['numbering', 'numberHeadings', 'numberBlocks'];
const ruleFields = ['collect', 'children', 'types', 'window', 'order'];
const styleFields = {
  font: '字体', size: '正文字号', heading: '主标题字号', leading: '行距', margin: '页边距', depth: '目录深度',
  header: '页眉', pages: '页码', accent: '主色', paper: '纸色', titleColor: '封面文字色', align: '标题位置',
  titleSize: '封面字号', shade: '图片遮罩',
};
const parts = { structure: '栏目与编号', web: '网页版式', pdf: 'PDF 排版', policy: '出版建议' };
const labels = { reader: '标准', magazine: '杂志', serif: '思源宋体', sans: '思源黑体',
  left: '靠左', center: '居中', right: '靠右', true: '显示', false: '隐藏' };
const units = [['day', '天'], ['week', '周'], ['month', '月']];
const targets = [['reuse', '更新这一本'], ['new', '开新一期']];
const signatures = [['manual', '人工确认'], ['auto', '自动签发']];
const states = { active: '执行中', paused: '已暂停', review: '需复核', manual: '未启用' };
const date = (value, zone) => new Date(value).toLocaleString('zh-CN', {
  timeZone: zone, month: 'numeric', day: 'numeric', year: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
});
const pick = (source, fields) =>
  Object.fromEntries(fields.filter(key => source?.[key] !== undefined).map(key => [key, source[key]]));
const policy = source => pick(source, ['unit', 'every', 'target', 'approval']);
const style = source => pick(source, Object.keys(styleFields));
const title = (items, key) => items.find(item => item[0] === key)?.[1];
const interval = p => '每 ' + p.every + ' ' + title(units, p.unit);
const cadence = p => p.unit === 'manual' ? '手动出版'
  : [interval(p), title(targets, p.target), title(signatures, p.approval)].join(' · ');

// Only copy portable fields. An empty tag list means all tags, never a missing binding.
function portableChapter(chapter) {
  const section = pick(chapter, ['id', 'parentId', 'title', 'numbered']);
  const r = chapter.rule;
  if (r) {
    section.rule = pick(r, ruleFields);
    if (r.tagIds.length) section.rule.requiresTags = true;
    else section.rule.tagIds = [];
  }
  return section;
}

function settingsFrom(host, selected, proposal, previous = {}) {
  const book = host.book, settings = { ...previous };
  if (selected.structure) settings.structure = { ...pick(book, numbering), chapters: book.chapters.map(portableChapter) };
  if (selected.web || selected.pdf) {
    const layout = settings.layout = { ...settings.layout };
    if (selected.web) layout.web = book.web;
    if (selected.pdf) {
      layout.template = book.template;
      const fields = style({ ...host.pdfSchema?.defaults, ...book.style });
      if (Object.keys(fields).length) layout.style = fields;
      else delete layout.style;
    }
  }
  if (selected.policy) settings.policy = policy(proposal || host.catalogue.policy);
  return settings;
}

// Match by stable key. Never walk entries or inherit permissions from a title match.
function structure(current, template, bindings = {}) {
  const original = new Map(current.map(c => [c.id, c]));
  const columns = new Map();
  const added = [], retained = [], matched = [], skipped = [];
  for (const section of template) {
    const { id, title } = section, old = original.get(id);
    if (columns.has(id)) return { error: '预设中有重复栏目，请重新选择。' };
    if (old) matched.push(old.title === title ? title : old.title + ' → ' + title);
    else added.push(title);
    const next = { ...pick(section, ['id', 'title', 'parentId', 'numbered']), entries: old?.entries || [] };
    if (old?.replies) next.replies = old.replies;
    if (old?.displayTags) next.displayTags = old.displayTags;
    const rule = section.rule;
    if (rule) {
      const tags = rule.requiresTags ? (Object.hasOwn(bindings, id) && bindings[id]) : rule.tagIds;
      if (rule.requiresTags && !tags?.length) {
        skipped.push(title);
        if (old?.rule) next.rule = old.rule;
      } else {
        next.rule = { ...pick(rule, ruleFields), tagIds: [...tags], types: [...(rule.types || [])], exclude: old?.rule?.exclude || [] };
      }
    }
    columns.set(id, next);
  }
  for (const c of current) if (!columns.has(c.id)) {
    retained.push(c.title);
    columns.set(c.id, c);
  }
  if (columns.size > 150) return { error: '合并后超过 150 栏，请先整理栏目。' };
  const groups = new Map();
  for (const c of columns.values()) {
    const parent = c.parentId ?? null;
    if (!groups.has(parent)) groups.set(parent, []);
    groups.get(parent).push(c);
  }
  const result = [];
  const walk = (key, depth) => {
    if (depth > 5) return;
    for (const c of groups.get(key) || []) {
      result.push(c);
      walk(c.id, depth + 1);
    }
  };
  walk(null, 1);
  if (result.length !== columns.size) return { error: '合并后层级超过 5 层或缺少父栏目，请调整后重试。' };
  return { result, added, retained, matched, skipped };
}

function previewChanges(host, settings, selected, bindings = {}) {
  const patch = {}, changes = [];
  const { book, pdfSchema } = host, { layout } = settings;
  const result = { patch, changes };
  if (selected.structure) {
    const diff = result.diff = structure(book.chapters, settings.structure.chapters, bindings);
    if (diff.error) return { error: diff.error };
    Object.assign(patch, pick(settings.structure, numbering), { chapters: diff.result });
    const modes = { none: '不编号', chapter: '按章编号', continuous: '全书连续' };
    if (patch.numbering && patch.numbering !== book.numbering) changes.push('目录编号 → ' + modes[patch.numbering]);
    for (const [key, label] of [['numberHeadings', '文内标题编号'], ['numberBlocks', '图表与块编号']]) {
      if (key in patch && patch[key] !== book[key]) changes.push(label + ' → ' + (patch[key] ? '开启' : '关闭'));
    }
    const original = new Map(book.chapters.map(c => [c.id, c]));
    for (const c of diff.result) {
      if (!sameSource(original.get(c.id)?.rule, c.rule)) changes.push('「' + c.title + '」→ ' + sourceLabel(c));
    }
  }
  if (selected.web && layout?.web && layout.web !== book.web) {
    patch.web = layout.web;
    changes.push('网页版式 ' + labels[book.web] + ' → ' + labels[layout.web]);
  }
  if (selected.pdf && layout) {
    if (layout.template && layout.template !== book.template) {
      const name = key => pdfSchema?.templates?.find(t => t.key === key)?.label || key;
      patch.template = layout.template;
      changes.push('PDF 模板 ' + name(book.template) + ' → ' + name(layout.template));
    }
    const current = { ...pdfSchema?.defaults, ...book.style };
    const display = value => labels[value] ?? value ?? '默认';
    for (const [key, value] of Object.entries(style(layout.style))) {
      if (value === current[key]) continue;
      patch.style ??= { ...book.style };
      patch.style[key] = value;
      changes.push(styleFields[key] + ' ' + display(current[key]) + ' → ' + display(value));
    }
  }
  return result;
}

const defaultParts = part => part === 'layout' ? { web: true, pdf: true } : { [part]: true };
const checkParts = (fields, selected) => m('.ExtBook-actions', fields.map(key =>
  check(parts[key], selected[key], value => selected[key] = value)));

class PresetTools {
  oninit({ attrs }) {
    this.actor = app.session.user;
    this.host = attrs.editor;
    this.part = attrs.part;
    this.name = '';
  }
  onremove() { this.closed = true; }
  get local() {
    const { revisionId, selection, policy } = this.host.catalogue;
    if (!this.defaults || this.defaults.version !== revisionId) {
      this.defaults = { key: '@local', title: '本刊开稿默认值', version: revisionId,
        settings: { structure: selection, layout: selection, policy } };
    }
    return this.defaults;
  }
  choose(preset, bindings = {}, loading = false) {
    this.bindings = bindings;
    this.loading = loading;
    if (this.preset?.key !== preset?.key || this.preset?.version !== preset?.version || !this.available) {
      this.available = [];
      this.selected = {};
      const settings = preset?.settings;
      if (settings && this.part !== 'policy') {
        if (settings.structure) this.available.push('structure');
        if (settings.layout?.web) this.available.push('web');
        if (settings.layout?.template || settings.layout?.style) this.available.push('pdf');
        const defaults = defaultParts(this.part);
        const own = this.available.some(key => defaults[key]);
        for (const key of this.available) this.selected[key] = !own || !!defaults[key];
      }
    }
    this.preset = preset;
  }
  close() {
    this.mode = null;
    this.choose(null);
    this.returnTo?.focus();
  }
  manage(preset = null) {
    this.mode = 'save';
    this.bindings = {};
    this.replacing = preset;
    this.name = preset?.title || '';
    this.saveParts = preset ? {} : defaultParts(this.part);
  }
  async write(remove, proposal) {
    if (this.busy || !this.host.access.admin || this.actor !== app.session.user) return;
    const previous = this.replacing;
    if (previous?.key === '@local' || remove && !previous) return;
    if (previous && !window.confirm((remove ? '删除' : '更新') + '站点预设「' + previous.title + '」？已使用它的刊物不受影响。')) return;
    this.busy = true;
    try {
      if (remove) {
        await desk().presets.remove(previous);
      } else {
        const settings = settingsFrom(this.host, this.saveParts, proposal, previous?.settings);
        const saved = await desk().presets.save({ title: this.name.trim(), settings }, previous);
        if (this.closed || this.actor !== app.session.user) return;
        this.choose(saved);
      }
      if (this.closed || this.actor !== app.session.user) return;
      if (remove) this.choose(null);
      this.mode = 'use';
      notify('success', remove ? '已删除站点预设。' : '已保存站点预设。刊物和出版计划保持不变。');
    } catch (e) {
      if (this.closed || this.actor !== app.session.user) return;
      if ([409, 404].includes(Number(e.status)) ||
          ['preset_conflict','preset_missing'].includes(e?.response?.errors?.[0]?.code)) {
        if (previous) desk().presets.invalidate(previous.key);
        this.choose(null);
        this.replacing = null;
        notify('error', '预设已变更。请重新选择后再管理，或将勾选内容另存为新预设。');
      } else notify('error', desk().failure(e));
    } finally { this.busy = false; if (!this.closed) m.redraw(); }
  }
  manager(proposal) {
    const previous = this.replacing;
    const changed = Object.values(this.saveParts).some(Boolean);
    const name = this.name.trim();
    return [
      m('label', ['站点预设名称', m('input.FormControl[maxlength=100]', {
        value: this.name, oninput: e => this.name = e.target.value, oncreate: v => v.dom.focus(),
      })]),
      previous && m('small', '只改名称可直接更新。勾选的部分会用当前设置替换，其余部分保持原样。'),
      checkParts(Object.keys(parts), this.saveParts),
      this.saveParts.policy && m('small', (proposal ? '当前表单' : '本刊默认建议') + ' · ' + cadence(proposal || this.host.catalogue.policy)),
      this.saveParts.pdf && !this.host.pdfSchema && !this.host.book.style && m('small', '当前稿本使用默认排版，仅保存 PDF 模板。'),
      m('small', '不保存具体稿件、标签、权限、图片、署名和实际排期。限定标签的规则需要使用时重新选标签。'),
      m('.ExtBook-actions', [
        button(previous ? '更新预设' : '保存预设', () => this.write(false, proposal),
          !name || !changed && (!previous || previous.title === name), 'Button--primary'),
        previous && button('删除预设', () => this.write(true), false, 'Button--danger'),
        button('返回选择', () => { this.choose(null); this.mode = 'use'; }, false, 'Button--link'),
      ]),
    ];
  }
  apply(patch) {
    const host = this.host;
    if (!host.access.edit || host.locked) return;
    host.change(() => {
      Object.assign(host.book, patch);
      if (patch.chapters && !host.active) host.selected = patch.chapters[0]?.id;
    }, Object.keys(patch));
    this.close();
    host.dismissPresetNotice();
    host.presetNotice = notify('success', '已应用到当前稿本，可撤销或保存。');
  }
  draft(settings) {
    if (!this.available.length) return m('small', '这份预设只含出版建议，可在「设置」中使用。');
    const { error, patch, changes, diff } = previewChanges(this.host, settings, this.selected, this.bindings);
    const apply = !error && Object.keys(patch).length > 0;
    return [
      checkParts(this.available, this.selected),
      error && m('p.ExtBook-warning', error),
      diff && [
        m('div', '匹配 ' + diff.matched.length + ' 栏，新增 ' + diff.added.length + ' 栏，保留 ' + diff.retained.length + ' 个其他栏目。'),
        ...[['匹配', diff.matched], ['新增', diff.added], ['保留', diff.retained], ['略过未绑定的规则', diff.skipped]]
          .map(([text, names]) => names.length > 0 && m('small', text + ' · ' + names.join('、'))),
      ],
      changes?.length > 0 && m('small', changes.join('，')),
      apply && m('small', '仅改当前稿本。保留手选稿、约稿、封面、裁切、署名和文件选项。' + (diff ? '保存后重新匹配选稿规则。' : '')),
      !apply && !error && m('small', Object.values(this.selected).some(Boolean) ? '所选排版与当前稿本相同。' : '请选择要套用的部分。'),
      button('应用到当前稿本', () => this.apply(patch), !apply, 'Button--primary'),
    ];
  }
  picker(suggest) {
    const { preset, host } = this;
    const settings = !this.loading && preset?.settings;
    const policyOnly = this.part === 'policy';
    return [
      m(desk().PresetPicker, {
        local: this.local, value: preset, bindTags: !policyOnly && this.selected?.structure !== false,
        onchange: (item, bindings, loading) => this.choose(item, bindings, loading),
      }),
      settings && (policyOnly
        ? settings.policy ? [
          m('small', '只预填下方表单。现有计划、稿本和起算日期不会改变。'),
          button('填入出版建议', () => { suggest(policy(settings.policy)); this.close(); }, false, 'Button--primary'),
        ] : m('small', '此预设不含出版建议，请选择其他预设。')
        : this.draft(settings)),
      settings && host.access.admin && preset.key !== '@local' &&
        button('管理此预设', () => this.manage(preset), false, 'Button--link'),
    ];
  }
  view({ attrs }) {
    if (this.actor !== app.session.user) return null;
    if (this.preset?.key === '@local' && this.preset !== this.local) this.choose(this.local);
    const host = this.host, policyOnly = this.part === 'policy';
    const disabled = !policyOnly && (host.locked || !host.access.edit);
    const launch = mode => e => {
      this.returnTo = e.currentTarget;
      if (mode === 'save') this.manage();
      else this.mode = mode;
    };
    return m('.ExtDesk-stack.ExtDesk-preset', [
      m('.ExtBook-actions', [
        button(policyOnly ? '使用出版建议' : '套用预设', launch('use'), disabled || this.busy, 'Button--link'),
        host.access.admin && button('保存为站点预设', launch('save'), disabled || this.busy, 'Button--link'),
        this.mode && button('收起', () => this.close(), this.busy),
      ]),
      this.mode && m('fieldset.ExtDesk-stack.ExtDesk-inset', { disabled: disabled || this.busy }, [
        this.mode === 'save' && host.access.admin ? this.manager(attrs.schedule) : this.picker(attrs.suggest),
      ]),
    ]);
  }
}

async function saveDefaults(host, part, proposal) {
  if (host.busy || !host.access.edit || host.dirty && part !== 'policy') return;
  const catalogue = host.catalogue, current = host.book;
  const source = { ...catalogue.selection };
  if (part === 'structure') {
    const used = new Set(current.chapters.map(c => c.id));
    const removed = source.chapters.filter(c => !used.has(c.id));
    if (removed.length && !window.confirm('下列默认栏目及其栏目授权将移除，已开稿本的内容不变。确认继续？\n' +
      removed.map(c => c.title).join('、'))) return;
    source.chapters = current.chapters.map(c => {
      const next = { ...c, entries: [] };
      delete next.replies;
      if (c.rule) next.rule = { ...c.rule, exclude: [] };
      return next;
    });
    Object.assign(source, pick(current, numbering));
  } else if (part === 'layout') {
    for (const key of ['web', 'template', 'style', 'cover']) {
      if (key === 'cover' && current.cover?.source === 'asset') continue;
      if (current[key] === undefined) delete source[key];
      else source[key] = current[key];
    }
  } else if (part === 'files') source.chapterFiles = !!current.chapterFiles;
  host.busy = true;
  try {
    const data = await send('/catalogues/' + catalogue.id, {
      revisionId: catalogue.revisionId, selection: source, policy: proposal || catalogue.policy,
    }, 'PUT');
    if (!host.gone) {
      host.catalogue = data;
      if (part === 'policy' && !host.access.publish) host.planEditor?.markSaved();
      notify('success', '已保存开稿默认值。已开稿本和生效中的计划不变。');
    }
  } catch (e) { notify('error', desk().failure(e)); }
  finally { host.busy = false; if (!host.gone) m.redraw(); }
}

function sourceLabel(chapter) {
  const r = chapter.rule;
  if (!r) return '手选';
  const tags = r.tagIds.map(id => app.store.getById('tags', String(id))?.name() || '#' + id);
  return [
    r.collect === 'auto' ? '自动收录' : '规则推荐',
    tags.length ? tags.join('、') + (r.children ? '（含子标签）' : '') : '全部标签',
    r.window === 'period' ? '仅本期' : '不限日期', r.types?.join('、'),
    r.order === 'title' ? '按标题' : '按发表时间',
  ].filter(Boolean).join(' · ');
}

function sameSource(a, b) {
  if (!a || !b) return !a && !b;
  return a.collect === b.collect && a.window === b.window && a.order === b.order && a.children === b.children &&
    a.tagIds.join() === b.tagIds.join() && (a.types || []).join() === (b.types || []).join();
}

function sourceList(label, chapters) {
  return m('div.ExtDesk-stack', [
    m('strong', label),
    chapters.map(c => m('small', [c.title, ' · ', sourceLabel(c)])),
  ]);
}

// Bind the first issue to its own manuscript. Subsequent issues use catalogue defaults.
function scope(host, schedule) {
  const initial = schedule.target === 'reuse' || schedule.bindCurrent;
  const future = schedule.target === 'new';
  const now = (future ? '首期' : '更新') + ' · ' + desk().caption(host.data) + ' r' + host.revision;
  const next = (initial ? '下期起' : '从首期起') + ' · 开稿默认值 r' + host.catalogue.revisionId;
  const defaults = host.catalogue.selection.chapters;
  let missing = [], changed = [], extra = [];
  if (initial && future) {
    const upcoming = new Map(defaults.map(c => [c.id, c]));
    for (const c of host.chapters) {
      const other = upcoming.get(c.id);
      if (!other) missing.push(c.title);
      else if (c.title !== other.title || c.parentId !== other.parentId || !sameSource(c.rule, other.rule)) changed.push(c.title);
      upcoming.delete(c.id);
    }
    extra = [...upcoming.values()].map(c => c.title);
  }
  const different = missing.length + changed.length + extra.length > 0;
  return m('.ExtDesk-stack.ExtDesk-scope', [
    m('div', [initial && now, initial && future && '，', future && next]),
    missing.length > 0 && m('small.ExtBook-warning', '仅首期有 · ' + missing.join('、')),
    extra.length > 0 && m('small', '仅下期有 · ' + extra.join('、')),
    changed.length > 0 && m('small', '栏目或选稿规则有变化 · ' + changed.join('、')),
    m('details', [
      m('summary', '查看收稿范围'),
      m('.ExtDesk-fields', [
        initial && sourceList(now, host.chapters),
        future && sourceList(next, defaults),
      ]),
    ]),
    different && host.access.edit && m('.ExtBook-actions', [
      button('沿用当前栏目', () => saveDefaults(host, 'structure'), !!host.dirty),
      m('small', '改为沿用当前栏目和编号，更新后请重新预览。'),
    ]),
  ]);
}

const ZoneHints = {
  onbeforeupdate: () => false,
  view: () => m('datalist#ExtDesk-zones', ['UTC', ...(Intl.supportedValuesOf?.('timeZone') || [])].map(zone => m('option', { value: zone }))),
};
// The form belongs to the open manuscript. A tab change only unmounts its controls.
class Plan {
  constructor(host) {
    this.host = host;
    this.path = '/catalogues/' + this.host.publication + '/publication-plan';
    this.schedule = { ...this.host.catalogue.policy };
    this.markSaved();
    if (this.host.access.publish) this.load();
  }
  get closed() { return this.host.gone || this.host.planEditor !== this || this.host.owner !== app.session.user; }
  get dirty() { return JSON.stringify(this.schedule) !== this.saved; }
  markSaved() { this.saved = JSON.stringify(this.schedule); }
  reset() {
    this.schedule = JSON.parse(this.saved);
    this.dateEdited = false;
    this.preview = null;
  }
  get signature() {
    const host = this.host;
    return {
      expectedGeneration: this.plan.generation,
      revisionId: this.schedule.target === 'new' ? host.catalogue.revisionId : host.revision,
      manuscriptId: this.schedule.target === 'reuse' || this.schedule.bindCurrent ? host.id : undefined,
      schedule: { ...this.schedule },
    };
  }
  async load(keep = false) {
    this.problem = null;
    try {
      const p = await send(this.path);
      if (this.closed) return;
      const draft = keep || this.dirty ? this.schedule : null;
      this.plan = p;
      const zone = p.schedule?.zone || p.zone || Intl.DateTimeFormat().resolvedOptions().timeZone;
      const now = new Date().toLocaleDateString('sv-SE', { timeZone: zone });
      const s = this.host.catalogue.policy;
      const start = s.unit === 'month' ? (s.every === 12 ? now.slice(0,4) + '-01-01' : now.slice(0,7) + '-01') : now;
      this.schedule = { start, zone, time: '08:00', publicOnly: true, empty: 'hold', ...s, ...p.schedule };
      if (p.schedule) this.schedule.bindCurrent = false;
      if (p.schedule && p.upcoming?.length) {
        this.schedule.start = new Date(p.upcoming[0].startAt).toLocaleDateString('sv-SE', { timeZone: zone });
      }
      this.markSaved();
      if (draft) this.schedule = draft;
      this.preview = null;
    } catch (e) { this.problem = desk().failure(e); }
    finally { if (!this.closed) m.redraw(); }
  }
  async action(operation) {
    if (this.busy || !this.host.access.publish || this.host.owner !== app.session.user) return;
    this.busy = true;
    const host = this.host;
    const manuscript = host.revision;
    const check = operation === 'check';
    const preview = operation === 'preview';
    try {
      const base = { expectedGeneration: this.plan.generation };
      const body = check ? { ...base, requestId: desk().retryKey(this, base) } : preview ? this.signature
        : operation === 'pause' ? { ...base, pause: true } : { ...this.signature, signature: this.preview.signature };
      const data = await send(this.path + (preview ? '/preview' : check ? '/check' : ''), body, preview || check ? 'POST' : 'PUT');
      if (this.closed) return;
      this.last = null;
      if (preview) {
        this.preview = data;
        this.basedOn = JSON.stringify(body);
        this.previewRevision = manuscript;
      } else {
        this.plan = data;
        host.catalogue.canOpenNext = data.state === 'active' && data.schedule?.target === 'new';
        this.preview = null;
        notify('success', check ? '已安排检查。' : operation === 'pause' ? '已暂停定期检查。' : '已启用出版计划。');
        if (operation === 'enable') {
          this.schedule.bindCurrent = false;
          this.markSaved();
          await host.reload();
          if (!host.gone) host.catalogue = await send('/catalogues/' + host.publication);
        }
      }
    } catch (e) {
      this.preview = null;
      if (!this.closed) {
        notify('error', desk().failure(e));
        if (e?.response?.errors?.[0]?.code === 'publication_plan_changed') await this.load(true);
      }
    } finally { this.busy = false; if (!this.closed) m.redraw(); }
  }
  change(key, value) {
    const s = this.schedule;
    if (key === 'start') this.dateEdited = true;
    if (key === 'unit' && s.unit === 'manual' && value === 'month' && s.start && !this.plan?.schedule && !this.dateEdited) {
      s.start = s.start.slice(0, 7) + '-01';
    }
    s[key] = value;
    if (key === 'unit' && value === 'manual') {
      Object.assign(this.schedule, { every: 1, target: 'reuse', approval: 'manual', bindCurrent: false });
    }
    if (key === 'target' && value === 'reuse') this.schedule.bindCurrent = false;
    this.preview = null;
  }
  field(key, type, label, attrs) {
    return m('label', [label, m('input.FormControl', { type, ...attrs, value: this.schedule[key],
      oninput: e => this.change(key, type === 'number' ? Number(e.target.value) : e.target.value) })]);
  }
  activePlan() {
    const p = this.plan;
    if (!p || p.state === 'manual') return;
    const host = this.host;
    const s = p.schedule;
    const target = host.catalogue.manuscripts?.find(row => String(row.id) === String(p.manuscriptId));
    return m('.ExtDesk-stack.ExtDesk-inset', [
      m('strong', states[p.state] + ' · ' + (s.target === 'new' ? '开新一期' : '更新「' + (target ? desk().caption(target) : '#' + p.manuscriptId) + '」')
        + ' · ' + (s.approval === 'auto' ? '自动签发' : '人工确认')),
      m('small', [interval(s), ' · 计划使用 r' + p.revisionId, ' · 当前稿本 r' + host.revision, ' · 开稿默认值 r' + host.catalogue.revisionId]),
      p.state === 'active' && p.nextAt && m('small', '下次检查 · ' + date(p.nextAt, p.zone) + ' ' + p.zone),
      p.state === 'active' && m('.ExtBook-actions', [
        p.mine && button('立即检查', () => this.action('check')),
        s.target === 'new' && host.access.edit && button('提前开稿', () => desk().open(host.catalogue, true), !!host.dirty),
        button('暂停计划', () => this.action('pause')),
      ]),
    ]);
  }
  confirm() {
    const s = this.schedule, p = this.preview;
    if (!p || this.previewRevision !== this.host.revision || this.basedOn !== JSON.stringify(this.signature)) return;
    return m('section.ExtDesk-stack.ExtDesk-inset', [
      m('strong', (s.target === 'reuse' ? '更新当前稿本' : '每期开新稿') + ' · ' + (s.approval === 'auto' ? '自动签发' : '人工确认')),
      m('small', '首期匹配 ' + p.total + ' 篇' + (p.guest == null ? '' : p.guest ? ' · 原帖对游客可见' : ' · 包含受限稿件')),
      s.approval === 'auto' && m('small', '精选回复如有变化，校样将交由发布者确认。'),
      m('div', p.upcoming.map(row => m('.ExtDesk-manuscript', [
        m('strong', row.label), m('small', '截稿 ' + date(row.cutoffAt, s.zone)), m('small', '计划发行 ' + date(row.releaseAt, s.zone)),
      ]))),
      p.overflow && m('p.ExtBook-warning', '超出单册容量，请先调整自动收录规则。'),
      button(this.plan.generation && !this.plan.mine ? '接管并启用计划' :
        this.plan.state === 'active' ? '更新出版计划' : '确认启用计划', () => this.action('enable'),
        !!this.host.dirty || p.overflow, 'Button--primary'),
    ]);
  }
  defaults() {
    const host = this.host, source = host.catalogue.selection;
    const template = host.pdfSchema?.templates?.find(t => t.key === source.template)?.label
      || ({ v1: '标准', byline: '页边署名', magazine: '杂志' })[source.template] || source.template;
    return m('section.ExtDesk-stack', [
      m('h2', '开稿默认值'),
      m('small', [source.chapters.map(c => c.title).join('、'), ' · ', labels[source.web], '网页 · PDF ', template,
        source.chapterFiles ? ' · 含独立章 PDF' : '', ' · ', cadence(host.catalogue.policy)]),
      m('.ExtBook-actions', [
        button('沿用当前栏目和编号', () => saveDefaults(host, 'structure'), !!host.dirty),
        button('沿用当前排版', () => saveDefaults(host, 'layout'), !!host.dirty),
        button('沿用文件选项', () => saveDefaults(host, 'files'), !!host.dirty),
      ]),
      m('small', (host.dirty ? '请先保存当前稿本。' : '') + '默认值只影响以后新开的稿本。' +
        (host.book.cover?.source === 'asset' ? '固定封面图不随排版复制，保留本刊默认封面。' : '排版含本刊动态封面设置。')),
    ]);
  }
  period() {
    const host = this.host, data = host.data, s = this.schedule;
    const canBind = !data.planned && !data.lockedAt && !data.proofId && !data.editionId && !data.issued && data.state === 'editing';
    return [
      m('.ExtDesk-fields', [
        this.field('every', 'number', '每隔', { min: 1, max: 365 }),
        select('周期单位', s.unit, units, unit => this.change('unit', unit)),
        select('处理方式', s.target, targets, target => this.change('target', target)),
        select('签发方式', s.approval, signatures, approval => this.change('approval', approval)),
      ]),
      host.access.publish && [
        s.target === 'new' && canBind && check('用当前稿本作为首期，保留手选与约稿', s.bindCurrent, v => this.change('bindCurrent', v)),
        scope(host, s),
        m('.ExtDesk-fields', [
          this.field('start', 'date', '起算日期', { min: '1970-01-01', max: '2100-12-31' }),
          this.field('time', 'time', '截稿日发行时间'),
          this.field('zone', 'text', '时区', { list: 'ExtDesk-zones' }),
          m(ZoneHints),
        ]),
        m('details', [
          m('summary', '稿源与空期'),
          m('div.ExtDesk-stack', [
            check('自动跟随普通帖和歌单的公开修改', s.follow, v => this.change('follow', v)),
            check('仅评分统计变化时也准备新版', s.statistics, v => this.change('statistics', v)),
            s.approval === 'auto' && check('仅在游客可读时自动签发', s.publicOnly, v => this.change('publicOnly', v)),
            check('没有稿件时跳过该期', s.empty === 'skip', v => this.change('empty', v ? 'skip' : 'hold')),
          ]),
        ]),
      ],
    ];
  }
  suggest(proposal) {
    Object.assign(this.schedule, proposal);
    if (this.schedule.target === 'reuse' || this.schedule.unit === 'manual') this.schedule.bindCurrent = false;
    this.preview = null;
  }
  view() {
    const host = this.host, s = this.schedule;
    const period = s.unit !== 'manual', active = this.plan?.state === 'active';
    return m('fieldset.ExtDesk-stack', { disabled: this.busy }, [
      host.access.edit && this.defaults(),
      m('h2', '出版计划'),
      this.activePlan(),
      this.dirty && m('.ExtBook-actions', [
        m('small[role=status]', host.access.publish ? '计划修改尚未应用，保存稿本不会启用计划。' : '出版建议尚未保存。'),
        button('还原', () => this.reset(), false, 'Button--link'),
      ]),
      this.problem ? button('无法读取，重新加载', () => this.load())
      : host.access.publish && !this.plan ? m('small[role=status]', '正在读取…')
      : [
        m(PresetTools, { editor: host, part: 'policy', schedule: s, suggest: proposal => this.suggest(proposal) }),
        m('.ExtDesk-fields', [
          select('出版方式', period ? 'period' : 'manual', [['manual', '手动'], ['period', '定期']],
            mode => this.change('unit', mode === 'period' ? 'month' : 'manual')),
        ]),
        period ? this.period() : m('small', '从校样手动签发或安排一次定时签发。' + (active ? '当前计划仍在执行，如需停止请点击「暂停计划」。' : '')),
        m('.ExtBook-actions', [
          host.access.edit && button('保存为默认建议', () => saveDefaults(host, 'policy', policy(s))),
          period && host.access.publish && button('预览未来三次', () => this.action('preview'), !!host.dirty, 'Button--primary'),
        ]),
        host.access.edit && m('small', '保存建议仅修改开稿默认值，不会启用、暂停或替换计划。'),
        period && host.access.publish && this.confirm(),
      ],
    ]);
  }
}
export { settingsFrom, structure, previewChanges };
const form = host => host.planEditor ??= new Plan(host);
export default Object.assign(host => form(host).view(), {
  restore: (host, schedule) => form(host).suggest(schedule),
  structure: editor => m(PresetTools, { editor, part: 'structure' }),
  layout: editor => m(PresetTools, { editor, part: 'layout' }),
});
