(() => {
  'use strict';
  const { api, button, formatAmount, createPagedList } = window.ExtCommunity;
  const reg = flarum.reg;
  const quiet = { showError: () => false };
  const read = path => api(path, 'GET', undefined, quiet);
  const member = () => app.session.user?.id() ?? null;
  const walletUrl = (user, currencyId, transactionId, filters = {}) => app.route('ext.wallet.profile', {
    username: user.slug(), ...filters, ...(currencyId ? { currencyId } : {}), ...(transactionId ? { transactionId } : {}),
  });
  const dateFormat = new Intl.DateTimeFormat('zh-CN', { dateStyle: 'medium', timeStyle: 'short' });

  const sourceNames = {
    wallet_adjustment: '人工调整', wallet_reversal: '人工冲正',
    task_claim: '任务奖励', achievement_award: '成就奖励', post_tip: '帖子打赏', invitation: '邀请注册奖励',
  };
  const bountyNames = { bounty_hold: '悬赏托管', bounty_award: '悬赏到账', reverse: '悬赏退回' };

  function transactionName(transaction) {
    const source = transaction.source;
    if (source?.kind === 'shop_order') return source.orderId ? '商城付款' : '商城入账';
    if (source?.kind === 'shop_refund') return source.orderId ? '商城退款' : '商城退回';
    if (source?.kind === 'bounty' && Object.hasOwn(bountyNames, transaction.kind)) return bountyNames[transaction.kind];
    if (source && Object.hasOwn(sourceNames, source.kind)) return sourceNames[source.kind];
    return transaction.reversalOf ? '交易撤销' : '余额变动';
  }

  const sourceOptions = { shop_order: '商城交易', shop_refund: '商城退款', bounty: '悬赏', ...sourceNames };
  const directions = { income: '收入', expense: '支出' };
  function routeFilters() {
    const filters = {};
    for (const [key, options] of Object.entries({ sourceKind: sourceOptions, direction: directions })) {
      const value = m.route.param(key);
      if (typeof value === 'string' && Object.hasOwn(options, value)) filters[key] = value;
    }
    for (const key of ['from', 'until']) {
      const value = m.route.param(key);
      if (typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value) && Number.isFinite(Date.parse(value))) filters[key] = value;
    }
    return filters;
  }

  function routeId(name) {
    const value = m.route.param(name);
    return typeof value === 'string' && /^[1-9][0-9]{0,18}$/.test(value) && BigInt(value) <= 9223372036854775807n ? value : '';
  }

  const message = (text, retry) => m('.ExtWallet-message', [
    m('span', { role: retry ? 'alert' : 'status' }, text),
    retry ? button('重试', retry) : null,
  ]);
  const signIn = () => m('.ExtWallet-message', [
    m('span', '登录后查看余额和收支明细。'),
    button('登录', () => app.modal.show(() => reg.asyncModuleImport('flarum/forum/components/LogInModal')), false, true),
  ]);

  app.initializers.add('local-ext-wallet', () => {
    const Page = reg.get('core', 'common/components/Page');
    const UserPage = reg.get('core', 'forum/components/UserPage');
    const LinkButton = reg.get('core', 'common/components/LinkButton');
    const DefaultResolver = reg.get('core', 'common/resolvers/DefaultResolver');
    const { extend } = reg.get('core', 'common/extend');

    class WalletPage extends UserPage {
      oninit(vnode) {
        super.oninit(vnode);
        this.loadUser(m.route.param('username'));
      }

      show(user) {
        if (this.removed) return;
        super.show(user);
        this.syncRoute();
        if (this.actor) app.setTitle('我的钱包');
      }

      onbeforeupdate(vnode, previous) {
        this.syncRoute();
        return super.onbeforeupdate?.(vnode, previous);
      }

      onremove(vnode) {
        this.removed = true;
        super.onremove?.(vnode);
      }

      syncRoute() {
        const owner = this.user?.id();
        const actor = owner === member() ? owner : null;
        if (this.actor !== actor) {
          this.actor = actor;
          this.balances = actor ? { currencies: new Map() } : null;
          this.activity = null;
          this.draft = this.changingCurrency = null;
          this.expanded = this.dateError = false;
        }
        if (!actor) return;
        const transactionId = routeId('transactionId');
        const currencyId = transactionId ? '' : routeId('currencyId');
        if (!transactionId && !this.balances.items && !this.balances.error) this.loadBalances(this.balances);
        const filters = transactionId ? {} : routeFilters();
        const key = JSON.stringify([currencyId, transactionId, filters]);
        if (this.activity?.key !== key) {
          if (this.changingCurrency !== currencyId || transactionId) {
            this.draft = { ...filters };
            this.expanded = this.dateError = false;
          }
          this.changingCurrency = null;
          const activity = createPagedList(async cursor => {
            if (transactionId) {
              const { data, meta } = await read('/wallet/transactions/' + transactionId);
              return { data: [{ ...data, currencies: meta?.currencies }] };
            }
            const query = new URLSearchParams(window.extOperations.params(filters));
            if (currencyId) query.set('currencyId', currencyId);
            if (cursor !== null) query.set('cursor', cursor);
            return read('/wallet/transactions' + (query.size ? '?' + query.toString() : ''));
          }, () => !this.removed && member() === actor && this.activity === activity);
          this.activity = Object.assign(activity, { currencyId, transactionId, filters, key });
          this.loadActivity(activity);
        }
      }

      async loadBalances(balances) {
        if (balances.busy) return;
        const actor = this.actor;
        const current = () => !this.removed && member() === actor && this.balances === balances;
        balances.busy = true;
        balances.error = false;
        try {
          const { data } = await read('/wallet/balances');
          if (!current()) return;
          balances.items = data;
          balances.currencies = new Map(data.map(({ currency }) => [currency.id, currency]));
        } catch {
          if (current()) balances.error = true;
        } finally {
          if (current()) {
            balances.busy = false;
            m.redraw();
          }
        }
      }

      async loadActivity(activity, cursor = null, retry = false) {
        await (retry ? activity.retry() : activity.load(cursor));
        if (!this.removed && this.activity === activity) m.redraw();
      }

      async openBounty(activity, transaction) {
        if (activity.openingBounty) return;
        const actor = this.actor;
        const route = m.route.get();
        const current = () => !this.removed && member() === actor && this.activity === activity && m.route.get() === route;
        activity.bountyError = null;
        activity.openingBounty = transaction.id;
        try {
          const { data } = await read('/bounties/' + encodeURIComponent(transaction.source.id));
          if (current()) m.route.set(app.route('discussion', { id: data.discussionId }));
        } catch {
          if (current()) activity.bountyError = transaction.id;
        } finally {
          if (current()) {
            activity.openingBounty = null;
            m.redraw();
          }
        }
      }

      balancesView() {
        const balances = this.balances;
        return m('section.ExtWallet-section', { 'aria-labelledby': 'ext-wallet-balances' }, [
          m('h3#ext-wallet-balances', '余额'),
          balances.busy ? message('正在读取余额…') : null,
          balances.error ? message('余额读取失败。', () => this.loadBalances(balances)) : null,
          balances.items?.length === 0 ? message('暂无币种。') : null,
          balances.items?.length ? m('ul.ExtWallet-balances', balances.items.map(({ currency, amount }) =>
            m('li.ExtWallet-balance', { key: currency.id }, [
              m('div.ExtWallet-balanceLabel', [currency.name, currency.enabled ? null : m('small', '已停用')]),
              m('strong.ExtWallet-balanceAmount', formatAmount(amount, currency.scale)),
            ]))) : null,
        ]);
      }

      transactionView(transaction, activity) {
        const source = transaction.source;
        const date = new Date(transaction.postedAt);
        const destination = source?.activityId
          ? app.route('ext.activities.' + (source.kind === 'task_claim' ? 'task' : 'achievement'),
            { id: source.activityId, ...(source.periodKey ? { periodKey: source.periodKey } : {}) })
          : source?.discussionId ? app.route('discussion.near', { id: source.discussionId, near: source.number })
          : source?.invitationOrderId ? app.route('ext.shop.backpack', { username: this.user.slug(), order: source.invitationOrderId }) : null;
        return m('li.ExtWallet-entry', { key: transaction.id }, [
          m('.ExtWallet-entryInfo', [
            m('strong', transactionName(transaction)),
            destination && m(m.route.Link, { href: destination }, source.title || (source.discussionId ? '查看打赏楼层' : '查看邀请记录')),
            m('time', { datetime: transaction.postedAt }, dateFormat.format(date)),
            transaction.adjustment ? m('span', transaction.adjustment.reason) : null,
            transaction.adjustment && (transaction.reversalOf || transaction.reversedBy) ? m(LinkButton, {
              className: 'Button Button--text', href: walletUrl(this.user, null, transaction.reversalOf || transaction.reversedBy),
            }, transaction.reversalOf ? '查看原交易' : '查看冲正') : null,
            source?.orderId ? m(LinkButton, {
              className: 'Button Button--text', href: app.route('ext.shop.order', { id: source.orderId }),
            }, '查看订单') : null,
            source?.kind === 'bounty' && source.id ? button(
              activity.openingBounty === transaction.id ? '正在打开…' : '查看悬赏',
              () => this.openBounty(activity, transaction), Boolean(activity.openingBounty),
            ) : null,
            activity.bountyError === transaction.id ? m('small[role=status]', '当前无法查看该悬赏。') : null,
          ]),
          m('ul.ExtWallet-amounts', transaction.movements.map(line => {
            const currency = transaction.currencies?.[line.currencyId] ?? this.balances.currencies.get(line.currencyId);
            const debit = line.amount.startsWith('-');
            const direction = debit ? '支出' : '收入';
            const sign = debit ? '' : '+';
            const value = currency ? sign + formatAmount(line.amount, currency.scale) + ' ' + currency.name : '币种信息不可用';
            return m('li', { key: line.currencyId }, [m('small', direction), ' ', m('strong', value)]);
          })),
        ]);
      }

      activityView() {
        const activity = this.activity;
        if (activity.transactionId) {
          const unavailable = activity.failure?.error?.response?.errors?.[0]?.code === 'transaction_not_found';
          return m('section.ExtWallet-section', { 'aria-labelledby': 'ext-wallet-transactions' }, [
            m('.ExtWallet-sectionHead', [
              m('h3#ext-wallet-transactions', '流水详情'),
              m(LinkButton, { className: 'Button Button--text', href: walletUrl(this.user) }, '查看全部流水'),
            ]),
            activity.items?.length ? m('ul.ExtWallet-entries', activity.items.map(row => this.transactionView(row, activity))) : null,
            activity.busy ? message('正在读取流水…') : null,
            activity.failure ? (unavailable ? message('当前无法查看这笔流水。')
              : message('流水读取失败。', () => this.loadActivity(activity, null, true))) : null,
          ]);
        }
        const currencies = this.balances.currencies;
        const changeCurrency = event => {
          const currency = event.target.value;
          if (currency === activity.currencyId) return;
          this.changingCurrency = currency;
          m.route.set(walletUrl(this.user, currency, null, activity.filters));
        };
        const { choices } = window.extOperations;
        const draft = this.draft;
        const applied = Object.keys(activity.filters).length;
        const dirty = Object.keys(draft).some(key => (draft[key] || '') !== (activity.filters[key] || ''));
        const label = applied ? '筛选 · ' + applied : '筛选';
        const apply = selected => {
          this.draft = { ...selected };
          this.expanded = this.dateError = false;
          this.filterToggle.focus({ preventScroll: true });
          if (Object.keys(selected).length !== applied || Object.keys(selected).some(key => selected[key] !== activity.filters[key])) {
            m.route.set(walletUrl(this.user, activity.currencyId, null, selected));
          }
        };
        const submit = e => {
          e.preventDefault();
          if (draft.from && draft.until && draft.from > draft.until) {
            this.dateError = true;
            e.currentTarget.elements.namedItem('until').focus();
            return;
          }
          apply(Object.fromEntries(Object.entries(draft).filter(([, value]) => value)));
        };
        const dates = (key, text) => m('label.ExtOps-date', [
          text, m('input.FormControl[type=date]', {
            name: key, value: draft[key] || '', 'aria-label': key === 'until' ? '结束日期' : '开始日期',
            oninput: e => { draft[key] = e.target.value; this.dateError = false; },
            'aria-invalid': key === 'until' && this.dateError ? 'true' : undefined,
            'aria-describedby': key === 'until' && this.dateError ? 'ext-wallet-date-error' : undefined,
          }),
        ]);
        return m('section.ExtWallet-section', { 'aria-labelledby': 'ext-wallet-transactions' }, [
          m('.ExtWallet-sectionHead', [
            m('h3#ext-wallet-transactions', '收支明细'),
            m('label.ExtWallet-filter', { title: '筛选币种' }, [
              '币种',
              m('select.FormControl', { value: activity.currencyId, onchange: changeCurrency }, [
                m('option', { value: '' }, '全部币种'),
                activity.currencyId && !currencies.has(activity.currencyId)
                  ? m('option', { value: activity.currencyId }, '所选币种') : null,
                [...currencies.values()].map(currency => m('option', {
                  value: currency.id,
                }, currency.name + (currency.enabled ? '' : '（已停用）'))),
              ]),
            ]),
            m('button.Button.ExtWallet-more[type=button]', {
              oncreate: ({ dom }) => { this.filterToggle = dom; },
              'aria-label': dirty && !this.expanded ? label + '，尚未应用' : undefined,
              'aria-expanded': String(!!this.expanded), 'aria-controls': 'ext-wallet-filters',
              onclick: () => { this.expanded = !this.expanded; },
            }, [label, dirty && !this.expanded ? m('span.ExtWallet-dot[aria-hidden=true]') : null]),
          ]),
          m('form.ExtWallet-filters#ext-wallet-filters', { hidden: !this.expanded, onsubmit: submit }, [
            choices('来源', draft.sourceKind || '', { '': '全部来源', ...sourceOptions }, v => { draft.sourceKind = v; }),
            choices('收支', draft.direction || '', { '': '全部收支', ...directions }, v => { draft.direction = v; }),
            dates('from', '从'), dates('until', '至'),
            m('div.ExtWallet-filterActions', [m('button.Button.Button--primary[type=submit]', '应用'),
              button('清除', () => apply({}))]),
            this.dateError ? m('small.ExtWallet-filterError#ext-wallet-date-error[role=alert]', '结束日期不能早于开始日期。')
              : dirty ? m('small.ExtWallet-pending', '尚未应用') : null,
          ]),
          activity.items?.length ? m('ul.ExtWallet-entries', activity.items.map(row => this.transactionView(row, activity))) : null,
          !activity.busy && !activity.failure && activity.items?.length === 0 ? message('暂无收支记录。') : null,
          activity.busy ? message('正在读取明细…') : null,
          activity.failure ? message('明细读取失败。', () => this.loadActivity(activity, null, true)) : null,
          activity.nextCursor && !activity.busy && !activity.failure
            ? button('加载更多', () => this.loadActivity(activity, activity.nextCursor)) : null,
        ]);
      }

      content() {
        let body;
        if (this.actor) body = this.activity.transactionId ? this.activityView() : [this.balancesView(), this.activityView()];
        else if (member()) body = message('钱包仅本人可见。');
        else body = signIn();
        return m('section.ExtWallet', { 'aria-labelledby': 'ext-wallet-title' }, [
          m('h2.ExtWallet-title#ext-wallet-title', '钱包'), body,
        ]);
      }
    }

    class WalletResolver extends DefaultResolver {
      makeKey() { return `${this.routeName}:${m.route.param('username')}`; }
    }

    class WalletEntryPage extends Page {
      oninit(vnode) {
        super.oninit(vnode);
        const user = app.session.user;
        if (user) m.route.set(walletUrl(user, routeId('currencyId'), routeId('transactionId'), routeFilters()), undefined, { replace: true });
        else app.setTitle('我的钱包');
      }

      view() {
        return app.session.user ? null : m('.ExtCommunity.ExtPage.ExtWallet.container', [
          m('header.ExtPage-heading', m('h1.ExtWallet-title', '我的钱包')), signIn(),
        ]);
      }
    }

    app.routes['ext.wallet'] = { path: '/wallet', component: WalletEntryPage };
    app.routes['ext.wallet.profile'] = { ...app.routes.user, path: '/u/:username/wallet', component: WalletPage, resolverClass: WalletResolver };
    extend(UserPage.prototype, 'navItems', function (items) {
      const user = this.user;
      if (user && user.id() === member()) {
        items.add('ext-wallet', m(LinkButton, { icon: 'fas fa-wallet', href: walletUrl(user) }, '钱包'), 81);
      }
    });
  });
})();

module.exports = {};
