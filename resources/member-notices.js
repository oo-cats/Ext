(() => {
  'use strict';

  const registry = flarum.reg;
  const whenLoaded = (id, install) => registry.onLoad('core', id, module => install(module.default ?? module));
  const types = {
    extWikiProposal: { label: '与我有关的修订', icon: 'fas fa-code-branch', route: 'ext.wiki.proposal', fallback: 'ext.wiki.proposals' },
    extWikiReview: { label: '待认领的修订', icon: 'fas fa-inbox', route: 'ext.wiki.proposals', fallback: 'ext.wiki.proposals' },
    extTaskNotice: { label: '任务', icon: 'fas fa-flag', route: 'ext.activities.task', fallback: 'ext.activities' },
    extAchievementNotice: { label: '成就', icon: 'fas fa-medal', route: 'ext.activities.achievement', fallback: 'ext.activities.achievements' },
    extWalletNotice: { label: '钱包', icon: 'fas fa-wallet', route: 'ext.wallet', fallback: 'ext.wallet' },
    extReportNotice: { label: '举报与复核', icon: 'fas fa-flag', route: 'ext.report', fallback: 'index' },
    extBountyDue: { label: '悬赏即将截止', icon: 'fas fa-clock', route: 'ext.todo', fallback: 'ext.todo' },
    extWikiIssue: { label: '月刊与约稿', icon: 'fas fa-newspaper', route: 'ext.wiki.edition', fallback: 'ext.wiki.editions' },
    extWikiUpdate: { label: '关注的文档', icon: 'fas fa-book-open', route: 'ext.wiki.history', fallback: 'ext.wiki.library' },
  };

  const reviews = {
    assigned: '请你审核修订', byline: '请确认你的段落署名', 'confirm-byline': '修订署名已全部确认',
    'request-changes': '修订收到修改意见', approve: '审核人已认可这份修订', comment: '修订有新留言',
    updated: '提案作者已更新修订', rebased: '修订已同步最新正文', 'request-review': '提案作者请求复核',
    merged: '修订已合并', closed: '修订已关闭',
  };

  app.initializers.add('local-ext-member-notices', () => {
    const model = registry.get('core', 'common/Model');
    app.store.models['ext-member-notices'] = model.default ?? model;

    whenLoaded('forum/components/NotificationGrid', Grid => {
      const { extend } = registry.get('core', 'common/extend');
      extend(Grid.prototype, 'notificationTypes', items => {
        for (const [name, { label, icon }] of Object.entries(types)) {
          if (name === 'extWikiReview' && !app.forum.attribute('extCanReviewWiki')) continue;
          items.add(name, { name, label, icon });
        }
      });
    });
    whenLoaded('forum/components/Notification', Notification => {
      for (const [type, settings] of Object.entries(types)) {
        app.notificationComponents[type] = class extends Notification {
          icon() { return settings.icon; }
          content() {
            if (type === 'extWikiReview') return '有修订等候认领';
            const data = this.attrs.notification.content() ?? {};
            if (type === 'extWikiProposal') return (reviews[data.action] ?? settings.label) + ' · #' + data.proposalId;
            return data.title ?? settings.label;
          }
          excerpt() { return this.attrs.notification.content()?.detail || null; }
          href() {
            if (type === 'extWikiReview') return app.route(settings.route, { box: 'unassigned', status: 'open' });
            if (type === 'extWikiProposal') {
              const { proposalId: id, action, eventId } = this.attrs.notification.content() ?? {};
              if (!id) return app.route(settings.fallback);
              if (action === 'byline') return app.route(settings.route, { id });
              const discussion = ['comment', 'request-changes', 'approve', 'closed'].includes(action);
              return app.route(settings.route, discussion ? { id, tab: 'discussion', event: eventId } : { id, tab: 'diff' });
            }
            const { route, routeParams } = this.attrs.notification.content() ?? {};
            if (type === 'extWikiIssue' && route === 'ext.wiki.manuscript') return app.route(route, routeParams);
            if (type === 'extReportNotice' && route === 'discussion.near') return app.route(route, routeParams);
            return route === settings.route ? app.route(route, routeParams) : app.route(settings.fallback);
          }
        };
      }
    });
  });
})();

module.exports = {};
