(() => {
  'use strict';

  const { register, path, memberPath, memberLink, can, api, list, rows, line: row, btn: button } = window.extOperations;
  const { field, select, formatAmount, notifySuccess, notifyError } = window.ExtCommunity;
  const orderStates = { completed: '已成交', refunded: '已退款' };
  const invitationStates = { available: '待使用', redeemed: '已核销', expired: '已过期', revoked: '已作废' };
  const rewardStates = { none: '无奖励', waiting: '等待核销或验证', pending: '待发放', paid: '已到账', blocked: '需处理', skipped: '已跳过' };
  const requestStates = { pending: '待审', approved: '已通过', rejected: '已驳回' };
  const blockers = {
    read_only: '仅有查询权限', payment_permission: '付费订单还需要退回款项的权限。',
    not_refundable: '该商品成交时不支持退款。', provider_unavailable: '暂时无法核实此类商品的退款条件。',
    delivery_unavailable: '本单交付的权益无法全部收回。', invitation_used: '邀请码已核销，无法退款。',
    settlement_unavailable: '收款账户目前无法退回全款，请核对结算情况。',
  };
  const issues = {
    invitee_deleted: '受邀人账号已删除。', currency_not_found: '找不到奖励币种，请核对原订单。',
    currency_unavailable: '请先启用奖励币种。', insufficient_funds: '请先核对出资账户余额。',
    idempotency_conflict: '发奖记录不一致，请核对原交易。', transaction_retry: '发放时出现冲突。',
    invalid_transfer: '请核对奖励配置。', amount_out_of_range: '奖励金额超出范围。',
  };
  const errors = {
    permission_denied: '当前账号没有操作权限。', order_not_found: '订单不存在或不可访问。',
    invitation_not_found: '邀请记录不存在。', invitation_changed: '邀请码已变更，请重新核对。',
    refund_request_changed: '退款申请已更新，请重新核对。', refund_unavailable: '暂时无法退款，请核对交付和支付状态。',
    reward_retry_unavailable: '当前状态不能重试。', invalid_field: '请检查输入的内容。',
  };
  const clock = new Intl.DateTimeFormat('zh-CN', { dateStyle: 'medium', timeStyle: 'short' });
  const time = value => value ? clock.format(new Date(value)) : '—';
  const link = (section, id, label) => m(m.route.Link, { href: path(section, id) }, label);
  const transaction = id => can('wallet.audit') ? m(m.route.Link, { href: path('wallet') + '?transactionId=' + id }, '#' + id) : '#' + id;
  const amount = (state, value, id) => {
    const currency = state.currencies[id];
    return currency ? formatAmount(value, currency.scale) + ' ' + currency.name : id ? '币种不可用' : '免费';
  };
  const status = item => item.status === 'available' ? '待使用'
    : item.status !== 'redeemed' ? invitationStates[item.status]
    : item.rewardStatus === 'waiting' ? '等待邮箱确认' : rewardStates[item.rewardStatus];

  function showError(error) {
    const code = error?.response?.errors?.[0]?.code;
    notifyError(Object.hasOwn(errors, code) ? errors[code] : '操作未完成，请重试。');
  }

  async function inspect(state) {
    state.item = null;
    state.failed = false;
    try {
      const { data, meta } = await api(state.endpoint);
      if (state.removed) return;
      state.item = data;
      state.currencies = meta?.currencies || {};
    } catch (error) {
      if (!state.removed) {
        state.failed = true;
        showError(error);
      }
    } finally { m.redraw(); }
  }

  async function act(state, suffix, payload, message) {
    if (state.busy || state.removed) return;
    state.busy = true;
    try {
      await api(state.endpoint + '/' + suffix, 'POST', payload);
      if (state.removed) return;
      state.reason = state.action = '';
      notifySuccess(message);
    } catch (error) {
      if (state.removed) return;
      showError(error);
      if (![403, 404, 409].includes(error.status)) return;
      state.reason = state.action = '';
    } finally { state.busy = false; m.redraw(); }
    await inspect(state);
  }

  function reasonForm(state, label, submitLabel, submit) {
    return m('form.ExtOps-row', { onsubmit: event => {
      event.preventDefault();
      if (!state.busy && state.reason?.trim()) submit(state.reason.trim());
    } }, [
      field(label, state.reason, value => { state.reason = value; },
        { required: true, maxlength: 500, disabled: state.busy, autofocus: true }),
      m('button.Button.Button--primary[type=submit]', { disabled: state.busy || !state.reason?.trim() }, submitLabel),
      button('取消', () => { state.action = state.reason = ''; }, state.busy),
    ]);
  }

  function orderDetail(state, item) {
    const { refund, refundAudit, refundEligibility, refundRequest, delivery } = item;
    const pending = refundRequest?.status === 'pending';
    const total = amount(state, item.totalAmount, item.currencyId);
    const approve = state.action === 'approve';
    const controls = [
      refundEligibility.allowed ? button(pending ? '同意退款' : '整单退款', () => { state.action = 'approve'; }, state.busy, true) : null,
      pending && can('shop.refund') ? button('驳回申请', () => { state.action = 'reject'; }, state.busy) : null,
    ];
    return [
      m('h3', '#' + item.id + ' · ' + item.product.name),
      row('买家', memberLink(item.buyerId, '会员 #' + item.buyerId)),
      row('成交时间', time(item.completedAt)), row('购买数量', item.quantity), row('成交总额', total),
      item.paymentId ? row('支付交易', transaction(item.paymentId)) : null,
      row('交付内容', delivery.invitationId && can('invitations.view')
        ? link('invitations', delivery.invitationId, '查看邀请码 #' + delivery.invitationId) : delivery.label),
      delivery.items?.map(child => row(child.name, child.state === 'already_owned' ? '已拥有 · 保留'
        : refund ? '本单权益已撤销' : '本单发放 · 退款时收回')),
      refundRequest ? [
        row('退款申请', requestStates[refundRequest.status] + ' · ' + time(refundRequest.requestedAt)),
        refundRequest.reason ? row('申请原因', refundRequest.reason) : null,
        refundRequest.rejection ? row('驳回说明', refundRequest.rejection) : null,
      ] : null,
      refund ? [
        row('已退款', '退款单 #' + refund.id + ' · ' + time(refund.refundedAt)),
        refund.refundPaymentId ? row('退款交易', transaction(refund.refundPaymentId)) : null,
        refundAudit ? [row('处理人', '#' + refundAudit.actorId), row('退款理由', refundAudit.reason)] : null,
      ] : [
        !refundEligibility.allowed ? m('p.ExtOps-muted', blockers[refundEligibility.reason] || '请重新核对退款条件。') : null,
        state.action ? reasonForm(state, approve ? '退款理由（内部）' : '驳回说明（买家可见）',
          approve ? (item.paymentId ? '确认退回 ' + total : '确认收回交付') : '确认驳回',
          reason => act(state, approve ? 'refunds' : 'refund-rejections',
            { reason, ...(pending ? { refundRequestId: refundRequest.id } : {}) }, approve ? '整单退款已完成。' : '已驳回申请。'))
          : m('.ExtOps-actions', controls),
      ],
    ];
  }

  function invitationDetail(state, item) {
    const party = (key, label) => {
      const userId = item[key + 'Id'];
      const actual = item.rewardResult[key];
      const promised = amount(state, item[key + 'Amount'], item.currencyId);
      const delivered = actual == null ? '' : ' · 实发 ' + amount(state, actual, item.currencyId);
      return row(label, [userId ? memberLink(userId, '#' + userId) : '—', item.currencyId ? ' · 约定 ' + promised + delivered : '']);
    };
    const { lastAction } = item;
    const replace = state.action === 'replace';
    const order = '#' + item.orderId;
    return [
      m('h3', '邀请 #' + item.id + ' · ' + status(item)),
      row('来源订单', can('shop.refund') || can('shop.orders.view') ? link('orders', item.orderId, order) : order),
      row('发放时间', time(item.issuedAt)), row('有效期至', time(item.expiresAt)),
      row('核销', item.redeemedAt ? time(item.redeemedAt) : invitationStates[item.status]),
      item.redeemedAt ? row('邮箱确认', time(item.confirmedAt)) : null,
      party('inviter', '邀请人'), party('invitee', '受邀人'),
      item.transactionId ? row('奖励交易', transaction(item.transactionId)) : null,
      item.nextRunAt ? row('下次处理', time(item.nextRunAt)) : null,
      item.lastError ? m('p.ExtOps-muted', issues[item.lastError] || '请核对奖励状态及原交易。') : null,
      lastAction ? [row(lastAction.action === 'replace' ? '最近换码' : '作废时间', time(lastAction.at) + ' · 操作人 #' + lastAction.actorId),
        row('处理原因', lastAction.reason)] : null,
      item.rewardStatus === 'blocked' && can('invitations.retry') ? m('.ExtOps-actions',
        button('重试发奖', () => act(state, 'reward-retries', {}, '已重新查询发奖状态。'), state.busy, true)) : null,
      item.status === 'available' && can('invitations.revoke') ? state.action ? [
        m('p.ExtOps-muted', replace ? '旧码立即失效，购买者在背包查看新码。有效期不变。' : '此码将立即失效，订单不会自动退款。'),
        reasonForm(state, '处理原因', replace ? '确认换码' : '确认作废', reason => act(state, 'code-actions',
          { action: state.action, expectedActionId: lastAction?.id || null, reason }, replace ? '邀请码已更换。' : '邀请码已作废。')),
      ] : m('.ExtOps-actions', [
        button('换码', () => { state.action = 'replace'; }), button('作废', () => { state.action = 'revoke'; }),
      ]) : null,
    ];
  }

  function search(state) {
    const applied = window.extOperations.filters(state.section, state.filters);
    const userId = applied[state.memberKey] || null;
    if (userId !== state.userId) {
      m.route.set(memberPath(state.section, userId));
      return;
    }
    if (applied.status === 'pending') {
      delete applied.status;
      applied.pending = '1';
    }
    list(state, state.endpoint, applied);
  }

  function listing(state) {
    const { filters, page, orders, section } = state;
    const member = (key, label) => window.extOperations.memberField(label, filters[key], id => { filters[key] = id; },
      { caption: true, scope: filters, placeholder: '用户名或编号' });
    const input = (key, title, attrs = { inputmode: 'numeric', pattern: '[1-9][0-9]{0,18}' }) =>
      field(title, filters[key], value => { filters[key] = value; }, attrs);
    const choice = (key, title, options) => select(title, filters[key] || '', [['', '全部'], ...Object.entries(options)],
      value => { filters[key] = value; });
    return [
      m('form.ExtOps-row.ExtShopOps-filters', { onsubmit: e => { e.preventDefault(); search(state); } }, [
        input('orderId', '订单号'),
        orders ? [
          member('buyerId', '买家'), choice('status', '订单状态', { ...orderStates, pending: '退款待审' }),
          input('from', '起始日期', { type: 'date', max: filters.until || undefined }),
          input('until', '结束日期', { type: 'date', min: filters.from || undefined }),
        ] : [
          member('inviterId', '邀请人'), member('inviteeId', '受邀人'), choice('rewardStatus', '奖励状态', rewardStates),
        ],
        m('button.Button.Button--primary[type=submit]', { disabled: page.busy }, '查询'),
        button('清除', () => { state.filters = {}; search(state); }, page.busy),
      ]),
      rows(page, item => m('.ExtOps-item', { key: item.id }, [
        m(m.route.Link, { href: memberPath(section, state.userId, item.id) }, orders ? '#' + item.id + ' · ' + item.product.name : '邀请 #' + item.id + ' · 订单 #' + item.orderId),
        m('.ExtOps-muted', orders ? '买家 #' + item.buyerId + ' · ' + time(item.completedAt) : '邀请人 #' + (item.inviterId || '—')),
        m('strong', orders ? orderStates[item.status] : status(item)),
      ])),
    ];
  }

  function section(key) {
    return {
      oninit({ state, attrs: { id, userId } }) {
        state.section = key;
        state.orders = key === 'orders';
        state.userId = userId;
        state.memberKey = state.orders ? 'buyerId' : 'inviterId';
        const saved = window.extOperations.filters(key);
        state.filters = (saved[state.memberKey] || null) === userId ? saved : userId ? { [state.memberKey]: userId } : {};
        state.endpoint = (state.orders ? '/admin/shop/orders' : '/admin/invitations') + (id ? '/' + encodeURIComponent(id) : '');
        if (id && !/^[1-9][0-9]{0,18}$/.test(id)) state.invalid = true;
        else if (id) inspect(state);
        else search(state);
      },
      onremove({ state }) { state.removed = true; },
      view({ state, attrs: { id } }) {
        if (!id) return m('section.ExtOps-panel.ExtShopOps', listing(state));
        return m('section.ExtOps-panel.ExtShopOps', [
          m('.ExtOps-row', [m(m.route.Link, { href: memberPath(key, state.userId) }, '返回列表'), !state.failed && state.item
            ? button('刷新', () => { state.action = state.reason = ''; inspect(state); }, state.busy) : null]),
          state.invalid ? m('p.ExtOps-empty', '编号无效。') : state.failed ? button('重试', () => inspect(state)) : !state.item ? m('p.ExtOps-muted[role=status]', '正在加载…')
            : state.orders ? orderDetail(state, state.item) : invitationDetail(state, state.item),
        ]);
      },
    };
  }

  register('orders', '订单', section('orders'));
  register('invitations', '邀请', section('invitations'));
})();
module.exports = {};
