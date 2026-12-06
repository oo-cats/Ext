(() => {
  'use strict';

  const registry = flarum.reg;
  const whenLoaded = (id, install) => registry.onLoad('core', id, module => install(module.default ?? module));
  const types = {
    extTaskNotice: { label: '任务', icon: 'fas fa-flag', route: 'ext.activities.task', fallback: 'ext.activities' },
    extAchievementNotice: { label: '成就', icon: 'fas fa-medal', route: 'ext.activities.achievement', fallback: 'ext.activities.achievements' },
    extWalletNotice: { label: '钱包', icon: 'fas fa-wallet', route: 'ext.wallet', fallback: 'ext.wallet' },
  };

  app.initializers.add('local-ext-member-notices', () => {
    const model = registry.get('core', 'common/Model');
    app.store.models['ext-member-notices'] = model.default ?? model;

    whenLoaded('forum/components/NotificationGrid', Grid => {
      const { extend } = registry.get('core', 'common/extend');
      extend(Grid.prototype, 'notificationTypes', items => {
        for (const [name, { label, icon }] of Object.entries(types)) items.add(name, { name, label, icon });
      });
    });
    whenLoaded('forum/components/Notification', Notification => {
      for (const [type, settings] of Object.entries(types)) {
        app.notificationComponents[type] = class extends Notification {
          icon() { return settings.icon; }
          content() { return this.attrs.notification.content()?.title ?? settings.label; }
          excerpt() { return this.attrs.notification.content()?.detail || null; }
          href() {
            const { route, routeParams } = this.attrs.notification.content() ?? {};
            return route === settings.route ? app.route(route, routeParams) : app.route(settings.fallback);
          }
        };
      }
    });
  });
})();

module.exports = {};
