export default function createCanvasEditor(DraftSaver, drawStroke) {
  const api = (path, method = 'GET', body, background = false, timeout) => app.request({
    url: asset(path), method, body, background, timeout, errorHandler() {},
  });
  const asset = path => app.forum.attribute('apiUrl') + '/' + path;
  const route = 'ext/canvas/boards';
  const stickerLimit = 32;
  const id = () => crypto.randomUUID().replace(/-/g, '');
  const fresh = () => ({ schemaVersion: 1, brushVersion: 1, strokes: [], stickers: [] });
  const button = (label, action, disabled = false) => m('button.Button', { type: 'button',
    onclick: action, disabled }, label);
  const toNumber = (value, scale = 10) => Math.sign(value) * Math.round(Math.abs(value) * scale) / scale || 0;

  const Component = flarum.reg.get('core', 'common/Component');
  const Link = flarum.reg.get('core', 'common/components/Link');
  const Dropdown = flarum.reg.get('core', 'common/components/Dropdown');
  const Button = flarum.reg.get('core', 'common/components/Button');
  const tools = {
    pen: ['画笔', 'pen'], eraser: ['橡皮', 'eraser'], line: ['直线', 'minus'],
    rect: ['矩形', 'square'], ellipse: ['椭圆', 'circle'], sticker: ['贴纸', 'sticky-note'],
    hand: ['平移', 'hand-paper'],
  };
  const icon = name => m('i', { className: 'fas fa-' + name, 'aria-hidden': 'true' });
  const shapes = ['line', 'rect', 'ellipse'];
  const menuAction = (label, symbol, onclick, disabled = false) => m(Button, {
    icon: 'fas fa-' + symbol, onclick, disabled,
  }, label);
  const iconButton = (label, symbol, onclick, disabled = false, pressed) => m('button.ExtCanvas-tool', {
    type: 'button', title: label, 'aria-label': label, onclick, disabled,
    'aria-pressed': pressed === undefined ? undefined : String(pressed),
  }, icon(symbol));
  const draftTime = new Intl.DateTimeFormat('zh-CN', { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
  const revealOffset = (start, end, edge, length) => end - start > length ? 0
    : start < edge ? start - edge : Math.max(0, end - edge - length);

  return class CanvasEditor extends Component {
    oninit(vnode) {
      super.oninit(vnode);
      this.clientId = id();
      this.tool = 'hand';
      this.color = '#253043';
      this.size = 8;
      this.content = fresh();
      this.redo = [];
      this.edits = [];
      this.images = new Map();
      this.stickerNames = new Map();
      this.peers = new Map();
      this.myLayers = [];
      this.workspaceRequest = 0;
      this.peerUndo = new Map();
      this.zoom = 1;
      this.touches = new Map();
      this.beforeUnload = event => {
        if (!this.allowUnload && (this.dirty || this.editingGesture)) {
          event.preventDefault();
          event.returnValue = '';
        }
      };
      this.fullscreenChanged = () => m.redraw();
      this.guardLinks = event => {
        if ((!this.dirty && !this.editingGesture) || event.defaultPrevented || event.button !== 0
          || event.ctrlKey || event.altKey || event.shiftKey || event.metaKey) return;
        const link = event.target.closest?.('a[href]');
        if (!link || link.target && link.target !== '_self' || link.hasAttribute('download')) return;
        const url = new URL(link.href, location.href);
        if (url.origin !== location.origin || url.pathname.startsWith(new URL(asset(''), location.href).pathname)) return;
        if (url.pathname === location.pathname && url.search === location.search) return;
        if (!window.confirm('当前有未保存的画稿修改，要离开画板吗？')) {
          event.preventDefault();
          event.stopPropagation();
        }
      };
      window.addEventListener('beforeunload', this.beforeUnload);
      document.addEventListener('fullscreenchange', this.fullscreenChanged);
      document.addEventListener('click', this.guardLinks, true);
      this.load();
      this.poll = setInterval(() => this.backgroundRefresh(), 5000);
      this.autosave = setInterval(() => this.saver?.request(), 10000);
      this.renew = setInterval(() => {
        if (this.seat && !this.busy) this.touch().catch(error => this.fail(error));
      }, 30000);
    }

    oncreate(vnode) {
      super.oncreate(vnode);
      this.root = vnode.dom;
      this.paint();
    }

    onremove(vnode) {
      this.removed = true;
      window.removeEventListener('beforeunload', this.beforeUnload);
      document.removeEventListener('fullscreenchange', this.fullscreenChanged);
      document.removeEventListener('click', this.guardLinks, true);
      clearInterval(this.poll);
      clearInterval(this.autosave);
      clearInterval(this.renew);
      clearTimeout(this.flushTimer);
      cancelAnimationFrame(this.frame);
      this.transform?.destroy();
      this.saver?.stop();
      this.live?.stop();
      if (this.seat && !this.dirty && !this.editingGesture && !this.busy) this.leave(false).catch(() => {});
      super.onremove(vnode);
    }

    async load() {
      await this.run(async () => {
        const { data: boards } = await api(route);
        if (!boards.length) { this.unavailable = true; return; }
        this.base = route + '/' + boards[0].id;
        await this.refresh();
      });
    }

    async refresh() {
      ++this.workspaceRequest;
      const { data } = await api(this.base + '/workspace');
      if (this.removed) return;
      this.board = data;
      await Promise.all([this.refreshImages(), this.refreshLayers()]);
      this.refreshFailed = false;
    }

    async refreshAfterChange(message) {
      if (this.removed) return;
      if (message) window.ExtCommunity.notifySuccess(message);
      // The write succeeded. Only the read may need retrying.
      try { await this.refresh(); }
      catch { this.refreshFailed = true; }
    }

    async backgroundRefresh() {
      if (!this.base || this.removed || this.busy || this.backgroundRefreshing) return;
      const request = ++this.workspaceRequest;
      this.backgroundRefreshing = true;
      try {
        const { data } = await api(this.base + '/workspace');
        if (this.removed || this.busy || request !== this.workspaceRequest) return;
        const periodChanged = data.currentPeriodId !== this.board.currentPeriodId;
        const changed = this.refreshFailed || periodChanged || data.visibleRevision !== this.board.visibleRevision;
        const layersChanged = changed || data.headRevision !== this.board.headRevision || data.canDraw !== this.board.canDraw;
        const generationChanged = data.generation !== this.board.generation;
        this.board = data;
        if (this.roster && (!data.session?.host || data.session.id !== this.roster.id || data.session.seat?.leaseId !== this.seat?.leaseId)) {
          this.roster = null;
        }
        if (this.seat && (generationChanged || data.session?.seat?.leaseRevision !== this.seat.leaseRevision
          || data.session?.seat?.leaseId !== this.seat.leaseId)) {
          this.error = data.session?.restrictedUntil ? '' : (generationChanged ? '画板已换版。' : '当前窗口已退出编辑。')
            + (this.dirty ? '可以下载当前画稿图片。' : '');
          this.saver.stop();
          this.seat = null;
          if (this.active) this.finish(null, false, true);
          this.selectTool('hand');
          this.connect();
          this.plan = null;
          this.paint();
        }
        if (this.seat && data.session?.id === this.session.id) this.session = data.session;
        if (this.seat && periodChanged) this.connect();
        await Promise.all([changed && this.refreshImages(), layersChanged && this.refreshLayers()]);
        if (request === this.workspaceRequest) this.refreshFailed = false;
        m.redraw();
      } catch (error) { if (!this.removed && !this.refreshFailed && request === this.workspaceRequest) this.fail(error); }
      finally { this.backgroundRefreshing = false; }
    }

    async refreshLayers(more = false) {
      const { headRevision: version, visibleRevision, canDraw } = this.board;
      if (!canDraw || version === null) {
        this.myLayers = [];
        this.layerCursor = null;
        return;
      }
      const cursor = more ? this.layerCursor : null;
      if (more && !cursor) return;
      const query = new URLSearchParams({ version, mine: '1', ...(cursor ? { cursor } : {}) });
      const { data, meta } = await api(this.base + '/layers?' + query, 'GET', undefined, true).catch(error => {
        if (!more || error.response?.errors?.[0]?.code !== 'board_revision_conflict') throw error;
        return { data: null };
      });
      if (data === null) { await this.refresh(); return; }
      if (this.board.headRevision !== version || this.board.visibleRevision !== visibleRevision || !this.board.canDraw) return;
      if (more && this.layerCursor !== cursor) return;
      this.myLayers = more ? [...this.myLayers, ...data] : data;
      this.layerCursor = meta?.nextCursor;
    }

    async refreshImages() {
      const board = this.board;
      if (!board?.visibleRevision || !this.seat) {
        this.plan = null;
        this.paint();
        return;
      }
      const { data } = await api(this.base + '/view/segments/' + board.visibleRevision);
      await Promise.all([data.background, ...data.segments.map(segment => segment.url)].filter(Boolean)
        .map(url => this.image(url).loaded));
      if (board.visibleRevision === this.board.visibleRevision && this.seat) {
        this.plan = data;
        this.paint();
      }
    }

    async run(action) {
      if (this.busy || this.removed) return;
      ++this.workspaceRequest;
      this.busy = true;
      this.error = '';
      try { await action(); } catch (error) { if (error !== this.saver?.failed) this.fail(error); }
      finally { this.busy = false; this.saver?.pump(); m.redraw(); }
    }

    fail(error) {
      const code = error?.response?.errors?.[0]?.code ?? error?.message;
      if (code === 'room_restricted' && this.board?.session) {
        this.board.session.restrictedUntil = error.response.errors[0].meta.until;
        this.error = '';
        m.redraw();
        return;
      }
      const download = this.showOwn() ? '可以下载当前画稿图片。' : '';
      const messages = {
        seat_limit_reached: '同时绘画的人数已满，请稍后再试。',
        seat_exists: '你已在另一个窗口编辑，可以切换到此窗口继续。',
        lease_expired: '当前窗口已退出编辑。' + download,
        authorization_changed: '当前窗口已退出编辑。' + download,
        checkpoint_conflict: '画稿已更新，请在同步完成后重试保存。',
        checkpoint_stale: '正在更新协作进度，请稍后重试。',
        checkpoint_timeout: '协作同步超时，请重试保存。',
        connection_lost: '协作连接中断，请在重新连接后再试。',
        renderer_pending: '画板正在生成预览。',
        draft_revision_conflict: '草稿已更新。' + download,
        layer_revision_conflict: '图层已更新。' + download,
        sync_backlog: '正在同步笔迹，完成后可保存。',
        realtime_not_ready: '画稿仍保留在此页面，请在同步完成后再试。',
        invalid_canvas_image: '无法读取所选图片。',
        period_changed: '画板已换版。' + download,
        period_rollover_due: '画板正在换版，画稿仍保留在此页面。',
        canvas_publication_empty: '画一笔或放一张贴纸后即可发布。',
        draft_in_use: '另一个窗口正在编辑这份草稿，退出编辑后即可删除。',
        layer_in_use: '另一个窗口正在编辑此图层，退出编辑后即可移除。',
        layer_unavailable: '该图层已移除或已换版。',
        draft_unavailable: '该草稿已删除或已发布。',
        stroke_budget: '此图层的笔迹已达上限。',
      };
      this.error = Object.hasOwn(messages, code) ? messages[code] : '操作未完成，请重试。';
      m.redraw();
    }

    clearSaveAlert() {
      if (this.saveAlert) app.alerts.dismiss(this.saveAlert);
      this.saveAlert = null;
    }

    saveFailed(error, retry) {
      const code = error.response?.errors?.[0]?.code ?? error.message;
      const message = retry ? '草稿尚未保存，将自动重试。' :
        code === 'draft_revision_conflict' ? '草稿已在其他窗口更新，请先下载当前画稿。' : '保存失败，画稿仍在本页。';
      this.clearSaveAlert();
      this.saveAlert = app.alerts.show({ type: retry ? 'warning' : 'error' }, message);
    }

    confirmDraftReplacement() {
      return this.seat || !this.dirty || window.confirm('打开其他图层会替换本页未保存的画稿。要继续吗？');
    }

    async enter({ layerId, draftId, takeover = false } = {}) {
      if (this.editingGesture || !this.confirmDraftReplacement()) return;
      if (this.seat) {
        await this.save();
        await this.leave(false);
        await this.refresh();
      }
      let room = this.board.session;
      if (takeover) draftId = room.seat.draftId;
      const draft = draftId ? (await api(this.base + '/drafts/' + draftId)).data
        : (await api(this.base + '/drafts', 'POST', { layerId, periodId: this.board.currentPeriodId, requestId: crypto.randomUUID() })).data;
      if (takeover) {
        const seat = room.seat;
        room = { ...room, seat: (await api(this.base + '/sessions/' + room.id + '/seats/' + seat.leaseId, 'PATCH',
          { clientId: this.clientId, leaseRevision: seat.leaseRevision, takeOver: true })).data };
      } else {
        const join = room?.open ? '/sessions/' + room.id + '/seats' : '/sessions';
        room = (await api(this.base + join, 'POST', { draftId: draft.draftId, clientId: this.clientId, mode: 'solo' })).data;
      }
      this.session = room;
      this.seat = room.seat;
      if (this.tool === 'hand') this.selectTool('pen');
      this.library = null;
      this.selected = null;
      this.stickerNames.clear();
      this.draft = draft;
      this.content = draft.content;
      this.redo = [];
      this.edits = [];
      this.saver = new DraftSaver(this, async (draftId, body) =>
        (await api(this.base + '/drafts/' + draftId, 'PUT', body, true, 30000)).data);
      this.publicationId = null;
      this.layerMenu = null;
      this.images.clear();
      this.invalidate(this);
      this.connect();
      this.paint();
      await this.refreshImages();
    }

    seatFields() {
      return { leaseId: this.seat.leaseId, leaseRevision: this.seat.leaseRevision };
    }

    async touch() {
      const seat = this.seat;
      if (!seat) return;
      await api(this.base + '/sessions/' + this.session.id + '/seats/' + seat.leaseId, 'PATCH',
        { clientId: this.clientId, leaseRevision: seat.leaseRevision, active: !!this.lastAction });
      this.lastAction = null;
    }

    async toggleRoom() {
      await this.save();
      const prior = this.seat.leaseRevision;
      this.session = (await api(this.base + '/sessions/' + this.session.id, 'PATCH',
        { open: !this.session.open, expectedRevision: this.session.revision })).data;
      this.seat = this.session.seat;
      if (prior !== this.seat.leaseRevision) this.connect();
      this.live?.send({ type: 'room.refresh' });
    }

    async loadRoster(panel, trail = []) {
      if (panel.pending) return;
      panel.pending = true;
      panel.target = null;
      const cursor = trail.at(-1);
      try {
        const { data } = await api(this.base + '/sessions/' + panel.id + '/members' + (cursor ? '?cursor=' + cursor : ''));
        if (this.roster !== panel || this.removed) return;
        panel.data = data;
        panel.trail = trail;
      } catch (error) {
        if (this.roster !== panel || this.removed) return;
        this.roster = null;
        window.ExtCommunity.notifyError('无法读取协作成员，请刷新后重试。');
      } finally {
        panel.pending = false;
        m.redraw();
      }
    }

    async moderate(panel, restore) {
      if (this.roster !== panel || panel.pending || !panel.target) return;
      panel.pending = true;
      const target = panel.target;
      const body = { expectedRevision: panel.data.revision };
      const base = this.base + '/sessions/' + panel.id;
      try {
        const { data } = restore ? await api(base + '/restrictions/' + target.id, 'DELETE', body)
          : await api(base + '/removals', 'POST', { ...body, leaseId: target.leaseId,
              leaseRevision: target.leaseRevision, minutes: panel.minutes });
        if (this.roster !== panel || this.removed) return;
        ++this.workspaceRequest;
        this.session.revision = Math.max(data.revision, this.session.revision);
        this.roster = null;
        if (!restore) {
          // Durable access ended in the transaction. Prompt the realtime service to refresh display access too.
          this.live?.refreshAccess().catch(() => this.live?.send({ type: 'room.refresh' }));
        }
        this.backgroundRefresh();
        window.ExtCommunity.notifySuccess(restore ? '已解除本场限制。' : panel.minutes
          ? '已移出，' + panel.minutes + ' 分钟内不能重新加入本场。' : '已移出本场。');
      } catch (error) {
        if (this.roster !== panel || this.removed) return;
        this.roster = null;
        const code = error.response?.errors?.[0]?.code;
        window.ExtCommunity.notifyError(['member_changed', 'session_conflict', 'permission_denied'].includes(code)
          ? '成员或主持人已变更，请重新查看。' : '操作未确认，请重新查看成员状态。');
        this.backgroundRefresh();
      }
    }

    async leave(reset = true) {
      const seat = this.seat;
      if (!seat) return;
      await api(this.base + '/sessions/' + this.session.id + '/seats/' + seat.leaseId, 'DELETE',
        { clientId: this.clientId, leaseRevision: seat.leaseRevision });
      this.clearEditor();
      if (reset) await this.refresh();
    }

    clearEditor() {
      this.seat = null;
      this.session = null;
      this.draft = null;
      this.plan = null;
      this.content = fresh();
      this.edits = [];
      this.redo = [];
      this.saver?.stop();
      this.saver = null;
      this.selected = null;
      this.layerMenu = null;
      this.publicationId = null;
      this.selectTool('hand');
      this.invalidate(this);
      this.connect();
      this.paint();
    }

    get dirty() { return Boolean(this.saver?.dirty); }

    save() { return this.saver.flush(); }

    async publish() {
      await this.save();
      if (!this.draft.hasChanges) return;
      if (this.content.stickers.length && !window.confirm('发布后，贴纸会在画板公开范围内展示。')) return;
      this.publicationId ??= crypto.randomUUID();
      await api(this.base + '/drafts/' + this.draft.draftId + '/publications', 'POST', {
        ...this.seatFields(), generation: this.draft.generation, expectedDraftRevision: this.draft.draftRevision,
        requestId: this.publicationId });
      this.live?.send({ type: 'room.refresh' });
      this.clearEditor();
      await this.refreshAfterChange('已发布，正在生成公开预览。');
    }

    connect() {
      this.live?.stop();
      this.peers.clear();
      this.live = null;
      this.syncStatus = '';
      if (this.removed || !this.seat || !this.session.shared) return;
      this.live = new window.ExtCanvasLive({
        ticket: async () => (await api(this.base + '/tickets', 'POST', {
          streams: ['ink'], ...this.seatFields(), sessionId: this.session.id, clientId: this.clientId,
        })).data,
        receive: message => this.receive(message),
        onDrain: () => this.saver?.pump(),
        status: label => { this.syncStatus = label; m.redraw(); },
      });
      this.live.connect();
    }

    receive(message) {
      switch (message.type) {
        case 'snapshot': {
          this.peers.clear();
          this.peerUndo.clear();
          this.layerOrder = message.rows.map(row => row.layerId);
          for (const row of message.rows) {
            if (row.leaseId !== this.seat?.leaseId) this.peers.set(row.layerId, { content: row.content, active: row.active });
          }
          this.refreshImages().catch(error => this.fail(error));
          this.paint();
          return message.rows.find(row => row.leaseId === this.seat?.leaseId)?.throughOpSeq;
        }
        case 'ink.op':
          if (message.leaseId !== this.seat?.leaseId) this.peerOp(message);
          break;
        case 'room.state':
        case 'board.changed':
          this.backgroundRefresh();
          break;
        case 'error':
          this.fail(new Error(message.code));
          break;
      }
    }

    peerOp(op) {
      let peer = this.peers.get(op.layerId);
      if (!peer) this.peers.set(op.layerId, peer = { content: fresh(), active: null });
      const { content } = peer;
      if (op.op === 'stroke.begin') {
        peer.active = { id: op.strokeId, color: op.color, tool: op.tool, size: op.size, pointerType: op.pointerType, points: [op.point] };
      } else if (op.op === 'stroke.points' && peer.active?.id === op.strokeId) {
        if (['pen', 'eraser'].includes(peer.active.tool)) peer.active.points.push(...op.points);
        else peer.active.points[1] = op.points.at(-1);
      } else if (op.op === 'stroke.end' && peer.active) {
        if (!['pen', 'eraser'].includes(peer.active.tool) && peer.active.points.length === 1) {
          peer.active.points.push(peer.active.points[0]);
        }
        content.strokes.push(peer.active);
        if (peer.ink) drawStroke(peer.ink.getContext('2d'), peer.active);
        peer.active = null;
      } else if (op.op === 'stroke.cancel') {
        peer.active = null;
      } else if (op.op === 'stroke.remove') {
        const index = content.strokes.findIndex(stroke => stroke.id === op.strokeId);
        if (index >= 0) this.peerUndo.set(op.strokeId, content.strokes.splice(index, 1)[0]);
        if (this.peerUndo.size > 320) this.peerUndo.delete(this.peerUndo.keys().next().value);
        this.invalidate(peer);
      } else if (op.op === 'stroke.restore' && (op.stroke || this.peerUndo.has(op.strokeId))) {
        content.strokes.splice(op.index, 0, op.stroke ?? this.peerUndo.get(op.strokeId));
        this.peerUndo.delete(op.strokeId);
        this.invalidate(peer);
      } else if (op.op === 'sticker.put') {
        const index = content.stickers.findIndex(s => s.id === op.sticker.id);
        if (index >= 0) content.stickers.splice(index, 1);
        content.stickers.splice(op.index, 0, op.sticker);
      } else if (op.op === 'sticker.remove') {
        content.stickers = content.stickers.filter(s => s.id !== op.stickerId);
      }
      this.paint();
    }

    get editingGesture() { return Boolean(this.active || this.stickerGesture); }
    get canEdit() {
      return !!this.seat && !this.busy && (!this.session.shared || (!!this.live?.epoch && !this.live.full && !this.live.closed));
    }
    get width() { return this.board?.editWidth ?? 1600; }
    get height() { return this.board?.editHeight ?? 400; }

    surface() {
      const canvas = document.createElement('canvas');
      canvas.width = this.width;
      canvas.height = this.height;
      return canvas;
    }

    image(path) {
      if (!this.images.has(path)) {
        const img = new Image();
        const loaded = new Promise((resolve, reject) => {
          img.onload = () => { resolve(img); this.paint(); };
          img.onerror = () => { this.images.delete(path); reject(new Error('renderer_pending')); };
        });
        loaded.catch(() => {});
        this.images.set(path, { img, loaded });
        img.src = asset(path);
      }
      return this.images.get(path);
    }

    invalidate(row) { row.ink = null; }

    paint() {
      if (!this.root || this.removed || this.frame) return;
      this.frame = requestAnimationFrame(() => {
        this.frame = null;
        const canvas = this.root.querySelector('canvas.ExtCanvasEditor-surface');
        if (canvas && this.board) this.render(canvas.getContext('2d'));
      });
    }

    drawImage(ctx, path, width, height) {
      if (!path) return;
      const { img } = this.image(path);
      if (img.complete && img.naturalWidth) ctx.drawImage(img, 0, 0, width, height);
    }

    render(ctx) {
      ctx.clearRect(0, 0, this.width, this.height);
      ctx.fillStyle = this.board.backgroundColor;
      ctx.fillRect(0, 0, this.width, this.height);
      const rows = new Map(this.peers);
      if (this.showOwn()) rows.set(this.draft?.layerId ?? 'local', this);
      if (this.plan) {
        this.drawImage(ctx, this.plan.background, this.width, this.height);
        for (const item of this.plan.segments) {
          this.drawImage(ctx, item.url, this.width, this.height);
          if (rows.has(item.nextLayer)) {
            this.renderLayer(ctx, rows.get(item.nextLayer));
            rows.delete(item.nextLayer);
          }
        }
      } else {
        this.drawImage(ctx, this.board.preview, this.width, this.height);
      }
      for (const layer of this.layerOrder ?? []) {
        if (rows.has(layer)) {
          this.renderLayer(ctx, rows.get(layer));
          rows.delete(layer);
        }
      }
      for (const row of rows.values()) this.renderLayer(ctx, row);
    }

    showOwn() { return !!this.seat || this.dirty; }

    renderLayer(ctx, row) {
      for (const sticker of row.content.stickers) {
        const s = row === this && this.stickerGesture?.id === sticker.id ? this.stickerGesture : sticker;
        const media = row === this ? this.draft?.media?.[s.attachmentId] : s.attachmentId;
        if (!media) continue;
        const { img } = this.image(this.base + '/media/' + media);
        if (!img.complete || !img.naturalWidth) continue;
        ctx.save();
        ctx.translate(s.x, s.y);
        ctx.rotate(s.rotation * Math.PI / 180);
        ctx.drawImage(img, -s.width / 2, -s.height / 2, s.width, s.height);
        ctx.restore();
      }
      if (!row.ink || row.ink.width !== this.width || row.ink.height !== this.height) {
        row.ink = this.surface();
        const ink = row.ink.getContext('2d');
        for (const stroke of row.content.strokes) drawStroke(ink, stroke);
      }
      const active = row === this ? this.active?.stroke : row.active;
      if (active) {
        this.working ??= this.surface();
        if (this.working.width !== this.width || this.working.height !== this.height) this.working = this.surface();
        const temp = this.working.getContext('2d');
        temp.clearRect(0, 0, this.width, this.height);
        temp.drawImage(row.ink, 0, 0);
        drawStroke(temp, active, false);
        ctx.drawImage(this.working, 0, 0);
      } else {
        ctx.drawImage(row.ink, 0, 0);
      }
    }

    sample(event) {
      const box = event.currentTarget.getBoundingClientRect();
      const [x, y] = [(event.clientX - box.left) * this.width / box.width, (event.clientY - box.top) * this.height / box.height];
      return [toNumber(Math.min(this.width, Math.max(0, x))), toNumber(Math.min(this.height, Math.max(0, y))),
        toNumber(event.pressure || this.active?.stroke.points.at(-1)?.[2] || 0.5, 1000)];
    }

    touchDown(event) {
      if (event.pointerType !== 'touch') return false;
      this.touches.set(event.pointerId, [event.clientX, event.clientY]);
      event.currentTarget.setPointerCapture(event.pointerId);
      if (this.touches.size < 2) return false;
      if (this.active) this.finish(event, true, true);
      this.pan = null;
      const viewport = this.root.querySelector('.ExtCanvas-viewport');
      const [centerX, centerY, distance] = this.touchGeometry();
      const box = viewport.getBoundingClientRect();
      this.pinch = { distance: Math.max(1, distance), zoom: this.zoom, viewport,
        x: (viewport.scrollLeft + centerX - box.left) / this.zoom, y: (viewport.scrollTop + centerY - box.top) / this.zoom,
        left: box.left, top: box.top };
      return true;
    }

    touchGeometry() {
      const [[x1, y1], [x2, y2]] = [...this.touches.values()];
      return [(x1 + x2) / 2, (y1 + y2) / 2, Math.hypot(x2 - x1, y2 - y1)];
    }

    touchMove(event) {
      if (!this.touches.has(event.pointerId)) return false;
      this.touches.set(event.pointerId, [event.clientX, event.clientY]);
      if (!this.pinch) return false;
      if (this.touches.size >= 2) {
        const [x, y, distance] = this.touchGeometry();
        const { zoom, distance: initial, viewport, x: originX, y: originY, left, top } = this.pinch;
        this.zoom = Math.min(3, Math.max(1, zoom * distance / initial));
        const sheet = viewport.querySelector('.ExtCanvas-sheet');
        sheet.style.width = this.zoom * 100 + '%';
        viewport.scrollLeft = originX * this.zoom - x + left;
        viewport.scrollTop = originY * this.zoom - y + top;
      }
      return true;
    }

    touchEnd(event, cancelled = false) {
      if (this.pan?.pointerId === event.pointerId) this.pan = null;
      this.touches.delete(event.pointerId);
      if (this.pinch) {
        if (!this.touches.size) this.pinch = null;
        return;
      }
      this.finish(event, cancelled);
    }

    start(event) {
      if (this.touchDown(event)) return;
      if (this.tool === 'hand' && event.button === 0) {
        event.currentTarget.setPointerCapture(event.pointerId);
        const viewport = this.root.querySelector('.ExtCanvas-viewport');
        this.pan = { pointerId: event.pointerId, x: event.clientX, y: event.clientY,
          left: viewport.scrollLeft, top: viewport.scrollTop, viewport };
        return;
      }
      if (!this.canEdit || this.active || event.button !== 0 || this.tool === 'sticker') return;
      const savedPoints = this.content.strokes.reduce((sum, stroke) => sum + stroke.points.length, 0);
      if (this.content.strokes.length >= 1500 || savedPoints >= 29998) {
        this.fail(new Error('stroke_budget'));
        return;
      }
      event.currentTarget.setPointerCapture(event.pointerId);
      const stroke = { id: id(), tool: this.tool, color: this.color, size: this.size, pointerType: event.pointerType || 'mouse',
        points: [this.sample(event)] };
      this.active = { stroke, pointer: event.pointerId, samples: [], sent: 1, count: 1, savedPoints };
      this.op('stroke.begin', { strokeId: stroke.id, tool: stroke.tool, color: stroke.color, size: stroke.size,
        pointerType: stroke.pointerType, point: stroke.points[0] });
      this.paint();
    }

    move(event) {
      event.redraw = false;
      if (this.touchMove(event)) return;
      if (this.pan?.pointerId === event.pointerId) {
        const pan = this.pan;
        pan.viewport.scrollLeft = pan.left - event.clientX + pan.x;
        pan.viewport.scrollTop = pan.top - event.clientY + pan.y;
        return;
      }
      if (this.active?.pointer !== event.pointerId) return;
      const active = this.active;
      const coalesced = event.getCoalescedEvents?.() ?? [];
      for (const p of coalesced.length ? coalesced : [event]) {
        const point = this.sample({ clientX: p.clientX, clientY: p.clientY, pressure: p.pressure, currentTarget: event.currentTarget });
        const previous = active.stroke.points.at(-1);
        if (point.every((value, index) => value === previous[index])) continue;
        if (['pen', 'eraser'].includes(active.stroke.tool)) {
          if (active.stroke.points.length + active.savedPoints >= 30000) break;
          active.stroke.points.push(point);
        } else {
          active.stroke.points[1] = point;
        }
        active.samples.push(point);
        ++active.count;
      }
      if (!this.flushTimer) this.flushTimer = setTimeout(() => {
        this.flush();
        if (this.live?.full) this.finish(null, false, true);
      }, 50);
      this.paint();
    }

    flush() {
      clearTimeout(this.flushTimer);
      this.flushTimer = null;
      const active = this.active;
      if (!active) return;
      while (active.samples.length) {
        const points = active.samples.splice(0, 128);
        this.op('stroke.points', { strokeId: active.stroke.id, from: active.sent, points });
        active.sent += points.length;
      }
    }

    finish(event, cancelled = false, force = false) {
      if (!this.active || (!force && this.active.pointer !== event.pointerId)) return;
      if (!cancelled && event) this.move(event);
      this.flush();
      const { stroke, count } = this.active;
      this.active = null;
      this.op(cancelled ? 'stroke.cancel' : 'stroke.end', { strokeId: stroke.id, count });
      if (!cancelled) {
        if (!['pen', 'eraser'].includes(stroke.tool) && stroke.points.length === 1) stroke.points.push(stroke.points[0]);
        this.content.strokes.push(stroke);
        this.recordEdit({ type: 'stroke', stroke });
        this.saver.changed();
        if (this.ink) drawStroke(this.ink.getContext('2d'), stroke);
      } else if (this.live?.full) this.saver.request();
      else this.saver?.pump();
      this.paint();
      m.redraw();
    }

    op(operation, fields) {
      this.lastAction = Date.now();
      if (this.session?.shared && this.seat) return this.live?.op(operation, fields);
    }

    restoreStroke(edit) {
      const stroke = edit.stroke;
      if (!this.live || edit.removedAt > (this.live.checkpointSeq ?? 0)) {
        this.op('stroke.restore', { strokeId: stroke.id });
        return;
      }
      // A restart may discard the undo history before the last checkpoint.
      const { id: strokeId, points, ...fields } = stroke;
      this.op('stroke.begin', { strokeId, ...fields, point: points[0] });
      for (let from = 1; from < points.length; from += 128) {
        this.op('stroke.points', { strokeId, from, points: points.slice(from, from + 128) });
      }
      this.op('stroke.end', { strokeId, count: points.length });
    }

    recordEdit(edit) {
      this.edits.push(edit);
      if (this.edits.length > 64) this.edits.shift();
      this.redo = [];
    }

    undoEdit(restore = false) {
      if (!this.canEdit || this.editingGesture) return;
      const source = restore ? this.redo : this.edits;
      const edit = source.pop();
      if (!edit) return;
      (restore ? this.edits : this.redo).push(edit);
      if (edit.type === 'stroke') {
        if (restore) {
          this.content.strokes.push(edit.stroke);
          this.restoreStroke(edit);
        } else {
          this.content.strokes = this.content.strokes.filter(stroke => stroke.id !== edit.stroke.id);
          edit.removedAt = this.op('stroke.remove', { strokeId: edit.stroke.id });
        }
        this.invalidate(this);
      } else {
        const target = restore ? edit.after : edit.before;
        const old = restore ? edit.before : edit.after;
        const stickers = this.content.stickers;
        const index = old ? stickers.findIndex(sticker => sticker.id === old.id) : -1;
        if (index >= 0) stickers.splice(index, 1);
        if (target) {
          const sticker = { ...target };
          stickers.splice(edit.index, 0, sticker);
          this.stickerOp(sticker, edit.index);
          this.selected = sticker.id;
        } else {
          if (this.draft.sharedMedia?.[old.attachmentId]) this.op('sticker.remove', { stickerId: old.id });
          if (this.selected === old.id) this.selected = stickers[Math.min(edit.index, stickers.length - 1)]?.id ?? null;
        }
        this.transform?.destroy();
        this.transform = null;
      }
      this.saver.changed();
      this.paint();
    }

    exportLocal() {
      const canvas = this.surface();
      this.renderLayer(canvas.getContext('2d'), this);
      canvas.toBlob(blob => {
        if (!blob) return;
        const url = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = 'canvas.png';
        link.click();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
      });
    }

    openStickerPicker(event) {
      if (this.library || !this.seat || this.content.stickers.length >= stickerLimit) return;
      const picker = window.ExtAttachmentEditor.browser({
        limit: 20, current: () => !this.removed && this.library === picker,
      });
      picker.trigger = event.currentTarget;
      this.library = picker;
      picker.load();
    }

    async addSticker(picker, file) {
      if (this.library !== picker || picker.inserting || !this.seat) return;
      if (this.content.stickers.length >= stickerLimit) {
        picker.addError = '当前图层已达到 32 张贴纸的上限。';
        return;
      }
      const draft = this.draft;
      await this.saver.settle();
      const share = Boolean(draft.sharedMedia?.[file.id]);
      let image;
      picker.inserting = file.id;
      picker.addError = '';
      try {
        const { data: media } = await api(this.base + '/drafts/' + draft.draftId + '/media', 'POST', {
          attachmentId: file.id, shareWithSession: share, ...this.seatFields(),
        }, true);
        draft.media[file.id] = media.mediaId;
        draft.mediaRevision = media.mediaRevision;
        if (share) draft.sharedMedia[file.id] = media.mediaId;
        image = await this.image(media.previewUrl).loaded;
      } catch (error) {
        const code = error.response?.errors?.[0]?.code ?? error.message;
        picker.addError = ({
          media_unavailable: '这张图片已不可用，请另选一张。',
          invalid_canvas_image: '无法读取这张图片，请另选一张。',
          renderer_pending: '贴纸预览暂未就绪，请再试一次。',
        })[code] ?? '未能添加贴纸，请再试一次。';
        picker.inserting = null;
        return;
      }
      if (this.removed || this.draft !== draft) {
        picker.inserting = null;
        return;
      }
      const width = Math.min(240, this.width / 3, this.height / 2 * image.naturalWidth / image.naturalHeight);
      const sticker = { id: id(), attachmentId: file.id, x: toNumber(this.width / 2), y: toNumber(this.height / 2),
        width: Math.max(1, toNumber(width)), height: Math.max(1, toNumber(width * image.naturalHeight / image.naturalWidth)), rotation: 0 };
      this.content.stickers.push(sticker);
      this.stickerNames.set(file.id, file.name ?? file.filename ?? '贴纸');
      this.recordEdit({ type: 'sticker', before: null, after: { ...sticker }, index: this.content.stickers.length - 1 });
      this.tool = 'sticker';
      this.selected = sticker.id;
      this.saver.changed();
      this.paint();
      try {
        if (this.session.shared) {
          if (!this.live) throw new Error('realtime_not_ready');
          await this.live.refreshAccess();
          if (share) this.stickerOp(sticker);
        }
      } finally {
        picker.inserting = null;
        if (this.library === picker) this.library = null;
      }
    }

    stickerOp(sticker, index = this.content.stickers.indexOf(sticker)) {
      const media = this.draft.sharedMedia?.[sticker.attachmentId];
      if (!media) return;
      const order = this.content.stickers.slice(0, index).filter(item => this.draft.sharedMedia[item.attachmentId]).length;
      this.op('sticker.put', { index: order, sticker: { ...sticker, attachmentId: media } });
    }

    async changeShare() {
      const sticker = this.content.stickers.find(item => item.id === this.selected);
      if (!sticker || !this.session.shared) return;
      const shareWithSession = !this.draft.sharedMedia[sticker.attachmentId];
      // Persist old sticker operations before changing their shared projection.
      if (!this.live?.ready) throw new Error('realtime_not_ready');
      await this.saver.flush(true);
      const mediaId = this.draft.media[sticker.attachmentId];
      const result = await api(this.base + '/drafts/' + this.draft.draftId + '/media/' + mediaId, 'PATCH', {
        ...this.seatFields(), expectedMediaRevision: this.draft.mediaRevision, shareWithSession,
      });
      this.draft.mediaRevision = result.data.mediaRevision;
      if (shareWithSession) this.draft.sharedMedia[sticker.attachmentId] = mediaId;
      else delete this.draft.sharedMedia[sticker.attachmentId];
      await this.live.refreshAccess();
      if (shareWithSession) for (const item of this.content.stickers.filter(item => item.attachmentId === sticker.attachmentId)) this.stickerOp(item);
    }

    removeSticker() {
      if (!this.canEdit || this.editingGesture) return;
      const index = this.content.stickers.findIndex(s => s.id === this.selected);
      if (index < 0) return;
      const [sticker] = this.content.stickers.splice(index, 1);
      this.recordEdit({ type: 'sticker', before: { ...sticker }, after: null, index });
      if (this.draft.sharedMedia?.[sticker.attachmentId]) this.op('sticker.remove', { stickerId: sticker.id });
      this.selected = this.content.stickers[Math.min(index, this.content.stickers.length - 1)]?.id ?? null;
      this.saver.changed();
      this.paint();
    }

    setupSticker(vnode) {
      const holder = vnode.dom;
      const K = window.Konva;
      const sticker = this.content.stickers.find(s => s.id === this.selected);
      if (!K || !sticker || !this.seat || this.tool !== 'sticker') {
        this.transform?.destroy();
        this.transform = null;
        return;
      }
      if (this.transform?.id === sticker.id && this.transform.holder === holder) return;
      this.transform?.destroy();
      const frame = holder.parentElement;
      const sheet = frame.parentElement;
      const viewport = sheet.parentElement;
      const gutter = parseFloat(getComputedStyle(viewport).getPropertyValue('--canvas-sticker-gutter'));
      const stage = new K.Stage({ container: holder, width: 1, height: 1 });
      const layer = new K.Layer();
      stage.add(layer);
      const image = new K.Image({ image: this.image(this.base + '/media/' + this.draft.media[sticker.attachmentId]).img, x: sticker.x, y: sticker.y, width: sticker.width, height: sticker.height,
        offsetX: sticker.width / 2, offsetY: sticker.height / 2, rotation: sticker.rotation, opacity: 0.001, draggable: true });
      const transformer = new K.Transformer({ nodes: [image], keepRatio: true, flipEnabled: false,
        enabledAnchors: ['top-left', 'top-right', 'bottom-left', 'bottom-right'] });
      layer.add(image, transformer);
      let sheetPadding = '';
      const setPadding = padding => {
        if (sheetPadding === padding) return;
        const before = frame.getBoundingClientRect();
        sheet.style.padding = sheetPadding = padding;
        const after = frame.getBoundingClientRect();
        viewport.scrollLeft += after.left - before.left;
        viewport.scrollTop += after.top - before.top;
      };
      const resize = (reveal = false) => {
        const width = frame.getBoundingClientRect().width;
        const scale = width / this.width;
        if (!scale) return;
        const height = this.height * scale;
        const angle = sticker.rotation * Math.PI / 180;
        const cosine = Math.abs(Math.cos(angle));
        const sine = Math.abs(Math.sin(angle));
        const halfWidth = (cosine * sticker.width + sine * sticker.height) * scale / 2;
        const halfHeight = (sine * sticker.width + cosine * sticker.height) * scale / 2;
        const bounds = { left: sticker.x * scale - halfWidth - gutter, top: sticker.y * scale - halfHeight - gutter,
          right: sticker.x * scale + halfWidth + gutter, bottom: sticker.y * scale + halfHeight + gutter };
        const insets = [Math.max(gutter, -Math.floor(bounds.top)), Math.max(gutter, Math.ceil(bounds.right - width)),
          Math.max(gutter, Math.ceil(bounds.bottom - height)), Math.max(gutter, -Math.floor(bounds.left))];
        const [top, right, bottom, left] = insets;
        setPadding(insets.map(size => size - gutter + 'px').join(' '));
        holder.style.inset = insets.map(size => -size + 'px').join(' ');
        stage.size({ width: Math.ceil(width + left + right), height: Math.ceil(height + top + bottom) });
        stage.position({ x: left, y: top });
        stage.scale({ x: scale, y: scale });
        transformer.anchorSize(12 / scale);
        transformer.rotateAnchorOffset(18 / scale);
        transformer.padding(2 / scale);
        if (reveal) {
          const box = frame.getBoundingClientRect();
          const port = viewport.getBoundingClientRect();
          viewport.scrollLeft += revealOffset(box.left + bounds.left, box.left + bounds.right, port.left, viewport.clientWidth);
          viewport.scrollTop += revealOffset(box.top + bounds.top, box.top + bounds.bottom, port.top, viewport.clientHeight);
        }
      };
      const observer = new ResizeObserver(() => resize());
      observer.observe(frame);
      resize(true);
      const alignHandle = () => image.setAttrs({ x: sticker.x, y: sticker.y, width: sticker.width, height: sticker.height,
        offsetX: sticker.width / 2, offsetY: sticker.height / 2, rotation: sticker.rotation, scaleX: 1, scaleY: 1 });
      const update = event => {
        const ended = event.type === 'dragend' || event.type === 'transformend';
        const gesture = this.stickerGesture;
        if (gesture?.id !== sticker.id) {
          if (ended) alignHandle();
          return;
        }
        const width = Math.max(1, Math.min(this.width * 2, image.width() * image.scaleX()));
        const height = Math.max(1, Math.min(this.height * 2, image.height() * image.scaleY()));
        Object.assign(gesture, { x: toNumber(Math.min(this.width, Math.max(0, image.x()))),
          y: toNumber(Math.min(this.height, Math.max(0, image.y()))), width: toNumber(width), height: toNumber(height),
          rotation: toNumber(((image.rotation() + 180) % 360 + 360) % 360 - 180) });
        if (ended) {
          this.stickerGesture = null;
          const index = this.content.stickers.indexOf(sticker);
          const cancelled = event.evt?.type === 'touchcancel' || event.evt?.type === 'pointercancel';
          const changed = ['x', 'y', 'width', 'height'].some(key => gesture[key] !== sticker[key])
            || (gesture.rotation - sticker.rotation) % 360 !== 0;
          if (!cancelled && this.canEdit && index >= 0 && changed) {
            this.recordEdit({ type: 'sticker', before: { ...sticker }, after: gesture, index });
            Object.assign(sticker, gesture);
            this.stickerOp(sticker, index);
            this.saver.changed();
          } else this.saver?.pump();
          alignHandle();
          resize(true);
          m.redraw();
        }
        this.paint();
      };
      image.on('dragstart transformstart', () => {
        if (!this.canEdit || this.active || this.stickerGesture) return;
        this.stickerGesture = { ...sticker };
        m.redraw();
      });
      image.on('dragmove dragend transform transformend', update);
      this.transform = { id: sticker.id, holder, destroy: () => {
        if (this.stickerGesture?.id === sticker.id) {
          this.stickerGesture = null;
          this.paint();
        }
        observer.disconnect();
        stage.destroy();
        holder.style.inset = '';
        setPadding('');
      } };
    }

    selectTool(tool) {
      this.tool = tool;
      if (tool !== 'sticker') this.library = null;
      else if (!this.content.stickers.some(sticker => sticker.id === this.selected)) {
        this.selected = this.content.stickers.at(-1)?.id ?? null;
      }
    }

    async fullscreen() {
      if (document.fullscreenElement) await document.exitFullscreen();
      else await this.root.requestFullscreen();
    }

    reload() {
      if ((this.editingGesture || this.dirty) && !window.confirm('重新加载会丢失当前页面未保存的修改，继续吗？')) return;
      this.allowUnload = true;
      location.reload();
    }

    view() {
      if (!this.board) return m('section.ExtCanvasEditor', [
        m('h1', '画板'), m('p[role=status]', this.error || (this.unavailable ? '画板暂未开放' : '正在加载画板…')),
      ]);
      const b = this.board;
      const locked = this.editingGesture || this.busy;
      const requested = new URLSearchParams(location.search).get('layer');
      const targetLayer = b.myLayers.includes(requested) ? requested : undefined;
      const recentDraft = this.recentDraft();
      const otherSeat = b.session?.seat;
      const primaryControls = this.seat ? [
        this.saver.failed && button('重试保存', () => this.saver.request(true), locked || !!this.saver.inFlight),
        m('button.Button.Button--primary', { type: 'button', disabled: locked || (!this.dirty && !this.draft?.hasChanges),
          onclick: () => this.run(() => this.publish()) }, '发布图层'),
      ] : [
        b.canDraw && m('button.Button.Button--primary', {
          type: 'button', disabled: locked || (!otherSeat && !this.canOpenLayer()),
          onclick: () => this.run(() => this.enter(otherSeat ? { takeover: true }
            : targetLayer ? { layerId: targetLayer } : { draftId: recentDraft?.id })),
        }, otherSeat ? '在此窗口继续编辑' : targetLayer ? '编辑图层' : recentDraft ? '继续上次编辑' : '新建图层'),
      ];
      const saveStatus = this.live?.full ? '笔迹积压，暂停输入。请等待同步或下载画稿。'
        : this.saver?.saving ? '正在保存…' : this.saver?.failed ? '保存失败' : this.dirty ? '待保存' : '已保存';
      const restricted = !this.seat && b.session?.restrictedUntil;
      const status = restricted ? '本场暂时无法加入，' + draftTime.format(new Date(restricted)) + ' 解除。'
        + (this.dirty ? '可下载当前画稿。' : '') : this.error || (this.seat
        ? [this.session.open ? '一起画 ' + this.session.count + '/' + this.session.limit : null, this.session.shared ? this.syncStatus : null,
          saveStatus].filter(Boolean).join(' · ')
        : b.session?.open ? '一起画 ' + b.session.count + '/' + b.session.limit
          : b.canDraw && b.session && !otherSeat ? '有成员正在作画' : '');
      return m('section.ExtCanvasEditor', [
        m('.ExtCanvasEditor-header', [
          m('.ExtCanvasEditor-identity', [
            m(Link, { href: app.route('index'), className: 'ExtCanvasEditor-back', title: '返回论坛', 'aria-label': '返回论坛' }, icon('arrow-left')),
            m('h1', b.title),
            b.currentPeriodNumber && m('span.ExtCanvas-boardNumber', '第 ' + b.currentPeriodNumber + ' 版'),
          ]),
          m('.ExtCanvasEditor-commands', primaryControls),
          m('.ExtCanvasEditor-note[role=status]', { className: this.error ? 'ExtCanvasEditor-note--error' : '' }, status),
          this.refreshFailed && m('.ExtCanvasEditor-commands', [
            m('span[role=status]', '画板刷新失败'),
            button('重试', () => this.run(() => this.refreshAfterChange()), locked),
          ]),
        ]),
        m('.ExtCanvas-studio', [
          this.commandBar(b, locked),
          this.roster && this.rosterDialog(this.roster),
          this.seat && this.tool === 'sticker' && this.library && this.attachmentPicker(this.library, locked),
          m('.ExtCanvas-desk', { className: b.canDraw ? '' : 'ExtCanvas-desk--readonly' }, [
            this.toolRail(locked),
            m('.ExtCanvas-viewport', { 'data-tool': this.tool },
              m('.ExtCanvas-sheet', { style: { width: this.zoom * 100 + '%' } },
                m('.ExtCanvas-stage', { 'data-grid': String(Boolean(this.grid)) }, [
                  m('canvas.ExtCanvasEditor-surface', { width: this.width, height: this.height, 'aria-label': '绘画画布',
                    oncreate: () => this.paint(), onupdate: () => this.paint(), onpointerdown: e => this.start(e), onpointermove: e => this.move(e),
                    onpointerup: e => this.touchEnd(e), onpointercancel: e => this.touchEnd(e, true), onlostpointercapture: e => this.touchEnd(e, true),
                  }),
                  m('.ExtCanvas-stickers', { hidden: this.tool !== 'sticker', oncreate: v => this.setupSticker(v), onupdate: v => this.setupSticker(v) }),
                ]))),
            b.canDraw && this.layerPanel(locked, Boolean(this.seat || (!otherSeat && (recentDraft || targetLayer)))),
          ]),
        ]),
      ]);
    }

    commandBar(board, locked) {
      const fullscreen = document.fullscreenElement === this.root;
      const more = [
        this.seat && this.session.host && (board.maxEditors >= 2 || this.session.open)
          && menuAction(this.session.open ? '暂停加入' : '一起画', 'users', () => this.run(() => this.toggleRoom()), locked),
        this.seat && this.session.host && this.session.shared && menuAction('管理协作成员', 'users-cog', () => {
          this.roster = { id: this.session.id };
          this.loadRoster(this.roster);
        }, locked),
        this.seat && menuAction('退出编辑', 'door-open', () => this.run(async () => { await this.save(); await this.leave(); }), locked),
        menuAction(this.grid ? '隐藏网格' : '显示网格', 'th', () => { this.grid = !this.grid; }),
        document.fullscreenEnabled && menuAction(fullscreen ? '退出全屏' : '全屏', fullscreen ? 'compress' : 'expand',
          () => this.run(() => this.fullscreen())),
        this.showOwn() && menuAction('下载当前画稿图片', 'download', () => this.exportLocal(), this.editingGesture),
        board.visibleRevision !== null && m('a', { download: 'canvas.png', href: asset(this.base + '/export?version=' + board.visibleRevision) },
          [icon('image'), ' 下载已发布画板图片']),
        board.visibleRevision !== null && board.canDraw && m('a', { download: 'canvas.json', href: asset(this.base + '/export?format=json&version=' + board.visibleRevision) },
          [icon('file-code'), ' 下载已发布画板数据（JSON）']),
        menuAction('重新加载', 'sync-alt', () => this.reload(), locked),
      ];
      return m('.ExtCanvas-commandBar', [
        this.seat && m('.ExtCanvas-editControls', [
          m('.ExtCanvas-historyControls', { role: 'group', 'aria-label': '编辑历史' }, [
            iconButton('撤销', 'undo', () => this.undoEdit(), locked || !this.edits.length),
            iconButton('重做', 'redo', () => this.undoEdit(true), locked || !this.redo.length),
          ]),
          this.toolOptions(locked),
        ]),
        m('.ExtCanvas-viewControls', { role: 'group', 'aria-label': '画布视图' }, [
          m('.ExtCanvas-zoom', [
            iconButton('缩小', 'minus', () => { this.zoom = Math.max(1, this.zoom - 0.25); }, this.zoom <= 1),
            m('button.ExtCanvas-zoomValue', { type: 'button', title: '重置缩放', 'aria-label': '重置缩放', disabled: this.zoom === 1,
              onclick: () => { this.zoom = 1; } }, Math.round(this.zoom * 100) + '%'),
            iconButton('放大', 'plus', () => { this.zoom = Math.min(3, this.zoom + 0.25); }, this.zoom >= 3),
          ]),
          m(Dropdown, { className: 'ExtCanvas-canvasMenu', buttonClassName: 'Button Button--icon',
            menuClassName: 'Dropdown-menu--right', icon: 'fas fa-ellipsis-h', caretIcon: '', accessibleToggleLabel: '画板更多操作' }, more.filter(Boolean)),
        ]),
      ]);
    }

    toolRail(locked) {
      const choose = tool => iconButton(...tools[tool], () => this.selectTool(tool), locked, this.tool === tool);
      const shape = shapes.includes(this.tool) ? this.tool : null;
      return m('.ExtCanvas-toolRail', { role: 'group', 'aria-label': '绘画工具' }, [
        ...(this.seat ? [choose('pen'), choose('eraser'),
          m(Dropdown, { className: 'ExtCanvas-shapeTool' + (shape ? ' ExtCanvas-shapeTool--active' : ''),
            buttonClassName: 'ExtCanvas-tool', icon: 'fas fa-' + (shape ? tools[shape][1] : 'shapes'), caretIcon: '',
            accessibleToggleLabel: shape ? '形状 · ' + tools[shape][0] : '形状' },
          shapes.map(kind => menuAction(...tools[kind], () => this.selectTool(kind), locked))), choose('sticker')] : []),
        choose('hand'),
      ]);
    }

    toolOptions(locked) {
      if (this.tool === 'sticker') {
        const selected = this.content.stickers.find(item => item.id === this.selected);
        const mediaId = selected && this.draft.media[selected.attachmentId];
        const shared = selected && this.draft.sharedMedia?.[selected.attachmentId];
        const full = this.content.stickers.length >= stickerLimit;
        return m('.ExtCanvasEditor-tools.ExtCanvas-stickerOptions', { role: 'group', 'aria-label': '贴纸工具' }, [
          m('button.Button.ExtCanvas-addSticker', { type: 'button', onclick: event => this.openStickerPicker(event),
            disabled: locked || full || Boolean(this.library), 'aria-haspopup': 'dialog', 'aria-expanded': String(Boolean(this.library)),
            title: full ? '当前图层最多 32 张贴纸' : undefined }, [icon('plus'), ' 添加贴纸']),
          selected && m('.ExtCanvas-stickerChoice', [
            mediaId && m('img', { src: asset(this.base + '/media/' + mediaId), alt: '' }),
            m('select.FormControl', { value: selected.id, disabled: locked,
              'aria-label': '当前贴纸', onchange: e => { this.selected = e.target.value; } }, this.content.stickers.map((item, index) =>
              m('option', { value: item.id }, (index + 1) + '. ' + (this.stickerNames.get(item.attachmentId) ?? '贴纸')))),
          ]),
          selected && this.session.shared && button(shared ? '取消共享' : '同场共享',
            () => this.run(() => this.changeShare()), locked),
          selected && iconButton('移除贴纸', 'trash-alt', () => this.removeSticker(), locked),
        ]);
      }
      if (this.tool === 'hand') return null;
      return m('.ExtCanvasEditor-tools', [
        this.tool !== 'eraser' && m('label', ['颜色', m('input[type=color]', { value: this.color, disabled: locked,
          oninput: e => { this.color = e.target.value; } })]),
        m('label', ['笔宽', m('input[type=range]', { min: 1, max: 32, value: this.size, disabled: locked,
          oninput: e => { this.size = e.target.valueAsNumber; } }), m('span', this.size + ' px')]),
      ]);
    }

    rosterDialog(panel) {
      const { data, trail, pending, target } = panel;
      const close = () => { if (!pending || !target) this.roster = null; };
      const row = (member, restore) => {
        const selected = target === member;
        const title = restore ? '解除限制' : '移出';
        return m('li.ExtCanvas-member', { key: restore ? member.id : member.leaseId }, [
          m('.ExtCanvas-memberInfo', [
            m('strong', member.name || '协作者'),
            m('small', restore ? draftTime.format(new Date(member.expiresAt)) + ' 解除' : '图层 #' + member.layerId),
          ]),
          !selected && button(title, () => { panel.target = member; panel.minutes = 0; }, pending),
          selected && m('.ExtCanvas-memberActions', [
            !restore && m('select.FormControl', { 'aria-label': '限制重新加入本场的时长', value: panel.minutes, disabled: pending,
              onchange: event => { panel.minutes = Number(event.target.value); } }, [0, 5, 15, 60].map(minutes =>
              m('option', { value: minutes }, minutes ? '限制 ' + minutes + ' 分钟' : '可再次加入'))),
            m('button.Button.Button--primary', { type: 'button', disabled: pending,
              onclick: () => this.moderate(panel, restore) }, '确认' + title),
            button('取消', () => { panel.target = null; }, pending),
          ]),
        ]);
      };
      return m('dialog.ExtCanvas-library.ExtCanvas-roster', {
        'aria-labelledby': 'ext-canvas-roster-title',
        oncreate: ({ dom }) => dom.showModal(),
        oncancel: event => { event.preventDefault(); close(); },
        onremove: ({ dom }) => dom.close(),
      }, [
        m('header.ExtCanvas-libraryHeader', [
          m('h2#ext-canvas-roster-title', '协作成员'),
          iconButton('刷新成员', 'sync-alt', () => this.loadRoster(panel), pending),
          iconButton('关闭成员列表', 'times', close, Boolean(pending && target)),
        ]),
        m('.ExtCanvas-libraryBody', data ? [
          data.members.length ? m('ul', data.members.map(member => row(member, false))) : m('p', '暂时没有其他协作者。'),
          (data.restrictions.length > 0 || trail.length > 0) && [
            m('h3', '本场限制'),
            m('ul', data.restrictions.map(member => row(member, true))),
            m('.ExtCanvas-memberActions', [
              trail.length > 0 && button('上一页', () => this.loadRoster(panel, trail.slice(0, -1)), pending),
              data.nextCursor && button('下一页', () => this.loadRoster(panel, [...trail, data.nextCursor]), pending),
            ]),
          ],
        ] : m('p[role=status]', '正在读取成员…')),
      ]);
    }

    attachmentPicker(picker, locked) {
      const close = () => { if (!picker.inserting) this.library = null; };
      return m('dialog.ExtCanvas-library', {
        'aria-labelledby': 'ext-canvas-sticker-title',
        oncreate: ({ dom }) => dom.showModal(),
        oncancel: event => { event.preventDefault(); close(); },
        onremove: ({ dom }) => {
          dom.close();
          requestAnimationFrame(() => {
            if (this.removed || this.library) return;
            const target = picker.trigger.isConnected && !picker.trigger.disabled ? picker.trigger
              : this.root.querySelector('.ExtCanvas-stickerChoice select');
            target?.focus({ preventScroll: true });
          });
        },
      }, [
        m('header.ExtCanvas-libraryHeader', [
          m('h2#ext-canvas-sticker-title', '添加贴纸'),
          iconButton('关闭贴纸选择', 'times', close, Boolean(picker.inserting)),
        ]),
        m('form.ExtCanvas-librarySearch[role=search]', {
          onsubmit: event => { event.preventDefault(); if (!picker.inserting) { picker.addError = ''; picker.load(); } },
        }, [
          picker.folderControl(locked || Boolean(picker.inserting)),
          m('input.FormControl[type=search]', { 'aria-label': '搜索图片附件', placeholder: '搜索我的图片', maxlength: 255,
            value: picker.search, oninput: event => { picker.search = event.target.value; } }),
          m('button.Button[type=submit]', { disabled: picker.loading || Boolean(picker.inserting) }, '搜索'),
        ]),
        m('.ExtCanvas-libraryBody', [
          picker.files.length ? m('ul.ExtCanvas-libraryGrid', picker.files.map(file => {
            const name = file.name ?? file.filename ?? '图片';
            return m('li', { key: file.id }, m('button.ExtCanvas-libraryTile', {
              type: 'button', title: name, disabled: locked, onclick: () => this.run(() => this.addSticker(picker, file)),
            }, [
              m('.ExtCanvas-libraryPreview', file.thumbnailUrl ? m('img', { src: file.thumbnailUrl, alt: '', loading: 'lazy', decoding: 'async' }) : icon('image')),
              m('span', name),
            ]));
          })) : null,
          picker.loading && m('p[role=status]', '正在读取图片…'),
          picker.inserting && m('p[role=status]', '正在添加贴纸…'),
          picker.addError && m('p.ExtCanvas-libraryError[role=alert]', picker.addError),
          picker.failure && m('.ExtCanvas-libraryFeedback', [
            m('p.ExtCanvas-libraryError[role=alert]', '图片读取失败。'),
            button('重试', () => picker.load(picker.failure.cursor, true), Boolean(picker.inserting)),
          ]),
          !picker.files.length && !picker.loading && !picker.failure && m('p', picker.query ? '没有符合搜索的图片。' : '我的附件中还没有图片。'),
          picker.cursor && !picker.failure && button('加载更多', () => picker.load(picker.cursor), picker.loading || locked),
        ]),
      ]);
    }

    canOpenLayer() {
      const room = this.board.session;
      return Boolean(this.seat || !room || (room.open && !room.seat && !room.restrictedUntil));
    }

    recentDraft() { return this.board.drafts[0]; }

    currentLayers() {
      const rows = new Map();
      if (this.seat) rows.set(this.draft.layerId, { layerId: this.draft.layerId });
      for (const draft of this.board.drafts) {
        rows.set(draft.layerId, { layerId: draft.layerId, draft });
      }
      for (const layer of this.myLayers) {
        if (Object.hasOwn(this.board.myLayerRevisions, layer.layerId)) {
          rows.set(layer.layerId, { ...rows.get(layer.layerId), ...layer });
        }
      }
      return [...rows.values()];
    }

    async changeLayers(action, notice) {
      try { await action(); }
      catch (error) {
        await this.refresh().catch(() => {});
        throw error;
      }
      this.layerMenu = null;
      await this.refreshAfterChange(notice);
    }

    discardDraft(row, draft, active) {
      const published = Boolean(row.revision);
      const label = published ? '放弃未发布修改' : '删除草稿';
      if (this.editingGesture || !window.confirm(label + '？图层 ' + row.layerId + ' 的这份草稿将被丢弃。')) return;
      this.run(() => this.changeLayers(async () => {
        if (active) await this.saver.inFlight;
        await api(this.base + '/drafts/' + draft.id, 'DELETE', {
          expectedDraftRevision: active ? this.draft.draftRevision : draft.draftRevision,
          ...(active ? { ...this.seatFields(), clientId: this.clientId } : {}),
        }, true);
        if (active) {
          this.live?.send({ type: 'room.refresh' });
          this.clearEditor();
        }
      }, published ? '已放弃未发布修改' : '草稿已删除'));
    }

    removeLayer(row, active) {
      const period = this.board;
      if (this.editingGesture || !window.confirm('从第 ' + period.currentPeriodNumber + ' 版画板移除图层 ' + row.layerId
        + '？该图层的未发布草稿也会清理。')) return;
      const key = [period.currentPeriodId, row.layerId, row.revision].join(':');
      if (this.layerRemoval?.key !== key) this.layerRemoval = { key, requestId: crypto.randomUUID() };
      this.run(() => this.changeLayers(async () => {
        if (active) {
          await this.save();
          await this.leave(false);
        }
        await api(this.base + '/layers/' + row.layerId, 'DELETE', {
          expectedPeriodId: period.currentPeriodId, expectedLayerRevision: row.revision, requestId: this.layerRemoval.requestId,
        }, true);
        this.layerRemoval = null;
      }, '已从本期画板移除图层'));
    }

    layerRow(row, locked) {
      const active = this.seat?.layerId === row.layerId;
      const occupied = !active && this.board.session?.seat?.layerId === row.layerId;
      const revision = this.board.myLayerRevisions[row.layerId];
      const draft = active ? { id: this.draft.draftId, updatedAt: this.draft.savedAt } : row.draft;
      const changed = active ? this.dirty || this.draft.hasChanges : Boolean(draft);
      const name = '图层 ' + row.layerId;
      const status = revision ? (changed ? '有修改待发布' : '已发布') : '未发布';
      const updated = draft?.updatedAt && Date.parse(draft.updatedAt);
      const thumbnail = active ? (this.draft.hasChanges
        ? this.base + '/drafts/' + this.draft.draftId + '/thumb?revision=' + this.draft.draftRevision : row.thumbnail)
        : draft?.thumbnail ?? row.thumbnail;
      const key = row.layerId;
      const expanded = this.layerMenu === key;
      const label = revision ? '放弃未发布修改' : '删除草稿';
      const shown = Boolean(draft || revision);
      return m('.ExtCanvas-layerEntry', { key, 'data-layer-id': row.layerId }, [
        m('.ExtCanvas-layerLine', [
          m('button.ExtCanvas-ownLayer', { type: 'button', 'aria-pressed': String(active), title: name,
            disabled: locked || active || !this.canOpenLayer(),
            onclick: () => this.run(() => this.enter(draft ? { draftId: draft.id } : { layerId: row.layerId })),
          }, [thumbnail ? m('img', { src: asset(thumbnail), alt: '', loading: 'lazy' })
            : m('.ExtCanvas-layerPlaceholder[aria-hidden=true]', icon('layer-group')),
          m('span', [name, m('small', { className: active ? 'ExtCanvas-currentLayer' : '' }, occupied ? '在另一窗口编辑' : status),
            updated && changed ? m('small', draftTime.format(updated)) : null])]),
          shown && m('.ExtCanvas-layerActions', m('button.ExtCanvas-tool', { type: 'button', disabled: locked,
            'aria-label': '管理' + name, title: '管理' + name, 'aria-expanded': String(expanded),
            onclick: () => { this.layerMenu = expanded ? null : key; },
          }, icon('ellipsis-h'))),
        ]),
        expanded && m('.ExtCanvas-layerActionList', { role: 'group', 'aria-label': name + '操作' }, [
          draft && button(label, () => this.discardDraft({ ...row, revision }, draft, active), locked || occupied),
          revision && button('从本期画板移除', () => this.removeLayer({ ...row, revision }, active), locked || occupied),
        ]),
      ]);
    }

    layerPanel(locked, showNew) {
      const layers = this.currentLayers();
      return m('aside.ExtCanvas-inspector', { 'aria-label': '我的图层', 'data-open': String(Boolean(this.layersOpen)) }, [
        m('.ExtCanvas-layerPanel', [
          m('.ExtCanvas-layerHeader', [
            m('h2', '我的图层'),
            m('button.ExtCanvas-layerHandle.Button', { type: 'button', 'aria-expanded': String(Boolean(this.layersOpen)),
              'aria-controls': 'ExtCanvas-layerRows', onclick: () => { this.layersOpen = !this.layersOpen; } },
              [icon('layer-group'), ' 我的图层', icon(this.layersOpen ? 'chevron-up' : 'chevron-down')]),
            showNew && iconButton('新建图层', 'plus', () => this.run(() => this.enter()), locked || !this.canOpenLayer()),
          ]),
          m('#ExtCanvas-layerRows.ExtCanvas-layerRows', [
            layers.length ? layers.map(layer => this.layerRow(layer, locked)) : m('p', '还没有图层'),
            this.layerCursor && button('更多图层', () => this.run(() => this.refreshLayers(true)), locked),
          ]),
        ]),
      ]);
    }
  };
}
