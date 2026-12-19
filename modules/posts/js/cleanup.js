(() => {
  'use strict';

  const { api, btn, fail, link, list, rows, register } = window.extOperations;
  const { notifySuccess, notifyError } = window.ExtCommunity;
  const url = '/admin/posts/cleanup';
  const labels = { hide: '隐藏', restore: '恢复' };
  const results = { success: '已处理', already: '已处理', changed: '内容或权限已变化', failed: '未处理，请重试' };
  const validId = value => /^[1-9]\d{0,9}$/.test(value);

  function row(state, item, preview = false) {
    const checked = state.ids.has(item.id);
    const status = state.results?.get(item.id);
    return m('.ExtOps-item', { key: item.id }, [
      m('div', [
        !preview && m('label', [
          m('input[type=checkbox]', {
            checked, disabled: state.busy || (!checked && state.ids.size >= 20),
            onchange: e => e.target.checked ? state.ids.add(item.id) : state.ids.delete(item.id),
          }), ' ', m('strong', item.title), ' · ',
        ]),
        link(app.route('discussion.near', { id: item.discussionId, near: item.number }), '#' + item.number),
        ' · 会员 #' + item.userId,
        m('small', item.excerpt),
        item.reason && m('small', '上次处理原因　' + item.reason),
      ]),
      status ? m('strong', results[status]) : !preview && m('span.ExtOps-muted', item.tags.join(' / ')),
    ]);
  }

  function groups(state) {
    const discussions = new Map();
    for (const item of state.preview.items) {
      if (!discussions.has(item.discussionId)) discussions.set(item.discussionId, []);
      discussions.get(item.discussionId).push(item);
    }
    return [...discussions].map(([id, items]) => m('section', { key: id }, [
      m('h3', items[0].title),
      m('p.ExtOps-muted', (items[0].tags.join(' / ') || '未分类') + ' · ' + items.length + ' 条回复'),
      items.map(item => row(state, item, true)),
    ]));
  }

  function search(state) {
    state.preview = state.results = null;
    state.ids.clear();
    state.reason = '';
    state.page = null;
    if (state.userId || state.discussionId) {
      list(state, url, { userId: state.userId, discussionId: state.discussionId, action: state.action });
    }
  }

  async function submit(state) {
    if (state.busy) return;
    state.busy = true;
    try {
      if (!state.preview) {
        const { data } = await api(url + '/preview', 'POST', {
          postIds: [...state.ids], action: state.action, reason: state.reason.trim(),
        });
        if (!state.removed) state.preview = data;
      } else {
        const { data } = await api(url, 'POST', { token: state.preview.token });
        if (state.removed) return;
        state.results = new Map(data.map(({ id, status }) => [id, status]));
        const count = data.filter(item => ['success', 'already'].includes(item.status)).length;
        if (count === data.length) notifySuccess('已处理 ' + count + ' 条回复。');
        else notifyError('已处理 ' + count + ' 条，其余回复请重新核对。');
      }
    } catch (error) {
      if (!state.removed) fail(error);
    } finally {
      state.busy = false;
      m.redraw();
    }
  }

  function filter(state, name, label) {
    const change = value => {
      state[name] = value;
      state.ids.clear();
      state.page = null;
    };
    if (name === 'userId') return window.extOperations.memberField('会员', state.userId, change, { disabled: state.busy });
    return m('input.FormControl[inputmode=numeric]', { value: state[name], placeholder: label,
      'aria-label': label, maxlength: 10, disabled: state.busy, oninput: e => change(e.target.value.trim()) });
  }

  register('cleanup', '批量处理回复', {
    oninit({ attrs, state }) {
      state.action = 'hide';
      state.ids = new Set();
      state.userId = validId(attrs.id) ? attrs.id : '';
      state.discussionId = '';
      search(state);
    },
    onremove({ state }) { state.removed = true; },
    view({ state }) {
      const label = labels[state.action];
      if (state.preview) return m('.ExtOps-panel', [
        m('h2', state.results ? '处理结果' : '确认' + label + ' ' + state.preview.items.length + ' 条回复'),
        m('p', '通知作者的原因　' + state.preview.reason),
        groups(state),
        m('.ExtOps-actions', [
          btn(state.results ? '返回列表' : '返回修改', () => {
            if (state.results) search(state);
            else state.preview = null;
          }, state.busy),
          !state.results && btn('确认' + label, () => submit(state), state.busy, true),
        ]),
      ]);

      const invalid = (!state.userId && !state.discussionId) || (state.userId && !validId(state.userId))
        || (state.discussionId && !validId(state.discussionId));
      return m('.ExtOps-panel', [
        m('.ExtOps-row', [m('h2', '批量处理回复'),
          ...Object.keys(labels).map(action => btn(labels[action], () => {
            state.action = action;
            if (!invalid) search(state);
          }, state.busy, state.action === action))]),
        m('p.ExtOps-muted', state.action === 'hide' ? '仅处理普通讨论的回复。首帖、悬赏和其他特殊讨论不在范围内。'
          : '仅显示通过此处隐藏且仍可恢复的回复。'),
        m('form.ExtOps-row', { onsubmit: e => { e.preventDefault(); if (!invalid && !state.busy) search(state); } }, [
          filter(state, 'userId', '会员编号'), filter(state, 'discussionId', '讨论编号'),
          m('button.Button[type=submit]', { disabled: invalid || state.busy }, '查询'),
        ]),
        rows(state.page, item => row(state, item)),
        state.ids.size > 0 && [
          m('label.ExtOps-field', ['处理原因（将通知作者）', m('textarea.FormControl', { rows: 2, maxlength: 300,
            value: state.reason, disabled: state.busy, oninput: e => { state.reason = e.target.value; } })]),
          m('.ExtOps-actions', [
            m('span.ExtOps-muted', '已选 ' + state.ids.size + ' / 20'),
            btn('预览' + label, () => submit(state), state.busy || !state.reason.trim(), true),
          ]),
        ],
      ]);
    },
  });
})();

module.exports = {};
