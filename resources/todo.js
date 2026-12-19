(() => {
  'use strict';
  app.initializers.add('local-ext-todo', () => {
    const Page = flarum.reg.get('core', 'common/components/Page');
    const Link = flarum.reg.get('core', 'common/components/Link');
    const boxes = { claims: '待领奖', todo: '待采纳', collaboration: '协作' };

    const Collaboration = {
      async oninit() {
        const actor = app.session.user;
        try {
          const { data } = await window.extOperations.api('/wiki/proposals/summary');
          if (!this.removed && app.session.user === actor) {
            this.counts = data;
            m.redraw();
          }
        } catch {
          // Counts are optional. The destinations stay available when a count cannot be read.
        }
      },
      onremove() { this.removed = true; },
      view() {
        const proposals = (box, label, count) => m(Link, {
          href: app.route('ext.wiki.proposals', { box, status: box === 'mine' ? 'all' : 'open' }),
          className: 'Button Button--link',
        }, [label, count ? m('span.ExtTodo-count', count) : null]);
        return m('.ExtTodo-collaboration', [
          m('section', [
            m('h2', '修订提案'),
            m('nav.ExtTodo-proposals[aria-label=修订提案]', [
              proposals('todo', '待我处理', this.counts?.todo),
              proposals('mine', '我提交的'),
              app.forum.attribute('extCanReviewWiki') && proposals('unassigned', '待认领', this.counts?.unassigned),
            ]),
          ]),
          window.ExtAssignments.inbox(),
        ]);
      },
    };

    class TodoPage extends Page {
      oninit(vnode) {
        super.oninit(vnode);
        app.setTitle('待办');
      }
      view() {
        const viewer = app.session.user?.id();
        if (!viewer) return m('p.ExtOps-empty', '登录后查看待办。');
        const requested = m.route.param('box');
        const box = Object.hasOwn(boxes, requested) ? requested : 'claims';
        const panel = box === 'claims' ? window.ExtCommunity.PendingClaims
          : box === 'todo' ? window.ExtCommunity.BountyList : Collaboration;
        return m('.ExtPage.ExtActivity.ExtTodo.container', [
          m('header.ExtPage-header', [
            m('.ExtPage-heading', m('h1', '待办')),
            m('nav.ExtPage-tabs[aria-label=待办]', Object.entries(boxes).map(([key, title]) => m(Link, {
              href: app.route('ext.todo', key === 'claims' ? {} : { box: key }),
              className: 'Button', 'aria-current': key === box ? 'page' : undefined,
            }, title))),
          ]),
          m('.ExtActivity-body', m(panel, { key: viewer + ':' + box, todo: box === 'todo' })),
        ]);
      }
    }
    app.routes['ext.todo'] = { path: '/todo', component: TodoPage };
  });
})();
module.exports = {};
