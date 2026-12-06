(() => {
  'use strict';
  const registry = flarum.reg;

  app.initializers.add('local-ext-lua-notices', () => {
    registry.onLoad('core', 'forum/components/Notification', module => {
      const Notification = module.default ?? module;
      app.notificationComponents.extLuaWorkflow = class extends Notification {
        icon() { return 'fas fa-bell'; }
        href() { return app.route('discussion', { id: this.attrs.notification.content().discussionId }); }
        content() { return '有一条论坛管理通知邀请你查看主题'; }
        excerpt() { return null; }
      };
    });
  });
})();

module.exports = {};
