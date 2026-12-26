(() => {
  'use strict';
  const ops = window.extOperations;
  const { path, can, api, fail, btn, link, time, choices, line, list, rows, dateRange } = ops;
  const ok = window.ExtCommunity.notifySuccess;
  const types = { rating: '评分理由', tip: '打赏留言', attachment: '附件', profile: '个人主页', tab: '主页栏目', card: '展柜', style: '样式' };
  const actions = { report: '举报', claim: '认领', hide: '限制展示', dismiss: '驳回', restore: '恢复', appeal: '申请复核', uphold: '维持处理', changed: '内容已变更' };
  const statuses = { open: '待处理', assigned: '处理中', hidden: '已限制展示', appealed: '待复核', upheld: '维持原处理',
    dismissed: '已驳回', restored: '已恢复', changed: '内容已变更' };
  const operations = {
    'wallet.credit': '发放', 'wallet.debit': '扣减', 'wallet.reversal': '冲正', 'shop.refund': '订单退款',
    'shop.refund.reject': '驳回退款', 'invitations.retry': '重试邀请奖励', 'invitations.revoke': '作废邀请码',
    'invitations.replace': '更换邀请码', 'attachment.inspect': '查阅附件', 'achievement.grant': '授予成就',
    'achievement.retry': '重试成就发奖', 'achievement.revoke': '撤销成就', 'achievement.restore': '恢复成就', 'task.recheck': '补算活动',
    'shop.grant': '补发权益', 'shop.grant.revoke': '撤销权益',
    'canvas.remove': '移出画室', 'canvas.restrict': '限制重入画室', 'canvas.restore': '解除画室限制',
    'post.hide': '隐藏回复', 'post.restore': '恢复回复', 'post.move': '移动回复',
    'bounty.cancel': '取消悬赏', 'bounty.retry': '重试悬赏退款',
    ...Object.fromEntries(Object.entries(actions).map(([k,v]) => ['report.' + k, v])),
  };
  const input = (holder, field, label) => m('input.FormControl', { placeholder: label, 'aria-label': label,
    value: holder[field] || '', oninput: e => holder[field] = e.target.value.trim() });
  function promptReason(title, submit, after, max = 1000) {
    let reason = '', busy = false, requestId = crypto.randomUUID();
    ops.dialog({ title: () => title, content: close => [
      m('label.ExtOps-field', ['原因', m('textarea.FormControl', { rows: 4, maxlength: max, value: reason, disabled: busy,
        oninput: e => { reason = e.target.value; requestId = crypto.randomUUID(); } })]),
      m('.ExtOps-actions', [btn('取消', close, busy), btn('提交', async () => {
        if (busy || !reason.trim()) return;
        busy = true;
        try {
          const result = await submit(reason.trim(), requestId);
          close();
          ok('已提交');
          after?.(result);
        } catch (e) { fail(e); } finally { busy = false; m.redraw(); }
      }, busy || !reason.trim(), true)]),
    ] });
  }
  ops.report = (type, id, version) => promptReason('举报' + types[type], (reason, requestId) =>
    api('/reports', 'POST', { target: { type, id: String(id) }, version: version == null ? null : String(version), reason, requestId }));
  const reportPath = (staff, id) => (staff ? '/admin' : '') + '/reports/' + id;
  function caseDetail(owner, item) {
    const target = item.target;
    const action = key => {
      const execute = (reason, requestId) => api(reportPath(owner.staff, item.id) + (owner.staff ? '/decisions' : '/appeals'), 'POST',
        { action: key, requestId, expectedRevision: item.revision, reason });
      if (key === 'claim') {
        execute('', crypto.randomUUID()).then(() => owner.load()).catch(fail);
      } else {
        promptReason(actions[key] + ' · ' + types[item.type], execute, () => owner.load());
      }
    };
    const location = target?.postId ? app.route('discussion.near', { id: target.discussionId, near: target.number })
      : item.type === 'attachment' ? path('attachments', item.targetId)
      : item.type === 'style' ? path('styles', item.targetId) : null;
    return m('.ExtOps-panel', [
      m('.ExtOps-row', [m('h3', types[item.type] + ' · #' + item.id), statuses[item.status], owner.staff && link(path('reports'), '返回举报列表')]),
      target ? [line('目标', target.label), line('编号', item.targetId), location && link(location, item.type === 'style' ? '查看影响' : '查看对象')]
        : owner.staff && m('p.ExtOps-muted', '原内容已变更或不可用。'),
      owner.staff && target?.ownerId && can('posts.cleanup') && link(path('cleanup', target.ownerId), '查看关联回复'),
      item.reason && line('处理原因', item.reason),
      m('.ExtOps-row', (item.actions || (item.canAppeal ? ['appeal'] : [])).map(k => btn(actions[k], () => action(k)))),
      item.events?.map(event => m('.ExtOps-item', [m('span', [m('strong', actions[event.action] + ' · 会员 #' + event.actorId),
        m('small', time(event.at))]), event.reason])),
    ]);
  }
  async function inspect(item, reason) {
    const res = await fetch(app.forum.attribute('apiUrl') + '/ext/admin/attachments/' + item.id + '/inspections', {
      method: 'POST', headers: { 'X-CSRF-Token': app.session.csrfToken, 'Content-Type': 'application/json' },
      body: JSON.stringify({ reason }),
    });
    if (!res.ok) throw new Error('inspection');
    const a = document.createElement('a');
    a.href = URL.createObjectURL(await res.blob());
    a.download = 'attachment-' + item.id;
    a.click();
    setTimeout(() => URL.revokeObjectURL(a.href), 30000);
  }
  function targetDetail(owner, item) {
    const style = owner.kind === 'styles';
    const text = item.hidden ? '恢复' : style ? '停用' : '限用';
    return m('.ExtOps-panel', [
      m('.ExtOps-row', [m('h3', item.label), link(path(owner.kind), '返回')]),
      line('编号', item.id), line('状态', item.hidden ? (style ? '已停用' : '已限用') : '可用'),
      line('所属会员', item.ownerId ? '#' + item.ownerId : '—'),
      item.usage && line('可能受影响', item.usage.posts + ' 篇帖子 · ' + item.usage.profiles + ' 个主页 · ' + item.usage.products + ' 件商品'),
      m('.ExtOps-actions', [
        !style && can('attachments.inspect') && btn('查阅文件', () => promptReason('查阅并下载附件', reason => inspect(item, reason), null, 500)),
        btn(text, () => promptReason(text + types[item.type], (reason, requestId) => api(
          style ? '/admin/styles/versions/' + item.id + '/availability' : '/admin/attachments/' + item.id + '/restrictions',
          'POST', { version: item.version, hidden: !item.hidden, reason, requestId }), () => owner.load()), false, true),
      ]),
    ]);
  }
  function historyTarget(x) {
    if (x.target === 'wallet_adjustment') {
      if (x.result === 'success') return link(path('wallet', x.userId) + '?transactionId=' + x.reference, '交易 #' + x.reference);
      return btn('查看拒绝原因', async () => {
        try {
          const { data } = await api('/admin/wallet/adjustments/' + x.targetId);
          ops.dialog({ title: () => '调整单 #' + data.id, content: close => [
            line('会员', '#' + data.userId), line('原因', data.reason),
            line('结果', ops.errorText({ response: { errors: [{ code: data.failureCode }] } })),
            m('.ExtOps-actions', [btn('关闭', close), btn('核对钱包', () => {
              close();
              m.route.set(path('wallet', data.userId), { currencyId: data.currencyId });
            }, false, true)]),
          ] });
        } catch (e) { fail(e); }
      });
    }
    if (x.target === 'bounty' && x.reference && can('wallet.audit')) {
      return link(path('wallet', x.userId) + '?transactionId=' + x.reference, '退款交易 #' + x.reference);
    }
    const section = { report: 'reports', attachment: 'attachments', order: 'orders', invitation: 'invitations', achievement: 'activities', task: 'activities', grant: 'grants' }[x.target];
    return section ? link(path(section, x.targetId), '查看 #' + x.targetId) : '#' + x.targetId;
  }
  function panel(kind) {
    const staff = kind !== 'personal';
    return {
      oninit({ attrs }) {
        this.id = attrs.id;
        this.kind = kind;
        this.staff = staff;
        this.filters = ops.filters(kind);
        this.load();
      },
      onremove() { this.removed = true; },
      async load() {
        this.error = false;
        if (!this.id) {
          if (kind !== 'styles') list(this, '/admin/' + kind, ops.filters(kind, this.filters));
          return;
        }
        this.item = null;
        const url = kind === 'styles' ? '/admin/styles/versions/' + this.id + '/usage'
          : kind === 'attachments' ? '/admin/attachments/' + this.id : reportPath(staff, this.id);
        try { this.item = (await api(url)).data; }
        catch (e) { this.error = true; if (!this.removed) fail(e); }
        finally { m.redraw(); }
      },
      view() {
        if (this.id) {
          if (this.error) return btn('重新加载', () => this.load());
          if (!this.item) return m('p.ExtOps-empty', '正在加载…');
          return kind === 'reports' || !staff ? caseDetail(this, this.item) : targetDetail(this, this.item);
        }
        const f = this.filters;
        const member = (key, label) => ops.memberField(label, f[key], id => { f[key] = id; }, { scope: f });
        const style = kind === 'styles', files = kind === 'attachments', history = kind === 'history';
        const select = (field, options) => choices(Object.values(options)[0], f[field] || '', options, value => { f[field] = value; });
        return m('section.ExtOps-panel', [
          m('form.ExtOps-row.ExtOps-filters', { onsubmit: e => {
            e.preventDefault();
            if (style) { if (/^[1-9][0-9]*$/.test(f.id)) m.route.set(path('styles', f.id)); }
            else this.load();
          } }, [
            style ? input(f, 'id', '已发布的样式版本编号')
              : files ? [member('userId', '上传者'), input(f, 'id', '附件编号'),
                select('kind', { '': '全部类型', image: '图片', audio: '音频', document: '文档' }),
                select('restricted', { '': '全部状态', true: '已限用', false: '可用' })]
              : history ? [member('actorId', '操作人'), member('userId', '会员'), input(f, 'targetId', '对象编号'),
                select('action', { '': '全部操作', ...operations }), select('result', { '': '全部结果', success: '成功', rejected: '已拒绝' }),
                dateRange(f)]
              : [select('status', { '': '待处理与复核', all: '全部状态', ...statuses }),
                select('type', { '': '全部类型', ...types }), member('assigneeId', '处理人'),
                dateRange(f)],
            m('.ExtOps-actions', [
              m('button.Button.Button--primary', style ? '查看影响' : '筛选'),
              !style && btn('清除', () => { this.filters = {}; this.load(); }),
            ]),
          ]),
          rows(this.page, x => m('.ExtOps-item', { key: x.id }, history ? [
            m('span', [m('strong', operations[x.action] || x.action), ' · 操作人 #' + x.actorId, m('small', time(x.createdAt))]),
            x.result === 'success' ? '成功' : '已拒绝', historyTarget(x),
          ] : files ? [
            m('span', [link(path(kind, x.id), x.name || x.id), m('small', '上传者 #' + x.userId + ' · ' + time(x.uploadedAt))]),
            x.restricted ? '已限用' : '可用',
          ] : [m('span', [link(path(kind, x.id), types[x.type] + ' · #' + x.id), m('small', time(x.updatedAt))]),
            x.total + ' 次举报', statuses[x.status]])),
        ]);
      },
    };
  }
  ops.register('reports', '举报', panel('reports'));
  ops.register('attachments', '附件', panel('attachments'));
  ops.register('styles', '样式', panel('styles'));
  ops.register('history', '操作记录', panel('history'));
  app.initializers.add('local-ext-report', () => {
    const Page = flarum.reg.get('core', 'common/components/Page');
    const Detail = panel('personal');
    app.routes['ext.report'] = { path: '/reports/:id', component: class extends Page {
      view() { return m('.container.ExtOps.ExtPage', m(Detail, { id: m.route.param('id') })); }
    } };
  });
})();
module.exports = {};
