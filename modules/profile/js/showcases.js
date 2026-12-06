(() => {
  'use strict';

  const pageColors = ['page', 'pageText'];
  const cardColors = ['surface', 'header', 'heading', 'text', 'muted', 'link', 'border'];
  const presetAccents = {
    forest: ['#487361', '#86bca0'], ocean: ['#386c9b', '#81acd3'],
    sakura: ['#a35476', '#df9ab5'], amber: ['#9c612c', '#d8ab69'],
  };
  const styleSheets = new WeakMap();
  const renderers = new Map();
  let paletteModule;

  function paletteTools() {
    if (!paletteModule) {
      const frontend = app.routes.user ? 'forum' : 'admin';
      const chunk = 'local-ext/' + frontend + '/profile-palette.js';
      const manifest = JSON.parse(document.getElementById('flarum-rev-manifest')?.textContent || '{}');
      paletteModule = import(`${app.forum.attribute('jsChunksBaseUrl')}/${chunk}?v=${manifest['js/' + chunk] ?? '1'}`)
        .catch(error => { paletteModule = undefined; throw error; });
    }
    return paletteModule;
  }

  function paletteStyle(palette, roles) {
    if (!palette) return undefined;
    const style = {};
    for (const role of roles) {
      style['--ext-palette-' + role] = `light-dark(${palette.light.colors[role]}, ${palette.dark.colors[role]})`;
    }
    return style;
  }

  function shellAttrs(profile) {
    const style = paletteStyle(profile?.palette === 'custom' ? profile.customPalette : null, [...pageColors, ...cardColors]) ?? {};
    const accent = paletteAccent(profile);
    if (accent) style['--ext-profile-accent'] = accent;
    const { radius, gap, background } = profile?.appearance ?? {};
    if (radius !== undefined) style['--ext-profile-radius'] = radius + 'px';
    if (gap !== undefined) style['--ext-profile-gap'] = gap + 'px';
    if (background) style['--ext-profile-page-image'] = `url(${JSON.stringify(attachmentUrl(background.imageId))})`;
    return { style, 'data-palette': profile?.palette ?? 'forum', 'data-profile-background': background ? '' : undefined };
  }

  function paletteAccent(profile, mode) {
    if (profile?.palette === 'custom') return profile.customPalette?.primary;
    const colors = presetAccents[profile?.palette];
    if (colors) return mode ? colors[mode === 'dark' ? 1 : 0] : `light-dark(${colors.join(', ')})`;
  }

  const canFollowHome = style => style?.colorOptions?.some(option => option.followHome) ?? false;

  function cardPaint(style, card, profile) {
    const follows = canFollowHome(style) && card.styleAppearance?.scheme !== 'original';
    const palette = follows ? 'forum' : card.palette;
    const localPalette = palette === 'forum' ? profile.palette === 'custom' && profile.customPalette
      : palette === 'custom' && card.customPalette;
    const colors = (follows && style.followPalette !== false ? null : style?.palette) ?? localPalette;
    const paint = paletteStyle(colors, cardColors) ?? {};
    if (palette !== 'forum') {
      const accent = paletteAccent(card);
      if (accent) paint['--ext-profile-accent'] = accent;
    }
    for (const option of style?.colorOptions ?? []) {
      const override = option.editable ? card.styleAppearance?.colors?.[option.id] : undefined;
      paint['--ext-showcase-color-' + option.id] = override ?? (follows && option.followHome
        ? 'var(--ext-showcase-home-accent)' : `light-dark(${option.light}, ${option.dark})`);
    }
    return { style: paint, 'data-custom': colors ? '' : undefined, 'data-palette': palette === 'forum' ? undefined : palette };
  }

  function sheetFor(styles) {
    if (!styles) return '';
    if (!styleSheets.has(styles)) styleSheets.set(styles, Object.values(styles).map(style => style.css).join('\n'));
    return styleSheets.get(styles);
  }

  const collectionScopes = {
    favorite: '喜爱', planned: '想看／想玩', watching: '在看／在玩', completed: '看过／玩过', paused: '搁置', dropped: '抛弃',
  };
  const types = {
    bio: { title: '关于我', config: () => ({ text: '', links: [], fields: [] }) },
    recent: { title: '近期发帖', config: () => ({ source: 'recent', count: 4, scope: 'all', ids: [] }) },
    wiki: { title: 'Wiki 精选', config: () => ({ ids: [] }) },
    'wiki-collection': { title: '我的收藏', config: () => ({ scope: 'favorite', count: 6 }) },
    'anime-grid': { title: '动画九宫格', config: () => ({ slots: [] }) },
    achievements: { title: '成就', config: () => ({ source: 'recent', count: 4, ids: [] }) },
    gallery: { title: '图集', config: () => ({ images: [], captions: {} }) },
    music: { title: '音乐', config: () => ({ ids: [] }) },
    canvas: { title: '我参与的画板', config: () => ({ source: 'recent', count: 4, ids: [] }) },
    custom: { title: '自定义展柜', config: () => ({}) },
  };
  const core = path => flarum.reg.get('core', path);
  const api = (path, method = 'GET', body) => app.request({
    url: app.forum.attribute('apiUrl') + '/ext/' + path, method, body, background: true, errorHandler() {},
  });
  const button = (label, onclick, attrs = {}) => m('button.Button', { type: 'button', onclick, ...attrs }, label);
  const attachmentUrl = id => app.forum.attribute('apiUrl') + '/ext/attachments/images/' + id;
  const findItem = (items, id) => items?.find(entry => String(entry.id) === String(id));
  const icon = name => m('i.fas.fa-' + name, { 'aria-hidden': 'true' });

  function thumbnailUrl(source) {
    if (!source) return source;
    try {
      const base = new URL(attachmentUrl(''), document.baseURI);
      const image = new URL(source, document.baseURI);
      const id = image.pathname.startsWith(base.pathname) && image.pathname.slice(base.pathname.length);
      if (image.origin === base.origin && image.origin === window.location.origin && !image.search && !image.hash && /^[0-9a-f]{32}$/.test(id)) {
        image.pathname += '/thumbnail';
        return image.href;
      }
    } catch {}
    return source;
  }

  async function playlist(load, id, placement = 'replace') {
    if (!['replace', 'next', 'tail'].includes(placement)) throw new Error('无效的队列位置。');
    if (!/^[1-9][0-9]{0,9}$/.test(String(id))) throw new Error('歌单不可用。');
    let tracks;
    try {
      ({ tracks } = await load('/ext/music/discussions/' + id));
    } catch {
      throw new Error('无法读取歌单。请检查访问权限后重试。');
    }
    if (!Array.isArray(tracks) || !tracks.length) throw new Error('歌单没有可播放的曲目。');
    return { tracks, placement, play: placement === 'replace' ? 'now' : 'manual' };
  }

  window.ExtShowcaseActions = Object.freeze({
    async preview(operation, args, load, items) {
      if (!Array.isArray(args)) throw new Error('操作参数无效。');
      if (operation === 'openItem') return findItem(items, args[0]) ? '已选中条目。' : '此条目暂不可打开。';
      if (operation !== 'playPlaylist') throw new Error('展柜操作不可用。');
      const { tracks } = await playlist(load, args[0], args[1]);
      return '已验证 ' + tracks.length + ' 首曲目。正式页面可播放。';
    },
  });

  app.initializers.add('local-ext-showcase-renderer', () => {
    const Link = core('common/components/Link');
    const LoadingIndicator = core('common/components/LoadingIndicator');
    const Modal = core('common/components/Modal');
    const profileRoute = (name, user) => app.route(name, { username: user.slug() });
    const postUrl = post => post.number === 1 ? app.route('discussion', { id: post.discussionId })
      : app.route('discussion.near', { id: post.discussionId, near: post.number });

    function cover(profile) {
      return profile?.cover ? m('img.ExtProfile-cover', { src: attachmentUrl(profile.cover), alt: '', decoding: 'async' }) : null;
    }

    const showcaseTemplates = () => app.forum.attribute('extShowcaseTemplates');
    const part = key => ({ 'data-style-part': key });
    const templateKey = card => card.templateKey ?? showcaseTemplates()[card.type].key;
    const compatible = (card, style) => (style.targetKey === 'showcase.frame' && style.targetVersion === 1)
      || (style.targetKey === templateKey(card) && style.targetVersion === (card.templateVersion ?? 1));
    const fullDate = new Intl.DateTimeFormat('zh-CN', { dateStyle: 'long' });
    const monthDay = new Intl.DateTimeFormat('zh-CN', { month: 'long', day: 'numeric' });
    const date = (item, short = false) => {
      if (!item.time) return null;
      const time = new Date(item.time);
      if (!Number.isFinite(time.getTime())) return null;
      const full = fullDate.format(time);
      const label = short && time.getFullYear() === new Date().getFullYear() ? monthDay.format(time) : full;
      return m('time', { datetime: item.time, title: full, ...part('meta') }, label);
    };
    const jump = (url, text, disabled, position = 'item-title') =>
      url && !disabled ? m(Link, { href: url, ...part(position) }, text) : m('span', part(position), text);
    const NativeImage = {
      view({ attrs: { src, label = '', full = false, iconName = 'image' }, state }) {
        if (!src || state.failed === src) {
          return m('span.ExtProfile-mediaPlaceholder', { ...part('media'), role: full ? 'status' : undefined }, [
            icon(iconName), full ? '图片暂不可用' : null,
          ]);
        }
        const image = m('img', {
          ...part('media'), src, alt: label, loading: full ? undefined : 'lazy', decoding: 'async',
          onload: full ? () => { state.loaded = src; } : undefined,
          onerror: () => { state.failed = src; },
        });
        return full && state.loaded !== src ? [image, m('span.ExtProfile-mediaLoading[role=status]', '正在加载图片…')] : image;
      },
    };
    const media = (item, iconName) => m(NativeImage, { src: item.thumbnail ?? thumbnailUrl(item.image), iconName });

    class PhotoViewer extends Modal {
      oninit(vnode) {
        super.oninit(vnode);
        this.index = this.attrs.index;
      }
      className() { return 'ExtProfile-mediaModal'; }
      title() { return this.attrs.title; }
      onready() { this.stage?.focus({ preventScroll: true }); }
      onremove(vnode) {
        super.onremove?.(vnode);
        requestAnimationFrame(() => {
          if (!app.modal.modal) this.attrs.trigger?.focus({ preventScroll: true });
        });
      }
      move(step) {
        const total = this.attrs.items.length;
        this.index = (this.index + step + total) % total;
      }
      content() {
        const photo = this.attrs.items[this.index];
        const total = this.attrs.items.length;
        return m('.Modal-body.ExtProfile-mediaViewer', {
          onkeydown: event => {
            if (total < 2 || !['ArrowLeft', 'ArrowRight'].includes(event.key)) return;
            event.preventDefault();
            this.move(event.key === 'ArrowLeft' ? -1 : 1);
          },
        }, [
          m('.ExtProfile-mediaStage', {
            tabindex: -1,
            oncreate: ({ dom }) => { this.stage = dom; },
            onpointerdown: event => {
              if (event.pointerType === 'touch' && total > 1) this.swipe = [event.clientX, event.clientY];
            },
            onpointercancel: () => { this.swipe = null; },
            onpointerup: event => {
              const swipe = this.swipe;
              this.swipe = null;
              if (!swipe) return;
              const x = event.clientX - swipe[0];
              const y = event.clientY - swipe[1];
              if (Math.abs(x) >= 48 && Math.abs(x) >= Math.abs(y) * 1.5) this.move(x < 0 ? 1 : -1);
            },
          }, m(NativeImage, { key: photo.id, src: photo.image, label: photo.caption ? '' : photo.title, full: true })),
          m('.ExtProfile-mediaViewerFooter', [
            total > 1 ? m('.ExtProfile-mediaNavigation', [
              button(icon('chevron-left'), () => this.move(-1), { className: 'Button Button--icon', 'aria-label': '上一张' }),
              m('span[aria-live=polite]', (this.index + 1) + ' / ' + total),
              button(icon('chevron-right'), () => this.move(1), { className: 'Button Button--icon', 'aria-label': '下一张' }),
            ]) : null,
            photo.caption ? m('p.ExtProfile-mediaCaption', photo.caption) : null,
          ]),
        ]);
      }
    }

    class AchievementDetails extends Modal {
      className() { return 'ExtProfile-achievementModal'; }
      title() { return this.attrs.item.title; }
      onremove(vnode) {
        super.onremove?.(vnode);
        requestAnimationFrame(() => {
          if (!app.modal.modal) this.attrs.trigger?.focus({ preventScroll: true });
        });
      }
      content() {
        const { item } = this.attrs;
        return m('.Modal-body.ExtProfile-achievementDetails', [
          m('span.ExtProfile-achievementIcon', icon(item.icon || 'award')),
          item.description ? m('p', item.description) : null,
          item.time ? m('small', ['获得于 ', date(item)]) : null,
        ]);
      }
    }

    function templateItems(card) {
      const config = card.config;
      if (card.type === 'gallery' && !card.sample) {
        return config.images.map(id => ({ id, image: attachmentUrl(id), title: config.captions?.[id] || '图片' }));
      }
      if (card.type === 'bio' && !card.sample) {
        return [{ id: card.id, title: card.title, description: config.text, fields: config.fields, links: config.links }];
      }
      return card.items ?? card.posts ?? [];
    }

    function animeLabels(card) {
      return showcaseTemplates()[card.type].labels.map((fallback, index) => card.config.slots?.[index]?.label?.trim() ?? fallback);
    }

    function animeSlots(labels, items) {
      const bySlot = new Map(items.map(item => [item.slot, item]));
      return labels.map((label, index) => ({ label, item: bySlot.get(index) ?? null }));
    }

    function loadRenderer(url) {
      if (!renderers.has(url)) {
        renderers.set(url, import(url).then(({ default: create }) => {
          if (typeof create !== 'function') throw new Error('Invalid showcase renderer');
          return create;
        }).catch(error => { renderers.delete(url); throw error; }));
      }
      return renderers.get(url);
    }

    const LiveTemplate = {
      oninit({ attrs: { template, card, ownerId, owner }, state }) {
        const storage = owner ? window.ExtShowcaseStorage.owner({ cardId: card.id, ownerId, template,
          active: () => !state.removed, durable: () => true, published: () => state.publicStorage })
          : window.ExtShowcaseStorage.readOnly(template.storageKeys ?? {}, () => state.publicStorage);
        state.publicStorage = card.storage;
        const fail = error => {
          if (state.removed || state.failed) return;
          console.error('Showcase ' + template.key, error);
          state.failed = true;
          m.redraw();
        };
        loadRenderer(template.assetUrl).then(create => {
          if (state.removed) return;
          const { live: resources, readOnlyContent: content } = window.ExtTemplateResources;
          const component = create({ m, part, api: window.ExtTemplateApi, storage, content, resources });
          if (typeof component?.view !== 'function') throw new Error('Missing showcase view');
          state.component = {};
          for (const hook of ['view', 'oninit', 'oncreate', 'onbeforeupdate', 'onupdate', 'onbeforeremove', 'onremove']) {
            if (typeof component[hook] !== 'function') continue;
            state.component[hook] = function (...args) {
              try {
                const result = component[hook].apply(this, args);
                if (hook === 'view' || typeof result?.then !== 'function') return result;
                return Promise.resolve(result).then(() => {
                  if (!state.removed && (hook === 'oninit' || hook === 'oncreate')) m.redraw();
                }).catch(fail);
              }
              catch (error) { fail(error); return null; }
            };
          }
          Object.setPrototypeOf(state.component, component);
          m.redraw();
        }).catch(fail);
      },
      onremove({ state }) { state.removed = true; },
      view({ state, attrs: { card, template, fallback, header, body, frame, ownerId } }) {
        state.publicStorage = card.storage;
        if (state.failed) return fallback();
        if (!state.component) return card.type === 'custom' ? frame([header(), body(m(LoadingIndicator))], false) : fallback();
        const items = templateItems(card);
        const actions = {
          openItem(id) {
            const item = findItem(items, id);
            if (!item) return '此条目暂不可打开。';
            if (['wiki', 'wiki-collection', 'anime-grid', 'music'].includes(card.type)) m.route.set(app.route('discussion', { id: item.id }));
            else if (item.discussionId) m.route.set(postUrl(item));
          },
          async playPlaylist(id, placement) {
            const detail = await playlist(window.ExtTemplateApi.get, id, placement);
            document.dispatchEvent(new CustomEvent('ext:queue-music', { detail }));
            return detail.message ?? '播放器暂不可用。';
          },
        };
        return frame([template.customHeader ? null : header(), body(m(state.component, {
          title: card.title, items, content: card.content ?? {}, options: card.templateOptions ?? {}, actions, ownerId, mode: 'live',
          ...(card.type === 'anime-grid' ? { slots: animeSlots(animeLabels(card), items) } : {}),
        }))]);
      },
    };

    function animeGrid(card, editing) {
      const labels = animeLabels(card);
      const labeledRows = [0, 3, 6].map(start => labels.slice(start, start + 3).some(Boolean));
      return m('ol.ExtProfile-animeGrid', { 'aria-label': '动画九宫格' }, animeSlots(labels, card.items ?? []).map(({ label, item }, index) => {
        const children = [
          m('.ExtProfile-animeCover', media(item ?? {}, 'film')),
          label ? m('span.ExtProfile-animeLabel', { ...part('meta'), title: label }, label) : null,
          item ? m('span.ExtProfile-animeTitle', part('item-title'), item.title) : null,
        ];
        const title = label ? `${label} · ${item?.title ?? '未选动画'}` : `第 ${index + 1} 格 · ${item?.title ?? '未选动画'}`;
        return m('li', { key: index, ...part('item'), className: labeledRows[Math.floor(index / 3)] ? 'has-slot-labels' : undefined }, item && !editing
          ? m(Link, { className: 'ExtProfile-animeTile', 'aria-label': title, href: app.route('discussion', { id: item.id }) }, children)
          : m('.ExtProfile-animeTile', [label ? null : m('span.sr-only', `第 ${index + 1} 格`),
            ...children, item ? null : m('span.sr-only', '未选动画')]));
      }));
    }

    function wikiShelf(items, editing) {
      return m('ul.ExtProfile-libraryGrid', items.map(item => {
        const content = [m('.ExtProfile-libraryCover', media(item)), m('.ExtProfile-libraryText', [
          m('span', { ...part('item-title'), title: item.title }, item.title),
          item.meta ? m('small', part('meta'), item.meta) : null,
        ])];
        return m('li', { key: item.id, ...part('item') }, editing ? m('.ExtProfile-libraryTile', content)
          : m(Link, { className: 'ExtProfile-libraryTile', href: app.route('discussion', { id: item.id }) }, content));
      }));
    }

    function cardBody(card, editor, preview) {
      const config = card.config;
      const editing = Boolean(editor || preview);
      const empty = text => m('p.ExtProfile-muted.ExtProfile-nativeEmpty', text);
      if (card.nativePending) return m('p.ExtProfile-muted.ExtProfile-nativeEmpty[role=status]', '正在更新内容…');
      if (card.nativeError) return m('.ExtProfile-nativeEmpty', [
        m('span[role=status]', '内容暂时无法更新。'),
        editor ? button('重试', () => editor.loadOwnerPreview(), { className: 'Button Button--link' }) : null,
      ]);
      if (card.type === 'custom') return empty('展柜模板暂不可用。');
      if (card.type === 'bio') {
        if (!config.text && !config.fields?.length && !config.links?.length) return empty('还没有填写简介。');
        return m('.ExtProfile-bioContent', [config.text ? m('.ExtProfile-bio', part('intro'), config.text) : null,
          config.fields?.length ? m('dl.ExtProfile-fields', config.fields.map(({label, value}) =>
            m('div', part('field'), [m('dt', label), m('dd', value)]))) : null,
          config.links?.length ? m('ul.ExtProfile-links', part('links'), config.links.map(({url, label}) =>
            m('li', editing ? label : m('a', { href: url, target: '_blank', rel: 'noopener noreferrer' }, label)))) : null]);
      }
      if (card.type === 'gallery') {
        const photos = card.sample ? card.items.map(item => ({ ...item, caption: '图片说明' }))
          : config.images.map((id, index) => ({ id, title: '第 ' + (index + 1) + ' 张图', image: attachmentUrl(id), caption: config.captions?.[id] }));
        if (!photos.length) return empty(editor ? '从附件中选择要展示的图片。' : '暂无图片。');
        return m('.ExtProfile-gallery', photos.map((photo, index) => m('figure', { key: photo.id, ...part('item') }, [
          card.sample ? media(photo) : m('button.ExtProfile-nativeButton.ExtProfile-galleryOpen[type=button]', {
            'aria-label': '查看' + photo.title + (photo.caption ? ' · ' + photo.caption : ''),
            onclick: event => app.modal.show(PhotoViewer, { title: card.title || '图集', items: photos, index, trigger: event.currentTarget }),
          }, media(photo)),
          photo.caption ? m('figcaption', part('summary'), photo.caption) : null,
        ])));
      }
      const items = card.items ?? card.posts ?? [];
      if (card.type === 'anime-grid') return items.length ? animeGrid(card, editing)
        : empty(editor ? '在内容设置中为九宫格选择动画。' : '还没有选入九宫格的动画。');
      if (card.type === 'wiki' || card.type === 'wiki-collection') {
        return items.length ? wikiShelf(items, editing) : empty(card.type === 'wiki-collection'
          ? '这个范围内暂无可见收藏。' : editor ? '选择要展示的 Wiki 条目。' : '暂无可见 Wiki 条目。');
      }
      if (!items.length) {
        switch (card.type) {
          case 'recent': return empty('这个范围内暂无可见帖子。');
          case 'achievements': return empty('暂无可见成就。');
          case 'music': return empty(editor ? '选择要展示的已发布歌单。' : '暂无可见歌单。');
          case 'canvas': return empty(config.source === 'selected' ? '暂无可见的往期展出。' : '暂无公开图层。');
          default: return empty('暂无可见内容。');
        }
      }
      if (card.type === 'recent') {
        return m('ul.ExtProfile-posts', items.map(post => m('li', { key: post.id, ...part('item') }, [
          jump(postUrl(post), post.title, editing),
          m('.ExtProfile-postInfo', [
            m('span', post.number === 1 ? '首帖' : '回复 #' + post.number),
            post.author ? m('span', post.author) : null,
            date(post, true),
          ]),
          post.description ? m('p.ExtProfile-postExcerpt', part('summary'), post.description) : null,
        ])));
      }
      if (card.type === 'achievements') {
        return m('ul.ExtProfile-badges', items.map(item => {
          const details = !card.sample && (item.description || item.time);
          const content = [m('span.ExtProfile-achievementIcon', part('icon'), icon(item.icon || 'award')), m('span', part('item-title'), item.title)];
          return m('li', { key: item.id, ...part('item') }, details ? m('button.ExtProfile-nativeButton.ExtProfile-badge[type=button]', {
            'aria-label': '查看成就 · ' + item.title,
            onclick: event => app.modal.show(AchievementDetails, { item, trigger: event.currentTarget }),
          }, content) : m('.ExtProfile-badge', content));
        }));
      }
      if (card.type === 'music') {
        return m('ul.ExtProfile-music', items.map(item => m('li', { key: item.id, ...part('item') }, [
          m('span.ExtProfile-musicIcon', part('media'), icon('music')),
          m('.ExtProfile-musicInfo', [jump(app.route('discussion', { id: item.id }), item.title, editing),
            m('small', part('meta'), item.trackCount + ' 首曲目')]),
          editing || !window.ExtMusicPlaylistActions ? m('button.Button.ExtProfile-musicPreviewPlay[disabled][type=button]', part('play'), [icon('play'), '播放歌单'])
            : m(window.ExtMusicPlaylistActions, { id: item.id, title: item.title }),
        ])));
      }
      return m('ul.ExtProfile-works', items.map(item => {
        const image = item.fullImage ?? item.image;
        const ratio = Number(item.width) > 0 && Number(item.height) > 0 ? item.width + ' / ' + item.height : item.discussionId ? '16 / 9' : '4 / 1';
        const content = [m('.ExtProfile-workArt', { style: { aspectRatio: ratio } }, media(item, 'paint-brush')),
          m('span.ExtProfile-workTitle', part('item-title'), item.title), item.meta ? m('small', part('meta'), item.meta) : null];
        return m('li', { key: item.id, ...part('item') }, item.discussionId && !editing
          ? m(Link, { className: 'ExtProfile-workTile', href: postUrl(item) }, content)
          : !item.discussionId && image && !card.sample ? m('button.ExtProfile-nativeButton.ExtProfile-workTile[type=button]', {
            'aria-label': ['查看图层', item.title, item.meta].filter(Boolean).join(' · '),
            onclick: event => app.modal.show(PhotoViewer, {
              title: item.title, items: [{ ...item, image, caption: item.meta }], index: 0, trigger: event.currentTarget,
            }),
          }, content) : m('.ExtProfile-workTile', content));
      }));
    }

    function board(profile, user, editor = null, preview = false, theme = 'forum') {
      const ownerId = user?.id() ?? null;
      const palette = profile.palette === 'custom' ? profile.customPalette : null;
      const css = sheetFor(profile.styles);
      const page = paletteStyle(palette, pageColors) ?? {};
      const accent = paletteAccent(profile);
      if (accent) page['--ext-profile-accent'] = accent;
      const arranging = editor?.arrangingLayout() ?? false;
      const activeSection = arranging ? editor.currentSection().id : null;
      const cardView = (card, dropAttrs = {}) => {
        const style = profile.styles?.[card.appliedStyleId];
        const browseRecent = !editor && user && card.type === 'recent' && (card.items ?? card.posts)?.length && card.config.source !== 'selected';
        const topics = browseRecent && card.config.scope === 'topics';
        const action = browseRecent ? jump(profileRoute(topics ? 'user.discussions' : 'user.posts', user),
          topics ? '查看讨论' : '查看帖子', preview, 'action') : m('span', part('action'));
        const header = () => m('header.ExtProfile-cardHeader', part('header'), [
          m('h2', part('title'), editor ? m('button.ExtProfile-cardTitle', { type: 'button', onclick: () => editor.selectCard(card.id, true),
            'aria-pressed': String(editor.selected === card.id) }, card.title || types[card.type].title) : card.title),
          card.type === 'wiki-collection' && card.config.scope
            ? m('span.ExtProfile-collectionScope', collectionScopes[card.config.scope]) : null,
          arranging && profile.layout ? m('span.ExtProfile-handle', { 'aria-hidden': 'true', ...editor.dragAttrs(card.id) }, '⠿') : null,
          editor && card.visibility === 'private' ? m('span.ExtProfile-muted', '仅本人') : null,
          action,
        ]);
        const body = content => m('.ExtProfile-cardBody', part('body'), content);
        const nativeContents = () => [header(), body(cardBody(card, editor, preview))];
        const template = card.showcaseTemplate;
        const frame = (contents, useTemplate = true) => m('article.ExtProfile-card', {
          key: card.id, 'data-width': card.width,
          'data-template': useTemplate ? templateKey(card) : showcaseTemplates()[card.type].key,
          'data-style-version': useTemplate ? style?.id : undefined,
          'aria-label': useTemplate && template?.customHeader ? card.title : undefined,
          ...cardPaint(useTemplate ? style : null, card, profile),
          className: editor?.selected === card.id ? 'is-selected' : '', ...part('frame'), ...dropAttrs,
        }, contents);
        if (!template?.assetUrl) return frame(nativeContents());
        if (!editor && !preview) {
          const owner = !!ownerId && app.session.user?.id() === ownerId;
          const key = [ownerId, card.id, template.key, template.version, template.assetUrl, owner].join(':');
          return m(LiveTemplate, { key, template, card, body, header, frame, ownerId, owner,
            fallback: () => frame(nativeContents(), false) });
        }
        const storageContext = editor ? {
          mode: 'owner', cardId: card.id, ownerId, durable: () => editor.canPersistTemplateStorage(card),
          write: action => editor.writeTemplateStorage(action),
          onChange: state => editor.onTemplateStorageChange(card, state),
        } : { mode: 'public', values: card.storage };
        const contentContext = editor && Object.keys(template.contentFields ?? {}).length
          ? { pick: key => editor.pickTemplateContent(card, key) } : undefined;
        return frame([header(), m(window.ExtTemplatePreview, {
          url: template.assetUrl, template: { ...template, customHeader: true }, title: card.title,
          items: templateItems(card), content: card.content, options: card.templateOptions, ownerId, theme, embedded: true,
          storageContext, contentContext,
          slotLabels: card.type === 'anime-grid' ? animeLabels(card) : undefined,
          appearance: cardPaint(style, card, profile).style, css: style?.css, styleId: style?.id,
          background: style?.imageId ? attachmentUrl(style.imageId) : undefined,
        })]);
      };
      const layout = profile.layout;
      const cards = layout ? new Map(profile.cards.map(card => [card.id, card])) : null;
      const sections = layout?.sections.filter(section => arranging || section.columns.some(column => column.length));
      return m('.ExtProfile-board', { 'data-palette': profile.palette, 'data-preset': layout?.preset,
        'data-style-theme': theme === 'forum' ? undefined : theme,
        style: page }, [
        css ? m('style', css) : null,
        !profile.cards.length ? m('p.ExtProfile-muted', editor ? '添加展柜后即可预览主页。' : '这里还没有公开展柜。') : null,
        layout ? m('.ExtProfile-sections', sections.map((section, position) => {
          const columns = section.columns.filter(column => arranging || column.length);
          const row = m('.ExtProfile-section', { key: editor ? undefined : section.id, 'data-ratio': columns.length === 1 ? 'single' : section.ratio },
            columns.map((column, index) => m('.ExtProfile-column', arranging ? editor.dropAttrs(section.id, index) : {},
              column.length ? column.map(id => cardView(cards.get(id), arranging ? editor.dropAttrs(section.id, index, id) : {}))
                : m('.ExtProfile-emptyColumn', '空列'))));
          if (!editor) return row;
          const selected = activeSection === section.id;
          return m('.ExtProfile-arrangeSection', { key: section.id, 'data-arranging': arranging ? '' : undefined, className: selected ? 'is-active' : '' }, [
            arranging ? m('.ExtProfile-arrangeHeading', [
              button('分区 ' + (position + 1), () => editor.selectSection(section.id),
                { className: 'Button--link', 'aria-pressed': String(selected) }),
              selected ? editor.addShowcaseButton(section.id) : null,
            ]) : null,
            row,
          ]);
        })) : m('.ExtProfile-grid', profile.cards.map(card => cardView(card))),
      ]);
    }

    class ImagePicker extends Modal {
      oninit(vnode) {
        super.oninit(vnode);
        this.q = '';
        this.files = [];
        this.selected = new Set(this.attrs.selected ?? []);
        this.knownFiles = new Map();
        this.load();
      }

      title() { return this.attrs.title; }
      className() { return 'ExtProfile-picker' + (this.attrs.multiple ? ' ExtProfile-picker--multiple' : ''); }

      onremove(vnode) {
        this.attrs.onDismiss?.();
        super.onremove?.(vnode);
      }

      async load(cursor) {
        if (this.loading) return;
        this.loading = true;
        this.error = false;
        try {
          const query = new URLSearchParams({ kind: 'image', state: 'active', limit: '12' });
          if (this.q.trim()) query.set('q', this.q.trim());
          if (cursor) query.set('cursor', cursor);
          const { data, meta } = await api('attachments?' + query);
          this.files = cursor ? this.files.concat(data) : data;
          if (this.attrs.multiple) {
            for (const file of data) {
              if (this.selected.has(file.id)) this.knownFiles.set(file.id, file);
            }
          }
          this.cursor = meta.nextCursor;
        } catch {
          this.error = true;
        } finally {
          this.loading = false;
          m.redraw();
        }
      }

      async upload(event) {
        const input = event.currentTarget;
        const [file] = input.files;
        input.value = '';
        if (!file || this.uploading) return;
        const modal = app.modal.modal;
        const form = new FormData();
        form.append('image', file);
        this.uploading = true;
        this.uploadError = '';
        try {
          const image = await api('attachments/images', 'POST', form);
          if (app.modal.modal !== modal) return;
          this.attrs.onpick(image.id);
          this.hide();
        } catch (error) {
          const details = error.response?.errors?.[0];
          this.uploadError = details?.code === 'attachment_quota_exceeded'
            ? (details.meta?.kind ? '图片附件空间不足。' : '个人附件总空间不足。')
            : '上传失败，请检查文件大小和格式。';
        } finally {
          this.uploading = false;
          m.redraw();
        }
      }

      content() {
        const canPick = this.attrs.canPick;
        return m('.Modal-body', [
          m('.ExtProfile-tools', [
            m('input.FormControl', { type: 'search', value: this.q, 'aria-label': '搜索图片', placeholder: '搜索我的图片',
              oninput: e => { this.q = e.target.value; }, onkeydown: e => { if (e.key === 'Enter' && !e.isComposing) { e.preventDefault(); this.load(); } } }),
            button('搜索', () => this.load(), { disabled: this.loading }),
            this.attrs.upload ? button(this.uploading ? '正在上传…' : '上传并选用', () => this.fileInput?.click(),
              { disabled: this.uploading }) : null,
            this.attrs.upload ? m('input[type=file]', {
              hidden: true, accept: 'image/jpeg,image/png,image/gif,image/webp,.jpeg,.jpg,.png,.gif,.webp',
              oncreate: ({ dom }) => { this.fileInput = dom; },
              onchange: event => this.upload(event),
            }) : null,
          ]),
          this.attrs.imageHint ? m('p.ExtProfile-muted', this.attrs.imageHint) : null,
          this.uploadError ? m('p[role=alert]', this.uploadError) : null,
          m('.ExtProfile-pickerGrid', this.files.map(file => {
            const active = this.selected.has(file.id);
            const unavailable = canPick && !canPick(file);
            return button([
              media({ image: unavailable ? undefined : file.url }), m('span', file.name),
            ], () => {
              if (this.attrs.multiple) {
                if (active) {
                  this.selected.delete(file.id);
                  this.knownFiles.delete(file.id);
                } else if (this.selected.size < this.attrs.limit) {
                  this.selected.add(file.id);
                  this.knownFiles.set(file.id, file);
                }
              } else {
                this.attrs.onpick(file.id);
                this.hide();
              }
            }, { key: file.id,
              className: active ? 'is-selected' : '',
              'aria-pressed': this.attrs.multiple ? String(active) : undefined,
              disabled: this.uploading || unavailable || (this.attrs.multiple && !active && this.selected.size >= this.attrs.limit),
            });
          })),
          this.loading ? m(LoadingIndicator) : null,
          this.error ? m('p', { role: 'alert' }, '图片加载失败，请重试。') : null,
          !this.loading && !this.error && !this.files.length ? m('p', '没有找到图片。') : null,
          !this.loading && !this.error && canPick && this.files.length && !this.files.some(canPick)
            ? m('p.ExtProfile-muted', this.cursor ? '当前列表没有合适的图片，可以继续加载或尝试搜索。' : '没有符合要求的图片。') : null,
          this.cursor ? button('加载更多', () => this.load(this.cursor), { disabled: this.loading }) : null,
          this.attrs.multiple ? m('.ExtProfile-pickerFooter', [
            m('span[role=status]', `已选 ${this.selected.size} / ${this.attrs.limit} 张`),
            button('确认选中', () => {
              const ids = [...this.selected];
              this.attrs.onpick(ids, ids.map(id => this.knownFiles.get(id)).filter(Boolean));
              this.hide();
            }, { className: 'Button--primary' }),
          ]) : null,
        ]);
      }
    }

    const sampleItem = { id: '1', discussionId: '1', number: 1, title: '一条展柜内容示例',
      description: '用于预览排版的简短说明。', time: '2026-01-01T00:00:00Z', meta: '公开示例', trackCount: 8, icon: 'star' };
    window.ExtShowcases = {
      sample(style, theme, template = style.targetKey, homePalette) {
        const templates = showcaseTemplates();
        const type = style.showcaseTemplate?.type ?? Object.keys(templates).find(key => templates[key].key === template) ?? 'wiki';
        const config = types[type].config();
        config.text = '关于我 · 这里展示公开的个人简介。';
        config.links = [{ label: '个人链接', url: '#' }];
        config.fields = [{ label: '兴趣', value: '阅读与绘画' }];
        const card = { id: 'sample', type, config, sample: true, palette: 'forum', width: 'full', appliedStyleId: style.id,
          title: templates[type].label, items: [sampleItem, { ...sampleItem, id: '2', title: '一条稍长的样例标题，便于检查换行效果' }] };
        if (type === 'anime-grid') card.items = [{ ...sampleItem, slot: 0 }, { ...sampleItem, id: '2', slot: 4, title: '一部标题稍长的动画作品' }];
        if (type === 'wiki-collection') card.items = window.ExtTemplatePreview.sampleCollection;
        if (!homePalette) card.styleAppearance = { scheme: 'original' };
        if (style.showcaseTemplate?.assetUrl) {
          return m(window.ExtTemplatePreview, {
            url: style.showcaseTemplate.assetUrl, template: style.showcaseTemplate, title: style.name ?? style.showcaseTemplate.name,
            items: type === 'custom' ? [] : ['anime-grid', 'wiki-collection'].includes(type) ? card.items
              : [sampleItem, { ...sampleItem, id: '2', title: '一条稍长的展柜内容示例', meta: '另一个分类' }],
            options: style.templateOptions, theme, width: style.previewWidth, css: style.css, styleId: style.id,
            background: style.imageId ? attachmentUrl(style.imageId) : undefined,
            appearance: cardPaint(style, card, { palette: homePalette ?? 'forum' }).style,
          });
        }
        return m('.ExtProfile.ExtShowcase-sample', { 'data-theme': theme === 'forum' ? undefined : theme },
          board({ palette: homePalette || 'forum', cards: [card], styles: { [style.id]: style } }, null, null, true, theme));
      },
      paletteTools, ImagePicker, board, cover, types, collectionScopes, showcaseTemplates, templateKey, compatible, shellAttrs,
      paletteAccent, canFollowHome, thumbnailUrl,
    };

  }, 10);
})();
