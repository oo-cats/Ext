(() => {
  'use strict';

  class CanvasLive {
    constructor({ ticket, receive, status, onDrain }) {
      this.ticket = ticket;
      this.receive = receive;
      this.status = status;
      this.onDrain = onDrain;
      this.pending = [];
      this.queuedPoints = 0;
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
        socket.onmessage = event => {
          if (!this.closed && this.socket === socket) this.onmessage(JSON.parse(event.data));
        };
        socket.onerror = () => this.status('实时连接不可用');
        socket.onclose = event => {
          if (this.closed || this.socket !== socket) return;
          this.socket = null;
          this.ready = false;
          clearTimeout(this.drainTimer);
          const expired = ['authorization_changed', 'lease_expired'].includes(event.reason);
          if (expired || event.reason === 'stroke_budget') {
            this.interrupt(event.reason);
            this.stop();
            this.status(expired ? '席位已变更' : '笔迹已达上限，请下载当前画稿');
            return;
          }
          this.status('实时连接中断，正在重连');
          this.interrupt('connection_lost');
          this.retry();
        };
      } catch (error) {
        if (this.closed) return;
        if ([401, 403, 404, 409].includes(Number(error.status))) this.stop();
        else this.retry();
        this.status('实时连接不可用');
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

    get full() {
      // Stop at a gesture boundary. Keep every unsaved operation for replay.
      return this.pending.length >= 8192 || this.queuedPoints >= 120000;
    }

    get drained() {
      return this.ready && this.sent === this.sequence;
    }

    op(op, fields) {
      const item = { type: 'ink.op', opSeq: ++this.sequence, op, ...fields };
      this.pending.push(item);
      this.queuedPoints += item.points?.length ?? 0;
      this.drain(false);
      return item.opSeq;
    }

    drain(notify = true) {
      clearTimeout(this.drainTimer);
      if (!this.ready || this.socket?.readyState !== WebSocket.OPEN) return;
      const now = Date.now();
      if (!this.quota || now >= this.quota.until) this.quota = { count: 0, until: now + 1000 };
      while (this.sent < this.sequence && this.quota.count < 70 && this.socket.bufferedAmount < 65536) {
        const index = this.sent + 1 - this.pending[0]?.opSeq;
        const next = this.pending[index];
        if (!next) {
          this.socket.close(4000, 'sync_required');
          return;
        }
        this.send(next);
        this.sent = next.opSeq;
        ++this.quota.count;
      }
      if (this.sent < this.sequence) {
        const delay = this.quota.count < 70 ? 30 : Math.max(1, this.quota.until - now);
        this.drainTimer = setTimeout(() => this.drain(), delay);
      } else if (notify || this.waiting) {
        this.waiting?.resolve();
        if (notify) this.onDrain?.();
      }
    }

    resume(through) {
      if ((through > this.sequence && this.pending.length) || through < (this.pending[0]?.opSeq ?? this.sequence + 1) - 1) {
        this.stop();
        this.status('同步进度不一致，请下载当前画稿');
        return;
      }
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
          if (this.access && this.access.id === message.requestId) this.access.resolve();
          return;
        case 'checkpoint.ready':
          if (this.check && this.check.id === message.requestId && this.check.seq === message.throughOpSeq) this.check.resolve(message);
          return;
        case 'error':
          if (message.requestId) {
            if (this.check?.id === message.requestId) this.check.reject(new Error(message.code));
            if (this.access?.id === message.requestId) this.access.reject(new Error(message.code));
            return;
          }
          break;
        case 'ack':
          return;
      }
      this.receive(message);
    }

    interrupt(code) {
      for (const request of [this.waiting, this.check, this.access]) request?.reject(new Error(code));
    }

    async waitFor(key, start) {
      if (!this.ready || this[key]) throw new Error('realtime_not_ready');
      const request = this[key] = {};
      const timer = setTimeout(() => request.reject(new Error('checkpoint_timeout')), 5000);
      try {
        return await new Promise((resolve, reject) => {
          Object.assign(request, { resolve, reject });
          start?.(request);
        });
      } finally {
        clearTimeout(timer);
        this[key] = null;
      }
    }

    waitForDrain() {
      return this.drained ? Promise.resolve() : this.waitFor('waiting');
    }

    refreshAccess() {
      return this.waitFor('access', request => {
        request.id = crypto.randomUUID();
        this.send({ type: 'room.refresh', requestId: request.id });
      });
    }

    checkpoint(draftRevision, mediaRevision) {
      if (!this.drained) return Promise.reject(new Error('sync_backlog'));
      return this.waitFor('check', request => {
        request.id = crypto.randomUUID();
        request.seq = this.sequence;
        this.checkpointSeq = this.sequence;
        this.send({ type: 'checkpoint.request', requestId: request.id, draftRevision, mediaRevision, throughOpSeq: request.seq });
      });
    }

    saved(seq) {
      let count = 0;
      while (count < this.pending.length && this.pending[count].opSeq <= seq) {
        this.queuedPoints -= this.pending[count++].points?.length ?? 0;
      }
      this.pending.splice(0, count);
    }

    stop() {
      this.closed = true;
      this.ready = false;
      this.interrupt('connection_closed');
      clearTimeout(this.timer);
      clearTimeout(this.drainTimer);
      this.socket?.close();
    }
  }

  window.ExtCanvasLive = CanvasLive;
})();
