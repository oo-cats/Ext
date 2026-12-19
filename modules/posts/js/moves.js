(() => {
  'use strict';

  const reg = flarum.reg;
  const { api, btn, can, fail, line } = window.extOperations;
  const { notifyError, notifySuccess } = window.ExtCommunity;
  const route = item => app.route('discussion.near', { id: item.discussionId, near: item.number });

  function move(post) {
    const source = post.discussion();
    const endpoint = '/posts/' + post.id() + '/moves';
    let discussionId = '', reason = '', busy = false, preview;
    const submit = async close => {
      if (busy) return;
      busy = true;
      try {
        if (!preview) {
          preview = (await api(endpoint + '/preview', 'POST', { discussionId, reason: reason.trim() })).data;
          return;
        }
        const { data } = await api(endpoint, 'POST', { token: preview.token });
        close();
        const through = Math.max(...preview.items.map(item => item.number), Number(source.attribute('extMovedThrough')) || 0);
        source.pushData({ attributes: { extMovedThrough: through } });
        notifySuccess('已移动 ' + data.count + ' 条回复。');
        m.route.set(route(data));
      } catch (error) {
        const code = error?.response?.errors?.[0]?.code;
        if (code === 'move_unavailable') {
          preview = null;
          notifyError('不能移动这组回复。请检查两个讨论的标签、权限和回复状态。');
        } else {
          if (code === 'target_changed') preview = null;
          fail(error);
        }
      } finally {
        busy = false;
        m.redraw();
      }
    };

    window.extOperations.dialog({
      title: () => preview ? '确认移动回复' : '移动回复',
      content: close => preview ? [
        line('从', preview.source), line('移至', preview.target),
        line('标签', preview.tags.join(' / ') || '未分类'), line('数量', preview.items.length + ' 条'),
        m('details', [m('summary', '查看楼号变化'), preview.items.map(item => line('#' + item.number, '→ #' + item.newNumber))]),
        preview.detach && m('p', '选中回复将成为顶层回复。下级回复保留嵌套关系。'),
        line('通知作者的原因', preview.reason),
        m('.ExtOps-actions', [btn('返回修改', () => { preview = null; }, busy), btn('确认移动', () => submit(close), busy, true)]),
      ] : [
        m('p', '将第 ' + post.number() + ' 楼及下级回复移至同标签普通讨论的末尾。原链接将跳转到新楼层。'),
        m('label.ExtOps-field', ['目标讨论编号', m('input.FormControl[inputmode=numeric]', {
          value: discussionId, disabled: busy, maxlength: 10, oninput: e => { discussionId = e.target.value.trim(); },
        })]),
        m('label.ExtOps-field', ['移动原因（将通知作者）', m('textarea.FormControl', {
          value: reason, disabled: busy, rows: 3, maxlength: 300, oninput: e => { reason = e.target.value; },
        })]),
        m('.ExtOps-actions', [btn('取消', close, busy), btn('预览移动', () => submit(close),
          busy || !reason.trim() || !/^[1-9]\d*$/.test(discussionId) || discussionId === source.id(), true)]),
      ],
    });
  }

  app.initializers.add('local-ext-move-replies', () => {
    const { extend, override } = reg.get('core', 'common/extend');
    const Button = reg.get('core', 'common/components/Button');
    reg.onLoad('core', 'forum/utils/PostControls', mod => {
      extend(mod.default ?? mod, 'moderationControls', (items, post) => {
        const discussion = post.discussion();
        if (!can('posts.move') || !discussion || discussion.attribute('extDocumentType') || !discussion.canReply()
            || post.contentType() !== 'comment' || post.isHidden() || post.number() <= 1 || !post.canHide() || !post.canEdit()) return;
        items.add('ext-move-branch', m(Button, { icon: 'fas fa-share', onclick: () => move(post) }, '移动回复'));
      });
    });
    reg.onLoad('core', 'forum/states/PostStreamState', mod => {
      override((mod.default ?? mod).prototype, 'goToNumber', function (original, number, ...args) {
        const discussion = this.discussion;
        const n = Number(number);
        const max = Number(discussion.attribute('extMovedThrough'));
        const key = m.route.get();
        if (!(n > 1 && n <= max) || Number(m.route.param('near')) !== n || this.posts().some(p => p?.number() === n)) {
          return original(number, ...args);
        }
        const actor = app.session.user;
        return api('/posts/redirects/' + discussion.id() + '/' + n).then(({ data }) => {
          if (m.route.get() !== key || actor !== app.session.user) return;
          if (!data) return original(number, ...args);
          m.route.set(route(data) + location.hash, {}, { replace: true });
        }, () => original(number, ...args));
      });
    });
  });
})();

module.exports = {};
