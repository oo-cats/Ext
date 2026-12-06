(() => {
  'use strict';

  const reg = flarum.reg;
  const adminPanels = new Map();
  const inAdmin = () => adminPanels.size > 0;
  const fieldErrors = {
    invalid_field: field => field ? `请检查「${field}」的填写格式和取值。` : '请检查表单中的字段。',
    required_field: field => field ? `请填写「${field}」。` : '请填写必填字段。',
    unknown_field: field => field ? `当前设置不支持「${field}」。` : '表单中有无法识别的字段。',
    amount_out_of_range: field => field ? `「${field}」的金额超出允许范围。` : '金额超出允许范围。',
  };
  const errorText = (error, { fieldLabels = {}, messages = {} } = {}) => {
    const item = error?.response?.errors?.[0];
    const pointer = item?.source?.pointer;
    const format = Object.hasOwn(fieldErrors, item?.code) ? fieldErrors[item.code] : null;
    const field = Object.hasOwn(fieldLabels, pointer) ? fieldLabels[pointer] : undefined;
    return (Object.hasOwn(messages, item?.code) ? messages[item.code] : format?.(field)) ?? '操作失败，请重试。';
  };
  const requestError = (error, options = {}) => {
    if (options.showError?.(error) === false) return;
    if (error.alert) error.alert.content = errorText(error, options);
    return false;
  };
  const api = (path, method = 'GET', body, errorOptions) => app.request({
    url: `${app.forum.attribute('apiUrl')}/ext${path}`, method, background: true,
    ...(body === undefined ? {} : { body }),
    ...(inAdmin() || errorOptions ? { errorHandler: error => requestError(error, errorOptions) } : {}),
  });
  const button = (label, onclick, disabled = false, primary = false) =>
    m('button.Button[type=button]', { className: primary ? 'Button--primary' : '', onclick, disabled }, label);
  const field = (label, value, set, attrs = {}) => m('label.ExtCommunity-field', [
    label, m('input.FormControl', { value: value ?? '', oninput: event => set(event.target.value), ...attrs }),
  ]);
  const select = (label, value, choices, set) => m('label.ExtCommunity-field', [
    label, m('select.FormControl', { value, onchange: event => set(event.target.value) },
      choices.map(([key, text]) => m('option', { key, value: key }, text))),
  ]);
  const toggle = (label, value, set) => m('label.ExtCommunity-toggle', [
    m('input[type=checkbox]', { checked: value, onchange: event => set(event.target.checked) }), ' ', label,
  ]);
  const formatAmount = (value, scale) => {
    const sign = String(value).startsWith('-') ? '-' : '';
    const digits = String(value).replace(/^-/, '').padStart(scale + 1, '0');
    return sign + (scale ? digits.slice(0, -scale) + '.' + digits.slice(-scale) : digits);
  };
  const minorAmount = (value, scale) => {
    const match = /^(\d{1,19})(?:\.(\d{1,8}))?$/.exec(value.trim());
    if (!match || (match[2]?.length ?? 0) > scale) return null;
    const units = (match[1] + (match[2] ?? '').padEnd(scale, '0')).replace(/^0+/, '');
    return units && units.length <= 19 && BigInt(units) <= 9223372036854775807n ? units : null;
  };
  const notifySuccess = message => app.alerts.show({ type: 'success' }, message);
  const notifyError = message => app.alerts.show({ type: 'error' }, message);
  const work = async (state, operation) => {
    if (state.busy) return;
    state.busy = true;
    state.error = '';
    state.errorCode = '';
    try {
      await operation();
    } catch (error) {
      state.error = errorText(error);
      state.errorCode = error?.response?.errors?.[0]?.code ?? '';
      if (inAdmin() && !error?.alert) notifyError(state.error);
    }
    finally { state.busy = false; m.redraw(); }
  };
  const feedback = state => [state.busy ? m('p[role=status]', '正在处理…') : null,
    state.error && !inAdmin() ? m('p[role=alert].ExtCommunity-error', state.error) : null,
    state.notice ? m('p[role=status]', state.notice) : null];

  const schemaFields = (schema, values) => Object.entries(schema?.properties ?? {}).map(([name, spec]) => {
    const label = spec.title ?? name;
    const value = values[name] ?? spec.default;
    if (spec.enum) {
      const hasEmpty = spec.enum.some(item => String(item) === '');
      const choices = spec.enum.map(item => [String(item), String(item) || '（空值）']);
      if (!hasEmpty) choices.unshift(['', '请选择']);
      return select(label, String(value ?? ''), choices, v => {
        if (!v && !hasEmpty) delete values[name];
        else values[name] = spec.enum.find(item => String(item) === v);
      });
    }
    if (spec.type === 'boolean') return toggle(label, value ?? false, v => { values[name] = v; });
    if (spec.type === 'object' || spec.type === 'array') {
      return m('label.ExtCommunity-field', [label, m('textarea.FormControl', {
        rows: 3, value: value === undefined ? '' : JSON.stringify(value), onchange: event => {
          try { values[name] = JSON.parse(event.target.value); event.target.setCustomValidity(''); }
          catch { event.target.setCustomValidity('请输入有效的 JSON。'); event.target.reportValidity(); }
        },
      })]);
    }
    return field(label, value, v => {
      if (v === '') delete values[name];
      else values[name] = spec.type === 'integer' ? Number(v) : v;
    }, { type: spec.type === 'integer' ? 'number' : 'text', min: spec.minimum, max: spec.maximum, maxlength: spec.maxLength });
  });

  window.ExtCommunity = { api, button, field, select, toggle, formatAmount, minorAmount, requestError, notifySuccess, notifyError, work, feedback, schemaFields,
    tab(_role, id, _label, view) { adminPanels.set(id, view); } };

  function registerAdminPage() {
    const commerce = [
      { id: 'wallet', label: '币种' }, { id: 'shop', label: '商品' },
      { id: 'shop-orders', label: '订单与退款' }, { id: 'shop-invitations', label: '邀请码' },
    ];
    const groups = [
      { id: 'posts', label: '帖子', panels: ['document-types', 'post-templates'] },
      { id: 'attachments', label: '附件', panels: ['attachments'] },
      { id: 'canvas', label: '画板', panels: ['canvas'] },
      ...(adminPanels.has('showcase-templates') ? [{ id: 'showcase-templates', label: '展柜模板', panels: ['showcase-templates'] }] : []),
      { id: 'music', label: '播放器', panels: ['music'] },
      { id: 'tasks', label: '任务与成就', panels: ['tasks'] },
      { id: 'commerce', label: '货币与商城', panels: commerce.map(({ id }) => id) },
      { id: 'lua', label: 'Lua 控制台', panels: ['lua'] },
      { id: 'permissions', label: 'Ext 权限', panels: [] },
    ];
    const visibleGroups = () => groups.filter(group => group.id !== 'showcase-templates'
      || app.forum?.attribute('extCanPublishShowcaseTemplates'));
    const groupFor = id => visibleGroups().find(group => group.id === id || group.panels.includes(id))?.id;
    const choices = (className, name, items, current, choose) =>
      m(`nav.${className}`, { 'aria-label': name }, items.map(({ id, label }) =>
        m('button.Button[type=button]', {
          key: id, 'aria-pressed': String(id === current), onclick: () => choose(id),
        }, label)));

    reg.onLoad('core', 'admin/components/ExtensionPage', module => {
      const ExtensionPage = module.default ?? module;
      class ExtAdminPage extends ExtensionPage {
        oninit(vnode) {
          super.oninit(vnode);
          const tab = m.route.param('tab');
          this.routeTab = tab;
          this.group = groupFor(tab) ?? 'posts';
          this.visited = new Set([this.group]);
          this.commerce = this.group === 'commerce' && tab !== 'commerce' ? tab : 'wallet';
          this.visitedCommerce = new Set([this.commerce]);
        }

        openShowcaseShop(template) {
          this.showcaseRequest = template;
          this.group = 'commerce';
          this.commerce = 'shop';
          this.visited.add('commerce');
          this.visitedCommerce.add('shop');
        }

        sections(vnode) {
          const sections = super.sections(vnode);
          if (this.group !== 'permissions') sections.remove('permissions');
          return sections;
        }

        submitButton() {
          const submit = super.submitButton();
          return m(submit.tag, submit.attrs, '保存常规设置');
        }

        resetButton(...args) {
          const reset = super.resetButton(...args);
          return m(reset.tag, reset.attrs, '重置常规设置');
        }

        content(vnode) {
          const tab = m.route.param('tab');
          if (tab !== this.routeTab) {
            this.routeTab = tab;
            const group = groupFor(tab);
            if (group) {
              this.group = group;
              this.visited.add(group);
              if (group === 'commerce' && commerce.some(({ id }) => id === tab)) {
                this.commerce = tab;
                this.visitedCommerce.add(tab);
              }
            }
          }
          return m('.ExtAdmin-shell', [
            m('.container', choices('ExtAdmin-nav', 'Ext 管理分类', visibleGroups(), this.group, id => {
              this.group = id;
              this.visited.add(id);
            })),
            m('div', visibleGroups().filter(({ id }) => this.visited.has(id)).map(({ id, panels: keys }) =>
              m('section.ExtAdmin-section', { key: id, hidden: this.group !== id }, [
                id === 'posts' ? m('section.ExtAdmin-postSettings[aria-labelledby=ext-post-settings-title]', [
                  m('.container', m('.ExtAdmin-heading', m('h2#ext-post-settings-title', '常规帖子设置'))),
                  super.content(vnode),
                ]) : null,
                id === 'permissions' ? m('.container', m('p.ExtAdmin-permissionsNote', [
                  '此处管理 Ext 各功能的权限。',
                  m('span.ExtAdmin-permissionsScrollNote', ' 左右滑动表格可查看权限范围设置。'),
                ])) : m('.ExtensionPage-settings', m('.container', id === 'commerce'
                  ? this.commerceContent()
                  : keys.map(key => m(adminPanels.get(key), {
                    key, openShowcaseShop: key === 'showcase-templates' ? template => this.openShowcaseShop(template) : undefined,
                  })))),
              ]))),
          ]);
        }

        commerceContent() {
          return [
            choices('ExtAdmin-subnav', '货币与商城', commerce, this.commerce, id => {
              this.commerce = id;
              this.visitedCommerce.add(id);
            }),
            m('div', commerce.filter(({ id }) => this.visitedCommerce.has(id)).map(({ id }) =>
              m('.ExtAdmin-section', { key: id, hidden: this.commerce !== id }, m(adminPanels.get(id), {
                showcaseRequest: id === 'shop' ? this.showcaseRequest : undefined,
              })))),
          ];
        }
      }
      app.registry.for('local-ext').registerPage(ExtAdminPage);
    });
  }

  app.initializers.add('local-ext-community', () => {
    if (inAdmin()) {
      registerAdminPage();
      const permissions = {
        'tasks.manage': '配置及发布任务与成就', 'achievements.award': '人工授予或撤销成就',
        'wallet.manage': '管理币种及系统出资', 'wallet.reverse': '退回商城已付款项', 'shop.manage': '管理商品',
        'shop.refund': '处理商城退款', 'posts.types.manage': '配置帖子类型规则',
      };
      app.registry.for('local-ext');
      for (const [permission, label] of Object.entries(permissions)) {
        app.registry.registerPermission({ icon: 'fas fa-cog', label, permission: `local-ext.${permission}` }, 'moderate', -25);
      }
      app.registry.registerPermission({ icon: 'fas fa-shopping-cart', label: '在 Ext 商城购买', permission: 'local-ext.shop.buy' }, 'start', -25);
      return;
    }

    const LinkButton = reg.get('core', 'common/components/LinkButton');
    reg.onLoad('core', 'forum/components/HeaderPrimary', module => {
      const { extend } = reg.get('core', 'common/extend');
      extend((module.default ?? module).prototype, 'items', items => {
        items.add('ext-activities', m(LinkButton, {
          className: 'Button Button--link', href: app.route('ext.activities'), icon: 'fas fa-flag',
        }, '活动'), 5);
        items.add('ext-shop', m(LinkButton, {
          className: 'Button Button--link', href: app.route('ext.shop'), icon: 'fas fa-store',
        }, '商城'), 4);
      });
    });
  });
})();
module.exports = {};
