(() => {
  'use strict';

  const { api, button, createPagedList, notifyError, notifySuccess } = window.ExtCommunity;
  const request = (path, method) => api(path, method, undefined, { showError: () => false });
  const saving = new Set();

  async function bookmark(id, save, done) {
    if (saving.has(id)) return;
    const user = app.session.user;
    saving.add(id);
    try {
      const { data } = await request('/posts/' + id + '/bookmark', save ? 'PUT' : 'DELETE');
      if (user !== app.session.user) return;
      app.store.getById('posts', id)?.pushData({ attributes: { extBookmarked: data.bookmarked } });
      done?.();
      notifySuccess(save ? '已加入帖子书签。' : '已移除书签。');
    } catch (error) {
      if (user === app.session.user) notifyError(error.status === 404 ? '此楼层已不可用。' : '更新书签失败，请重试。');
    } finally {
      saving.delete(id);
      m.redraw();
    }
  }

  const reg = flarum.reg;
  const core = id => reg.get('core', id);

  async function editVersion(post, detail, current) {
    const composer = app.composer;
    const attrs = { post, extPostExpectedRevision: detail.headId, extPostRestoreRevision: detail.id };
    try {
      if (!await composer.load(() => reg.asyncModuleImport('flarum/forum/components/EditPostComposer'), attrs)) return;
      const body = composer.body;
      await composer.show();
      await composer.editorReady();
      if (!current() || composer.body !== body || body?.attrs.post !== post) return;
      composer.editor.insertBetween(0, composer.fields.content().length, detail.snapshot.content, false);
    } catch {
      if (current()) notifyError('无法打开帖子编辑器，请重试。');
    }
  }

  function history(post) {
    const user = app.session.user;
    const current = () => user === app.session.user && post.exists && !post.isHidden() && post.canEdit();
    const original = post.content();
    window.ExtCommunity.openTextHistory({
      path: '/posts/' + post.id() + '/history', current, dirty: () => false,
      original: () => ({ content: original, tagIds: [] }),
      snapshot: detail => ({ content: detail.snapshot.content, tagIds: [] }),
      renderText: detail => window.ExtCommunity.readingPost({ post, revision: detail.id, source: detail.snapshot.content }),
      warning: detail => detail.currentContent !== original ? '帖子已有更新，请重新载入后再比较。' : '',
      apply: detail => {
        if (detail.currentContent !== original || post.content() !== original) {
          notifyError('帖子已有更新，请重新载入后再编辑。');
          return false;
        }
        editVersion(post, detail, current);
      },
    });
  }

  app.initializers.add('local-ext-post-tools', () => {
    const { extend } = core('common/extend');
    const Button = core('common/components/Button');
    const Link = core('common/components/Link');
    const Page = core('common/components/Page');

    reg.onLoad('core', 'forum/utils/PostControls', module => {
      extend(module.default ?? module, 'userControls', (items, post) => {
        if (!app.session.user || post.contentType() !== 'comment' || post.isHidden()) return;
        const saved = post.attribute('extBookmarked');
        if (saved !== undefined) {
          items.add('ext-bookmark', m(Button, {
            icon: saved ? 'fas fa-bookmark' : 'far fa-bookmark', disabled: saving.has(post.id()),
            onclick: () => bookmark(post.id(), !saved),
          }, saved ? '移除书签' : '添加书签'));
        }
        if (post.canEdit() && post.editedAt() && (post.number() !== 1 || !post.discussion()?.attribute('extDocumentType'))) {
          items.add('ext-post-history', m(Button, { icon: 'fas fa-history', onclick: () => history(post) }, '编辑历史'));
        }
      });
    });
    reg.onLoad('core', 'forum/components/EditPostComposer', module => {
      extend((module.default ?? module).prototype, 'data', function (data) {
        const { extPostExpectedRevision, extPostRestoreRevision } = this.attrs;
        if (extPostRestoreRevision) Object.assign(data, { extPostExpectedRevision, extPostRestoreRevision });
      });
    });

    class Bookmarks extends Page {
      oninit(vnode) {
        super.oninit(vnode);
        app.setTitle('帖子书签 · 书签与收藏');
        this.sync();
      }
      onbeforeupdate(vnode) {
        this.sync();
        return super.onbeforeupdate?.(vnode);
      }
      onremove(vnode) {
        this.removed = true;
        super.onremove(vnode);
      }
      sync() {
        const viewer = app.session.user;
        if (this.list && this.viewer === viewer) return;
        this.viewer = viewer;
        const list = createPagedList(cursor => request('/bookmarks' + (cursor ? '?cursor=' + cursor : '')),
          () => !this.removed && this.list === list && app.session.user === viewer);
        this.list = list;
        if (viewer) list.load().then(() => m.redraw());
      }
      row(row) {
        const list = this.list;
        const remove = event => {
          const element = event.currentTarget;
          const line = element.closest('li');
          const next = line.nextElementSibling ?? line.previousElementSibling;
          const fallback = line.closest('.ExtSaved').querySelector('[aria-current]');
          const focused = document.activeElement === element;
          return bookmark(row.id, false, () => {
            if (this.removed || this.list !== list) return;
            list.replace(list.items.filter(item => item.id !== row.id));
            if (!list.items.length && list.nextCursor) list.load(list.nextCursor).then(m.redraw);
            if (focused && (document.activeElement === element || document.activeElement === document.body)) {
              (next?.querySelector('a, button') ?? fallback)?.focus({ preventScroll: true });
            }
          });
        };
        const label = '移除书签' + (row.title ? ' · ' + row.title : '');
        return m('li.ExtSaved-bookmark', { key: row.id }, [
          m('.ExtSaved-title', [
            row.discussionId ? m(Link, { href: app.route('discussion.near', { id: row.discussionId, near: row.number }) },
              row.title + ' · #' + row.number) : m('span', '此楼层已不可用'),
            m('small', ['收藏于 ', window.ExtCommunity.savedDate(row.savedAt)]),
          ]),
          m(Button, { icon: 'fas fa-bookmark', className: 'Button Button--icon ExtSaved-remove',
            title: label, 'aria-label': label, disabled: list.busy || saving.has(row.id), onclick: remove }),
        ]);
      }
      view() {
        const list = this.list;
        const writing = saving.size > 0 && list.items?.some(row => saving.has(row.id));
        return m('.ExtPage.ExtSaved.container', [
          window.ExtCommunity.savedHeader('ext.bookmarks'),
          this.viewer ? [
            list.items?.length ? window.ExtEditorial?.batch(list.items) : null,
            list.items?.length ? m('ul.ExtSaved-list', list.items.map(row => this.row(row))) : null,
            list.busy ? m('p[role=status]', '正在读取书签…') : null,
            list.failure ? button('重试', () => list.retry().then(m.redraw), list.busy || writing)
              : list.nextCursor ? button('加载更多', () => list.load(list.nextCursor).then(m.redraw), list.busy || writing)
              : !list.busy && !list.items?.length ? m('p.ExtSaved-empty', '还没有书签。可从楼层菜单添加。') : null,
          ] : window.ExtCommunity.savedLogin(),
        ]);
      }
    }

    app.routes['ext.bookmarks'] = { path: '/bookmarks', component: Bookmarks };
  });
})();

module.exports = {};
