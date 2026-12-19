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

  function statusChoices(state, text, selected) {
    return m('.ExtWiki-collection-status', { role: 'group', 'aria-label': text[0] },
      choices.map((choice, index) => {
        const checked = selected === choice;
        const label = text[index + 1];
        return m('button.ExtWiki-collection-choice[type=button]', {
          key: choice, 'aria-pressed': String(checked), 'aria-disabled': state.changes ? 'true' : undefined,
          title: checked ? '再次点击清除状态' : label,
          onclick: () => save(state, { status: checked ? null : choice }),
        }, label);
      }));
  }

  function draw(state) {
    const { preview, value, error, changes, announcement } = state;
    if (value?.enabled === false) {
      state.node.hidden = true;
      m.render(state.mount, null);
      return;
    }
    let controls;
    if (preview) {
      const action = state.kind ? '收藏并记录' + labels[state.kind][0] : '收藏此条目';
      controls = m('span.ExtWiki-collection-note', '发布后可' + action + '。');
    } else if (state.viewer === null) {
      controls = [
        m('span.ExtWiki-collection-label', state.kind ? labels[state.kind][0] : '个人收藏'),
        m('button.Button.Button--link.ExtWiki-collection-login[type=button]', {
          onclick: () => app.modal.show(() => flarum.reg.asyncModuleImport('flarum/forum/components/LogInModal')),
        }, state.kind ? '登录后记录' : '登录后收藏'),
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
      const { status, favorite } = { ...value, ...changes };
      controls = [
        m('span.ExtWiki-collection-label', [
          text ? text[0] : '个人收藏',
          m('span.ExtWiki-collection-privacy', { title: '默认仅自己可见' }, [
            m('i.fas.fa-lock', { 'aria-hidden': 'true' }),
            m('span.sr-only', '默认仅自己可见'),
          ]),
        ]),
        text ? statusChoices(state, text, status) : null,
        value.episodes ? window.ExtWikiLibrary.episode(value, !!changes, value => save(state, { episode: value })) : null,
        value.hasPreviousStatus ? m('button.Button.Button--link[type=button]', {
          disabled: !!changes, onclick: () => save(state, { status: null }),
        }, '清除旧状态') : null,
        m('button.Button.ExtWiki-collection-favorite[type=button]', {
          'aria-pressed': String(favorite), 'aria-disabled': changes ? 'true' : undefined,
          onclick: () => save(state, { favorite: !value.favorite }),
        }, [m('i', { className: `${favorite ? 'fas' : 'far'} fa-heart`, 'aria-hidden': 'true' }), '喜爱']),
        m('span.sr-only[role=status]', changes ? '正在保存…' : announcement),
      ];
    }
    m.render(state.mount, m('section.ExtWiki-collection', { 'aria-label': '个人收藏', 'aria-busy': String(!!changes || !!state.loading) }, controls));
  }

  async function load(state) {
    if (state.loading || !active(state)) return;
    state.loading = true;
    state.error = false;
    draw(state);
    try {
      const first = window.ExtWikiLibrary.initial(state.entry, 'collection');
      state.value = first ? (await first ?? { enabled: false }) : await request(state.entry, 'GET');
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
        : Object.hasOwn(changes, 'episode') ? '进度已更新' : (state.value.favorite ? '已标记喜爱' : '已取消喜爱');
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

  function render(root, { entry, preview, anchor }) {
    const previous = records.get(root);
    if (!anchor || (!entry && !preview)) return reset(root, previous);

    const { node, kind } = anchor;
    const actor = preview ? null : viewer();
    if (previous && previous.entry === entry && previous.viewer === actor && previous.preview === !!preview
      && previous.kind === kind && previous.mount.parentNode === node) return;

    reset(root, previous);
    const state = { root, entry, node, kind, viewer: actor, preview: !!preview, mount: document.createElement('div') };
    records.set(root, state);
    node.hidden = false;
    node.replaceChildren(state.mount);
    if (actor === null) draw(state);
    else load(state);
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
