(() => {
  'use strict';
  const { api, button, field, select, toggle, work, feedback, tab } = window.ExtCommunity;
  const path = '/admin/wallet/currencies';
  const statuses = [['', '全部币种'], ['true', '已启用'], ['false', '已停用']];
  const blank = () => ({ code: '', name: '', scale: 0, enabled: true });

  async function load(state, cursor) {
    const query = new URLSearchParams();
    if (state.enabled) query.set('enabled', state.enabled);
    if (cursor) query.set('cursor', cursor);
    const { data, meta } = await api(query.size ? `${path}?${query}` : path);
    state.items = cursor ? [...state.items, ...data] : data;
    state.cursor = meta.nextCursor;
  }

  function edit(state, item = blank()) {
    state.record = { ...item };
    state.original = JSON.stringify(item);
    state.error = state.notice = '';
  }

  async function save(state) {
    const { id, revision, code, name, scale, enabled } = state.record;
    const details = { name, scale, enabled };
    const { data } = await api(id ? `${path}/${id}` : path, id ? 'PATCH' : 'POST',
      id ? { ...details, expectedRevision: revision } : { ...details, code });
    const index = state.items.findIndex(item => item.id === data.id);
    const matches = !state.enabled || state.enabled === String(data.enabled);
    if (index >= 0) state.items.splice(index, 1, ...(matches ? [data] : []));
    else if (matches && !state.cursor) state.items.push(data);
    state.record = null;
    state.notice = `币种「${data.name}」已保存。`;
  }

  function editor(state) {
    const item = state.record;
    const close = () => {
      if (JSON.stringify(item) !== state.original && !window.confirm('放弃尚未保存的币种修改？')) return;
      state.record = null;
      state.error = '';
    };
    return [
      m('.ExtAdmin-heading', [m('h2', item.id ? `编辑币种 · ${item.code}` : '新建币种'),
        button('返回列表', close, state.busy)]),
      feedback(state),
      m('form.ExtAdmin-panel', { onsubmit: event => { event.preventDefault(); work(state, () => save(state)); } },
        m('fieldset.ExtAdmin-stack', { disabled: state.busy }, [
          field('编码', item.code, value => { item.code = value.toUpperCase(); },
            { disabled: !!item.id, required: true, maxlength: 24, pattern: '[A-Z][A-Z0-9_\\-]{0,23}' }),
          field('名称', item.name, value => { item.name = value; }, { required: true, maxlength: 80 }),
          field(item.id ? '小数位数' : '小数位数（创建后固定）', item.scale, value => { item.scale = value === '' ? '' : Number(value); },
            { type: 'number', required: true, min: 0, max: 8, disabled: !!item.id, title: '创建后小数位数固定' }),
          toggle('启用币种', item.enabled, value => { item.enabled = value; }),
          m('.ExtAdmin-toolbar', m('button.Button.Button--primary[type=submit]', '保存币种')),
        ])),
    ];
  }

  tab('admin', 'wallet', '币种', {
    oninit({ state }) {
      state.enabled = '';
      work(state, () => load(state));
    },
    view({ state }) {
      return m('section.ExtAdmin-page.ExtAdmin-stack', state.record ? editor(state) : [
        m('.ExtAdmin-heading', [m('h2', '币种'), button('新建币种', () => edit(state), state.busy || !state.items, true)]),
        m('fieldset.ExtAdmin-toolbar', { disabled: state.busy }, select('启用状态', state.enabled, statuses, value => {
          if (state.enabled === value) return;
          state.enabled = value;
          state.items = state.cursor = null;
          state.notice = '';
          work(state, () => load(state));
        })),
        feedback(state),
        state.items?.length ? m('ul.ExtAdmin-list', state.items.map(item =>
          m('li.ExtAdmin-row', { key: item.id }, [
            m('div', [m('strong', item.name), m('p.ExtAdmin-meta', `${item.code} · #${item.id} · ${item.scale} 位小数`)]),
            m('.ExtAdmin-toolbar', [
              m('.ExtAdmin-meta', item.enabled ? '已启用' : '已停用'),
              m('button.Button[type=button]', { 'aria-label': `编辑 ${item.name}`, disabled: state.busy,
                onclick: () => edit(state, item) }, '编辑'),
            ]),
          ]))) : null,
        state.items && !state.items.length && !state.busy ? m('p.ExtAdmin-meta', '没有符合条件的币种。') : null,
        state.cursor ? m('.ExtAdmin-toolbar', button('加载更多币种', () => work(state, () => load(state, state.cursor)), state.busy))
          : !state.items && state.error ? m('.ExtAdmin-toolbar', button('重试', () => work(state, () => load(state)), state.busy)) : null,
      ]);
    },
  });
})();
module.exports = {};
