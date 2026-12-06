(() => {
  'use strict';

  const { api, button, field, work, feedback, tab } = window.ExtCommunity;
  const path = '/admin/attachments/quota';
  const labels = { total: '总空间', image: '图片', audio: '音频', document: '文档' };
  const mebibyte = 1024 ** 2;
  const displaySize = bytes => bytes == null ? '' : bytes / mebibyte;

  const Quotas = {
    oninit({ state }) {
      work(state, async () => { state.defaults = (await api(path)).data; });
    },

    view({ state }) {
      const inputs = (values, optional) => Object.entries(labels).map(([key, label]) => field(label + '（MiB）', displaySize(values[key]), null, {
        type: 'number', min: 0, max: Number.MAX_SAFE_INTEGER / mebibyte, step: 'any',
        oninput: event => {
          const { value, valueAsNumber } = event.target;
          values[key] = value === '' ? null : Math.round(valueAsNumber * mebibyte);
          event.redraw = false;
        },
        required: !optional, disabled: state.busy,
        placeholder: optional ? String(displaySize(state.defaults?.[key])) : undefined,
      }));
      const submit = text => m('button.Button.Button--primary[type=submit]', { disabled: state.busy }, text);
      const commit = action => event => {
        event.preventDefault();
        state.notice = '';
        return work(state, action);
      };
      const loadUser = async () => {
        const id = state.query;
        state.user = null;
        state.user = (await api(path + '/' + id)).data;
        state.userId = id;
      };

      return m('section.ExtAdmin-page.ExtAttachmentQuotaAdmin', [
        m('.ExtAdmin-heading', m('h2', '附件额度')),
        state.defaults ? m('form.ExtAdmin-panel', { onsubmit: commit(async () => {
          state.defaults = (await api(path, 'PUT', state.defaults)).data;
          state.notice = '默认额度已保存。';
        }) }, [
          m('.ExtAdmin-heading', [m('h3', '每用户默认额度'), submit('保存默认额度')]),
          m('.ExtAdmin-quotaFields', inputs(state.defaults, false)),
        ]) : !state.busy ? button('重新读取额度', () => work(state, async () => {
          state.defaults = (await api(path)).data;
        })) : null,
        m('section.ExtAdmin-panel.ExtAdmin-stack', [
          m('.ExtAdmin-heading', m('h3', '单用户额度')),
          m('form.ExtAdmin-toolbar.ExtAdmin-quotaLookup', { onsubmit: commit(loadUser) }, [
            field('用户 ID', state.query, value => { state.query = value; state.user = null; }, {
              type: 'number', min: 1, max: 4294967295, required: true, disabled: state.busy,
            }),
            submit('查询用户'),
          ]),
          state.user ? m('form', { onsubmit: commit(async () => {
            state.user = (await api(path + '/' + state.userId, 'PUT', state.user.overrides)).data;
            state.notice = '用户额度已保存。';
          }) }, [
            m('p.ExtAdmin-meta', '留空使用站点默认额度。'),
            m('.ExtAdmin-quotaFields', inputs(state.user.overrides, true)),
            submit('保存用户额度'),
          ]) : null,
        ]),
        feedback(state),
      ]);
    },
  };

  tab('admin', 'attachments', '附件空间', Quotas);
})();

module.exports = {};
