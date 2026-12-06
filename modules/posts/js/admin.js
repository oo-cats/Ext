(() => {
  'use strict';

  app.initializers.add('local-ext-posts', () => {
    app.registry.for('local-ext').registerSetting({
      setting: 'local-ext.postThemesEnabled',
      type: 'switch',
      label: '显示帖子主题',
      help: '关闭时所有楼层使用站点外观，已经选好的装备会保留。',
    });
    app.registry.for('local-ext').registerSetting({
      setting: 'local-ext.shortReplyDepth',
      type: 'number',
      label: '嵌套回复最大深度',
      help: '设为 0 时关闭新增嵌套回复。设为 1 时可在首帖或普通回复下发帖。从 2 开始可继续回复嵌套回复。',
      min: 0,
    });
    app.registry.for('local-ext').registerSetting({
      setting: 'local-ext.draftLimit',
      type: 'number',
      label: '每个账号的草稿数量上限',
      help: '所有类型的草稿共用此上限。设为 0 时暂停新建，已有草稿仍可编辑、发表或删除。',
      min: 0,
      max: 2147483647,
      step: 1,
    });
    app.registry.registerPermission({ icon: 'fas fa-star', label: '评价帖子', permission: 'local-ext.posts.rate' }, 'reply', -20);
    app.registry.registerPermission({ icon: 'fas fa-coins', label: '打赏帖子', permission: 'local-ext.posts.tip' }, 'reply', -21);
  });
})();

module.exports = {};
