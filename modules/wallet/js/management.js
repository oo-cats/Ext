(() => {
  'use strict';
  const ops = window.extOperations;
  const { path, api, btn, line, choices, dates, link, time, fail, list, rows } = ops;
  const { formatAmount, minorAmount, notifySuccess } = window.ExtCommunity;
  const base = '/admin/wallet';
  const names = {
    wallet_adjustment: '人工调整', wallet_reversal: '人工冲正', shop_order: '商城交易', shop_refund: '商城退款',
    post_tip: '打赏', invitation: '邀请奖励', task_claim: '任务', achievement_award: '成就', bounty: '悬赏',
  };
  const num = value => /^[1-9][0-9]{0,18}$/.test(value || '');
  const format = (value, c) => formatAmount(value, c.scale) + ' ' + c.name;
  const amount = (value, c) => m('strong.ExtOps-money', { className: value.startsWith('-') ? 'is-out' : 'is-in' },
    (value.startsWith('-') ? '' : '+') + format(value, c));
  function adjustment(owner, direction, original) {
    let { currency, amount: initial } = owner.selected;
    let meta = owner.meta;
    const label = original ? '冲正' : direction === 'credit' ? '发放' : '扣减';
    let value = original ? formatAmount(original.amount, currency.scale) : '';
    let reason = '', note = '', request, busy = false, uncertain = false, confirm = false;
    const edit = () => { request = null; confirm = false; };
    async function post(close) {
      if (busy) return;
      busy = true;
      try {
        const route = original ? '/adjustments/' + original.id + '/reversal' : '/adjustments';
        const { data } = await api(base + route, 'POST', request);
        close();
        notifySuccess(label + '已入账 · 交易 #' + data.transactionId);
        if (!owner.removed) owner.refresh(data.transactionId);
      } catch (error) {
        const code = error.response?.errors?.[0]?.code;
        uncertain = !code || error.status >= 500;
        if (!uncertain) {
          edit();
          if (['balance_changed', 'currency_changed', 'insufficient_funds'].includes(code)) {
            await owner.refresh(original?.transactionId);
            const latest = owner.selected;
            if (!owner.meta || owner.removed || latest?.currency.id !== currency.id || (!original && !latest.currency.enabled)) {
              close();
            } else {
              initial = latest.amount;
              currency = latest.currency;
              meta = owner.meta;
              if (original) value = formatAmount(original.amount, currency.scale);
              if (!meta.canNote) note = '';
            }
          } else if (['currency_unavailable', 'already_reversed', 'permission_denied'].includes(code)) {
            close();
            if (!owner.removed) owner.refresh(original?.transactionId);
          }
        }
        fail(error);
      } finally { busy = false; m.redraw(); }
    }
    ops.dialog({
      title: () => (confirm ? '确认' : '') + label + ' · ' + currency.name,
      content(close) {
        const units = minorAmount(value, currency.scale);
        const delta = units ? BigInt(units) * (direction === 'credit' ? 1n : -1n) : 0n;
        const after = BigInt(initial) + delta;
        const issue = !units ? '请输入大于零的金额，最多 ' + currency.scale + ' 位小数。'
          : after < 0n ? '余额不足，还差 ' + format(String(-after), currency) + '。'
          : after > 9223372036854775807n ? '金额超过可用范围。' : '';
        const next = () => {
          if (issue || !reason.trim()) return;
          request = { requestId: crypto.randomUUID(), reason: reason.trim(), expectedBalance: initial,
            ...(original ? {} : { direction, amount: units, userId: meta.user.id, currencyId: currency.id, expectedRevision: currency.revision }),
            ...(meta.canNote && note.trim() ? { note: note.trim() } : {}) };
          confirm = true;
        };
        return [
          line('目标会员', meta.user.username + ' · #' + meta.user.id),
          original && line('原交易', '#' + original.transactionId),
          confirm || original ? line('变动', amount(String(delta), currency))
            : m('label.ExtOps-field', ['金额', m('input.FormControl[inputmode=decimal]', {
              value, maxlength: 28, oninput: e => value = e.target.value,
            })]),
          line('可用余额', formatAmount(initial, currency.scale) + (units && !issue ? ' → ' + formatAmount(String(after), currency.scale) : '')),
          value && issue && m('p.ExtOps-error[role=alert]', issue),
          confirm ? [line('会员可见原因', reason), note && line('内部备注', note)]
            : [m('label.ExtOps-field', ['原因（会员可见）', m('textarea.FormControl', { rows: 2, maxlength: 200, value: reason, oninput: e => reason = e.target.value })]),
              meta.canNote && m('details', [m('summary', '内部备注（选填）'), m('textarea.FormControl', {
                'aria-label': '内部备注', rows: 2, maxlength: 500, value: note, oninput: e => note = e.target.value,
              })])],
          uncertain && m('p.ExtOps-error', '尚未确认入账结果。请用原请求核对，勿重新发起。'),
          m('.ExtOps-actions', confirm ? [
            !uncertain && btn('返回修改', edit, busy), btn(uncertain ? '核对结果' : '确认' + label, () => post(close), busy, true),
          ] : [btn('取消', close, busy), btn('下一步', next, busy || !!issue || !reason.trim(), true)]),
        ];
      },
    });
  }

  class Wallet {
    oninit({ attrs }) {
      this.id = attrs.id;
      this.lookup = this.id || '';
      this.mode = 'member';
      this.filters = {};
      this.currencyId = m.route.param('currencyId');
      if (this.id) this.refresh(m.route.param('transactionId'));
      else if (num(m.route.param('transactionId'))) {
        this.mode = 'transaction';
        this.lookup = m.route.param('transactionId');
        this.open(this.lookup, true);
      }
    }
    onremove() { this.removed = true; this.pending = null; }
    async refresh(transaction) {
      const request = this.request = {};
      this.loading = true;
      try {
        const { data, meta } = await api(base + '/users/' + this.id + '/balances');
        if (this.removed || this.request !== request) return;
        this.accounts = data;
        this.meta = meta;
        this.select(this.currencyId);
        if (num(transaction)) this.open(transaction);
      } catch (e) { this.accounts = this.meta = this.page = this.selected = null; fail(e); }
      finally { if (this.request === request) this.loading = false; m.redraw(); }
    }
    select(id) {
      this.detail = this.pending = null;
      this.selected = this.accounts.find(x => x.currency.id === id) ?? this.accounts[0];
      this.currencyId = this.selected?.currency.id;
      if (this.selected) this.filter();
    }
    filter() {
      list(this, base + '/transactions', { userId: this.id, currencyId: this.currencyId, ...this.filters });
    }
    async open(id, global = false) {
      const pending = this.pending = {};
      try {
        const { data, meta } = await api(base + '/transactions/' + id + (global ? '' : '?userId=' + this.id));
        if (pending !== this.pending || this.removed) return;
        if (global) {
          this.matches = [...new Set(data.movements.map(v => v.userId))].map(userId =>
            ({ id: userId, name: '会员 #' + userId, transaction: id, coin: data.movements.find(x => x.userId === userId).currencyId }));
          if (this.matches.length === 1) this.goto(this.matches[0]);
          return;
        }
        const coin = data.adjustment?.currencyId || data.movements[0]?.currencyId;
        if (coin && !data.movements.some(x => x.currencyId === this.currencyId)) this.select(coin);
        this.detail = { ...data, currencies: meta.currencies };
      } catch (e) { if (pending === this.pending) fail(e); }
      finally { m.redraw(); }
    }
    goto(entry) {
      this.matches = null;
      if (entry.id === this.id) {
        if (entry.coin) this.select(entry.coin);
        if (entry.transaction) this.open(entry.transaction);
        return;
      }
      m.route.set(path('wallet', entry.id), { transactionId: entry.transaction, currencyId: entry.coin });
    }
    search() {
      const text = this.lookup.trim().replace(/^#/, '');
      if (!num(text)) return window.ExtCommunity.notifyError(this.mode === 'transaction' ? '请输入交易号。' : '请选择会员。');
      this.pending = this.matches = null;
      if (this.mode === 'transaction') return this.open(text, true);
      this.goto({ id: text });
    }
    receipt(t) {
      const a = t.adjustment;
      const source = t.source;
      const href = source?.id && (source.kind === 'invitation' && ops.allowed('invitations')
        ? path('invitations', source.id) : source.kind.startsWith('shop_') && ops.allowed('orders')
          ? ops.memberPath('orders', this.id, source.id) : null);
      const insufficient = a?.direction === 'credit' && BigInt(a.amount) > BigInt(this.selected.amount);
      return m('section.ExtOps-panel', { oncreate: ({ dom }) => dom.scrollIntoView({ block: 'nearest' }) }, [
        m('.ExtOps-row', [m('h3', '交易 #' + t.id), btn('收起', () => this.detail = null)]),
        line('时间', time(t.postedAt)), line('来源', [names[source?.kind] || '其他', source?.id ? ' #' + source.id : '', href && link(href, ' 查看原单')]),
        t.movements.map(x => line('变动', amount(x.amount, t.currencies[x.currencyId]))),
        a && [line('入账后余额', format(a.balanceAfter, t.currencies[a.currencyId])), line('操作人', '#' + a.actorId),
          line('会员可见原因', a.reason), a.note && line('内部备注', a.note)],
        t.reversalOf && btn('查看原交易 #' + t.reversalOf, () => this.open(t.reversalOf)),
        t.reversedBy && btn('查看冲正 #' + t.reversedBy, () => this.open(t.reversedBy)),
        a?.canReverse && (insufficient ? m('p.ExtOps-error', '余额不足，还差 ' +
          format(String(BigInt(a.amount) - BigInt(this.selected.amount)), this.selected.currency) + '，无法冲正。')
          : m('.ExtOps-actions', btn('全额冲正', () => adjustment(this, a.direction === 'credit' ? 'debit' : 'credit', a)))),
      ]);
    }
    view() {
      const c = this.selected?.currency, meta = this.meta;
      return [
        m('form.ExtOps-row.ExtOps-panel.ExtOps-walletSearch', { onsubmit: e => { e.preventDefault(); this.search(); } }, [
          choices('查询方式', this.mode, { member: '会员', transaction: '交易号' }, v => {
            this.mode = v; this.lookup = ''; this.matches = this.pending = null;
          }),
          this.mode === 'member' ? ops.memberField('会员', this.lookup, id => {
            this.lookup = id; this.matches = this.pending = null;
          }, { placeholder: '用户名或会员编号', required: true, onSelect: user => this.goto(user) })
            : m('input.FormControl', { value: this.lookup, 'aria-label': '交易号', placeholder: '交易号', inputmode: 'numeric',
              oninput: e => { this.lookup = e.target.value; this.matches = this.pending = null; } }),
          m('button.Button.Button--primary', { disabled: !this.lookup.trim() || this.loading }, '查询'),
          this.matches && m('.ExtOps-row', this.matches.length ? this.matches.map(x => btn(x.name, () => this.goto(x))) : '未找到该会员'),
        ]),
        this.loading ? m('p.ExtOps-empty', '正在读取钱包…') : !this.id ? m('p.ExtOps-empty', '查找会员或交易，查看余额和流水。')
          : !meta ? btn('重新加载', () => this.refresh()) : !c ? m('p.ExtOps-empty', '暂无可用币种。') : [
            m('.ExtOps-panel.ExtOps-row.ExtOps-balance', [
              m('div', [m('h2', meta.user.username), m('small.ExtOps-muted', '会员 #' + this.id)]),
              m('div', [choices('币种', c.id, Object.fromEntries(this.accounts.map(x => [x.currency.id, x.currency.name + (x.currency.enabled ? '' : '（停用）')])), v => this.select(v)),
                m('strong', formatAmount(this.selected.amount, c.scale))]),
              m('.ExtOps-actions', [meta.canCredit && c.enabled && btn('＋ 发放', () => adjustment(this, 'credit'), false, true),
                meta.canDebit && c.enabled && btn('− 扣减', () => adjustment(this, 'debit')),
                !meta.canCredit && !meta.canDebit && m('small.ExtOps-muted', '仅可查账')]),
            ]),
            this.detail && this.receipt(this.detail),
            m('.ExtOps-panel', [
              m('.ExtOps-row', [m('h3', '交易流水'), choices('来源', this.filters.sourceKind || '', { '': '全部来源', ...names },
                v => { this.filters.sourceKind = v; this.filter(); }),
                dates(this.filters, 'from', '从'), dates(this.filters, 'until', '至'), btn('筛选', () => this.filter()),
                btn('清除', () => { this.filters = {}; this.filter(); })]),
              rows(this.page, t => m('button.ExtOps-item[type=button]', { key: t.id, onclick: () => this.open(t.id) }, [
                m('span', [m('strong', names[t.source?.kind] || '余额变动'), ' #' + t.id, m('small', time(t.postedAt))]),
                t.reversedBy && m('small', '已冲正'), amount(t.movements[0].amount, c),
              ])),
            ]),
          ],
      ];
    }
  }
  ops.register('wallet', '会员钱包', Wallet);
})();
module.exports = {};
