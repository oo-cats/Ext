(() => {
  'use strict';

  class CanvasLive {
    constructor({ ticket, receive, status }) {
      this.ticket = ticket;
      this.receive = receive;
      this.status = status;
      this.pending = [];
      this.cursor = 0;
      this.sequence = 0;
      this.failures = 0;
    }

    async connect() {
      if (this.closed || this.connecting || this.socket) return;
      this.connecting = true;
      try {
        const ticket = await this.ticket();
        if (this.closed) return;
        const url = new URL(ticket.socketUrl, location.href);
        url.protocol = url.protocol === 'https:' ? 'wss:' : 'ws:';
        const socket = this.socket = new WebSocket(url, 'ext-canvas-v1');
        socket.onopen = () => this.send({ type: 'hello', ticket: ticket.ticket,
          resume: this.epoch ? { epoch: this.epoch, cursor: this.cursor } : undefined });
        socket.onmessage = event => this.onmessage(JSON.parse(event.data));
        socket.onerror = () => this.status('实时连接不可用');
        socket.onclose = event => {
          if (this.closed || this.socket !== socket) return;
          this.socket = null;
          this.ready = false;
          clearTimeout(this.drainTimer);
          this.status(event.reason === 'authorization_changed' ? '席位已变更' : '实时连接中断，正在重连');
          this.reject?.(new Error(event.reason || 'connection_lost'));
          if (event.reason !== 'authorization_changed' && event.reason !== 'stroke_budget') this.retry();
        };
      } catch (error) {
        this.status('实时连接不可用');
        if (![401, 403, 404, 409].includes(Number(error.status))) this.retry();
      } finally {
        this.connecting = false;
      }
    }

    retry() {
      clearTimeout(this.timer);
      if (!this.closed) this.timer = setTimeout(() => this.connect(), Math.min(10000, 800 * 2 ** Math.min(4, this.failures++)));
    }

    send(data) {
      if (this.socket?.readyState === WebSocket.OPEN) this.socket.send(JSON.stringify({ v: 1, ...data }));
    }

    op(op, fields) {
      const item = { type: 'ink.op', opSeq: ++this.sequence, op, ...fields };
      this.pending.push(item);
      this.drain();
    }

    drain() {
      clearTimeout(this.drainTimer);
      if (!this.ready || this.socket?.readyState !== WebSocket.OPEN) return;
      const now = Date.now();
      if (!this.quota || now >= this.quota.until) this.quota = { count: 0, until: now + 1000 };
      while (this.sent < this.sequence && this.quota.count < 70 && this.socket.bufferedAmount < 65536) {
        const index = this.sent + 1 - this.pending[0]?.opSeq;
        const next = this.pending[index];
        if (!next) break;
        this.send(next);
        this.sent = next.opSeq;
        ++this.quota.count;
      }
      if (this.sent < this.sequence) {
        const delay = this.quota.count < 70 ? 30 : Math.max(1, this.quota.until - now);
        this.drainTimer = setTimeout(() => this.drain(), delay);
      }
    }

    resume(through) {
      if (through > this.sequence) this.sequence = through;
      this.ready = true;
      this.status('已同步');
      this.sent = through;
      this.quota = null;
      this.drain();
    }

    onmessage(message) {
      switch (message.type) {
        case 'ready':
          this.failures = 0;
          if (!message.streams.includes('ink')) this.resume(0);
          break;
        case 'resume.done':
          this.resume(message.throughOpSeq);
          break;
        case 'sync.snapshot.begin':
          this.chunks = new Map();
          this.nextEpoch = message.epoch;
          this.nextCursor = message.cursor;
          break;
        case 'sync.snapshot.chunk': {
          const chunks = this.chunks.get(message.draftId) ?? [];
          chunks.push(atob(message.chunk));
          this.chunks.set(message.draftId, chunks);
          break;
        }
        case 'sync.snapshot.end': {
          this.epoch = this.nextEpoch;
          this.cursor = this.nextCursor;
          const rows = [...this.chunks.values()].map(parts => JSON.parse(parts.join('')));
          this.chunks = null;
          const ownSeq = this.receive({ type: 'snapshot', rows });
          if (!this.ready) this.resume(ownSeq || 0);
          return;
        }
        case 'ink.op':
          this.cursor = message.cursor;
          break;
        case 'room.refresh.done':
          this.accessReady?.();
          return;
        case 'checkpoint.ready':
          this.resolve?.(message);
          return;
        case 'error':
          this.reject?.(new Error(message.code));
          break;
        case 'ack':
          return;
      }
      this.receive(message);
    }

    refreshAccess() {
      if (!this.ready || this.accessReady) return Promise.reject(new Error('realtime_not_ready'));
      return new Promise((resolve, reject) => {
        const timer = setTimeout(() => { this.accessReady = null; reject(new Error('realtime_not_ready')); }, 5000);
        this.accessReady = () => { clearTimeout(timer); this.accessReady = null; resolve(); };
        this.send({ type: 'room.refresh' });
      });
    }

    checkpoint(draftRevision) {
      if (this.sent < this.sequence) return Promise.reject(new Error('sync_backlog'));
      if (!this.ready || this.resolve) return Promise.reject(new Error('realtime_not_ready'));
      return new Promise((resolve, reject) => {
        const cleanup = () => {
          clearTimeout(timer);
          this.resolve = this.reject = null;
        };
        const timer = setTimeout(() => this.reject?.(new Error('checkpoint_timeout')), 5000);
        this.resolve = value => { cleanup(); resolve(value); };
        this.reject = error => { cleanup(); reject(error); };
        this.send({ type: 'checkpoint.request', draftRevision, throughOpSeq: this.sequence });
      });
    }

    saved(seq) {
      this.pending = this.pending.filter(item => item.opSeq > seq);
    }

    stop() {
      this.closed = true;
      this.reject?.(new Error('connection_closed'));
      clearTimeout(this.timer);
      clearTimeout(this.drainTimer);
      this.socket?.close();
    }
  }

  window.ExtCanvasLive = CanvasLive;
})();
