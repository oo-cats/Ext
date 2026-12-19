(() => {
  'use strict';

  const cards = new WeakMap();
  const pendingReads = new Map();
  const destinations = { tail: '加入队尾', head: '加入队首', next: '插到当前曲目后' };
  const visibleTracks = 5;
  let player = {};
  let menuOwner;
  let serial = 0;

  const viewer = () => app.session.user?.id() ?? 'guest';
  const icon = name => m('i.fas.fa-' + name, { 'aria-hidden': 'true' });
  const actionLabel = ({ placement, play }) => {
    if (placement === 'replace') return '播放歌单';
    return play === 'now' ? '立即播放' : destinations[placement];
  };
  const live = state => state.node.isConnected && state.mount.parentNode === state.node
    && cards.get(state.node) === state && state.viewer === viewer();

  function request(path) {
    const key = viewer() + ':' + path;
    if (!pendingReads.has(key)) {
      pendingReads.set(key, app.request({
        url: app.forum.attribute('apiUrl') + '/ext/music/' + path, background: true, errorHandler() {},
      }).finally(() => pendingReads.delete(key)));
    }
    return pendingReads.get(key);
  }

  const readTracks = path => request(path).then(data => data.tracks);

  function tracklistSource({ postId, composer }) {
    const saved = postId ? app.store.getById('posts', String(postId)) : composer?.body?.attrs.post;
    const discussion = saved?.discussion();
    const revision = discussion?.attribute('extMusicPlaylistRevision');
    if (saved?.number() === 1 && Number.isInteger(revision) && revision > 0) {
      const path = 'discussions/' + discussion.id();
      const kind = discussion.attribute('extDocumentType') === 'music.playlist' ? 'playlist' : undefined;
      return { key: discussion.id() + ':' + revision, path, kind, load: () => readTracks(path) };
    }
  }

  function readFormattedList(node, limit) {
    let list = node.nextSibling;
    while (list?.nodeType === Node.TEXT_NODE && !list.textContent.trim()) list = list.nextSibling;
    if (list?.localName !== 'ol') return { error: '请在曲目列表下方用「1. 」开始有序列表。' };
    const tracks = [];
    const seen = new Map();
    for (const row of list.children) {
      const n = tracks.length + 1;
      if (n > limit) return { list, n, error: '歌单最多收录 ' + limit + ' 首曲目。' };
      const content = row.children.length === 1 && row.firstElementChild.localName === 'p' ? row.firstElementChild : row;
      const ref = content.firstElementChild;
      const title = ref?.querySelector('.ExtMusic-ref-title')?.textContent.trim();
      if (row.localName !== 'li' || content.children.length !== 1 || !ref?.matches('.ExtMusic-ref[data-kind="track"]') || !title
        || Array.from(content.childNodes).some(child => child !== ref && child.textContent.trim())) {
        return { list, n, error: '第 ' + n + ' 项只允许一个单曲引用。' };
      }
      if (ref.hasAttribute('data-play') || ref.hasAttribute('data-queue')) {
        return { list, n, error: '第 ' + n + ' 项含播放参数，请把参数写在曲目列表标记后。' };
      }
      const id = ref.dataset.target;
      if (seen.has(id)) return { list, n, error: '第 ' + n + ' 项与第 ' + seen.get(id) + ' 项重复。' };
      seen.set(id, n);
      tracks.push({ id, title });
    }
    return tracks.length < 2 ? { list, error: '歌单至少需要两首曲目。' } : { list, tracks };
  }

  function button(className, label, action, attrs = {}) {
    return m('button.Button.' + className + '[type=button]', {
      ...attrs, onclick: event => {
        event.redraw = false;
        action();
      },
    }, label);
  }

  function playbackState(id) {
    if (player.preview || player.currentId !== id) return '';
    if (player.failed) return '播放失败';
    if (player.starting) return '正在启动';
    return player.playing ? '正在播放' : '已暂停';
  }

  function statusFor(result, playback) {
    const parts = [];
    if (result.replaced) parts.push('已切换歌单，共 ' + result.added + ' 首');
    else if (result.added) parts.push('已加入 ' + result.added + ' 首');
    if (result.duplicates) parts.push(result.duplicates === 1 ? '已在队列' : result.duplicates + ' 首已在队列');
    if (result.full) parts.push('队列已满，' + result.full + ' 首未加入');
    if (playback === 'blocked') parts.push('浏览器等待播放操作');
    if (playback === 'failed') parts.push('播放失败，请重试');
    if (playback === 'unavailable') parts.push('没有可播放的曲目');
    if (parts.length) return parts.join(' · ');
    if (playback === 'superseded') return '';
    return playback === 'playing' ? '已开始播放' : '没有可加入的曲目';
  }

  async function submit(state, policy, { trackId, resumeId } = {}) {
    if (!live(state) || state.preview || state.busy) return;
    const ticket = {};
    if (policy.play === 'now') document.dispatchEvent(new CustomEvent('ext:music-play-intent', { detail: ticket }));
    if (menuOwner === state) menuOwner = null;
    state.busy = true;
    state.feedback = resumeId ? '正在启动播放…' : '正在读取音乐…';
    state.viewQueue = false;
    state.resumeId = null;
    draw(state);
    try {
      const detail = { ...policy, intent: ticket.intent };
      if (resumeId) {
        // Retry playback during the click gesture using the already committed queue entry.
        detail.resumeId = resumeId;
      } else {
        const tracks = await state.load();
        if (!live(state)) return;
        if (state.expanded) {
          state.tracks = tracks;
          state.readFailed = false;
        }
        detail.tracks = (trackId ? tracks.filter(track => track.id === trackId) : tracks)
          .filter(track => track.streamUrl !== null);
        if (tracks.length && !detail.tracks.length && (!trackId || tracks.some(track => track.id === trackId))) {
          state.feedback = '曲目暂不可播放。';
          return;
        }
        if (trackId && !detail.tracks.length) {
          state.feedback = '此曲目已移除，已更新曲目列表。';
          return;
        }
      }
      document.dispatchEvent(new CustomEvent('ext:queue-music', { detail }));
      if (!detail.result) {
        state.feedback = '播放器暂不可用';
        return;
      }
      const result = detail.result;
      const playback = detail.playbackResult ? await detail.playbackResult : result.playback;
      if (!live(state)) return;
      if (playback === 'blocked') state.resumeId = result.playId;
      state.feedback = statusFor(result, playback);
      state.viewQueue = state.kind !== 'playlist' && result.queueSize > 0;
    } catch {
      if (live(state)) state.feedback = '未能读取音乐，请重试。';
    } finally {
      if (live(state)) {
        state.busy = false;
        draw(state);
      }
    }
  }

  async function loadList(state) {
    if (!live(state) || state.loading) return;
    const keepFocus = document.activeElement?.matches('.ExtMusic-tracklist-retry') && state.mount.contains(document.activeElement);
    if (keepFocus) state.mount.focus({ preventScroll: true });
    state.loading = true;
    state.readFailed = false;
    draw(state);
    try {
      const tracks = await state.load();
      if (live(state)) state.tracks = tracks;
    } catch {
      if (live(state)) state.readFailed = true;
    } finally {
      if (live(state)) {
        state.loading = false;
        draw(state);
        if (keepFocus && document.activeElement === state.mount) {
          state.mount.querySelector('.ExtMusic-tracklist-retry, .ExtMusic-ref-add, .ExtMusic-ref-listToggle')?.focus({ preventScroll: true });
        }
      }
    }
  }

  const showQueue = () => document.dispatchEvent(new Event('ext:show-music'));

  function closeMenu(state, focus = false) {
    if (menuOwner !== state) return;
    menuOwner = null;
    if (!live(state)) return;
    draw(state);
    if (focus) state.mount.querySelector('.ExtMusic-ref-menuToggle')?.focus({ preventScroll: true });
  }

  function openMenu(state, last = false) {
    if (state.busy) return;
    if (menuOwner && menuOwner !== state) closeMenu(menuOwner);
    menuOwner = state;
    draw(state);
    const items = state.mount.querySelectorAll('[role=menuitem]');
    items[last ? items.length - 1 : 0]?.focus({ preventScroll: true });
  }

  function menuKeys(state, event) {
    const { key, target } = event;
    if ((key === 'ArrowDown' || key === 'ArrowUp') && target.matches('.ExtMusic-ref-menuToggle')) {
      event.preventDefault();
      openMenu(state, key === 'ArrowUp');
      return;
    }
    if (menuOwner !== state) return;
    if (key === 'Escape') {
      event.preventDefault();
      event.stopPropagation();
      closeMenu(state, true);
    } else if (target.matches('[role=menuitem]') && ['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(key)) {
      event.preventDefault();
      const items = Array.from(state.mount.querySelectorAll('[role=menuitem]'));
      const at = items.indexOf(target);
      const next = key === 'Home' ? 0 : key === 'End' ? items.length - 1
        : (at + (key === 'ArrowDown' ? 1 : -1) + items.length) % items.length;
      items[next]?.focus({ preventScroll: true });
    }
  }

  function placeMenu({ dom }) {
    dom.style.transform = '';
    const rect = dom.getBoundingClientRect();
    const width = document.documentElement.clientWidth;
    const adjustment = Math.max(8, Math.min(rect.left, width - rect.width - 8)) - rect.left;
    if (adjustment) dom.style.transform = 'translateX(' + adjustment + 'px)';
  }

  function controls(state) {
    const { policy, preview, busy } = state;
    const playlist = state.kind === 'playlist';
    const replaces = policy.placement === 'replace';
    const label = actionLabel(policy);
    let title = label;
    if (!preview && (state.inline || state.compact || !replaces)) title += '《' + state.label + '》';
    if (replaces) title += ' · 替换当前播放队列';
    else if (!preview && policy.play === 'now') title += ' · ' + destinations[policy.placement];
    const primary = button('ExtMusic-ref-add.ExtMusic-ref-control', replaces ? [icon('play'), label] : label, () => submit(state, policy), {
      'aria-label': title, title: replaces ? title : undefined, disabled: preview, 'aria-disabled': busy ? 'true' : undefined,
      'data-playlist-path': state.inline ? undefined : state.path,
      'data-style-part': state.compact ? 'play' : undefined,
    });
    if (preview) return primary;

    const opened = menuOwner === state;
    const menuId = 'ExtMusic-menu-' + state.serial;
    const placements = playlist ? ['tail', 'next'] : ['head', 'next', 'tail'];
    const choices = placements.map(placement => ({ placement, play: 'manual' }));
    if (!playlist) choices.push({ placement: policy.placement, play: 'now' });
    const item = (label, run) => button('ExtMusic-ref-menuItem', label, () => {
      closeMenu(state, true);
      run();
    }, { role: 'menuitem', tabindex: -1 });
    return m('span.ExtMusic-ref-controls', {
      onkeydown: event => { event.redraw = false; menuKeys(state, event); },
      onfocusout: event => {
        event.redraw = false;
        if (!event.currentTarget.contains(event.relatedTarget)) closeMenu(state);
      },
    }, [
      primary,
      button('ExtMusic-ref-menuToggle.ExtMusic-ref-control', icon('caret-down'), () => {
        if (opened) closeMenu(state, true);
        else openMenu(state);
      }, {
        'aria-label': '《' + state.label + '》的播放选项',
        'aria-haspopup': 'menu', 'aria-expanded': String(opened),
        'aria-controls': opened ? menuId : undefined, 'aria-disabled': busy ? 'true' : undefined,
      }),
      opened ? m('span.ExtMusic-ref-menu[role=menu]', {
        id: menuId, 'aria-label': '播放选项', oncreate: placeMenu, onupdate: placeMenu,
      }, [
        ...choices.filter(choice => choice.placement !== policy.placement || choice.play !== policy.play)
          .map(choice => item(actionLabel(choice), () => submit(state, choice))),
        playlist ? null : item('查看队列', showQueue),
        !playlist && state.target && app.session.user && window.extOperations
          ? item('举报音频', () => window.extOperations.report('attachment', state.target, null)) : null,
      ]) : null,
    ]);
  }

  function listView(state) {
    const { inline, tracks, loading, readFailed, busy, preview } = state;
    return m(inline ? 'span.ExtMusic-card-list' : 'div.ExtMusic-card-list', {
      id: 'ExtMusic-list-' + state.serial, 'aria-busy': loading ? 'true' : undefined,
    }, [
      loading ? m('span.ExtMusic-tracklist-status[role=status]', '正在加载曲目…') : null,
      readFailed ? m('span.ExtMusic-tracklist-status', [
        m('span[role=status]', '曲目暂时无法读取。'),
        button('ExtMusic-tracklist-retry.ExtMusic-ref-control', '重试读取曲目', () => loadList(state)),
      ]) : null,
      tracks?.length === 0 ? m('span.ExtMusic-tracklist-status', '在标记下方添加曲目。') : null,
      tracks?.length ? m(inline ? 'span.ExtMusic-card-tracks[role=list]' : 'ol.ExtMusic-card-tracks[role=list]',
        tracks.slice(0, state.showAll ? tracks.length : visibleTracks).map((track, index) => {
          const playing = preview ? '' : playbackState(track.id);
          return m(inline ? 'span.ExtMusic-card-track[role=listitem]' : 'li.ExtMusic-card-track', { key: track.id }, [
            m('span.ExtMusic-card-number[aria-hidden=true]', String(index + 1)),
            m('span.ExtMusic-card-meta', [
              m('span.ExtMusic-card-track-title', track.title),
              track.artist ? m('small', track.artist) : null,
              playing ? m('small.ExtMusic-ref-now', playing) : null,
            ]),
            !preview && app.session.user && window.extOperations && track.streamUrl
              ? button('ExtMusic-card-play.ExtMusic-ref-control', icon('flag'),
                () => window.extOperations.report('attachment', track.id, null), { 'aria-label': '举报音频《' + track.title + '》' }) : null,
            !preview && track.streamUrl === null ? m('small', '不可播放') :
            !preview ? button('ExtMusic-card-play.ExtMusic-ref-control', icon('play'),
              () => submit(state, { placement: 'next', play: 'now' }, { trackId: track.id }),
              { 'aria-label': '播放《' + track.title + '》', 'aria-disabled': busy ? 'true' : undefined }) : null,
          ]);
        })) : null,
      tracks?.length > visibleTracks ? button('ExtMusic-card-more.ExtMusic-ref-control', state.showAll ? '收起曲目' : '显示全部 ' + tracks.length + ' 首',
        () => { state.showAll = !state.showAll; draw(state); }, { 'aria-expanded': String(state.showAll) }) : null,
    ]);
  }

  function draw(state) {
    const { inline, preview, label, expanded, tracks, feedback, resumeId, viewQueue } = state;
    const playback = !preview && state.kind === 'track' && playbackState(state.target);
    const focused = state.mount.contains(document.activeElement);
    const header = state.compact ? controls(state) : inline ? [
      m('span.ExtMusic-ref-title', [icon(state.kind === 'playlist' ? 'list-ul' : 'music'), m('span', label)]),
      playback ? m('span.ExtMusic-ref-now', playback) : null,
      state.kind === 'playlist' && !preview ? button('ExtMusic-ref-listToggle.ExtMusic-ref-control',
        [expanded ? '收起曲目' : '查看曲目', icon(expanded ? 'caret-down' : 'caret-right')], () => {
          state.expanded = !expanded;
          if (state.expanded && !state.loading) loadList(state);
          else draw(state);
        }, { 'aria-expanded': String(expanded), 'aria-controls': expanded ? 'ExtMusic-list-' + state.serial : undefined }) : null,
      controls(state),
    ] : m('div.ExtMusic-tracklist-actions', [
      m('div.ExtMusic-tracklist-heading', [icon('music'), m('strong', '曲目'),
        tracks?.length ? m('small', tracks.length + (preview ? ' / ' + state.limit : '') + ' 首') : null]),
      tracks?.length ? controls(state) : null,
    ]);
    m.render(state.mount, [
      header,
      expanded ? listView(state) : null,
      m('span.ExtMusic-ref-feedback', { class: feedback || resumeId || viewQueue ? '' : 'is-empty' }, [
        m('span.ExtMusic-ref-status[role=status]', feedback),
        resumeId ? button('ExtMusic-ref-resume.ExtMusic-ref-control', '点击播放',
          () => submit(state, { play: 'now' }, { resumeId })) : null,
        viewQueue ? button('ExtMusic-ref-view.ExtMusic-ref-control', '查看队列', showQueue) : null,
      ]),
    ]);
    if (focused && document.activeElement === document.body) {
      state.mount.querySelector('.ExtMusic-ref-add, .ExtMusic-tracklist-retry')?.focus({ preventScroll: true });
    }
  }

  function attach(node, props) {
    const { queue, play } = node.dataset;
    const hasQueue = Object.hasOwn(destinations, queue);
    const hasPolicy = hasQueue || play === 'manual' || play === 'now';
    const policy = props.kind === 'playlist' && !hasPolicy
      ? { placement: 'replace', play: 'now' }
      : { placement: hasQueue ? queue : 'tail', play: play === 'now' ? 'now' : 'manual' };
    const key = [viewer(), props.key, props.kind, props.inline, props.compact, props.preview, policy.placement, policy.play].join(':');
    const previous = cards.get(node);
    if (previous?.key === key && previous.mount.parentNode === node) return;
    if (menuOwner === previous) menuOwner = null;
    const mount = document.createElement(props.inline ? 'span' : 'div');
    mount.className = 'ExtMusic-ref-ui';
    mount.tabIndex = -1;
    const state = { ...props, node, mount, key, viewer: viewer(), serial: ++serial, policy, expanded: !props.inline && !props.compact };
    cards.set(node, state);
    node.replaceChildren(mount);
    if (state.expanded && state.load) loadList(state);
    else draw(state);
  }

  function mountPlaylistActions({ dom, attrs: { id, title } }) {
    const path = 'discussions/' + id;
    attach(dom, { key: path + ':' + title, path, label: title, preview: false, kind: 'playlist', compact: true, load: () => readTracks(path) });
  }

  window.ExtMusicPlaylistActions = {
    oncreate: mountPlaylistActions,
    onupdate: mountPlaylistActions,
    onremove({ dom }) {
      const state = cards.get(dom);
      if (menuOwner === state) menuOwner = null;
      if (state) m.render(state.mount, []);
      cards.delete(dom);
    },
    view: () => m('.ExtProfile-musicAction'),
  };

  function renderTracklists(root, context) {
    const slots = root.querySelectorAll(':scope > .ExtMusic-tracklist');
    const { preview, composer } = context;
    const type = preview ? window.ExtDocumentTypes.forComposer(composer) : null;
    if (!slots.length) {
      if (type?.typeKey === 'music.playlist' && !root.querySelector('.ExtMusic-missingList')) {
        const notice = document.createElement('p');
        notice.className = 'ExtMusic-missingList';
        notice.setAttribute('role', 'status');
        notice.textContent = '请在正文中插入曲目列表，输入 {{曲 即可选择。';
        root.prepend(notice);
      }
      return null;
    }
    const node = slots[0];
    const source = tracklistSource(context);
    if (!source && type?.editorKey !== 'music') {
      if (node.textContent !== '{{music.tracklist}}') {
        cards.delete(node);
        node.textContent = '{{music.tracklist}}';
      }
      return null;
    }
    const limit = type?.trackLimit ?? 40;
    const formatted = slots.length > 1 ? { error: '请只保留一个曲目列表。' } : readFormattedList(node, limit);
    if (formatted.error) {
      if (!preview) return null;
      cards.delete(node);
      if (formatted.list) formatted.list.hidden = false;
      node.setAttribute('role', 'status');
      node.textContent = formatted.error;
      if (formatted.n && composer?.editor) {
        const source = composer.fields.content();
        const line = window.ExtMusicTracklist.lineNumber(source, formatted.n);
        if (line) {
          const jump = document.createElement('button');
          jump.className = 'Button Button--link';
          jump.type = 'button';
          jump.textContent = '定位';
          jump.onclick = () => window.ExtEditorCompletion.focusLine(composer, line, source);
          node.append(jump);
        }
      }
      return formatted.list;
    }
    node.removeAttribute('role');
    const tracks = formatted.tracks;
    const kind = type ? (type.typeKey === 'music.playlist' ? 'playlist' : undefined) : source?.kind;
    const props = preview ? { key: 'draft:' + JSON.stringify(tracks), tracks, kind, limit } : source;
    attach(node, { ...props, preview: Boolean(preview), label: '曲目' });
    formatted.list.hidden = true;
    return formatted.list;
  }

  document.addEventListener('ext:render-content', ({ detail }) => {
    const { root, postId, preview } = detail;
    const tracklist = renderTracklists(root, detail);
    for (const node of root.querySelectorAll('.ExtMusic-ref')) {
      if (tracklist?.contains(node)) continue;
      const heading = node.querySelector('.ExtMusic-ref-title');
      if (!heading || (!preview && !postId)) continue;
      const { kind, target } = node.dataset;
      const path = 'refs/' + postId + '/' + kind + '/' + target;
      const label = heading.textContent;
      if (!preview) node.dataset.post = postId;
      attach(node, { key: path + ':' + label, inline: true, preview: Boolean(preview), label, kind, target, load: () => readTracks(path) });
    }
  });

  document.addEventListener('pointerdown', ({ target }) => {
    if (menuOwner && !menuOwner.mount.contains(target)) closeMenu(menuOwner);
  });

  document.addEventListener('ext:music-state', ({ detail }) => {
    const previous = player;
    player = detail;
    if (!['currentId', 'preview', 'playing', 'starting', 'failed'].some(key => detail[key] !== previous[key])) return;
    const changed = new Set([previous.currentId, player.currentId].filter(Boolean));
    for (const node of document.querySelectorAll('.ExtMusic-ref, .ExtMusic-tracklist')) {
      const state = cards.get(node);
      if (!state || state.preview || !live(state)) continue;
      if (changed.has(state.target) || (state.expanded && state.tracks?.some(track => changed.has(track.id)))) draw(state);
    }
  });
})();

module.exports = {};
