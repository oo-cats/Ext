(() => {
  'use strict';
  const { list, rows, link, can, btn, api, time, errorText } = window.extOperations;
  const { formatAmount, notifySuccess, notifyError } = window.ExtCommunity;
  const filters = { soon: '即将截止', mine: '我发起的', participated: '我参与的' };
  const statuses = { open: '待结算', refund_error: '退款异常', awarded: '已采纳', refunded: '已退款' };
  const phases = { collecting: '征集中', refundPending: '待退款', awarded: '已采纳', refunded: '已退款' };
  const reasons = {
    expired: '悬赏到期', moderator_cancelled: '管理取消', discussion_hidden: '讨论隐藏', discussion_deleted: '讨论删除',
  };
  const errors = {
    revision_conflict: '悬赏记录已变更，请重新核对。',
    bounty_closed: '这笔悬赏已结算或状态发生变化，请重新核对。',
    currency_unavailable: '币种已停用，请检查币种设置。',
    insufficient_funds: '托管余额不足，请核对退款记录。',
  };
  const discussion = row => row.discussionId ? link(app.route('discussion', { id: row.discussionId }), row.title)
    : '悬赏 #' + row.id + ' · 讨论不可见';
  const reward = row => formatAmount(row.amount, row.currency.scale) + ' ' + row.currency.name;
  const current = owner => !owner.removed && owner.actor === app.session.user;

  window.ExtCommunity.BountyList = {
    oninit({ attrs }) {
      this.actor = app.session.user;
      const filter = m.route.param('filter');
      this.filter = attrs.todo ? 'todo' : Object.hasOwn(filters, filter) ? filter : 'soon';
      list(this, '/bounties/inbox', { filter: this.filter });
    },
    onremove() { this.removed = true; },
    view({ attrs }) {
      if (!current(this)) return null;
      const Link = flarum.reg.get('core', 'common/components/Link');
      const empty = this.page.items?.length === 0 && !this.page.failure && !this.page.busy;
      return m('section.ExtOps.ExtBounty-list', [
        !attrs.todo && m('nav.ExtActivity-nav[aria-label=悬赏筛选]', Object.entries(filters).map(([filter, title]) =>
          m(Link, { className: 'Button', href: app.route('ext.activities', { view: 'bounties', filter }),
            'aria-current': this.filter === filter ? 'page' : undefined }, title))),
        empty ? m('p.ExtOps-empty', attrs.todo ? '暂无待采纳的回答。' : '暂无符合条件的悬赏。')
          : rows(this.page, row => m('.ExtOps-item', { key: row.id }, [
            m('div', [discussion(row), m('small', '截止于 ' + time(row.expiresAt))]),
            !attrs.todo && phases[row.phase], m('strong', reward(row)),
          ])),
      ]);
    },
  };

  function details(row) {
    const tx = row.closeTransactionId;
    const label = '结算流水 #' + tx;
    return m('.ExtBounty-info', [
      m('strong', discussion(row)),
      m('small', [phases[row.phase], row.status === 'open' && ' · 截止于 ' + time(row.expiresAt),
        reasons[row.closeReason] && ' · ' + reasons[row.closeReason]]),
      row.lastErrorCode && m('small.ExtOps-error', errors[row.lastErrorCode] || '退款失败，请核对退款记录。'),
      row.lastErrorCode && row.nextRunAt && m('small', '下次自动重试 ' + time(row.nextRunAt)),
      row.closeNote && m('small', '取消原因 · ' + row.closeNote),
      tx && m('small', can('wallet.audit') ? link('/manage/wallet?transactionId=' + tx, label) : label),
    ]);
  }

  window.extOperations.register('bounties', '悬赏', {
    oninit() { this.actor = app.session.user; this.load('open'); },
    load(status) { this.status = status; list(this, '/admin/bounties', { status }); },
    onremove() { this.removed = true; },
    action(row, retry) {
      let reason = '', busy = false;
      const title = retry ? '重试退款' : '取消并退款';
      window.extOperations.dialog({ title: () => title, content: close => [
        m('p', (row.title || '悬赏 #' + row.id) + ' · ' + reward(row)),
        !retry && m('label.ExtOps-field', ['取消原因（仅管理人员可见）', m('textarea.FormControl', {
          value: reason, maxlength: 1000, required: true, disabled: busy, oninput: e => reason = e.target.value,
        })]),
        m('.ExtOps-actions', [
          btn('返回', close, busy),
          btn(busy ? '正在处理…' : title, async () => {
            if (busy || !current(this) || !retry && !reason.trim()) return;
            busy = true;
            try {
              const { data } = await api('/admin/bounties/' + row.id + (retry ? '/retry-refund' : '/cancel'), 'POST',
                { expectedRevision: row.revision, ...(retry ? {} : { reason: reason.trim() }) });
              if (!current(this)) return;
              close();
              this.load(this.status);
              notifySuccess(data.status === 'refunded' ? '赏金已退回原账户。' : '已提交退款重试。');
            } catch (e) {
              if (!current(this)) return;
              const code = e?.response?.errors?.[0]?.code;
              if (e.status === 409) {
                close();
                this.load(this.status);
              }
              notifyError(errors[code] || errorText(e));
            } finally { busy = false; m.redraw(); }
          }, busy || !retry && !reason.trim(), true),
        ]),
      ] });
    },
    view() {
      if (!current(this)) return null;
      return m('section.ExtOps-panel', [
        m('.ExtOps-row', [
          Object.entries(statuses).map(([key, label]) => btn(label, () => this.load(key), false, this.status === key)),
          btn('刷新', () => this.load(this.status), this.page.busy),
        ]),
        rows(this.page, row => m('.ExtOps-item.ExtBounty-record', { key: row.id }, [
          details(row), m('strong', reward(row)),
          (row.canRetry || row.canCancel) && m('.ExtOps-actions', [
            row.canRetry && btn('重试退款', () => this.action(row, true)),
            row.canCancel && btn('取消并退款', () => this.action(row, false)),
          ]),
        ])),
      ]);
    },
  });
})();
module.exports = {};
