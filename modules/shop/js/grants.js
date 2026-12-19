(() => {
  'use strict';

  const { api, btn, can, line, link, list, path, rows, register, time, errorText } = window.extOperations;
  const { createPagedList, field, notifyError, notifySuccess } = window.ExtCommunity;
  const base = '/admin/shop/grants';
  const validId = id => /^[1-9][0-9]{0,18}$/.test(id || '');
  const status = { active: '生效中', scheduled: '待生效', expired: '已到期', revoked: '已撤销' };
  const equipment = { theme: '已装备为帖子主题', showcase: '展示于可见展柜', unused: '未在公开页面使用', unavailable: '款式不可用' };
  const issue = {
    grant_active: '已有生效中的人工授予，未重复发放。', grant_not_found: '找不到这笔授予。',
    grant_self: '不能操作自己的权益。', grant_unavailable: '这件商品不能单独授予。',
    grant_expired: '这次授予已到期。', product_changed: '商品已更新，请重新选择。',
    style_unavailable: '该样式已停用或不可用。',
  };
  const term = item => item.days === null ? '按商品约定' : item.days ? item.days + ' 天' : '永久';
  const source = item => item.orderId ? '订单 #' + item.orderId + ' · 第 ' + item.itemNo + ' 项' : ({ task_claim: '任务奖励', achievement_award: '成就奖励' }[item.source] ?? '授予单') + ' #' + item.id;
  const owner = user => user.displayName + ' · #' + user.id;
  const index = id => window.extOperations.memberPath('grants', id);
  const submit = (text, disabled) => m('button.Button.Button--primary[type=submit]', { disabled }, text);
  const send = fn => event => { event.preventDefault(); fn(); };
  const prompt = state => field('内部原因', state.reason, reason => {
    state.reason = reason;
    state.requestId = null;
  }, { disabled: state.busy, maxlength: 500, required: true });

  async function inspect(state, id) {
    state.failed = false;
    try {
      const { data } = await api(base + '/' + id);
      if (!state.removed) state.item = data;
    } catch (error) {
      state.failed = true;
      if (!state.removed) notifyError(issue[error.response?.errors?.[0]?.code] || errorText(error));
    } finally { m.redraw(); }
  }

  async function confirm(state) {
    if (state.busy || !state.reason?.trim()) return;
    state.busy = true;
    try {
      const reason = state.reason.trim();
      if (state.item) {
        await api(base + '/' + state.item.id + '/revocations', 'POST', { reason });
        if (state.removed) return;
        state.reason = '';
        state.revoking = false;
        state.item.canRevoke = false;
        notifySuccess('本次授予已撤销。');
        await inspect(state, state.item.id);
      } else {
        state.requestId ??= crypto.randomUUID();
        const { data } = await api(base, 'POST', {
          requestId: state.requestId, userId: state.owner.id, productId: state.selected.id, expectedRevision: state.selected.revision, reason,
        });
        if (state.removed) return;
        notifySuccess('已发放权益。');
        m.route.set(window.extOperations.memberPath('grants', state.owner.id, data.id));
      }
    } catch (error) {
      if (!state.removed) notifyError(issue[error.response?.errors?.[0]?.code] || errorText(error));
    } finally { state.busy = false; m.redraw(); }
  }

  function detail(state) {
    const item = state.item;
    const sourceLink = item.orderId && (can('shop.refund') || can('shop.orders.view'))
      ? link(path('orders', item.orderId), source(item)) : source(item);
    return [
      link(index(item.userId), '返回该会员的权益列表'),
      m('h3', item.name), line('会员', window.extOperations.memberLink(item.userId, item.owner + ' · #' + item.userId)), line('取得方式', sourceLink),
      line('权益标识', item.key + ' / ' + item.variant), line('状态', status[item.status]),
      line('生效时间', time(item.startsAt)), line('到期时间', item.expiresAt ? time(item.expiresAt) : '永久'),
      item.equipment ? line('当前展示', equipment[item.equipment]) : null,
      line('其他有效来源', String(item.otherSources)),
      !item.orderId ? [line('授予人', '#' + item.actorId), line('授予原因', item.reason)] : null,
      item.revokedAt ? line('撤销时间', time(item.revokedAt)) : null,
      item.revokedBy ? [line('撤销人', '#' + item.revokedBy), line('撤销原因', item.revocationReason)] : null,
      item.canRevoke ? state.revoking ? [
        m('p.ExtOps-muted', item.otherSources ? '仅撤销这一笔。其他有效来源仍然保留。' : '撤销后将失去这项权益。'),
        m('form.ExtOps-row', { onsubmit: send(() => confirm(state)) }, [
          prompt(state), submit('确认撤销', state.busy || !state.reason?.trim()),
          btn('取消', () => { state.revoking = false; state.reason = ''; }, state.busy),
        ]),
      ] : btn('撤销本次授予', () => { state.revoking = true; }) : null,
    ];
  }

  function search(state) {
    state.selected = state.requestId = state.reason = null;
    state.search ??= {};
    list(state.search, '/admin/shop/grant-products', { q: state.query, limit: '8' });
  }

  function editor(state) {
    return [
      m('h3', '补发权益 · ' + owner(state.owner)),
      state.selected ? [
        line('所选商品', state.selected.name + ' · ' + term(state.selected)),
        m('form.ExtOps-row', { onsubmit: send(() => confirm(state)) }, [
          prompt(state), submit('确认发放', state.busy || !state.reason?.trim()),
          btn('重新选择', () => { state.selected = null; }, state.busy),
        ]),
      ] : [
        m('form.ExtOps-row', { onsubmit: send(() => search(state)) }, [
          field('按商品名查找', state.query, q => { state.query = q; }, { maxlength: 100 }),
          submit('搜索', state.search.page.busy),
        ]),
        rows(state.search.page, item => m('.ExtOps-item', { key: item.id }, [
          m('span', '#' + item.id + ' · ' + item.name), m('small', term(item)),
          btn('选择', () => { state.selected = item; state.requestId = state.reason = null; }),
        ])),
      ],
    ];
  }

  function lookup(state) {
    if (!validId(state.userId)) return;
    state.search = state.selected = state.owner = null;
    const id = state.userId;
    const page = state.page = createPagedList(async cursor => {
      const response = await api(base + '?userId=' + id + (cursor ? '&cursor=' + encodeURIComponent(cursor) : ''));
      if (!state.removed && state.page === page) state.owner = response.meta.user;
      return response;
    }, () => !state.removed && state.page === page);
    page.load().then(() => {
      if (!state.removed && state.page === page && page.failure) notifyError(errorText(page.failure.error));
      m.redraw();
    });
  }

  register('grants', '权益', {
    oninit({ state, attrs: { id, userId } }) {
      if (id) {
        if (validId(id)) inspect(state, id);
        else state.invalid = true;
      } else {
        state.userId = userId;
        if (validId(state.userId)) lookup(state);
      }
    },
    onremove({ state }) {
      state.removed = true;
      if (state.search) state.search.removed = true;
    },
    view({ state, attrs: { id, userId } }) {
      if (id) return m('section.ExtOps-panel.ExtShopOps', state.invalid ? '编号无效。' : state.failed
        ? btn('重试', () => inspect(state, id)) : state.item ? detail(state) : '正在读取…');
      return m('section.ExtOps-panel.ExtShopOps', [
        m('form.ExtOps-row', { onsubmit: send(() => state.userId === userId ? lookup(state) : m.route.set(index(state.userId))) }, [
          window.extOperations.memberField('会员', state.userId, value => {
            state.userId = value;
            state.page = state.owner = state.search = state.selected = null;
          }, { caption: true, required: true, disabled: state.busy }),
          submit('查看权益', state.busy || state.page?.busy || !validId(state.userId)),
        ]),
        state.owner ? m('.ExtOps-row', [
          m('h3', owner(state.owner)),
          state.owner.id === app.session.user.id() ? null : state.search
            ? btn('关闭补发', () => { state.search = null; }, state.busy)
            : btn('补发权益', () => search(state), false, true),
        ]) : null,
        state.search ? editor(state) : null,
        rows(state.page, item => m('.ExtOps-item', { key: item.id }, [
          link(window.extOperations.memberPath('grants', userId, item.id), item.name), m('small', source(item)), m('strong', status[item.status]),
        ])),
      ]);
    },
  });
})();
module.exports = {};
