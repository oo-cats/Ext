(() => {
  'use strict';

  const registry = flarum.reg;
  const likeGroups = new WeakMap();
  const installed = new WeakSet();
  const reading = new WeakSet();

  function groupUnreadLikes(pages) {
    const groups = new Map();
    return pages.map(page => ({
      ...page,
      items: page.items.filter(notification => {
        if (notification.contentType() !== 'postLiked') return true;
        likeGroups.delete(notification);
        const post = notification.subject();
        if (notification.isRead() || !post) return true;
        const id = post.id();
        if (groups.has(id)) {
          groups.get(id).push(notification);
          return false;
        }
        const group = [notification];
        groups.set(id, group);
        likeGroups.set(notification, group);
        return true;
      }),
    }));
  }

  function installLikeComponent(Component, override) {
    installed.add(Component);
    override(Component.prototype, 'content', function (original) {
      const group = likeGroups.get(this.attrs.notification);
      if (!group || group.length === 1) return original();
      const name = this.attrs.notification.fromUser()?.displayName();
      return name ? `${name}等 ${group.length} 人赞了你的帖子` : `${group.length} 人赞了你的帖子`;
    });
    override(Component.prototype, 'markAsRead', function (original) {
      const group = likeGroups.get(this.attrs.notification);
      original();
      const user = app.session.user;
      if (!group || !user) return;
      for (const notification of group.slice(1)) {
        if (notification.isRead() || reading.has(notification)) continue;
        reading.add(notification);
        user.pushAttributes({ unreadNotificationCount: Math.max(0, (user.unreadNotificationCount() ?? 0) - 1) });
        notification.save({ isRead: true }).catch(() => {
          if (app.session.user === user && !notification.isRead()) {
            user.pushAttributes({ unreadNotificationCount: (user.unreadNotificationCount() ?? 0) + 1 });
          }
        }).finally(() => reading.delete(notification));
      }
    });
  }

  app.initializers.add('local-ext-social-notifications', () => {
    const { override } = registry.get('core', 'common/extend');
    registry.onLoad('core', 'forum/components/NotificationList', module => {
      const List = module.default ?? module;
      override(List.prototype, 'content', function (original, state) {
        const Like = app.notificationComponents.postLiked;
        if (!Like) return original(state);
        if (!installed.has(Like)) installLikeComponent(Like, override);
        const pages = groupUnreadLikes(state.getPages());
        return original({
          hasItems: () => state.hasItems(),
          isLoadingNext: () => state.isLoadingNext(),
          getPages: () => pages,
        });
      });
    });
  });
})();

module.exports = {};
