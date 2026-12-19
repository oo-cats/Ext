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
    override(Component.prototype, 'markAsRead', async function (original) {
      const notice = this.attrs.notification;
      const user = app.session.user;
      if (notice.isRead() || reading.has(notice)) return;
      const group = likeGroups.get(notice);
      if (!group || !user) return original();
      group.forEach(item => reading.add(item));
      try {
        // Core reads all likes on this post in one PATCH and restores the first model on failure.
        await notice.save({ isRead: true });
        if (app.session.user !== user) return;
        for (const item of group) {
          if (!item.isRead()) item.pushAttributes({ isRead: true });
        }
        const count = notice.attribute('extUnreadNotificationCount');
        if (Number.isInteger(count)) {
          user.pushAttributes({ unreadNotificationCount: Math.min(count, user.unreadNotificationCount() ?? count) });
        }
        m.redraw();
      } catch {
        // Flarum reports the request error. Other rows and the counter are still unchanged.
      } finally {
        group.forEach(item => reading.delete(item));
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
