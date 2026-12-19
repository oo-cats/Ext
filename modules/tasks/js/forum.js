(() => {
  'use strict';
  const { api, button, createPagedList, formatAmount, notifyError, notifySuccess } = window.ExtCommunity;
  const reg = flarum.reg;
  const core = name => reg.get('core', name);
  const quiet = { showError: () => false };
  const viewerId = () => app.session.user?.id() ?? null;
  const availabilityLabels = { open: '进行中', upcoming: '即将开始', closed: '已结束', disabled: '已暂停' };
  const periodLabels = { day: '每日', week: '每周', month: '每月', lifetime: '一次性' };
  const messages = {
    authentication_required: '请登录后继续。',
    permission_denied: '你没有查看此内容的权限。',
    definition_not_found: '这项内容当前无法查看。',
    period_changed: '任务周期已变更，请选择当前可用的周期。',
    definition_changed: '任务规则已更新，请查看最新状态。',
    participation_required: '请先接取任务。',
    task_unavailable: '当前周期不可操作。',
    criteria_unmet: '任务条件尚未达成。',
    criteria_unknown: '暂无法核验进度，请稍后重试。',
    history_coverage_unverified: '该周期缺少历史证据，暂无法核验进度。',
    claim_expired: '该周期的领奖期限已过。',
    currency_unavailable: '奖励币种暂不可用，请在期限内重试。',
    insufficient_funds: '奖励暂无法发放，请在期限内重试。',
    invalid_field: '请核对所选周期。周任务从周一开始，月任务从每月一日开始。',
  };
  const code = error => error?.response?.errors?.[0]?.code;
  const errorText = error => messages[code(error)] ?? '操作未完成，请重试。';
  const unknownResult = error => !code(error) || error?.status >= 500;
  const staleTask = error => ['period_changed', 'definition_changed', 'task_unavailable', 'criteria_unmet',
    'claim_expired', 'definition_not_found', 'permission_denied'].includes(code(error));
  const login = () => app.modal.show(() => reg.asyncModuleImport('flarum/forum/components/LogInModal'));
  const route = (name, params) => app.route('ext.activities' + name, params);
  const taskUrl = (id, periodKey, origin) => route('.task', {
    id, ...(periodKey ? { periodKey } : {}), ...origin,
  });
  const groupParam = () => {
    const key = m.route.param('groupKey');
    return typeof key === 'string' && /^[a-z][a-z0-9_.-]{0,79}$/.test(key) ? key : null;
  };
  const taskFilters = (availability, groupKey) => ({
    ...(availability && availability !== 'open' ? { availability } : {}), ...(groupKey ? { groupKey } : {}),
  });
  const availabilityParam = () => ['upcoming', 'closed'].includes(m.route.param('availability')) ? m.route.param('availability') : 'open';
  const taskOrigin = history => ({ ...taskFilters(availabilityParam(), groupParam()), ...(history ? { from: 'history' } : {}) });
  const achievementUrl = (id, filters = {}) => route('.achievement', { id, ...filters });
  const link = (text, href, attrs = {}) => m(core('common/components/Link'), { href, ...attrs }, text);
  const actionLink = (text, href, primary = false) => link(text, href, { className: 'Button' + (primary ? ' Button--primary' : '') });
  const current = state => !state.removed && state.viewer === viewerId();
  const remove = ({ state }) => { state.removed = true; };
  const redraw = state => { if (current(state)) m.redraw(); };
  const query = (path, params) => {
    const suffix = new URLSearchParams(params).toString();
    return suffix ? path + '?' + suffix : path;
  };
  const formatters = new Map();
  const time = (value, timeZone) => {
    if (!value) return null;
    if (!formatters.has(timeZone)) {
      formatters.set(timeZone, new Intl.DateTimeFormat('zh-CN', { dateStyle: 'medium', timeStyle: 'short', timeZone }));
    }
    return m('time', { datetime: value }, formatters.get(timeZone).format(new Date(value)));
  };
  const rewardText = (rewards, currencies) => rewards.map(reward => {
    const unit = currencies?.[reward.currencyId];
    return unit ? formatAmount(reward.amount, unit.scale) + ' ' + unit.name : reward.label ?? '奖励';
  }).join(' · ');
  const expired = task => task.claimClosed;
  const ready = task => task.viewer?.completion && !task.viewer.claim && task.rewards.length > 0 && !expired(task);
  const canJoin = task => task.viewer && task.availability === 'open' && task.participation === 'opt_in' && !task.viewer.participation
    && (!task.selectedPeriodKey || task.selectedPeriodKey === task.currentPeriodKey);
  const groupLabel = key => {
    const names = app.forum.attribute('extAchievementGroupNames') ?? {};
    return Object.hasOwn(names, key) ? names[key] : key === 'general' ? '通用' : key;
  };
  const taskGroupLabel = key => {
    const names = app.forum.attribute('extTaskGroupNames') ?? {};
    return Object.hasOwn(names, key) ? names[key] : key === 'general' ? '常规任务' : key;
  };
  const status = (text, accent = false) => m('span.ExtActivity-status', { className: accent ? 'is-active' : undefined }, text);

  function rewardLinks(rewards, currencies, history = false) {
    const links = [];
    const payments = new Set();
    const products = rewards.filter(entry => (entry.receipt ?? entry).productId);
    for (const entry of rewards) {
      const reward = entry.receipt ?? entry;
      if (reward.transactionId && !payments.has(reward.transactionId)) {
        payments.add(reward.transactionId);
        const amount = rewardText([reward], currencies);
        const description = '查看流水 #' + reward.transactionId;
        links.push(link(history ? amount : description, app.route('ext.wallet', { transactionId: reward.transactionId }),
          { 'aria-label': amount + ' · ' + description }));
      } else if (reward.productId) {
        const label = products.length > 1 ? reward.label : '查看背包';
        links.push(link(label, app.route('ext.shop.backpack', { username: app.session.user.slug(), item: reward.entitlementId })));
      }
    }
    return links.length ? m('.ExtActivity-actions.ExtActivity-receipts', links) : null;
  }

  function taskState(task) {
    if (task.viewer?.claim) return '已领取';
    if (ready(task)) return '待领奖';
    if (task.viewer?.completion) return expired(task) && task.rewards.length ? '已达成 · 领奖已截止' : '已达成';
    if (task.selectedPeriodKey && task.selectedPeriodKey !== task.currentPeriodKey) return '该周期已结束';
    if (task.availability !== 'open') return availabilityLabels[task.availability];
    if (task.viewer?.participation) return '已接取';
    return task.participation === 'opt_in' ? '需接取' : availabilityLabels.open;
  }

  function awardState(item, viewer) {
    if (!viewer) return null;
    if (item.award?.status === 'awarded') return status('已获得', true);
    return status(item.award?.status === 'revoked' ? '已撤销' : '未获得');
  }

  const awardReward = item => item.award?.status === 'awarded' && ({
    pending: '奖励处理中', paid: '奖励已发放', blocked: '奖励待处理', paused: '奖励待处理',
  })[item.award.rewardStatus];

  function choices(label, entries, className) {
    return m('nav.ExtActivity-nav', { 'aria-label': label, className }, entries.map(([text, url, active]) => link(text, url, {
      className: 'Button', 'aria-current': active ? 'page' : undefined,
    })));
  }

  function collection(state, path, params = {}) {
    const list = createPagedList(cursor => api(query(path, {
      ...params, ...(cursor === null ? {} : { cursor }),
      ...(cursor === null && list === state.tasks && state.pending ? { includePending: '1' } : {}),
    }), 'GET', undefined, quiet), () => current(state));
    return Object.assign(list, { path, params, currencies: {} });
  }

  async function loadCollection(state, list, cursor = null, retry = false) {
    const firstPage = (retry ? list.failure?.cursor : cursor) === null;
    const response = await (retry ? list.retry() : list.load(cursor));
    if (response && current(state)) {
      const { meta = {} } = response;
      list.meta = meta;
      if (firstPage) list.currencies = {};
      Object.assign(list.currencies, meta.currencies);
      if (list.path === '/achievements' && meta.groupKey) list.params.groupKey = meta.groupKey;
      if (firstPage && list === state.tasks && state.pending) {
        const pending = meta.pendingClaims;
        state.pending.replace(pending?.data ?? [], pending?.nextCursor ?? null);
        state.pending.currencies = { ...meta.currencies };
      }
    }
    redraw(state);
  }

  function collectionFeedback(state, list, empty) {
    return [
      list.busy ? m('p.ExtActivity-note[role=status]', '正在加载…') : null,
      list.failure ? m('.ExtActivity-feedback', [
        m('p[role=alert]', errorText(list.failure.error)), button('重试', () => loadCollection(state, list, null, true)),
      ]) : null,
      !list.busy && !list.failure && list.items?.length === 0 ? empty : null,
    ];
  }

  const more = (state, list) => list.nextCursor && !list.failure
    ? button('加载更多', () => loadCollection(state, list, list.nextCursor), list.busy) : null;

  const listOperation = (state, id, period) => {
    const key = id + ':' + period;
    if (!state.actions.has(key)) state.actions.set(key, {});
    return state.actions.get(key);
  };

  const snapshot = list => list && { items: list.items, cursor: list.nextCursor, meta: list.meta, currencies: list.currencies };
  function restoreList(list, saved) {
    list.replace(saved.items, saved.cursor);
    list.meta = saved.meta;
    list.currencies = saved.currencies;
  }

  let taskReturn;
  function taskLink(state, item, kind) {
    const origin = taskOrigin(kind === 'history');
    const id = item.taskId ?? item.id;
    const row = kind + '-' + item.id;
    return link(item.title, taskUrl(id, item.periodKey, origin), {
      className: kind === 'history' ? undefined : 'ExtActivity-name', 'data-task-row': row,
      onclick: event => {
        if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        taskReturn = null;
        const list = state.history || state.tasks;
        if (!list?.items || list.failure || (state.actions && [...state.actions.values()].some(op => op.busy))) return;
        taskReturn = { owner: app.session.user, origin: JSON.stringify(origin), id, row, scroll: window.scrollY,
          claim: kind === 'history' ? item.id : item.viewer?.claim?.id,
          period: item.periodKey ?? item.viewer?.periodKey, list: snapshot(list), pending: snapshot(state.pending),
          claimedInList: state.claimedInList };
      },
    });
  }

  function pendingRows(state, list) {
    return m('ul.ExtActivity-rows', (list.items ?? []).map(item => {
      const operation = listOperation(state, item.taskId, item.periodKey);
      return m('li.ExtActivity-row', { key: item.id }, [
        m('.ExtActivity-summary', [
          taskLink(state, item, 'pending'),
          m('.ExtActivity-meta', [
            m('span', item.periodKey === 'lifetime' ? periodLabels.lifetime : item.periodKey.split(':')[1]),
            item.claimUntil ? m('span', ['领奖截止 ', time(item.claimUntil, item.timeZone)]) : null,
          ]),
          m('.ExtActivity-reward', rewardText(item.rewards, list.currencies)),
          operation.batchError && m('small.ExtActivity-claimError', operation.batchError),
        ]),
        operation.done ? status('已领取') : claimButton(state, item, operation, !!state.batch || list.busy),
      ]);
    }));
  }

  function claimButton(state, item, operation, disabled = false) {
    const label = operation.verify ? '核对领取' : operation.busy ? '领取中…' : operation.failed ? '重试领取' : '领取奖励';
    return button(label, () => actFromList(state, item, 'claims', operation), disabled || operation.busy, true);
  }

  // A lost response can mean the payment succeeded. Verify the same period before offering a retry.
  async function claimFromList(state, operation, id, body) {
    if (!operation.verify) {
      try {
        return await api('/tasks/' + id + '/claims', 'POST', body, quiet);
      } catch (error) {
        if (!current(state) || !unknownResult(error)) throw error;
        operation.verify = true;
      }
    }
    const { data } = await api(query('/tasks/' + id, { periodKey: body.periodKey }), 'GET', undefined, quiet);
    if (data.viewer?.claim) return { data: data.viewer.claim };
    operation.expired = expired(data);
    operation.verify = !ready(data);
    return null;
  }

  async function claimVisible(state) {
    const list = state.pending;
    if (!current(state) || list.busy || state.batch || state.claimsBusy || !list.items?.length) return;
    const items = list.items;
    const remaining = [];
    let expiredCount = 0;
    const batch = state.batch = { completed: 0, total: items.length };
    taskReturn = treeReturn = null;
    try {
      while (batch.completed < items.length) {
        const selected = items.slice(batch.completed, batch.completed + 20);
        const { data } = await api('/tasks/claims', 'POST', { completionIds: selected.map(item => item.id) }, quiet);
        if (!current(state)) return;
        for (const [index, item] of selected.entries()) {
          const result = data[index];
          if (result?.id !== item.id || !(result.claimId || result.error)) throw new Error('Invalid claim result');
          const operation = listOperation(state, item.taskId, item.periodKey);
          if (result.claimId) operation.done = true;
          else if (result.error === 'claim_expired' || result.error === 'completion_not_found') expiredCount++;
          else {
            operation.failed = true;
            operation.verify = false;
            operation.batchError = messages[result.error] ?? '暂未领取，请重试。';
            remaining.push(item);
          }
          batch.completed++;
        }
        redraw(state);
      }
      list.replace(remaining);
      if (remaining.length) notifyError(remaining.length + ' 项未领取，请查看对应原因。');
      else if (expiredCount) notifyError('部分奖励已失效，已更新待领列表。');
      else notifySuccess('已领取 ' + items.length + ' 项奖励。');
      if (!remaining.length && list.nextCursor) await loadCollection(state, list, list.nextCursor);
    } catch (error) {
      if (!current(state)) return;
      list.replace(remaining.concat(items.slice(batch.completed)));
      notifyError(unknownResult(error) ? '部分领取结果未确认，可安全重试。' : errorText(error));
    } finally {
      state.batch = null;
      redraw(state);
    }
  }

  async function actFromList(state, item, action, operation) {
    if (operation.busy || state.batch || !current(state)) return;
    operation.busy = true;
    operation.batchError = null;
    operation.failed = false;
    operation.expired = false;
    if (action === 'claims') state.claimsBusy = (state.claimsBusy ?? 0) + 1;
    const id = item.taskId ?? item.id;
    const periodKey = item.periodKey ?? item.viewer.periodKey;
    try {
      const body = { periodKey, definitionRevision: item.definitionRevision };
      const result = action === 'claims' ? await claimFromList(state, operation, id, body)
        : await api('/tasks/' + id + '/' + action, 'POST', body, quiet);
      if (!current(state)) return;
      if (!result) {
        operation.failed = true;
        const reason = operation.expired ? messages.claim_expired : operation.verify ? '当前周期暂不可领取，请重新核对。' : '尚未领取，可重试。';
        notifyError(reason);
        if (operation.verify) await loadCollection(state, state.tasks ?? state.pending);
        return false;
      }
      const { data } = result;
      taskReturn = treeReturn = null;
      const task = state.tasks?.find(id);
      if (task?.viewer?.periodKey === periodKey) {
        task.viewer[action === 'participations' ? 'participation' : 'claim'] = data;
        if (action === 'claims') {
          task.viewer.progress = null;
          state.claimedInList = true;
        }
      }
      if (action === 'claims' && state.pending?.items) {
        const pending = state.pending;
        const remaining = pending.items.filter(row => row.taskId !== id || row.periodKey !== periodKey);
        pending.replace(remaining);
        if (!remaining.length && pending.nextCursor) loadCollection(state, pending, pending.nextCursor);
      }
      notifySuccess(action === 'participations' ? '已接取任务。' : '已领取奖励。');
    } catch (error) {
      if (!current(state)) return;
      operation.failed = true;
      const reason = operation.verify && unknownResult(error) ? '暂时无法核对领取结果，请重试核对。' : errorText(error);
      if (action === 'claims' && staleTask(error)) operation.verify = true;
      notifyError(reason);
      if (staleTask(error)) {
        await loadCollection(state, state.tasks ?? state.pending);
      }
    } finally {
      operation.busy = false;
      if (action === 'claims') state.claimsBusy--;
      redraw(state);
    }
  }

  function taskRow(task, state) {
    const operation = task.viewer ? listOperation(state, task.id, task.viewer.periodKey) : {};
    const progress = task.viewer?.progress;
    return m('li.ExtActivity-row.ExtTask-row', { key: task.id }, [
      m('.ExtActivity-summary', [
        m('.ExtActivity-itemHeading', [
          m('h3', taskLink(state, task, 'task')),
          status(taskState(task), !!ready(task)),
        ]),
        m('.ExtActivity-meta', [
          m('span', periodLabels[task.period]),
          progress && Number(progress.target) > 0 ? m('strong.ExtTask-count', [
            progress.current + ' / ' + progress.target + ' ' + progress.unit,
          ]) : null,
          task.availability === 'upcoming' && task.startsAt ? m('span', ['开放于 ', time(task.startsAt, task.timeZone)]) : null,
          task.availability !== 'upcoming' && task.endsAt ? m('span', ['活动结束 ', time(task.endsAt, task.timeZone)]) : null,
          ready(task) && task.claimUntil ? m('span', ['领奖截止 ', time(task.claimUntil, task.timeZone)]) : null,
        ]),
        task.conditionSummary || task.description ? m('p.ExtActivity-preview', task.conditionSummary || task.description) : null,
        task.rewards.length ? m('.ExtActivity-reward', rewardText(task.rewards, state.tasks.currencies)) : null,
      ]),
      canJoin(task) ? button(operation.busy ? '接取中…' : '接取任务', () => actFromList(state, task, 'participations', operation), operation.busy, true)
        : ready(task) && !state.pending?.items?.some(item => item.taskId === task.id && item.periodKey === task.viewer.periodKey)
          ? claimButton(state, task, operation) : null,
    ]);
  }

  function taskRows(state, items) {
    if (!state.claimedInList) return items.map(task => taskRow(task, state));
    const active = [], claimed = [];
    for (const item of items) (item.viewer?.claim ? claimed : active).push(taskRow(item, state));
    return active.concat(claimed);
  }

  function taskGroups(state) {
    const rows = new Map();
    for (const task of state.tasks.items ?? []) {
      const key = task.display?.groupKey ?? 'general';
      if (!rows.has(key)) rows.set(key, []);
      rows.get(key).push(task);
    }
    const groups = state.tasks.meta?.groups ?? [...rows.keys()].map(key => ({ key }));
    return groups.map(({ key, hasMore }) => m('section.ExtTask-group', { key }, [
      m('.ExtActivity-itemHeading', [
        m('h2', taskGroupLabel(key)),
        hasMore ? link('查看全部', route('', taskFilters(state.availability, key)), {
          className: 'Button Button--text', 'aria-label': '查看全部' + taskGroupLabel(key),
        }) : null,
      ]),
      m('ul.ExtActivity-rows', taskRows(state, rows.get(key) ?? [])),
    ]));
  }

  window.ExtCommunity.PendingClaims = {
    oninit({ state }) {
      state.viewer = viewerId();
      state.actions = new Map();
      state.pending = collection(state, '/tasks/pending-claims');
      loadCollection(state, state.pending);
    },
    onremove: remove,
    view({ state }) {
      if (!current(state)) return null;
      const list = state.pending;
      const batch = state.batch;
      const bulk = list.items?.length > 1 && button(batch ? '领取中 ' + batch.completed + ' / ' + batch.total
        : '领取这 ' + list.items.length + ' 项', () => claimVisible(state), !!batch || !!state.claimsBusy || list.busy, true);
      return m('section.ExtActivity-section', [
        ...(bulk ? [m('.ExtActivity-actions.ExtActivity-bulk', bulk)] : []),
        pendingRows(state, list),
        !batch && collectionFeedback(state, list, m('p.ExtActivity-note', '暂无待领取的奖励。')),
        !batch && !state.claimsBusy && more(state, list),
      ]);
    },
  };

  const Tasks = {
    oninit({ state }) {
      state.viewer = viewerId();
      const history = m.route.param('view') === 'history' && !!state.viewer;
      const saved = taskReturn;
      taskReturn = null;
      if (saved && saved.owner === app.session.user && saved.origin === JSON.stringify(taskOrigin(history))) state.restore = saved;
      state.groupKey = groupParam();
      state.availability = availabilityParam();
      if (history) {
        state.history = collection(state, '/tasks/claim-history');
        if (state.restore) restoreList(state.history, saved.list);
        else loadCollection(state, state.history);
        return;
      }
      state.actions = new Map();
      if (state.viewer) state.pending = collection(state, '/tasks/pending-claims', { limit: 3 });
      state.tasks = collection(state, '/tasks', {
        availability: state.availability, ...(state.groupKey ? { groupKey: state.groupKey } : { grouped: '1' }),
      });
      if (state.restore) {
        restoreList(state.tasks, saved.list);
        if (saved.pending?.items) restoreList(state.pending, saved.pending);
        state.claimedInList = saved.claimedInList;
      } else loadCollection(state, state.tasks);
    },
    oncreate({ state }) {
      if (!state.restore) return;
      const { row, scroll } = state.restore;
      state.restore = null;
      requestAnimationFrame(() => {
        if (!current(state)) return;
        const target = document.querySelector('.ExtActivity-body [data-task-row="' + row + '"]');
        if (!target) return document.querySelector('.ExtActivity-header h1')?.focus();
        window.scrollTo(0, scroll);
        target.focus({ preventScroll: true });
      });
    },
    onremove: remove,
    view({ state }) {
      const pending = state.pending;
      if (state.history) {
        const history = state.history;
        return m('section.ExtActivity-section', [
          m('.ExtActivity-itemHeading', [m('h2', '领奖记录'), link('返回任务', route('', taskFilters(state.availability, state.groupKey)))]),
          m('ul.ExtActivity-rows', (history.items ?? []).map(item => m('li.ExtActivity-row', { key: item.id }, [
            m('.ExtActivity-summary', [
              m('h3', taskLink(state, item, 'history')),
              m('.ExtActivity-meta', [time(item.claimedAt), item.periodKey !== 'lifetime' ? m('span', '周期起始 ' + item.periodKey.split(':')[1]) : null,
                m('span', '版本 ' + item.definitionRevision)]),
              item.rewards.some(r => r.productId) ? m('.ExtActivity-reward', rewardText(item.rewards.filter(r => r.productId), history.currencies)) : null,
            ]),
            rewardLinks(item.rewards, history.currencies, true),
          ]))),
          collectionFeedback(state, history, m('p.ExtActivity-note', '暂无领奖记录。')), more(state, history),
        ]);
      }
      return [
        pending?.items?.length || pending?.nextCursor || pending?.failure || pending?.busy ? m('section.ExtActivity-pending', [
          m('.ExtActivity-itemHeading', [
            m('h2', '待领奖'), pending.nextCursor ? link('查看全部', app.route('ext.todo')) : null,
          ]),
          pendingRows(state, pending),
          collectionFeedback(state, pending, null),
        ]) : null,
        m('.ExtActivity-itemHeading', [
          choices('任务状态', ['open', 'upcoming', 'closed'].map(key => [
            availabilityLabels[key], route('', taskFilters(key, state.groupKey)), state.availability === key,
          ])),
          state.viewer ? link('领奖记录', route('', { view: 'history', ...taskFilters(state.availability, state.groupKey) })) : null,
        ]),
        state.groupKey ? m('section.ExtTask-group', [
          m('.ExtActivity-itemHeading', [
            m('h2', taskGroupLabel(state.groupKey)),
            link('全部任务组', route('', taskFilters(state.availability)), { className: 'Button Button--text' }),
          ]),
          m('ul.ExtActivity-rows', taskRows(state, state.tasks.items ?? [])),
        ]) : m('.ExtTask-groups', taskGroups(state)),
        collectionFeedback(state, state.tasks, m('p.ExtActivity-note', '暂无' + availabilityLabels[state.availability] + '的任务。')),
        more(state, state.tasks),
      ];
    },
  };

  const achievementFilters = (groupKey, awardState) => ({ ...(groupKey ? { groupKey } : {}), ...(awardState ? { awardState } : {}) });
  const achievementIcon = item => m('i.fas.ExtActivity-icon', {
    className: 'fa-' + (item.display?.iconKey ?? 'medal'), 'aria-hidden': 'true',
  });
  const earned = item => item.award?.status === 'awarded';
  const wideTree = '(min-width: 768px)';
  let treeReturn;

  function achievementBranches(state) {
    const list = state.achievements;
    const items = list.items ?? [];
    const filter = state.awardState;
    if (state.branches?.items === items && state.branches.filter === filter && state.branches.cursor === list.nextCursor) {
      return state.branches;
    }

    const nodes = new Map(items.map(item => [item.id, { item, children: [] }]));
    const suggestions = [];
    for (const { item } of nodes.values()) {
      const obtained = earned(item);
      const parent = nodes.get(item.display?.parentId)?.item;
      if (suggestions.length < 2 && (filter === 'earned' || !obtained) && (!parent || earned(parent))) {
        suggestions.push(item);
      }
    }

    const roots = [];
    const waiting = [];
    for (const node of nodes.values()) {
      const parentId = node.item.display?.parentId;
      const parent = nodes.get(parentId);
      if (parent) parent.children.push(node);
      else (!filter && parentId && list.nextCursor ? waiting : roots).push(node);
    }
    return state.branches = { items, filter, cursor: list.nextCursor, roots, waiting, suggestions };
  }

  function achievementOverview(state, groupKey, filters, branches) {
    const { suggestions } = branches;
    return m('section.ExtAchievement-overview', [
      m('h2', groupLabel(groupKey ?? 'general')),
      suggestions.length ? m('ul.ExtAchievement-suggestions', suggestions.map(item =>
        m('li', { key: item.id }, achievementReference(item, filters, item.title, state)))) : null,
    ]);
  }

  function rememberTree(state, id) {
    const list = state.achievements;
    treeReturn = {
      owner: app.session.user, route: m.route.get(), group: list.meta?.groupKey, filter: state.awardState,
      collapsed: state.collapsed, scroll: window.scrollY, id, ...snapshot(list),
    };
  }

  function openAchievement(state, id) {
    if (state.detail?.id === id && !state.detail.loadError) return;
    if (state.detail) state.detail.removed = true;
    state.detail = { id, viewer: state.viewer, inline: true };
    loadDetail(state.detail, 'achievements');
  }

  function openAchievementLink(state, event, id, href, group) {
    if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    if (window.matchMedia(wideTree).matches && (!group || group === state.achievements.meta?.groupKey)) {
      const list = state.achievements;
      if (list.find(id)) {
        for (let item = list.find(id); item?.display?.parentId; item = list.find(item.display.parentId)) {
          state.collapsed.delete(item.display.parentId);
        }
      }
      openAchievement(state, id);
      return;
    }
    rememberTree(state, state.achievements.find(id) ? id : state.detail?.id);
    m.route.set(href);
  }

  function branchList(state, nodes, filters, depth = 0) {
    return m('ul.ExtAchievement-tree', { className: depth > 3 ? undefined : depth ? 'is-branch' : undefined },
      nodes.map(({ item, children }) => {
        const id = item.id;
        const expanded = !state.collapsed.has(id);
        const selected = state.detail?.id === id;
        const href = achievementUrl(id, filters);
        return m('li.ExtAchievement-node', { key: id }, [
          m('.ExtAchievement-row', { className: selected ? 'is-selected' : undefined }, [
            m('a.ExtAchievement-link.ExtActivity-name', {
              href, 'data-achievement-id': id, 'aria-current': selected ? 'true' : undefined,
              onclick: event => openAchievementLink(state, event, id, href),
            }, [achievementIcon(item), m('span.ExtAchievement-name', item.title), awardState(item, state.viewer)]),
            children.length ? m('button.Button.Button--icon.ExtAchievement-toggle', {
              type: 'button', 'aria-label': (expanded ? '收起 ' : '展开 ') + item.title, 'aria-expanded': String(expanded),
              onclick: () => expanded ? state.collapsed.add(id) : state.collapsed.delete(id),
            }, m('i.fas', { className: expanded ? 'fa-chevron-up' : 'fa-chevron-down', 'aria-hidden': 'true' })) : null,
          ]),
          children.length && expanded ? branchList(state, children, filters, depth + 1) : null,
        ]);
      }));
  }

  const Achievements = {
    oninit({ state }) {
      state.viewer = viewerId();
      const groupKey = m.route.param('groupKey');
      const filter = m.route.param('awardState');
      state.awardState = state.viewer && ['earned', 'unearned'].includes(filter) ? filter : '';
      const group = typeof groupKey === 'string' && /^[a-z][a-z0-9_.-]{0,79}$/.test(groupKey) ? { groupKey } : {};
      const back = treeReturn;
      treeReturn = null;
      const restore = back && back.owner === app.session.user && back.filter === state.awardState
        && (back.route === m.route.get() || group.groupKey === back.group) ? back : null;
      state.collapsed = restore?.collapsed ?? new Set();
      const list = collection(state, '/achievements', { ...achievementFilters(group.groupKey, state.awardState), limit: '50' });
      state.achievements = list;
      if (restore?.items) {
        state.restore = restore;
        if (restore.group) list.params.groupKey = restore.group;
        restoreList(list, restore);
      } else {
        loadCollection(state, list);
      }
    },
    oncreate({ state }) {
      if (!state.restore) return;
      const { scroll, id } = state.restore;
      state.restore = null;
      requestAnimationFrame(() => {
        if (!current(state)) return;
        window.scrollTo(0, scroll);
        if (id && /^\d+$/.test(id)) document.querySelector('.ExtAchievement-directory [data-achievement-id="' + id + '"]')
          ?.focus({ preventScroll: true });
      });
    },
    onremove(vnode) {
      if (vnode.state.detail) vnode.state.detail.removed = true;
      remove(vnode);
    },
    view({ state }) {
      const list = state.achievements;
      const { groupKey, groups = [], total, earned: earnedCount } = list.meta ?? {};
      const filters = achievementFilters(groupKey, state.awardState);
      const branches = achievementBranches(state);
      const { roots, waiting } = branches;
      return [
        m('.ExtActivity-filters', [
          state.viewer ? m('.ExtActivity-nav', { role: 'group', 'aria-label': '成就获得状态' }, [['', '全部'], ['earned', '已获得'], ['unearned', '未获得']]
            .map(([key, label]) => m('button.Button', {
              type: 'button', 'aria-pressed': String(state.awardState === key),
              onclick: () => {
                if (key !== state.awardState) m.route.set(route('.achievements', achievementFilters(groupKey ?? groupParam(), key)));
              },
            }, label))) : null,
          total !== undefined ? m('span.ExtActivity-note.ExtAchievement-count', state.viewer
            ? '本组已获得 ' + earnedCount + ' / ' + total : '本组共 ' + total + ' 项') : null,
          groups.length > 1 ? m('label.ExtActivity-group', ['分组', m('select.FormControl', {
            value: groupKey, onchange: event => m.route.set(route('.achievements', achievementFilters(event.target.value, state.awardState))),
          }, [...new Set([groupKey, ...groups])].map(key => m('option', { value: key, key }, groupLabel(key))))]) : null,
        ]),
        m('.ExtAchievement-layout', [
          m('.ExtAchievement-directory', [
            roots.length ? branchList(state, roots, filters) : null,
            waiting.length ? m('.ExtAchievement-unplaced', [
              m('h2', '更多成就'), branchList(state, waiting, filters),
            ]) : null,
            collectionFeedback(state, list, m('p.ExtActivity-note', state.awardState && total
              ? '当前分组暂无符合条件的成就。' : '当前分组暂无成就。')),
            more(state, list),
          ]),
          list.items?.length ? m('aside.ExtAchievement-inspector', { 'aria-label': state.detail ? '成就详情' : '成就概览' },
            state.detail ? [
              detailFeedback(state.detail, () => loadDetail(state.detail, 'achievements')),
              achievementDetails(state.detail, (target, attrs) => achievementReference(target, filters, attrs, state)),
            ] : achievementOverview(state, groupKey, filters, branches)) : null,
        ]),
      ];
    },
  };

  async function loadDetail(state, mode) {
    state.loading = true;
    state.loadError = null;
    state.progressError = null;
    try {
      const params = state.periodKey ? { periodKey: state.periodKey } : {};
      const path = '/' + mode + '/' + encodeURIComponent(state.id);
      const read = extra => api(query(path, { ...params, ...extra }), 'GET', undefined, quiet);
      const withProgress = !!state.viewer;
      let response;
      try {
        response = await read(withProgress ? { withProgress: '1' } : {});
      } catch (error) {
        if (!withProgress || !current(state) || !(error.status >= 500)) throw error;
        response = await read({});
        if (current(state)) {
          if (mode === 'tasks') state.error = '暂无法核验进度，可以手动刷新。';
          else state.progressError = '暂无法核验进度。';
        }
      }
      if (!current(state)) return;
      const { data, meta = {} } = response;
      if (mode === 'tasks' && taskReturn?.id === state.id && taskReturn.period === data.selectedPeriodKey
        && taskReturn.claim !== data.viewer?.claim?.id) taskReturn = null;
      if (mode === 'achievements' && treeReturn) {
        const prior = treeReturn.items?.find(row => row.id === data.id);
        if (prior && (prior.award?.status !== data.award?.status || prior.award?.id !== data.award?.id)) treeReturn = null;
      }
      state.item = data;
      state.currencies = meta.currencies;
      state.check = meta.check ?? null;
      if (!state.inline) app.setTitle(data.title);
    } catch (error) {
      if (current(state)) {
        if (mode === 'tasks') taskReturn = null;
        else treeReturn = null;
        state.loadError = errorText(error);
      }
    } finally {
      state.loading = false;
      redraw(state);
    }
  }

  async function checkTask(state) {
    if (state.checking || !state.item?.canCheck) return;
    state.checking = true;
    state.error = null;
    try {
      const { data } = await api('/tasks/' + state.item.id + '/check', 'POST', { periodKey: state.item.selectedPeriodKey }, quiet);
      if (current(state)) state.check = data;
    } catch (error) {
      if (current(state)) state.error = errorText(error);
    } finally {
      state.checking = false;
      redraw(state);
    }
  }

  async function performTask(state, action) {
    if (state.writing || state.checking) return;
    state.writing = true;
    state.error = null;
    const task = state.item;
    const fields = { participations: 'participation', completions: 'completion', claims: 'claim' };
    try {
      const { data } = await api('/tasks/' + task.id + '/' + action, 'POST', {
        periodKey: task.selectedPeriodKey,
        definitionRevision: task.definitionRevision,
      }, quiet);
      if (!current(state)) return;
      task.viewer[fields[action]] = data;
      taskReturn = treeReturn = null;
      state.check = null;
      state.claimFailed = false;
      notifySuccess({ participations: '已接取任务。', completions: '已确认达成。', claims: '已领取奖励。' }[action]);
      task.canCheck = action === 'participations';
      if (task.canCheck) await checkTask(state);
    } catch (error) {
      if (!current(state)) return;
      state.claimFailed = action === 'claims';
      if (unknownResult(error) || staleTask(error)) {
        taskReturn = treeReturn = null;
        state.check = null;
        await loadDetail(state, 'tasks');
      }
      if (!current(state)) return;
      if (state.item?.viewer?.[fields[action]]) notifySuccess('已核对，操作已完成。');
      else notifyError(state.loadError ? '暂时无法核对操作结果，请重试读取任务。' : errorText(error));
    } finally {
      state.writing = false;
      redraw(state);
    }
  }

  function taskAction(state, task, destination) {
    const busy = state.writing || state.checking || state.loading || !!state.loadError;
    if (state.viewer === null && task.availability === 'open') return button('登录后参与', login, false, true);
    if (task.viewer?.claim) {
      return rewardLinks(task.viewer.claim.rewards, state.currencies);
    }
    if (canJoin(task)) return button('接取任务', () => performTask(state, 'participations'), busy, true);
    const checked = state.check?.definitionRevision === task.definitionRevision ? state.check : null;
    if (ready(task) || (task.rewards.length && checked?.claimable && !expired(task))) {
      return button(state.claimFailed ? '重试领取' : '领取奖励', () => performTask(state, 'claims'), busy, true);
    }
    if (checked?.completable) return button('确认达成', () => performTask(state, 'completions'), busy, true);
    if (task.canCheck) {
      const refresh = button('刷新进度', () => checkTask(state), busy, !destination);
      return destination ? m('.ExtActivity-actions', [actionLink('去完成', destination, true), refresh]) : refresh;
    }
    return null;
  }

  function taskProgress(state, task) {
    const check = state.check;
    if (state.checking) return m('p.ExtActivity-note[role=status]', '正在核验进度…');
    if (!check || task.viewer?.claim || task.viewer?.completion) return null;
    const { current: amount, target, unit } = check.progress ?? {};
    const message = { met: '条件已达成', unmet: '尚未达成', unknown: '暂无法核验' }[check.state];
    const numeric = amount !== null && Number.isFinite(Number(amount)) && Number(amount) >= 0
      && Number.isFinite(Number(target)) && Number(target) > 0;
    return m('.ExtActivity-progress', [
      m('.ExtAchievement-progressLabel', [
        m('span', { role: 'status' }, message),
        numeric ? m('span.ExtActivity-note', amount + ' / ' + target + (unit ? ' ' + unit : '')) : null,
      ]),
      numeric ? m('progress', {
        'aria-label': '任务进度', max: Number(target), value: Math.min(Number(amount), Number(target)),
      }) : null,
    ]);
  }

  function periodPicker(task, origin) {
    if (task.period === 'lifetime') return null;
    return m('.ExtActivity-periodPicker', [
      choices('任务周期', [
        ['本期', taskUrl(task.id, null, origin), task.selectedPeriodKey === task.currentPeriodKey],
        ...(task.previousPeriodKey ? [['上期', taskUrl(task.id, task.previousPeriodKey, origin), task.selectedPeriodKey === task.previousPeriodKey]] : []),
      ]),
      m('details.ExtActivity-history', [m('summary', '查看其他周期'), m('form.ExtActivity-form', { onsubmit: event => {
        event.preventDefault();
        const date = new FormData(event.currentTarget).get('periodStart');
        if (date) m.route.set(taskUrl(task.id, task.period + ':' + date, origin));
      } }, [
        m('label.ExtActivity-date', ['周期起始日', m('input.FormControl[type=date][required]', {
          name: 'periodStart',
          defaultValue: task.selectedPeriodKey !== task.currentPeriodKey ? task.selectedPeriodKey.split(':')[1] : '',
        })]),
        m('button.Button[type=submit]', '查看'),
      ])]),
    ]);
  }

  function achievementReference(target, filters, text = target.title, state) {
    if (target.type === 'task') return link(text, taskUrl(target.id));
    const href = achievementUrl(target.id, achievementFilters(target.groupKey ?? filters.groupKey, filters.awardState));
    return state ? m('a', { href, onclick: event => openAchievementLink(state, event, target.id, href, target.groupKey) }, text) : link(text, href);
  }

  const conditionState = { met: '已满足', unmet: '未满足', unknown: '暂无法核验' };

  function conditionText(condition, reference, child = false, showDiscussion = true) {
    if (!condition?.text) return null;
    return m('.ExtActivity-condition', [
      m('.ExtAchievement-conditionHeading', [
        m('span', condition.text),
        child && conditionState[condition.state] ? status(conditionState[condition.state], condition.state === 'met') : null,
      ]),
      condition.reference && reference ? reference(condition.reference, condition.reference.title) : null,
      condition.notes?.length ? m('.ExtActivity-note', condition.notes.join(' · ')) : null,
      condition.discussion ? (showDiscussion
        ? link(condition.discussion.title, app.route('discussion', { id: condition.discussion.id }))
        : m('span.ExtActivity-note', condition.discussion.title)) : null,
      child && condition.progress ? m('.ExtActivity-note',
        condition.progress.current + ' / ' + condition.progress.target + ' ' + (condition.progress.unit ?? '')) : null,
      condition.children?.length ? conditionChildren(condition.children, reference) : null,
    ]);
  }

  function conditionChildren(children, reference) {
    const list = items => m('ul', items.map(item => m('li', conditionText(item, reference, !!item.state))));
    return children.length <= 5 ? list(children) : [list(children.slice(0, 4)),
      m('details', [m('summary', '其余 ' + (children.length - 4) + ' 项条件'), list(children.slice(4))])];
  }

  function achievementProgress(state, item) {
    if (earned(item) || item.award?.status === 'revoked') return null;
    if (state.progressError) return m('p.ExtActivity-note', state.progressError);
    const check = state.check;
    if (!check) return null;
    const { current: amount, target, unit = '' } = check.progress ?? {};
    const numeric = amount != null && Number.isFinite(Number(amount)) && Number(amount) >= 0
      && Number.isFinite(Number(target)) && Number(target) > 0;
    const remaining = numeric ? Math.max(0, Number(target) - Number(amount)) : 0;
    const message = check.state === 'met' && check.autoEvaluate ? '条件已满足，等待认定' : conditionState[check.state];
    return m('.ExtActivity-progress.ExtAchievement-progress', [
      m('.ExtAchievement-progressLabel', [
        m('span', { role: 'status' }, remaining > 0 && check.state === 'unmet' ? '还差 ' + remaining + (unit ? ' ' + unit : '') : message),
        numeric ? m('span.ExtActivity-note', amount + ' / ' + target + (unit ? ' ' + unit : '')) : null,
      ]),
      numeric ? m('progress', {
        'aria-label': '成就进度', max: Number(target), value: Math.min(Number(amount), Number(target)),
      }) : null,
    ]);
  }

  function achievementDetails(state, reference) {
    const item = state.item;
    if (!item) return null;
    const personal = item.award;
    const paid = personal?.rewardStatus === 'paid';
    const previous = personal && personal.definitionRevision !== item.definitionRevision;
    const rewards = personal?.rewards ?? item.rewards;
    return m('section.ExtActivity-detail.ExtAchievement-detail', [
      item.parent ? m('p.ExtAchievement-branchPath', [
        '分支 · ', reference({ ...item.parent, groupKey: item.display?.groupKey }, item.parent.title),
      ]) : null,
      m('.ExtActivity-itemHeading', [m('h2', [achievementIcon(item), item.title]), awardState(item, state.viewer)]),
      item.description ? m('p.ExtActivity-description', item.description) : null,
      achievementProgress(state, item),
      rewards.length ? m('p.ExtActivity-reward', [paid ? '已发放 ' : '奖励 ', rewardText(rewards, state.currencies),
        previous && m('small', ' · v' + personal.definitionRevision)]) : null,
      m('dl.ExtActivity-details', [
        previous && item.rewards.length ? [m('dt', '当前奖励'), m('dd', rewardText(item.rewards, state.currencies))] : null,
        item.condition || item.conditionLabel ? [m('dt', previous ? '当前条件' : '获得条件'), m('dd', conditionText(item.condition, reference) ?? item.conditionLabel)] : null,
        earned(item) ? [m('dt', '获得时间'), m('dd', time(item.award.awardedAt))] : null,
        !paid && awardReward(item) ? [m('dt', '奖励状态'), m('dd', awardReward(item))] : null,
      ]),
      paid ? rewardLinks(rewards, state.currencies) : null,
    ]);
  }

  function detailFeedback(state, retry) {
    return [
      state.loading ? m('p.ExtActivity-note[role=status]', '正在加载…') : null,
      state.loadError ? m('.ExtActivity-feedback', [m('p[role=alert]', state.loadError), button('重试', retry)]) : null,
    ];
  }

  const TaskDetail = {
    oninit({ state }) {
      state.viewer = viewerId();
      state.id = m.route.param('id');
      state.periodKey = m.route.param('periodKey');
      state.origin = taskOrigin(m.route.param('from') === 'history' && !!state.viewer);
      if (taskReturn?.owner !== app.session.user || taskReturn?.id !== state.id
        || taskReturn?.origin !== JSON.stringify(state.origin)) taskReturn = null;
      state.focusClaim = m.route.param('focus') === 'claim';
      loadDetail(state, 'tasks');
    },
    onremove: remove,
    view({ state }) {
      const task = state.item;
      const window = state.check?.window ?? task?.window;
      const target = task?.canCheck && task.availability === 'open' && task.selectedPeriodKey === task.currentPeriodKey
        ? task.condition?.discussion : null;
      const destination = target ? app.route('discussion', { id: target.id }) : null;
      const action = task ? taskAction(state, task, destination) : null;
      const hasClaimAction = task && (ready(task) || state.check?.claimable || state.check?.completable || task.viewer?.claim);
      const details = task ? [
        window?.from || window?.until ? [m('dt', '活动周期'), m('dd', [time(window.from, task.timeZone) ?? '不限起始', ' 至 ', time(window.until, task.timeZone) ?? '不限截止'])] : null,
        task.viewer?.participation ? [m('dt', '接取时间'), m('dd', time(task.viewer.participation.acceptedAt, task.timeZone))] : null,
        task.availability === 'upcoming' && task.startsAt ? [m('dt', '活动开始'), m('dd', time(task.startsAt, task.timeZone))] : null,
        task.endsAt ? [m('dt', '活动结束'), m('dd', time(task.endsAt, task.timeZone))] : null,
        task.claimUntil && task.rewards.length ? [m('dt', '领奖截止'), m('dd', time(task.claimUntil, task.timeZone))] : null,
        task.viewer?.claim ? [m('dt', '领取回执'), m('dd', ['#' + task.viewer.claim.id + ' · ', time(task.viewer.claim.claimedAt, task.timeZone)])] : null,
      ].filter(Boolean) : [];
      return [
        m('.ExtActivity-actions', [
          state.origin.from === 'history'
            ? link('返回领奖记录', route('', { view: 'history', ...taskFilters(state.origin.availability, state.origin.groupKey) }))
            : link('返回任务', route('', state.origin)),
          !task && state.periodKey ? link('查看本期', taskUrl(state.id, null, state.origin)) : null,
        ]),
        detailFeedback(state, () => loadDetail(state, 'tasks')),
        task ? [
          m('section.ExtActivity-detail.ExtTask-detail', [
            m('.ExtActivity-itemHeading', [m('h2', task.title), status(taskState(task), !!ready(task))]),
            task.description ? m('p.ExtActivity-description', task.description) : null,
            task.rewards.length ? m('p.ExtActivity-reward', rewardText(task.rewards, state.currencies)) : null,
            task.condition || task.conditionLabel ? m('.ExtTask-goal', [
              m('h3', '达成条件'),
              conditionText(task.condition, (target, title) => achievementReference(target, {}, title), false, !destination || !!hasClaimAction) ?? task.conditionLabel,
            ]) : null,
            taskProgress(state, task),
            state.focusClaim && task && ready(task) ? m('div', {
              oncreate: ({ dom }) => dom.querySelector('button')?.focus(),
            }, action) : action,
            state.writing ? m('p.ExtActivity-note[role=status]', '正在处理…') : null,
            state.error ? m('p.ExtActivity-error[role=alert]', state.error) : null,
          ]),
          periodPicker(task, state.origin),
          details.length ? m('dl.ExtActivity-details', details) : null,
        ] : null,
      ];
    },
  };

  const AchievementDetail = {
    oninit({ state }) {
      state.viewer = viewerId();
      state.id = m.route.param('id');
      state.awardState = state.viewer && ['earned', 'unearned'].includes(m.route.param('awardState')) ? m.route.param('awardState') : '';
      loadDetail(state, 'achievements');
    },
    onremove: remove,
    view({ state }) {
      const filters = achievementFilters(state.item?.display?.groupKey ?? m.route.param('groupKey'), state.awardState);
      return [
        link('返回成就', route('.achievements', filters)),
        detailFeedback(state, () => loadDetail(state, 'achievements')),
        achievementDetails(state, (target, text) => achievementReference(target, filters, text)),
      ];
    },
  };

  app.initializers.add('local-ext-activities', () => {
    const Page = core('common/components/Page');
    const pages = [
      ['', '/activities', Tasks, '任务'],
      ['.task', '/activities/tasks/:id', TaskDetail, '任务'],
      ['.achievements', '/activities/achievements', Achievements, '成就'],
      ['.achievement', '/activities/achievements/:id', AchievementDetail, '成就'],
    ];
    for (const [name, path, panel, section] of pages) {
      class ActivityPage extends Page {
        oninit(vnode) {
          super.oninit(vnode);
          app.setTitle(section === '成就' ? '活动 · 成就'
            : !name && viewerId() && m.route.param('view') === 'bounties' ? '活动 · 悬赏' : '活动');
        }

        view() {
          const bounties = !name && viewerId() && m.route.param('view') === 'bounties';
          return m('.ExtCommunity.ExtPage.ExtActivity.container', [
            m('header.ExtPage-header', [
              m('.ExtPage-heading.ExtActivity-header', m('h1', { tabindex: -1 }, '活动')),
              choices('活动导航', [
                ['任务', route(''), section === '任务' && !bounties],
                ['成就', route('.achievements'), section === '成就'],
                ...(viewerId() ? [['悬赏', route('', { view: 'bounties' }), bounties]] : []),
              ], 'ExtPage-tabs'),
            ]),
            m('.ExtActivity-body', m(bounties ? window.ExtCommunity.BountyList : panel, {
              key: JSON.stringify([viewerId(), m.route.get()]),
            })),
          ]);
        }
      }
      app.routes['ext.activities' + name] = { path, component: ActivityPage };
    }
  });
})();
module.exports = {};
