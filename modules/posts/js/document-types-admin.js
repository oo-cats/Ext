(() => {
  'use strict';

  const { api, button, work, feedback, tab } = window.ExtCommunity;
  const docs = window.ExtDocumentTypes;
  const registry = flarum.reg;
  const rulePath = '/admin/document-types';
  let catalogueRequest;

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
        const type = docs.findType(state.catalogue.types, rule.typeKey);
        if (type?.rootTag) {
          const affected = docs.templateList?.items().filter(item => item.tagIds.includes(rule.tagIds[0])) ?? [];
          const lines = affected.map(item => tagView(item.tagIds).names.join('、')).join('\n');
          if (!window.confirm('移除「' + names.join('、') + '」的主标签规则后，其子分类将失去原有归属。'
            + (lines ? '\n相关模板\n' + lines : '') + '\n仅需暂停新建时，请取消勾选「允许新建」。仍要移除吗？')) return;
        }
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
      const enabled = rules.filter(rule => rule.enabled).length;
      return m('li.ExtPostAdmin-entry', { key, 'data-type-key': key }, [
        m('.ExtPostAdmin-row.ExtPostTypes-row', [
          m('.ExtPostAdmin-name', label),
          m('.ExtPostTypes-combinations', [
            rules.map(rule => removeGroupButton(state, rule)),
            m('button.Button.Button--icon.ExtPostTypes-add[type=button]', {
              title: '添加标签组合',
              'aria-label': '添加标签组合 · ' + label,
              disabled: state.busy || !app.tagList || !type,
              onclick: () => addRule(state, type, rules),
            }, m('i.fas.fa-plus[aria-hidden=true]')),
          ]),
          m('.ExtPostAdmin-actions', [
            m('label.ExtPostTypes-enable', [
              m('input[type=checkbox]', {
                'aria-label': (type?.rootTag ? '允许新建 · ' : '启用 · ') + label,
                checked: enabled > 0 && enabled === rules.length,
                indeterminate: enabled > 0 && enabled < rules.length,
                disabled: state.busy || !app.tagList || !type || !rules.length,
                onchange: event => {
                  for (const rule of rules) rule.enabled = event.target.checked;
                  state.error = state.notice = '';
                },
              }),
              type?.rootTag ? '允许新建' : '启用',
            ]),
          ]),
        ]),
      ]);
    }));
  }

  function trial(state, types) {
    const ids = state.trial ?? [];
    const choose = () => chooseTags('试选发帖标签', tags => { state.trial = tags; }, {
      selectedTags: ids.map(id => app.store.getById('tags', id)).filter(Boolean), allowResetting: true,
      limits: { min: { total: 0 }, max: { total: 100 } },
    });
    const preview = () => {
      const result = docs.resolve(state.rules, ids, state.catalogue.types);
      const error = docs.errorOf(result, state.catalogue.types);
      const changed = JSON.stringify(state.rules) !== JSON.stringify(state.catalogue.rules);
      const title = error || (result.type?.label ?? '普通讨论');
      const tagIds = new Set(ids);
      const templates = (docs.templateList?.items() ?? []).filter(item => item.tagIds.every(id => tagIds.has(id))
        && (item.tagIds.length || !result.type && !error));
      const related = templates.filter(item => result.paused || !error &&
        docs.resolve(state.rules, item.tagIds, state.catalogue.types).type === result.type);
      return [
        m('.ExtPostAdmin-row', [
          m('.ExtPostAdmin-name', ids.length ? tagView(ids).labels : '未选择标签'),
          button('试选标签', choose, state.busy || !app.tagList),
        ]),
        m('.ExtPostAdmin-row[role=status]', [m('strong', '匹配结果 · ' + title),
          m('small.ExtPostTemplate-status', changed ? '未保存试算' : '按已保存规则试算')]),
        result.matched.map(rule => {
          const type = types.get(rule.typeKey);
          const status = !rule.enabled ? (type?.rootTag ? '暂停新建' : '已停用')
            : result.winners.includes(rule) ? (type?.rootTag ? '主标签优先' : '命中') : '被覆盖';
          return m('.ExtPostAdmin-row', [
            m('.ExtPostAdmin-name', tagView(rule.tagIds).labels),
            m('span', (type?.label ?? rule.typeKey) + ' · ' + status),
          ]);
        }),
        related.length > 0 && m('.ExtPostAdmin-row', [
          m('.ExtPostAdmin-name', '相关模板' + (changed ? '（当前已保存）' : '')),
          m('.ExtPostAdmin-actions', related.map(item =>
            m('button.Button.ExtPostAdmin-action[type=button]', {
              onclick: event => docs.templateList.open(item.tagIds, event.currentTarget),
            }, item.tagIds.length ? tagView(item.tagIds).names.join('、') : '普通讨论默认'))),
        ]),
      ];
    };
    return m('details.ExtPostAdmin-list', {
      ontoggle: event => { state.showTrial = event.currentTarget.open; },
    }, [
      m('summary.ExtPostAdmin-row', { style: { cursor: 'pointer' } }, m('strong', [m('i.fas[aria-hidden=true]', {
        className: state.showTrial ? 'fa-caret-down' : 'fa-caret-right',
      }), ' 试选标签与模板'])),
      state.showTrial && preview(),
    ]);
  }

  tab('admin', 'document-types', '帖子类型', {
    oninit({ state }) {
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
        trial(state, types),
      ]);
    },
  });
})();

module.exports = {};
