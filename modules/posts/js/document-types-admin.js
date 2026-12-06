(() => {
  'use strict';

  const { api, button, work, feedback, tab } = window.ExtCommunity;
  const docs = window.ExtDocumentTypes;
  const registry = flarum.reg;
  const rulePath = '/admin/document-types';
  let catalogueRequest;
  const ruleDialogs = new Map();
  docs.registerRuleDialog = (typeKey, label, open) => ruleDialogs.set(typeKey, { label, open });

  function chooseTags(title, update, options) {
    app.modal.show(() => registry.asyncModuleImport('ext:flarum/tags/common/components/TagSelectionModal'), {
      title, onsubmit: tags => update(tags.map(tag => String(tag.id()))), ...options,
    });
  }
  docs.chooseTags = chooseTags;

  function tagView(tagIds) {
    const tags = [];
    const missing = [];
    for (const id of tagIds) {
      const tag = app.store.getById('tags', id);
      if (tag) tags.push(tag);
      else missing.push('#' + id);
    }
    const tagsLabel = app.tagList && registry.get('flarum-tags', 'common/helpers/tagsLabel');
    return {
      names: [...tags.map(tag => tag.name()), ...missing],
      labels: [
        tags.length && tagsLabel ? tagsLabel(tags) : tags.map(tag => m('span.TagLabel', tag.name())),
        missing.map(label => m('span.TagLabel.untagged', label)),
      ],
    };
  }
  docs.tagView = tagView;

  function removeGroupButton(state, rule) {
    const title = rule.enabled ? '移除标签组合' : '移除已停用的标签组合';
    const { names, labels } = tagView(rule.tagIds);
    const label = names.length ? `${title} · ${names.join('、')}` : title;
    return m('button.ExtPostTypes-ruleTag[type=button]', {
      className: rule.enabled ? '' : 'is-disabled', disabled: state.busy, title: label, 'aria-label': label,
      onclick: () => {
        state.rules = state.rules.filter(item => item !== rule);
        state.error = state.notice = '';
      },
    }, [labels, m('span.ExtPostTypes-removeMark[aria-hidden=true]', '×')]);
  }

  function setCatalogue(state, data) {
    state.catalogue = data;
    state.rules = data.rules.map(rule => ({ ...rule, tagIds: [...rule.tagIds] }));
  }

  docs.loadAdmin = () => {
    catalogueRequest ??= Promise.all([api(rulePath), app.tagList?.load(['parent'])])
      .then(([{ data }]) => data).finally(() => { catalogueRequest = null; });
    return catalogueRequest;
  };
  const load = async state => setCatalogue(state, await docs.loadAdmin());

  function addRule(state, type, rules) {
    chooseTags('选择标签组合', tagIds => {
      const ids = new Set(tagIds);
      if (state.rules.some(rule => rule.tagIds.length === ids.size && rule.tagIds.every(id => ids.has(id)))) {
        app.alerts.show({ type: 'error' }, '此标签组合已有对应规则。');
        return;
      }
      if (!tagIds.length) return;
      state.rules.push({ typeKey: type.typeKey, tagIds, enabled: !rules.length || rules.some(rule => rule.enabled) });
      state.error = state.notice = '';
    }, {
      allowResetting: false,
      limits: { min: { total: 1 }, max: { total: type.rootTag ? 1 : 16 } },
      selectableTags: type.rootTag ? tags => tags.filter(tag => tag.isPrimaryParent()) : undefined,
    });
  }

  function ruleList(state, groups, types) {
    if (!groups.size) return m('p', '暂无可配置的帖子类型。');
    return m('ul.ExtPostAdmin-list.ExtPostTypes-rules[role=list]', Array.from(groups, ([key, rules]) => {
      const type = types.get(key);
      const label = type?.label ?? key;
      const full = type?.rootTag && rules.length > 0;
      const enabled = rules.filter(rule => rule.enabled).length;
      const dialog = ruleDialogs.get(key);
      return m('li.ExtPostAdmin-entry', { key, 'data-type-key': key }, [
        m('.ExtPostAdmin-row.ExtPostTypes-row', [
          m('.ExtPostAdmin-name', label),
          m('.ExtPostTypes-combinations', [
            rules.map(rule => removeGroupButton(state, rule)),
            full ? null : m('button.Button.Button--icon.ExtPostTypes-add[type=button]', {
              title: '添加标签组合',
              'aria-label': '添加标签组合 · ' + label,
              disabled: state.busy || !app.tagList || !type,
              onclick: () => addRule(state, type, rules),
            }, m('i.fas.fa-plus[aria-hidden=true]')),
          ]),
          m('.ExtPostAdmin-actions', [
            m('label.ExtPostTypes-enable', [
              m('input[type=checkbox]', {
                'aria-label': '启用 · ' + label,
                checked: enabled > 0 && enabled === rules.length,
                indeterminate: enabled > 0 && enabled < rules.length,
                disabled: state.busy || !app.tagList || !type || !rules.length,
                onchange: event => {
                  for (const rule of rules) rule.enabled = event.target.checked;
                  state.error = state.notice = '';
                },
              }),
              '启用',
            ]),
            dialog ? m('button.Button.ExtPostAdmin-action.ExtPostTypes-rulePanel[type=button]', {
              'aria-haspopup': 'dialog',
              onclick: event => {
                if (!state.dialogs.has(key)) state.dialogs.set(key, {});
                return dialog.open(state.dialogs.get(key), event.currentTarget);
              },
            }, dialog.label) : null,
          ]),
        ]),
      ]);
    }));
  }

  tab('admin', 'document-types', '帖子类型', {
    oninit({ state }) {
      state.dialogs = new Map();
      work(state, () => load(state));
    },

    view({ state }) {
      const config = state.catalogue;
      const title = m('h3.ExtPostTypes-title#ext-post-types-title', '帖子类型');
      if (!config) return m('section.ExtPostTypes-admin[aria-labelledby=ext-post-types-title]', [
        title, feedback(state), state.error ? button('重试', () => work(state, () => load(state))) : null,
      ]);
      const types = new Map([...new Set(config.types.map(type => type.typeKey))]
        .map(key => [key, docs.findType(config.types, key)]));
      const groups = new Map(Array.from(types.keys(), key => [key, []]));
      for (const rule of state.rules) {
        if (!groups.has(rule.typeKey)) groups.set(rule.typeKey, []);
        groups.get(rule.typeKey).push(rule);
      }
      const saveRules = () => work(state, async () => {
        state.notice = '';
        const { data } = await api(rulePath, 'PUT', { expectedRevision: config.revision, rules: state.rules });
        setCatalogue(state, data);
        document.dispatchEvent(new CustomEvent('ext:document-rules-saved', { detail: data }));
        state.notice = '帖子类型规则已保存。';
      });

      return m('section.ExtPostTypes-admin[aria-labelledby=ext-post-types-title]', [
        m('.ExtPostAdmin-heading', [title, button('保存帖子类型规则', saveRules, state.busy, true)]),
        feedback(state),
        ruleList(state, groups, types),
      ]);
    },
  });
})();

module.exports = {};
