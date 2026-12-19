(() => {
  'use strict';
  let selectedPlayers = null;

  const pathKey = value => encodeURIComponent(String(value));
  const stringify = value => JSON.stringify(value ?? null, null, 2);
  const blankSchema = () => ({ type: 'object', properties: {} });
  const errorLabels = {
    runtime_unavailable: '尚未配置 Lua 执行器。',
    runtime_timeout: 'Lua 执行超时。',
    syntax_error: 'Lua 脚本有语法错误。',
    script_error: 'Lua 脚本执行失败。请检查代码及声明的 API。',
    draft_changed: '草稿已有变化。请重新打开后再操作。',
    binding_changed: '绑定已被更新。请重新载入绑定列表后再保存。',
    binding_exists: '绑定标识或同一范围的判定钩子已存在。',
    binding_paused: '绑定已暂停。',
    binding_archived: '请先恢复已归档的绑定。',
    binding_pause_required: '请先暂停绑定，再将它归档。',
    invalid_binding: '请检查绑定的版本、范围和执行间隔。',
    invalid_trigger_mode: '所选钩子不适用于当前运行方式。',
    invalid_scope: '作用域请填写 * 或类型与标识，例如 wiki:12。',
    invalid_grant: '请检查绑定的授权范围和配额。',
    script_version_required: '请选择已发布的脚本版本。',
    library_version_required: '共享库引用需要指向已发布的共享库版本。',
    version_not_found: '找不到指定的发布版本。',
    script_exists: '此脚本标识已被使用。',
    script_archived: '此脚本已归档。恢复后即可编辑或新增引用。',
    script_in_use: '此脚本已有发布版、试运行或引用，可以将它归档。',
    invalid_key: '标识应以小写字母开头，只能包含小写字母、数字、点、下划线和连字符。',
    invalid_schema_value: '参数或返回值不符合定义。',
    invalid_schema: '请检查参数定义。',
    unknown_api: '声明的 API 当前不可用。请刷新目录并核对 API 名称。',
    api_version_unavailable: '声明的 API 版本当前不可用。',
    api_stage_denied: '该 API 不能在当前钩子阶段调用。',
    plan_changed: '计划或操作者已变化，请重新生成预览。',
    plan_expired: '计划已过期，请重新生成预览。',
    plan_conflict: '部分目标已变化，执行停在冲突项。',
    execution_failed: '运行失败，请查看下方的步骤和结果。',
    transaction_retry: '暂时无法写入，系统会自动重试。',
    delivery_failed: '事件处理失败，可以重试。',
    event_not_failed: '这条事件的状态已更新，请刷新列表。',
    invalid_field: '请检查表单中的填写内容。',
    required_field: '请填写必填项。',
    invalid_json: '请检查填写的 JSON 格式。',
  };

  const titleOf = item => item.title || item.name || item.key;
  const isObject = value => value !== null && typeof value === 'object' && !Array.isArray(value);
  const object = value => isObject(value) ? value : {};
  const list = value => Array.isArray(value) ? value : [];
  const draftPath = key => '/scripts/' + pathKey(key);
  const runPath = id => '/runs/' + pathKey(id);
  const bindingPath = key => '/bindings/' + pathKey(key);
  const queryPath = (path, params) => {
    const query = new URLSearchParams(Object.entries(params).filter(([, value]) => value != null && value !== ''));
    return query.size ? path + '?' + query : path;
  };
  const hasKey = (object, key) => Object.hasOwn(object, key);
  const describeError = (code, fallback) => hasKey(errorLabels, code) ? errorLabels[code] : fallback;
  class FormError extends Error {}

  function registryEntries(entries) {
    return list(entries).filter(record => record?.name).sort((a, b) => a.name.localeCompare(b.name));
  }

  function parseObject(text, label) {
    let value;
    try {
      value = JSON.parse(text);
    } catch {
      throw new FormError(label + '需要使用有效的 JSON。');
    }
    if (!isObject(value)) throw new FormError(label + '需要是 JSON 对象。');
    return value;
  }

  function errorMessage(error) {
    const code = error?.response?.errors?.[0]?.code;
    if (hasKey(errorLabels, code)) return errorLabels[code];
    if (error?.status === 401) return '请重新登录后再试。';
    if (error?.status === 403) return '当前账号没有执行该操作的权限。';
    if (error?.status === 404) return '找不到这条记录，请刷新列表后再试。';
    if (error?.status === 409) return '这条记录已更新，请重新打开后再试。';
    if (error?.status === 422) return '提交内容有误，请检查后再试。';
    if (error?.status === 503) return '执行器暂不可用，请检查 Lua 运行时配置。';
    if (error instanceof SyntaxError) return errorLabels.invalid_json;
    if (error instanceof FormError) return error.message;
    return '请求失败，请稍后重试。';
  }

  function showLocalError(error) {
    if (!error?.alert) app.alerts.show({ type: 'error' }, errorMessage(error));
  }

  function action(label, onclick, attrs = {}, appearance = '') {
    return m('button.Button' + appearance, { type: 'button', onclick, ...attrs }, label);
  }

  function field(label, control, hint) {
    return m('label.ExtLua-field', [
      m('span.ExtLua-label', label),
      control,
      hint ? m('small.helpText', hint) : null,
    ]);
  }

  function input(value, change, attrs = {}) {
    return m('input.FormControl', { ...attrs, value: value ?? '', oninput: event => change(event.target.value) });
  }

  function select(value, change, options, attrs = {}) {
    return m('select.FormControl', { ...attrs, value: value ?? '', onchange: event => change(event.target.value) },
      options.map(([id, label]) => m('option', { value: id, key: id }, label)));
  }

  function textarea(value, change, attrs = {}) {
    return m('textarea.FormControl.ExtLua-textarea', {
      ...attrs,
      value,
      spellcheck: false,
      oninput: event => change(event.target.value),
    });
  }

  function details(title, value) {
    return m('details.ExtLua-details', [m('summary', title), m('pre', stringify(value))]);
  }

  function defaults(schema) {
    const entries = Object.entries(object(schema?.properties));
    return Object.fromEntries(entries.filter(([, property]) => hasKey(object(property), 'default')).map(([key, property]) => [key, property.default]));
  }

  const workflowTabs = [
    ['scripts', '脚本'], ['bindings', '绑定'], ['runs', '运行记录'],
    ['catalog', 'API 与钩子'], ['system', '运行设置'],
  ];
  const workflowModes = [['inspect', '只读试算'], ['review', '人工审阅'], ['live', '正式执行'], ['decision', '在线判定']];
  const controlStates = [['enabled', '启用'], ['paused', '暂停'], ['default', '业务默认'], ['inherit', '继承']];
  const archiveStates = [['active', '未归档'], ['archived', '已归档']];
  const workflowStates = [['', '全部状态'], ['queued', '已排队'], ['running', '运行中'], ['awaiting_confirmation', '待确认'],
    ['succeeded', '已完成'], ['failed', '失败'], ['partial', '部分完成'], ['stale', '已过时'], ['held', '已暂停'], ['cancelled', '已取消']];
  const catalogKinds = [['apis', 'API'], ['hooks', '钩子'], ['facts', '事实']];
  const optionLabel = (options, value) => options.find(([key]) => key === value)?.[1] ?? value ?? '未记录';
  const matches = (query, ...values) => values.some(value => String(value ?? '').toLowerCase().includes(query));
  const pill = (label, state) => m('span.ExtLua-badge', { 'data-state': state }, label);
  const rowList = rows => m('ul.ExtAdmin-list', rows);
  const row = (key, title, meta, actions) => m('li.ExtAdmin-row', { key }, [
    m('.ExtLua-rowBody', [m('strong', title), meta ? m('.ExtAdmin-meta', meta) : null]),
    actions ? m('.ExtAdmin-toolbar', actions) : null,
  ]);
  const heading = (label, actions) => m('.ExtAdmin-heading', [
    m('h3', label), actions ? m('.ExtAdmin-toolbar', actions) : null,
  ]);
  const subnav = (items, current, change, label) => m('nav.ExtAdmin-subnav', { 'aria-label': label }, items.map(([key, text]) =>
    action(text, () => change(key), { key, 'aria-pressed': String(key === current) })));
  const emptyView = text => m('p.ExtLua-empty', text);

  class LuaConsole {
    oninit() {
      this.data = {};
      this.reads = new Map();
      this.failed = new Set();
      this.catalogKind = 'apis';
      this.scriptQuery = this.apiChoice = this.catalogQuery = this.runQuery = this.runState = this.selection = '';
      this.bindingQuery = '';
      this.scriptFilter = this.bindingFilter = 'active';
      this.searchTimers = new Map();
      this.pending = null;
      if (!this.useSelectedPlayers()) this.open('scripts');
    }

    onbeforeupdate() { this.useSelectedPlayers(); }

    onremove() { this.searchTimers.forEach(timer => clearTimeout(timer)); }

    useSelectedPlayers() {
      if (selectedPlayers === null) return false;
      this.selection = selectedPlayers.join(', ');
      selectedPlayers = null;
      this.open('bindings');
      return true;
    }

    send(path, method = 'GET', body) {
      return app.request({
        url: app.forum.attribute('apiUrl') + '/ext/lua' + path,
        method,
        body,
        background: true,
        errorHandler(error) {
          if (error.alert) error.alert.content = errorMessage(error);
          return false;
        },
      });
    }

    listParameters(name) {
      if (name === 'scripts') return { q: this.scriptQuery.trim(), archived: this.scriptFilter === 'archived' ? '1' : undefined };
      if (name === 'bindings') return { q: this.bindingQuery.trim(), archived: this.bindingFilter === 'archived' ? '1' : undefined,
        state: controlStates.some(([key]) => key === this.bindingFilter) ? this.bindingFilter : undefined };
      return {};
    }

    load(name, force = false, cursor = null) {
      if (!force && this.reads.has(name)) return this.reads.get(name);
      if (!force && (this.data[name] || this.failed.has(name))) return Promise.resolve();
      this.failed.delete(name);
      const read = this.send(queryPath('/' + name, { ...this.listParameters(name), cursor })).then(data => {
        if (this.reads.get(name) !== read) return;
        this.data[name] = cursor ? { ...data, items: [...list(this.data[name]?.items), ...data.items] } : data;
        if (name === 'runs') this.noOlderRuns = list(data.items).length < 50;
      }).catch(error => {
        if (this.reads.get(name) !== read) return;
        if (cursor) { showLocalError(error); return; }
        this.failed.add(name);
        showLocalError(error);
      }).finally(() => {
        if (this.reads.get(name) !== read) return;
        this.reads.delete(name);
        m.redraw();
      });
      this.reads.set(name, read);
      return read;
    }

    search(name, callback, delay = 250) {
      clearTimeout(this.searchTimers.get(name));
      this.searchTimers.set(name, setTimeout(() => {
        this.searchTimers.delete(name);
        callback();
        m.redraw();
      }, delay));
    }

    nextPage(name, label) {
      const cursor = this.data[name]?.next_cursor;
      return cursor ? action(label, () => this.load(name, true, cursor),
        { disabled: Boolean(this.pending) || this.reads.has(name) || this.searchTimers.has(name) }) : null;
    }

    open(tab) {
      this.tab = tab;
      if (tab === 'system') {
        this.load('control');
        this.load('events');
      } else {
        this.load(tab);
      }
    }

    async operation(label, callback) {
      if (this.pending) return;
      this.pending = label;
      try {
        await callback();
      } catch (error) {
        showLocalError(error);
      } finally {
        this.pending = null;
        m.redraw();
      }
    }

    command(label, callback, { primary = false, disabled = false, progress = '正在处理…' } = {}) {
      return action(label, () => this.operation(progress, callback), { disabled: Boolean(this.pending) || disabled },
        primary ? '.Button--primary' : '');
    }

    loaded(name, label, render) {
      if (this.failed.has(name)) return m('.ExtAdmin-toolbar', [
        m('span[role=status]', '读取' + label + '失败。'), action('重试', () => this.load(name, true)),
      ]);
      const data = this.data[name];
      return data ? render(data) : m('p.ExtAdmin-meta[role=status]', '正在读取' + label + '…');
    }

    changes(action) { app.alerts.show({ type: 'success' }, action); }

    setScript(script = {}, versions = [], versionsCursor = null) {
      this.draft = {
        key: script.key ?? '', title: script.title ?? '', kind: script.kind ?? 'script',
        source: script.source ?? 'return function(ctx)\n  return { params = ctx.params }\nend',
        draftId: script.draft_id, revision: script.revision,
        apis: stringify(object(script.apis)), imports: stringify(object(script.imports)),
        parameterSchema: stringify(script.parameter_schema ?? blankSchema()),
        archivedAt: script.archived_at ?? null,
      };
      this.versions = versions;
      this.versionsCursor = versionsCursor;
      this.apiChoice = '';
      this.trial = null;
      this.dirty = false;
    }

    async editScript(key) {
      if (!key) return this.setScript();
      const { script, versions, versions_cursor: cursor } = await this.send(draftPath(key));
      this.setScript(script, versions, cursor);
    }

    async loadVersions() {
      const page = await this.send(queryPath(draftPath(this.draft.key) + '/versions', { cursor: this.versionsCursor }));
      this.versions.push(...page.items);
      this.versionsCursor = page.next_cursor;
    }

    async archiveScript(archived) {
      const { key, draftId, revision } = this.draft;
      if (archived) {
        const { items, next_cursor: next } = await this.send(queryPath('/bindings', { script: key, limit: 4 }));
        const related = items.map(binding => binding.key + '（' + optionLabel(controlStates, binding.control_state) + '）');
        if (next) related.push('更多绑定可从绑定页查找');
        const prompt = ['归档这个脚本？已有绑定仍可使用已发布版本。', ...related].join('\n');
        if (!window.confirm(prompt)) return;
      }
      const { script } = await this.send(draftPath(key) + '/archive', 'PUT', { draft_id: draftId, revision, archived });
      this.draft.archivedAt = script.archived_at;
      this.trial = null;
      await this.load('scripts', true);
      this.changes(archived ? '脚本已归档。' : '脚本已恢复。');
    }

    async deleteScript() {
      const { key, draftId, revision } = this.draft;
      if (!window.confirm('删除草稿「' + (this.draft.title || key) + '」？')) return;
      await this.send(draftPath(key), 'DELETE', { draft_id: draftId, revision });
      this.draft = null;
      await this.load('scripts', true);
      this.changes('草稿已删除。');
    }

    changeScript(key, value) {
      this.draft[key] = value;
      this.dirty = true;
    }

    closeScript() {
      if (this.dirty && !window.confirm('放弃尚未保存的脚本修改？')) return;
      this.draft = null;
    }

    async saveDraft() {
      const { key, title, source, apis, kind, imports, parameterSchema, draftId, revision } = this.draft;
      if (!key.trim() || !title.trim() || !source.trim()) throw new FormError('请填写脚本标识、名称和代码。');
      const saved = await this.send(revision == null ? '/scripts' : draftPath(key), revision == null ? 'POST' : 'PUT', {
        key: key.trim(), title: title.trim(), source, kind, draft_id: draftId, revision,
        apis: parseObject(apis, 'API 声明'), imports: parseObject(imports, '共享库版本'),
        parameter_schema: parseObject(parameterSchema, '参数结构'),
      });
      this.draft.key = saved.script.key;
      this.draft.title = saved.script.title;
      this.draft.draftId = saved.script.draft_id;
      this.draft.revision = saved.script.revision;
      this.dirty = false;
      this.load('scripts', true);
    }

    async publish() {
      if (this.dirty || this.draft.revision == null) await this.saveDraft();
      const { key, draftId, revision } = this.draft;
      const { version } = await this.send(draftPath(key) + '/publish', 'POST', { draft_id: draftId, revision });
      const latest = await this.send(draftPath(key) + '/versions');
      this.versions = latest.items;
      this.versionsCursor = latest.next_cursor;
      this.changes('已发布版本 ' + version.version + '。');
    }

    toggleTrial() {
      if (!this.trial) {
        let schema;
        try { schema = parseObject(this.draft.parameterSchema, '参数结构'); } catch {}
        this.trial = { params: stringify(defaults(schema)), grant: '{}', open: true };
      } else {
        this.trial.open = !this.trial.open;
      }
      this.trial.reveal = this.trial.open;
    }

    targetIds() { return this.selection.trim().split(/[\s,，]+/).filter(Boolean); }

    async launch(options) {
      const selection = this.targetIds();
      const { run } = await this.send('/runs', 'POST', {
        ...options, request_id: crypto.randomUUID(), selection: selection.length ? selection : undefined,
      });
      this.runDetail = null;
      this.tab = 'runs';
      try {
        await this.openRun(run.id);
      } finally {
        await this.load('runs', true);
      }
    }

    async inspectDraft() {
      const params = parseObject(this.trial.params, '试运行参数');
      const grant = parseObject(this.trial.grant, '试运行授权');
      if (this.dirty || this.draft.revision == null) await this.saveDraft();
      const { key, draftId, revision } = this.draft;
      await this.launch({ draft_key: key, draft_id: draftId, revision, params, grant });
    }

    scriptView() {
      if (this.draft) return this.editorView();
      const query = this.scriptQuery.trim();
      return [
        heading('脚本', action('新建脚本', () => this.setScript(),
          { disabled: Boolean(this.pending) || this.reads.has('scripts') }, '.Button--primary')),
        m('.ExtLua-fieldGrid', [
          field('查找脚本', input(this.scriptQuery, value => {
            this.scriptQuery = value;
            this.search('scripts', () => this.load('scripts', true));
          }, { type: 'search', placeholder: '按名称或标识查找', maxlength: 160 })),
          field('状态', select(this.scriptFilter, value => {
            this.scriptFilter = value;
            this.load('scripts', true);
          }, archiveStates)),
        ]),
        this.loaded('scripts', '脚本', ({ items }) => [
          items.length ? rowList(items.map(script => row(script.key, titleOf(script), script.key === titleOf(script) ? null : script.key,
            this.command('打开', () => this.editScript(script.key), { progress: '正在读取脚本…' }))))
            : emptyView(query ? '没有匹配的脚本。' : this.scriptFilter === 'archived' ? '还没有归档脚本。' : '还没有脚本。'),
          !items.some(script => script.key === query) && /^[a-z][a-z0-9_.-]{0,79}$/.test(query)
            ? this.command('按标识打开', () => this.editScript(query)) : null,
          this.nextPage('scripts', '加载更多脚本'),
        ]),
      ];
    }

    insertMethod() {
      const methods = list(this.data.catalog?.apis);
      const api = methods.find(method => method.name + '@' + method.version === this.apiChoice);
      if (!api || !this.editor) return;
      let declared;
      try {
        declared = parseObject(this.draft.apis, 'API 声明');
      } catch (error) {
        showLocalError(error);
        return;
      }
      const call = 'ext.' + api.name + '({})';
      const { selectionStart: start, selectionEnd: end } = this.editor;
      this.changeScript('apis', stringify({ ...declared, [api.name]: api.version }));
      this.changeScript('source', this.draft.source.slice(0, start) + call + this.draft.source.slice(end));
      this.editor.value = this.draft.source;
      this.editor.focus();
      this.editor.setSelectionRange(start + call.length - 2, start + call.length - 2);
    }

    editorView() {
      const draft = this.draft;
      const busy = Boolean(this.pending);
      const disabled = busy || Boolean(draft.archivedAt);
      const canRun = draft.kind === 'script' && this.data.catalog?.runtime_available !== false;
      const change = key => value => this.changeScript(key, value);
      return [
        heading(draft.revision == null ? '新建脚本' : (draft.title || draft.key) + (draft.archivedAt ? ' · 已归档' : ''), [
          action('返回脚本列表', () => this.closeScript(), { disabled: busy }),
          draft.revision != null && !this.versions.length ? this.command('删除草稿', () => this.deleteScript(), { disabled: this.dirty }) : null,
          draft.revision != null ? this.command(draft.archivedAt ? '恢复' : '归档', () => this.archiveScript(!draft.archivedAt), { disabled: this.dirty }) : null,
          draft.archivedAt ? null : this.command('保存草稿', async () => { await this.saveDraft(); this.changes('草稿已保存。'); }, { disabled: !this.dirty }),
          draft.archivedAt ? null : this.command('保存并发布', () => this.publish(), { primary: true, progress: '正在发布版本…' }),
        ]),
        m('.ExtLua-workspace', [
          m('.ExtAdmin-panel.ExtAdmin-stack.ExtLua-editor', [
            m('.ExtLua-fieldGrid', [
              field('名称', input(draft.title, change('title'), { disabled, maxlength: 120 })),
              field('脚本标识', input(draft.key, change('key'), { disabled: disabled || draft.revision != null, maxlength: 80 })),
            ]),
            field('Lua 代码', textarea(draft.source, change('source'), { rows: 15, disabled,
              oncreate: ({ dom }) => { this.editor = dom; },
              onremove: () => { this.editor = null; },
            })),
            draft.kind === 'script' && !draft.archivedAt ? m('.ExtAdmin-toolbar', action('试运行', () => this.toggleTrial(), { disabled,
              'aria-expanded': String(Boolean(this.trial?.open)), 'aria-controls': 'ext-lua-trial' })) : null,
            m('details.ExtLua-details', {
              ontoggle: event => { if (event.currentTarget.open) this.load('catalog'); },
            }, [
              m('summary', '脚本配置'),
              field('发布类型', select(draft.kind, change('kind'), [['script', '脚本'], ['library', '共享库']], { disabled })),
              this.loaded('catalog', 'API 目录', ({ apis }) => list(apis).length ? m('.ExtAdmin-toolbar.ExtLua-apiToolbar', [
                field('选择 API', select(this.apiChoice, value => { this.apiChoice = value; }, [
                  ['', '请选择'], ...registryEntries(apis).map(api => {
                    const key = api.name + '@' + api.version;
                    return [key, key];
                  }),
                ], { disabled })),
                action('插入调用并声明', () => this.insertMethod(), { disabled: disabled || !this.apiChoice }),
              ]) : null),
              field('API 声明（JSON）', textarea(draft.apis, change('apis'), { rows: 3, disabled })),
              draft.kind === 'script' ? field('共享库版本（JSON）', textarea(draft.imports, change('imports'), { rows: 3, disabled })) : null,
              field('参数结构（JSON Schema）', textarea(draft.parameterSchema, change('parameterSchema'), { rows: 4, disabled })),
            ]),
            this.versions.length ? m('details.ExtLua-details', [
              m('summary', '已发布版本（' + this.versions.length + (this.versionsCursor ? '+' : '') + '）'),
              rowList(this.versions.map(version => row(version.version, '版本 ' + version.version,
                [version.kind === 'library' ? '共享库' : '脚本', version.published_at].filter(Boolean).join(' · ')))),
              this.versionsCursor ? this.command('加载更多版本', () => this.loadVersions()) : null,
            ]) : null,
          ]),
          this.trial?.open && draft.kind === 'script' ? m('section#ext-lua-trial.ExtAdmin-panel.ExtAdmin-stack.ExtLua-preview', {
            oncreate: ({ dom }) => {
              if (this.trial.reveal && dom.getBoundingClientRect().top > window.innerHeight - 60) {
                dom.scrollIntoView({ block: 'nearest' });
              }
              this.trial.reveal = false;
            },
          }, [
            heading('试运行设置'),
            m('p.ExtAdmin-meta', '只读试算'),
            this.selectionField(),
            m('details.ExtLua-details', [
              m('summary', '试运行配置'),
              field('参数（JSON）', textarea(this.trial.params, value => { this.trial.params = value; }, { disabled, rows: 3 })),
              field('授权（JSON）', textarea(this.trial.grant, value => { this.trial.grant = value; }, { disabled, rows: 3 })),
            ]),
            m('.ExtAdmin-toolbar', this.command('保存并试运行', () => this.inspectDraft(), { primary: true, disabled: !canRun, progress: '正在启动试运行…' })),
          ]) : null,
        ]),
      ];
    }

    selectionField() {
      return field('目标用户 ID', input(this.selection, value => { this.selection = value; }, {
        disabled: Boolean(this.pending), placeholder: '可选，多个 ID 用逗号分隔',
      }));
    }

    async beginBinding(record) {
      if (record) record = (await this.send(bindingPath(record.key))).binding;
      this.binding = record ? {
        ...record, mode: record.run_mode, params: stringify(object(record.params)), grant: stringify(object(record.grant)),
        reviewEvidence: record.grant?.review_evidence ?? 'snapshot',
      } : { script: '', version: '', hook: 'admin.action', hook_version: 1, mode: 'inspect',
        scope: '*', interval_minutes: '', params: '{}', grant: '{}', reviewEvidence: 'snapshot' };
      this.useBindingVersionDefaults = !record;
      this.bindingVersions = [];
      this.bindingVersionsCursor = null;
      this.bindingScriptQuery = '';
      this.bindingScripts = { items: [], next_cursor: null };
      this.bindingScriptSearchOpen = false;
      this.load('catalog');
      this.loadBindingScripts();
      if (record) await this.bindingScript(record.script, record.version);
    }

    async loadBindingScripts(cursor = null) {
      const binding = this.binding;
      if (!binding) return;
      const request = {};
      this.bindingScriptsRequest = request;
      try {
        const page = await this.send(queryPath('/scripts', {
          pick: binding.key ? 'published' : 'unbound', q: this.bindingScriptQuery.trim(), cursor,
        }));
        if (this.binding === binding && this.bindingScriptsRequest === request) {
          this.bindingScripts = cursor ? { ...page, items: [...this.bindingScripts.items, ...page.items] } : page;
        }
      } catch (error) {
        if (this.binding === binding && this.bindingScriptsRequest === request) showLocalError(error);
      } finally {
        if (this.bindingScriptsRequest === request) this.bindingScriptsRequest = null;
        m.redraw();
      }
    }

    async bindingScript(script, version = '') {
      const binding = this.binding;
      const url = script ? draftPath(script) + '/versions' : null;
      const page = url ? await this.send(queryPath(url, { kind: 'script' })) : { items: [], next_cursor: null };
      let selected = [];
      if (version && !page.items.some(item => item.version === Number(version))) {
        selected = (await this.send(queryPath(url, { kind: 'script', version }))).items;
      }
      this.bindingVersions = [...page.items, ...selected];
      this.bindingVersionsCursor = page.next_cursor;
      binding.script = script;
      this.selectBindingVersion(version || page.items[0]?.version || '');
    }

    selectBindingVersion(version) {
      this.binding.version = version;
      if (this.useBindingVersionDefaults) {
        const selected = this.bindingVersions.find(item => item.version === Number(version));
        this.binding.params = stringify(defaults(selected?.parameter_schema));
      }
    }

    async loadBindingVersions() {
      const page = await this.send(queryPath(draftPath(this.binding.script) + '/versions', {
        kind: 'script', cursor: this.bindingVersionsCursor,
      }));
      const selected = new Set(this.bindingVersions.map(item => item.version));
      this.bindingVersions.push(...page.items.filter(item => !selected.has(item.version)));
      this.bindingVersions.sort((a, b) => b.version - a.version);
      this.bindingVersionsCursor = page.next_cursor;
    }

    async saveBinding() {
      const { key, script, version, revision, hook, hook_version, scope, interval_minutes, params, grant, mode, reviewEvidence } = this.binding;
      if (!script || !version || !hook) throw new FormError('请选择脚本、已发布版本和钩子。');
      const permissions = parseObject(grant, '绑定授权');
      if (mode === 'review') permissions.review_evidence = reviewEvidence;
      await this.send(bindingPath(key ?? script), 'PUT', { script, version: Number(version), revision, hook, hook_version,
        scope: scope.trim() || '*', interval_minutes: interval_minutes ? Number(interval_minutes) : null,
        params: parseObject(params, '绑定参数'), grant: permissions, mode });
      this.binding = null;
      await this.load('bindings', true);
      this.changes('绑定已保存。');
    }

    hooksFor(mode) {
      return list(this.data.catalog?.hooks).filter(hook => (hook.kind === 'decision') === (mode === 'decision')
        && (mode !== 'review' || hook.kind === 'action'));
    }

    async archiveBinding(binding, archived) {
      await this.send(bindingPath(binding.key) + '/archive', 'PUT', { revision: binding.revision, archived });
      await this.load('bindings', true);
      this.changes(archived ? '绑定已归档。' : '绑定已恢复，当前仍为暂停。');
    }

    bindingView() {
      const disabled = Boolean(this.pending);
      if (this.binding) return this.bindingEditor();
      return [
        heading('绑定', [
          action('刷新列表', () => this.load('bindings', true), { disabled: disabled || this.reads.has('bindings') }),
          this.command('新建绑定', () => this.beginBinding(), { primary: true, disabled: !this.data.bindings || this.failed.has('bindings') }),
        ]),
        m('.ExtLua-fieldGrid', [
          field('查找绑定', input(this.bindingQuery, value => {
            this.bindingQuery = value;
            this.search('bindings', () => this.load('bindings', true));
          }, { type: 'search', placeholder: '按标识、脚本或钩子查找', maxlength: 160 })),
          field('状态', select(this.bindingFilter, value => {
            this.bindingFilter = value;
            this.load('bindings', true);
          }, [...archiveStates, ...controlStates])),
        ]),
        this.loaded('bindings', '绑定', ({ items }) => [
          list(items).some(item => item.control_state === 'enabled' && item.hook === 'admin.action')
            ? m('.ExtLua-targets', this.selectionField()) : null,
          items?.length ? rowList(items.map(binding => row(binding.key, binding.key,
            [binding.script + '@' + binding.version, optionLabel(workflowModes, binding.run_mode), binding.hook, binding.scope].join(' · '),
            binding.archived_at ? this.command('恢复', () => this.archiveBinding(binding, false)) : [
              select(binding.control_state, value => this.operation('正在更新绑定…', async () => {
                await this.send(bindingPath(binding.key) + '/control', 'POST',
                  { revision: binding.revision, state: value });
                await this.load('bindings', true);
              }), controlStates, { disabled, 'aria-label': '绑定状态 ' + binding.key }),
              this.command('编辑', () => this.beginBinding(binding)),
              binding.control_state === 'paused' ? this.command('归档', () => this.archiveBinding(binding, true)) : null,
              binding.control_state === 'enabled' && binding.hook === 'admin.action' ? this.command('启动', () =>
                this.launch({ binding_key: binding.key }), { primary: true, progress: '正在启动工作流…' }) : null,
            ]))) : emptyView(this.bindingQuery || this.bindingFilter !== 'active' ? '没有匹配的绑定。'
              : this.selection ? '先为脚本创建并启用手动绑定，即可对所选用户启动。' : '还没有绑定。'),
          this.nextPage('bindings', '加载更多绑定'),
        ]),
      ];
    }

    bindingEditor() {
      const binding = this.binding;
      const disabled = Boolean(this.pending);
      const hooks = this.hooksFor(binding.mode);
      const currentHook = binding.hook + '@' + binding.hook_version;
      const scripts = this.bindingScripts.items;
      return [
        heading(binding.key ? '编辑绑定 · ' + binding.key : '新建绑定', [
          action('返回绑定列表', () => { this.binding = null; }, { disabled }),
          this.command('保存绑定', () => this.saveBinding(), { primary: true, progress: '正在保存绑定…' }),
        ]),
        m('.ExtAdmin-panel.ExtAdmin-stack', [
          m('.ExtLua-fieldGrid', [
            m('.ExtAdmin-stack', [
              field('脚本', select(binding.script, script => this.operation('正在读取版本…', () => this.bindingScript(script)), [
                ['', '请选择'], ...scripts.map(script => {
                  const title = titleOf(script);
                  return [script.key, title === script.key ? title : title + ' · ' + script.key];
                }),
                binding.script && !scripts.some(script => binding.script === script.key) ? [binding.script, binding.script] : null,
              ].filter(Boolean), { disabled })),
              m('.ExtAdmin-toolbar', [
                action('查找脚本', () => { this.bindingScriptSearchOpen = !this.bindingScriptSearchOpen; }, {
                  disabled, 'aria-expanded': String(this.bindingScriptSearchOpen), 'aria-controls': 'ext-lua-binding-search',
                }, '.Button--text'),
                this.bindingScripts.next_cursor ? action('更多脚本', () => this.loadBindingScripts(this.bindingScripts.next_cursor), {
                  disabled: disabled || Boolean(this.bindingScriptsRequest) || this.searchTimers.has('binding-scripts'),
                }, '.Button--text') : null,
              ]),
              this.bindingScriptSearchOpen ? m('#ext-lua-binding-search', field('按名称或标识查找', input(this.bindingScriptQuery, value => {
                this.bindingScriptQuery = value;
                this.search('binding-scripts', () => this.loadBindingScripts());
              }, { type: 'search', maxlength: 160, disabled }))) : null,
            ]),
            m('.ExtAdmin-stack', [
              field('已发布版本', select(String(binding.version), value => this.selectBindingVersion(value), [
                ['', binding.script ? '请选择' : '先选择脚本'], ...this.bindingVersions.map(item => [String(item.version), '版本 ' + item.version]),
              ], { disabled })),
              this.bindingVersionsCursor ? m('.ExtAdmin-toolbar', this.command('更多版本', () => this.loadBindingVersions())) : null,
            ]),
            field('运行方式', select(binding.mode, mode => {
              binding.mode = mode;
              if (mode === 'decision' || mode === 'review') binding.interval_minutes = '';
              if (!this.hooksFor(mode).some(hook => hook.name + '@' + hook.version === currentHook)) binding.hook = '';
            }, workflowModes, { disabled })),
            field('钩子', select(currentHook, value => {
              const next = hooks.find(hook => hook.name + '@' + hook.version === value);
              Object.assign(binding, { hook: next?.name ?? '', hook_version: next?.version ?? 1 });
            }, [
              ['', '请选择'], ...hooks.map(hook => [hook.name + '@' + hook.version, titleOf(hook) + (hook.version > 1 ? ' · v' + hook.version : '')]),
              !hooks.length && binding.hook && !this.data.catalog ? [currentHook, binding.hook] : null,
            ].filter(Boolean), { disabled })),
          ]),
          this.failed.has('catalog') ? this.loaded('catalog', 'API 与钩子', () => null) : null,
          binding.mode === 'review' ? field('审阅依据', select(binding.reviewEvidence, value => { binding.reviewEvidence = value; },
            [['snapshot', '按名单确认'], ['current', '执行前按最新数据检查']], { disabled })) : null,
          m('details.ExtLua-details', [
            m('summary', '范围、参数与授权'),
            field('作用域', input(binding.scope, value => { binding.scope = value; }, { disabled, maxlength: 100 })),
            (binding.mode === 'inspect' || binding.mode === 'live') && hooks.some(hook => hook.name + '@' + hook.version === currentHook && hook.kind === 'action')
              ? field('定时间隔（分钟）', input(binding.interval_minutes, value => { binding.interval_minutes = value; },
                { disabled, type: 'number', min: 5, max: 43200 }), '留空时按绑定的触发方式运行。') : null,
            field('绑定参数（JSON）', textarea(binding.params, value => {
              this.useBindingVersionDefaults = false;
              binding.params = value;
            }, { rows: 4, disabled })),
            field('绑定授权（JSON）', textarea(binding.grant, value => { binding.grant = value; }, { rows: 4, disabled })),
          ]),
        ]),
      ];
    }

    async openRun(id, after = null) {
      const data = await this.send(runPath(id) + (after ? '?after=' + pathKey(after) : ''));
      this.runDetail = after ? { ...data, items: this.runDetail.items.concat(data.items) } : data;
    }

    async runCommand(run, command, body) {
      await this.send(runPath(run.id) + '/' + command, 'POST', body);
      await this.openRun(run.id);
      await this.load('runs', true);
    }

    runView() {
      if (this.runDetail) return this.runDetailsView();
      const query = this.runQuery.trim().toLowerCase();
      return [
        heading('运行记录', action('刷新记录', () => this.load('runs', true), { disabled: this.reads.has('runs') })),
        this.loaded('runs', '运行记录', ({ items }) => {
          const visible = list(items).filter(run => matches(query, run.id, '#' + run.id, run.script, run.binding)
            && (!this.runState || run.state === this.runState));
          return [
            m('.ExtLua-fieldGrid', [
              field('查找运行', input(this.runQuery, value => { this.runQuery = value; },
                { type: 'search', placeholder: '按运行编号、脚本或绑定查找' })),
              field('运行状态', select(this.runState, value => { this.runState = value; }, workflowStates)),
            ]),
            visible.length ? rowList(visible.map(run => row(run.id, [run.script, ' ', pill(optionLabel(workflowStates, run.state), run.state)],
              ['#' + run.id, run.binding, optionLabel(workflowModes, run.mode), run.version ? '版本 ' + run.version : '草稿'].filter(Boolean).join(' · '),
              this.command('查看详情', () => this.openRun(run.id), { progress: '正在读取运行详情…' })))) : emptyView('没有符合条件的运行记录。'),
            items?.length >= 50 && !this.noOlderRuns ? this.command('加载更早的记录', async () => {
              const { items: earlier } = await this.send('/runs?after=' + pathKey(items.at(-1).id));
              this.data.runs.items = items.concat(earlier);
              this.noOlderRuns = earlier.length < 50;
            }) : null,
          ];
        }),
      ];
    }

    runDetailsView() {
      const { run, items, next } = this.runDetail;
      const busy = Boolean(this.pending);
      const waiting = run.state === 'awaiting_confirmation';
      return [
        heading('运行 #' + run.id, [
          action('返回运行列表', () => { this.runDetail = null; }, { disabled: busy }),
          this.command('刷新详情', () => this.openRun(run.id)),
          ['awaiting_confirmation', 'queued', 'running', 'held'].includes(run.state)
            ? this.command('取消运行', () => this.runCommand(run, 'cancel', {})) : null,
        ]),
        m('.ExtAdmin-panel.ExtAdmin-stack', [
          m('.ExtAdmin-toolbar', [
            pill(optionLabel(workflowStates, run.state), run.state),
            m('strong', run.script),
            m('span.ExtAdmin-meta', [run.binding, optionLabel(workflowModes, run.mode),
              run.version ? '版本 ' + run.version : '草稿', run.page_no > 1 ? '第 ' + run.page_no + ' 页' : null].filter(Boolean).join(' · ')),
          ]),
          run.mode === 'review' && run.pending != null ? m('p.ExtAdmin-meta',
            '已提交 ' + run.committed + ' · 待提交 ' + run.pending + (run.conflict_step ? ' · 冲突步骤 #' + run.conflict_step : '')) : null,
          waiting && run.expires_at ? m('p.ExtAdmin-meta', '计划有效期至 ' + run.expires_at + ' UTC') : null,
          run.error ? m('p.ExtLua-error[role=alert]', describeError(run.error, '运行未完成，请查看错误详情。')) : null,
          run.error ? details('错误详情', { code: run.error }) : null,
          run.result != null ? details('返回值', run.result) : null,
          items.length ? rowList(items.map(item => row(item.id, item.method, [
            item.kind === 'command' ? pill(item.committed ? '已提交' : '待提交', item.committed ? 'completed' : 'pending') : null,
            details('参数、计划与回执', { input: item.input, plan: item.plan, result: item.result }),
          ]))) : null,
          next ? m('.ExtAdmin-toolbar', this.command('查看更多步骤', () => this.openRun(run.id, next))) : null,
          waiting && !next ? m('.ExtAdmin-toolbar', this.command('确认执行', () =>
            this.runCommand(run, 'confirm', { digest: run.digest }), { primary: true })) : null,
        ]),
      ];
    }

    catalogView() {
      const query = this.catalogQuery.trim().toLowerCase();
      return [
        heading('API 与钩子'),
        this.loaded('catalog', '目录', data => {
          const entries = registryEntries(data[this.catalogKind]).filter(item => matches(query, item.name, item.title, item.description));
          return [
            field('搜索目录', input(this.catalogQuery, value => { this.catalogQuery = value; }, { type: 'search', placeholder: '按名称或说明查找' })),
            subnav(catalogKinds, this.catalogKind, value => { this.catalogKind = value; }, '目录分类'),
            entries.length ? rowList(entries.map(item => row(item.name + '@' + item.version, item.name, [
              m('span', ['v' + item.version, item.title, ({ command: '写入', read: '读取', action: '操作', decision: '判定', event: '事件', report: '报告' })[item.kind]]
                .filter(Boolean).join(' · ')),
              item.description ? m('p', item.description) : null,
              details('接口定义', item),
            ]))) : emptyView('没有匹配的条目。'),
          ];
        }),
      ];
    }

    systemView() {
      return [
        m('section.ExtAdmin-panel.ExtAdmin-stack', [
          heading('运行开关'),
          this.loaded('control', '运行开关', ({ control }) => rowList([
            ['background', '后台工作流'], ['online', '在线判定'],
          ].map(([flag, title]) => row(flag, title, control[flag] ? '运行中' : '已暂停',
            this.command(control[flag] ? '暂停' : '恢复', async () => {
              this.data.control = await this.send('/control', 'PUT', { revision: control.revision, [flag]: !control[flag] });
            }))))),
        ]),
        m('section.ExtAdmin-panel.ExtAdmin-stack', [
          heading('事件处理', action('刷新处理状态', () => this.load('events', true), { disabled: this.reads.has('events') })),
          this.loaded('events', '事件记录', events => [
            m('p.ExtAdmin-meta', '待处理 ' + events.pending + (events.oldest ? ' · 最早 ' + events.oldest + ' UTC' : '')),
            list(events.failed).length ? rowList(events.failed.map(item => row(item.id, item.kind, [
              m('span', '#' + item.id + ' · ' + describeError(item.last_error, '事件处理失败，可以重试。')),
              item.last_error ? details('错误详情', { code: item.last_error }) : null,
            ], this.command('重试', async () => {
              await this.send('/events/' + item.id + '/retry', 'POST', {});
              await this.load('events', true);
            })))) : emptyView('没有处理失败的事件。'),
          ]),
        ]),
      ];
    }

    view() {
      return m('section.ExtLua.ExtAdmin-page', [
        subnav(workflowTabs, this.tab, tab => this.open(tab), 'Lua 控制台'),
        this.pending ? m('p.ExtAdmin-meta.ExtLua-status[role=status]', this.pending) : null,
        m('div.ExtAdmin-stack', [
          this.tab === 'scripts' ? this.scriptView() : null,
          this.tab === 'bindings' ? this.bindingView() : null,
          this.tab === 'runs' ? this.runView() : null,
          this.tab === 'catalog' ? this.catalogView() : null,
          this.tab === 'system' ? this.systemView() : null,
        ]),
      ]);
    }
  }

  window.ExtCommunity.tab('admin', 'lua', 'Lua 控制台', LuaConsole);

  app.initializers.add('local-ext-lua', () => {
    const registry = flarum.reg;
    registry.onLoad('core', 'admin/components/UserListPage', module => {
      const UserList = module.default ?? module;
      const { extend } = registry.get('core', 'common/extend');
      extend(UserList.prototype, 'columns', function (columns) {
        const selection = this.extLuaSelection ??= new Set();
        columns.add('ext-lua-selection', {
          name: 'Lua',
          content: user => m('input', {
            type: 'checkbox', 'aria-label': '选择 ' + user.username() + ' 用于 Lua 工作流',
            checked: selection.has(user.id()),
            disabled: selection.size >= 500 && !selection.has(user.id()),
            onchange: event => {
              if (event.target.checked) selection.add(user.id());
              else selection.delete(user.id());
            },
          }),
        });
      });
      extend(UserList.prototype, 'headerItems', function (items) {
        const selection = this.extLuaSelection;
        items.add('ext-lua-workflow', action('对所选玩家运行 Lua', () => {
          selectedPlayers = [...selection];
          m.route.set(app.route('extension', { id: 'local-ext', tab: 'lua' }));
        }, { disabled: !selection?.size }));
      });
    });
  });
})();

module.exports = {};
