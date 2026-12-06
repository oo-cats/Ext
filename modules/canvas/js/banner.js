(() => {
  'use strict';

  const archiveViewportMargin = 200;
  const asset = path => app.forum.attribute('apiUrl') + '/' + path;
  const api = (path, method = 'GET', body) => app.request({ url: asset(path), method, body, background: true });
  const author = layer => layer.author ?? '原作者不可用';
  const meta = layer => layer.strokeCount + ' 笔' + (layer.stickerCount ? ' · ' + layer.stickerCount + ' 张贴纸' : '');
  const icon = name => m('i', { className: 'fas fa-' + name, 'aria-hidden': 'true' });

  app.initializers.add('local-ext-canvas-banner', () => {
    const Component = flarum.reg.get('core', 'common/Component');
    const Link = flarum.reg.get('core', 'common/components/Link');
    const { extend, override } = flarum.reg.get('core', 'common/extend');
    let panelNumber = 0;

    class Banner extends Component {
      oninit(vnode) {
        super.oninit(vnode);
        this.board = this.attrs.board;
        this.archived = Boolean(this.attrs.archivePath);
        this.home = this.attrs.page === 'home';
        this.base = this.attrs.archivePath ?? 'ext/canvas/boards/' + this.board.id;
        this.panelId = 'ExtCanvas-layers-' + ++panelNumber;
        this.danmaku = new window.ExtCanvasDanmaku({ interactive: true, home: this.home,
          historyUrl: this.archived ? asset(this.base + '/danmaku') : undefined,
          viewportMargin: this.archived ? archiveViewportMargin : undefined,
          onToggle: () => { this.connect(); if (this.danmaku.enabled) this.refresh(); },
          onRefresh: () => this.refresh(),
          onPanel: () => this.closePanel(false),
        });
        this.danmaku.update(this.board);
        this.gallery = [];
        this.hits = [];
        this.request = 0;
        this.focusKey = 0;
        this.connect();
        this.onForeground = () => { if (this.canRefreshAutomatically()) this.refresh(); };
        window.addEventListener('focus', this.onForeground);
        document.addEventListener('visibilitychange', this.onForeground);
        this.poll();
      }

      onremove(vnode) {
        this.removed = true;
        window.removeEventListener('focus', this.onForeground);
        document.removeEventListener('visibilitychange', this.onForeground);
        clearTimeout(this.pollTimer);
        this.live?.stop();
        this.danmaku.stop();
        super.onremove(vnode);
      }

      connect() {
        const wanted = !this.archived && this.board?.danmakuEnabled && this.danmaku.enabled;
        if (!wanted) {
          this.live?.stop();
          this.live = null;
        } else if (!this.live || this.live.closed) {
          this.live = new window.ExtCanvasLive({
            ticket: async () => (await api(this.base + '/tickets', 'POST', { streams: ['danmaku'] })).data,
            status: label => {
              if (label === '席位已变更') this.live?.stop();
              if (label === '已同步' || label === '席位已变更') this.refresh();
            },
            receive: message => {
              if (message.type === 'danmaku.changed' || message.type === 'ready') {
                this.danmaku.hint(message.periodId, message.throughSeq ?? message.danmakuSeq, message.visibilityRevision, message.change);
              }
              if (message.type === 'danmaku.disabled' || message.type === 'board.changed' || message.visibleRevision !== undefined
                && message.visibleRevision !== this.board?.visibleRevision) this.refresh();
            },
          });
          this.live.connect();
        }
      }

      canRefreshAutomatically() {
        if (document.hidden) return false;
        if (!this.archived) return true;
        if (!this.element?.isConnected) return false;
        const rect = this.element.getBoundingClientRect();
        return rect.width > 0 && rect.height > 0
          && rect.bottom > -archiveViewportMargin && rect.top < window.innerHeight + archiveViewportMargin
          && rect.right > -archiveViewportMargin && rect.left < window.innerWidth + archiveViewportMargin;
      }

      poll() {
        const waiting = this.board?.renderState === 'pending' || !this.board?.preview;
        const delay = this.archived ? (waiting && this.board ? 4000 : 30000) : this.pollDelay ?? 15000;
        this.pollTimer = setTimeout(async () => {
          if (this.canRefreshAutomatically() && (this.archived || waiting || !this.live?.ready)) await this.refresh();
          if (!this.removed) this.poll();
        }, delay + Math.random() * 1800);
      }

      async refresh() {
        if (this.refreshing || this.removed) return;
        this.refreshing = true;
        try {
          const { data } = await api(this.base);
          if (this.removed) return;
          if (data.visibleRevision !== this.board?.visibleRevision || (!this.archived && data.currentPeriodId !== this.board?.currentPeriodId)) {
            this.closePanel(false);
          }
          this.board = data;
          this.pollDelay = 15000;
        } catch (error) {
          if (!this.removed && [403, 404].includes(Number(error.status))) this.board = null;
          this.pollDelay = Math.min(60000, (this.pollDelay ?? 15000) * 2);
        } finally {
          this.refreshing = false;
          if (!this.removed) {
            this.danmaku.update(this.board);
            this.connect();
            m.redraw();
          }
        }
      }

      closePanel(focus = true) {
        ++this.request;
        this.panel = null;
        this.focusLayer(null);
        this.loading = false;
        this.error = '';
        if (focus && this.trigger?.isConnected) this.trigger.focus();
      }

      openGallery(event) {
        this.danmaku.closePanel(false);
        this.trigger = event.currentTarget;
        this.panel = 'gallery';
        this.focusLayer(null);
        this.gallery = [];
        this.loadLayers('gallery', {});
      }

      hover(event, board) {
        event.redraw = false;
        if (event.pointerType !== 'mouse') return;
        const surface = event.currentTarget;
        if (this.hoverMask?.preview !== board.preview) {
          this.hoverMask = { preview: board.preview };
          this.loadHoverMask(surface, board, this.hoverMask);
        }
        this.hoverMask.point = { x: event.clientX, y: event.clientY };
        this.updateHoverCursor(surface);
      }

      async loadHoverMask(surface, board, mask) {
        const image = new Image();
        image.src = asset(board.preview.replace(/desktop$/, 'hover'));
        try {
          await image.decode();
          if (this.hoverMask !== mask || !surface.isConnected || image.naturalWidth !== board.width || image.naturalHeight !== board.height) return;
          const canvas = document.createElement('canvas');
          canvas.width = board.width;
          canvas.height = board.height;
          const context = canvas.getContext('2d');
          context.drawImage(image, 0, 0);
          mask.pixels = context.getImageData(0, 0, board.width, board.height).data;
          mask.width = board.width;
          mask.height = board.height;
          this.updateHoverCursor(surface);
        } catch (_) {
          // The preview remains usable without the cursor hint.
        }
      }

      updateHoverCursor(surface) {
        const { point, pixels, width, height } = this.hoverMask;
        if (!point || !pixels) return;
        const rect = surface.getBoundingClientRect();
        const x = Math.floor((point.x - rect.left) * width / rect.width);
        const y = Math.floor((point.y - rect.top) * height / rect.height);
        surface.toggleAttribute('data-ink-hover', x >= 0 && x < width && y >= 0 && y < height && pixels[(y * width + x) * 4 + 3] > 0);
      }

      pick(event) {
        if (!event.detail) { this.openGallery(event); return; }
        if (!this.board.layerCount) return;
        this.danmaku.closePanel(false);
        this.trigger = event.currentTarget;
        const rect = event.currentTarget.getBoundingClientRect();
        if (!rect.width || !rect.height) return;
        const x = Math.max(0, Math.min(this.board.width - 0.001, (event.clientX - rect.left) * this.board.width / rect.width));
        const y = Math.max(0, Math.min(this.board.height - 0.001, (event.clientY - rect.top) * this.board.height / rect.height));
        this.point = { x, y };
        this.panel = 'detail';
        this.focusLayer(null);
        this.hits = [];
        this.loadLayers('hits', this.point);
      }

      async loadLayers(kind, params, more = false) {
        if (!this.board?.visibleRevision) return;
        const request = ++this.request;
        const version = this.board.visibleRevision;
        const cursor = more ? this.next : null;
        if (!more) this.next = null;
        this.loading = true;
        this.error = '';
        try {
          const suffix = kind === 'hits' ? '/hit?' : '/layers?';
          const query = new URLSearchParams({ version, ...params, ...(cursor ? { cursor } : {}) });
          const result = await api(this.base + suffix + query);
          if (this.removed || request !== this.request) return;
          this[kind] = more ? [...this[kind], ...result.data] : result.data;
          this.next = result.meta?.nextCursor;
          if (kind === 'hits' && result.data.length) this.focusLayer(result.data[0]);
        } catch (error) {
          if (request !== this.request) return;
          const code = error.response?.errors?.[0]?.code;
          if (code === 'visible_version_changed' || code === 'board_revision_unavailable' || code === 'renderer_pending') {
            await this.refresh();
            this.error = '画板已更新，请重新点选';
          } else {
            this.error = '读取图层失败，可重试';
          }
        } finally {
          if (!this.removed && request === this.request) {
            this.loading = false;
            m.redraw();
          }
        }
      }

      select(layer) {
        this.panel = 'detail';
        this.focusLayer(layer);
        this.hits = [];
        this.next = null;
      }

      cycle() {
        const next = this.hits.indexOf(this.selected) + 1;
        if (next < this.hits.length) this.focusLayer(this.hits[next]);
        else if (this.next) this.loadLayers('hits', this.point, true);
        else this.focusLayer(this.hits[0]);
      }

      async focusLayer(layer) {
        if (this.selected === layer) return;
        this.selected = layer;
        this.focus = null;
        if (!layer?.raster || !this.board?.preview || this.board.layerCount < 2) return;

        const focus = this.focus = { key: ++this.focusKey };
        const url = asset(layer.raster.replace(/\/raster(?=\?|$)/, '/focus'));
        try {
          const { data } = await app.request({ url, background: true, errorHandler() {} });
          if (this.removed || focus !== this.focus || !data?.background || !data?.selected) return;
          focus.parts = ['background', 'below', 'selected', 'above'].filter(part => data[part]).map(part => [part, data[part]]);
          focus.remaining = focus.parts.length;
        } catch {
          if (this.removed || focus !== this.focus) return;
          this.focus = null;
        }
        m.redraw();
      }

      async focusImage(focus, image) {
        try {
          await image.decode();
        } catch {
          if (this.removed || focus !== this.focus) return;
          this.focus = null;
          m.redraw();
          return;
        }
        if (!this.removed && focus === this.focus && --focus.remaining === 0) m.redraw();
      }

      async like(layer) {
        if (this.archived || this.liking || !this.board?.canLike || layer.isAuthor) return;
        this.liking = true;
        this.error = '';
        try {
          const { data } = await api(this.base + '/layers/' + layer.layerId + '/like', 'PUT', { liked: !layer.liked });
          for (const item of [layer, ...this.hits, ...this.gallery]) {
            if (item.layerId === layer.layerId) Object.assign(item, data);
          }
        } catch (_) {
          this.error = '点赞状态更新失败，可重试';
        } finally {
          this.liking = false;
          if (!this.removed) m.redraw();
        }
      }

      artwork(board) {
        const attrs = { style: { aspectRatio: board.width + ' / ' + board.height } };
        const fallback = board.renderState === 'failed' ? '画板预览暂未生成' : '画板准备中…';
        const picture = board.preview ? m('picture', [
          m('source', { media: '(max-width: 767px)', srcset: asset(board.preview.replace(/desktop$/, 'mobile')) }),
          m('img.ExtCanvas-bannerImage', { src: asset(board.preview), width: board.width, height: board.height,
            alt: board.title || '画板', draggable: false, onerror: () => this.refresh() }),
        ]) : m('.ExtCanvas-bannerPlaceholder', { role: 'status' }, fallback);
        const focus = this.focus;
        const focused = focus?.remaining === 0;
        const hover = this.home && board.preview;
        return m('.ExtCanvas-bannerArtwork', attrs, [
          board.layerCount && board.visibleRevision ? m('button.ExtCanvas-pickSurface', { type: 'button', 'aria-label': '点选画板图层', title: '点击画作查看图层',
            className: focused ? 'ExtCanvas-pickSurface--focused' : undefined, onclick: event => this.pick(event),
            onpointermove: hover ? event => this.hover(event, board) : undefined,
            onpointerleave: hover ? event => {
              event.redraw = false;
              if (this.hoverMask) this.hoverMask.point = null;
              event.currentTarget.removeAttribute('data-ink-hover');
            } : undefined,
            onupdate: hover ? ({ dom }) => {
              if (this.hoverMask?.preview === board.preview) return;
              this.hoverMask = null;
              dom.removeAttribute('data-ink-hover');
            } : undefined,
            onremove: hover ? () => { this.hoverMask = null; } : undefined,
          }, [picture, focus?.parts && m('span.ExtCanvas-bannerFocus', { className: focused ? 'ExtCanvas-bannerFocus--ready' : undefined },
            focus.parts.map(([part, path]) => m('img', { key: focus.key + ':' + part, 'data-part': part,
              src: asset(path), alt: '', oncreate: ({ dom }) => this.focusImage(focus, dom) })))]) : picture,
          board.danmakuEnabled && this.danmaku.stage(),
        ]);
      }

      popup() {
        if (!this.panel) return null;
        const gallery = this.panel === 'gallery';
        const layer = this.selected;
        return m('section.ExtCanvas-layerPopup', { id: this.panelId, 'aria-label': gallery ? '全部图层' : '图层详情',
          oncreate: ({ dom }) => dom.querySelector('.ExtCanvas-popupClose').focus({ preventScroll: true }),
          onkeydown: event => { if (event.key === 'Escape') this.closePanel(); },
        }, [
          m('.ExtCanvas-popupHeader', [
            m('strong', gallery ? '全部图层' : '图层详情'),
            m('button.Button.ExtCanvas-popupClose', { type: 'button', 'aria-label': '关闭图层面板', onclick: () => this.closePanel() }, '×'),
          ]),
          gallery ? m('.ExtCanvas-popupRows', this.gallery.map(item => m('button.ExtCanvas-popupRow', {
            key: item.layerId, type: 'button', onclick: () => this.select(item),
          }, [
            m('img', { src: asset(item.thumbnail), alt: '', loading: 'lazy' }),
            m('span', [m('strong', author(item)), m('small', meta(item))]), m('span', [icon('heart'), ' ', item.count]),
          ]))) : layer && m('.ExtCanvas-popupDetail', [
            m('img', { src: asset(layer.thumbnail), alt: '', loading: 'lazy' }),
            m('.ExtCanvas-popupIdentity', [
              layer.authorUsername ? m(Link, { href: app.route('user', { username: layer.authorUsername }) }, author(layer)) : m('strong', author(layer)),
              m('span', meta(layer)),
            ]),
            !this.archived && this.board.canLike && !layer.isAuthor ? m('button.Button', { type: 'button', disabled: this.liking,
              'aria-label': layer.liked ? '取消点赞' : '点赞', 'aria-pressed': String(layer.liked), onclick: () => this.like(layer),
            }, [icon('heart'), ' ', layer.count]) : m('span.ExtCanvas-likeCount', [icon('heart'), ' ', layer.count]),
            !this.archived && layer.canEdit && m(Link, { className: 'Button', href: app.route('ext.canvas.edit', { layer: layer.layerId }) }, '编辑这层'),
            (this.hits.length > 1 || this.next) && m('button.Button', { type: 'button', disabled: this.loading, onclick: () => this.cycle() }, '查看重叠图层'),
          ]),
          this.error && m('p.ExtCanvas-popupState[role=alert]', this.error),
          this.loading && m('p.ExtCanvas-popupState[role=status]', '正在读取图层…'),
          !this.loading && !this.error && (gallery ? !this.gallery.length : !layer) && m('p.ExtCanvas-popupState', gallery ? '还没有已发布图层' : '这里没有笔迹或贴纸'),
          gallery && this.next && m('button.Button.ExtCanvas-popupMore', { type: 'button', disabled: this.loading,
            onclick: () => this.loadLayers('gallery', {}, true) }, '加载更多'),
        ]);
      }

      view() {
        const board = this.board;
        if (!board) return this.attrs.fallback;
        if (!this.archived && !board.displayOn?.includes(this.attrs.page)) return this.attrs.fallback;
        const number = this.archived ? board.number : board.currentPeriodNumber;
        const banner = m('section.ExtCanvas-banner', { 'aria-label': board.title || '画板' }, [
          this.artwork(board),
          m('.ExtCanvas-bannerBar', [
            this.danmaku.controls(board, !this.archived),
            m('.ExtCanvas-bannerActions', [
              number && m('span.ExtCanvas-boardNumber', '第 ' + number + ' 版'),
              !!board.layerCount && board.visibleRevision && m('button.Button.ExtCanvas-layerListButton', { type: 'button',
                'aria-expanded': String(this.panel === 'gallery'), 'aria-controls': this.panel ? this.panelId : undefined,
                onclick: event => this.panel === 'gallery' ? this.closePanel() : this.openGallery(event),
              }, [icon('layer-group'), ' 图层 · ', board.layerCount]),
              !this.archived && (!this.home || board.canDraw) && m(Link,
                { className: 'Button ExtCanvas-openEditor' + (this.home ? ' Button--primary' : ''), href: app.route('ext.canvas.edit') },
                [icon(board.canDraw ? 'pen' : 'external-link-alt'), board.canDraw ? ' 进入画板' : ' 查看画板']),
            ]),
            this.popup(),
            this.danmaku.popup(),
          ]),
        ]);
        return this.home ? m('.ExtCanvas-home.container', banner) : banner;
      }
    }

    class PostArchive extends Component {
      oncreate(vnode) {
        super.oncreate(vnode);
        this.observer = new IntersectionObserver(entries => {
          if (entries.some(entry => entry.isIntersecting)) {
            this.observer.disconnect();
            this.load();
          }
        }, { rootMargin: `${archiveViewportMargin}px` });
        this.observer.observe(vnode.dom);
      }

      onremove(vnode) {
        this.removed = true;
        this.observer?.disconnect();
        super.onremove(vnode);
      }

      async load() {
        this.error = false;
        try {
          const { data } = await api(this.attrs.path);
          if (!this.removed) this.board = data;
        } catch (error) {
          this.unavailable = [403, 404].includes(Number(error.status));
          this.error = true;
        } finally {
          if (!this.removed) m.redraw();
        }
      }

      view() {
        const unavailable = m('p.ExtCanvas-archiveStatus[role=status]', '画板归档暂不可用');
        return m('.ExtCanvas-archiveContent', this.board ? m(Banner, {
          board: this.board, archivePath: this.attrs.path, fallback: unavailable,
        }) : this.unavailable ? unavailable : m('.ExtCanvas-archiveStatus[role=status]', [
          this.error ? '读取画板归档失败' : '正在读取画板归档…',
          this.error && m('button.Button[type=button]', { onclick: () => this.load() }, '重试'),
        ]));
      }
    }

    flarum.reg.onLoad('core', 'forum/components/CommentPost', module => {
      const proto = (module.default ?? module).prototype;
      const refresh = function (_, vnode) {
        const body = this.isEditing() ? null : vnode.dom.querySelector('.Post-body');
        const nodes = body?.querySelectorAll('.ExtCanvas-archiveEmbed[data-post][data-board][data-period]');
        if (!nodes?.length && !this.extCanvasArchives) return;
        const mounts = this.extCanvasArchives ??= new Set();
        for (const el of mounts) {
          if (!body?.contains(el)) {
            m.mount(el, null);
            mounts.delete(el);
          }
        }
        for (const node of nodes ?? []) {
          const { post, board, period } = node.dataset;
          if (post !== String(this.attrs.post.id()) || ![board, period].every(id => /^[1-9]\d{0,18}$/.test(id)) || mounts.has(node)) continue;
          mounts.add(node);
          // TextFormatter owns the placeholder. Mithril owns its children after mounting.
          m.mount(node, { view: () => m(PostArchive, { path: 'ext/canvas/posts/' + post + '/boards/' + board + '/periods/' + period }) });
        }
      };
      extend(proto, 'oncreate', refresh);
      extend(proto, 'onupdate', refresh);
      extend(proto, 'onremove', function () {
        for (const el of this.extCanvasArchives ?? []) m.mount(el, null);
        this.extCanvasArchives?.clear();
      });
    });

    const mount = (extension, name, pageForRoute) => flarum.reg.onLoad(extension, name, module => {
      override((module.default ?? module).prototype, 'hero', function (original) {
        const board = app.forum.attribute('extCanvas');
        const path = m.route.get().split('?')[0].replace(/\/$/, '');
        const page = pageForRoute(path);
        if (!page || !board?.displayOn.includes(page)) return original();
        return m(Banner, { key: `${board.id}:${page}`, board, page, fallback: original() });
      });
    });
    mount('core', 'forum/components/IndexPage', path => path === '' ? 'home' : path === '/all' ? 'discussions' : null);
    mount('flarum-tags', 'forum/components/TagsPage', path => path === '/tags' ? 'tags' : null);
  });
})();
