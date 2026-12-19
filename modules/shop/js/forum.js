(() => {
  'use strict';

  const { api, button, field, select, work, schemaFields, formatAmount, createPagedList } = window.ExtCommunity;
  const reg = flarum.reg;
  const core = name => reg.get('core', name);
  const quiet = { showError: () => false };
  const invitationStates = { available: '可使用', redeemed: '已使用', expired: '已过期', revoked: '已撤销' };
  const rewardStates = { waiting: '等待受邀人确认邮箱', pending: '发奖处理中', paid: '已到账', blocked: '等待后台处理', skipped: '已取消' };
  const quoteChanges = new Set(['quote_expired', 'product_changed', 'policy_changed', 'entitlement_changed']);
  const bundleChanges = new Set(['product_changed', 'entitlement_changed', 'bundle_unavailable', 'bundle_owned', 'product_not_found']);
  const errors = {
    quote_expired: '报价已过期，请重新确认。', product_changed: '商品已有变更，请确认新报价。',
    policy_changed: '购买条件已有变更，请确认新报价。', entitlement_changed: '商品交付内容已有变更，请确认新报价。',
    sold_out: '该商品已售罄。', purchase_limit: '已达到该商品的购买上限。', insufficient_funds: '余额不足。',
    product_not_found: '该商品已下架。', permission_denied: '当前账号无权购买此商品。', authentication_required: '请登录后购买。',
    currency_unavailable: '该支付币种不可用。', invalid_settlement: '该商品暂时无法结算。', invalid_buyer: '无法购买自己的商品。',
    purchase_not_allowed: '当前账号暂不符合购买条件。', delivery_unavailable: '该商品暂时无法交付。',
    invitation_code_unavailable: '暂时无法读取邀请码，请稍后重试。', provider_unavailable: '该商品暂不可购买。',
    style_owned: '已拥有此版本', style_unavailable: '款式暂不可用。', entitlement_owned: '已拥有永久使用权',
    bundle_owned: '已拥有包内全部永久权益。', bundle_unavailable: '包内有商品暂不可用。',
  };

  const errorCode = error => error?.response?.errors?.[0]?.code;
  const productIcons = { 'invitation.code': 'fa-ticket-alt', 'style.access': 'fa-palette', 'style.post-theme': 'fa-paint-brush',
    'entitlement.access': 'fa-key', 'shop.bundle': 'fa-cubes' };
  const isStyle = type => type === 'style.access' || type === 'style.post-theme';
  const isBundle = item => item.typeKey === 'shop.bundle';
  const productType = item => item.typeLabel || (isBundle(item) ? '组合包' : '商品');
  const isInvitation = item => item.typeKey === 'invitation.code' && item.typeVersion === 1;
  const autoQuote = item => item.maxQuantity === 1 && (isInvitation(item) || !Object.keys(item.inputSchema?.properties ?? {}).length);
  const selectedCurrency = (item, preferred) => item.prices.some(price => price.currencyId === preferred)
    ? preferred : item.prices.length > 1 ? '' : item.prices[0]?.currencyId ?? null;
  const optionsKey = checkout => JSON.stringify({ currencyId: checkout.currencyId, quantity: checkout.quantity, input: checkout.input });
  const bundleItemsKey = items => JSON.stringify(items?.map(item =>
    [item.itemNo, item.productId, item.productRevision, item.state, item.styleVersionId, !!item.upgradeToPermanent]));
  const dateFormat = new Intl.DateTimeFormat('zh-CN', { dateStyle: 'medium', timeStyle: 'short' });
  const time = value => {
    const timestamp = Date.parse(value);
    return Number.isFinite(timestamp) ? m('time', { datetime: value }, dateFormat.format(timestamp)) : null;
  };
  const present = params => Object.fromEntries(Object.entries(params).filter(([, value]) => value));
  const shopUrl = (filters = {}) => app.route('ext.shop', present(filters));
  const productUrl = (id, filters) => app.route('ext.shop.product', { id, ...present(filters) });
  const ordersUrl = status => app.route('ext.shop.orders', status ? { status } : undefined);
  const orderUrl = (id, status) => app.route('ext.shop.order', { id, ...present({ status }) });
  const backpackUrl = (user, order, theme, item) => app.route('ext.shop.backpack', { username: user.slug(), ...present({ order, theme, item }) });
  const walletUrl = currencyId => app.route('ext.wallet', { currencyId });
  const editShowcases = (primary = false, close) => app.session.user ? link('前往主页编辑',
    app.route('ext.profile.edit', { username: app.session.user.slug() }),
    { className: primary ? 'Button Button--primary' : 'Button', onclick: close }) : null;
  const link = (label, href, attrs = {}) => m(core('common/components/LinkButton'), { href, ...attrs }, label);
  const login = () => app.modal.show(() => reg.asyncModuleImport('flarum/forum/components/LogInModal'));
  const viewer = () => app.session.user?.id() ?? '';
  const idParam = key => /^[1-9][0-9]{0,18}$/.test(m.route.param(key) ?? '') ? m.route.param(key) : '';
  const keyParam = key => /^[a-z][a-z0-9._-]{0,99}$/.test(m.route.param(key) ?? '') ? m.route.param(key) : '';
  const orderStatus = () => ['completed', 'pending', 'refunded'].includes(m.route.param('status')) ? m.route.param('status') : '';
  const query = (path, params) => {
    const search = new URLSearchParams(present(params));
    return search.size ? `${path}?${search}` : path;
  };
  let CheckoutModal;
  let lastCatalog;
  let catalogFacets;
  const attempts = new Map();

  function pendingEntries(actor) {
    let stored = [];
    try { stored = JSON.parse(sessionStorage.getItem(`ext.shop.pending:${actor}`) ?? '[]'); }
    catch { /* Session storage may be disabled. */ }
    const saved = new Map(Array.isArray(stored) ? stored.filter(entry => /^[1-9][0-9]{0,18}$/.test(entry?.productId)
      && /^[0-9a-f-]{36}$/i.test(entry?.requestId) && typeof entry?.quote?.quoteToken === 'string'
      && Number.isFinite(Date.parse(entry.quote.expiresAt))).map(entry => [entry.productId, entry]) : []);
    for (const entry of attempts.values()) if (entry.actor === actor) saved.set(entry.productId, entry);
    return [...saved.values()];
  }

  function savePending(actor, entries) {
    try {
      // Retain the original signed intent for idempotent retries, never the wallet balance or delivery details.
      const key = `ext.shop.pending:${actor}`;
      if (!entries.length) return sessionStorage.removeItem(key);
      sessionStorage.setItem(key, JSON.stringify(entries.map(({ productId, requestId, quote }) => {
        const { quoteToken, currencyId, totalAmount, quantity, expiresAt } = quote;
        return { productId, requestId, quote: { quoteToken, currencyId, totalAmount, quantity, expiresAt } };
      })));
    } catch { /* The active order can still be recovered in memory. */ }
  }

  function forgetPending(actor, attempt) {
    const remaining = pendingEntries(actor).filter(entry => entry.requestId !== attempt.requestId);
    attempts.delete(attempt.requestId);
    savePending(actor, remaining);
  }

  function clearRecordedOrders(actor, orders) {
    const known = new Set(orders.map(order => order.requestId));
    const pending = pendingEntries(actor);
    const remaining = pending.filter(entry => !known.has(entry.requestId));
    if (remaining.length === pending.length) return;
    for (const id of known) attempts.delete(id);
    savePending(actor, remaining);
  }

  function useCurrencies(state, meta) {
    if (meta?.currencies) Object.assign(state.currencies, meta.currencies);
  }

  function showAmount(state, amount, id) {
    if (id === null) return '免费';
    const currency = state.currencies[id];
    return currency ? `${formatAmount(amount, currency.scale)} ${currency.name}` : '币种不可用';
  }

  function clearAlert(state) {
    if (!state.errorAlert) return;
    app.alerts.dismiss(state.errorAlert);
    state.errorAlert = null;
  }

  function alertError(state, message) {
    if (state.closed) return;
    clearAlert(state);
    state.errorAlert = app.alerts.show({ type: 'error' }, message);
  }

  function checkoutError(checkout, message) {
    if (checkout.closed || checkout.actor !== viewer()) return;
    alertError(checkout, message);
  }

  function listState(state) {
    state.currencies = {};
    state.actor = viewer();
    return state;
  }

  function bindList(state, path) {
    state.path = path;
    state.list = createPagedList(cursor => {
      const suffix = cursor === null ? '' : `${path.includes('?') ? '&' : '?'}cursor=${encodeURIComponent(cursor)}`;
      return api(path + suffix, 'GET', undefined, quiet);
    }, () => state.actor === viewer() && !state.removed);
  }

  async function loadPage(state, cursor = null, retry = false) {
    const list = state.list;
    const response = await (retry ? list.retry() : list.load(cursor));
    if (state.actor !== viewer() || state.removed || state.list !== list) return;
    if (response) {
      const { data, meta } = response;
      useCurrencies(state, meta);
      if (meta?.facets) {
        state.facets = meta.facets;
        catalogFacets = { value: state.facets, actor: state.actor, until: Date.now() + 60_000 };
      }
      state.canBuy = meta?.canBuy ?? state.canBuy;
      if (state.path.startsWith('/shop/orders')) clearRecordedOrders(state.actor, data);
    }
    m.redraw();
    return response;
  }

  function listControls(state, load, emptyText) {
    const list = state.list;
    const busy = list.busy || state.busy;
    return [
      list.busy ? m('p.ExtShop-muted[role=status]', '正在加载…') : null,
      !busy && !list.failure && list.items?.length === 0 ? m('p.ExtShop-empty', emptyText) : null,
      list.failure ? m('.ExtShop-actions', [m('p[role=alert]', '加载失败，请重试。'), button('重试', () => load(null, true), busy)]) : null,
      list.nextCursor && !list.failure ? button('加载更多', () => load(list.nextCursor), busy) : null,
    ];
  }

  function startCheckout(state, item, inline = false) {
    if (state.removed || state.checkout) return;
    const attempt = pendingEntries(state.actor).find(entry => entry.productId === item.id);
    const checkout = { item, currencyId: selectedCurrency(item, attempt?.quote.currencyId ?? idParam('currencyId')),
      quantity: attempt?.quote.quantity ?? 1, input: {}, quoteVersion: 0, inline,
      actor: state.actor, attempt, quote: attempt?.quote };
    state.checkout = checkout;
    if (!inline) app.modal.show(CheckoutModal, { shop: state, checkout });
    if (attempt) findPurchase(state, checkout);
    else if (autoQuote(item) && checkout.currencyId !== '') requestQuote(state, checkout);
  }

  function closeCheckout(state, checkout) {
    checkout.closed = true;
    clearAlert(checkout);
    if (state.checkout === checkout) state.checkout = null;
  }

  async function updateCheckoutProduct(state, checkout, isCurrent = () => true) {
    const { data, meta } = await api('/shop/products/' + checkout.item.id, 'GET', undefined, quiet);
    if (!isCurrent() || checkout.closed || checkout.actor !== viewer()) return false;
    useCurrencies(state, meta);
    if (data.typeKey !== checkout.item.typeKey || data.typeVersion !== checkout.item.typeVersion) checkout.input = {};
    checkout.item = data;
    checkout.quantity = Math.min(checkout.quantity, data.maxQuantity);
    if (!data.prices.some(price => price.currencyId === checkout.currencyId)) checkout.currencyId = selectedCurrency(data);
    if (state.record?.id === data.id && !state.removed) {
      state.record = data;
      state.canBuy = meta?.canBuy;
      loadThemeChoice(state, data);
    }
    return true;
  }

  async function requestQuote(state, checkout, notice = '') {
    const version = ++checkout.quoteVersion;
    const selected = optionsKey(checkout);
    const bundle = isBundle(checkout.item);
    const current = () => !checkout.closed && checkout.actor === viewer() && checkout.quoteVersion === version;
    clearAlert(checkout);
    checkout.balanceCurrency = null;
    checkout.quote = null;
    checkout.quotePending = true;
    checkout.notice = '';
    try {
      const { data, meta } = await api('/shop/quotes', 'POST', { productId: checkout.item.id, ...JSON.parse(selected) }, quiet);
      if (current() && selected === optionsKey(checkout)) {
        const bundleChanged = () => data.productRevision !== checkout.item.revision
          || !data.fulfillment?.items?.length
          || bundleItemsKey(data.fulfillment.items) !== bundleItemsKey(checkout.item.preview?.items);
        if ((checkout.inline && data.productRevision !== checkout.item.revision) || (bundle && bundleChanged())) {
          if (!await updateCheckoutProduct(state, checkout, current) || !current()) return;
          notice = errors.product_changed;
        }
        if (bundle && (bundleChanged() || selected !== optionsKey(checkout))) {
          checkout.notice = '组合包已有变更，请核对当前商品和支付选项后重新报价。';
          return;
        }
        if (checkout.inline && (data.productRevision !== checkout.item.revision
            || data.fulfillment?.styleVersionId !== checkout.item.offer.summary?.styleVersionId
            || selected !== optionsKey(checkout))) {
          checkout.notice = '商品已有变更，请核对当前款式和支付选项后重新报价。';
          return;
        }
        useCurrencies(state, meta);
        checkout.quote = data;
        checkout.quotedOptions = selected;
        checkout.notice = notice;
      }
    } catch (error) {
      if (current() && selected === optionsKey(checkout)) {
        const code = errorCode(error);
        if (bundle && bundleChanges.has(code)) {
          try {
            await updateCheckoutProduct(state, checkout, current);
          } catch {
            // The quote response is authoritative even if the detail cannot be refreshed.
          }
        }
        if (current()) checkoutError(checkout, errors[code] ?? (error.status === 422 ? '请检查购买选项。' : '无法获取报价，请重试。'));
      }
    } finally {
      if (current()) checkout.quotePending = false;
      m.redraw();
    }
  }

  function completePurchase(state, checkout, order) {
    forgetPending(checkout.actor, checkout.attempt);
    checkout.attempt = null;
    checkout.receipt = order;
    if (lastCatalog?.actor === state.actor && (isBundle(checkout.item) || checkout.item.typeKey === 'entitlement.access')) {
      lastCatalog = null;
    }
    if (state.removed) return;
    const id = checkout.item.id;
    const version = order.status === 'completed' && order.delivery?.styleVersionId;
    if (checkout.inline && version && state.record?.offer.summary?.styleVersionId === version) {
      const owned = product => product.id === id && product.offer.summary?.styleVersionId === version ? {
        ...product, offer: { available: false, reasonCode: 'style_owned', summary: { ...product.offer.summary, owned: true } },
      } : product;
      state.record = owned(state.record);
      if (lastCatalog?.actor === state.actor) lastCatalog.data.items = lastCatalog.data.items?.map(owned);
    } else {
      refreshPurchasedProduct(state, id);
    }
  }

  async function refreshPurchasedProduct(state, id) {
    try {
      const { data, meta } = await api('/shop/products/' + id, 'GET', undefined, quiet);
      if (state.actor !== viewer() || state.removed) return;
      useCurrencies(state, meta);
      if (state.record?.id === id) {
        state.record = data;
        state.canBuy = meta?.canBuy;
      }
      if (state.list?.find(id)) state.list.replace(state.list.items.map(item => item.id === id ? data : item));
      if (lastCatalog?.actor === state.actor) {
        const cached = lastCatalog.data;
        cached.items = cached.items?.map(item => item.id === id ? data : item);
        useCurrencies(cached, meta);
      }
    } catch {
      // The completed order remains usable if the catalogue changes or cannot be refreshed.
    } finally {
      m.redraw();
    }
  }

  async function recoverPurchase(state, checkout) {
    const { data, meta } = await api(`/shop/orders?requestId=${encodeURIComponent(checkout.attempt.requestId)}`, 'GET', undefined, quiet);
    if (checkout.actor !== viewer()) return false;
    useCurrencies(state, meta);
    if (!data.length) {
      // An empty lookup before expiry can still race a delayed submit. Reuse the intent until the server confirms expiry.
      if (!expiredUnfilled(meta, checkout.attempt)) return false;
      await refreshQuote(state, checkout, 'quote_expired');
      return true;
    }
    completePurchase(state, checkout, data[0]);
    return true;
  }

  async function findPurchase(state, checkout) {
    if (checkout.busy) return;
    checkout.busy = true;
    clearAlert(checkout);
    checkout.notice = '';
    try {
      if (!await recoverPurchase(state, checkout)) checkout.notice = '尚未查到成交记录，可重试原订单。';
    } catch {
      checkoutError(checkout, '暂时无法查询，请稍后重试。');
    } finally {
      checkout.busy = false;
      m.redraw();
    }
  }

  async function refreshQuote(state, checkout, code) {
    forgetPending(checkout.actor, checkout.attempt);
    checkout.attempt = null;
    checkout.quote = null;
    if (checkout.closed || state.removed) return;
    if (code === 'product_changed' || (isBundle(checkout.item) && bundleChanges.has(code))) {
      try {
        if (!await updateCheckoutProduct(state, checkout)) return;
      } catch (error) {
        checkoutError(checkout, errors[errorCode(error)] ?? '无法更新商品，请重试。');
        return;
      }
      if (isBundle(checkout.item) && !checkout.item.offer.available) {
        checkoutError(checkout, errors[checkout.item.offer.reasonCode] ?? '暂不可购买。');
        return;
      }
    }
    if (checkout.currencyId === '') {
      checkout.notice = '支付选项有变更，请重新选择币种。';
      return;
    }
    await requestQuote(state, checkout, errors[code]);
  }

  async function confirmPurchase(state, checkout, quote) {
    if (checkout.busy || checkout.receipt || checkout.actor !== viewer()) return;
    if (!checkout.attempt && Date.parse(quote.expiresAt) <= Date.now()) {
      await requestQuote(state, checkout, errors.quote_expired);
      return;
    }
    checkout.busy = true;
    clearAlert(checkout);
    checkout.notice = '';
    try {
      if (!checkout.attempt) {
        const requestId = crypto.randomUUID();
        checkout.attempt = { requestId, quote, actor: checkout.actor, productId: checkout.item.id };
        attempts.set(requestId, checkout.attempt);
        savePending(checkout.actor, pendingEntries(checkout.actor));
      }
      const { requestId, quote: { quoteToken } } = checkout.attempt;
      const { data, meta } = await api('/shop/orders', 'POST', { requestId, quoteToken }, quiet);
      if (checkout.actor !== viewer()) return;
      useCurrencies(state, meta);
      completePurchase(state, checkout, data);
    } catch (error) {
      const code = errorCode(error);
      if (checkout.actor !== viewer()) return;
      if (checkout.attempt && (quoteChanges.has(code) || (isBundle(checkout.item) && bundleChanges.has(code)))) {
        await refreshQuote(state, checkout, code);
      } else if (checkout.attempt && (Object.hasOwn(errors, code) || code === 'invalid_quote' || code === 'quote_not_found')) {
        forgetPending(checkout.actor, checkout.attempt);
        checkout.attempt = null;
        checkout.balanceCurrency = code === 'insufficient_funds' ? quote.currencyId : null;
        checkout.quote = null;
        checkoutError(checkout, errors[code] ?? '报价已失效，请重新报价。');
      } else {
        try {
          if (checkout.attempt && await recoverPurchase(state, checkout)) return;
        } catch {
          // Retain the original attempt so a retry uses the same request ID.
        }
        checkoutError(checkout, checkout.attempt ? '暂未确认订单结果，请查询或重试原订单。' : '暂时无法下单，请重试。');
      }
    } finally {
      checkout.busy = false;
      m.redraw();
    }
  }

  function bundleItemStatus(item, context, refunded) {
    if (item.state === 'unavailable') return '暂不可用';
    if (item.state === 'already_owned') return context === 'receipt' ? '购买时已拥有' : '已拥有';
    if (item.state === 'granted') {
      if (refunded) return '已撤销';
      if (item.styleAvailability === 'template_unavailable') return '模板暂不可用';
      return item.styleAvailability && item.styleAvailability !== 'available'
        ? themeAvailability[item.styleAvailability] ?? '款式暂不可用'
        : '已解锁';
    }
    return item.upgradeToPermanent ? '将升级为永久' : context === 'quote' ? '本次永久解锁' : '永久使用';
  }

  function bundleItems(items, context, { filters = {}, refunded = false, close } = {}) {
    const scroll = items.length > 4 && (context === 'quote' || context === 'checkout');
    return m('ol.ExtShop-bundleItems', {
      'aria-label': '包内商品', className: scroll ? 'ExtShop-bundleItems--scroll' : undefined,
      tabindex: scroll ? 0 : undefined,
    }, items.map(item => {
      const name = item.name ?? `商品 ${item.itemNo}`;
      const preview = context === 'product' && isStyle(item.typeKey) && item.productId && item.state !== 'unavailable';
      return m('li', { key: item.itemNo }, [
        m('.ExtShop-bundleItemInfo', [
          m('strong', name),
          m('span.ExtShop-status', bundleItemStatus(item, context, refunded)),
        ]),
        context === 'receipt' && !refunded && item.state === 'granted'
          ? productActions(item.typeKey, item, { close, label: name }) : null,
        preview ? link('试穿', productUrl(item.productId, filters), {
          className: 'Button', 'aria-label': '试穿 ' + name,
        }) : null,
      ]);
    }));
  }

  function checkoutFields(state, checkout, close) {
    const { item, attempt, currencyId, busy, quotePending } = checkout;
    const quote = (attempt || checkout.quotedOptions === optionsKey(checkout)) ? checkout.quote : null;
    const delivery = quote?.fulfillment;
    const short = !attempt && quote?.shortfall && quote.shortfall !== '0';
    const wallet = short ? quote.currencyId : checkout.balanceCurrency;
    return [
      m('fieldset.ExtShop-options', { disabled: busy }, [
        item.prices.length > 1 && !attempt ? select('支付币种', currencyId ?? '', [
          ['', '请选择币种'], ...item.prices.map(price => [price.currencyId, showAmount(state, price.unitAmount, price.currencyId)]),
        ], value => {
          clearAlert(checkout);
          checkout.currencyId = value;
          checkout.quote = null;
          checkout.quotePending = false;
          checkout.quoteVersion++;
          checkout.notice = '';
          checkout.balanceCurrency = null;
          if (autoQuote(item) && value !== '') requestQuote(state, checkout);
        }) : null,
        item.maxQuantity > 1 && !attempt ? field('数量', checkout.quantity, value => { checkout.quantity = Number(value); }, {
          type: 'number', min: 1, max: item.maxQuantity,
        }) : null,
        !attempt && !isInvitation(item) ? schemaFields(item.inputSchema, checkout.input) : null,
      ]),
      delivery ? m('.ExtShop-payment', [
        delivery?.items?.length ? bundleItems(delivery.items, 'quote') : delivery?.label ? m('p.ExtShop-muted', delivery.label) : null,
        Number.isInteger(delivery?.days) ? m('p.ExtShop-muted', delivery.days ? `有效期 ${delivery.days} 天` : '永久使用') : null,
        delivery.startsAt ? m('p.ExtShop-muted', ['续期自 ', time(delivery.startsAt)]) : null,
        delivery.expiresAt ? m('p.ExtShop-muted', ['有效期至 ', time(delivery.expiresAt)]) : null,
        delivery?.inviterAmount && delivery.inviterAmount !== '0' ? m('p.ExtShop-muted',
          `邀请人奖励 ${showAmount(state, delivery.inviterAmount, delivery.currencyId)}`) : null,
        delivery?.inviteeAmount && delivery.inviteeAmount !== '0' ? m('p.ExtShop-muted',
          `受邀人奖励 ${showAmount(state, delivery.inviteeAmount, delivery.currencyId)}`) : null,
        [delivery?.inviterAmount, delivery?.inviteeAmount].some(amount => amount && amount !== '0')
          ? m('p.ExtShop-muted', '受邀人确认邮箱后发放') : null,
      ]) : null,
      !quote && !attempt && isBundle(item) && item.preview?.items?.length ? bundleItems(item.preview.items, 'checkout') : null,
      quotePending || busy ? m('p.ExtShop-muted[role=status]', busy ? '正在确认订单…' : '正在获取报价…') : null,
      checkout.notice ? m('p[role=status]', checkout.notice) : null,
      m('.ExtShop-confirm', [
        quote?.balance != null && !attempt ? m('.ExtShop-funds', [
          m('span', '可用余额 ' + showAmount(state, quote.balance, quote.currencyId)),
          short ? m('strong[role=status]', '还差 ' + showAmount(state, quote.shortfall, quote.currencyId)) : null,
        ]) : null,
        quote ? m('.ExtShop-total', ['应付', m('strong.ExtShop-price', showAmount(state, quote.totalAmount, quote.currencyId))]) : null,
        m('.ExtShop-actions', [
          button(attempt ? '关闭' : checkout.inline ? '返回试穿' : '取消', close, busy && !attempt),
          wallet ? link('查看钱包', walletUrl(wallet), { onclick: close }) : null,
          attempt ? button('查询原订单', () => findPurchase(state, checkout), busy) : null,
          short ? button('刷新余额', () => requestQuote(state, checkout), busy || quotePending, true) : null,
          !attempt && !quote && !quotePending && currencyId !== '' && (!isBundle(item) || item.offer.available)
            ? button(autoQuote(item) ? '重新报价' : '获取报价', () => requestQuote(state, checkout), busy, true) : null,
          quote && !short ? button(attempt ? '重试原订单'
            : checkout.inline ? (quote.currencyId === null ? '确认领取' : '确认支付') : '确认下单',
            () => confirmPurchase(state, checkout, quote), busy || quotePending, true) : null,
        ]),
      ]),
    ];
  }

  const catalogFilters = () => {
    const q = m.route.param('q');
    const template = keyParam('template');
    return { typeKey: keyParam('typeKey'), currencyId: idParam('currencyId'), template,
      templateVersion: template ? idParam('templateVersion') : '', frame: template && m.route.param('frame') === '1' ? '1' : '',
      q: typeof q === 'string' ? q.trim().slice(0, 100) : '' };
  };
  const catalogKey = (actor, filters) => JSON.stringify([actor, filters]);
  const shownType = filters => filters.template ? 'style.access' : filters.typeKey;
  const productTypeTag = product => m('p.ExtShop-type', [
    m('i.fas', { className: productIcons[product.typeKey] ?? 'fa-box', 'aria-hidden': 'true' }), ' ', productType(product),
  ]);

  function themeThumbnail(thumbnail) {
    if (!thumbnail) return null;
    const style = {};
    for (const mode of ['light', 'dark']) {
      for (const key of ['frame', 'surface', 'border', 'text', 'gradient']) {
        const value = thumbnail[mode]?.[key];
        if (value) style['--ext-shop-thumb-' + mode + '-' + key] = value;
      }
    }
    return m('.ExtShop-themeThumb[aria-hidden=true]', { style }, m('.ExtShop-themeThumbSurface', m('span')));
  }

  function rememberCatalog(state, filters) {
    const { items, nextCursor } = state.list;
    const { currencies, facets, canBuy } = state;
    lastCatalog = { key: catalogKey(state.actor, filters), actor: state.actor, data: { items, nextCursor, currencies, facets, canBuy }, scroll: window.scrollY };
  }

  function prices(state, product, limit = 16) {
    if (product.prices.length === 0) return m('strong.ExtShop-price', '免费');
    const preferred = product.prices.find(price => price.currencyId === state.currencyId);
    const visible = preferred ? [preferred] : product.prices.slice(0, limit);
    return m('ul.ExtShop-prices', [
      ...visible.map(price => m('li.ExtShop-price', showAmount(state, price.unitAmount, price.currencyId))),
      product.prices.length > visible.length ? m('li.ExtShop-muted', '另有 ' + (product.prices.length - visible.length) + ' 种支付币种') : null,
    ]);
  }

  function productAction(state, product, detail, filters, pending) {
    const user = app.session.user;
    if (!pending && !product.offer.available) {
      if (user && product.offer.summary?.owned) {
        if (isBundle(product)) return m('strong.ExtShop-owned', '已拥有');
        const id = product.offer.summary.styleVersionId;
        return product.typeKey === 'style.post-theme' ? equipThemeButton(state.theme, id) : editShowcases();
      }
      return m('span.ExtShop-muted', errors[product.offer.reasonCode] ?? '暂不可购买');
    }
    if (isBundle(product) && !detail && !pending) {
      return link('查看组合包', productUrl(product.id, filters), { className: 'Button', onclick: () => rememberCatalog(state, filters) });
    }
    if (!user) {
      if (detail) return button('登录后购买', login, false, true);
      return isInvitation(product) ? null
        : link('查看商品', productUrl(product.id, filters), { className: 'Button', onclick: () => rememberCatalog(state, filters) });
    }
    if (!pending && state.canBuy === false) return m('span.ExtShop-muted', '当前账号无权购买。');
    const buy = () => {
      if (detail && isStyle(product.typeKey)) return startCheckout(state, product, true);
      if (detail || isInvitation(product) || pending) return startCheckout(state, product);
      return work(state, async () => {
        const { data, meta } = await api('/shop/products/' + product.id, 'GET', undefined, quiet);
        if (state.actor !== viewer() || state.removed) return;
        useCurrencies(state, meta);
        startCheckout(state, data);
      });
    };
    return button(pending ? '核对订单' : product.prices.length ? '购买' : '免费领取', buy, state.busy || state.list?.busy || !!state.checkout, true);
  }

  function productGrid(state, items, filters, pending, grouped = false) {
    return m('ul.ExtShop-grid', items.map(product => {
      const styled = isStyle(product.typeKey);
      const path = productUrl(product.id, filters);
      const show = () => rememberCatalog(state, filters);
      const summary = product.offer.summary;
      const owned = styled && summary?.owned;
      const pendingOrder = pending.has(product.id);
      const name = grouped ? 'h3.ExtShop-productName' : 'h2.ExtShop-productName';
      const term = summary ? (summary.days ? summary.days + ' 天' : '永久使用') : null;
      const styleStatus = !pendingOrder && !owned && !product.offer.available
        ? errors[product.offer.reasonCode] ?? '暂不可购买' : term;
      return m('li.ExtShop-product', { key: product.id }, [
        m('.ExtShop-productInfo', [
          grouped ? null : productTypeTag(product),
          styled ? link([themeThumbnail(summary?.thumbnail), m('.ExtShop-styleCardHeading', [
            m(name, product.name), m('span.ExtShop-previewAction', pendingOrder ? '核对订单' : '试穿'),
          ])], path, { className: 'ExtShop-name ExtShop-previewLink', onclick: show })
            : m(name, link(product.name, path, { className: 'ExtShop-name', onclick: show })),
          product.description ? m('p.ExtShop-description', product.description) : null,
          isBundle(product) && Number.isInteger(summary?.itemCount) ? m('p.ExtShop-muted', `${summary.itemCount} 件商品`) : null,
          summary && summary.targetLabel && summary.targetLabel !== productType(product)
            ? m('p.ExtShop-muted', summary.targetLabel) : null,
        ]),
        m('.ExtShop-productFooter', [
          owned ? m('strong.ExtShop-owned', '已拥有') : prices(state, product, 2),
          styled ? (styleStatus ? m('span.ExtShop-status', styleStatus) : null) : productAction(state, product, false, filters, pendingOrder),
        ]),
      ]);
    }));
  }

  function openCatalog(filters, previous) {
    const state = listState({ filters, search: filters.q, currencyId: filters.currencyId });
    const cached = catalogFacets?.actor === state.actor && catalogFacets.until > Date.now();
    state.facets = cached ? catalogFacets.value : previous?.facets;
    const typeKey = shownType(filters);
    bindList(state, query('/shop/products', { typeKey, view: typeKey ? '' : 'groups', currencyId: filters.currencyId, q: filters.q,
      facets: cached ? '0' : '', template: filters.template, templateVersion: filters.templateVersion, frame: filters.frame }));
    if (lastCatalog?.data.items && lastCatalog.key === catalogKey(state.actor, filters)) {
      const { items, nextCursor, ...catalog } = lastCatalog.data;
      Object.assign(state, catalog);
      state.list.replace(items, nextCursor);
      state.returnScroll = lastCatalog.scroll;
      lastCatalog = null;
    } else {
      loadPage(state);
    }
    return state;
  }

  // Keep filter controls mounted while a route change replaces only the query results.
  const ShopCatalog = {
    oninit({ state, attrs }) { state.catalog = openCatalog(attrs.filters); },
    onbeforeupdate({ state, attrs }) {
      const previous = state.catalog;
      if (Object.keys(attrs.filters).every(key => previous.filters[key] === attrs.filters[key])) return;
      previous.removed = true;
      state.catalog = openCatalog(attrs.filters, previous);
    },
    oncreate({ state: { catalog } }) {
      if (catalog.returnScroll) requestAnimationFrame(() => { if (!catalog.removed) window.scrollTo(0, catalog.returnScroll); });
    },
    onremove({ state }) { state.catalog.removed = true; },
    view({ state: { catalog: state }, attrs: { filters } }) {
      const items = state.list.items ?? [];
      const typeOptions = (state.facets?.types ?? []).map(({ key, label }) => [key, label]);
      const currencyOptions = (state.facets?.currencies ?? []).map(({ id, name }) => [id, name]);
      const filtered = Object.values(filters).some(Boolean);
      const type = shownType(filters);
      const submit = (patch = {}) => {
        if (state.composing) return;
        const next = { ...filters, ...patch, q: state.search.trim() };
        if (Object.keys(next).some(key => next[key] !== filters[key])) m.route.set(shopUrl(next));
      };
      const pending = new Set(state.actor ? pendingEntries(state.actor).map(entry => entry.productId) : []);
      const groups = new Map();
      if (!type) {
        for (const item of items) {
          if (!groups.has(item.typeKey)) groups.set(item.typeKey, []);
          groups.get(item.typeKey).push(item);
        }
      }
      return m('section.ExtShop-content', [
        state.facets ? m('.ExtShop-filters', [
          typeOptions.length > 1 || type ? select('商品类型', type, [['', '全部类型'], ...typeOptions],
            value => submit({ typeKey: value, template: '', templateVersion: '', frame: '' })) : null,
          currencyOptions.length > 1 || filters.currencyId ? select('支付币种', filters.currencyId, [['', '全部币种'], ...currencyOptions],
            value => submit({ currencyId: value })) : null,
          m('form.ExtShop-search', { onsubmit: event => {
            event.preventDefault();
            submit();
          } }, [
            field('商品名称', state.search, value => { state.search = value; }, {
              type: 'search', maxlength: 100, oncompositionstart: () => { state.composing = true; },
              oncompositionend: e => { state.composing = false; state.search = e.target.value; },
            }),
            m('button.Button.Button--icon[type=submit]', { 'aria-label': '搜索商品', title: '搜索商品' },
              m('i.fas.fa-search', { 'aria-hidden': 'true' })),
          ]),
          filters.template ? link('查看所有展柜款式', shopUrl({ ...filters, typeKey: type, template: '', templateVersion: '', frame: '' })) : null,
        ]) : null,
        type ? productGrid(state, items, filters, pending) : [...groups].map(([key, products]) => {
          const label = typeOptions.find(([id]) => id === key)?.[1] ?? productType(products[0]);
          return m('section.ExtShop-group', { key, 'aria-label': label }, [
            m('header.ExtShop-groupHeading', [
              m('h2', label),
              link('查看全部', shopUrl({ ...filters, typeKey: key }), { 'aria-label': '查看全部' + label }),
            ]),
            productGrid(state, products, filters, pending, true),
          ]);
        }),
        listControls(state, (cursor, retry) => loadPage(state, cursor, retry), filtered
          ? ['没有符合条件的商品。 ', link('清除筛选', shopUrl(), { className: 'ExtShop-name' })] : '暂无在售商品。'),
      ]);
    },
  };

  function loadRecord(state, path) {
    return work(state, async () => {
      try {
        const { data, meta } = await api(path, 'GET', undefined, quiet);
        if (state.actor !== viewer() || state.removed) return;
        useCurrencies(state, meta);
        state.canBuy = meta?.canBuy;
        state.record = data;
        state.missing = false;
        if (state.theme) loadThemeChoice(state, data);
      } catch (error) {
        if (error.status !== 404) throw error;
        if (state.actor !== viewer() || state.removed) return;
        state.missing = true;
        if (!state.checkout?.attempt && !state.checkout?.receipt) {
          state.record = null;
          if (state.checkout?.inline) closeCheckout(state, state.checkout);
        }
      }
    });
  }

  function recordStatus(state, reload, missingText) {
    if (state.busy) return m('p.ExtShop-muted[role=status]', '正在加载…');
    if (state.missing) return m('p.ExtShop-empty', missingText);
    if (state.error) return m('.ExtShop-actions', [m('p[role=alert]', '加载失败，请重试。'), button('重试', reload)]);
    return null;
  }

  const previewVersion = product => product.offer.summary?.styleVersionId;
  const previewKey = product => `${product.revision}:${previewVersion(product) ?? ''}`;
  const previewErrors = { product_changed: '商品已更新，请刷新试穿。', style_unavailable: '这套外观暂不可试穿。' };

  async function loadProductPreview(state, { product, shop }) {
    const version = previewVersion(product);
    const variant = state.variant;
    const cache = state.cache;
    if (!version || cache.has(variant)) return;
    const entry = { loading: true };
    cache.set(variant, entry);
    const current = () => !state.removed && !shop.removed && shop.actor === viewer() && state.cache === cache;
    try {
      const path = query(`/shop/products/${product.id}/preview`, { revision: product.revision, variant });
      const { data } = await api(path, 'GET', undefined, quiet);
      if (!current()) return;
      entry.style = data?.id === version && (data.variant ?? '') === variant ? data : null;
      if (entry.style && state.variant === variant) state.style = entry.style;
      if (!entry.style) entry.error = 'load_failed';
    } catch (error) {
      if (current()) {
        entry.error = errorCode(error) ?? 'load_failed';
        if (!variant && entry.error === 'style_unavailable') state.style = null;
      }
    } finally {
      entry.loading = false;
      if (current() && state.variant === variant) m.redraw();
    }
  }

  const ProductPreview = {
    oninit({ state, attrs }) {
      state.attrs = attrs;
      state.variant = '';
      state.cache = new Map();
    },
    oncreate({ state, dom }) {
      const show = () => {
        state.visible = true;
        loadProductPreview(state, state.attrs);
      };
      if (!window.IntersectionObserver) {
        show();
        return;
      }
      state.observer = new IntersectionObserver(entries => {
        if (state.removed || !entries.some(entry => entry.isIntersecting)) return;
        state.observer.disconnect();
        show();
      });
      state.observer.observe(dom);
    },
    onbeforeupdate({ state, attrs }) {
      const previous = state.attrs.product;
      state.attrs = attrs;
      if (previewKey(previous) === previewKey(attrs.product)) return;
      state.cache = new Map();
      state.variant = '';
      state.style = null;
      if (state.visible) loadProductPreview(state, attrs);
    },
    onremove({ state }) {
      state.removed = true;
      state.observer?.disconnect();
    },
    view({ state, attrs }) {
      const preview = window.ExtStylePreviewContent;
      const showcase = attrs.product.typeKey === 'style.access';
      const entry = state.cache.get(state.variant);
      const error = entry?.error;
      const loading = Boolean(entry?.loading || (previewVersion(attrs.product) && !entry));
      const message = error ? previewErrors[error] ?? (showcase ? '试用加载失败。' : '试穿加载失败。') : '款式当前不可预览。';
      const retry = () => {
        if (error === 'product_changed' || (error === 'style_unavailable' && !state.variant)) {
          return loadRecord(attrs.shop, attrs.shop.path);
        }
        if (error === 'style_unavailable') {
          state.cache = new Map();
          state.variant = '';
        } else {
          state.cache.delete(state.variant);
        }
        loadProductPreview(state, attrs);
      };
      const changeVariant = variant => {
        state.variant = variant;
        const cached = state.cache.get(variant)?.style;
        if (cached) state.style = cached;
        else loadProductPreview(state, attrs);
      };
      const variants = state.style?.variants ?? [];
      return m('section.ExtShop-stylePreview', { 'aria-label': showcase ? '展柜试用' : '试穿' }, [
        showcase ? m('div.ExtShop-showcasePreviewHeading', [m('h3', '展柜试用'),
          state.style ? m('span.ExtShop-muted', state.style.showcaseTemplate?.type === 'custom' ? '公开数据' : '示例内容') : null,
        ]) : null,
        variants.length ? m('.ExtShop-previewVariants', [
          select('试穿外观', state.variant, [['', '通用外观'], ...variants.map(({ typeKey, label }) => [typeKey, `${label}首帖`])], changeVariant),
          loading ? m('small.ExtShop-muted[role=status]', '正在加载外观…') : null,
          error ? m('.ExtShop-previewError', [m('span[role=alert]', `${message} 仍显示上一次试穿。`), button('重新加载', retry)]) : null,
        ]) : null,
        state.style && preview ? m('.ExtShop-previewSample', { 'aria-busy': loading ? 'true' : undefined },
          m(preview, { style: state.style })) : m('.ExtShop-previewPlaceholder', [
            loading ? m('p[role=status]', showcase ? '正在加载试用…' : '正在加载试穿…') : m('p', { role: error ? 'alert' : 'status' }, message),
            error ? button(showcase ? '重新加载试用' : '重新加载试穿', retry) : null,
          ]),
      ]);
    },
  };

  function styleProductDetail(state, product, filters) {
    const checkout = state.checkout;
    const pending = state.actor && pendingEntries(state.actor).some(entry => entry.productId === product.id);
    const summary = product.offer.summary;
    const close = () => {
      closeCheckout(state, checkout);
      if (state.missing) state.record = null;
      state.restoreBuyFocus = true;
    };
    return m('.ExtShop-styleDetail', [
      m('.ExtShop-styleTitle', [productTypeTag(product), m('h2', product.name)]),
      m('.ExtShop-styleSummary', [
        checkout ? m('section.ExtShop-checkout.ExtShop-inlineCheckout[tabindex=-1]', {
          'aria-label': '结算', oncreate: ({ dom }) => dom.focus(),
          onkeydown: event => {
            if (event.key === 'Escape' && !checkout.busy && !state.theme.busy) close();
          },
        }, checkout.receipt ? checkoutReceipt(state, checkout, close, () => m.route.set(shopUrl(filters)), true)
          : checkoutFields(state, checkout, close)) : m('.ExtShop-styleBuy', {
          oncreate: ({ dom }) => {
            if (state.restoreBuyFocus) dom.querySelector('.Button')?.focus();
            state.restoreBuyFocus = false;
          },
        }, [
          m('.ExtShop-styleTerms', [
            summary?.targetLabel ? m('span.ExtShop-muted', summary.targetLabel) : null,
            summary?.owned ? m('strong.ExtShop-owned', '已拥有') : prices(state, product),
            summary ? m('span.ExtShop-muted', summary.days ? `使用期限 · ${summary.days} 天` : '永久使用') : null,
          ]),
          productAction(state, product, true, filters, pending),
        ]),
        product.description ? m('p.ExtShop-detailDescription', product.description) : null,
      ]),
      m(ProductPreview, { product, shop: state }),
    ]);
  }

  const ProductDetail = {
    oninit({ state, attrs: { id, filters } }) {
      listState(state);
      state.currencyId = filters.currencyId;
      state.theme = { actor: state.actor };
      state.path = '/shop/products/' + id;
      if (id) loadRecord(state, state.path);
      else state.missing = true;
    },
    onremove({ state }) {
      state.removed = state.theme.removed = true;
      if (state.checkout?.inline) closeCheckout(state, state.checkout);
    },
    view({ state, attrs: { filters } }) {
      const product = state.record;
      const preview = product?.preview;
      return m('section.ExtShop-content', [
        link('返回在售商品', shopUrl(filters), { className: 'ExtShop-back' }),
        product ? isStyle(product.typeKey) ? styleProductDetail(state, product, filters) : m('.ExtShop-detail', [
          productTypeTag(product),
          m('h2', product.name),
          product.description ? m('p.ExtShop-detailDescription', product.description) : null,
          product.offer.summary && !isBundle(product) ? m('p.ExtShop-muted', [product.offer.summary.targetLabel, ' · ',
            product.offer.summary.days ? product.offer.summary.days + ' 天' : '永久使用']) : null,
          Number.isInteger(preview?.validDays) ? m('p.ExtShop-muted', '有效期 ' + preview.validDays + ' 天') : null,
          product.typeKey === 'entitlement.access' && Number.isInteger(preview?.days)
            ? m('p.ExtShop-muted', preview.days ? '有效期 ' + preview.days + ' 天' : '永久使用') : null,
          prices(state, product),
          m('.ExtShop-actions', productAction(state, product, true, filters, state.actor
            && pendingEntries(state.actor).some(entry => entry.productId === product.id))),
          isBundle(product) && preview?.items?.length ? bundleItems(preview.items, 'product', { filters }) : null,
        ]) : recordStatus(state, () => loadRecord(state, state.path), '该商品已下架或不可访问。'),
      ]);
    },
  };

  function expiredUnfilled(meta, entry) {
    return Date.parse(meta?.checkedAt) >= Date.parse(entry.quote.expiresAt);
  }

  function checkPendingOrder(state, entry) {
    return work(state, async () => {
      state.notice = '';
      const response = await api(query('/shop/orders', { requestId: entry.requestId }), 'GET', undefined, quiet)
        .catch(() => null);
      if (state.actor !== viewer() || state.removed) return;
      if (!response) return window.ExtCommunity.notifyError('暂时无法查询，请稍后重试。');
      const { data, meta } = response;
      if (data.length) {
        forgetPending(state.actor, entry);
        m.route.set(orderUrl(data[0].id, orderStatus()));
      } else if (expiredUnfilled(meta, entry)) {
        forgetPending(state.actor, entry);
        window.ExtCommunity.notifySuccess('原报价已过期，未成交。可重新购买。');
      } else {
        state.notice = '尚未查到成交记录，可打开商品重试原订单。';
      }
    });
  }

  const signedOut = label => m('.ExtShop-empty', [m('p', label), button('登录', login, false, true)]);
  const statusLabel = order => {
    if (order.status === 'refunded') return '已退款';
    const refund = order.refundStatus ?? order.refundRequest?.status;
    return refund === 'pending' ? '退款审核中' : refund === 'rejected' ? '退款已驳回' : '已成交';
  };
  const PurchaseRecords = {
    oninit({ state, attrs: { status } }) {
      listState(state);
      bindList(state, query('/shop/orders', { status }));
      if (state.actor) loadPage(state);
    },
    onremove({ state }) { state.removed = true; },
    view({ state, attrs: { status } }) {
      if (!state.actor || state.actor !== viewer()) return signedOut('登录后查看购买记录。');
      const pending = pendingEntries(state.actor);
      return m('section.ExtShop-content', [
        m('.ExtShop-filters', select('订单状态', status, [['', '全部'], ['completed', '已成交'], ['pending', '退款审核中'], ['refunded', '已退款']],
          value => m.route.set(ordersUrl(value)))),
        pending.length ? m('section.ExtShop-pending', [
          m('h2', '待确认订单'),
          pending.map(entry => m('.ExtShop-pendingEntry', { key: entry.requestId }, [
            link('商品 #' + entry.productId, productUrl(entry.productId, {}), { className: 'ExtShop-name' }),
            button('查询原订单', () => checkPendingOrder(state, entry), state.busy),
          ])),
          state.notice ? m('p[role=status]', state.notice) : null,
        ]) : null,
        m('ul.ExtShop-list', (state.list.items ?? []).map(order => m('li.ExtShop-record', { key: order.id }, [
          m('.ExtShop-itemName', [
            link(order.product.name, orderUrl(order.id, status), { className: 'ExtShop-name', title: `查看订单 #${order.id}` }),
            m('.ExtShop-muted', ['订单 #', order.id, ' · ', time(order.completedAt)]),
          ]),
          m('.ExtShop-recordPayment', [m('strong', showAmount(state, order.totalAmount, order.currencyId)),
            m('span.ExtShop-status', statusLabel(order))]),
        ]))),
        listControls(state, (cursor, retry) => loadPage(state, cursor, retry), status ? '该状态下暂无订单。' : '还没有购买记录。'),
      ]);
    },
  };

  function refundRequest(state, order) {
    const request = order.refundRequest;
    const status = { pending: '等待审核', approved: '已通过', rejected: '已驳回' };
    async function submit(event) {
      event.preventDefault();
      if (state.applying || !state.application?.trim()) return;
      state.applying = true;
      try {
        state.applicationId ??= crypto.randomUUID();
        const { data } = await api('/shop/orders/' + order.id + '/refund-requests', 'POST', {
          reason: state.application.trim(), requestId: state.applicationId,
        }, quiet);
        if (state.removed || state.actor !== viewer()) return;
        order.refundRequest = data;
        order.canRequestRefund = false;
        window.ExtCommunity.notifySuccess('退款申请已提交。');
      } catch (error) {
        if (state.removed || state.actor !== viewer()) return;
        const changed = error.status === 409;
        alertError(state, changed ? '订单状态已变化，已重新查询。' : '提交失败，请重试。');
        if (changed) await loadRecord(state, state.path);
      } finally {
        state.applying = false;
        m.redraw();
      }
    }

    return [
      request ? m('div', [
        m('strong', '退款申请 · ' + status[request.status]), m('p.ExtShop-muted', request.reason),
        request.rejection ? m('p', '处理说明 · ' + request.rejection) : null,
      ]) : null,
      order.canRequestRefund ? m('details', [
        m('summary', request ? '重新申请整单退款' : '申请整单退款'),
        m('form.ExtShop-actions', { onsubmit: submit }, [
          field('申请原因', state.application, value => {
            state.application = value;
            state.applicationId = null;
          }, { required: true, maxlength: 500, disabled: state.applying }),
          m('button.Button[type=submit]', { disabled: state.applying || !state.application?.trim() }, '提交申请'),
        ]),
      ]) : null,
    ];
  }

  const OrderDetail = {
    oninit({ state, attrs: { id } }) {
      listState(state);
      state.path = '/shop/orders/' + id;
      if (!id) state.missing = true;
      else if (state.actor) loadRecord(state, state.path);
    },
    onremove({ state }) { state.removed = true; },
    view({ state }) {
      if (!state.actor || state.actor !== viewer()) return signedOut('登录后查看自己的订单。');
      const order = state.record;
      const delivery = order?.delivery;
      const themeVersion = order?.product.typeKey === 'style.post-theme' && delivery?.styleVersionId;
      const showcase = order?.product.typeKey === 'style.access' && delivery?.styleVersionId;
      const expired = Date.parse(delivery?.expiresAt) <= Date.now();
      const showcaseState = showcase ? showcaseStatus(delivery) : null;
      const themeState = themeVersion && themeAvailability[delivery.styleAvailability];
      const actions = order && orderActions(order, state);
      return m('section.ExtShop-content', [
        link('返回购买记录', ordersUrl(orderStatus()), { className: 'ExtShop-back' }),
        order ? m('.ExtShop-detail', [
          m('.ExtShop-heading', [m('h2', order.product.name), m('span.ExtShop-status', statusLabel(order))]),
          m('p.ExtShop-muted', ['订单 #', order.id, ' · ', time(order.completedAt)]),
          m('dl.ExtShop-orderFacts', [
            m('div', [m('dt', '购买数量'), m('dd', order.quantity)]),
            m('div', [m('dt', '支付金额'), m('dd', showAmount(state, order.totalAmount, order.currencyId))]),
            delivery?.label && delivery.label !== order.product.name ? m('div', [m('dt', '交付内容'), m('dd', delivery.label)]) : null,
            Date.parse(delivery?.startsAt) > Date.now() ? m('div', [m('dt', '生效于'), m('dd', time(delivery.startsAt))]) : null,
            delivery?.expiresAt ? m('div', [m('dt', expired ? '已到期' : '有效期至'), m('dd', time(delivery.expiresAt))]) : null,
            themeState && !expired && order.status === 'completed' ? m('div', [m('dt', '款式状态'), m('dd', themeState)]) : null,
            showcaseState && !expired && order.status === 'completed' ? m('div', [m('dt', '款式状态'), m('dd', showcaseState)]) : null,
            order.refund ? m('div', [m('dt', '退款'), m('dd', [showAmount(state, order.refund.amount, order.refund.currencyId), ' · ', time(order.refund.refundedAt)])]) : null,
          ]),
          delivery?.items?.length ? bundleItems(delivery.items, 'receipt', { refunded: order.status === 'refunded' }) : null,
          refundRequest(state, order),
          m('.ExtShop-actions', [
            actions,
            order.paymentId ? link('付款流水', app.route('ext.wallet', { transactionId: order.paymentId }), { className: 'Button' }) : null,
            order.refund?.refundPaymentId ? link('退款流水', app.route('ext.wallet', { transactionId: order.refund.refundPaymentId }), { className: 'Button' }) : null,
          ]),
        ]) : recordStatus(state, () => loadRecord(state, state.path), '该订单不可访问。'),
      ]);
    },
  };

  const sourceLabels = { order: '购买', bundle: '组合包', manual: '管理员赠送', task_claim: '任务', achievement_award: '成就' };

  function sourceLabel(item) {
    const label = sourceLabels[item.kind] ?? '授予';
    if (item.orderId) return link(label + ' · ' + (item.name || '#' + item.orderId), orderUrl(item.orderId));
    if (!item.activityId) return label;
    const route = item.kind === 'task_claim' ? 'ext.activities.task' : 'ext.activities.achievement';
    return link(label + ' · ' + item.title, app.route(route, present({ id: item.activityId, periodKey: item.periodKey })));
  }

  const ItemSources = {
    oninit({ state }) { listState(state); },
    onremove({ state }) { state.removed = true; },
    view({ state, attrs: { id } }) {
      const open = event => {
        if (!event.target.open || state.list || state.removed) return;
        bindList(state, '/shop/items/' + id + '/sources?limit=5');
        loadPage(state);
      };
      return m('details.ExtBag-sources', { ontoggle: open }, [
        m('summary', '获取记录'),
        state.list?.items?.map(item => m('.ExtBag-source', { key: item.id }, [
          sourceLabel(item), m('small', [time(item.startsAt), ' – ',
            item.revokedAt ? ['已撤销 ', time(item.revokedAt)] : item.expiresAt ? time(item.expiresAt) : '永久']),
        ])),
        state.list ? listControls(state, (...args) => loadPage(state, ...args), '暂无记录') : null,
      ]);
    },
  };

  const itemSources = id => id ? m(ItemSources, { id }) : null;

  async function refreshInvitation(owner, id) {
    const { data, meta } = await api('/shop/items?order=' + id, 'GET', undefined, quiet);
    if (owner.removed || owner.actor !== viewer() || !owner.list.find(id)) return;
    useCurrencies(owner, meta);
    if (data.length) owner.list.merge(data);
    else owner.list.replace(owner.list.items.filter(item => item.id !== id));
  }

  function invitationLink(code) {
    const url = new URL(app.forum.attribute('baseUrl'), window.location.href);
    url.pathname = url.pathname.replace(/\/?$/, '/');
    url.search = '';
    url.hash = `invite=${code}`;
    return url.href;
  }

  const InvitationDelivery = {
    oninit({ state, attrs }) { state.order = attrs.order; },
    onbeforeupdate({ state, attrs }) {
      if (state.order === attrs.order) return;
      state.order = attrs.order;
      state.code = state.manualLink = '';
      state.unavailable = false;
    },
    onremove({ state }) {
      state.closed = true;
      state.code = state.manualLink = '';
    },
    view({ state, attrs: { order, owner, compact } }) {
      const delivery = order.delivery;
      const invitation = delivery.invitation;
      const reward = invitation?.reward;
      const expiresAt = Date.parse(delivery.expiresAt);
      const expired = invitation?.status === 'available' && expiresAt <= Date.now();
      const status = expired ? 'expired' : invitation?.status;
      const rewardState = expired ? 'skipped' : reward?.state;
      const active = status === 'available' && invitation.canShare && !state.unavailable;
      const code = active && state.code;
      const label = code ? '隐藏邀请码' : '显示邀请码';
      const current = () => !state.closed && state.order === order && !owner.removed && owner.actor === viewer();
      const share = copy => work(state, async () => {
        if (!current()) return;
        state.manualLink = '';
        let revealedCode;
        try {
          const { data } = await api(`/invitations/${delivery.invitationId}/code`, 'GET', undefined, quiet);
          revealedCode = data?.code;
          if (typeof revealedCode !== 'string' || !revealedCode) throw new Error('Missing invitation code');
        } catch (error) {
          if (!current()) return;
          state.code = '';
          if (errorCode(error) === 'invitation_unavailable' || errorCode(error) === 'invitation_not_found') {
            state.unavailable = true;
            window.ExtCommunity.notifyError('邀请码已不可使用。');
            if (!compact) await refreshInvitation(owner, order.id);
            else if (owner.record === order) await loadRecord(owner, owner.path);
          } else {
            window.ExtCommunity.notifyError(errors[errorCode(error)] ?? '无法读取邀请码，请重试。');
          }
          return;
        }
        if (!current()) return;
        if (expiresAt <= Date.now()) {
          state.code = '';
          window.ExtCommunity.notifyError('邀请码已过期。');
          return;
        }
        if (!copy) {
          state.code = revealedCode;
          return;
        }
        const value = invitationLink(revealedCode);
        try {
          await navigator.clipboard.writeText(value);
          if (current()) window.ExtCommunity.notifySuccess('邀请链接已复制。');
        } catch {
          if (current()) {
            state.manualLink = value;
            window.ExtCommunity.notifyError('浏览器无法自动复制，请手动复制邀请链接。');
          }
        }
      });
      const toggleCode = () => {
        if (state.busy) return;
        if (code) state.code = state.manualLink = '';
        else share(false);
      };
      const copyLink = active && m('button.Button.Button--primary.ExtShop-copyLink[type=button]', {
        disabled: !!state.busy, onclick: () => share(true),
      }, state.busy ? '正在读取…' : compact ? '复制邀请链接' : '复制链接');
      const manual = active && state.manualLink ? m('input.FormControl.ExtShop-invitationManual', {
        'aria-label': '邀请链接', value: state.manualLink, readonly: true,
        oncreate: ({ dom }) => { dom.focus(); dom.select(); },
        onkeydown: event => {
          if (event.key !== 'Escape') return;
          state.manualLink = '';
          event.currentTarget.closest('.ExtShop-share, .ExtShop-itemBody')?.querySelector('.ExtShop-copyLink')?.focus();
        },
      }) : null;
      if (compact) {
        return active ? m('.ExtShop-share', [copyLink, manual]) : m('span.ExtShop-muted',
          state.unavailable ? '邀请码已失效' : invitationStates[status] ?? '状态待确认');
      }
      const dates = [
        status !== 'available' && delivery.expiresAt ? m('div', ['有效期至 ', time(delivery.expiresAt)]) : null,
        invitation?.redeemedAt ? m('div', ['已使用于 ', time(invitation.redeemedAt)]) : null,
        invitation?.confirmedAt ? m('div', ['邮箱已确认于 ', time(invitation.confirmedAt)]) : null,
        reward?.transactionId ? m('div', `发奖回执 #${reward.transactionId}`) : null,
      ];
      return m('.ExtShop-itemBody', [
        m('.ExtShop-itemMeta', [m('span', state.unavailable ? '已不可使用' : invitationStates[status] ?? '状态待确认'),
          status === 'available' && delivery.expiresAt ? m('span.ExtShop-muted', ['有效期至 ', time(delivery.expiresAt)]) : null]),
        reward && rewardState !== 'none' && reward.amount !== '0' ? m('p.ExtShop-muted',
          `邀请奖励 ${showAmount(owner, reward.amount, reward.currencyId)} · ${status === 'available' ? '等待使用' : rewardStates[rewardState] ?? ''}`) : null,
        active ? m('.ExtShop-invitationRow', [
          m('button.Button.ExtShop-invitationCode[type=button]', {
            title: label, 'aria-label': label, 'aria-expanded': String(Boolean(code)),
            'aria-describedby': code ? `ExtShop-code-${delivery.invitationId}` : undefined,
            'aria-disabled': state.busy || undefined, onclick: toggleCode,
          }, [
            m('code.ExtShop-invitationValue', {
              id: `ExtShop-code-${delivery.invitationId}`, className: code ? '' : 'is-masked',
              'aria-hidden': code ? undefined : 'true',
            }, code || 'iv1_••••••••••••••••••••••'),
            m('i.fas', { className: code ? 'fa-eye-slash' : 'fa-eye', 'aria-hidden': 'true' }),
          ]),
          copyLink,
        ]) : null,
        dates.some(Boolean) ? m('.ExtShop-invitationDates.ExtShop-muted', dates) : null,
        manual,
      ]);
    },
  };

  async function loadThemeChoice(shop, product) {
    const state = shop.theme;
    if (!state || product.typeKey !== 'style.post-theme' || !product.offer.summary?.owned || state.reading || state.current) return;
    const request = {};
    state.reading = request;
    try {
      const { data } = await api('/posts/me/theme', 'GET', undefined, quiet);
      if (!state.removed && state.actor === viewer() && state.reading === request) state.current = data;
    } catch {
      // The equipment write can still resolve availability.
    } finally {
      if (state.reading === request) state.reading = null;
      if (!state.removed) m.redraw();
    }
  }

  async function loadPostTheme(state, cursor = null, retry = false) {
    if (!cursor && !retry) {
      bindList(state, query('/posts/me/theme-options', { version: state.requested, q: state.search, limit: 12 }));
    }
    const list = state.list;
    const result = await loadPage(state, cursor, retry);
    if (!result || list !== state.list) return;
    state.current = result.meta.current;
    m.redraw();
  }

  async function savePostTheme(state, id) {
    if (state.actor !== viewer() || state.removed || state.busy) throw new Error('Equipment request unavailable');
    state.busy = true;
    state.reading = null;
    state.restoring = id === null;
    clearAlert(state);
    try {
      const { data } = await api('/posts/me/theme', 'PUT', { styleVersionId: id || null }, quiet);
      if (state.actor !== viewer()) return;
      if (!state.removed) {
        state.current = data;
        if (state.list) {
          state.requested = data.styleVersionId;
          loadPostTheme(state);
        }
      }
      const message = !data.styleVersionId ? '已恢复站点外观。'
        : !data.enabled ? '已保存装备。站点目前暂停显示帖子主题。'
        : !data.presentation ? '已保存装备。此款式当前不可用，帖子仍使用站点外观。'
        : '已装备。重新打开帖子即可看到效果。';
      app.alerts.show({ type: 'success' }, message);
    } catch (error) {
      if (!state.removed && state.actor === viewer()) alertError(state, errors[errorCode(error)] ?? '装备保存失败，请重试。');
      throw error;
    } finally {
      state.restoring = false;
      state.busy = false;
      m.redraw();
    }
  }

  async function previewPostTheme(state, id, source) {
    if (state.busy || !window.ExtStylePreview) return;
    const modal = app.modal.modal;
    state.busy = true;
    state.previewSource = source;
    clearAlert(state);
    try {
      const { data } = await api('/styles/versions/' + id, 'GET', undefined, quiet);
      if (state.actor !== viewer() || state.removed || app.modal.modal !== modal) return;
      const onEquip = state.current?.styleVersionId !== id ? () => savePostTheme(state, id) : undefined;
      window.ExtStylePreview({ ...data, targetLabel: '帖子主题' }, { onEquip });
    } catch (error) {
      if (state.actor === viewer() && !state.removed) {
        alertError(state, error.status === 404 ? '款式已不可用。' : '预览加载失败，请重试。');
      }
    } finally {
      state.previewSource = undefined;
      state.busy = false;
      m.redraw();
    }
  }

  function equipThemeButton(state, id) {
    if (state.current?.styleVersionId === id) {
      return m('span.ExtShop-status[role=status]', state.current.presentation ? '已装备' : '当前选择 · 未显示');
    }
    return button('装备此主题', () => savePostTheme(state, id).catch(() => {}), state.busy || !!state.reading, true);
  }

  function themeActions(state, id) {
    return m('.ExtShop-actions', [
      button(state.previewSource === id ? '正在加载…' : '试穿', () => previewPostTheme(state, id, id), state.busy),
      equipThemeButton(state, id),
    ]);
  }

  function postThemeEquipment(state) {
    const { current, list } = state;
    const currentName = !current?.enabled ? '主题已停用' : !current.styleVersionId ? '站点外观'
      : current.name || '当前外观已失效';
    return m('section.ExtShop-item.ExtShop-theme', [
      current ? m('.ExtShop-themeCurrent', [
        m('p[role=status]', ['当前外观 · ', m('strong', currentName)]),
        current.styleVersionId ? button(state.restoring ? '正在恢复…' : '恢复站点外观',
          () => savePostTheme(state, null).catch(() => {}), state.busy) : null,
      ]) : null,
      current?.presentation?.validUntil ? m('p.ExtShop-muted', ['有效期至 ', time(current.presentation.validUntil)]) : null,
      m('ul.ExtShop-themeChoices', list.items?.map(option => m('li', { key: option.id }, [
        m('.ExtBag-themeName', [m('strong', option.name), itemSources(option.entitlementId)]),
        themeActions(state, option.id),
      ]))),
      listControls(state, (...args) => loadPostTheme(state, ...args), state.search ? '没有匹配的款式。' : '暂无可装备的款式。'),
    ]);
  }

  const themeAvailability = {
    available: '可试穿', disabled: '款式已停用', unavailable: '款式不可用', unlicensed: '当前无使用权',
  };
  const showcaseStatus = ({ startsAt, styleAvailability }) => {
    if (Date.parse(startsAt) > Date.now()) return '尚未生效';
    if (styleAvailability === 'template_unavailable') return '模板暂不可用';
    return !styleAvailability || styleAvailability === 'available' ? '已生效' : themeAvailability[styleAvailability] ?? '款式不可用';
  };
  function productActions(type, delivery, { close, theme, order, source, label, primary = false } = {}) {
    if (!delivery || delivery.statusUnavailable || Date.parse(delivery.startsAt) > Date.now()
        || Date.parse(delivery.expiresAt) <= Date.now()) return [];
    if (isStyle(type) && delivery.styleVersionId && delivery.styleAvailability === 'available') {
      if (type === 'style.access') return [editShowcases(primary, close)];
      if (theme) return [equipThemeButton(theme, delivery.styleVersionId)];
      return [link('试穿与装备', backpackUrl(app.session.user, order, delivery.styleVersionId, source), {
        className: primary ? 'Button Button--primary' : 'Button', onclick: close,
        'aria-label': label ? '试穿与装备 ' + label : undefined,
      })];
    }
    return (delivery.actions ?? []).filter(action => typeof action.path === 'string' && /^\/(?![\/\\])/.test(action.path))
      .map(action => link(action.label, action.path, { className: 'Button', onclick: close }));
  }

  function orderActions(order, owner, close) {
    if (order.status !== 'completed') return null;
    if (order.delivery?.invitation && !order.delivery.statusUnavailable) {
      return m(InvitationDelivery, { order, owner, compact: true });
    }
    const actions = productActions(order.product.typeKey, order.delivery, { theme: owner.theme, order: order.id, close, primary: true });
    return actions.length ? actions : link('在背包查看', backpackUrl(app.session.user, order.id), { className: 'Button Button--primary', onclick: close });
  }

  function entitlementView(order) {
    const { label, startsAt, expiresAt, styleAvailability } = order.delivery ?? {};
    const startsLater = Date.parse(startsAt) > Date.now();
    const expired = Date.parse(expiresAt) <= Date.now();
    const type = order.product.typeKey;
    const status = order.delivery?.statusLabel ?? (startsLater ? '尚未生效' : expired ? '已到期'
      : isStyle(type) ? showcaseStatus({ startsAt, styleAvailability }) : type === 'entitlement.access' ? '已生效' : '已交付');
    return m('.ExtShop-itemBody', [label && label !== order.product.name ? m('p', label) : null,
      m('.ExtShop-itemMeta', [m('span', status), startsLater ? m('span.ExtShop-muted', ['生效于 ', time(startsAt)]) : null,
        expiresAt ? m('span.ExtShop-muted', [expired ? '到期于 ' : '有效期至 ', time(expiresAt)]) : null]),
    ]);
  }

  function checkoutReceipt(shop, checkout, close, browse = close, inline = false) {
    const order = checkout.receipt;
    const completed = order.status === 'completed';
    const delivery = order.delivery;
    const invitation = completed && delivery?.invitationId;
    const title = completed ? (order.currencyId === null ? '已领取' : '购买完成') : '订单已退款';
    return [
      inline ? m('h3[tabindex=-1]', { oncreate: ({ dom }) => dom.focus() }, title) : m('p', order.product.name),
      m('p.ExtShop-muted', [
        invitation ? link(`订单 #${order.id}`, orderUrl(order.id), { className: 'ExtShop-orderRef', onclick: close })
          : `订单 #${order.id}`,
        ` · ${showAmount(shop, order.totalAmount, order.currencyId)}`,
      ]),
      delivery?.items?.length ? m('details.ExtShop-bundleDelivery', [
        m('summary', '查看交付明细'), bundleItems(delivery.items, 'receipt', { refunded: !completed, close }),
      ]) : null,
      m('.ExtShop-actions', [
        button('继续逛', browse, !!shop.theme?.busy),
        !invitation ? link('查看订单', orderUrl(order.id), { className: 'Button', onclick: close }) : null,
        orderActions(order, shop, close),
      ]),
    ];
  }

  app.initializers.add('local-ext-shop-pages', () => {
    const Modal = core('common/components/Modal');
    const Page = core('common/components/Page');
    const UserPage = core('forum/components/UserPage');
    const { extend } = core('common/extend');

    CheckoutModal = class extends Modal {
      static isDismissibleViaCloseButton = false;
      static isDismissibleViaBackdropClick = false;
      static isDismissibleViaEscKey = false;

      className() { return 'ExtShop-modal'; }
      title() {
        const { checkout } = this.attrs;
        if (checkout.actor !== viewer()) return '商城';
        if (checkout.receipt) return checkout.receipt.status === 'refunded' ? '订单已退款' : '购买完成';
        return checkout.attempt ? `核对 ${checkout.item.name} 的订单` : `购买 ${checkout.item.name}`;
      }

      onremove(vnode) {
        const { shop, checkout } = this.attrs;
        closeCheckout(shop, checkout);
        super.onremove?.(vnode);
      }

      content() {
        const { shop, checkout } = this.attrs;
        const user = app.session.user;
        if (!user || checkout.actor !== viewer()) return m('.Modal-body', button('关闭', () => this.hide()));
        const close = () => this.hide();
        return m('.Modal-body.ExtShop-checkout', { onkeydown: event => {
          if (event.key === 'Escape' && (!checkout.busy || checkout.attempt)) close();
        } }, checkout.receipt ? checkoutReceipt(shop, checkout, close) : checkoutFields(shop, checkout, close));
      }
    };

    const bagKinds = { all: '全部', theme: '帖子主题', showcase: '展柜', invitation: '邀请码', other: '其他' };

    class BackpackPage extends UserPage {
      oninit(vnode) {
        super.oninit(vnode);
        this.order = idParam('order');
        this.source = idParam('item');
        this.requested = idParam('theme');
        this.search = '';
        this.kind = this.requested ? 'theme' : 'all';
        this.loadUser(m.route.param('username'));
      }

      show(user) {
        super.show(user);
        if (viewer() === user.id()) {
          app.setTitle('背包');
          this.refresh();
        }
      }

      refresh() {
        clearTimeout(this.timer);
        const prior = this.bag;
        if (prior) prior.removed = true;
        const bag = this.bag = listState({ search: this.search.trim(), requested: this.requested });
        if (this.kind === 'theme') {
          if (prior?.actor === bag.actor) bag.current = prior.current;
          loadPostTheme(bag);
        } else {
          bindList(bag, query('/shop/items', { kind: this.kind, q: bag.search, order: this.order, item: this.source }));
          loadPage(bag);
        }
      }

      onremove(vnode) {
        clearTimeout(this.timer);
        if (this.bag) this.bag.removed = true;
        super.onremove?.(vnode);
      }

      toolbar() {
        if (this.order || this.source) return m('.ExtBag-toolbar', [
          this.order ? link('订单 #' + this.order, orderUrl(this.order))
            : this.requested ? link('返回活动奖励', backpackUrl(this.user, null, null, this.source)) : m('strong', '活动奖励'),
          link('查看全部物品', backpackUrl(this.user), { className: 'Button' }),
        ]);
        const theme = this.kind === 'theme';
        const label = theme ? '搜索主题名称或 #编号' : '搜索物品名称';
        const search = event => {
          this.search = event.target.value;
          clearTimeout(this.timer);
          if (event.isComposing || this.composing || this.search.trim() === this.bag.search) return;
          this.timer = setTimeout(() => { this.refresh(); m.redraw(); }, this.search ? 250 : 0);
        };
        return m('.ExtBag-toolbar', [
          m('.ExtBag-nav[role=group][aria-label=物品类别]', Object.entries(bagKinds).map(([kind, title]) =>
            m('button[type=button]', { key: kind, 'aria-pressed': String(kind === this.kind), onclick: () => {
              if (this.kind === kind) return;
              this.kind = kind;
              this.requested = '';
              this.refresh();
            } }, title))),
          m('input.FormControl[type=search]', { value: this.search, maxlength: 100, placeholder: label, 'aria-label': label,
            oninput: search,
            oncompositionstart: () => { this.composing = true; clearTimeout(this.timer); },
            oncompositionend: event => { this.composing = false; search(event); },
            onkeydown: event => {
              if (event.key === 'Enter' && !event.isComposing && !this.composing && this.search.trim() !== this.bag.search) this.refresh();
            },
          }),
        ]);
      }

      item(item) {
        const { product, delivery, entitlementId } = item;
        const bag = this.bag;

        return m('li.ExtShop-item', { key: item.id }, [
          m('.ExtBag-title', [
            m('h3', [m('i.icon.fas[aria-hidden=true]', { className: productIcons[product.typeKey] ?? 'fa-box' }), product.name]),
            !entitlementId ? link('订单 #' + item.id, orderUrl(item.id)) : null,
          ]),
          delivery?.statusUnavailable ? m('p', ['状态暂不可用。', button('重试', () => this.refresh(), bag.busy)])
            : delivery?.invitationId ? m(InvitationDelivery, { order: item, owner: bag }) : entitlementView(item),
          item.active !== false && productActions(product.typeKey, delivery, { order: this.order, source: this.source }),
          itemSources(entitlementId),
        ]);
      }

      content() {
        if (!app.session.user) return signedOut('登录后查看自己的背包。');
        if (this.user.id() !== viewer()) return m('p.ExtShop-empty', '背包仅本人可见。');
        const bag = this.bag;
        if (!bag) return null;
        const empty = this.source ? '这项奖励当前不可用。' : this.order ? '此订单暂无可用物品。' : bag.search ? '没有匹配的物品。' : '暂无物品。';
        return m('section.ExtShop-backpack', [
          m('.ExtShop-heading', [m('h2', '背包'), link('前往商城', shopUrl(), { className: 'Button' })]),
          this.toolbar(),
          this.kind === 'theme' ? postThemeEquipment(bag) : [
            m('ul.ExtShop-list', bag.list.items?.map(item => this.item(item))),
            listControls(bag, (...args) => loadPage(bag, ...args), empty),
          ],
        ]);
      }
    }

    class CatalogResolver extends core('common/resolvers/DefaultResolver') {
      makeKey() { return this.routeName; }
    }
    const routes = {
      'ext.shop': ['/shop', false, '商城', ShopCatalog, () => ({ filters: catalogFilters() })],
      'ext.shop.product': ['/shop/products/:id', false, '商品详情', ProductDetail, () => ({ id: idParam('id'), filters: catalogFilters() })],
      'ext.shop.orders': ['/shop/orders', true, '购买记录', PurchaseRecords, () => ({ status: orderStatus() })],
      'ext.shop.order': ['/shop/orders/:id', true, '订单详情', OrderDetail, () => ({ id: idParam('id') })],
    };
    for (const [name, [path, orders, title, Panel, getParams]] of Object.entries(routes)) {
      app.routes[name] = { path, component: class extends Page {
        oninit(vnode) {
          super.oninit(vnode);
          app.setTitle(title);
        }

        view() {
          const user = app.session.user;
          const params = getParams();
          return m('.ExtCommunity.ExtPage.container.ExtShop', [
            m('header.ExtPage-header', [
              m('.ExtPage-heading.ExtShop-heading', [m('h1', '商城'), user ? link('我的背包', backpackUrl(user), { className: 'Button', icon: 'fas fa-box-open' }) : null]),
              m('nav.ExtPage-tabs.ExtShop-nav', { 'aria-label': '商城导航' }, [
                link('在售商品', shopUrl(), { className: 'Button', 'aria-current': orders ? undefined : 'page' }),
                link('购买记录', ordersUrl(), { className: 'Button', 'aria-current': orders ? 'page' : undefined }),
              ]),
            ]),
            m('div', m(Panel, { key: Panel === ShopCatalog ? viewer() : JSON.stringify([viewer(), params]), ...params })),
          ]);
        }
      } };
      if (Panel === ShopCatalog) app.routes[name].resolverClass = CatalogResolver;
    }

    app.routes['ext.shop.backpack'] = { ...app.routes.user, path: '/u/:username/backpack', component: BackpackPage };
    extend(UserPage.prototype, 'navItems', function (items) {
      if (this.user?.id() === app.session.user?.id() && this.user) {
        items.add('ext-shop-backpack', link('背包', backpackUrl(this.user), { icon: 'fas fa-box-open' }), 80);
      }
    });
  });

})();
module.exports = {};
