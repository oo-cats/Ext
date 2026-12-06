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
  const usesMedia = source => /(?:attachment:|\[\[music:track:)[a-f0-9]{32}/.test(source);

  async function openEditor(state, tagIds, draft = false) {
    if (state.editing || state.opening || state.loading || !tagIds.length) return;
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
      if (current()) state.editing = { type, record: data, draft, settings };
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
          labels, status ? m('small.ExtPostTemplate-status', status) : null,
          !status && item.hasBountyLimits ? m('small.ExtPostTemplate-status', '已设悬赏上限') : null,
        ]),
        m('button.Button.ExtPostAdmin-action[type=button]', {
          disabled, 'aria-label': action + ' · ' + names.join('、'), onclick: () => openEditor(state, item.tagIds),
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
          }, [m('i.fas.fa-plus[aria-hidden=true]'), '选择标签'])),
        m('.ExtPostAdmin-actions.ExtPostTemplate-actions', [
          m('button.Button.ExtPostAdmin-action[type=button]', {
            disabled: disabled || !draft.tagIds.length, onclick: () => openEditor(state, draft.tagIds, true),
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

  const PreviewBody = {
    oncreate(vnode) { this.onupdate(vnode); },
    onupdate({ dom, attrs: { html, composer, wikiPreview } }) {
      if (html === this.lastHtml && wikiPreview === this.lastWikiPreview) return;
      this.lastHtml = html;
      this.lastWikiPreview = wikiPreview;
      document.dispatchEvent(new CustomEvent('ext:render-post-markup', {
        detail: { root: dom, anchor: 'template-preview', preview: true, composer, wikiPreview, isWiki: !!wikiPreview },
      }));
    },
    view({ attrs }) { return m('.Post-body', m.trust(attrs.html)); },
  };

  const Editor = {
    oninit({ state, attrs: { type, record } }) {
      const Stream = core('utils/Stream');
      state.initial = normalize(record.source ?? '');
      state.hasMedia = usesMedia(state.initial);
      state.composer = { fields: { content: Stream(state.initial) }, extTemplateType: type, extTemplateTagIds: record.tagIds };
      state.previewRequest = 0;
    },
    onremove({ state }) {
      clearTimeout(state.previewTimer);
      state.previewRequest++;
      state.composer.extTemplateDisposed = true;
      state.composer.editor?.destroy();
    },
    view({ state, attrs: { type, record, settings, onclose, onsaved } }) {
      const { composer } = state;
      const { tagIds, selection: expectedSelection, revision: expectedRevision } = record;
      const updatePreview = async () => {
        const request = ++state.previewRequest;
        const source = composer.fields.content();
        try {
          const { data } = await api(path + '/preview', 'POST', { tagIds, expectedSelection, source }, {
            messages, showError: () => request === state.previewRequest,
          });
          if (request === state.previewRequest) {
            state.preview = {
              html: data.html,
              wikiPreview: type.editorKey === 'wiki' ? { content: source, title: 'Wiki 条目预览', tagIds } : null,
            };
          }
        } catch (error) {
          if (request === state.previewRequest) {
            state.preview = { failed: true };
            if (!error?.alert) notifyError('无法预览模板，请重试。');
          }
        } finally {
          m.redraw();
        }
      };
      const save = async source => {
        if (state.saving) return;
        const body = { tagIds, expectedSelection, expectedRevision, source };
        if (settings && source !== null) {
          const values = settings.read();
          if (!values) return;
          Object.assign(body, values);
        }
        state.saving = true;
        composer.extTemplateSaving = true;
        try {
          const { data } = await api(path, 'PUT', body, { messages });
          onsaved(data);
        } catch (error) {
          if (!error?.alert) notifyError('保存模板失败，请重试。');
        } finally {
          state.saving = false;
          composer.extTemplateSaving = false;
          m.redraw();
        }
      };
      const discard = () => (composer.fields.content() === state.initial && !settings?.changed())
        || window.confirm('放弃本次模板编辑？');
      const remove = record.source === null ? null : button('删除模板', () => {
        if (window.confirm('删除这份新帖模板？')) save(null);
      }, !!state.saving);

      return m('.ExtPostTemplate-editor', { role: 'group', 'aria-label': '模板编辑器' }, [
        m('p.ExtPostTemplate-context', [
          docs.tagView(tagIds).labels,
          m('span', type?.label ?? issues[record.issue] ?? '类型不可用'),
          type && record.example ? m('button.Button.ExtPostAdmin-action[type=button]', {
            disabled: !!state.saving || composer.fields.content() !== '',
            onclick: () => {
              if (composer.fields.content() === '') composer.editor?.insertBetween(0, 0, normalize(record.example));
            },
          }, '填入示例') : null,
        ]),
        settings?.view(!!state.saving),
        type ? m(core('components/TextEditor'), {
          composer, value: state.initial, disabled: !!state.saving, submitLabel: '保存模板',
          placeholder: settings ? '新帖初始正文（可留空）' : '输入新帖的初始正文',
          submitIcon: 'fas fa-save',
          onTextEditorBuilt: () => composer.editor.el?.setAttribute('aria-label', '模板正文'),
          onchange(source) {
            const wasEmpty = composer.fields.content() === '';
            const hadMedia = state.hasMedia;
            state.hasMedia = usesMedia(source);
            composer.fields.content(source);
            if (hadMedia !== state.hasMedia || record.example && wasEmpty !== (source === '')) m.redraw();
            if (state.preview) {
              state.previewRequest++;
              clearTimeout(state.previewTimer);
              state.previewTimer = setTimeout(updatePreview, 300);
            }
          },
          onsubmit: save,
          previewLabel: '预览模板',
          preview() {
            state.previewRequest++;
            clearTimeout(state.previewTimer);
            if (state.preview) state.preview = null;
            else {
              state.preview = {};
              updatePreview();
            }
          },
        }) : [
          m('p.ExtPostTemplate-status', messages[record.issue] ?? '重新载入帖子类型设置后可继续编辑。'),
          m('textarea.FormControl.TextEditor-editor[readonly]', { value: state.initial, 'aria-label': '模板正文' }),
        ],
        state.preview && !state.preview.failed ? m('div.ExtPostTemplate-preview', { 'aria-label': '正文预览' }, [
          state.preview.html === undefined ? m('p[role=status]', '正在预览…')
            : state.preview.html ? m(PreviewBody, { html: state.preview.html }) : m('p[role=status]', '没有可预览的正文。'),
        ]) : null,
        state.hasMedia ? m('p.ExtPostTemplate-status', window.ExtAttachmentEditor.templateNotice) : null,
        m('.ExtCommunity-actions', [
          remove,
          button('关闭编辑', () => { if (discard()) onclose(); }, !!state.saving),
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
      state.refresh = ({ detail }) => {
        state.catalogue = detail;
        load(state, detail);
      };
      document.addEventListener('ext:document-rules-saved', state.refresh);
    },
    onremove({ state }) {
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
