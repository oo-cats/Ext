(() => {
  'use strict';

  app.initializers.add('local-ext-member-data', () => {
    const { extend } = flarum.reg.get('core', 'common/extend');
    const Link = flarum.reg.get('core', 'common/components/Link');

    function requestSection(event) {
      const native = event.currentTarget.closest('.SettingsPage')?.querySelector('.Settings-gdpr');
      if (!native) return window.ExtCommunity.notifyError('当前没有可用的数据申请入口。');
      native.scrollIntoView({ block: 'center' });
      native.setAttribute('tabindex', '-1');
      native.focus({ preventScroll: true });
    }

    const Overview = {
      view({ attrs: { user, hasRequests } }) {
        if (user.id() !== app.session.user?.id()) return null;
        const profile = { username: user.slug() };
        const link = (name, label, params) => app.routes[name] ? m(Link, { href: app.route(name, params) }, label) : null;
        const row = (title, description, ...links) => m('li', [
          m('div', [m('strong', title), m('p', description)]),
          links.some(Boolean) && m('.ExtMemberData-links', links),
        ]);
        const requests = hasRequests();
        return m('details.ExtMemberData', [
          m('summary', [m('strong', '我的数据'), m('span', '管理入口、导出范围和注销影响')]),
          m('.ExtMemberData-body', [
            m('p', requests ? '论坛提供个人数据申请。申请前请核对包含的项目，以下内容未全部接入导出。'
              : '本站未开放自助导出或注销。如需申请，请联系管理员。'),
            requests && m('button.Button[type=button]', { onclick: requestSection }, '前往数据申请'),
            m('p', '以下说明适用于删除账号。匿名化会保留账号记录，数据处理方式和保留期限请向管理员确认。'),
            m('ul', [
              row('私有草稿与书签', '发帖草稿和帖子书签会随账号删除。请提前保存需要的文字。',
                link('ext.drafts', '草稿箱'), link('ext.bookmarks', '帖子书签')),
              row('附件与音乐', '个人目录会删除，文件会解除账号归属。仍被引用或与他人共用的文件可能继续显示。',
                link('ext.attachments', '我的附件')),
              row('Wiki 收藏与进度', '收藏、观看或游玩进度、关注和个人评分会随账号删除。',
                link('ext.wiki.library', '条目与关注')),
              row('公开内容与署名', '帖子和修订记录需单独核对。在线段落署名按现有账号显示，已下载的 PDF 仍可能保留原署名。',
                link('user.posts', '我的帖子', profile), link('ext.wiki.proposals', '我的修订', { box: 'mine', status: 'all' })),
              row('个人主页与样式', '主页、展柜和主页历史会清除。已发布的样式会解除作者关联，其他成员仍可能使用。',
                link('ext.profile.edit', '编辑主页', profile),
                app.forum.attribute('extCanDesignStyles') && link('ext.styles.edit', '样式设计')),
              row('画板与弹幕', '画稿草稿会删除。已发布的图层和弹幕会解除作者关联，内容可能保留。',
                app.forum.attribute('extCanvas')?.canDraw && link('ext.canvas.edit', '画板')),
              row('邀请码与权益', '邀请记录会解除与你的账号的关联。订单和权益记录可能保留，注销前请先处理未完成的退款。',
                link('ext.shop.backpack', '背包', profile), link('ext.shop.orders', '购买记录')),
              row('钱包与奖励', '删除账号不会自动退款或冲销交易。账本、领奖和成就记录可能保留。',
                link('ext.wallet', '钱包流水'), link('ext.activities', '任务'), link('ext.activities.achievements', '成就')),
            ]),
            m('p', '播放器音量和循环模式等偏好保存在浏览器中，可在浏览器的站点数据设置中清除。'),
          ]),
        ]);
      },
    };

    flarum.reg.onLoad('core', 'forum/components/SettingsPage', module => {
      extend((module.default ?? module).prototype, 'settingsItems', function (items) {
        if (this.user && this.user.id() === app.session.user?.id()) {
          items.add('extMemberData', m(Overview, {
            user: this.user,
            hasRequests: () => items.has('dataItems') && app.forum.attribute('erasureAnonymizationAllowed') != null,
          }), 95);
        }
      });
    });
  });
})();
module.exports = {};
