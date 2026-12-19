(() => {
  'use strict';
  const { api, button, field, notifyError, createPagedList } = window.ExtCommunity;
  const duration = item => item.days ? item.days + ' 天' : '永久';
  const Picker = {
    onremove() { this.closed = true; clearTimeout(this.timer); },
    async search(cursor) {
      if (!cursor) {
        const q = (this.term || '').trim();
        const list = createPagedList(after => api('/admin/shop/grant-products?' + new URLSearchParams({
          q, limit: '6', ...(after ? { cursor: after } : {}),
        }), 'GET', undefined, { showError: () => false }), () => !this.closed && this.list === list);
        this.list = list;
      }
      await this.fetchPage(this.list, cursor);
    },
    async fetchPage(list, cursor) {
      if (list.failure) await list.retry();
      else await list.load(cursor || null);
      if (this.closed || this.list !== list) return;
      if (list.failure) notifyError('无法读取商品，请确认拥有授予权益的权限后重试。');
      m.redraw();
    },
    view({ attrs: { params } }) {
      const chosen = params.productId;
      const list = this.list;
      const select = product => {
        clearTimeout(this.timer);
        for (const key of Object.keys(params)) delete params[key];
        Object.assign(params, { productId: product.id, revision: product.revision, label: product.name, days: product.days });
        this.list = null;
        this.editing = false;
      };
      return m('.ExtAdmin-stack.ExtRewardPicker', [
        chosen && m('.ExtAdmin-toolbar', [m('strong', params.label || '商品 #' + chosen), m('small', duration(params)),
          button(this.editing ? '取消' : '更换', () => {
            this.editing = !this.editing;
            if (this.editing) this.search();
          })]),
        (!chosen || this.editing) && [
          field('选择商品', this.term || '', value => {
            this.term = value;
            this.list = null;
            clearTimeout(this.timer);
            this.timer = setTimeout(() => { if (!this.closed) this.search(); }, 220);
          }, { type: 'search', maxlength: 100, placeholder: '按商品名称查找',
            onfocus: () => { if (!this.list) this.search(); } }),
          list?.items?.map(product => m('button.Button.ExtRewardPicker-option[type=button]', {
            key: product.id, onclick: () => select(product),
          }, [product.name, m('small', duration(product))])),
          list?.busy ? m('small[role=status]', '正在搜索…') : list?.failure ? button('重试', () => this.fetchPage(list))
            : list?.nextCursor ? button('更多商品', () => this.search(list.nextCursor))
            : list?.items?.length === 0 && m('small', '没有找到可授予的商品。'),
        ],
      ]);
    },
  };
  (window.ExtCommunity.rewardEditors ??= {})['shop.entitlement'] = params => m(Picker, { params });
})();
module.exports = {};
