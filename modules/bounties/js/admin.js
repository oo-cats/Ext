(() => {
  'use strict';

  const { api, field, formatAmount, minorAmount } = window.ExtCommunity;
  const path = '/admin/bounties';
  const messages = {
    permission_denied: '你没有悬赏管理权限。',
    currency_unavailable: '币种已停用，请重新读取设置。',
    invalid_field: '请检查填写的内容。',
  };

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
          m('legend', ['悬赏上限', m('a.ExtBountyAdmin-manage', {
            href: app.forum.attribute('baseUrl').replace(/\/$/, '') + '/manage/bounties', target: '_blank', rel: 'noopener',
          }, '管理悬赏')]),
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

      describe(values = []) {
        if (!values.length) return '此版本没有设置悬赏上限。';
        return values.map(limit => {
          const currency = data.currencies.find(c => c.id === limit.id);
          return currency ? currency.name + ' ' + formatAmount(limit.max, currency.scale) : '已移除的币种';
        }).join(' · ');
      },
      restore(values = []) {
        const historical = new Map(values.map(limit => [limit.id, limit.max]));
        if (values.some(limit => !currencies.some(currency => currency.id === limit.id))) {
          showError('旧版本含不可用的币种，请先核对悬赏设置。');
          return false;
        }
        for (const currency of currencies) {
          currency.value = historical.has(currency.id) ? formatAmount(historical.get(currency.id), currency.scale) : '';
        }
        return true;
      },
      changed() {
        return currencies.some(currency => currency.value !== currency.initial);
      },
    };
  }
  window.ExtDocumentTypes.registerTemplateSettings('bounty.question', templateLimits);

  app.initializers.add('local-ext-bounties-admin', () => {
    app.registry.registerPermission({ icon: 'fas fa-coins', label: '发起悬赏', permission: 'local-ext.bounty.create' }, 'start', -24);
    app.registry.registerPermission({ icon: 'fas fa-coins', label: '管理悬赏', permission: 'local-ext.bounty.manage' }, 'moderate', -25);
  });
})();

module.exports = {};
