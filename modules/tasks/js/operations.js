(() => {
  'use strict';
  app.initializers.add('local-ext-activity-operations', () => {
    const ops = window.extOperations;
    const { api, btn, choices, link, params, path, time } = ops;
    const { createPagedList, formatAmount, notifySuccess, notifyError, taskCheckReason } = window.ExtCommunity;
    const endpoint = '/admin/activities';
    const lists = { accepted: '已接取', completed: '已完成', claimed: '已领取', failed: '复核异常',
      awarded: '已授勋', revoked: '已撤销', pending: '待发奖', paid: '已发奖', blocked: '发奖异常' };
    const actions = { grant: '授予', revoke: '撤销', restore: '恢复' };
    const labels = { ready: '可处理', done: '已完成', replayed: '已处理', duplicate: '名单重复', unavailable: '会员不可用',
      not_revoked: '没有已撤销的成就', grant_self: '不能给自己发放商品',
      self_funding: '奖励出资人', not_awarded: '没有有效授勋', awarded: '已授勋', revoked: '已撤销', paused: '发奖已暂停',
      none: '无奖励', pending: '待发奖', paid: '奖励已发放', blocked: '发奖异常' };
    const rewardErrors = {
      funding_unavailable: '找不到出资人', permission_denied: '发奖权限不足', insufficient_funds: '出资账户余额不足',
      invalid_funding_subject: '出资人与收款人相同', currency_unavailable: '币种已停用', currency_not_found: '找不到币种',
      subject_not_found: '会员不可用', provider_unavailable: '奖励类型不可用', amount_out_of_range: '奖励金额超限',
      transaction_retry: '数据库暂时繁忙', balance_changed: '余额已变更', currency_changed: '币种配置已变更',
      grant_unavailable: '商品暂不可发放', product_changed: '商品配置已变更',
      runtime_unavailable: '奖励服务暂不可用',
    };
    const errors = { preview_expired: '确认已过期，请重新预览。', definition_changed: '活动已更新，请重新查看。',
      grant_self: labels.grant_self, award_not_found: '找不到这条授勋记录。',
      invalid_field: '请核对版本、周期和会员编号。', task_unavailable: '当前活动不可授勋。',
      award_changed: '授勋记录已变更，请重新预览。', award_revoked: '已撤销，请检查授勋记录。',
      subject_not_found: '会员不可用。', revision_conflict: '记录已更新，请重新查看。' };

    function load(state, filters = {}) {
      state.allFailures = false;
      if (!state.id) return ops.list(state, endpoint, ops.filters('activities', { q: state.term.trim() }));
      const page = createPagedList(async cursor => {
        const response = await api(endpoint + '/' + state.id + '?' + params({ ...filters, userId: state.userId, cursor }));
        if (!state.removed && state.page === page && !cursor) {
          state.meta = response.meta;
          state.version = String(state.meta.definitionRevision);
          state.date = state.meta.periodKey.split(':')[1] ?? '';
          Object.assign(filters, { definitionRevision: state.version, list: state.meta.list, periodKey: state.meta.periodKey });
        }
        return response;
      }, () => state.page === page && !state.removed);
      state.page = page;
      page.load().then(m.redraw);
    }
    const reload = (s, list = s.meta.list) => load(s, { definitionRevision: s.meta.definitionRevision, periodKey: s.meta.periodKey, list });

    async function work(state, fn) {
      if (state.busy) return;
      state.busy = true;
      try { await fn(); }
      catch (error) { if (!state.removed) notifyError(errors[error?.response?.errors?.[0]?.code] || ops.errorText(error)); }
      finally { state.busy = false; if (!state.removed) m.redraw(); }
    }

    function openAward(s, action = 'grant', member = '') {
      s.batch = { action, member, members: '', reason: '' };
    }

    function preview(s) {
      const b = s.batch;
      const subjectIds = b.many ? b.members.trim().split(/[\s,，、]+/).map(x => x.replace(/^#/, '')) : [b.member];
      if (subjectIds.length > 50 || subjectIds.some(x => !/^[1-9][0-9]{0,18}$/.test(x))) {
        notifyError('请输入 1 至 50 个会员编号，用空格或逗号分隔。');
        return;
      }
      work(s, async () => {
        const response = await api(endpoint + '/' + s.id + '/award-preview', 'POST',
          { subjectIds, action: b.action, reason: b.reason, definitionRevision: s.meta.definitionRevision });
        b.preview = response.data;
        b.currencies = response.meta.currencies;
      });
    }

    function commit(s, retry = null) {
      const b = s.batch;
      work(s, async () => {
        const body = { confirmation: b.preview.confirmation, ...(retry ? { subjectIds: [retry] } : {}) };
        const { data } = await api(endpoint + '/' + s.id + '/award-batches', 'POST', body);
        if (s.removed) return;
        b.results ??= new Map();
        for (const result of data) b.results.set(result.userId, result);
        const failed = data.filter(item => item.state === 'failed').length;
        if (failed) notifyError(failed + ' 项未完成，请核对名单中的原因。');
        else notifySuccess('已处理 ' + data.length + ' 项。');
        reload(s, b.action === 'revoke' ? 'revoked' : 'awarded');
      });
    }

    function batch(s) {
      const b = s.batch;
      const p = b.preview;
      const grant = b.action === 'grant';
      const action = actions[b.action];
      const back = () => { delete b.preview; delete b.results; delete b.status; };
      const lookup = () => work(s, async () => {
        const { data } = await api('/achievements/' + s.id + '?subjectId=' + b.member);
        const award = data.award;
        b.status = award ? labels[award.status] + ' · ' + labels[award.rewardStatus] : '未授予';
      });
      return m('section.ExtOps-panel.ExtActivityOps-form', {
        oncreate: ({ dom }) => { if (b.member) dom.scrollIntoView({ block: 'nearest' }); },
      }, [
        m('.ExtOps-row', [m('h3', p ? '核对' + action + '名单' : '管理成就'), btn('关闭', () => { s.batch = null; }, s.busy)]),
        p ? [
          m('div', '原因 · ' + b.reason),
          p.closed && grant ? m('span.ExtOps-muted', '活动已结束，按当前发布版补授。') : null,
          ...p.rewards.map(r => {
            const currency = b.currencies[r.currencyId];
            return m('div', currency
              ? '每人 ' + formatAmount(r.amount, currency.scale) + ' ' + currency.name + ' · 预计合计 ' +
                formatAmount(String(BigInt(r.amount) * BigInt(p.count)), currency.scale) + ' ' + currency.name
              : r.label + ' × ' + p.count);
          }),
          m('.ExtActivityOps-users', p.items.map(item => {
            const result = item.state === 'ready' && b.results?.get(item.userId);
            return m('div', [
              m('span', (item.username ?? '—') + ' · #' + item.userId + (item.awardVersion ? ' · 版本 ' + item.awardVersion : '')),
              result?.state === 'failed' ? [m('span', errors[result.error] || '未完成'), btn('重试', () => commit(s, item.userId), s.busy)]
                : m('span.ExtOps-muted', [labels[result?.state || item.state],
                  !grant && item.rewardStatus === 'paid' ? ' · 已发奖励保留' : '',
                  b.action === 'restore' && item.rewardStatus === 'paused' ? ' · 恢复原奖励' : '']),
            ]);
          })),
          !grant && m('strong', b.action === 'restore' ? '按原认定版本恢复，已经发放的奖励不会重复发放。'
            : '撤销后暂停未发奖励，已经发放的奖励不会追回。'),
          m('.ExtOps-row', [
            btn(b.results ? '重新预览' : '返回修改', back, s.busy),
            b.results ? null : btn('确认' + action + ' · ' + p.count + ' 人', () => commit(s), s.busy || !p.confirmation, true),
          ]),
        ] : [
          m('.ExtOps-row', [
            choices('操作', b.action, actions, value => { if (!s.busy) b.action = value; }),
            btn(b.many ? '单个会员' : '批量输入', () => { b.many = !b.many; }, s.busy),
          ]),
          b.many ? m('label', ['会员编号', m('textarea.FormControl', { rows: 2, value: b.members, maxlength: 1100, disabled: s.busy,
            placeholder: '用空格或逗号分隔，每次最多 50 人', oninput: e => { b.members = e.target.value; } })])
            : m('.ExtOps-row.ExtActivityOps-member', [
              ops.memberField('会员', b.member, id => { b.member = id; b.status = ''; }, { disabled: s.busy }),
              btn('查看状态', lookup, !b.member || s.busy),
              b.status && m('small[role=status]', b.status),
            ]),
          m('label', ['原因', m('input.FormControl', { value: b.reason, maxlength: 1000, disabled: s.busy,
            oninput: e => { b.reason = e.target.value; } })]),
          m('.ExtOps-actions', btn('预览名单', () => preview(s), s.busy || !(b.many ? b.members.trim() : b.member) || !b.reason.trim(), true)),
        ],
      ]);
    }

    const rechecks = s => '/admin/tasks/' + s.id + '/rechecks';
    function showAllFailures(s) {
      s.allFailures = true;
      ops.list(s, rechecks(s), { userId: s.userId });
    }
    function recheck(s, subjectId, source = s.meta) {
      const { periodKey, definitionRevision } = source;
      work(s, async () => {
        await api(rechecks(s), 'POST', { subjectId, periodKey, definitionRevision });
        if (s.removed) return;
        notifySuccess('已安排补算。');
        s.review = null;
        if (s.allFailures) s.page.replace(s.page.items.filter(row => row.id !== source.id));
        else reload(s);
      });
    }

    function periodKey(type, value) {
      if (!value || type === 'lifetime') return '';
      const date = new Date(value + 'T00:00:00Z');
      if (!Number.isFinite(+date) || date.getUTCFullYear() < 1000 || date.toISOString().slice(0, 10) !== value) return null;
      if (type === 'week') date.setUTCDate(date.getUTCDate() - (date.getUTCDay() + 6) % 7);
      if (type === 'month') date.setUTCDate(1);
      return type + ':' + date.toISOString().slice(0, 10);
    }

    function report(s) {
      const mta = s.meta;
      const type = mta.periodKey.split(':')[0];
      const period = { day: '日期', week: '所在周', month: '所在月' }[type];
      const busy = s.busy || s.page.busy;
      const editing = s.batch || s.review;
      const date = periodKey(type, s.date);
      const changedDate = period && date !== mta.periodKey;
      const change = () => {
        // Selecting a past cycle resolves the definition effective in that cycle.
        const automatic = changedDate && s.version === String(mta.definitionRevision);
        load(s, { definitionRevision: automatic ? '' : s.version, periodKey: date });
      };
      return [
        m('.ExtOps-row', [
          m('h2', mta.title + ' · 版本 ' + mta.definitionRevision), link(ops.memberPath('activities', s.userId), '全部活动'),
          mta.canAward && !editing ? btn('管理成就', () => openAward(s), busy) : null,
          mta.canRecheck && !editing && !s.allFailures
            ? btn('补算', () => { s.review = { member: '' }; }, busy || changedDate || s.version !== String(mta.definitionRevision)) : null,
        ]),
        s.batch && batch(s),
        s.review && m('section.ExtOps-panel', [
          m('.ExtOps-row', [
            m('h3', '指定会员补算' + (period ? ' · ' + mta.periodKey.split(':')[1] + ' 起' : '')),
            btn('关闭', () => { s.review = null; }, busy),
          ]),
          m('.ExtOps-row.ExtActivityOps-member', [
            ops.memberField('会员', s.review.member, id => { s.review.member = id; }, { disabled: busy }),
            btn('确认补算', () => recheck(s, s.review.member), busy || !s.review.member, true),
          ]),
        ]),
        !editing && !s.allFailures && m('.ExtOps-row', [
          m('label.ExtActivityOps-version', ['版本', m('input.FormControl[type=number]', {
            min: 1, max: mta.latestRevision, value: s.version, oninput: e => { s.version = e.target.value; },
          })]),
          period ? ops.dates(s, 'date', period) : null,
          btn('查询', change, busy || !s.version || date === null),
        ]),
        !s.allFailures && m('nav.ExtActivityOps-counts[aria-label=活动记录]', Object.entries(mta.counts).map(([key, count]) =>
          btn(lists[key] + ' ' + count, () => reload(s, key), busy || !!editing, mta.list === key))),
        !editing && mta.list === 'failed' && m('.ExtOps-row', [
          m('h3', s.allFailures ? '复核异常 · 全部版本和周期' : '复核异常 · 当前筛选'),
          btn(s.allFailures ? '返回当前筛选' : '全部版本和周期', () => s.allFailures ? reload(s) : showAllFailures(s), busy),
        ]),
      ];
    }

    function retryReward(s, row) {
      const { revision, attempts } = row.rewardFailure;
      ops.dialog({ title: () => '重试发奖', content: close => [
        m('p', s.meta.title + ' · 版本 ' + s.meta.definitionRevision),
        m('p', '将为 ' + row.username + '（#' + row.userId + '）重新处理原奖励。'),
        m('.ExtOps-actions', [
          btn('取消', close, s.busy),
          btn('确认重试', () => work(s, async () => {
            if (s.removed) return;
            try {
              await api(endpoint + '/' + s.id + '/reward-retries', 'POST', { awardId: row.id, revision, attempts });
              if (!s.removed) notifySuccess('已安排发奖重试。');
            } finally {
              if (!s.removed) { close(); reload(s); }
            }
          }), s.busy || s.removed, true),
        ]),
      ] });
    }

    function item(s, row) {
      if (!s.id) return m('.ExtOps-item.ExtOps-row', [
        link(ops.memberPath('activities', s.userId, row.id), row.title), m('span.ExtOps-muted',
          (row.mode === 'claim' ? '任务' : '成就') + ' #' + row.id + ' · 版本 ' + row.revision + (row.enabled ? '' : ' · 已停用')),
      ]);
      const subject = row.userId ?? row.subjectId;
      const error = row.error ?? row.reasonCode;
      const failure = row.rewardFailure;
      const edit = !s.batch && !s.review && !s.busy && !s.page.busy;
      return m('.ExtOps-item.ExtOps-row', [
        m('strong', [ops.memberLink(subject, row.username + ' · #' + subject), s.allFailures && m('small.ExtOps-muted',
          '版本 ' + row.definitionRevision + ' · ' + (row.periodKey === 'lifetime' ? '终身' : row.periodKey.split(':')[1]))]),
        row.at ? m('span.ExtOps-muted', time(row.at)) : null,
        row.status ? m('span', labels[row.status] + ' · ' + labels[row.rewardStatus]) : null,
        failure && m('small.ExtOps-muted', [
          rewardErrors[failure.reason] || '请检查奖励配置',
          failure.attempts ? ' · 失败 ' + failure.attempts + ' 次' : '',
          failure.retryAt ? [' · 下次重试 ', time(failure.retryAt)] : ' · 已暂停自动重试',
        ]),
        failure?.canRetry && btn('重试发奖', () => retryReward(s, row), !edit),
        error ? m('span.ExtOps-muted', taskCheckReason(error) || error) : null,
        row.transactions?.map(id => link(path('wallet', subject) + '?transactionId=' + id, '交易 #' + id)),
        row.supersededByRevision ? m('span.ExtOps-muted', '已由版本 ' + row.supersededByRevision + ' 取代')
          : s.meta.list === 'failed' && (s.allFailures ? s.meta.enabled : s.meta.canRecheck)
            ? btn('重新复核', () => recheck(s, subject, s.allFailures ? row : s.meta), !edit) : null,
        s.meta.canAward && !s.batch && row.status ? row.status === 'awarded'
          ? btn('撤销', () => openAward(s, 'revoke', subject), !edit)
          : btn('恢复', () => openAward(s, 'restore', subject), !edit) : null,
      ]);
    }

    ops.register('activities', '任务与成就', {
      oninit({ state: s, attrs }) { s.id = attrs.id; s.userId = attrs.userId; s.term = ops.filters('activities').q || ''; load(s); },
      onremove({ state }) { state.removed = true; },
      view({ state: s }) {
        return m('.ExtActivityOps', [
          s.userId && m('.ExtOps-row', [
            m('strong', s.id ? '会员 #' + s.userId : '选择活动查看会员 #' + s.userId + ' 的记录'),
            link(path('activities', s.id), '取消筛选'),
          ]),
          !s.id ? m('form.ExtOps-row', { onsubmit: e => { e.preventDefault(); load(s); } }, [
            m('input.FormControl[type=search]', { value: s.term, placeholder: '活动名称或 #编号',
              'aria-label': '查找活动', oninput: e => { s.term = e.target.value; } }),
            m('button.Button.Button--primary[type=submit]', '查找'),
          ]) : s.meta ? report(s) : link(ops.memberPath('activities', s.userId), '全部活动'),
          m('.ExtOps-panel', ops.rows(s.page, row => item(s, row))),
        ]);
      },
    });
  }, -10);
})();
module.exports = {};
