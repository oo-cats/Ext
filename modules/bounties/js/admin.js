(() => {
  'use strict';

  const { api, button, field, formatAmount, minorAmount } = window.ExtCommunity;
  const path = '/admin/bounties';
  const filters = [['open', '待结算'], ['refund_error', '退回失败'], ['awarded', '已发放'], ['refunded', '已退回']];
  const phases = { collecting: '征集中', review: '待评选', refundPending: '待退回', awarded: '已发放', refunded: '已退回' };
  const reasons = {
    expired: '评选截止', moderator_cancelled: '管理取消', discussion_hidden: '讨论隐藏', discussion_deleted: '讨论删除',
  };
  const messages = {
    permission_denied: '你没有悬赏管理权限。',
    revision_conflict: '记录已更新。请读取最新内容后再操作。',
    bounty_closed: '这笔悬赏已结算。',
    currency_unavailable: '币种已停用，请重新读取设置。',
    invalid_field: '请检查填写的内容。',
    insufficient_funds: '托管余额异常，请核对退款记录后重试。',
  };
  const refreshAfterConflict = { messages, showError: error => error.status !== 409 };
  const showError = message => app.alerts.show({ type: 'error' }, message);
  const messageFor = (code, fallback) => Object.hasOwn(messages, code) ? messages[code] : fallback;
  function showConflict(error, fallback) {
    showError(messageFor(error?.response?.errors?.[0]?.code, fallback));
  }
  const localTime = new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeStyle: 'short' });
  const date = value => value ? m('time', { datetime: value }, localTime.format(new Date(value))) : null;
  const amount = row => formatAmount(row.amount, row.currency.scale) + ' ' + row.currency.name;
  const shortDate = (label, value) => value ? m('span', [label + ' ', date(value)]) : null;
  const statusText = row => phases[row.phase] ?? (row.status === 'open' ? '待结算' : phases[row.status]);

  function forumLink(row) {
    if (!row.discussionId) return '悬赏 #' + row.id;
    const root = app.forum.attribute('baseUrl').replace(/\/$/, '');
    return m('a', { href: root + '/d/' + encodeURIComponent(row.discussionId), target: '_blank', rel: 'noopener' },
      row.title || '讨论 #' + row.discussionId);
  }

  function matches(row, filter) {
    return filter === 'refund_error' ? row.status === 'open' && !!row.lastErrorCode : row.status === filter;
  }

  async function templateLimits(record, showError) {
    const { data } = await api(path + '/config', 'GET', undefined, { messages, showError });
    const limits = new Map((record.bountyLimits ?? []).map(limit => [limit.id, limit.max]));
    const currencies = data.currencies.filter(currency => currency.enabled || limits.has(currency.id)).map(currency => {
      const max = limits.get(currency.id);
      const initial = max === undefined ? '' : formatAmount(max, currency.scale);
      return { ...currency, initial, value: initial };
    });
    let invalid;

    return {
      view(disabled) {
        return m('fieldset.ExtBountyAdmin-templateLimits', { disabled }, [
          m('legend', '悬赏上限'),
          currencies.length ? m('div.ExtBountyAdmin-limitCurrencies', currencies.map(currency => {
            const errorId = 'ext-bounty-template-limit-error-' + currency.id;
            const hasError = invalid === currency;
            return m('div.ExtBountyAdmin-limitField', { key: currency.id }, [
              field([currency.name, currency.enabled ? null : m('small.ExtBountyAdmin-muted', '（已停用）')],
                currency.value, value => {
                  currency.value = value;
                  if (hasError) invalid = null;
                }, {
                  inputmode: 'decimal', placeholder: '不限额',
                  'aria-invalid': hasError ? 'true' : undefined, 'aria-describedby': hasError ? errorId : undefined,
                  oncreate: ({ dom }) => { currency.input = dom; },
                }),
              hasError ? m('p.ExtCommunity-error[role=alert]', { id: errorId }, currency.scale
                ? '请输入有效金额，最多 ' + currency.scale + ' 位小数。' : '请输入有效的正整数。') : null,
            ]);
          })) : m('p.ExtBountyAdmin-muted', '暂无启用的币种。'),
        ]);
      },

      read() {
        const bountyLimits = [];
        for (const currency of currencies) {
          if (!currency.value.trim()) continue;
          const max = minorAmount(currency.value, currency.scale);
          if (!max) {
            invalid = currency;
            currency.input?.focus();
            return null;
          }
          bountyLimits.push({ id: currency.id, max });
        }
        return { bountyLimits };
      },

      changed() {
        return currencies.some(currency => currency.value !== currency.initial);
      },
    };
  }
  window.ExtDocumentTypes.registerTemplateSettings('bounty.question', templateLimits);

  const Records = {
    oninit({ attrs: { records: state } }) {
      if (state.filter !== undefined) return;
      state.filter = 'open';
      state.rows = [];
      this.load(state);
    },

    async load(state, cursor = null) {
      if (state.loading) return;
      state.loading = true;
      state.loadFailed = false;
      try {
        const query = new URLSearchParams({ status: state.filter });
        if (cursor) query.set('cursor', cursor);
        const { data, meta } = await api(path + '?' + query, 'GET', undefined, { messages });
        const visible = new Map((cursor ? state.rows : []).map(row => [row.id, row]));
        for (const row of data) visible.set(row.id, row);
        state.rows = [...visible.values()];
        state.cursor = meta?.nextCursor ?? null;
        state.loaded = true;
        return true;
      } catch (error) {
        state.loadFailed = true;
        state.retryCursor = cursor;
        if (!error?.alert) showError('读取悬赏记录失败，请重试。');
      } finally {
        state.loading = false;
        m.redraw();
      }
    },

    update(state, row) {
      state.rows = state.rows.map(current => current.id === row.id ? { ...current, ...row } : current);
      state.rows = state.rows.filter(current => matches(current, state.filter));
    },

    async retry(state, row) {
      if (state.pending) return;
      state.pending = row.id;
      state.notice = '';
      try {
        const { data } = await api(path + '/' + row.id + '/retry-refund', 'POST', { expectedRevision: row.revision }, refreshAfterConflict);
        this.update(state, data);
        state.notice = data.status === 'refunded' ? '赏金已退回原账户。' : '已提交退款重试。';
        if (data.status === 'open') await this.load(state);
      } catch (error) {
        if (error?.status === 409) {
          if (await this.load(state)) showConflict(error, '退款重试失败，请稍后再试。');
        } else if (!error?.alert) showError('退款重试失败，请稍后再试。');
      } finally {
        state.pending = null;
        m.redraw();
      }
    },

    view({ attrs: { records: state } }) {
      const rowView = row => m('li.ExtBountyAdmin-record', { key: row.id }, [
        m('div.ExtBountyAdmin-recordContent', [
          m('div.ExtBountyAdmin-recordTitle', [
            forumLink(row), m('span.ExtBountyAdmin-status', { 'data-phase': row.phase }, statusText(row)),
          ]),
          m('div.ExtBountyAdmin-recordMeta.ExtBountyAdmin-muted', [
            row.status === 'open' ? shortDate('评选截止', row.awardUntil) : null,
            row.lastErrorCode ? m('span.ExtCommunity-error', messageFor(row.lastErrorCode, '退款失败，请重试。')) : null,
            row.lastErrorCode ? shortDate('下次自动重试', row.nextRunAt) : null,
            reasons[row.closeReason] ? m('span', reasons[row.closeReason]) : null,
            row.closeTransactionId ? m('span', '结算流水 #' + row.closeTransactionId) : null,
            row.closeNote ? m('span', '取消备注 · ' + row.closeNote) : null,
          ]),
        ]),
        m('strong.ExtBountyAdmin-recordAmount', amount(row)),
        row.canCancel || row.canRetry ? m('.ExtBountyAdmin-recordActions', [
          row.canRetry ? button(state.pending === row.id ? '重试中…' : '重试退款', () => this.retry(state, row), !!state.pending || state.loading) : null,
          row.canCancel ? button('取消并退回', () => app.modal.show(CancelBounty, {
            row,
            onSaved: result => {
              this.update(state, result);
              state.notice = result.closeReason === 'moderator_cancelled' ? '悬赏已取消，赏金已退回原账户。' : '赏金已退回原账户。';
            },
            onConflict: () => this.load(state),
          }, true), !!state.pending || state.loading) : null,
        ]) : null,
      ]);

      return m('div.ExtBountyAdmin-records', [
        m('div.ExtBountyAdmin-listControls', [
          m('label.ExtCommunity-field', ['悬赏状态', m('select.FormControl', {
            value: state.filter, disabled: state.loading || !!state.pending,
            onchange: event => {
              state.filter = event.target.value;
              state.rows = [];
              state.cursor = null;
              state.loaded = false;
              state.notice = '';
              this.load(state);
            },
          }, filters.map(([value, label]) => m('option', { key: value, value }, label)))]),
          button('刷新', () => { state.notice = ''; return this.load(state); }, state.loading || !!state.pending),
        ]),
        state.loadFailed ? button('重试读取', () => this.load(state, state.retryCursor), state.loading) : null,
        state.notice ? m('p[role=status]', state.notice) : null,
        state.rows.length ? m('ul.ExtCommunity-list', state.rows.map(rowView)) : null,
        state.loading ? m('p[role=status]', '正在读取悬赏记录…') : null,
        state.loaded && !state.rows.length && !state.loading && !state.loadFailed ? m('p', '没有符合条件的悬赏。') : null,
        state.cursor && !state.loadFailed ? button('加载更多', () => this.load(state, state.cursor), state.loading || !!state.pending) : null,
      ]);
    },
  };

  let CancelBounty;
  app.initializers.add('local-ext-bounties-admin', () => {
    app.registry.registerPermission({ icon: 'fas fa-coins', label: '发起悬赏', permission: 'local-ext.bounty.create' }, 'start', -24);
    app.registry.registerPermission({ icon: 'fas fa-coins', label: '管理悬赏', permission: 'local-ext.bounty.manage' }, 'moderate', -25);
    const Modal = flarum.reg.get('core', 'common/components/Modal');
    class RecordsModal extends Modal {
      className() { return 'ExtBountyAdmin-recordsModal Modal--large'; }
      title() { return '悬赏记录'; }
      content() { return m('.Modal-body', m(Records, { records: this.attrs.records })); }

      onremove(vnode) {
        super.onremove?.(vnode);
        const { trigger } = this.attrs;
        // Let the core release its focus trap before recovering focus after stacked dialogs.
        requestAnimationFrame(() => requestAnimationFrame(() => {
          if (!app.modal.isModalOpen() && trigger?.isConnected && document.activeElement === document.body) {
            trigger.focus({ preventScroll: true });
          }
        }));
      }
    }

    window.ExtDocumentTypes.registerRuleDialog('bounty.question', '悬赏记录', (records, trigger) =>
      app.modal.show(RecordsModal, { records, trigger }));

    CancelBounty = class extends Modal {
      className() { return 'ExtBountyAdmin-cancel'; }
      title() { return '取消悬赏'; }

      oninit(vnode) {
        super.oninit(vnode);
        this.reason = '';
      }

      onremove(vnode) {
        this.closed = true;
        super.onremove?.(vnode);
      }

      content() {
        const { row } = this.attrs;
        return m('.Modal-body', m('form', { onsubmit: event => this.cancel(event) }, [
          m('p', ['悬赏 #', row.id, ' 的 ', m('strong', amount(row)), ' 将退回出资人。']),
          m('label.ExtCommunity-field', [
            '取消原因（仅管理员可见）', m('textarea.FormControl', {
              required: true, rows: 3, maxlength: 300, disabled: !!this.loading, value: this.reason,
              oninput: event => { this.reason = event.target.value; },
            }),
          ]),
          m('.ExtCommunity-actions', [
            m('button.Button.Button--primary[type=submit]', { disabled: this.loading || this.stale || !this.reason.trim() },
              this.loading ? '正在退回…' : '确认取消并退回'),
            button('关闭', () => this.hide(), this.loading),
          ]),
        ]));
      }

      async cancel(event) {
        event.preventDefault();
        const reason = this.reason.trim();
        if (!reason || this.loading || this.stale) return;
        const { row, onSaved, onConflict } = this.attrs;
        this.loading = true;
        try {
          const { data } = await api(path + '/' + row.id + '/cancel', 'POST', { expectedRevision: row.revision, reason }, refreshAfterConflict);
          onSaved(data);
          if (!this.closed) this.hide();
        } catch (error) {
          if (error?.status === 409) {
            this.stale = true;
            if (await onConflict()) showConflict(error, '取消失败，请重试。');
          } else if (!error?.alert) showError('取消失败，请重试。');
        } finally {
          this.loading = false;
          m.redraw();
        }
      }
    };
  });
})();

module.exports = {};
