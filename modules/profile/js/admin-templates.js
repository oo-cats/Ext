(() => {
  'use strict';

  const { api, button, field, select, toggle, schemaFields, notifySuccess, notifyError, tab } = window.ExtCommunity;
  const endpoint = '/showcase-templates';
  const quiet = { showError: () => false };
  const baseTypes = () => app.forum.attribute('extShowcaseTemplates') ?? {};
  const typeLabel = type => baseTypes()[type]?.label ?? type;
  const baseChoices = () => [['custom', '自定义展柜'], ...Object.entries(baseTypes())
    .filter(([type]) => type !== 'custom').map(([type, definition]) => [type, definition.label])];
  const contentTypes = [['images', '我的图片'], ['ownPosts', '我的帖子']];
  const postScopes = [['all', '首帖和回复'], ['topics', '首帖'], ['replies', '回复']];
  const contentFieldLimit = 6;
  const contentItemLimit = 12;
  const storageKeyLimit = 16;
  const validFieldKey = name => /^[a-zA-Z][a-zA-Z0-9_]{0,39}$/.test(name) && !['constructor', 'prototype'].includes(name);
  const imageFixtures = [
    ['山丘', '#c1d7e5', '#436c83'], ['海岸', '#c3ddd8', '#386a69'], ['林间', '#d8e3c4', '#536f46'],
  ].map(([title, sky, land], index) => {
    const svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 160 100"><rect width="160" height="100" fill="' + sky
      + '"/><path d="M0 65L45 30L92 73L127 48L160 71V100H0Z" fill="' + land + '"/></svg>';
    return { id: String(index + 1).padStart(32, '0'), title, url: 'data:image/svg+xml,' + encodeURIComponent(svg) };
  });
  const sampleImage = id => imageFixtures.find(row => row.id === id)?.url;
  const postFixtures = window.ExtTemplatePreview.samplePosts;
  const errors = {
    template_identity_conflict: '这份模板草稿已被替换。当前输入仍保留，请从列表打开最新草稿。',
    template_revision_conflict: '另一处已经保存了新草稿。当前输入仍保留。',
    template_contract_changed: '这项改动需要新建模板版本。可以用当前内容新建版本。',
    template_version_conflict: '这个模板版本已存在。请保留当前输入，再从列表打开最新版本。',
    template_type_frozen: '已保存的展柜类型已固定。',
    template_not_found: '找不到这个模板。',
    template_published: '已发布的模板可以归档。',
  };
  const parameterErrors = {
    optionsSchema: '请检查参数定义中的名称、默认值和取值范围。',
    parts: '请检查样式部位的键名和名称。',
    contentFields: '请检查展柜内容的键名、类型和数量。',
    storageKeys: '请检查存储键名、数量与公开设置。',
  };
  const initialSchema = {
    type: 'object', additionalProperties: false,
    properties: {
      showCategory: { type: 'boolean', title: '显示分类', default: true },
    },
  };
  const initialParts = { item: '条目', 'item-title': '条目标题', meta: '分类' };
  const initialSource = `export default ({ m, part, api }) => ({
  oninit({ state }) {
    state.load = async (cursor) => {
      state.loading = true;
      state.error = false;
      state.retry = () => state.load(cursor);
      try {
        const { data, meta } = await api.get("/ext/wiki/entries", {
          limit: 3, view: "directory", ...(cursor ? { cursor } : {}),
        });
        state.items = data;
        state.next = meta.nextCursor;
      } catch {
        state.error = true;
      } finally {
        state.loading = false;
        m.redraw();
      }
    };
    return state.load();
  },

  view({ attrs: { options, mode, content }, state }) {
    if (state.loading) return m("p[role=status]", "正在读取 Wiki 条目…");
    if (state.error) return m("div", [
      m("p[role=alert]", "无法读取 Wiki 条目。"),
      m("button.Button[type=button]", { onclick: state.retry }, "重试"),
    ]);
    const selected = Object.values(content ?? {}).flat();
    const images = selected.filter(item => item?.url);
    const posts = selected.filter(item => typeof item === "string");

    return [
      images.length ? m("div", { style: { display: "grid", gap: "8px",
        gridTemplateColumns: "repeat(auto-fit,minmax(min(100%,100px),1fr))" } },
        images.map(({ id, url, caption }, index) => m("figure", { key: id + ":" + index, style: { margin: 0 } }, [
          m("img", { src: url, alt: caption || "", loading: "lazy", style: { display: "block", width: "100%", borderRadius: "8px" } }),
          caption ? m("figcaption", caption) : null,
        ]))) : null,
      posts.length ? m("p", "选了 " + posts.length + " 篇帖子") : null,
      !state.items.length ? m("p", "暂无公开 Wiki 条目。") : null,
      m("ul", { style: { margin: 0, paddingInlineStart: "1.25em" } }, state.items.map(entry =>
        m("li", { key: entry.id, ...part("item") }, [
          mode === "preview" ? m("span", part("item-title"), entry.title)
            : m("a", { href: entry.url, ...part("item-title") }, entry.title),
          options.showCategory && entry.category ? m("small", part("meta"), " · " + entry.category.name) : null,
        ]),
      )),
      state.next ? m("button.Button[type=button]", { ...part("action"), onclick: () => state.load(state.next) }, "下一页") : null,
    ];
  },
});`;
  const pretty = value => JSON.stringify(value, null, 2);
  const path = ({ key, version }) => endpoint + '/' + encodeURIComponent(key) + '/' + version;
  const draftIdentity = ({ templateId, draftRevision }) => ({ templateId, revision: draftRevision });
  const matchesInput = (fields, snapshot) => snapshot && Object.keys(fields).every(key => fields[key] === snapshot[key]);
  const matchesPreview = (fields, attempt) => attempt && ['source', 'type', 'parts', 'schema', 'customHeader', 'contentRows', 'storageRows']
    .every(key => fields[key] === attempt.input[key]);
  const dirty = state => !matchesInput(state.fields, state.saved);
  function status(row) {
    const publication = row.activeReleaseId
      ? row.hasUnpublishedChanges ? '已发布 · 有新草稿' : '已发布'
      : row.hasReleases ? '已停用' : '草稿';
    return row.archived ? '已归档 · ' + publication : publication;
  }

  function focusHeading(state, flag = 'focusHeading') {
    const focus = ({ dom }) => {
      if (!state[flag]) return;
      state[flag] = false;
      dom.focus();
    };
    return { tabindex: -1, className: 'ExtShowcaseStudio-heading', oncreate: focus, onupdate: focus };
  }

  function openEditor(state, record) {
    closeFixtureSelection(state.preview);
    const { optionsSchema, parts, contentFields, storageKeys, ...draft } = record.draft;
    state.record = record;
    state.fields = { ...draft, availability: draft.availability ?? 'style', customHeader: !!draft.customHeader,
      schema: pretty(optionsSchema ?? { ...initialSchema, properties: {} }), parts: pretty(parts ?? {}),
      contentRows: Object.entries(contentFields ?? {}).map(([key, definition], index) => ({
        ...definition, key, serial: index + 1,
      })),
      storageRows: Object.entries(storageKeys ?? {}).map(([key, { publish }], index) => ({ key, publish, serial: index + 1 })),
    };
    state.fieldSequence = state.fields.contentRows.length;
    state.storageSequence = state.fields.storageRows.length;
    state.saved = { ...state.fields };
    state.focusHeading = true;
    state.focusPreview = false;
    state.pane = 'source';
    state.theme = 'light';
    state.width = 'full';
    state.example = 'normal';
    state.uploading = false;
    state.preview = state.lastPreview = state.error = state.latest = undefined;
    state.publishAfterPreview = state.jump = undefined;
  }

  function contentDefinition(rows) {
    if (rows.length > contentFieldLimit) throw Error('最多可设置 6 个内容字段。');
    const result = Object.create(null);
    for (const { key, type, label, maxItems, captions, scope } of rows) {
      const name = key.trim();
      const title = label.trim();
      const limit = Number(maxItems);
      if (!validFieldKey(name)) {
        throw Error('内容字段键名应以字母开头，最多 40 个字母、数字或下划线。');
      }
      if (Object.hasOwn(result, name)) throw Error('内容字段的键名不能重复。');
      if (!title || [...title].length > 60) throw Error('请填写内容字段的显示名称，最多 60 个字符。');
      if (!Number.isInteger(limit) || limit < 1 || limit > contentItemLimit) throw Error('每个内容字段可选 1 至 12 项。');
      result[name] = { type, label: title, maxItems: limit, ...(type === 'images' ? { captions: !!captions } : { scope: scope ?? 'all' }) };
    }
    return result;
  }

  function storageDefinition(rows) {
    const result = Object.create(null);
    for (const { key, publish } of rows) {
      const name = key.trim();
      if (!validFieldKey(name)) throw Error('存储键名应以字母开头，最多 40 个字母、数字或下划线。');
      if (Object.hasOwn(result, name)) throw Error('存储键名不能重复。');
      result[name] = { publish };
    }
    return result;
  }

  function draft(state) {
    const { schema, parts, contentRows, storageRows, ...fields } = state.fields;
    try {
      const optionsSchema = JSON.parse(schema.trim() || '{}');
      const properties = optionsSchema?.properties ?? {};
      if (!optionsSchema || typeof optionsSchema !== 'object' || Array.isArray(optionsSchema)
        || (optionsSchema.type ?? 'object') !== 'object'
        || Array.isArray(properties) || typeof properties !== 'object'
        || Object.values(properties).some(spec => !spec || typeof spec !== 'object' || Array.isArray(spec)
          || spec.enum !== undefined && (!Array.isArray(spec.enum) || spec.enum.some(value => typeof value !== 'string')))) {
        throw Error('可调参数定义应使用 object 类型，参数字段放在 properties 对象中。');
      }
      const parsedParts = JSON.parse(parts.trim() || '{}');
      if (!parsedParts || typeof parsedParts !== 'object' || Array.isArray(parsedParts)) throw Error('样式部位需要使用 JSON 对象。');
      return { ...fields, name: fields.name.trim(), parts: parsedParts, optionsSchema: { ...optionsSchema, type: 'object', properties },
        contentFields: contentDefinition(contentRows), storageKeys: storageDefinition(storageRows) };
    } catch (error) {
      state.error = error instanceof SyntaxError ? '请检查参数和样式部位的 JSON 格式。' : error.message;
      state.pane = 'parameters';
    }
  }

  async function request(state, operation, pending = '正在加载…') {
    if (state.busy) return;
    state.busy = pending;
    state.error = '';
    try { await operation(); }
    catch (error) {
      const invalid = error?.response?.errors?.[0];
      const pointer = invalid?.source?.pointer;
      const message = errors[invalid?.code] ?? '请求失败，请重试。';
      const parameter = pointer?.split('/')[1];
      if (Object.hasOwn(parameterErrors, parameter)) {
        state.pane = 'parameters';
        state.error = parameterErrors[parameter];
      } else if (pointer === '/source' || pointer === '/name') {
        state.pane = 'source';
        state.error = pointer === '/source' ? '请检查 JS 源码。文件大小上限为 256 KB。' : '请输入有效的模板名称。';
      } else if (pointer || errors[invalid?.code] || !state.record) {
        state.error = message;
      } else notifyError(message);
      if (invalid?.code === 'template_identity_conflict') state.latest = undefined;
      if (invalid?.code === 'template_revision_conflict' && state.record?.draftRevision !== undefined) {
        state.latest = undefined;
        try {
          const { data } = await api(path(state.record), 'GET', undefined, quiet);
          if (data.templateId === state.record.templateId) state.latest = data;
          else state.error = errors.template_identity_conflict;
        }
        catch { /* The local input is available for recovery. */ }
      }
    } finally {
      state.busy = false;
      m.redraw();
    }
  }

  function remember(state, record) {
    state.record = record;
  }

  function save(state, publish) {
    if (state.uploading || state.busy) return;
    if (publish) {
      if (!state.fields.name.trim() || !state.fields.source.trim()) {
        state.error = '请填写模板名称和 JS 源码。';
        state.pane = 'source';
        return;
      }
      if (!state.preview?.ready || state.preview.error || !matchesPreview(state.fields, state.preview)) {
        const attempt = matchesPreview(state.fields, state.preview) && !state.preview.ready && !state.preview.error
          ? state.preview : preview(state);
        if (attempt) state.publishAfterPreview = { attempt, input: { ...state.fields } };
        return;
      }
    }
    request(state, async () => {
      const fields = draft(state);
      if (!fields) return;
      if (!fields.name || !fields.source.trim()) {
        state.error = '请填写模板名称和 JS 源码。';
        state.pane = 'source';
        return;
      }
      const current = state.record;
      const snapshot = { ...state.fields };
      if (dirty(state) || current.draftRevision === undefined) {
        const exists = current.draftRevision !== undefined;
        const { data } = await api(exists ? path(current) : endpoint, exists ? 'PATCH' : 'POST', {
          ...fields, ...(exists ? draftIdentity(current) : current.key ? { key: current.key } : {}),
        }, quiet);
        remember(state, data);
        state.saved = snapshot;
        state.latest = undefined;
      }
      if (dirty(state)) {
        state.error = '草稿已保存。编辑器有新的输入，请确认后再次保存或发布。';
        return;
      }
      if (publish) {
        const saved = state.record;
        remember(state, (await api(path(saved) + '/publications', 'POST', draftIdentity(saved), quiet)).data);
      }
      notifySuccess(publish ? '模板已发布。' : '模板草稿已保存。');
    }, publish ? '正在发布模板…' : '正在保存草稿…');
  }

  function activate(state, releaseId) {
    request(state, async () => {
      const record = state.record;
      remember(state, (await api(path(record) + '/active', 'PUT', { templateId: record.templateId, releaseId }, quiet)).data);
      notifySuccess(releaseId ? '线上版本已切换。' : '模板已停用。');
    }, releaseId ? '正在切换线上版本…' : '正在停用模板…');
  }

  function leaveEditor(state) {
    closeFixtureSelection(state.preview);
    state.record = state.preview = state.latest = state.lastPreview = undefined;
    state.publishAfterPreview = undefined;
    state.error = '';
    state.focusHeading = true;
  }

  function archive(state, archived) {
    if (archived && !window.confirm('归档后停止新销售，已有展柜与已购款式仍可使用。确认归档？')) return;
    request(state, async () => {
      const record = state.record;
      remember(state, (await api(path(record) + '/archive', 'PUT', { ...draftIdentity(record), archived }, quiet)).data);
      notifySuccess(archived ? '模板版本已归档。' : '模板版本已恢复。');
    });
  }

  async function removeDraft(state) {
    const record = state.record;
    if (!window.confirm('删除「' + record.draft.name + '」的草稿？')) return;
    await request(state, async () => {
      await api(path(record), 'DELETE', draftIdentity(record), quiet);
      leaveEditor(state);
      notifySuccess('模板草稿已删除。');
    });
    if (!state.record) state.load();
  }

  function loadMoreReleases(state) {
    request(state, async () => {
      const record = state.record;
      const next = encodeURIComponent(record.nextReleaseCursor);
      const { data, meta } = await api(path(record) + '/releases?cursor=' + next, 'GET', undefined, quiet);
      remember(state, { ...record, releases: [...record.releases, ...data], nextReleaseCursor: meta.nextCursor });
    });
  }

  function preview(state, focusPreview = true) {
    state.publishAfterPreview = undefined;
    state.error = '';
    const fields = draft(state);
    if (!fields) return;
    const options = Object.fromEntries(Object.entries(state.preview?.options ?? {}).filter(([key, value]) => {
      const spec = fields.optionsSchema.properties[key];
      return spec && (spec.type === 'integer' ? Number.isInteger(value) && value >= (spec.minimum ?? -Infinity)
        && value <= (spec.maximum ?? Infinity) : typeof value === spec.type && (!spec.enum || spec.enum.includes(value)));
    }));
    const fixtures = Object.fromEntries(Object.entries(fields.contentFields).map(([key, spec]) => {
      const choices = fixtureChoices(spec);
      const saved = state.preview?.fixtures;
      const prior = saved && Object.hasOwn(saved, key) ? saved[key] : undefined;
      const selected = prior === undefined ? choices.slice(0, Math.min(spec.maxItems, 2)).map(({ id, title }) => ({ id, caption: title }))
        : prior.filter(item => choices.some(choice => choice.id === item.id)).slice(0, spec.maxItems);
      return [key, selected];
    }));
    closeFixtureSelection(state.preview);
    state.preview = { draft: fields, input: { ...state.fields }, options, fixtures, key: ++state.previewSequence };
    if (focusPreview && matchMedia('(max-width: 960px)').matches) {
      state.pane = 'preview';
      state.focusPreview = true;
    }
    return state.preview;
  }

  function fixtureChoices(spec) {
    return spec.type === 'images' ? imageFixtures : postFixtures.filter(row => spec.scope === 'all' || row.scope === spec.scope);
  }

  function fixtureContent(current, example) {
    return Object.fromEntries(Object.entries(current.draft.contentFields).map(([key, spec]) => {
      const selected = example === 'empty' ? [] : current.fixtures[key];
      if (spec.type === 'ownPosts') return [key, selected.map(({ id }) => id)];
      return [key, selected.map(({ id, caption }) => ({
        id, url: sampleImage(id), caption: spec.captions ? caption ?? '' : '',
      }))];
    }));
  }

  function closeFixtureSelection(current, selected) {
    const selection = current?.selection;
    if (!selection) return;
    current.selection = undefined;
    selection.resolve?.(selected);
    if (selection.trigger) requestAnimationFrame(() => { if (selection.trigger.isConnected) selection.trigger.focus(); });
  }

  function openFixtureSelection(current, key, items, trigger, resolve) {
    closeFixtureSelection(current);
    current.fixturesOpen = true;
    current.selection = { key, trigger, resolve, items: items.map(item => ({ ...item })) };
  }

  function pickFixture(state, current, key) {
    if (state.preview !== current || !matchesPreview(state.fields, current) || !Object.hasOwn(current.draft.contentFields, key)) return;
    return new Promise(resolve => {
      openFixtureSelection(current, key, state.example === 'empty' ? [] : current.fixtures[key], undefined, resolve);
      m.redraw();
    });
  }

  function fixturePicker(state, current) {
    const definitions = Object.entries(current.draft.contentFields);
    if (!definitions.length) return null;
    const selection = current.selection;
    const spec = selection && current.draft.contentFields[selection.key];
    return m('details.ExtShowcaseStudio-fixtures', {
      open: Boolean(current.fixturesOpen),
      ontoggle: ({ currentTarget }) => {
        current.fixturesOpen = currentTarget.open;
        if (!current.fixturesOpen) closeFixtureSelection(current);
      },
    }, [
      m('summary', '选择样例内容'),
      m('div.ExtAdmin-stack', definitions.map(([key, definition]) => m('.ExtAdmin-row', { key }, [
        m('span', definition.label + ' · ' + (current.fixtures[key]?.length ?? 0) + ' 项'),
        m('button.Button[type=button]', {
          'aria-expanded': String(selection?.key === key), 'aria-label': '选择样例 ' + definition.label,
          onclick: event => openFixtureSelection(current, key, current.fixtures[key], event.currentTarget),
        }, '选择'),
      ]))),
      selection && spec ? m('div', m('fieldset.ExtShowcaseStudio-fixturePicker', {
        key: selection.key, oncreate: ({ dom }) => dom.querySelector('input')?.focus(),
      }, [
        m('legend', spec.label + '（最多 ' + spec.maxItems + ' 项）'),
        m('div.ExtAdmin-stack', fixtureChoices(spec).map(row => {
          const chosen = selection.items.find(item => item.id === row.id);
          return m('.ExtShowcaseStudio-fixture', { key: row.id }, [
            m('label', [
              m('input[type=checkbox]', {
                checked: Boolean(chosen), disabled: !chosen && selection.items.length >= spec.maxItems,
                onchange: event => {
                  selection.items = event.target.checked ? [...selection.items, { id: row.id, caption: row.title }]
                    : selection.items.filter(item => item.id !== row.id);
                },
              }),
              row.url ? m('img', { src: row.url, alt: '' }) : null, m('span', row.title),
            ]),
            chosen && spec.captions ? field('图片说明', chosen.caption, value => { chosen.caption = value; }, { maxlength: 100 }) : null,
          ]);
        })),
        m('.ExtAdmin-toolbar', [
          button('取消', () => closeFixtureSelection(current)),
          button('应用样例', () => {
            current.fixtures = { ...current.fixtures, [selection.key]: selection.items };
            if (state.example === 'empty') state.example = 'normal';
            closeFixtureSelection(current, selection.items.map(item => item.id));
          }, false, true),
        ]),
      ])) : null,
    ]);
  }

  function sampleItems(type, example) {
    if (example === 'empty') return [];
    if (type === 'wiki-collection') {
      const [first, ...rest] = window.ExtTemplatePreview.sampleCollection;
      return [example === 'long' ? { ...first, title: '穿过遥远山脉的末班列车和每个深夜仍然等待的旅客' } : first, ...rest];
    }
    if (type !== 'wiki') return [{
      id: '1', title: example === 'long' ? '供窄屏测试的一条较长标题和示例内容' : typeLabel(type) + '样例',
      meta: '公开示例', description: '这是一条供试用的内容。', discussionId: '1', number: 1, icon: 'star',
      time: '2026-01-01T00:00:00Z', trackCount: 4, ...(type === 'anime-grid' ? { slot: 4 } : {}),
    }];
    return [
      { id: '1', title: example === 'long' ? '星河旅店与遥远星际渡口的节日以及地图更新记录' : '星河旅店', meta: '游戏',
        description: '在星际渡口经营旅店的模拟游戏。' },
      { id: '2', title: '午后远航', meta: '动画', description: '三位朋友沿海岸完成一次短途航行。' },
      { id: '3', title: '城市声景档案', meta: '企划', description: '收集雨声、站台广播和市集录音。' },
    ];
  }

  function previewPane(state) {
    const attempt = state.preview;
    const failed = attempt?.error;
    const current = failed ? state.lastPreview : attempt;
    const fields = current?.draft;
    const schema = fields?.optionsSchema;
    const legacyType = (fields ?? state.fields).type !== 'custom';
    const settings = failed && current ? current.settings : { width: state.width, theme: state.theme, example: state.example };
    const options = schema ? Object.fromEntries(Object.entries(schema.properties).map(([name, spec]) =>
      [name, current.options[name] ?? spec.default])) : {};
    const stale = attempt && !matchesPreview(state.fields, attempt);
    return m('section.ExtAdmin-panel.ExtAdmin-stack.ExtShowcaseStudio-preview[aria-label=模板预览]', [
      m('h3', focusHeading(state, 'focusPreview'), failed && current ? '上次通过的预览' : '模板预览'),
      m('fieldset.ExtShowcaseStudio-previewControls', { disabled: !!failed }, [
        select('宽度', settings.width, [['full', '自适应'], ['390', '390 px'], ['320', '320 px']], value => { state.width = value; }),
        select('配色', settings.theme, [['light', '白天'], ['dark', '黑夜']], value => { state.theme = value; }),
        legacyType || Object.keys(fields?.contentFields ?? {}).length ? select('样例', settings.example,
          legacyType ? [['normal', '常规'], ['long', '长标题'], ['empty', '空列表']] : [['normal', '已选样例'], ['empty', '空自选内容']],
          value => { state.example = value; }) : null,
      ]),
      !legacyType && !stale && !failed ? m('p.ExtAdmin-meta', '以访客身份读取论坛 API。选中的样例帖子使用示例数据。') : null,
      failed ? m('.ExtShowcaseStudio-diagnostic[role=alert]', [
        m('strong', '预览失败'),
        m('p', failed),
        !stale && attempt.diagnostic?.line ? button('定位第 ' + attempt.diagnostic.line + ' 行', () => {
          state.pane = 'source';
          state.jump = { line: attempt.diagnostic.line, column: attempt.diagnostic.column };
        }) : null,
      ]) : stale ? m('p.ExtAdmin-meta[role=status]', '当前展示上次运行的结果。') : null,
      current ? m('div', m(window.ExtTemplatePreview, {
        key: current.key, source: fields.source, title: state.fields.name.trim() || '展柜预览', template: fields,
        items: legacyType ? sampleItems(fields.type, settings.example) : [], content: fixtureContent(current, settings.example), samplePosts: true,
        contentContext: !failed && !stale && Object.keys(fields.contentFields).length ? {
          pick: key => pickFixture(state, current, key), sampleImage,
        } : undefined,
        options, theme: settings.theme,
        width: Number(settings.width) || undefined,
        onready: () => {
          if (state.preview === current && !current.error) {
            current.ready = true;
            state.lastPreview = { ...current, options, settings };
            if (state.publishAfterPreview?.attempt === current) {
              const { input } = state.publishAfterPreview;
              state.publishAfterPreview = undefined;
              if (matchesInput(state.fields, input)) save(state, true);
            }
          }
        },
        onerror: (message, diagnostic) => {
          if (state.preview !== current || current.error) return;
          closeFixtureSelection(current);
          current.error = String(message || '模板预览失败。');
          current.diagnostic = diagnostic;
          if (state.publishAfterPreview?.attempt === current) state.publishAfterPreview = undefined;
          m.redraw();
        },
      })) : m('p.ExtAdmin-meta', '运行预览后可试用展柜交互。'),
      !failed && schema && Object.keys(schema.properties).length
        ? m('details', [m('summary', '试调参数'), schemaFields(schema, current.options)]) : null,
      !failed && current ? fixturePicker(state, current) : null,
    ]);
  }

  function downloadSource(record, source) {
    const url = URL.createObjectURL(new Blob([source], { type: 'text/javascript' }));
    const link = document.createElement('a');
    link.href = url;
    link.download = (record.key ?? 'showcase') + '.mjs';
    link.click();
    setTimeout(() => URL.revokeObjectURL(url), 0);
  }

  function contentSettings(state) {
    const rows = state.fields.contentRows;
    const update = (row, patch) => { state.fields.contentRows = rows.map(item => item === row ? { ...item, ...patch } : item); };
    const add = () => {
      const keys = new Set(rows.map(row => row.key));
      let key = 'images';
      for (let suffix = 2; keys.has(key); suffix++) key = 'images' + suffix;
      state.fields.contentRows = [...rows, { key, type: 'images', label: '我的图片', maxItems: 4, captions: false, scope: 'all',
        serial: ++state.fieldSequence }];
    };
    let definition;
    try { definition = pretty(contentDefinition(rows)); } catch { /* Invalid rows will be explained near the form. */ }
    return m('section.ExtShowcaseStudio-contentFields.ExtAdmin-stack[aria-label=展柜内容]', [
      m('.ExtShowcaseStudio-editorHeading', [
        m('h3', '展柜内容'),
        button('添加内容字段', add, rows.length >= contentFieldLimit),
      ]),
      rows.length ? m('div.ExtAdmin-stack', rows.map(row => m('fieldset.ExtShowcaseStudio-contentField', { key: row.serial }, [
        m('legend', row.label || '内容字段'),
        m('.ExtShowcaseStudio-contentGrid', [
          field('显示名称', row.label, value => update(row, { label: value }), { maxlength: 60 }),
          field('JS 键名', row.key, value => update(row, { key: value }), { maxlength: 40, spellcheck: false }),
          select('内容类型', row.type, contentTypes, value => {
            const previousName = contentTypes.find(([type]) => type === row.type)?.[1];
            const defaultName = contentTypes.find(([type]) => type === value)?.[1];
            update(row, { type: value, label: row.label === previousName ? defaultName : row.label });
          }),
          field('最多可选', row.maxItems, value => update(row, { maxItems: value }), { type: 'number', step: 1, min: 1, max: contentItemLimit }),
        ]),
        m('.ExtAdmin-toolbar', [
          row.type === 'images' ? toggle('允许填写图片说明', row.captions, value => update(row, { captions: value }))
            : select('帖子范围', row.scope, postScopes, value => update(row, { scope: value })),
          m('button.Button.Button--link[type=button]', { 'aria-label': '移除 ' + (row.label || row.key || '内容字段'),
            onclick: () => { state.fields.contentRows = rows.filter(item => item !== row); },
          }, '移除'),
        ]),
      ]))) : m('p.ExtAdmin-meta', '添加字段后，主页主人可以选自己的图片或帖子。'),
      rows.length ? m('details.ExtShowcaseStudio-contentDefinition', [
        m('summary', '查看 JS 读取方式与 JSON'),
        m('p', [m('code', 'attrs.content'), ' 按字段键读取。图片项包含 ', m('code', 'id、url、caption'),
          '，帖子项是 ID。用 ', m('code', 'api.get("/posts", { filter: { id: ids.join(",") }, include: "discussion" })'),
          ' 读取当前访客可读的帖子详情。']),
        definition ? m('pre', definition) : m('p.ExtAdmin-meta', '请先完成字段设置。'),
      ]) : null,
    ]);
  }

  function storageSettings(state) {
    const rows = state.fields.storageRows;
    const update = (row, patch) => { state.fields.storageRows = rows.map(item => item === row ? { ...item, ...patch } : item); };
    const add = () => {
      const keys = new Set(rows.map(row => row.key.trim()));
      let key = 'state';
      for (let suffix = 2; keys.has(key); suffix++) key = 'state' + suffix;
      state.fields.storageRows = [...rows, { key, publish: false, serial: ++state.storageSequence }];
    };
    return m('section.ExtShowcaseStudio-storage.ExtAdmin-stack[aria-label=组件存储]', [
      m('.ExtShowcaseStudio-editorHeading', [m('h3', '组件存储'), button('添加存储字段', add, rows.length >= storageKeyLimit)]),
      m('p.ExtAdmin-meta', '每张展柜独立保存。公开展柜发布后，勾选的值对访客可见。'),
      rows.length ? m('ul.ExtAdmin-list', rows.map(row => m('li.ExtAdmin-row.ExtShowcaseStudio-storageRow', { key: row.serial }, [
        field('JS 键名', row.key, value => update(row, { key: value }), { maxlength: 40, spellcheck: false }),
        toggle('随主页公开', row.publish, value => update(row, { publish: value })),
        m('button.Button.Button--link[type=button]', { 'aria-label': '移除 ' + (row.key || '存储字段'),
          onclick: () => { state.fields.storageRows = rows.filter(item => item !== row); },
        }, '移除'),
      ]))) : null,
    ]);
  }

  async function importSource(state, input) {
    const file = input.files[0];
    if (!file) return;
    const fields = state.fields;
    const sourceBeforeUpload = fields.source;
    state.uploading = true;
    try {
      if (file.size > 262144) {
        state.error = '文件大小上限为 256 KB。';
        return;
      }
      const source = await file.text();
      if (state.fields !== fields) return;
      if (fields.source === sourceBeforeUpload) fields.source = source;
      else state.error = '读取文件期间已修改代码。请重新选择文件以替换。';
    } catch { if (state.fields === fields) state.error = '无法读取文件，请重新选择。'; }
    finally {
      if (state.fields === fields) state.uploading = false;
      input.value = '';
      m.redraw();
    }
  }

  function editor(state, openShowcaseShop) {
    const { fields, record } = state;
    const set = key => value => { fields[key] = value; };
    const active = record.activeReleaseId;
    const revisions = record.releases ?? [];
    const canDesign = app.forum.attribute('extCanDesignStyles') && app.forum.attribute('extCanManageShop');
    const hasChanges = dirty(state);
    const hasDraft = record.draftRevision !== undefined;
    const canPublish = hasChanges || !revisions.some(release => release.revision === record.draftRevision);
    const working = !!state.busy || state.uploading;
    const failedCheck = !!state.preview?.error && matchesPreview(fields, state.preview);
    const run = () => { if (!working) preview(state); };
    const tabs = m('nav.ExtShowcaseStudio-tabs', { 'aria-label': '模板编辑区域' },
      [['source', '代码'], ['parameters', '参数'], ['preview', '预览']].map(([id, label]) => m('button.Button[type=button]', {
      key: id, 'aria-pressed': String(state.pane === id), onclick: () => { state.pane = id; },
    }, label)));
    const runStatus = !state.preview ? '待预览' : !matchesPreview(fields, state.preview) ? '改动待预览'
      : state.preview.error ? '预览失败' : state.preview.ready ? '预览通过' : '正在运行预览…';
    return [
      m('.ExtAdmin-heading', [
        m('div', [m('h2', focusHeading(state), record.draft?.name || '新建展柜模板'),
          record.key ? m('p.ExtAdmin-meta.ExtShowcaseStudio-status',
            record.version ? '模板版本 ' + record.version + ' · ' + status(record) : '新模板版本') : null]),
        button('返回列表', () => {
          if (hasChanges && !window.confirm('尚未保存模板修改。返回列表？')) return;
          leaveEditor(state);
          state.load();
        }, working),
      ]),
      m('.ExtShowcaseStudio-toolbar', [
        m('.ExtAdmin-toolbar', [
          button('运行预览', run, working),
          button('保存草稿', () => save(state, false), working || !!state.publishAfterPreview || hasDraft && !hasChanges),
          button('发布模板', () => save(state, true), working || !!state.publishAfterPreview || !canPublish || failedCheck, true),
        ]),
        m('p.ExtAdmin-meta[role=status]', state.busy || (state.uploading ? '正在读取文件…'
          : state.publishAfterPreview ? '正在检查当前代码…'
            : [runStatus, hasChanges || !hasDraft ? '未保存' : '已保存'].join(' · '))),
      ]),
      state.error ? m('p[role=alert].ExtShowcaseStudio-error', state.error) : null,
      state.latest ? button('载入服务器草稿', () => {
        if (window.confirm('载入服务器草稿会替换当前输入。继续载入？')) openEditor(state, state.latest);
      }, working) : null,
      tabs,
      m('div.ExtShowcaseStudio', { 'data-pane': state.pane }, [
        m('fieldset.ExtAdmin-panel.ExtAdmin-stack.ExtShowcaseStudio-fields', { disabled: working }, [
          record.key && fields.type !== 'custom' ? m('p.ExtAdmin-meta', '展柜类型 · ' + typeLabel(fields.type)) : null,
          m('.ExtShowcaseStudio-source[aria-label=模板代码]', [
            field('模板名称', fields.name, set('name'), { maxlength: 80 }),
            m('.ExtShowcaseStudio-editorHeading', [
              m('h3', 'Mithril JS'),
              m('.ExtShowcaseStudio-fileTools', [
                m('label.Button.Button--link.ExtShowcaseStudio-import', ['导入 JS', m('input[type=file]', {
                  accept: '.js,.mjs,text/javascript', 'aria-label': '导入 JS 文件',
                  onchange: ({ currentTarget }) => importSource(state, currentTarget),
                })]),
                m('button.Button.Button--link[type=button]', {
                  onclick: () => downloadSource(record, fields.source), disabled: !fields.source.trim(),
                }, '下载 JS'),
              ]),
            ]),
            m(window.ExtTemplateCodeEditor, {
              label: 'Mithril JS 模块', value: fields.source, oninput: set('source'), language: 'javascript',
              onrun: run, jump: state.jump, readonly: working,
            }),
            m('.ExtShowcaseStudio-editorFooter', [
              m('details', [m('summary', '模板 API'),
                m('p', [m('code', 'api.get(path, query)'), ' 读取论坛 API。Wiki 接口返回 ',
                  m('code', 'data'), ' 和 ', m('code', 'meta.nextCursor'), '。']),
                m('p', ['异步请求完成后调用 ', m('code', 'm.redraw()'), '。', m('code', 'attrs.ownerId'),
                  ' 是主页主人 ID，在后台和商城试用时为 ', m('code', 'null'), '。']),
                m('p', [m('code', 'part(name)'), ' 标记可换肤部位，名称与「参数」中的部位一致。']),
                m('p', [m('code', 'attrs.content'), ' 读取照片和帖子。', m('code', 'content.writable'), ' 为真时，按钮可调用 ',
                  m('code', 'await content.pick(key)'), ' 打开当前字段的选择器。']),
                m('p', [m('code', 'await resources.image(idOrUrl)'), ' 生成站内附件的图片预览地址。持久化时保存附件 ID。']),
                m('p', [m('code', 'await storage.get(key)'), ' 读取已声明的字段。', m('code', 'storage.writable'), ' 为真时，可用 ',
                  m('code', 'storage.set(key, value)'), ' 和 ', m('code', 'storage.delete(key)'), ' 保存和删除 JSON 值。试用使用临时数据。']),
              ]),
              m('span.ExtAdmin-meta.ExtShowcaseStudio-shortcut', [m('kbd', 'Ctrl'), ' / ', m('kbd', '⌘'), ' + ', m('kbd', 'Enter'), ' 预览']),
            ]),
          ]),
          m('.ExtShowcaseStudio-parameters[aria-label=模板参数]', [
            revisions.length ? m('p.ExtAdmin-meta', '修改现有字段的类型、取值范围或公开方式时，请新建模板版本。') : null,
            !record.key ? m('details', [
              m('summary', '基础展柜类型'),
              select('继承内容', fields.type, baseChoices(), set('type')),
              m('p.ExtAdmin-meta', '选择内置展柜可复用其内容。首次保存后固定。'),
            ]) : null,
            select('使用方式', fields.availability, [['style', '随款式提供'], ['direct', '可直接使用']], set('availability')),
            toggle('组件自行绘制标题栏', fields.customHeader, set('customHeader')),
            contentSettings(state),
            storageSettings(state),
            m(window.ExtTemplateSettings, {
              schema: fields.schema, parts: fields.parts, onchange: (key, value) => { fields[key] = value; },
            }),
          ]),
        ]),
        previewPane(state),
      ]),
      hasDraft ? m('div.ExtAdmin-panel.ExtAdmin-stack.ExtShowcaseStudio-actions[aria-label=版本操作]', [
        active && canPublish ? m('p.ExtAdmin-meta', '发布后，所有使用此模板版本的展柜和已购款式都会使用更新后的代码。') : null,
        m('.ExtAdmin-toolbar', [
          active && !record.archived && canDesign && openShowcaseShop ? button(hasChanges ? '用线上版做款式' : '用这个模板做款式', () => {
            openShowcaseShop({ key: record.key, version: record.version, request: Date.now() });
          }, working) : null,
          button('复制为新模板', () => {
            const fields = draft(state);
            if (!fields) return;
            const copy = [...fields.name].slice(0, 74).join('') + '（副本）';
            openEditor(state, { draft: { ...fields, name: copy } });
          }, working),
          button(record.archived ? '恢复归档' : '归档模板版本', () => archive(state, !record.archived), working),
          !record.hasReleases ? button('删除草稿', () => removeDraft(state), working) : null,
        ]),
        revisions.length ? m('details', [
          m('summary', '发布记录与停用'),
          m('p.ExtAdmin-meta', record.key),
          m('ul.ExtAdmin-list', revisions.map(release => m('li.ExtAdmin-row', { key: release.id }, [
            m('span', ['发布记录 #' + release.id, release.publishedAt ? ' · ' + new Date(release.publishedAt).toLocaleString() : '',
              release.publishedBy ? ' · 发布者 #' + release.publishedBy : '']),
            release.id === active ? m('span.ExtAdmin-meta', '当前线上版')
              : button('恢复到此版', () => {
                if (window.confirm('后续访问将使用此版本。恢复模板？')) activate(state, release.id);
              }, working),
          ]))),
          m('.ExtAdmin-toolbar', [
            record.nextReleaseCursor ? button('更多发布记录', () => loadMoreReleases(state), working) : null,
            active ? button('停用模板', () => {
              if (window.confirm('停用将暂停依赖此模板的销售，已装备的展柜会显示基础外观。确认停用？')) activate(state, null);
            }, working) : null,
            button('用当前内容新建版本', () => {
              state.record = { key: record.key, draft: record.draft };
              state.saved = undefined;
              state.error = '';
              state.pane = 'parameters';
              state.focusHeading = true;
            }, working),
          ]),
        ]) : null,
      ]) : null,
    ];
  }

  const TemplateAdmin = {
    oninit({ state }) {
      state.previewSequence = 0;
      state.scope = 'active';
      state.query = state.term = '';
      state.load = cursor => request(state, async () => {
        const query = new URLSearchParams({ state: state.scope, q: state.term });
        if (cursor) query.set('cursor', cursor);
        const { data, meta } = await api(endpoint + '?' + query, 'GET', undefined, quiet);
        state.rows = cursor ? [...state.rows, ...data] : data;
        state.nextCursor = meta?.nextCursor;
      });
      state.warnBeforeUnload = event => {
        if (!state.record || !dirty(state)) return;
        event.preventDefault();
        event.returnValue = '';
      };
      window.addEventListener('beforeunload', state.warnBeforeUnload);
      state.load();
    },
    onremove({ state }) {
      closeFixtureSelection(state.preview);
      window.removeEventListener('beforeunload', state.warnBeforeUnload);
    },
    view({ state, attrs }) {
      return m('section.ExtAdmin-page.ExtAdmin-stack', state.record ? editor(state, attrs.openShowcaseShop) : [
        m('.ExtAdmin-heading', [m('h2', focusHeading(state), '展柜模板'), button('新建模板', () => {
          openEditor(state, { draft: { name: '', type: 'custom', source: initialSource, optionsSchema: initialSchema, parts: initialParts } });
          preview(state, false);
        }, state.busy, true)]),
        m('form.ExtAdmin-toolbar.ExtShowcaseStudio-filters', { onsubmit: event => { event.preventDefault(); state.term = state.query; state.load(); } }, [
          m('.ExtShowcaseStudio-search', [
            field('搜索模板', state.query, value => { state.query = value; }, { type: 'search', maxlength: 96, placeholder: '名称或标识' }),
            m('button.Button[type=submit]', { disabled: state.busy }, '搜索'),
          ]),
          select('状态', state.scope, [['active', '未归档'], ['archived', '已归档']], value => {
            if (state.busy) return;
            state.scope = value;
            state.rows = [];
            state.nextCursor = null;
            state.load();
          }),
        ]),
        state.busy ? m('p[role=status]', state.busy) : null,
        state.error ? m('.ExtAdmin-toolbar', [m('span[role=alert]', state.error), button('重试', () => state.load(), state.busy)]) : null,
        state.rows?.length ? m('ul.ExtAdmin-list', state.rows.map(group => m('li.ExtAdmin-panel', { key: group.key },
          m('details.ExtShowcaseStudio-contracts', { open: group.contracts.length === 1 }, [
            m('summary', [group.name, m('small.ExtAdmin-meta', ' · ' + group.contracts.length + ' 个模板版本')]),
            m('ul.ExtAdmin-list', group.contracts.map(row => m('li.ExtAdmin-row', { key: row.templateId }, [
              m('span.ExtAdmin-meta', (row.name === group.name ? '' : row.name + ' · ') + '模板版本 ' + row.version + ' · ' + status(row)),
              button('编辑', () => request(state, async () => {
                const { data } = await api(path(row), 'GET', undefined, quiet);
                if (data.templateId !== row.templateId) {
                  state.error = errors.template_identity_conflict;
                  return;
                }
                openEditor(state, data);
              }), state.busy),
            ]))),
          ])))) : !state.busy && state.rows ? m('p.ExtAdmin-meta', '没有符合条件的模板。') : null,
        state.nextCursor && !state.busy ? button('加载更多', () => state.load(state.nextCursor)) : null,
      ]);
    },
  };

  tab('admin', 'showcase-templates', '展柜模板', TemplateAdmin);
})();
module.exports = {};
