(() => {
  'use strict';
  const { api, button, field, select, toggle, work, feedback, formatAmount, minorAmount, schemaFields, tab, notifySuccess } = window.ExtCommunity;
  const productsPath = '/admin/shop/products';
  const statuses = { draft: '草稿', active: '在售', paused: '已暂停', archived: '已归档' };
  const positiveInteger = '[1-9][0-9]{0,18}';
  const quiet = { showError: () => false };
  const invitationV1 = item => item?.typeKey === 'invitation.code' && item.typeVersion === 1;
  const rewardFields = [['inviterAmount', '购买者奖励'], ['inviteeAmount', '受邀人奖励']];
  const currencyLabel = currency => `${currency.name} · ${currency.code}${currency.enabled ? '' : '（已停用）'}`;
  const bundleType = 'shop.bundle';
  const bundleItemsPath = productsPath + '?view=bundle-items';
  const bundleLimit = type => type?.configSchema?.properties?.productIds?.maxItems ?? 50;
  const bundleMessages = {
    bundle_item_unavailable: '商品或永久权益暂不可用。',
    bundle_item_type: '这种商品无法加入组合包。',
    bundle_item_limited: '此商品有独立限量或限购。',
    bundle_item_policy: '此商品有专属购买规则。',
    bundle_item_settlement: '收款方须与其他包内商品一致。',
    bundle_item_duplicate: '包内已包含这项商品或权益。',
    bundle_size: '请核对包内商品数量。',
  };
  const productFields = {
    '/name': '商品名', '/description': '说明', '/typeKey': '商品类型', '/typeVersion': '商品类型', '/status': '销售状态',
    '/config': '商品类型设置', '/prices': '价格', '/prices/currencyId': '币种', '/prices/unitAmount': '价格',
    '/styleDraftId': '样式草稿', '/config/styleVersionId': '已发布款式', '/config/productIds': '包内商品',
    '/supplyLimit': '总限量', '/perBuyerLimit': '每人限购', '/refundable': '允许退款',
  };
  const productMessages = {
    currency_not_found: '找不到所选币种，请核对售价和奖励使用的币种。',
    currency_unavailable: '所选币种已停用，请选择已启用的币种。',
    revision_conflict: '商品在另一处有更新。可保留本地输入并载入最新商品。',
    style_unavailable: '这个款式版本已不可用，请选择其他版本。',
  };
  const key = type => `${type.typeKey}@${type.typeVersion}`;
  const blank = () => ({ name: '', description: '', typeKey: '', typeVersion: null, config: {}, prices: [],
    status: 'draft', refundable: false, settlement: { mode: 'sink' }, supplyLimit: null, perBuyerLimit: null });
  const styleRenderer = typeKey => ({ 'style.access': 'showcase', 'style.post-theme': 'post.theme' }[typeKey]);

  async function loadProducts(state, cursor) {
    const query = new URLSearchParams();
    if (state.status) query.set('status', state.status);
    if (cursor) query.set('cursor', cursor);
    const { data, meta } = await api(query.size ? `${productsPath}?${query}` : productsPath);
    state.products = cursor ? [...state.products, ...data] : data;
    state.cursor = meta.nextCursor;
  }

  async function loadCatalog(state) {
    const [{ data, meta }] = await Promise.all([api('/admin/shop/product-types'), loadProducts(state)]);
    state.types = data;
    state.currencies = new Map((meta?.currencies ?? []).map(currency => [currency.id, currency]));
    state.activeCurrencies = [...state.currencies.values()].filter(currency => currency.enabled);
  }

  const displayPrices = (state, item) => item.prices.map(price => ({
    currencyId: price.currencyId, amount: formatAmount(price.unitAmount, state.currencies.get(price.currencyId)?.scale ?? 0),
  }));
  function displayRewards(state, item) {
    const currency = invitationV1(item) && state.currencies.get(item.config.currencyId);
    if (!currency) return {};
    return Object.fromEntries(rewardFields.map(([name]) => [name,
      item.config[name] && item.config[name] !== '0' ? formatAmount(item.config[name], currency.scale) : '',
    ]));
  }
  const priceRows = state => state.priceRows.map(({ currencyId, amount }) => ({ currencyId, amount }));
  const snapshot = state => JSON.stringify({ item: state.record, paid: state.paid, prices: priceRows(state), rewards: state.rewardAmounts });
  const recoveryKey = item => {
    const actor = app.session.user?.id();
    return actor ? `ext.shop.product:${actor}:${item.id ?? 'new'}` : null;
  };
  function clearRecovery(item) {
    const storageKey = recoveryKey(item);
    try { if (storageKey) sessionStorage.removeItem(storageKey); } catch { /* The editor works without storage. */ }
  }
  function readRecovery(item) {
    const storageKey = recoveryKey(item);
    try { return storageKey ? JSON.parse(sessionStorage.getItem(storageKey)) : null; } catch { return null; }
  }
  function storeRecovery(state) {
    if (!state.record) return;
    const storageKey = recoveryKey(state.record);
    const current = snapshot(state);
    if (!storageKey || current === state.original) return;
    try { sessionStorage.setItem(storageKey, current); } catch { /* The server can still save the product. */ }
  }
  function setPriceRows(state, rows) {
    state.priceRows = rows.map(row => ({ ...row, localId: ++state.priceSequence }));
  }
  function editProduct(state, item, showcaseTarget = null) {
    state.record = item;
    state.saved = structuredClone(item);
    state.paid = item.prices.length > 0;
    setPriceRows(state, displayPrices(state, item));
    state.rewardAmounts = displayRewards(state, item);
    state.original = snapshot(state);
    state.recovery = readRecovery(item);
    state.error = state.errorCode = state.notice = '';
    state.bundleError = null;
    state.rewardError = null;
    state.showcaseTarget = showcaseTarget;
    state.priceErrors = new Map();
    state.styleEditorKey++;
  }

  function restoreProduct(state) {
    const { item, paid, prices, rewards } = state.recovery;
    if (item.typeKey && !state.types.some(type => key(type) === key(item))) return;
    state.record = { ...item, id: state.saved.id, revision: state.saved.revision, status: state.saved.status };
    state.paid = paid;
    setPriceRows(state, prices);
    state.rewardAmounts = rewards ?? displayRewards(state, item);
    state.priceErrors.clear();
    state.recovery = null;
    state.bundleError = null;
    state.rewardError = null;
    state.styleEditorKey++;
  }

  function pricesToSave(state) {
    state.priceErrors.clear();
    if (!state.paid) return [];
    const used = new Set();
    const prices = [];
    for (const row of state.priceRows) {
      const currency = state.currencies.get(row.currencyId);
      const unitAmount = currency ? minorAmount(row.amount, currency.scale) : null;
      const error = !currency ? '请选择币种。' : used.has(row.currencyId) ? '这个币种已设置过。'
        : !unitAmount ? (currency.scale ? `请输入大于零的金额，最多 ${currency.scale} 位小数。` : '请输入大于零的整数金额。') : '';
      if (error) state.priceErrors.set(row.localId, error);
      else prices.push({ currencyId: row.currencyId, unitAmount });
      used.add(row.currencyId);
    }
    return state.priceErrors.size ? null : prices;
  }

  function invitationConfigToSave(state, config, status) {
    state.rewardError = null;
    const currency = state.currencies.get(config.currencyId);
    if (config.currencyId && !currency) {
      state.rewardError = '原奖励币种已不可用。请选择其他币种并重新填写金额，或选择不发放奖励。';
      return null;
    }
    const result = { ...config };
    for (const [name, label] of rewardFields) {
      const value = state.rewardAmounts[name]?.trim() ?? '';
      const zero = !value || /^0{1,19}(?:\.0{1,8})?$/.test(value) && (value.split('.')[1]?.length ?? 0) <= (currency?.scale ?? 0);
      const amount = zero ? '0' : currency && minorAmount(value, currency.scale);
      if (!amount) {
        state.rewardError = currency?.scale ? `请填写有效的${label}金额，最多 ${currency.scale} 位小数。`
          : `请填写有效的${label}金额，金额须为整数。`;
        return null;
      }
      result[name] = amount;
    }
    if (rewardFields.every(([name]) => result[name] === '0')) delete result.currencyId;
    else if (!currency.enabled && (status === 'active' && state.saved.status !== 'active'
      || state.saved.config.currencyId !== config.currencyId || rewardFields.some(([name]) => result[name] !== state.saved.config[name]))) {
      state.rewardError = '奖励币种已停用。请选择已启用的币种，或选择不发放奖励。';
      return null;
    }
    return result;
  }

  async function saveProduct(state, status, statusOnly = false) {
    const { id, revision, ...fields } = state.record;
    const prices = statusOnly ? null : pricesToSave(state);
    const config = !statusOnly && invitationV1(fields) ? invitationConfigToSave(state, fields.config, status) : fields.config;
    if (!statusOnly && (!prices || !config)) return;
    const body = statusOnly ? { status } : { ...fields, config, prices, status };
    const type = state.types.find(candidate => key(candidate) === key(fields));
    const configFields = Object.fromEntries(Object.entries(type?.configSchema?.properties ?? {}).map(([name, spec]) =>
      [`/config/${name}`, spec.title ?? name]));
    state.bundleError = null;
    let response;
    try {
      response = await api(id ? `${productsPath}/${id}` : productsPath, id ? 'PATCH' : 'POST',
        id ? { ...body, expectedRevision: revision } : body, {
          fieldLabels: { ...configFields, ...productFields }, messages: productMessages,
          showError(error) {
            const issue = error.response?.errors?.[0];
            const match = /^\/config\/productIds(?:\/(\d+))?$/.exec(issue?.source?.pointer ?? '');
            if (fields.typeKey !== bundleType || !match) return true;
            const id = match[1] === undefined ? null : fields.config.productIds?.[Number(match[1])];
            state.bundleError = { id, message: bundleMessages[issue.code] ?? '请核对包内商品。' };
            requestAnimationFrame(() => document.getElementById(id ? `ExtShop-bundle-item-${id}` : 'ExtShop-bundle-title')?.focus());
            return false;
          },
        });
    } catch (error) {
      if (state.bundleError) return;
      throw error;
    }
    const { data } = response;
    const index = state.products.findIndex(product => product.id === data.id);
    const matches = !state.status || state.status === data.status;
    if (index >= 0) state.products.splice(index, 1, ...(matches ? [data] : []));
    else if (matches) state.products.unshift(data);
    clearRecovery(state.record);
    const pending = statusOnly ? { ...state.record, status: data.status, revision: data.revision } : null;
    const pendingPrices = statusOnly ? priceRows(state) : null;
    const pendingRewards = state.rewardAmounts;
    const pendingPaid = state.paid;
    state.record = structuredClone(data);
    state.saved = structuredClone(data);
    state.paid = data.prices.length > 0;
    setPriceRows(state, displayPrices(state, data));
    state.rewardAmounts = displayRewards(state, data);
    state.original = snapshot(state);
    state.recovery = null;
    if (pending) {
      state.record = pending;
      state.paid = pendingPaid;
      setPriceRows(state, pendingPrices);
      state.rewardAmounts = pendingRewards;
    }
    const action = status === 'active' ? '已保存，正在销售'
      : statusOnly ? statuses[status] : status === 'draft' ? '已保存草稿' : '已保存';
    app.alerts.show({ type: 'success' }, `商品「${data.name}」${action}。`);
  }

  const StyleOptions = {
    oninit({ attrs: { item, saved, renderer, preferredTarget }, state }) {
      state.versions = new Map();
      state.query = '';
      state.targetKey = renderer === 'post.theme' ? 'post.theme' : preferredTarget?.key ?? '';
      state.targetVersion = preferredTarget?.version;
      this.load(state, item, saved, renderer);
    },
    onremove({ state }) { clearTimeout(state.timer); state.request = null; },
    async load(state, item, saved, renderer) {
      state.loadFailure = false;
      state.initial = true;
      const fetchVersion = id => api('/styles/for-sale/' + id, 'GET', undefined, quiet).then(({ data }) => data, () => null);
      const ids = [...new Set([item.config.styleVersionId, saved.config.styleVersionId].filter(Boolean))];
      try {
        const [{ data, meta }, ...versions] = await Promise.all([api('/styles/targets', 'GET', undefined, quiet), ...ids.map(fetchVersion)]);
        state.targets = [...data, ...(meta?.showcaseTemplateVersions ?? [])].filter(target => target.renderer === renderer);
        for (const version of versions) if (version) state.versions.set(version.id, version);
        const selected = state.versions.get(item.config.styleVersionId);
        state.targetKey ||= selected?.targetKey ?? '';
        state.targetVersion ??= selected?.targetKey?.startsWith('custom.') ? selected.targetVersion : undefined;
      } catch { state.loadFailure = true; }
      finally { state.initial = false; m.redraw(); }
    },
    async search(state, cursor) {
      clearTimeout(state.timer);
      const token = state.request = {};
      state.loading = true;
      state.searchFailed = false;
      if (!cursor) state.items = [];
      const query = new URLSearchParams({ targetKey: state.targetKey });
      if (state.targetVersion) query.set('targetVersion', state.targetVersion);
      if (state.query.trim()) query.set('q', state.query.trim());
      if (cursor) query.set('cursor', cursor);
      try {
        const { data, meta } = await api('/styles/for-sale?' + query, 'GET', undefined, quiet);
        if (state.request !== token) return;
        for (const version of data) state.versions.set(version.id, version);
        state.items = cursor ? [...state.items, ...data] : data;
        state.cursor = meta?.nextCursor;
      } catch {
        if (state.request === token) { state.searchFailed = true; state.retryCursor = cursor; }
      } finally {
        if (state.request === token) { state.loading = false; m.redraw(); }
      }
    },
    openPicker(state) {
      state.picking = !state.picking;
      if (state.picking && !state.items && state.targetKey) this.search(state);
    },
    view({ attrs: { item, saved, renderer }, state }) {
      const config = item.config;
      if (state.initial) return m('p[role=status]', '正在加载款式…');
      if (state.loadFailure) return m('.ExtAdmin-toolbar', [m('span[role=alert]', '款式模板加载失败。'),
        button('重试', () => this.load(state, item, saved, renderer))]);
      const selected = state.versions.get(config.styleVersionId);
      const currentTarget = state.targets.find(target => target.key === state.targetKey
        && (!state.targetVersion || target.version === state.targetVersion));
      const listed = state.versions.get(saved.config.styleVersionId);
      const designId = Object.hasOwn(item, 'styleDraftId') ? item.styleDraftId : selected?.editableStyleId;
      const canDesign = app.forum.attribute('extCanDesignStyles') && window.ExtStyleWorkbench;
      const hasListed = saved.status !== 'draft' && !!saved.config.styleVersionId;
      const pending = hasListed && config.styleVersionId && config.styleVersionId !== saved.config.styleVersionId;
      const selectVersion = version => {
        config.styleVersionId = version.id;
        item.styleDraftId = version.editableStyleId ?? null;
        if (!item.name.trim()) item.name = version.name;
        state.picking = false;
      };
      const design = (id, opener) => {
        const targetKey = state.targetKey || undefined;
        const accept = target => item.config === config && state.targets.some(entry => entry.key === target) && (!targetKey || targetKey === target);
        window.ExtStyleWorkbench({
          targetKey, targetVersion: state.targetVersion, opener, designId: id || undefined, name: [...item.name.trim()].slice(0, 80).join(''),
          recoveryKey: `product-${item.id ?? 'new'}:${targetKey ?? renderer}`,
          onSave: draft => {
            if (!accept(draft.design?.targetKey)) return;
            item.styleDraftId = draft.id;
            state.targetKey = draft.design.targetKey;
            state.draftName = draft.design.name;
            if (!item.name.trim()) item.name = state.draftName;
          },
          onPublish: version => {
            if (!accept(version.targetKey)) return;
            state.versions.set(version.id, version);
            selectVersion({ ...version, editableStyleId: version.styleId ?? item.styleDraftId });
          },
        });
      };
      const choice = target => target.assetUrl ? target.key + '@' + target.version : target.key;
      const changeTarget = value => {
        const target = state.targets.find(row => choice(row) === value);
        const targetKey = target?.key ?? '';
        const targetVersion = target?.assetUrl ? target.version : undefined;
        if (targetKey === state.targetKey && targetVersion === state.targetVersion) return;
        state.targetKey = targetKey;
        state.targetVersion = targetVersion;
        delete config.styleVersionId;
        item.styleDraftId = null;
        state.items = undefined;
        state.loading = false;
        state.request = null;
        clearTimeout(state.timer);
        if (state.picking && targetKey) this.search(state);
      };
      const duplicates = new Set();
      const names = new Set();
      for (const version of state.items ?? []) {
        if (names.has(version.name)) duplicates.add(version.name);
        names.add(version.name);
      }
      return m('section.ExtShop-styleOptions.ExtAdmin-stack', [
        renderer === 'showcase' ? select('展柜模板', state.targetVersion ? state.targetKey + '@' + state.targetVersion : state.targetKey,
          [['', '选择展柜模板'], ...state.targets.filter(target => !target.archived || target === currentTarget).map(target =>
            [choice(target), (target.assetUrl ? target.name + ' · 模板版本 ' + target.version : target.name)
              + (target.archived ? ' · 已归档' : '')])], changeTarget) : null,
        hasListed ? m('p.ExtAdmin-meta', [
          saved.status === 'active' ? '当前在售 · ' : '原销售版本 · ',
          listed?.name ?? `版本 #${saved.config.styleVersionId}`,
          pending && listed?.name === selected?.name ? ` · #${listed?.id}` : '',
        ]) : null,
        (pending || !hasListed) && config.styleVersionId ? m('p.ExtAdmin-meta', [
          pending ? '待更新的版本 · ' : '已选发布版本 · ', selected?.name ?? `版本 #${config.styleVersionId}`,
          pending && listed?.name === selected?.name ? ` · #${selected?.id}` : '',
        ]) : null,
        designId && (!config.styleVersionId || selected?.editableStyleId !== designId)
          ? m('p.ExtAdmin-meta', ['已关联样式草稿', state.draftName ? ` · ${state.draftName}` : '']) : null,
        m('.ExtShop-styleActions', [
          canDesign && (designId || state.targetKey && !currentTarget?.archived)
            ? button(designId ? '继续编辑' : '新建款式', event => design(designId, event.currentTarget), false, true) : null,
          state.targetKey && !currentTarget?.archived ? m('button.Button[type=button]', { 'aria-expanded': String(state.picking ?? false), onclick: () => this.openPicker(state) },
            state.picking ? '收起款式列表' : config.styleVersionId ? '更换款式' : '选已发布款式') : null,
          state.picking && canDesign && designId && state.targetKey && !currentTarget?.archived ? button('新建款式', event =>
            design(null, event.currentTarget.parentElement.firstElementChild)) : null,
        ]),
        state.picking && state.targetKey ? m('.ExtShop-versionPicker.ExtAdmin-stack', [
          field('搜索款式名称', state.query, value => {
            state.query = value;
            clearTimeout(state.timer);
            state.request = null;
            state.items = [];
            state.loading = true;
            state.searchFailed = false;
            state.cursor = null;
            state.timer = setTimeout(() => this.search(state), 220);
          }, {
            type: 'search', maxlength: 80,
            onkeydown: event => {
              if (event.key !== 'Enter' || event.isComposing) return;
              event.preventDefault();
              this.search(state);
            },
          }),
          state.loading ? m('p[role=status]', '正在查找款式…') : null,
          state.searchFailed ? m('.ExtAdmin-toolbar', [m('span[role=alert]', '款式加载失败。'),
            button('重试', () => this.search(state, state.retryCursor))]) : null,
          !state.loading && !state.searchFailed && !state.items?.length ? m('p.ExtAdmin-meta', '没有符合条件的发布版本。') : null,
          state.items?.length ? m('ul.ExtAdmin-list', state.items.map(version =>
            m('li.ExtAdmin-row', { key: version.id }, [
              m('span', [version.name, duplicates.has(version.name) ? m('small.ExtAdmin-meta', ` · #${version.id}`) : null]),
              button(version.id === config.styleVersionId ? '已选' : '选用', event => {
                const trigger = event.currentTarget.closest('.ExtShop-styleOptions')?.querySelector('[aria-expanded]');
                selectVersion(version);
                requestAnimationFrame(() => trigger?.focus());
              }, version.id === config.styleVersionId),
            ]))) : null,
          state.cursor && !state.loading && !state.searchFailed ? button('加载更多款式', () => this.search(state, state.cursor)) : null,
        ]) : null,
      ]);
    },
  };

  const receiver = settlement => settlement?.mode === 'account' ? settlement.accountId : null;
  const bundleItemReason = (product, settlement) => !product?.eligible
    ? bundleMessages[product?.reasonCode] ?? bundleMessages.bundle_item_unavailable
    : receiver(product.settlement) !== receiver(settlement) ? bundleMessages.bundle_item_settlement : '';
  const bundleItemAction = (icon, label, onclick, disabled = false) =>
    m('button.Button.Button--icon[type=button]', { 'aria-label': label, title: label, onclick, disabled },
      m('i.icon.fas', { className: icon, 'aria-hidden': 'true' }));

  const BundleOptions = {
    oninit({ state, attrs: { item } }) {
      state.products = new Map();
      state.query = '';
      this.hydrate(state, item.config.productIds ?? []);
    },
    onremove({ state }) {
      clearTimeout(state.timer);
      state.removed = true;
      state.list = null;
    },
    async hydrate(state, ids) {
      if (!ids.length) return;
      state.hydrating = true;
      state.hydrationFailed = false;
      try {
        const { data } = await api(bundleItemsPath + '&' + new URLSearchParams({ ids: ids.join(',') }), 'GET', undefined, quiet);
        if (!state.removed) for (const product of data) state.products.set(product.id, product);
      } catch { state.hydrationFailed = true; }
      finally {
        state.hydrating = false;
        if (!state.removed) m.redraw();
      }
    },
    search(state) {
      clearTimeout(state.timer);
      const q = state.query.trim();
      const list = state.list = window.ExtCommunity.createPagedList(cursor => {
        const query = new URLSearchParams({ view: 'bundle-items', limit: 12 });
        if (q) query.set('q', q);
        if (cursor) query.set('cursor', cursor);
        return api(productsPath + '?' + query, 'GET', undefined, quiet);
      }, () => state.list === list && state.picking);
      this.loadPage(state, list);
    },
    async loadPage(state, list, cursor = null, retry = false) {
      const pending = retry ? list.retry() : list.load(cursor);
      m.redraw();
      await pending;
      if (state.list === list && state.picking) m.redraw.sync();
    },
    view({ state, attrs: { item, editor, limit } }) {
      const ids = item.config.productIds ?? [];
      const issue = editor.bundleError;
      const list = state.list;
      const changeIds = next => {
        item.config.productIds = next;
        editor.bundleError = null;
      };
      const move = (index, direction) => {
        const next = [...ids];
        const target = index + direction;
        [next[index], next[target]] = [next[target], next[index]];
        changeIds(next);
        requestAnimationFrame(() => document.getElementById(`ExtShop-bundle-item-${ids[index]}`)?.focus());
      };
      const add = (product, event) => {
        if (!ids.length) item.settlement = { ...product.settlement };
        state.products.set(product.id, product);
        changeIds([...ids, product.id]);
        event.currentTarget.closest('.ExtShop-bundlePicker')?.querySelector('input[type=search]')?.focus();
      };
      const togglePicker = event => {
        state.picking = !state.picking;
        if (state.picking) {
          this.search(state);
          const section = event.currentTarget.closest('.ExtShop-bundleOptions');
          requestAnimationFrame(() => section?.querySelector('input[type=search]')?.focus());
        } else {
          clearTimeout(state.timer);
          state.list = null;
        }
      };
      return m('section.ExtShop-bundleOptions.ExtAdmin-stack[aria-labelledby=ExtShop-bundle-title]', [
        m('.ExtAdmin-heading', [
          m('h3#ExtShop-bundle-title[tabindex=-1]', '包内商品'),
          m('.ExtAdmin-toolbar', [
            m('span.ExtAdmin-meta[aria-live=polite]', `${ids.length} / ${limit} 件`),
            m('button.Button[type=button]', {
              'aria-expanded': String(!!state.picking), 'aria-controls': 'ExtShop-bundle-picker',
              onclick: togglePicker, disabled: !state.picking && ids.length >= limit,
            }, state.picking ? '收起选品' : '添加商品'),
          ]),
        ]),
        ids.length < 2 ? m('p.ExtAdmin-meta', '添加至少 2 件商品后即可上架。') : null,
        state.hydrating ? m('p[role=status].ExtAdmin-meta', '正在读取已选商品…') : null,
        state.hydrationFailed ? m('.ExtAdmin-toolbar', [
          m('span.ExtAdmin-meta', '已选商品读取失败。'),
          button('重试', () => this.hydrate(state, ids)),
        ]) : null,
        ids.length ? m('ol.ExtAdmin-list', ids.map((id, index) => {
          const product = state.products.get(id);
          const name = product?.name ?? `商品 #${id}`;
          const reason = issue?.id === id ? issue.message
            : product || (!state.hydrating && !state.hydrationFailed) ? bundleItemReason(product, item.settlement) : '';
          return m('li.ExtAdmin-row[tabindex=-1]', { key: id, id: `ExtShop-bundle-item-${id}` }, [
            m('.ExtShop-bundleItemLabel', [
              m('strong', name),
              product?.typeLabel ? m('p.ExtAdmin-meta', product.typeLabel) : null,
              reason ? m('p.ExtCommunity-error', { role: issue?.id === id ? 'alert' : undefined }, reason) : null,
            ]),
            m('.ExtAdmin-toolbar.ExtShop-bundleActions', [
              bundleItemAction('fa-chevron-up', `上移 ${name}`, () => move(index, -1), index === 0),
              bundleItemAction('fa-chevron-down', `下移 ${name}`, () => move(index, 1), index === ids.length - 1),
              bundleItemAction('fa-times', `移除 ${name}`, () => changeIds(ids.filter(value => value !== id))),
            ]),
          ]);
        })) : null,
        issue && !issue.id ? m('p.ExtCommunity-error[role=alert]', issue.message) : null,
        ids.length ? m('p.ExtAdmin-meta', receiver(item.settlement) ? `收款账号 #${receiver(item.settlement)}` : '由系统收取') : null,
        state.picking ? m('div#ExtShop-bundle-picker.ExtShop-bundlePicker.ExtAdmin-panel.ExtAdmin-stack', [
          field('搜索商品名称', state.query, value => {
            state.query = value;
            state.list = null;
            clearTimeout(state.timer);
            state.timer = setTimeout(() => this.search(state), 220);
          }, {
            type: 'search', maxlength: 100,
            onkeydown: event => {
              if (event.key !== 'Enter' || event.isComposing) return;
              event.preventDefault();
              this.search(state);
            },
          }),
          !list || list.busy ? m('p[role=status].ExtAdmin-meta', '正在查找商品…') : null,
          list?.items?.length ? m('ul.ExtAdmin-list', list.items.map(product => {
            const selected = ids.includes(product.id);
            const reason = product.id === item.id ? '当前商品无法加入自身。'
              : bundleItemReason(product, ids.length ? item.settlement : product.settlement);
            return m('li.ExtAdmin-row', { key: product.id }, [
              m('.ExtShop-bundleItemLabel', [
                m('strong', product.name ?? `商品 #${product.id}`),
                m('p.ExtAdmin-meta', [product.typeLabel || product.typeKey, reason ? ` · ${reason}` : '']),
              ]),
              button(selected ? '已选' : '添加', event => add(product, event), selected || !!reason || ids.length >= limit),
            ]);
          })) : (!list?.busy && !list?.failure && list?.items ? m('p.ExtAdmin-meta', '没有匹配的商品。') : null),
          list?.failure ? m('.ExtAdmin-toolbar', [
            m('span.ExtAdmin-meta', '商品读取失败。'), button('重试', () => this.loadPage(state, list, null, true)),
          ]) : null,
          list?.nextCursor && !list.failure
            ? button('加载更多商品', () => this.loadPage(state, list, list.nextCursor), list.busy) : null,
        ]) : null,
      ]);
    },
  };

  function configEditor(type, item, state) {
    const { config } = item;
    const renderer = styleRenderer(type?.typeKey);
    if (renderer) return m('div', m(StyleOptions, { key: renderer + state.styleEditorKey, item, renderer,
      saved: state.saved, preferredTarget: state.showcaseTarget }));
    if (type?.typeKey === bundleType) {
      return m('div', m(BundleOptions, { key: state.styleEditorKey, item, editor: state, limit: bundleLimit(type) }));
    }
    if (!invitationV1(type)) {
      return schemaFields(type?.configSchema, config);
    }

    const days = type.configSchema.properties.validDays;
    const currency = state.currencies.get(config.currencyId);
    const choices = [['', '不发放奖励'], ...state.activeCurrencies.map(item => [item.id, currencyLabel(item)])];
    if (config.currencyId && !currency?.enabled) {
      choices.push([config.currencyId, currency ? currencyLabel(currency) : '原奖励币种不可用']);
    }
    return [
      field(days.title, config.validDays, value => {
        if (value === '') delete config.validDays;
        else config.validDays = Number(value);
      }, { type: 'number', min: days.minimum, max: days.maximum, placeholder: String(days.default) }),
      m('.ExtAdmin-toolbar.ExtShop-priceFields', [
        select('奖励币种', config.currencyId ?? '', choices, value => {
          if (value) config.currencyId = value;
          else {
            delete config.currencyId;
            state.rewardAmounts = {};
          }
          state.rewardError = null;
        }),
        currency ? rewardFields.map(([name, label]) => field(label, state.rewardAmounts[name], value => {
          state.rewardAmounts[name] = value;
          state.rewardError = null;
        }, { inputmode: currency.scale ? 'decimal' : 'numeric', maxlength: 28, placeholder: '0' })) : null,
      ]),
      state.rewardError ? m('small.ExtCommunity-error[role=alert]', state.rewardError) : null,
    ];
  }

  function newPriceRow(state) {
    const used = new Set(state.priceRows.map(row => row.currencyId));
    const remaining = state.activeCurrencies.filter(currency => !used.has(currency.id));
    state.priceRows.push({ currencyId: remaining.length === 1 ? remaining[0].id : '', amount: '', localId: ++state.priceSequence });
  }

  function priceEditor(state) {
    const remove = row => {
      state.priceRows = state.priceRows.filter(item => item !== row);
      state.priceErrors.delete(row.localId);
      if (!state.priceRows.length) state.paid = false;
    };
    return m('section.ExtAdmin-stack', [
      m('.ExtAdmin-heading', [
        select('价格', state.paid ? 'paid' : 'free', [['free', '免费'], ['paid', '付费']], value => {
          state.paid = value === 'paid';
          if (state.paid && !state.priceRows.length) newPriceRow(state);
        }),
        state.paid && state.priceRows.length < Math.min(16, state.activeCurrencies.length)
          ? button('添加另一币种', () => newPriceRow(state)) : null,
      ]),
      state.paid ? m('ul.ExtAdmin-list', state.priceRows.map(row => {
        const currency = state.currencies.get(row.currencyId);
        const used = new Set(state.priceRows.filter(item => item !== row).map(item => item.currencyId));
        const choices = state.activeCurrencies.filter(currency => !used.has(currency.id) || currency.id === row.currencyId);
        if (currency && !currency.enabled) choices.unshift(currency);
        const options = [['', '选择币种'], ...choices.map(currency => [currency.id, currencyLabel(currency)])];
        if (row.currencyId && !currency) options.push([row.currencyId, '当前币种不可用']);
        return m('li.ExtShop-priceRow.ExtAdmin-stack', { key: row.localId }, [
          m('.ExtAdmin-toolbar.ExtShop-priceFields', [
            select('币种', row.currencyId, options, value => {
              row.currencyId = value;
              state.priceErrors.delete(row.localId);
            }),
            field('金额', row.amount, value => {
              row.amount = value;
              state.priceErrors.delete(row.localId);
            }, { inputmode: currency?.scale ? 'decimal' : 'numeric', required: true, maxlength: 28,
              'aria-invalid': state.priceErrors.has(row.localId) ? 'true' : undefined }),
            button('移除价格', () => remove(row)),
          ]),
          state.priceErrors.has(row.localId) ? m('small.ExtCommunity-error[role=alert]', state.priceErrors.get(row.localId)) : null,
        ]);
      })) : null,
    ]);
  }

  function productEditor(state) {
    const item = state.record;
    const type = state.types.find(t => key(t) === key(item));
    const types = [['', '选择商品类型'], ...state.types.filter(t => t.typeKey !== 'entitlement.access' || item.typeKey === t.typeKey)
      .map(t => [key(t), t.label])];
    if (!type && item.typeKey) types.unshift([key(item), `不可用 · ${item.typeKey}`]);
    const renderer = styleRenderer(type?.typeKey);
    const limited = item.config.days !== 0 && item.config.days !== undefined;
    const itemCount = item.config.productIds?.length ?? 0;
    const ready = !!type && (!renderer || !!item.config.styleVersionId)
      && (item.typeKey !== bundleType || (itemCount >= 2 && itemCount <= bundleLimit(type)));
    const savedStatus = state.saved.status;
    const updating = savedStatus === 'active' && renderer && item.config.styleVersionId !== state.saved.config.styleVersionId;
    const limit = (label, name) => field(label, item[name], value => { item[name] = value === '' ? null : Number(value); },
      { type: 'number', min: 1, max: 2147483647, oninvalid: event => { event.target.closest('details').open = true; } });
    const close = () => {
      storeRecovery(state);
      state.record = null;
      state.error = state.errorCode = '';
    };
    const submit = (label, status, disabled = false, primary = false) =>
      m('button.Button[type=submit]', { className: primary ? 'Button--primary' : '', value: status, disabled }, label);
    const submitForm = event => {
      event.preventDefault();
      const status = event.submitter?.value;
      if (type && status && (status !== 'active' || ready)) work(state, () => saveProduct(state, status));
    };
    const reload = () => work(state, async () => {
      const { data } = await api(`${productsPath}/${item.id}`);
      storeRecovery(state);
      editProduct(state, data);
    });
    const draftRevision = state.recovery?.item.revision;
    const recoveryConflict = draftRevision !== item.revision;
    const incompatibleRecovery = state.recovery?.item.typeKey && !state.types.some(current => key(current) === key(state.recovery.item));
    const priceSummary = state.paid ? state.priceRows.map(row => {
      const currency = state.currencies.get(row.currencyId);
      return row.amount && currency ? `${row.amount} ${currency.name}` : '';
    }).filter(Boolean).join('／') : '免费';
    return [
      m('.ExtAdmin-heading', [
        m('h2', item.id ? '编辑商品' : '新建商品'),
        m('.ExtAdmin-toolbar', [
          item.id ? m('.ExtAdmin-meta', statuses[savedStatus]) : null,
          button('返回列表', close, state.busy),
        ]),
      ]),
      feedback(state),
      state.errorCode === 'revision_conflict' && item.id ? button('载入最新商品', reload, state.busy) : null,
      state.recovery ? m('.ExtAdmin-panel.ExtAdmin-toolbar', [
        m('span', recoveryConflict ? '当前显示其他位置保存的新版。使用暂存表单会替换当前输入，提交前可重新核对。'
          : '本标签页有未保存的商品修改。'),
        button(recoveryConflict ? '使用暂存表单' : '恢复修改', () => restoreProduct(state), !!incompatibleRecovery || state.busy),
        button('丢弃暂存', () => { clearRecovery(item); state.recovery = null; }, state.busy),
      ]) : null,
      m('form.ExtAdmin-panel.ExtShop-productForm', {
        onsubmit: submitForm,
        onkeydown: event => {
          if (event.key === 'Enter' && !event.isComposing && event.target.matches('input')) event.preventDefault();
        },
      }, m('fieldset.ExtAdmin-stack', { disabled: state.busy }, [
        select('商品类型', item.typeKey ? key(item) : '', types, value => {
          const chosen = state.types.find(t => key(t) === value);
          if (chosen === type) return;
          const config = chosen?.typeKey === bundleType ? { productIds: [] } : {};
          Object.assign(item, { typeKey: chosen?.typeKey ?? '', typeVersion: chosen?.typeVersion ?? null, config, refundable: false });
          state.bundleError = null;
          state.rewardAmounts = {};
          state.rewardError = null;
          delete item.styleDraftId;
        }),
        configEditor(type, item, state),
        field('商品名', item.name, value => { item.name = value; }, { required: true, maxlength: 200 }),
        m('label.ExtCommunity-field', ['说明', m('textarea.FormControl', { rows: 2, maxlength: 10000,
          value: item.description, oninput: event => { item.description = event.target.value; } })]),
        priceEditor(state),
        renderer ? m('.ExtAdmin-toolbar.ExtShop-priceFields', [
          select('使用期限', limited ? 'limited' : 'permanent', [['permanent', '永久'], ['limited', '限期']],
            value => { item.config.days = value === 'permanent' ? 0 : 30; }),
          limited ? field('有效天数', item.config.days,
            value => { item.config.days = value === '' ? null : Number(value); }, { type: 'number', min: 1, max: 3650, required: true }) : null,
        ]) : null,
        m('details.ExtAdmin-panel', [
          m('summary', '限购、退款与销售操作'),
          m('.ExtAdmin-stack', [
            m('.ExtAdmin-toolbar', [limit('总限量（留空不限）', 'supplyLimit'), limit('每人限购（留空不限）', 'perBuyerLimit')]),
            type?.refundable ? toggle('允许退款', item.refundable, value => { item.refundable = value; }) : null,
            item.id ? m('.ExtAdmin-toolbar', [
              savedStatus === 'active' ? button('暂停销售', () => work(state, () => saveProduct(state, 'paused', true))) : null,
              savedStatus !== 'archived' ? button('归档商品', () => work(state, () => saveProduct(state, 'archived', true))) : null,
            ]) : null,
          ]),
        ]),
        m('.ExtShop-listingSummary', [
          priceSummary ? m('span', priceSummary) : null,
          renderer ? m('span', limited ? (item.config.days ? `${item.config.days} 天` : '填写有效天数') : '永久') : null,
          renderer && !item.config.styleVersionId ? m('span.ExtAdmin-meta', '发布或选择款式后即可上架。') : null,
        ]),
        m('.ExtAdmin-toolbar', [
          savedStatus !== 'active' ? submit(savedStatus === 'draft' ? '保存商品草稿' : '保存修改', savedStatus, !type) : null,
          submit(savedStatus === 'active' ? updating ? '更新在售版本' : '保存修改'
            : savedStatus === 'draft' ? '上架商品' : '重新上架', 'active', !ready, true),
        ]),
      ])),
    ];
  }

  const ProductAdmin = {
    oninit({ state }) {
      state.status = '';
      state.priceSequence = state.styleEditorKey = 0;
      state.beforeUnload = () => storeRecovery(state);
      addEventListener('beforeunload', state.beforeUnload);
      work(state, () => loadCatalog(state));
    },
    onbeforeupdate({ state, attrs }) {
      const target = attrs.showcaseRequest?.key ?? m.route.param('showcaseTemplate');
      const version = Number(attrs.showcaseRequest?.version ?? m.route.param('showcaseVersion'));
      const request = attrs.showcaseRequest?.request ?? m.route.param('showcaseRequest');
      if (!state.types || !target || !Number.isSafeInteger(version) || version < 1
        || state.prefillRequest === request) return;
      const type = state.types.find(type => type.typeKey === 'style.access');
      if (!type) return;
      state.prefillRequest = request;
      storeRecovery(state);
      editProduct(state, { ...blank(), typeKey: type.typeKey, typeVersion: type.typeVersion }, { key: target, version });
    },
    onremove({ state }) {
      removeEventListener('beforeunload', state.beforeUnload);
      storeRecovery(state);
    },
    view({ state }) {
      return m('section.ExtAdmin-page.ExtAdmin-stack', state.record ? productEditor(state) : [
        m('.ExtAdmin-heading', [m('h2', '商品'),
          button('新建商品', () => editProduct(state, blank()), state.busy || !state.types?.length, true)]),
        m('fieldset.ExtAdmin-toolbar', { disabled: state.busy || !state.types }, select('销售状态', state.status,
          [['', '全部商品'], ...Object.entries(statuses)], value => {
            if (state.status === value) return;
            state.status = value;
            state.products = state.cursor = null;
            state.notice = '';
            work(state, () => loadProducts(state));
          })),
        feedback(state),
        state.products?.length ? m('ul.ExtAdmin-list', state.products.map(product =>
          m('li.ExtAdmin-row', { key: product.id }, [
            m('div', [m('strong', product.name), m('p.ExtAdmin-meta', [
              `#${product.id} · ${state.types?.find(type => key(type) === key(product))?.label ?? product.typeKey} · `,
              product.prices.length ? `${product.prices.length} 种价格` : '免费领取',
            ])]),
            m('.ExtAdmin-toolbar', [
              m('.ExtAdmin-meta', statuses[product.status] ?? product.status),
              m('button.Button[type=button]', { 'aria-label': `编辑 ${product.name}`, disabled: state.busy || !state.types,
                onclick: () => work(state, async () => {
                  const { data } = await api(`${productsPath}/${product.id}`);
                  editProduct(state, data);
                }) }, '编辑'),
            ]),
          ]))) : null,
        state.products && !state.products.length && !state.busy ? m('p.ExtAdmin-meta', '没有符合条件的商品。') : null,
        state.cursor ? m('.ExtAdmin-toolbar', button('加载更多商品', () => work(state, () => loadProducts(state, state.cursor)), state.busy)) : null,
        (!state.products || !state.types) && state.error ? m('.ExtAdmin-toolbar', button('重试', () => work(state,
          () => state.types ? loadProducts(state) : loadCatalog(state)), state.busy)) : null,
      ]);
    },
  };

  const OrderAdmin = {
    oninit({ state }) { state.orderId = state.reason = ''; },
    view({ state }) {
      const order = state.order;
      const lookup = event => {
        event.preventDefault();
        work(state, async () => {
          const { data, meta } = await api(`/shop/orders/${encodeURIComponent(state.orderId)}`);
          state.order = data;
          state.currencies = meta?.currencies;
          state.reason = state.reasonError = '';
        });
      };
      const refund = event => {
        event.preventDefault();
        if (!window.confirm(`确认对订单 #${order.id} 全额退款？`)) return;
        work(state, async () => {
          state.reasonError = '';
          const { data } = await api(`/admin/shop/orders/${order.id}/refunds`, 'POST', { reason: state.reason }, {
            showError(error) {
              if (error.response?.errors?.[0]?.source?.pointer !== '/reason') return true;
              state.reasonError = '请检查退款理由。';
              return false;
            },
          });
          state.order = { ...order, status: 'refunded', refund: data };
          state.reason = '';
          notifySuccess('退款已完成。');
        });
      };
      const currency = state.currencies?.[order?.currencyId];
      return m('section.ExtAdmin-page.ExtAdmin-stack', [
        m('.ExtAdmin-heading', m('h2', '订单与退款')),
        m('form.ExtAdmin-panel', { onsubmit: lookup },
          m('fieldset.ExtAdmin-toolbar.ExtShop-orderLookup', { disabled: state.busy }, [
            field('订单 ID', state.orderId, value => {
              state.orderId = value;
              state.order = null;
              state.reason = state.error = state.errorCode = state.reasonError = '';
            }, { required: true, inputmode: 'numeric', pattern: positiveInteger }),
            m('button.Button.Button--primary[type=submit]', '查找订单'),
          ])),
        feedback(state),
        order ? m('section.ExtAdmin-panel.ExtAdmin-stack', [
          m('.ExtAdmin-heading', [m('h3', order.product.name), m('.ExtAdmin-meta', order.status === 'refunded' ? '已退款' : '已成交')]),
          m('p.ExtAdmin-meta', [
            `订单 #${order.id} · 数量 ${order.quantity} · 总额 `,
            currency ? `${formatAmount(order.totalAmount, currency.scale)} ${currency.name}`
              : order.currencyId ? `${order.totalAmount}（最小单位）` : '免费',
          ]),
          order.product.typeKey === bundleType && order.delivery?.items?.length
            ? m('ul.ExtAdmin-list', order.delivery.items.map(item => m('li.ExtAdmin-row', { key: item.itemNo }, [
              m('span', item.name), m('span.ExtAdmin-meta',
                item.state === 'already_owned' ? '购买时已拥有' : order.status === 'refunded' ? '本单权益已撤销' : '由本单发放'),
            ]))) : null,
          order.status !== 'refunded' ? m('form', { onsubmit: refund },
            m('fieldset.ExtAdmin-toolbar', { disabled: state.busy }, [
              field('退款理由', state.reason, value => {
                state.reason = value;
                state.reasonError = '';
              }, { required: true, maxlength: 1000, 'aria-invalid': state.reasonError ? 'true' : undefined,
                'aria-describedby': state.reasonError ? 'ExtShop-refund-reason-error' : undefined }),
              m('button.Button[type=submit]', { disabled: !state.reason.trim() }, '全额退款'),
            ]),
            state.reasonError ? m('p#ExtShop-refund-reason-error[role=alert].ExtCommunity-error', state.reasonError) : null,
          ) : null,
        ]) : null,
      ]);
    },
  };

  const invitationsPath = '/admin/invitations';
  const invitationStates = { available: '可使用', redeemed: '已使用', expired: '已过期', revoked: '已撤销' };
  const rewardStates = { none: '无奖励', waiting: '等待使用邀请码或确认邮箱', pending: '待发放', paid: '已到账', blocked: '发放失败', skipped: '已取消' };
  const rewardIssues = {
    invitee_deleted: '受邀人的账号已删除，无法发放奖励。',
    currency_not_found: '找不到奖励币种。',
    currency_unavailable: '奖励币种已停用，重新启用后可重试。',
    insufficient_funds: '发放奖励的账户余额不足，补足后可重试。',
    idempotency_conflict: '已有的发奖记录与本次奖励不一致，请核对钱包流水。',
    transaction_retry: '发放奖励时遇到冲突，请重试。',
    invalid_transfer: '奖励设置有误，暂无法发放。',
    amount_out_of_range: '奖励金额超出了允许范围。',
  };
  const requiresReview = new Set(['invitee_deleted', 'currency_not_found', 'idempotency_conflict', 'invalid_transfer', 'amount_out_of_range']);

  const InvitationAdmin = {
    oninit({ state }) {
      state.orderId = state.rewardStatus = '';
      work(state, () => this.open(state));
    },
    async open(state) {
      const [{ data }] = await Promise.all([api(`${invitationsPath}/settings`), this.load(state, {})]);
      state.signupMode = state.savedMode = data.signupMode;
    },
    async load(state, filters, cursor) {
      const query = new URLSearchParams(filters);
      if (cursor) query.set('cursor', cursor);
      const { data, meta } = await api(query.size ? `${invitationsPath}?${query}` : invitationsPath);
      state.invitations = cursor ? [...state.invitations, ...data] : data;
      state.filters = filters;
      state.cursor = meta.nextCursor;
    },
    view({ state }) {
      const applyFilters = event => {
        event.preventDefault();
        state.notice = '';
        work(state, () => this.load(state, {
          ...(state.orderId ? { orderId: state.orderId } : {}),
          ...(state.rewardStatus ? { rewardStatus: state.rewardStatus } : {}),
        }));
      };
      return m('section.ExtAdmin-page.ExtAdmin-stack', [
        m('.ExtAdmin-heading', m('h2', '邀请码')),
        feedback(state),
        state.signupMode === undefined ? (state.error
          ? m('.ExtAdmin-toolbar', button('重试', () => work(state, () => this.open(state)), state.busy)) : null) : [
          m('details.ExtAdmin-panel', [
            m('summary', '注册设置'),
            m('fieldset.ExtAdmin-toolbar', { disabled: state.busy }, [
              select('注册时的邀请码', state.signupMode, [['optional', '可选'], ['required', '必填']], mode => { state.signupMode = mode; }),
              button('保存注册设置', () => work(state, async () => {
                const { data } = await api(`${invitationsPath}/settings`, 'PUT', { signupMode: state.signupMode });
                state.signupMode = state.savedMode = data.signupMode;
                state.notice = '注册设置已保存。';
              }), state.signupMode === state.savedMode),
            ]),
          ]),
          m('form', { onsubmit: applyFilters }, m('fieldset.ExtAdmin-toolbar', { disabled: state.busy }, [
            field('订单 ID', state.orderId, value => { state.orderId = value; }, { inputmode: 'numeric', pattern: positiveInteger }),
            select('奖励状态', state.rewardStatus, [['', '全部'], ...Object.entries(rewardStates)], value => { state.rewardStatus = value; }),
            m('button.Button[type=submit]', '查询邀请码'),
          ])),
          state.invitations.length ? m('ul.ExtAdmin-list', state.invitations.map(invitation => m('li.ExtAdmin-row', { key: invitation.id }, [
            m('div', [
              m('strong', `邀请码 #${invitation.id}`),
              m('p.ExtAdmin-meta', [
                `订单 #${invitation.orderId} · ${invitationStates[invitation.status] ?? '状态未知'} · `,
                rewardStates[invitation.rewardStatus] ?? '奖励状态未知',
              ]),
              invitation.inviterId ? m('p.ExtAdmin-meta', `购买者 #${invitation.inviterId}${invitation.inviteeId ? ` · 受邀人 #${invitation.inviteeId}` : ''}`) : null,
              invitation.lastError ? m('p.ExtCommunity-error', Object.hasOwn(rewardIssues, invitation.lastError)
                ? rewardIssues[invitation.lastError] : '暂时无法发放奖励，请检查币种和发奖记录。') : null,
            ]),
            invitation.rewardStatus === 'blocked' && !requiresReview.has(invitation.lastError) ? button('重试发奖', () => work(state, async () => {
              const { data } = await api(`${invitationsPath}/${invitation.id}/reward-retries`, 'POST', {});
              Object.assign(invitation, { lastError: null }, data);
              if (state.filters.rewardStatus && invitation.rewardStatus !== state.filters.rewardStatus) {
                state.invitations = state.invitations.filter(item => item.id !== invitation.id);
              }
              state.notice = '发奖状态已更新。';
            }), state.busy) : null,
          ]))) : m('p.ExtAdmin-meta', '没有符合条件的邀请码。'),
          state.cursor ? m('.ExtAdmin-toolbar', button('加载更多邀请码',
            () => work(state, () => this.load(state, state.filters, state.cursor)), state.busy)) : null,
        ],
      ]);
    },
  };

  app.initializers.add('local-ext-invitations-admin', () => {
    app.registry.registerPermission({ icon: 'fas fa-ticket-alt', label: '管理商城邀请码', permission: 'local-ext.invitations.manage' }, 'moderate', -25);
  });

  tab('admin', 'shop', '商品', ProductAdmin);
  tab('admin', 'shop-orders', '订单与退款', OrderAdmin);
  tab('admin', 'shop-invitations', '邀请码', InvitationAdmin);
})();
module.exports = {};
