(() => {
  'use strict';

  const overview = (rating, maximum, precision, details) => m('.ExtRating-overview', [
    m('.ExtRating-summary', [
      m('span', '本站评分'),
      rating.count ? m('div', [m('strong', rating.average.toFixed(precision)), ' / ' + maximum]) : m('div', '暂无评分'),
      rating.count ? m('span', rating.count.toLocaleString() + ' 人评分') : null,
    ]),
    details,
  ]);

  const form = ({ className = '', legend, fields, busy, canSave, canWithdraw, status, error, save, withdraw }) =>
    m('form.ExtRating-form', { className, onsubmit: event => {
      event.preventDefault();
      if (save && canSave && !busy) save();
    } }, [
      m('fieldset', { disabled: busy }, [
        m('legend.sr-only', legend),
        fields,
        m('.ExtRating-actions', [
          m('span', { role: 'status' }, busy ? '正在保存…' : status),
          save ? m('button.Button.Button--primary[type=submit]', { disabled: !canSave }, '保存评分') : null,
          canWithdraw ? m('button.Button.Button--link[type=button]', { onclick: withdraw }, '撤回评分') : null,
        ]),
      ]),
      error ? m('p[role=alert]', error) : null,
    ]);

  window.ExtRating = { overview, form };
})();

module.exports = {};
