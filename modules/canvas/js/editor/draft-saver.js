const codeOf = error => error.response?.errors?.[0]?.code ?? error.message;
const temporary = error => error.status === 0 || error.status === 408 || error.status === 429 || error.status >= 500
  || ['checkpoint_timeout', 'checkpoint_stale', 'connection_lost', 'realtime_not_ready', 'sync_backlog'].includes(codeOf(error));

// One saver per open draft. Private stickers and solo edits have no WebSocket sequence.
class DraftSaver {
  constructor(editor, put) {
    this.editor = editor;
    this.put = put;
    this.editVersion = this.savedVersion = 0;
    this.failures = 0;
  }

  get dirty() { return this.editVersion !== this.savedVersion; }

  changed() {
    ++this.editVersion;
    if (this.editor.live?.full) this.due = true;
    this.pump();
  }

  request(manual = false) {
    if (manual) this.cancelRetry();
    if (this.dirty || this.editor.editingGesture || this.editor.live?.full) this.due = true;
    this.pump();
  }

  pump() {
    const e = this.editor;
    if (this.stopped || !this.due || this.inFlight || this.retryTimer || this.paused
      || !e.seat || e.busy || e.editingGesture || (e.session.shared && !e.live?.drained)) return;
    this.due = false;
    if (this.dirty || e.live?.full) this.start().catch(() => {}); // start reports failures once.
  }

  cancelRetry() {
    clearTimeout(this.retryTimer);
    this.retryTimer = null;
    this.paused = false;
  }

  stop() {
    this.stopped = true;
    this.cancelRetry();
    clearTimeout(this.indicator);
    this.editor.clearSaveAlert();
  }

  // Resolve a lost reply before changing the media revision.
  async settle() {
    await this.inFlight;
    if (this.retry) {
      this.cancelRetry();
      await this.start();
    }
  }

  // Called only by explicit actions that prevent new gestures (publish, switch, leave).
  async flush(includeOperations = false) {
    await this.settle();
    this.cancelRetry();
    this.due = false;
    if (this.dirty || (includeOperations && this.editor.live?.pending.length)) {
      if (this.stopped || !this.editor.seat) throw new Error('lease_expired');
      if (this.editor.editingGesture) throw new Error('sync_backlog');
      if (this.editor.session.shared) await this.editor.live.waitForDrain();
      await this.start();
    }
  }

  start() {
    this.indicator = setTimeout(() => { this.saving = true; m.redraw(); }, 500);
    this.inFlight = this.write().then(() => {
      this.editor.clearSaveAlert();
      this.failed = null;
      this.failures = 0;
      this.cancelRetry();
    }).catch(error => {
      if (!this.stopped) {
        const retry = temporary(error);
        if (retry) {
          const delay = 1000 * 2 ** Math.min(5, this.failures++);
          this.retryTimer = setTimeout(() => {
            this.retryTimer = null;
            this.request();
          }, Math.min(30000, delay * (0.9 + 0.2 * Math.random())));
        } else {
          this.paused = true;
        }
        if (!this.failed || temporary(this.failed) !== retry) this.editor.saveFailed(error, retry);
        this.failed = error;
      }
      throw error;
    }).finally(() => {
      clearTimeout(this.indicator);
      this.inFlight = null;
      this.saving = false;
      if (!this.stopped) {
        m.redraw();
        this.pump();
      }
    });
    return this.inFlight;
  }

  async snapshot() {
    const { draft, content, live } = this.editor;
    // Finished strokes never mutate. Sticker transforms still update objects in place.
    const version = this.editVersion;
    const body = {
      ...this.editor.seatFields(), generation: draft.generation, expectedDraftRevision: draft.draftRevision,
      throughOpSeq: live?.sequence ?? 0,
      content: { ...content, strokes: content.strokes.slice(), stickers: content.stickers.map(s => ({ ...s })) },
    };
    if (live) {
      // Enqueue the checkpoint before yielding to the next pointer event.
      const receipt = await live.checkpoint(draft.draftRevision, draft.mediaRevision);
      body.syncReceipt = receipt.syncReceipt;
    }
    return { version, body };
  }

  async write() {
    const e = this.editor;
    const { draft, live } = e;
    let snapshot = this.retry;
    if (!snapshot) {
      try {
        snapshot = await this.snapshot();
      } catch (error) {
        // A previous HTTP save can complete just before Node refreshes the room.
        if (codeOf(error) !== 'checkpoint_stale' || this.stopped) throw error;
        await live.refreshAccess();
        if (this.stopped) throw new Error('lease_expired');
        if (e.editingGesture || !live.drained) {
          if (e.busy) throw new Error('sync_backlog');
          this.due = true;
          return;
        }
        snapshot = await this.snapshot();
      }
    }
    const { version, body } = snapshot;
    const current = () => !this.stopped && e.draft === draft && e.live === live && e.seat
      && e.seat.leaseId === body.leaseId && e.seat.leaseRevision === body.leaseRevision && draft.generation === body.generation;
    if (!current()) throw new Error('lease_expired');
    let result;
    try {
      result = await this.put(draft.draftId, body);
    } catch (error) {
      // The server might have committed before the connection failed.
      if (this.retry && codeOf(error) === 'checkpoint_conflict') {
        // The original PUT was not committed and its receipt may have expired.
        this.retry = null;
        this.due = true;
        return;
      }
      this.retry = temporary(error) ? snapshot : null;
      throw error;
    }
    if (!current()) throw new Error('lease_expired');
    if (this.retry && version < this.editVersion) this.due = true;
    this.retry = null;
    const { draftRevision, savedOpSeq, savedAt, contentDigest, hasChanges } = result;
    Object.assign(draft, { draftRevision, savedOpSeq, savedAt, contentDigest, hasChanges });
    this.savedVersion = version;
    live?.saved(body.throughOpSeq);
    live?.send({ type: 'room.refresh' });
  }
}

export default DraftSaver;
