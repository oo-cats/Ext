(() => {
  'use strict';

  const queueLimit = 200;
  const repeatModes = ['off', 'queue', 'one'];
  const repeatLabels = { off: '关闭循环', queue: '队列循环', one: '单曲循环' };
  const icon = name => m(`i.fas.fa-${name}`, { 'aria-hidden': 'true' });
  const playable = track => typeof track?.id === 'string' && /^[a-f0-9]{32}$/.test(track.id)
    && typeof track.title === 'string' && !!track.title.trim() && typeof track.streamUrl === 'string' && !!track.streamUrl.trim();

  function time(seconds) {
    const whole = Math.floor(Math.max(0, seconds || 0));
    return `${Math.floor(whole / 60)}:${String(whole % 60).padStart(2, '0')}`;
  }

  function mountPlayer() {
    if (document.getElementById('ext-music')) return;
    const audio = new Audio();
    audio.preload = 'none';
    const host = document.createElement('div');
    host.id = 'ext-music';
    document.body.append(host);

    const preferenceKey = `ext-music:${app.forum.attribute('basePath')}:${app.session.user?.id() ?? 'guest'}`;
    let preferences;
    try { preferences = JSON.parse(localStorage.getItem(preferenceKey)); } catch {}
    if (Number.isFinite(preferences?.volume)) audio.volume = Math.max(0, Math.min(1, preferences.volume));
    let repeat = repeatModes.includes(preferences?.repeat) ? preferences.repeat : 'off';
    let shuffle = preferences?.shuffle === true;
    function savePreferences() {
      try { localStorage.setItem(preferenceKey, JSON.stringify({ volume: audio.volume, repeat, shuffle })); } catch {}
    }

    let tracks = [];
    let currentId;
    let preview;
    let loadedKey;
    let restorePosition = 0;
    let attempt = 0;
    let playIntent = 0;
    let queueRevision = 0;
    let lastState;
    let view = 'collapsed';
    let openTrack;
    let focusTrack;
    let starting = false;
    let waiting = false;
    let failed = false;
    let announcement = '';
    let redrawFrame;
    let history = [];
    let heard = new Set();
    const unavailable = new Set();
    let loadingInitial = app.forum.attribute('extMusicHasInitialQueue') === true;

    const current = () => preview?.track ?? tracks.find(track => track.id === currentId);
    const sourceKey = () => preview ? 'preview:' + preview.track.id : currentId;
    const queuePlaying = id => !preview && id === currentId;
    const playing = () => !failed && !audio.paused && !audio.ended;
    const duration = () => Number.isFinite(audio.duration) && loadedKey === sourceKey() ? audio.duration : 0;
    const position = () => duration() ? audio.currentTime : 0;
    const mediaSession = navigator.mediaSession;
    let mediaTrack;

    function render() {
      document.documentElement.classList.toggle('ExtMusic-has-track', Boolean(sourceKey()));
      m.render(host, m(Player));
      if (focusTrack !== undefined) {
        const row = host.querySelector('.ExtMusic-track:nth-child(' + (focusTrack + 1) + ')');
        const more = row?.querySelector('.ExtMusic-more');
        const focus = more?.offsetWidth ? more : row?.querySelector('.ExtMusic-track-select');
        (focus ?? host.querySelector('.ExtMusic-queue-toggle'))?.focus();
        focusTrack = undefined;
      }
      const state = { currentId, playing: playing(), preview: Boolean(preview), failed, starting, queueSize: tracks.length, queueRevision };
      if (!lastState || Object.keys(state).some(key => state[key] !== lastState[key])) {
        lastState = state;
        document.dispatchEvent(new CustomEvent('ext:music-state', { detail: state }));
      }
    }

    function redraw() {
      redrawFrame ??= requestAnimationFrame(() => {
        redrawFrame = undefined;
        render();
      });
    }

    function updateMediaSession() {
      if (!mediaSession) return;
      const track = loadedKey ? current() : null;
      if (mediaTrack !== track) {
        mediaTrack = track;
        if (typeof MediaMetadata === 'function') {
          try {
            mediaSession.metadata = track ? new MediaMetadata({ title: track.title, artist: track.artist }) : null;
          } catch {}
        }
        const actions = { play: playFromPlayer, pause, nexttrack: () => next(), previoustrack: previous, seekto: details => seekFromPlayer(details.seekTime) };
        for (const [action, handler] of Object.entries(actions)) {
          try { mediaSession.setActionHandler(action, track ? handler : null); } catch {}
        }
      }
      try { mediaSession.playbackState = track ? (playing() ? 'playing' : 'paused') : 'none'; } catch {}
    }

    function resetSource() {
      ++attempt;
      audio.pause();
      if (loadedKey) {
        audio.removeAttribute('src');
        audio.load();
      }
      loadedKey = undefined;
      restorePosition = 0;
      failed = false;
      starting = false;
      waiting = false;
    }

    function loadSource(seconds = 0) {
      resetSource();
      loadedKey = sourceKey();
      restorePosition = seconds;
      audio.preload = seconds ? 'metadata' : 'none';
      audio.src = current().streamUrl;
      updateMediaSession();
    }

    async function play() {
      if (!sourceKey()) return 'unavailable';
      if (loadedKey !== sourceKey() || failed) loadSource();
      if (audio.ended) audio.currentTime = 0;
      const request = ++attempt;
      starting = true;
      redraw();
      let status = 'playing';
      try {
        await audio.play();
      } catch (error) {
        status = { NotAllowedError: 'blocked', AbortError: 'superseded' }[error?.name] ?? 'failed';
        if (request === attempt && status === 'failed') failed = true;
      } finally {
        if (request === attempt) {
          starting = false;
          updateMediaSession();
          redraw();
        }
      }
      return request === attempt ? status : 'superseded';
    }

    function playFromPlayer() {
      ++playIntent;
      return play();
    }

    function pause() {
      ++playIntent;
      ++attempt;
      audio.pause();
      starting = false;
      waiting = false;
      redraw();
    }

    function seek(seconds) {
      if (duration() && Number.isFinite(seconds)) audio.currentTime = Math.min(duration(), Math.max(0, seconds));
      redraw();
    }

    function seekFromPlayer(seconds) {
      ++playIntent;
      seek(seconds);
    }

    function select(id, start = false, remember = true) {
      if (id && !tracks.some(track => track.id === id)) return;
      if (preview) {
        preview = undefined;
        resetSource();
      }
      if (id !== currentId) {
        if (shuffle && remember && currentId) history = [...history.slice(-queueLimit + 1), currentId];
        resetSource();
        currentId = id;
      } else if (start) {
        seek(0);
      }
      if (shuffle && id) heard.add(id);
      if (start) return play();
      updateMediaSession();
      redraw();
    }

    // Browsers collapse HTTP, network and codec failures into one media error.
    // Probe only our own failed stream, and leave transient failures retryable.
    async function checkAvailability() {
      const id = currentId;
      const url = app.forum.attribute('apiUrl') + '/ext/attachments/audio/' + id;
      if (!id || preview || current()?.streamUrl !== url || unavailable.has(id)) return;
      const original = attempt;
      try {
        const response = await fetch(url, { method: 'HEAD', cache: 'no-store', credentials: 'same-origin' });
        if (original !== attempt || id !== currentId || !failed || ![403, 404, 410].includes(response.status)) return;
        unavailable.add(id);
        announcement = '当前音频已不可播放';
        next();
      } catch { /* A failed connection does not establish that access changed. */ }
    }

    function next(ended = false) {
      if (!ended) ++playIntent;
      if (preview) {
        finishPreview();
        return;
      }
      if (!currentId) return;
      if (ended && repeat === 'one') {
        seek(0);
        play();
        return;
      }
      let target;
      if (shuffle) {
        let upcoming = tracks.filter(track => !unavailable.has(track.id) && !heard.has(track.id));
        if (!upcoming.length && repeat === 'queue') {
          heard = new Set([currentId]);
          upcoming = tracks.filter(track => !unavailable.has(track.id) && (tracks.length === 1 || track.id !== currentId));
        }
        target = upcoming[Math.floor(Math.random() * upcoming.length)];
      } else {
        const index = tracks.findIndex(track => track.id === currentId);
        for (let step = 1; step <= tracks.length; ++step) {
          if (index + step >= tracks.length && repeat !== 'queue') break;
          const candidate = tracks[(index + step) % tracks.length];
          if (!unavailable.has(candidate.id)) { target = candidate; break; }
        }
      }
      if (target) select(target.id, true);
      else { updateMediaSession(); redraw(); }
    }

    function previous() {
      ++playIntent;
      if (preview) { seek(0); return; }
      if (position() > 3) { seek(0); return; }
      const index = tracks.findIndex(track => track.id === currentId);
      const id = shuffle ? history.pop() : (tracks[index - 1] ?? (repeat === 'queue' ? tracks.at(-1) : null))?.id;
      if (id) {
        if (shuffle) heard.delete(currentId);
        select(id, true, false);
      } else {
        seek(0);
      }
    }

    function remove(id) {
      const index = tracks.findIndex(track => track.id === id);
      if (index < 0) return;
      const [removed] = tracks.splice(index, 1);
      if (openTrack === id) openTrack = undefined;
      focusTrack = Math.max(0, Math.min(index, tracks.length - 1));
      ++queueRevision;
      history = history.filter(id => id !== removed.id);
      heard.delete(removed.id);
      unavailable.delete(removed.id);
      if (removed.id === currentId) {
        ++playIntent;
        const replacement = tracks[index] ?? tracks.at(-1);
        if (preview) currentId = replacement?.id;
        else select(replacement?.id, Boolean(replacement && (playing() || starting)), false);
      }
      announcement = `已移除《${removed.title}》`;
    }

    function clear() {
      ++playIntent;
      ++queueRevision;
      tracks = [];
      openTrack = undefined;
      focusTrack = 0;
      unavailable.clear();
      history = [];
      heard.clear();
      if (preview) currentId = undefined;
      else select(undefined);
      announcement = '播放队列已清空';
    }

    function move(id, offset) {
      const index = tracks.findIndex(track => track.id === id);
      const other = index + offset;
      if (index < 0 || other < 0 || other >= tracks.length) return;
      focusTrack = other;
      [tracks[index], tracks[other]] = [tracks[other], tracks[index]];
      ++queueRevision;
      announcement = `《${tracks[other].title}》已移到第 ${other + 1} 项`;
    }

    function finishPreview() {
      if (!preview) return;
      const { resume } = preview;
      preview = undefined;
      if (resume.key && resume.key === currentId) {
        loadSource(resume.position);
        if (resume.playing) play();
      } else {
        resetSource();
        if (!currentId && tracks.length) select(tracks[0].id);
      }
      updateMediaSession();
      redraw();
    }

    document.addEventListener('ext:preview-music', ({ detail: track }) => {
      if (!playable(track)) return;
      ++playIntent;
      const resume = preview?.resume ?? { key: loadedKey, position: restorePosition || position(), playing: playing() || starting };
      preview = { track, resume };
      if (view === 'collapsed') setView('controls');
      play();
    });

    document.addEventListener('ext:music-track-updated', ({ detail: { id, title, artist } }) => {
      const index = tracks.findIndex(track => track.id === id);
      if (index !== -1) {
        tracks[index] = { ...tracks[index], title, artist };
        ++queueRevision;
      }
      if (preview?.track.id === id) preview.track = { ...preview.track, title, artist };
      updateMediaSession();
      redraw();
    });

    async function playQueued(id, restart = false) {
      if (view === 'collapsed') setView('controls');
      if (restart) {
        // Reload the authorized stream even when the previous queue started with the same track.
        currentId = undefined;
        return select(id, true, false);
      }
      if (preview?.resume.key === id && currentId === id) {
        const seconds = preview.resume.position;
        preview = undefined;
        loadSource(seconds);
      } else if (preview || currentId !== id) {
        return select(id, true);
      }
      return playing() && !starting && !failed ? 'playing' : play();
    }

    function startQueuedPlayback(detail, result) {
      if (!result.playId) {
        result.playback = 'unavailable';
      } else if (detail.intent !== playIntent) {
        result.playback = 'superseded';
      } else {
        const intent = playIntent;
        detail.playbackResult = playQueued(result.playId, result.replaced).then(status => {
          result.playback = intent === playIntent ? status : 'superseded';
          return result.playback;
        });
      }
    }

    document.addEventListener('ext:music-play-intent', ({ detail }) => {
      if (detail && typeof detail === 'object') detail.intent = ++playIntent;
    });

    document.addEventListener('ext:queue-music', ({ detail }) => {
      if (!detail || typeof detail !== 'object') return;
      const { placement, play, resumeId } = detail;
      const result = detail.result = { added: 0, duplicates: 0, full: 0, replaced: false, queueSize: tracks.length, playback: 'manual' };
      detail.queueSize = tracks.length;
      if (resumeId !== undefined) {
        if (tracks.some(track => track.id === resumeId)) result.playId = resumeId;
        startQueuedPlayback(detail, result);
        return;
      }
      const replacing = placement === 'replace';
      if (replacing && (play !== 'now' || detail.intent !== playIntent)) {
        result.playback = play === 'now' ? 'superseded' : 'unavailable';
        return;
      }

      const known = replacing ? new Set() : new Set(tracks.map(track => track.id));
      const seen = new Set();
      const pending = [];
      const occupied = replacing ? 0 : tracks.length;
      for (const track of Array.isArray(detail.tracks) ? detail.tracks : []) {
        if (!playable(track) || seen.has(track.id)) continue;
        seen.add(track.id);
        if (known.has(track.id)) {
          ++result.duplicates;
        } else if (occupied + pending.length < queueLimit) {
          pending.push(track);
        } else {
          ++result.full;
          continue;
        }
        result.playId ??= track.id;
      }
      if (pending.length) {
        if (replacing) {
          openTrack = undefined;
          tracks = pending;
          unavailable.clear();
          history = [];
          heard.clear();
          result.replaced = true;
        } else {
          const anchor = placement === 'next' ? tracks.findIndex(track => track.id === currentId) : -1;
          const index = placement === 'head' ? 0 : anchor >= 0 ? anchor + 1 : tracks.length;
          tracks.splice(index, 0, ...pending);
        }
        ++queueRevision;
      }
      if (!replacing && !currentId && tracks.length && !preview) select(tracks[0].id);
      result.added = pending.length;
      result.queueSize = detail.queueSize = tracks.length;
      if (play === 'now') startQueuedPlayback(detail, result);
      if (result.replaced) detail.message = `已切换歌单 · ${result.added} 首`;
      else if (result.added) detail.message = `已加入 ${result.added} 首${result.full ? '，队列已满' : ''}`;
      else if (result.full) detail.message = `队列已达 ${queueLimit} 首`;
      else detail.message = result.duplicates ? '曲目已在队列中' : '没有可加入的曲目';
      redraw();
    });
    document.addEventListener('ext:show-music', () => setView('queue', '.ExtMusic-launcher'));

    for (const event of ['timeupdate', 'durationchange', 'loadedmetadata', 'seeked']) {
      audio.addEventListener(event, () => {
        if (event === 'loadedmetadata' && restorePosition) {
          const seconds = restorePosition;
          restorePosition = 0;
          seek(seconds);
        }
        if (view !== 'collapsed') redraw();
      });
    }
    for (const event of ['play', 'playing', 'pause', 'waiting', 'error']) {
      audio.addEventListener(event, () => {
        waiting = event === 'waiting' && !audio.paused;
        if (event === 'error' && loadedKey && audio.error) {
          failed = true;
          checkAvailability();
        }
        if (event === 'playing' && currentId && !preview) unavailable.delete(currentId);
        updateMediaSession();
        redraw();
      });
    }
    audio.addEventListener('ended', () => { if (audio.ended) next(true); });

    function control(name, label, action, attrs = {}) {
      return m('button.ExtMusic-control', {
        type: 'button', title: label, 'aria-label': label,
        onclick: () => { action(); redraw(); }, ...attrs,
      }, icon(name));
    }

    function setView(next, focus) {
      view = next;
      if (next !== 'queue') openTrack = undefined;
      if (focus) host.querySelector(focus)?.focus({ preventScroll: true });
      redraw();
    }

    function queueView() {
      return [
        m('header.ExtMusic-queue-header', [
          m('h2', `播放队列${tracks.length ? ` · ${tracks.length} 首` : ''}`),
          tracks.length ? m('button.ExtMusic-text-button[type=button]', { onclick: () => { clear(); redraw(); } }, '清空') : null,
        ]),
        tracks.length ? m('ol.ExtMusic-tracks', tracks.map((track, index) => m('li.ExtMusic-track', {
          key: track.id, class: queuePlaying(track.id) ? 'is-current' : '',
        }, [
          m('button.ExtMusic-track-select[type=button]', {
            onclick: () => { ++playIntent; select(track.id, true); }, title: `播放《${track.title}》`,
            'aria-current': queuePlaying(track.id) ? 'true' : null,
          }, [m('span.ExtMusic-track-number', queuePlaying(track.id) ? icon(playing() ? 'volume-up' : 'play') : index + 1),
            m('span.ExtMusic-track-meta', [m('strong', track.title), unavailable.has(track.id)
              ? m('small', '不可播放') : track.artist ? m('small', track.artist) : null])]),
          control('ellipsis-h', `更多操作《${track.title}》`, () => {
            openTrack = openTrack === track.id ? undefined : track.id;
          }, { class: 'ExtMusic-more', 'aria-expanded': String(openTrack === track.id),
            'aria-controls': 'ext-music-actions-' + index }),
          m('.ExtMusic-track-actions', { id: 'ext-music-actions-' + index }, [
            control('arrow-up', `上移《${track.title}》`, () => move(track.id, -1), { disabled: index === 0 }),
            control('arrow-down', `下移《${track.title}》`, () => move(track.id, 1), { disabled: index === tracks.length - 1 }),
            app.session.user && window.extOperations ? control('flag', '举报音频《' + track.title + '》',
              () => window.extOperations.report('attachment', track.id, null)) : null,
          ]),
          control('times', `移除《${track.title}》`, () => remove(track.id)),
        ]))) : m('p.ExtMusic-empty', loadingInitial ? '正在载入初始列表…' : '从帖子播放单曲或歌单。'),
        m('.ExtMusic-options', [
          control('random', '随机播放', () => {
            shuffle = !shuffle;
            history = [];
            heard = new Set(currentId ? [currentId] : []);
            savePreferences();
          }, { 'aria-pressed': String(shuffle) }),
          control(repeat === 'one' ? 'redo' : 'retweet', `循环设置：${repeatLabels[repeat]}`, () => {
            repeat = repeatModes[(repeatModes.indexOf(repeat) + 1) % repeatModes.length];
            savePreferences();
          }, { 'aria-pressed': String(repeat !== 'off') }),
          m('label.ExtMusic-volume', [icon(audio.volume ? 'volume-up' : 'volume-mute'), m('input[type=range]', {
            'aria-label': '音量', min: 0, max: 100, step: 1, value: Math.round(audio.volume * 100),
            oninput: event => { audio.volume = Number(event.currentTarget.value) / 100; savePreferences(); redraw(); },
          })]),
        ]),
      ];
    }

    function playbackControls(queueOpen) {
      const track = current();
      const active = playing() || starting;
      const status = waiting ? '正在缓冲…' : preview ? '试听' : track?.artist;
      return [
        m('.ExtMusic-transport', [
          preview ? control('times', '结束试听', () => { ++playIntent; finishPreview(); })
            : control('step-backward', '上一首', previous, { disabled: !track || (!duration() && tracks.length < 2) }),
          control(active ? 'pause' : 'play', active ? '暂停' : (failed ? '重试播放' : '播放'),
            () => playing() || starting ? pause() : playFromPlayer(), { class: 'ExtMusic-play', disabled: !track }),
          preview ? null : control('step-forward', '下一首', () => next(), {
            disabled: !track || (repeat !== 'queue'
              && (shuffle ? tracks.every(item => heard.has(item.id)) : track.id === tracks.at(-1)?.id)),
          }),
        ]),
        m('.ExtMusic-now', [
          m('.ExtMusic-track-meta', [m('strong', { title: track?.title }, track?.title ?? '暂无曲目'),
            failed ? m('small.ExtMusic-error', { role: 'status' }, unavailable.has(track?.id) ? '不可播放' : '播放失败') : status ? m('small', status) : null]),
          track ? m('.ExtMusic-progress', [
            m('span', time(position())),
            m('input[type=range]', {
              'aria-label': '播放进度', 'aria-valuetext': `${time(position())} / ${time(duration())}`,
              min: 0, max: duration() || 1, step: 0.1, value: position(), disabled: !duration(),
              oninput: event => seekFromPlayer(Number(event.currentTarget.value)),
            }),
            m('span', duration() ? time(duration()) : '–:––'),
          ]) : null,
        ]),
        control('list-ul', queueOpen ? '收起播放队列' : '展开播放队列',
          () => queueOpen ? setView('controls', '.ExtMusic-queue-toggle') : setView('queue'), {
          class: 'ExtMusic-queue-toggle', 'aria-expanded': String(queueOpen), 'aria-controls': 'ext-music-queue',
        }),
      ];
    }

    const Player = {
      view() {
        const expanded = view !== 'collapsed';
        const queueOpen = view === 'queue';
        const label = expanded ? '收起音乐播放器' : '展开音乐播放器';
        return m('aside.ExtMusic', {
          'aria-label': '音乐播放器',
          onkeydown: event => {
            if (event.key === 'Escape' && expanded) {
              event.preventDefault();
              event.stopPropagation();
              if (queueOpen && openTrack !== undefined) {
                focusTrack = tracks.findIndex(track => track.id === openTrack);
                openTrack = undefined;
                redraw();
              } else if (queueOpen) setView('controls', '.ExtMusic-queue-toggle');
              else setView('collapsed', '.ExtMusic-launcher');
            }
          },
        }, [
          m('.ExtMusic-rail', { class: expanded ? 'is-expanded' : null }, [
            m('button.ExtMusic-launcher[type=button]', {
              title: label, 'aria-label': label, 'aria-expanded': String(expanded), 'aria-controls': 'ext-music-controls',
              onclick: () => expanded ? setView('collapsed', '.ExtMusic-launcher') : setView('controls'),
            }, icon('music')),
            m('.ExtMusic-bar#ext-music-controls', { hidden: !expanded }, expanded ? playbackControls(queueOpen) : null),
          ]),
          m('section.ExtMusic-queue#ext-music-queue', { 'aria-label': '播放队列', hidden: !queueOpen }, queueOpen ? queueView() : null),
          m('span.sr-only', { role: 'status' }, announcement),
        ]);
      },
    };

    async function loadInitialQueue() {
      const revision = queueRevision;
      const intent = playIntent;
      try {
        const data = await app.request({ url: app.forum.attribute('apiUrl') + '/ext/music/initial-queue',
          background: true, errorHandler() {} });
        if (queueRevision === revision && playIntent === intent && data.tracks.length) {
          document.dispatchEvent(new CustomEvent('ext:queue-music', { detail: { tracks: data.tracks, placement: 'tail', play: 'manual' } }));
        }
      } catch {
        // The player works with an empty queue when the initial source is unavailable.
      } finally {
        loadingInitial = false;
        redraw();
      }
    }

    render();
    if (loadingInitial) loadInitialQueue();
  }

  app.initializers.add('local-ext-music', () => app.beforeMount(mountPlayer));
})();

module.exports = {};
