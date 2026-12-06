(() => {
  'use strict';

  const records = new WeakMap();
  const viewer = () => app.session.user?.id() ?? null;
  const labels = {
    watch: ['观看状态', '想看', '在看', '看过', '搁置', '抛弃'],
    play: ['游玩状态', '想玩', '在玩', '玩过', '搁置', '抛弃'],
  };
  const choices = ['planned', 'watching', 'completed', 'paused', 'dropped'];
  const request = (entry, method, body) => app.request({
    url: `${app.forum.attribute('apiUrl')}/ext/wiki/entries/${entry}/collection`,
    method, body, background: true, errorHandler() {},
  }).then(response => response.data);
  const unavailable = error => [403, 404].includes(Number(error?.status));

  function active(state) {
    return records.get(state.root) === state && state.mount.isConnected && viewer() === state.viewer;
  }

  function currentStatus(state) {
    return state.changes && Object.hasOwn(state.changes, 'status') ? state.changes.status : state.value.status;
  }

  function draw(state) {
    const { preview, value, error, changes, announcement } = state;
    let controls;
    if (preview) {
      controls = m('span.ExtWiki-collection-note', '发布后，成员可在这里管理自己的收藏。');
    } else if (state.viewer === null) {
      controls = [
        m('span.ExtWiki-collection-note', '登录后可管理个人收藏。'),
        m('button.Button.Button--link.ExtWiki-collection-login[type=button]', {
          onclick: () => app.modal.show(() => flarum.reg.asyncModuleImport('flarum/forum/components/LogInModal')),
        }, '登录'),
      ];
    } else if (error === 'unavailable') {
      controls = m('span.ExtWiki-collection-note[role=status]', '此条目暂不可收藏。');
    } else if (error) {
      controls = [
        m('span.ExtWiki-collection-note[role=status]', '个人收藏加载失败。'),
        m('button.Button[type=button]', { onclick: () => load(state) }, '重试'),
      ];
    } else if (!value) {
      controls = m('span.ExtWiki-collection-note[role=status]', '正在加载个人收藏…');
    } else {
      const text = labels[value.kind];
      controls = [
        text ? m('label.ExtWiki-collection-status', [
          m('span', text[0]),
          m('select.FormControl', {
            value: currentStatus(state) ?? '',
            'aria-disabled': changes ? 'true' : undefined,
            onchange: event => {
              if (state.changes) event.currentTarget.value = currentStatus(state) ?? '';
              else save(state, { status: event.currentTarget.value || null });
            },
          }, [m('option', { value: '' }, value.status ? '清除状态' : '未设置'),
            ...choices.map((choice, index) => m('option', { value: choice }, text[index + 1]))]),
        ]) : null,
        m('button.Button.ExtWiki-collection-favorite[type=button]', {
          'aria-pressed': String(value.favorite), 'aria-disabled': changes ? 'true' : undefined,
          onclick: () => save(state, { favorite: !value.favorite }),
        }, [m('i', { className: `${value.favorite ? 'fas' : 'far'} fa-heart`, 'aria-hidden': 'true' }), '喜爱']),
        m('span.ExtWiki-collection-privacy', '仅自己可见'),
        m('span.sr-only[role=status]', changes ? '正在保存…' : announcement),
      ];
    }
    m.render(state.mount, m('section.ExtWiki-collection', { 'aria-label': '个人收藏' }, controls));
  }

  async function load(state) {
    if (state.loading || !active(state)) return;
    state.loading = true;
    state.error = false;
    draw(state);
    try {
      state.value = await request(state.entry, 'GET');
    } catch (error) {
      state.error = unavailable(error) ? 'unavailable' : 'retry';
    } finally {
      state.loading = false;
      if (active(state)) draw(state);
    }
  }

  async function save(state, changes) {
    if (state.changes || !active(state)) return;
    state.changes = changes;
    state.announcement = '';
    draw(state);
    try {
      state.value = await request(state.entry, 'PATCH', changes);
      state.announcement = Object.hasOwn(changes, 'status')
        ? (state.value.status === null ? '已清除状态' : '状态已更新')
        : (state.value.favorite ? '已标记喜爱' : '已取消喜爱');
    } catch (error) {
      if (unavailable(error)) {
        state.value = null;
        state.error = 'unavailable';
      } else if (active(state)) app.alerts.show({ type: 'error' }, '个人收藏保存失败，请重试。');
    } finally {
      state.changes = null;
      if (active(state)) draw(state);
    }
  }

  function render(root, { entry, isWiki, preview }) {
    let state = records.get(root);
    if (isWiki && (entry || preview)) {
      const markers = [...root.querySelectorAll('.ExtWiki-component[data-component="collection"]')];
      const [anchor] = markers;
      for (const marker of markers) marker.hidden = marker !== anchor;
      if (!preview || anchor) {
        const actor = preview ? null : viewer();
        const known = state && state.entry === entry && state.viewer === actor && state.preview === !!preview;
        if (!known) {
          reset(root, state);
          state = { root, entry, viewer: actor, preview: !!preview, mount: document.createElement('div') };
          records.set(root, state);
        }
        if (state.mount.parentNode !== (anchor ?? root)) {
          if (anchor) anchor.replaceChildren(state.mount);
          else root.prepend(state.mount);
        }
        if (!known) {
          if (actor === null) draw(state);
          else load(state);
        }
        return;
      }
    }
    reset(root, state);
  }

  function reset(root, state) {
    if (!state) return;
    records.delete(root);
    m.render(state.mount, null);
    state.mount.remove();
  }

  window.ExtWikiCollection = { render };
})();

module.exports = {};
