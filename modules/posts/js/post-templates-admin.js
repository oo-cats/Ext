(() => {
  'use strict';

  const { api, button, tab, notifySuccess, notifyError } = window.ExtCommunity;
  const docs = window.ExtDocumentTypes;
  const core = name => flarum.reg.get('core', 'common/' + name);
  const path = '/admin/post-templates';
  const normal = { typeKey: 'discussion', label: '普通讨论' };
  const templateSettings = new Map();
  docs.registerTemplateSettings = (typeKey, open) => templateSettings.set(typeKey, open);
  const messages = {
    post_template_changed: '模板已在另一处更新。请记下当前改动，再重新打开模板。',
    post_template_type_changed: '帖子类型已变更。请记下当前改动，再重新打开模板。',
    post_template_tags_required: '请为模板选择一组标签。',
    conflicting_type_tags: '这组标签匹配多个帖子类型。请在上方「帖子类型」中处理冲突。',
    document_type_unavailable: '所选标签的帖子类型当前不可用。',
    template_component_unavailable: '这种帖子不支持正文里的某个组件，请更换或移除。',
    template_media_unavailable: '正文包含无法共享的附件，请从「我的附件」重新选择。',
    template_media_limit: '模板中的同类附件最多可引用 100 个。',
    unknown_document_tag: '这个标签组合包含不可用的标签。',
  };
  const issues = {
    conflicting_type_tags: '类型冲突',
    document_type_unavailable: '类型不可用',
    unknown_document_tag: '标签不可用',
  };

  const sortedTags = ids => [...new Set(ids)].sort((left, right) => Number(left) - Number(right));
  const keyOf = ids => ids.join(',');
  const tagsPath = ids => path + '?tagIds=' + encodeURIComponent(keyOf(ids));
  const normalize = source => source.replace(/\r\n?/g, '\n');

  async function openEditor(state, tagIds, trigger, draft = false) {
    if (state.editing || state.opening || state.loading) return;
    const request = ++state.editorRequest;
    const current = () => request === state.editorRequest;
    state.opening = true;
    try {
      const { data } = await api(tagsPath(tagIds), 'GET', undefined, { messages, showError: current });
      if (!current()) return;
      const [key, version] = data.selection?.split('@') ?? [];
      const type = key === normal.typeKey ? normal : docs.findType(state.catalogue.types, key, Number(version));
      const openSettings = templateSettings.get(type?.typeKey);
      const settings = openSettings ? await openSettings(data, current) : null;
      if (current()) state.editing = { type, record: data, draft, settings, trigger };
    } catch (error) {
      if (current() && !error?.alert) notifyError('无法打开模板，请重试。');
    } finally {
      if (current()) state.opening = false;
      m.redraw();
    }
  }

  async function load(state, catalogue = null) {
    const request = ++state.listRequest;
    const current = () => request === state.listRequest;
    state.loading = true;
    state.loadFailed = false;
    try {
      const [config, { data }] = await Promise.all([
        catalogue ?? docs.loadAdmin(), api(path, 'GET', undefined, { messages, showError: current }),
      ]);
      if (!current()) return;
      state.catalogue = config;
      state.templates = data.templates;
    } catch (error) {
      if (current()) {
        state.loadFailed = true;
        if (!error?.alert) notifyError('无法读取模板，请重试。');
      }
    } finally {
      if (current()) state.loading = false;
      m.redraw();
    }
  }

  function chooseGroup(state) {
    const draft = state.draft;
    docs.chooseTags('选择模板标签组合', tagIds => {
      if (draft !== state.draft || !tagIds.length) return;
      const ids = sortedTags(tagIds);
      if (state.templates.some(item => keyOf(item.tagIds) === keyOf(ids))) {
        notifyError('这组标签已有模板，可直接编辑该行。');
        return;
      }
      draft.tagIds = ids;
    }, {
      selectedTags: draft.tagIds.map(id => app.store.getById('tags', id)).filter(Boolean),
      allowResetting: false,
      limits: { min: { total: 1 }, max: { total: 16 } },
    });
  }

  function templateList(state, disabled) {
    const rows = state.templates.map(item => {
      const { names, labels } = docs.tagView(item.tagIds);
      const action = item.issue ? '查看模板' : '编辑模板';
      const status = issues[item.issue];
      return m('li.ExtPostAdmin-entry', { key: keyOf(item.tagIds) }, m('.ExtPostAdmin-row', [
        m('.ExtPostAdmin-name.ExtPostTemplate-tags', [
          item.tagIds.length ? labels : '普通讨论默认', status ? m('small.ExtPostTemplate-status', status) : null,
          !status && item.hasBountyLimits ? m('small.ExtPostTemplate-status', '已设悬赏上限') : null,
        ]),
        m('button.Button.ExtPostAdmin-action[type=button]', {
          disabled, 'aria-label': action + ' · ' + names.join('、'), onclick: event => openEditor(state, item.tagIds, event.currentTarget),
        }, action),
      ]));
    });
    const draft = state.draft;
    if (draft) {
      const { names, labels } = docs.tagView(draft.tagIds);
      rows.push(m('li.ExtPostAdmin-entry.ExtPostTemplate-new', { key: 'new' }, m('.ExtPostAdmin-row', [
        m('.ExtPostAdmin-name', draft.tagIds.length
          ? m('button.ExtPostTypes-ruleTag.ExtPostTemplate-pick[type=button]', {
            disabled, 'aria-label': '更改模板标签 · ' + names.join('、'), onclick: () => chooseGroup(state),
          }, labels)
          : m('button.Button.ExtPostAdmin-action.ExtPostTemplate-pick[type=button]', {
            disabled, onclick: () => chooseGroup(state), oncreate: ({ dom }) => dom.focus(),
          }, [m('i.fas.fa-plus[aria-hidden=true]'), '选择标签（留空为普通讨论默认）'])),
        m('.ExtPostAdmin-actions.ExtPostTemplate-actions', [
          m('button.Button.ExtPostAdmin-action[type=button]', {
            disabled: disabled || state.templates.some(item => keyOf(item.tagIds) === keyOf(draft.tagIds)),
            onclick: event => openEditor(state, draft.tagIds, event.currentTarget, true),
          }, '编辑模板'),
          m('button.Button.ExtPostAdmin-action[type=button]', {
            disabled, title: '取消新增', 'aria-label': '取消新增模板', onclick: () => { state.draft = null; },
          }, m('i.fas.fa-times[aria-hidden=true]')),
        ]),
      ])));
    }
    if (rows.length === 0) return m('p.ExtPostTemplate-status', '还没有新帖模板。');

    return m('ul.ExtPostAdmin-list.ExtPostTemplate-list[role=list]', rows);
  }

  class TemplateOptions extends core('components/Modal') {
    className() { return 'ExtPostTemplate-options'; }
    title() { return '模板设置'; }
    content() {
      const { settings } = this.attrs;
      return m('.Modal-body', [
        settings.view(false),
        button('完成', () => { if (settings.read()) this.hide(); }, false, true),
      ]);
    }
  }

  const Editor = {
    oninit({ state, attrs: { type, record, settings, onclose, onsaved } }) {
      const { tagIds, selection: expectedSelection, revision: expectedRevision } = record;
      const initial = normalize(record.source ?? '');
      const options = settings && (() => app.modal.show(TemplateOptions, { settings }));
      const save = async source => {
        if (state.saving || state.disposed) return;
        const body = { tagIds, expectedSelection, expectedRevision, source };
        if (source !== null && state.fromRevision) {
          body.fromRevision = String(state.fromRevision);
          body.expectedHead = String(record.historyHead);
        }
        if (settings && source !== null) {
          const values = settings.read();
          if (!values) return options();
          Object.assign(body, values);
        }
        state.saving = true;
        try {
          const { data } = await api(path, 'PUT', body, { messages });
          if (!state.disposed) onsaved(data);
        } catch (error) {
          if (!error?.alert) notifyError('保存模板失败，请重试。');
        } finally {
          state.saving = false;
          m.redraw();
        }
      };
      const changed = () => !!settings?.changed();
      const history = record.historyHead && (() => window.ExtCommunity.openTextHistory({
        path: path + '/history', params: { tagIds: keyOf(tagIds) }, current: () => !state.disposed,
        dirty: () => (state.composer && state.composer.fields.content() !== initial) || changed(),
        original: () => ({ content: initial, tagIds: [] }),
        snapshot: detail => detail.snapshot.source === null ? null : { content: detail.snapshot.source, tagIds: [] },
        warning: detail => settings?.describe?.(detail.snapshot.bountyLimits),
        apply: detail => {
          if (!state.composer || String(detail.headId) !== String(record.historyHead)) {
            notifyError('模板已更新或类型不可用，请保留当前编辑并重新打开。');
            return false;
          }
          if (settings?.restore && !settings.restore(detail.snapshot.bountyLimits)) return false;
          state.frame?.contentWindow?.ExtWikiBangumiSample?.clear(state.composer);
          state.fromRevision = detail.id;
          const { editor, fields } = state.composer;
          editor.insertBetween(0, fields.content().length, normalize(detail.snapshot.source), false);
          return true;
        },
      }));
      // Keep template data and callbacks on this frame only. Nothing is passed in the URL.
      state.session = {
        actor: app.session.user.id(), type, tagIds, initial, example: record.example && normalize(record.example),
        options, history, changed, save, canDelete: record.source !== null,
        ready(composer) {
          if (state.disposed) return;
          clearTimeout(state.timeout);
          state.composer = composer;
          m.redraw();
        },
        close() {
          if (state.disposed || state.saving) return;
          onclose();
          m.redraw();
        },
        failed() {
          if (state.disposed) return;
          notifyError('无法打开论坛编辑器，请刷新后重试。');
          state.session.close();
        },
      };
    },
    onremove({ state, attrs: { trigger } }) {
      state.disposed = true;
      clearTimeout(state.timeout);
      if (state.frame) delete state.frame.extTemplate;
      if (state.composer) state.composer.extTemplateDisposed = true;
      requestAnimationFrame(() => {
        const fallback = document.querySelector('.ExtPostTemplate-settings .ExtPostAdmin-heading button');
        (trigger.isConnected ? trigger : fallback)?.focus({ preventScroll: true });
      });
    },
    view({ state, attrs: { type, record } }) {
      const session = state.session;
      if (!type) return m('.ExtPostTemplate-readonly', { oncreate: ({ dom }) => dom.scrollIntoView({ block: 'nearest' }) }, [
        m('p.ExtPostTemplate-status', messages[record.issue] ?? '重新载入帖子类型设置后可继续编辑。'),
        m('textarea.FormControl[readonly]', { value: session.initial, 'aria-label': '模板正文' }),
        m('.ExtCommunity-actions', [
          session.history && button('历史版本', session.history, !!state.saving),
          session.canDelete && button('删除模板', () => {
            if (window.confirm('删除这份新帖模板？')) session.save(null);
          }, !!state.saving),
          button('关闭', session.close, !!state.saving),
        ]),
      ]);
      return m('.ExtPostTemplate-editor[role=dialog][aria-modal=true][aria-label=编辑模板]', [
        m('iframe[title=编辑模板]', {
          style: { visibility: state.composer ? 'visible' : 'hidden' },
          oncreate({ dom }) {
            state.frame = dom;
            dom.extTemplate = session;
            state.timeout = setTimeout(session.failed, 20000);
            dom.src = app.forum.attribute('baseUrl') + '/post-templates/editor';
          },
          onerror: session.failed,
        }),
        !state.composer && m('.ExtPostTemplate-loading', [
          m('span[role=status]', '正在打开编辑器…'), button('取消', session.close),
        ]),
      ]);
    },
  };

  tab('admin', 'post-templates', '新帖模板', {
    oninit({ state }) {
      state.listRequest = state.editorRequest = 0;
      load(state);
    },
    oncreate({ state }) {
      docs.templateList = state.templateList = {
        items: () => state.templates ?? [],
        open: (tagIds, trigger) => openEditor(state, tagIds, trigger),
      };
      state.refresh = ({ detail }) => {
        state.catalogue = detail;
        load(state, detail);
      };
      document.addEventListener('ext:document-rules-saved', state.refresh);
    },
    onremove({ state }) {
      if (docs.templateList === state.templateList) delete docs.templateList;
      state.listRequest++;
      state.editorRequest++;
      document.removeEventListener('ext:document-rules-saved', state.refresh);
    },
    view({ state }) {
      const disabled = !!(state.editing || state.loading || state.opening);
      const editing = state.editing;
      return m('section.ExtPostTemplate-settings[aria-labelledby=ext-post-template-title]', [
        m('.ExtPostAdmin-heading', [
          m('h3.ExtPostTypes-title#ext-post-template-title', '新帖模板'),
          state.templates && app.tagList ? m('button.Button.ExtPostAdmin-action[type=button]', {
            disabled: disabled || !!state.draft,
            onclick: () => { state.draft = { tagIds: [] }; },
          }, [m('i.fas.fa-plus[aria-hidden=true]'), '添加模板']) : null,
        ]),
        state.templates ? templateList(state, disabled) : null,
        state.loadFailed ? button('重试', () => load(state), disabled) : null,
        state.loading || state.opening ? m('p[role=status]', '正在读取模板…') : null,
        editing ? m(Editor, {
          ...editing,
          onclose() { state.editing = null; },
          onsaved(data) {
            const key = keyOf(data.tagIds);
            if (data.source === null) state.templates = state.templates.filter(item => keyOf(item.tagIds) !== key);
            else if (state.templates.some(item => keyOf(item.tagIds) === key)) {
              state.templates = state.templates.map(item => keyOf(item.tagIds) === key ? data : item);
            } else state.templates.push(data);
            state.editing = null;
            if (editing.draft) state.draft = null;
            if (state.loading) load(state, state.catalogue);
            notifySuccess(data.source === null ? '模板已删除。' : '模板已保存。');
          },
        }) : null,
      ]);
    },
  });
})();

module.exports = {};
