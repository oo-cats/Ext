(() => {
  'use strict';
  const reg = flarum.reg;
  const sections = new Map();
  const groups = {
    交易: { wallet: ['wallet.audit'], orders: ['shop.orders.view', 'shop.refund'], grants: ['shop.grants'], invitations: ['invitations.view'] },
    活动: { activities: ['tasks.manage', 'achievements.award'], bounties: ['bounty.manage'] },
    内容: { reports: ['reports.review'], cleanup: ['posts.cleanup'], attachments: ['attachments.restrict'], styles: ['style.suspend'] },
    运营: { overview: ['operations.view'], history: ['history.view'] },
  };
  const can = key => app.forum.attribute('extOperations')?.includes(key) === true;
  const sectionRights = Object.assign({}, ...Object.values(groups));
  const allowed = key => sections.has(key) && sectionRights[key]?.some(can);
  const available = () => Object.entries(groups).map(([label, rules]) => ({
    label, items: Object.keys(rules).filter(allowed).map(key => sections.get(key)),
  })).filter(group => group.items.length);
  const path = (section, id) => '/manage/' + section + (id ? '/' + id : '');
  const memberSections = ['wallet', 'orders', 'grants', 'invitations', 'activities'];
  const memberId = value => typeof value === 'string' && /^[1-9][0-9]{0,18}$/.test(value) ? value : null;
  const supportsMember = key => memberSections.includes(key);
  function memberPath(section, userId, id) {
    if (!memberId(userId) || !supportsMember(section)) return path(section, id);
    return section === 'wallet' ? path(section, userId) : path(section, id) + '?userId=' + userId;
  }
  const memberHome = id => {
    const section = memberSections.find(allowed);
    return section && memberId(id) ? memberPath(section, id) : null;
  };
  function memberLink(id, label) {
    const href = memberHome(id);
    return href ? link(href, label) : label;
  }
  // Only remember applied list filters for this signed-in member, never form drafts or query results.
  const searches = new WeakMap();
  const lastSections = new WeakMap();
  function filters(section, applied) {
    const user = app.session.user;
    if (!user) return {};
    if (!searches.has(user)) searches.set(user, new Map());
    const saved = searches.get(user);
    if (applied) saved.set(section, { ...applied });
    return { ...saved.get(section) };
  }
  const api = (url, method = 'GET', body) => app.request({
    url: app.forum.attribute('apiUrl') + '/ext' + url, method, body, background: true, errorHandler() {},
  });
  const errorText = error => ({
    permission_denied: '没有相应的操作权限。', authentication_required: '请先登录。',
    idempotency_conflict: '请求编号已使用，请核对操作记录。', invalid_field: '请检查填写的内容。',
    transaction_not_found: '找不到这笔交易，请核对会员和交易号。', user_not_found: '未找到该会员。',
    insufficient_funds: '余额不足，未扣款。', balance_changed: '余额已变动，请核对最新余额后重新确认。',
    amount_out_of_range: '金额超过账户可用范围。', self_adjustment: '不能调整自己的钱包。',
    currency_changed: '币种设置已变动，请重新确认金额。', currency_unavailable: '该币种已停用。',
    already_reversed: '这笔调整已冲正。', report_changed: '案件已更新，请核对最新状态。',
    target_changed: '内容已变更，请重新核对。', target_not_found: '原内容已不可见。', report_not_found: '无法查看此举报。',
  }[error?.response?.errors?.[0]?.code] ?? '操作失败，请重试。');
  const fail = error => window.ExtCommunity.notifyError(errorText(error));
  const time = s => new Date(s).toLocaleString('zh-CN', { dateStyle: 'medium', timeStyle: 'short' });
  const btn = (text, onclick, disabled = false, primary = false) =>
    m('button.Button[type=button]', { onclick, disabled, className: primary ? 'Button--primary' : '' }, text);
  const link = (href, text) => m(m.route.Link, { href }, text);
  const line = (label, value) => m('.ExtOps-line', [m('span.ExtOps-muted', label), m('span', value)]);
  const choices = (label, value, options, onchange) => m('select.FormControl', {
    'aria-label': label, value, onchange: e => onchange(e.target.value),
  }, Object.entries(options).map(([v, text]) => m('option', { value: v }, text)));
  function dates(filters, field, label) {
    return m('label.ExtOps-date', [label, m('input.FormControl[type=date]', {
      value: filters[field] || '', oninput: e => { filters[field] = e.target.value; },
    })]);
  }
  const dateRange = filters => m('.ExtOps-range', [dates(filters, 'from', '从'), dates(filters, 'until', '至')]);
  function params(values) {
    const q = new URLSearchParams();
    for (let [key, value] of Object.entries(values)) {
      if (!value) continue;
      if (key === 'from' || key === 'until') {
        const date = new Date(value + 'T00:00:00');
        if (key === 'until') date.setDate(date.getDate() + 1);
        value = date.toISOString().replace('.000Z', 'Z');
      }
      q.set(key, value);
    }
    return q.toString();
  }
  function list(owner, url, filters) {
    const query = { ...filters };
    const page = window.ExtCommunity.createPagedList(cursor => api(url + '?' + params({ ...query, cursor })),
      () => owner.page === page && !owner.removed);
    owner.page = page;
    page.load().then(m.redraw);
  }
  function rows(page, render) {
    if (!page) return null;
    return [
      m('.ExtOps-list', (page.items ?? []).map(render)),
      page.busy ? m('p.ExtOps-empty[role=status]', '正在加载…')
        : page.failure ? m('.ExtOps-empty', ['暂时无法读取。', btn('重试', () => page.retry().then(m.redraw))])
        : page.nextCursor ? m('.ExtOps-empty', btn('加载更多', () => page.load(page.nextCursor).then(m.redraw)))
        : !page.items?.length ? m('p.ExtOps-empty', '暂无记录') : null,
    ];
  }
  const ops = window.extOperations = { can, allowed, path, memberPath, memberLink, api, fail, errorText, time, btn, link, line, choices, dates, dateRange, params, list, rows, filters,
    register: (key, label, component) => sections.set(key, { key, label, component }) };
  app.initializers.add('local-ext-operations', () => {
    const { extend } = reg.get('core', 'common/extend');
    const LinkButton = reg.get('core', 'common/components/LinkButton');
    const Page = reg.get('core', 'common/components/Page');
    const Modal = reg.get('core', 'common/components/Modal');
    class OperationModal extends Modal {
      className() { return 'Modal--small ExtOps-dialog'; }
      title() { return this.attrs.form.title(); }
      content() { return m('.Modal-body.ExtOps', this.attrs.form.content(() => this.hide())); }
      onsubmit(e) { e.preventDefault(); }
    }
    ops.dialog = form => app.modal.show(OperationModal, { form });
    class ManagePage extends Page {
      oninit(vnode) {
        super.oninit(vnode);
        this.bodyClass = 'ExtOperationsPage';
        app.setTitle('管理');
      }
      navigation(visible, active, entry, userId) {
        const destination = key => memberPath(key, userId);
        const single = visible.length === 1;
        if (single && active.items.length === 1) return m('strong', entry.label);
        const user = app.session.user;
        if (!lastSections.has(user)) lastSections.set(user, new Map());
        const recent = lastSections.get(user);
        recent.set(active.label, entry.key);
        const itemLink = item => m(m.route.Link, {
          href: destination(item.key), 'aria-current': entry === item ? 'page' : undefined,
        }, item.label);
        const groupLink = group => {
          if (group.items.length === 1) return itemLink(group.items[0]);
          const last = group.items.find(item => item.key === recent.get(group.label));
          return m(m.route.Link, {
            href: destination((last ?? group.items[0]).key), 'aria-current': active === group ? 'true' : undefined,
          }, group.label);
        };
        const options = group => group.items.map(item => m('option', { value: item.key }, item.label));
        return [
          m('nav.ExtOps-nav[aria-label=管理]', [
            !single && m('.ExtOps-groups', visible.map(groupLink)),
            active.items.length > 1 && m('.ExtOps-sections', active.items.map(itemLink)),
          ]),
          m('select.FormControl[aria-label=管理项目]', {
            value: entry.key, onchange: e => m.route.set(destination(e.target.value)),
          }, single ? options(active) : visible.map(group => m('optgroup', { label: group.label }, options(group)))),
        ];
      }
      view() {
        const visible = available();
        const section = m.route.param('section') || visible[0]?.items[0].key;
        const active = visible.find(g => g.items.some(item => item.key === section));
        const entry = active && sections.get(section);
        const id = m.route.param('id');
        if (!entry) return m('.container.ExtOps-empty', '当前账号无法使用此项管理功能。');
        const target = section === 'wallet' ? id : supportsMember(section) && m.route.param('userId');
        const userId = memberId(target);
        if (target && !userId) return m('.container.ExtOps-empty', '会员编号无效。');
        return m('.ExtPage.ExtOps.container', [
          m('header.ExtOps-head', [m('h1', '管理'), this.navigation(visible, active, entry, userId)]),
          m('div.ExtOps-content', [m(entry.component, { key: [section, id, userId].join(':'), id, userId })]),
        ]);
      }
    }
    for (const [key, url] of Object.entries({ manage: '/manage', 'manage.section': '/manage/:section', 'manage.item': '/manage/:section/:id' })) {
      app.routes['ext.' + key] = { path: url, component: ManagePage };
    }
    reg.onLoad('core', 'forum/components/SessionDropdown', mod => {
      extend((mod.default ?? mod).prototype, 'items', items => {
        if (available().length) items.add('ext-manage', m(LinkButton, { href: '/manage', icon: 'fas fa-clipboard-list' }, '管理'), 40);
      });
    });
    reg.onLoad('core', 'forum/utils/UserControls', mod => {
      extend(mod.default ?? mod, 'moderationControls', (items, user) => {
        const href = memberHome(user.id());
        if (href) items.add('ext-member-management', m(LinkButton, { href, icon: 'fas fa-address-card' }, '管理会员'));
      });
    });
  });
})();
module.exports = {};
