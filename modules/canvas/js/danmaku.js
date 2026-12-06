(() => {
  'use strict';

  const PAGE_SIZE = 30;
  const SPEED = 100;
  const TRACK_HEIGHT = 24;
  const GAP = 24;
  const density = { low: 1, medium: 2, high: 3 };
  const moreThan = (left, right) => BigInt(left ?? 0) > BigInt(right ?? 0);
  const codeOf = error => error.response?.errors?.[0]?.code ?? error.message;
  const url = path => app.forum.attribute('apiUrl') + '/ext/canvas/boards/' + path;
  const button = (label, onclick, attrs = {}) => m('button.Button', { type: 'button', onclick, ...attrs }, label);
  const sentTime = value => new Date(value).toLocaleString();

  class CanvasDanmaku {
    constructor({ interactive = false, home = false, onToggle, onRefresh, onPanel, historyUrl, viewportMargin } = {}) {
      const preference = localStorage.getItem('ext.canvas.danmaku');
      this.reducedMotion = preference === null && matchMedia('(prefers-reduced-motion: reduce)').matches;
      this.enabled = preference === 'on' || (preference === null && !this.reducedMotion);
      this.interactive = interactive;
      this.home = home;
      this.homeViewport = home ? matchMedia('(max-width: 767px)') : null;
      this.onToggle = onToggle;
      this.onRefresh = onRefresh;
      this.onPanel = onPanel;
      this.historyUrl = historyUrl;
      this.viewportMargin = viewportMargin;
      this.text = '';
      this.nodes = new Set();
      this.pendingLikes = new Set();
      this.withdrawing = new Set();
      this.pendingLikeReads = new Set();
      this.tracks = [];
      this.reset();
    }

    update(board) {
      const periodId = board?.periodId ?? board?.currentPeriodId;
      const key = board?.danmakuEnabled && periodId
        ? [board.id, periodId, board.danmakuOrder, board.danmakuDensity, board.settingsRevision].join(':') : '';
      const changed = this.key !== key;
      const versionChanged = this.periodId && this.periodId !== periodId;
      this.board = board;
      this.periodId = periodId;
      if (changed) {
        this.key = key;
        this.highest = board?.danmakuSeq ?? '0';
        this.visibilityRevision = board?.danmakuVisibilityRevision ?? '0';
        this.reset();
        this.closePanel(false);
        if (versionChanged) {
          this.retry = null;
          if (this.text.trim()) this.notice = '画板已换版，请确认后重新发送';
        }
      } else {
        this.hint(periodId, board?.danmakuSeq, board?.danmakuVisibilityRevision);
      }
      this.schedule();
    }

    hint(periodId, seq, revision, change) {
      if (this.periodId !== periodId) return;
      if (moreThan(seq, this.highest)) this.highest = seq;
      this.applyVisibility(revision, change);
      this.schedule();
    }

    applyVisibility(revision, change, freshList) {
      if (!moreThan(revision, this.visibilityRevision)) return;
      const consecutive = change && BigInt(revision) === BigInt(this.visibilityRevision ?? 0) + 1n;
      this.visibilityRevision = revision;
      if (!consecutive) {
        this.reset();
        this.selection = null;
        this.revealSelection = false;
        if (freshList !== 'public') this.reloadVisibleList();
      } else {
        this.scope.abort();
        this.scope = new AbortController();
        this.loadingHistory = this.loadingLive = false;
        if (change.visible) {
          if (!this.hadHistory) this.round = null;
          this.reloadVisibleList();
        } else {
          this.removeMessage(change.seq);
        }
      }
      if (freshList !== 'own') this.refreshOwnList(change);
      this.schedule();
      m.redraw();
    }

    removeMessage(seq) {
      this.historical = this.historical.filter(row => row.seq !== seq);
      this.live = this.live.filter(row => row.seq !== seq);
      for (const running of this.nodes) {
        if (running.seq !== seq) continue;
        running.animation.cancel();
        running.node.remove();
        this.nodes.delete(running);
      }
      this.list = this.list?.filter(row => row.seq !== seq);
      if (this.selection?.seq === seq) {
        this.selection = null;
        this.revealSelection = false;
      }
      if (!this.panel || this.ownList || !this.listLoading) return;
      this.listScope.abort();
      this.listScope = new AbortController();
      this.listLoading = false;
      this.loadList(this.listRequestCursor);
    }

    reloadVisibleList() {
      if (!this.panel || this.ownList) return;
      const cursor = this.listLoading || this.listError ? this.listRequestCursor : this.listPageCursor;
      this.listScrollTop ??= this.listViewport?.scrollTop ?? 0;
      this.listScope.abort();
      this.listScope = new AbortController();
      this.selection = null;
      this.revealSelection = false;
      this.list = [];
      this.listCursor = null;
      this.listLoading = false;
      this.loadList(cursor);
    }

    stage() {
      return m('.ExtCanvas-danmaku', {
        'aria-hidden': this.interactive ? undefined : 'true',
        oncreate: ({ dom }) => {
          this.target = dom;
          this.stageNearViewport = this.viewportMargin === undefined;
          if (this.viewportMargin !== undefined) {
            this.viewportObserver = new IntersectionObserver(entries => {
              if (this.target !== dom || document.hidden) return;
              this.stageNearViewport = entries.at(-1)?.isIntersecting === true;
              if (this.stageNearViewport) this.schedule();
              else this.suspendStage();
            }, { rootMargin: `${this.viewportMargin}px` });
          }
          this.resize = new ResizeObserver(() => {
            this.clearNodes();
            this.schedule();
          });
          this.resize.observe(dom);
          this.visibility = () => {
            if (document.hidden) {
              if (this.viewportObserver) {
                // Recheck the scroll position before resuming playback.
                this.stageNearViewport = false;
                this.viewportObserver.disconnect();
                this.viewportObserver.takeRecords();
              }
              this.suspendStage();
            } else if (this.viewportObserver) {
              this.viewportObserver.observe(dom);
            } else {
              this.schedule();
            }
          };
          document.addEventListener('visibilitychange', this.visibility);
          this.visibility();
        },
        onremove: () => {
          this.target = null;
          this.suspendStage();
          this.viewportObserver?.disconnect();
          this.viewportObserver = null;
          this.resize?.disconnect();
          document.removeEventListener('visibilitychange', this.visibility);
        },
      });
    }

    controls(board, canSend = true) {
      if (!board.danmakuEnabled || !this.periodId) return null;
      const composing = canSend && board.canDanmaku && (!this.home || this.enabled);
      const showPublic = this.canBrowsePublicList();
      const length = [...this.text.trim()].length;
      return m('form.ExtCanvas-danmakuForm', {
        'aria-label': '画板弹幕', onsubmit: event => composing ? this.send(event) : event.preventDefault(),
      }, [
        button(this.home && !this.enabled ? '开启弹幕' : '弹幕', () => this.toggle(), {
          className: 'ExtCanvas-danmakuToggle', title: this.enabled ? '隐藏弹幕' : '显示弹幕',
          'aria-label': '显示弹幕', 'aria-pressed': String(this.enabled),
        }),
        composing && m('input.FormControl.ExtCanvas-danmakuInput', {
          'aria-label': '弹幕内容', placeholder: '发一条弹幕', maxlength: 160,
          value: this.text, oninput: event => { this.text = event.target.value; this.notice = ''; },
        }),
        composing && m('button.Button.Button--primary.ExtCanvas-danmakuSend', {
          type: 'submit', disabled: !length || length > 80 || Boolean(this.pending),
        }, '发送'),
        (showPublic || app.session.user) && button(showPublic ? '弹幕列表' : '我的弹幕',
          event => this.openList(event.currentTarget, null, !showPublic), {
            className: 'ExtCanvas-danmakuListButton', 'aria-expanded': String(this.panel === 'list'),
            oncreate: ({ dom }) => { this.listButton = dom; },
          }),
        composing && m('span.ExtCanvas-danmakuStatus', { role: 'status' }, length > 80 ? '最多 80 个字' : this.notice),
      ]);
    }

    canBrowsePublicList() {
      return this.enabled || (!this.home && this.reducedMotion);
    }

    toggle() {
      this.enabled = !this.enabled;
      this.reducedMotion = false;
      localStorage.setItem('ext.canvas.danmaku', this.enabled ? 'on' : 'off');
      this.reset();
      this.closePanel(false);
      this.onToggle?.();
      this.schedule();
    }

    async send(event) {
      event.preventDefault();
      const text = this.text.trim();
      if (!this.periodId || this.pending || !text || [...text].length > 80 || !this.board.canDanmaku) return;
      const attempt = this.retry?.text === text && this.retry.periodId === this.periodId
        ? this.retry : { periodId: this.periodId, requestId: crypto.randomUUID(), text };
      this.pending = attempt;
      this.retry = attempt;
      this.notice = '';
      try {
        const { data } = await app.request({ url: url(this.board.id + '/danmaku'), method: 'POST', body: attempt, background: true });
        if (this.stopped || this.pending !== attempt) return;
        this.retry = null;
        if (this.text.trim() === text) this.text = '';
        if (!this.enabled) this.notice = '已发送';
        this.hint(data.periodId, data.seq);
        const ownList = this.ownList;
        if (this.periodId === data.periodId && ownList && (ownList.request ? ownList.retry : ownList.cursor) === null) {
          this.loadOwnList(null, false);
        }
      } catch (error) {
        if (this.stopped || this.pending !== attempt) return;
        const code = codeOf(error);
        if (code === 'period_changed') {
          this.retry = null;
          this.onRefresh?.();
        }
        this.notice = ({
          period_changed: '画板已换版，请确认后重新发送',
          period_rollover_due: '画板正在换版，请稍后再发',
          rate_limited: '发送太快，请稍候',
          permission_denied: '当前账号不能发送弹幕',
          invalid_danmaku: '请输入不超过 80 个字的弹幕',
        })[code] ?? '弹幕发送失败，可重试';
      } finally {
        if (this.pending === attempt) this.pending = null;
        if (!this.stopped) m.redraw();
      }
    }

    path() {
      return this.historyUrl ?? url(this.board.id + '/periods/' + this.periodId + '/danmaku');
    }

    async read(query, signal, freshList) {
      const period = this.periodId;
      const response = await fetch(this.path() + '?' + new URLSearchParams({ limit: PAGE_SIZE, ...query }), {
        headers: { Accept: 'application/json' }, signal,
      });
      const body = await response.json();
      if (!response.ok) throw new Error(body.errors?.[0]?.code ?? 'danmaku_unavailable');
      if (!signal.aborted && this.periodId === period) this.applyVisibility(body.meta.visibilityRevision, undefined, freshList);
      if (signal.aborted || this.periodId !== period || moreThan(this.visibilityRevision, body.meta.visibilityRevision)) {
        throw new DOMException('Obsolete danmaku page', 'AbortError');
      }
      return body;
    }

    async history() {
      const scope = this.scope;
      this.loadingHistory = true;
      const cursor = this.cursor;
      try {
        const { data, meta } = await this.read(cursor ? { cursor } : {}, scope.signal);
        if (scope !== this.scope) return;
        if (!cursor) {
          this.round = meta.roundThroughSeq;
          this.after = this.round;
          this.live = [];
        }
        this.historical.push(...data);
        this.cursor = meta.nextCursor ?? null;
        this.hadHistory ||= data.length > 0;
        this.notBefore = 0;
      } catch (error) {
        if (scope !== this.scope) return;
        if (error.message === 'danmaku_cursor_changed') {
          this.reset();
          this.onRefresh?.();
          this.schedule(150);
          return;
        }
        this.notBefore = performance.now() + 5000;
      } finally {
        if (scope === this.scope) {
          this.loadingHistory = false;
          this.schedule();
        }
      }
    }

    async updates() {
      const scope = this.scope;
      const from = this.after;
      this.loadingLive = true;
      try {
        const { data, meta } = await this.read({ afterSeq: from }, scope.signal);
        if (scope !== this.scope || this.after !== from) return;
        this.live.push(...data.slice(0, PAGE_SIZE - this.live.length));
        this.after = meta.throughSeq;
        if (!data.length) this.highest = this.after;
      } catch (_) {
        if (scope === this.scope) this.notBefore = performance.now() + 5000;
      } finally {
        if (scope === this.scope) {
          this.loadingLive = false;
          this.schedule();
        }
      }
    }

    canPlay() {
      return this.enabled && this.key && this.target && this.stageNearViewport && !this.panel && !this.stopped && !document.hidden;
    }

    schedule(delay = 0) {
      if (!this.canPlay()) return;
      clearTimeout(this.timer);
      this.timer = setTimeout(() => this.tick(), delay);
    }

    tick() {
      if (!this.canPlay()) return;
      const now = performance.now();
      if (now < this.notBefore) { this.schedule(this.notBefore - now); return; }
      if (this.round === null || (!this.hadHistory && moreThan(this.highest, this.round))) {
        if (!this.loadingHistory) this.history();
        return;
      }
      if (!this.hadHistory) return;
      if (!this.historical.length && !this.cursor) {
        if (!this.nodes.size) {
          this.round = null;
          this.hadHistory = false;
          this.schedule();
        }
        return;
      }
      if (this.cursor && this.historical.length <= PAGE_SIZE && !this.loadingHistory) this.history();
      if (!this.board.closedAt && moreThan(this.highest, this.after) && !this.loadingLive && !this.live.length) this.updates();
      if (!(this.historical.length || this.live.length)) return;
      const maxTracks = this.homeViewport?.matches ? 1 : density[this.board.danmakuDensity] ?? density.medium;
      const tracks = Math.min(maxTracks, Math.floor(this.target.clientHeight / TRACK_HEIGHT));
      const width = this.target.clientWidth;
      if (!tracks || !width || this.nodes.size >= 24) return;
      const allowedAt = this.lastStart + 1000 / tracks;
      if (now < allowedAt) { this.schedule(allowedAt - now); return; }
      let index = 0;
      for (; index < tracks; ++index) if ((this.tracks[index] ?? 0) <= now) break;
      if (index === tracks) { this.schedule(Math.min(...this.tracks.slice(0, tracks)) - now); return; }
      const useLive = this.live.length && (!this.historical.length || this.turns >= 3);
      const item = (useLive ? this.live : this.historical).shift();
      this.turns = useLive ? 0 : Math.min(3, this.turns + 1);
      this.emit(item, index, width, now);
      this.lastStart = now;
      this.schedule(1000 / tracks);
    }

    emit(item, track, width, now) {
      const node = document.createElement(this.interactive ? 'button' : 'span');
      node.className = 'ExtCanvas-danmakuItem';
      if (this.interactive) {
        node.type = 'button';
        node.tabIndex = -1;
        node.onclick = () => { this.openList(node, item); m.redraw(); };
      }
      node.textContent = item.text;
      node.style.top = track * TRACK_HEIGHT + 'px';
      this.target.appendChild(node);
      const visibleWidth = node.offsetWidth;
      this.tracks[track] = now + (visibleWidth + GAP) * 1000 / SPEED;
      const animation = node.animate([
        { transform: 'translateX(' + width + 'px)' },
        { transform: 'translateX(-' + visibleWidth + 'px)' },
      ], { duration: (width + visibleWidth) * 1000 / SPEED, easing: 'linear' });
      const running = { node, animation, seq: item.seq };
      this.nodes.add(running);
      animation.onfinish = () => {
        this.nodes.delete(running);
        node.remove();
        this.schedule();
      };
    }

    reset() {
      this.scope?.abort();
      this.scope = new AbortController();
      this.clearNodes();
      this.loadingHistory = this.loadingLive = false;
      this.historical = [];
      this.live = [];
      this.round = null;
      this.cursor = null;
      this.after = '0';
      this.hadHistory = false;
      this.turns = 3;
      this.notBefore = 0;
    }

    clearNodes() {
      clearTimeout(this.timer);
      for (const { node, animation } of this.nodes) {
        animation.cancel();
        node.remove();
      }
      this.nodes.clear();
      this.tracks.length = 0;
      this.lastStart = -Infinity;
    }

    suspendStage() {
      this.clearNodes();
      if (this.viewportMargin === undefined || (!this.loadingHistory && !this.loadingLive)) return;
      this.scope.abort();
      this.scope = new AbortController();
      this.loadingHistory = this.loadingLive = false;
    }

    pause() {
      if (this.panel) return;
      this.pausedAt = performance.now();
      clearTimeout(this.timer);
      for (const { animation } of this.nodes) animation.pause();
      this.onPanel?.();
    }

    closePanel(focus = true) {
      if (!this.panel) return;
      this.panel = null;
      this.closeOwnList();
      this.listScope?.abort();
      this.listLoading = false;
      this.selection = null;
      this.revealSelection = false;
      this.list = [];
      this.listCursor = null;
      this.listPageCursor = this.listRequestCursor = null;
      this.listScrollTop = undefined;
      this.listViewport = null;
      this.listFocus = null;
      this.copyNotice = '';
      const pauseTime = performance.now() - this.pausedAt;
      this.lastStart += pauseTime;
      this.tracks = this.tracks.map(time => time + pauseTime);
      for (const { animation } of this.nodes) animation.play();
      const focusTarget = this.trigger?.isConnected ? this.trigger : this.listButton;
      if (focus && focusTarget?.isConnected) focusTarget.focus({ preventScroll: true });
      this.schedule();
    }

    openList(trigger, selection = null, own = false) {
      this.pause();
      this.closeOwnList();
      this.trigger = trigger;
      this.panel = 'list';
      this.selection = selection;
      this.revealSelection = Boolean(selection);
      this.copyNotice = '';
      this.list = [];
      this.listCursor = null;
      this.listPageCursor = this.listRequestCursor = null;
      this.listScrollTop = undefined;
      this.listError = '';
      this.listScope?.abort();
      this.listScope = new AbortController();
      this.listLoading = false;
      if (own) this.showOwnList();
      else this.loadList();
    }

    async loadList(cursor = this.listError ? this.listRequestCursor : this.listCursor) {
      if (!this.panel || this.ownList || this.listLoading) return;
      const scope = this.listScope;
      this.listRequestCursor = cursor;
      this.listError = '';
      this.listLoading = true;
      try {
        await this.readListPage(cursor ? { cursor } : {}, scope, (data, meta) => {
          this.list = data;
          const selection = this.selection;
          if (selection) {
            const row = data.find(item => item.id === selection.id);
            if (row) this.selection = row;
            else if (!cursor && selection.likeCount === undefined) this.loadSelectedLikes(selection, scope);
          }
          if (!cursor) this.revealSelection = Boolean(selection);
          this.listPageCursor = cursor;
          this.listCursor = meta.nextCursor;
        });
      } catch (error) {
        if (!scope.signal.aborted) {
          if (error.message === 'danmaku_cursor_changed') this.listRequestCursor = null;
          this.listError = '无法读取弹幕，请重试';
        }
      } finally {
        if (!scope.signal.aborted) {
          this.listLoading = false;
          m.redraw();
        }
      }
    }

    async readListPage(query, scope, apply) {
      const receipts = new Map();
      this.pendingLikeReads.add(receipts);
      try {
        const { data, meta } = await this.read({ ...query, includeLikes: 1 }, scope.signal, query.seq === undefined ? 'public' : undefined);
        if (scope.signal.aborted) return;
        for (const row of data) {
          const receipt = receipts.get(row.id);
          if (receipt) Object.assign(row, receipt);
        }
        apply(data, meta);
      } finally {
        this.pendingLikeReads.delete(receipts);
      }
    }

    async loadSelectedLikes(selection, scope) {
      try {
        await this.readListPage({ seq: selection.seq }, scope, ([row]) => {
          if (this.selection !== selection) return;
          this.selection = row ?? null;
          m.redraw();
        });
      } catch (_) {
        // Keep the selected text available even when its likes could not be loaded.
      }
    }

    showOwnList() {
      if (this.ownList || !app.session.user) return;
      this.listScope?.abort();
      this.listLoading = false;
      this.selection = null;
      this.revealSelection = false;
      this.copyNotice = '';
      this.ownList = { rows: [], cursor: null, next: null, publicScrollTop: this.listViewport?.scrollTop ?? 0 };
      this.loadOwnList();
    }

    showPublicList() {
      if (!this.ownList) return;
      this.listScrollTop = this.ownList.publicScrollTop;
      this.closeOwnList();
      this.listScope = new AbortController();
      this.list = [];
      this.listCursor = null;
      this.loadList(this.listPageCursor ?? null);
    }

    closeOwnList() {
      this.ownList?.request?.abort();
      this.ownList = null;
    }

    async loadOwnList(cursor = null, scroll = true) {
      const list = this.ownList;
      if (!list) return;
      const request = new AbortController();
      list.request?.abort();
      list.request = request;
      list.retry = cursor;
      list.error = false;
      try {
        const params = new URLSearchParams({ mine: '1', limit: PAGE_SIZE, ...(cursor ? { cursor } : {}) });
        const path = this.path() + '?' + params;
        for (let read = 0; read < 2; read += 1) {
          const response = await fetch(path, { headers: { Accept: 'application/json' }, signal: request.signal });
          if (!response.ok) throw new Error('danmaku_unavailable');
          const { data, meta } = await response.json();
          if (request.signal.aborted) return;
          if (moreThan(this.visibilityRevision, meta.visibilityRevision)) continue;
          list.rows = data;
          list.cursor = cursor;
          list.next = meta.nextCursor;
          if (scroll && this.listViewport) this.listViewport.scrollTop = 0;
          this.applyVisibility(meta.visibilityRevision, undefined, 'own');
          return;
        }
        list.error = true;
      } catch (_) {
        if (!request.signal.aborted) list.error = true;
      } finally {
        if (!request.signal.aborted) {
          list.request = null;
          m.redraw();
        }
      }
    }

    refreshOwnList(change) {
      const list = this.ownList;
      if (!list) return;
      const row = change && list.rows.find(item => item.seq === change.seq);
      if (change && (!row || row.visibility === 'withdrawn')) return;
      if (!change) list.rows = [];
      if (row && !change.visible && row.visibility !== 'withdrawn') {
        row.visibility = 'hidden';
        delete row.text;
      }
      if (!list.request) this.loadOwnList(list.cursor, false);
    }

    async withdraw(item, trigger) {
      if (this.withdrawing.has(item.id) || !window.confirm('撤回这条弹幕？撤回后无法恢复。')) return;
      this.withdrawing.add(item.id);
      const period = this.periodId;
      const ownerDocument = trigger?.ownerDocument;
      const hadFocus = trigger && ownerDocument.activeElement === trigger;
      try {
        const { data } = await app.request({ url: this.path() + '/' + item.seq + '/withdraw', method: 'PUT', body: {},
          background: true, errorHandler: () => {} });
        if (this.stopped || this.periodId !== period) return;
        if (hadFocus && this.listViewport?.contains(trigger)
          && [trigger, ownerDocument.body].includes(ownerDocument.activeElement)) {
          const row = trigger.closest('.ExtCanvas-danmakuListItem');
          this.listFocus = { row, index: [...this.listViewport.children].indexOf(row) };
        }
        const ownList = this.ownList;
        const ownRequest = ownList?.request;
        const ownRow = ownList?.rows.find(row => row.id === item.id);
        if (ownRow) {
          ownRow.visibility = 'withdrawn';
          delete ownRow.text;
        }
        this.applyVisibility(data.visibilityRevision, data.change);
        if (!data.change) {
          this.removeMessage(item.seq);
          if (ownRequest && ownList.request === ownRequest) this.loadOwnList(ownList.retry, ownList.retry !== ownList.cursor);
        }
        app.alerts.show({ type: 'success' }, '弹幕已撤回。');
      } catch (error) {
        if (this.stopped || this.periodId !== period) return;
        if (codeOf(error) === 'period_unavailable') this.onRefresh?.();
        app.alerts.show({ type: 'error' }, '无法撤回弹幕，请刷新后重试。');
      } finally {
        this.withdrawing.delete(item.id);
        if (!this.stopped) m.redraw();
      }
    }

    async toggleLike(item) {
      if (!item.canLike || this.historyUrl || this.pendingLikes.has(item.id)) return;
      const period = this.periodId;
      this.pendingLikes.add(item.id);
      try {
        const { data } = await app.request({ url: this.path() + '/' + item.seq + '/like', method: 'PUT',
          body: { liked: !item.likedByMe }, background: true, errorHandler: () => {} });
        if (this.stopped || this.periodId !== period || data.id !== item.id) return;
        for (const receipts of this.pendingLikeReads) receipts.set(item.id, data);
        if (!this.panel) return;
        for (const row of [this.selection, ...this.list]) {
          if (row?.id === item.id) Object.assign(row, data);
        }
      } catch (error) {
        if (this.stopped || !this.panel || this.periodId !== period) return;
        const code = codeOf(error);
        if (['period_changed', 'period_rollover_due', 'stream_unavailable'].includes(code)) this.onRefresh?.();
        const message = ({
          period_changed: '画板已换版，请打开本版的弹幕列表。',
          period_rollover_due: '画板正在换版，请稍候。',
          stream_unavailable: '画板弹幕已关闭。',
          permission_denied: '当前账号没有弹幕点赞权限。',
          danmaku_unavailable: '这条弹幕已不可用。',
          rate_limited: '点赞操作太频繁，请稍候。',
        })[code] ?? '更新弹幕点赞失败，请重试。';
        app.alerts.show({ type: 'error' }, message);
      } finally {
        this.pendingLikes.delete(item.id);
        if (!this.stopped && this.panel) m.redraw();
      }
    }

    likeControl(row) {
      if (row.likeCount === undefined) return null;
      const count = row.likeCount;
      const canLike = row.canLike && !this.historyUrl;
      const liked = canLike && row.likedByMe;
      const label = `${count} 个赞`;
      const content = [m('i', { className: (liked ? 'fas' : 'far') + ' fa-heart', 'aria-hidden': 'true' }), canLike && count === 0 ? null : count];
      return canLike ? m('button.ExtCanvas-danmakuLike[type=button]', {
        'aria-label': '点赞弹幕，' + label, 'aria-pressed': String(Boolean(liked)),
        'aria-disabled': this.pendingLikes.has(row.id) ? 'true' : undefined,
        title: liked ? '取消点赞' : '点赞', onclick: event => { event.stopPropagation(); this.toggleLike(row); },
      }, content) : m('span.ExtCanvas-danmakuLike', { role: 'img', 'aria-label': label }, content);
    }

    withdrawControl(row) {
      return m('button.ExtCanvas-danmakuLike[type=button]', {
        'aria-label': '撤回弹幕', title: '撤回', disabled: this.withdrawing.has(row.id),
        onclick: event => this.withdraw(row, event.currentTarget),
      }, m('i.fas.fa-undo', { 'aria-hidden': 'true' }));
    }

    ownRows(list) {
      return m('.ExtCanvas-popupRows.ExtCanvas-danmakuRows[tabindex="-1"]', [
        list.rows.map(row => m('.ExtCanvas-popupRow.ExtCanvas-danmakuListItem.ExtCanvas-ownDanmaku[tabindex="-1"]', { key: row.id }, [
          m('span', row.text ?? (row.visibility === 'hidden' ? '已隐藏' : '已撤回')),
          m('small', ['#' + row.seq, ' · ', sentTime(row.sentAt)]),
          row.visibility !== 'withdrawn' && m('.ExtCanvas-danmakuActions', this.withdrawControl(row)),
        ])),
        list.request && m('p[role=status]', '正在读取我的弹幕…'),
        !list.request && !list.error && !list.rows.length && m('p', list.cursor ? '本页没有弹幕。' : '你还没有在该版本发送弹幕'),
        list.error && m('p[role=alert]', '无法读取我的弹幕，请重试'),
      ]);
    }

    listPager() {
      const own = this.ownList;
      const cursor = own ? own.cursor : this.listPageCursor;
      const next = own ? own.next : this.listCursor;
      const error = own ? own.error : this.listError;
      if (!cursor && !next && !error) return null;
      const attrs = { disabled: own ? Boolean(own.request) : this.listLoading };
      const go = target => {
        if (own) return this.loadOwnList(target);
        this.listScrollTop = 0;
        return this.loadList(target);
      };
      return m('nav.ExtCanvas-danmakuListModes.ExtCanvas-danmakuPager[aria-label="弹幕分页"]', [
        cursor && button(own ? '回到最新' : '回到第一页', () => go(null), attrs),
        error ? button('重试', () => own ? this.loadOwnList(own.retry, own.retry !== own.cursor) : this.loadList(), attrs)
          : next && button('下一页', () => go(next), attrs),
      ]);
    }

    async copy(item, source) {
      const scope = this.listScope;
      this.copyNotice = '';
      try {
        await navigator.clipboard.writeText(item.text);
        if (!scope.signal.aborted) this.copyNotice = '已复制';
      } catch (_) {
        if (scope.signal.aborted || !source.isConnected) return;
        const selectedText = window.getSelection();
        const range = document.createRange();
        range.selectNodeContents(source);
        selectedText.removeAllRanges();
        selectedText.addRange(range);
        this.copyNotice = '已选中文字，可手动复制';
      } finally {
        if (!scope.signal.aborted) m.redraw();
      }
    }

    positionPopup(panel) {
      if (window.innerWidth < 768) return;
      const bar = panel.parentElement;
      const bounds = bar.getBoundingClientRect();
      const header = panel.ownerDocument.getElementById('header');
      const gap = 8;
      const minRoom = 180;
      const height = window.innerHeight;
      const end = height - gap;
      const start = Math.min(end, Math.max(0, header?.getBoundingClientRect().bottom ?? 0) + gap);
      const aboveEdge = Math.min(end, bounds.top - gap);
      const belowEdge = Math.max(start, bounds.bottom + gap);
      const above = aboveEdge - start;
      const below = end - belowEdge;
      const openBelow = above < minRoom;
      const useViewport = openBelow && below < minRoom;
      const edge = useViewport ? start : openBelow ? belowEdge : aboveEdge;
      const room = useViewport ? end - start : openBelow ? below : above;
      const origin = bounds.top + bar.clientTop;
      const offset = openBelow ? edge - origin : origin + bar.clientHeight - edge;

      panel.classList.toggle('ExtCanvas-danmakuPopup--below', openBelow);
      panel.style.setProperty('--canvas-danmaku-offset', offset + 'px');
      panel.style.setProperty('--canvas-danmaku-height', Math.min(room, Math.max(minRoom, height * .45)) + 'px');
    }

    watchPopupPosition(panel) {
      let frame;
      const schedule = event => {
        if (event.type === 'scroll' && event.target !== window && panel.contains(event.target)) return;
        if (frame !== undefined || window.innerWidth < 768) return;
        frame = requestAnimationFrame(() => {
          frame = undefined;
          this.positionPopup(panel);
        });
      };
      this.positionPopup(panel);
      const observer = new ResizeObserver(schedule);
      observer.observe(panel.closest('.ExtCanvas-banner'));
      const header = panel.ownerDocument.getElementById('header');
      if (header) observer.observe(header);
      window.addEventListener('resize', schedule);
      window.addEventListener('scroll', schedule, { capture: true, passive: true });
      return () => {
        observer.disconnect();
        window.removeEventListener('resize', schedule);
        window.removeEventListener('scroll', schedule, true);
        if (frame !== undefined) cancelAnimationFrame(frame);
      };
    }

    scrollToSelection(panel) {
      const viewport = this.listViewport = panel.querySelector('.ExtCanvas-danmakuRows');
      if (!this.ownList && !this.listLoading && !this.listError && this.listScrollTop !== undefined) {
        viewport.scrollTop = this.listScrollTop;
        this.listScrollTop = undefined;
      }
      if (this.listFocus) {
        const { row, index } = this.listFocus;
        this.listFocus = null;
        const rows = viewport.querySelectorAll('.ExtCanvas-danmakuListItem');
        const focusedRow = viewport.contains(row) ? row : rows[Math.min(index, rows.length - 1)];
        const target = focusedRow ?? panel.querySelector('.ExtCanvas-danmakuPager button:not(:disabled)') ?? viewport;
        target.focus({ preventScroll: true });
      }
      if (!this.revealSelection) return;
      this.revealSelection = false;
      const row = viewport.querySelector('.ExtCanvas-danmakuListItem[aria-current="true"]');
      if (!row) return;
      const bounds = row.getBoundingClientRect();
      const listBounds = viewport.getBoundingClientRect();
      if (bounds.top < listBounds.top || bounds.bottom > listBounds.bottom) viewport.scrollTop += bounds.top - listBounds.top;
    }

    popup() {
      if (!this.panel) return null;
      const selected = this.selection;
      const rows = selected && !this.list.some(row => row.id === selected.id) ? [selected, ...this.list] : this.list;
      return m('section.ExtCanvas-layerPopup.ExtCanvas-danmakuPopup', {
        'aria-label': '弹幕列表', role: 'region',
        oncreate: ({ dom, state }) => {
          state.stopPosition = this.watchPopupPosition(dom);
          const focus = dom.querySelector('[aria-current="true"] .ExtCanvas-danmakuCopy') ?? dom.querySelector('.ExtCanvas-popupClose');
          focus.focus({ preventScroll: true });
          this.scrollToSelection(dom);
        },
        onupdate: ({ dom }) => this.scrollToSelection(dom),
        onremove: ({ state }) => state.stopPosition(),
        onkeydown: event => { if (event.key === 'Escape') this.closePanel(); },
      }, [
        m('.ExtCanvas-popupHeader', [
          app.session.user && this.canBrowsePublicList() ? m('.ExtCanvas-danmakuListModes', { role: 'group', 'aria-label': '弹幕范围' }, [
            button('全部弹幕', () => this.showPublicList(), { 'aria-pressed': String(!this.ownList) }),
            button('我的弹幕', () => this.showOwnList(), { 'aria-pressed': String(Boolean(this.ownList)) }),
          ]) : m('strong', this.ownList ? '我的弹幕' : '弹幕列表'),
          m('small.ExtCanvas-danmakuStatus[role=status]', this.copyNotice),
          button('×', () => this.closePanel(), { className: 'ExtCanvas-popupClose', 'aria-label': '关闭弹幕面板' }),
        ]),
        this.ownList ? this.ownRows(this.ownList) : m('.ExtCanvas-popupRows.ExtCanvas-danmakuRows[tabindex="-1"]', [
          rows.map(row => m('.ExtCanvas-popupRow.ExtCanvas-danmakuListItem[tabindex="-1"]', {
            key: row.id, 'aria-current': row.id === selected?.id ? 'true' : undefined,
            onclick: event => {
              if (!event.target.closest('a, .ExtCanvas-danmakuActions')) this.copy(row, event.currentTarget.querySelector('.ExtCanvas-danmakuCopy'));
            },
          }, [
            m('button.ExtCanvas-danmakuCopy[type=button]', row.text),
            m('small', [row.author?.username ? m('a', { href: app.route('user', { username: row.author.username }) }, row.author.displayName ?? row.author.username)
              : row.author?.displayName ?? '发送者不可用', ' · ', sentTime(row.sentAt)]),
            (row.likeCount !== undefined || row.canWithdraw) && m('.ExtCanvas-danmakuActions', [
              this.likeControl(row),
              row.canWithdraw && this.withdrawControl(row),
            ]),
          ])),
          this.listLoading && m('p[role=status]', '正在读取弹幕…'),
          !this.listLoading && !this.listError && !rows.length && m('p',
            this.listPageCursor || this.listCursor ? '本页没有可见弹幕。' : '该版本还没有弹幕'),
          this.listError && m('p[role=alert]', this.listError),
        ]),
        this.listPager(),
      ]);
    }

    stop() {
      this.stopped = true;
      this.reset();
      this.closePanel(false);
    }
  }

  window.ExtCanvasDanmaku = CanvasDanmaku;
})();
