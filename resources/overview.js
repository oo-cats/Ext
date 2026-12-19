(() => {
  'use strict';
  const { api, can, btn, link, dates, params, list, rows, time, fail, register } = window.extOperations;
  const workers = {
    invitations: ['邀请奖励', 'invitations.view', 'invitations'],
    achievements: ['成就奖励', 'tasks.manage', 'activities'],
    rechecks: ['任务补算', 'tasks.manage', 'activities'],
    bounties: ['悬赏退款', 'bounty.manage', 'bounties'],
    exports: ['文档导出'], notices: ['通知投递'], canvas: ['画板渲染'], followers: ['文档关注'],
  };
  const labels = { issued: '发行', redeemed: '回收', circulation: '净变动', imbalance: '差异' };
  const amounts = (row, scale) => Object.entries(labels).map(([k, text]) =>
    m('span', { className: k === 'imbalance' && row[k] !== '0' ? 'ExtOps-error' : '' },
      [m('small', text), window.ExtCommunity.formatAmount(row[k], scale)]));
  const date = d => new Date(d - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
  const url = '/admin/overview';
  register('overview', '运营概览', {
    oninit() {
      const today = new Date(), start = new Date();
      start.setDate(today.getDate() - 6);
      this.filters = { from: date(start), until: date(today) };
      this.load();
    },
    onremove() { this.removed = true; },
    async load() {
      const { from, until } = this.filters;
      if (!from || !until || from > until || Date.parse(until) - Date.parse(from) > 30 * 86400000) {
        return window.ExtCommunity.notifyError('请选择不超过 31 天的日期范围。');
      }
      this.busy = true;
      this.page = this.coin = this.data = null;
      this.range = { from, until };
      try {
        const result = await api(url + '?' + params(this.range));
        if (!this.removed) this.data = result.data;
      } catch (e) { if (!this.removed) fail(e); }
      finally { this.busy = false; m.redraw(); }
    },
    show(coin) {
      this.coin = coin;
      if (coin) list(this, url + '/transactions', { ...this.range, currencyId: coin.id });
      else this.page = null;
    },
    view() {
      const coin = this.coin;
      return [
        m('section.ExtOps-panel', [
          m('.ExtOps-row', [m('h3', '资金变动'), dates(this.filters, 'from', '从'), dates(this.filters, 'until', '至'),
            btn(this.busy ? '读取中…' : '查询', () => this.load(), this.busy, true)]),
          this.data && !this.data.currencies.length && m('p.ExtOps-empty', '这段时间没有交易'),
          coin && m('.ExtOps-row', [m('h3', coin.name + ' · ' + this.range.from + ' 至 ' + this.range.until),
            btn('返回汇总', () => this.show(null))]),
          coin ? rows(this.page, row => m('.ExtOps-item.ExtOps-stat', { key: row.id }, [
            m('span', [link('/manage/wallet?transactionId=' + row.id, '交易 #' + row.id), m('small', time(row.postedAt))]),
            ...amounts(row, coin.scale),
          ])) : this.data?.currencies.map(row => {
            const allowed = can('wallet.audit');
            return m(allowed ? 'button.ExtOps-item.ExtOps-stat[type=button]' : '.ExtOps-item.ExtOps-stat',
              { onclick: allowed ? () => this.show(row.currency) : undefined }, [
                m('strong', [row.currency.name, m('small', row.transactions + ' 笔' + (row.anomalies ? ' · 异常 ' + row.anomalies + ' 笔' : ''))]),
                ...amounts(row, row.currency.scale),
              ]);
          }),
        ]),
        this.data && m('section.ExtOps-panel', [
          m('h3', '后台任务'),
          this.data.workers.map(row => {
            const [label, permission, section] = workers[row.key];
            return m('.ExtOps-item.ExtOps-worker', [
              m('strong', permission && can(permission) ? link('/manage/' + section, label) : label),
              m('span', '待处理 ' + row.pending),
              m('span', { className: row.failed ? 'ExtOps-error' : '' }, '异常 ' + row.failed),
              m('span', [m('small', '最早积压'), row.oldest ? time(row.oldest) : '—']),
              m('span', [m('small', '上次运行成功'), row.last ? time(row.last) : '暂无记录']),
            ]);
          }),
        ]),
      ];
    },
  });
})();
module.exports = {};
