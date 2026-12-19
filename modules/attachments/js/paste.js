(() => {
  'use strict';

  const sessions = new WeakMap();
  const maxPixels = 8000000, maxBytes = 8 * 1024 * 1024;
  const modes = { auto: '自动上传', ask: '每次询问', off: '关闭' };
  const key = () => 'ext.imagePaste:' + app.forum.attribute('apiUrl') + ':' + app.session.user?.id();
  const memory = new Map();
  function preference() {
    let value = memory.get(key());
    try { value ??= localStorage.getItem(key()); } catch {}
    return Object.hasOwn(modes, value) ? value : 'auto';
  }

  function preferences() {
    return m('label.ExtPaste-preference', [
      '粘贴或拖入图片',
      m('select.FormControl', {
        value: preference(),
        onchange({ target }) {
          memory.set(key(), target.value);
          try { localStorage.setItem(key(), target.value); } catch {}
        },
      }, Object.entries(modes).map(([value, label]) => m('option', { value }, label))),
    ]);
  }

  // Never fetch remote HTML images or replace a text paste with an extracted thumbnail.
  function images(data) {
    if (!data) return [];
    for (const type of ['text/plain', 'text/uri-list']) {
      const text = (data.getData(type) || '').trim();
      if (text && !text.split(/\r?\n/).every(line => line.startsWith('file:'))) return [];
    }
    const files = Array.from(data.files ?? []);
    if (!files.length) {
      for (const item of data.items ?? []) {
        if (item.kind !== 'file') continue;
        const file = item.getAsFile();
        if (file) files.push(file);
      }
    }
    return files.every(file => file.type.startsWith('image/') || (!file.type && /\.(?:png|jpe?g|gif|webp)$/i.test(file.name))) ? files : [];
  }

  // A Wiki cover and an existing Markdown image accept one file. Preserve the caption and layout.
  function destination(composer, parser, start, end) {
    const text = parser.value;
    const line = parser.lineAt(start);
    const from = parser.lines[line].start, to = parser.lineEnd(line);
    const row = text.slice(from, to);
    if (window.ExtDocumentTypes?.forComposer(composer)?.typeKey === 'wiki' && window.ExtWikiMetadataAt?.(parser, start)) {
      const cover = /^(image:[ \t]*)(null|~|""|''|["']?attachment:[a-f0-9]{32}["']?)?([ \t]*(?:#.*)?)$/.exec(row);
      if (!cover || start < from + 6 || end > to - cover[3].trimStart().length) return;
      const offset = from + cover[1].length;
      return { start: offset, end: offset + (cover[2]?.length ?? 0), type: 'cover', space: offset === from + 6 };
    }
    if (!parser.canStartReference(start) || !parser.canStartReference(end)
      || window.ExtMusicTracklist?.isTrackRow({ start }, composer, parser)) return;
    for (const match of row.matchAll(/!\[(?:\\.|[^\]\\])*]\(((?:https?:\/\/[^\s)]*|attachment:[a-f0-9]{32})?)\)/g)) {
      const head = from + match.index, tail = head + match[0].length;
      const layout = /^\{[^{}\r\n]*\}/.exec(row.slice(tail - from));
      const selected = start === head && (end === tail || (layout && end === tail + layout[0].length));
      if (selected || (start >= tail - 1 - match[1].length && end <= tail - 1)) {
        return { start: tail - 1 - match[1].length, end: tail - 1, type: 'src' };
      }
    }
    return { start: end, end, type: 'body' };
  }

  // Never re-encode the original unless the author explicitly requests a resized still.
  async function resize(file) {
    const image = await createImageBitmap(file);
    try {
      const scale = Math.min(1, Math.sqrt(maxPixels / (image.width * image.height)));
      const canvas = document.createElement('canvas');
      canvas.width = Math.max(1, Math.floor(image.width * scale));
      canvas.height = Math.max(1, Math.floor(image.height * scale));
      canvas.getContext('2d').drawImage(image, 0, 0, canvas.width, canvas.height);
      const result = await new Promise(resolve => canvas.toBlob(resolve, 'image/webp', .92));
      if (!result || result.size > maxBytes) throw new Error();
      const name = file.name.replace(/\.[^.]*$/, '') + (result.type === 'image/png' ? '.png' : '.webp');
      return new File([result], name, { type: result.type });
    } finally {
      image.close();
    }
  }

  function shift(job, change, inserting) {
    const { start, previousEnd, delta } = change;
    if (start === previousEnd && start === job.start && !inserting) return job.start === job.end;
    if (previousEnd <= job.start) {
      job.start += delta;
      job.end += delta;
    } else if (start < job.end) return false;
    return true;
  }

  class Queue {
    constructor(composer, field) {
      this.composer = composer;
      this.editor = composer.editor;
      this.parser = this.editor.parser;
      this.fields = composer.fields;
      this.field = field;
      this.actor = app.session.user.id();
      this.jobs = [];
      this.nextKey = 0;
      this.events = new AbortController();
      this.host = document.createElement('div');
      this.host.className = 'ExtPaste';
      this.host.setAttribute('aria-live', 'polite');
      field.closest('.TextEditor-editorContainer').append(this.host);
      const listen = (type, handler) => field.addEventListener(type, handler, { capture: true, signal: this.events.signal });
      listen('paste', e => this.receive(e, e.clipboardData));
      listen('drop', e => this.receive(e, e.dataTransfer));
      listen('dragover', e => {
        if (e.dataTransfer && Array.from(e.dataTransfer.items).some(i => i.kind === 'file' && i.type.startsWith('image/'))) {
          e.preventDefault();
          e.dataTransfer.dropEffect = preference() === 'off' ? 'none' : 'copy';
        }
      });
      listen('compositionstart', () => { this.composing = true; });
      listen('compositionend', () => {
        this.composing = false;
        queueMicrotask(() => this.flush());
      });
    }

    current() {
      return this.field.isConnected && this.fields === this.composer.fields && this.actor === app.session.user?.id()
        && sessions.get(this.fields) === this;
    }

    // Upload completion alone isn't enough. Wait for the ordered insertion, including IME delays.
    wait() {
      if (!this.current() || this.jobs.some(job => job.status === 'failed')) return Promise.resolve(false);
      if (!this.jobs.length) return Promise.resolve(true);
      return this.waiting ??= new Promise(resolve => { this.resolveWait = resolve; });
    }

    finishWait(inserted) {
      this.resolveWait?.(inserted);
      this.resolveWait = this.waiting = null;
    }

    undo(event) {
      const batch = this.jobs.at(-1)?.batch;
      if (!batch || !this.current() || this.composing || event.defaultPrevented || !event.cancelable || batch.source !== this.editor.view.state.doc) return false;
      event.preventDefault();
      this.remove(job => job.batch === batch);
      return true;
    }

    map(changes) {
      if (!this.jobs.length || this.inserting) return;
      // Each new range already includes the shift caused by earlier edits in this transaction.
      changes.iterChangedRanges((from, to, start, end) => {
        const previousEnd = start + to - from;
        this.remove(job => !shift(job, { start, previousEnd, delta: end - previousEnd }, false));
      });
    }

    receive(event, data) {
      const { field, composer } = this;
      if (!this.current() || event.defaultPrevented || this.composing || event.isComposing
        || this.editor.locked || composer.extTemplateSaving) return;
      const files = images(data);
      if (!files.length) return;
      if (event.type === 'drop') event.preventDefault();
      const mode = preference();
      if (mode === 'off') return;
      if (files.some(file => file.type && !/^image\/(jpeg|png|gif|webp)$/i.test(file.type))) {
        app.alerts.show({ type: 'warning' }, '支持粘贴 JPEG、PNG、GIF 或 WebP 图片。');
        return;
      }
      let [start, end] = this.editor.getSelectionRange();
      if (event.type === 'drop') {
        const position = this.editor.view.posAtCoords({ x: event.clientX, y: event.clientY });
        if (position != null) start = end = position;
      }
      const range = destination(composer, this.parser, start, end);
      if (!range) return;
      event.preventDefault();
      if (range.type !== 'body' && files.length !== 1) {
        app.alerts.show({ type: 'warning' }, '此处只可放一张图片。');
        return;
      }
      if (mode === 'ask' && !window.confirm('将 ' + files.length + ' 张图片上传到「我的附件」并插入此处？')) return;
      window.ExtPostTemplates?.touch(composer);
      const batch = { source: this.editor.view.state.doc, start, end };
      if (start !== end || event.type === 'drop') {
        this.editor.select(range.end, range.end);
        this.editor.focus();
      }
      for (const file of files) this.jobs.push({ ...range, batch, file, key: this.nextKey++, status: 'waiting' });
      this.pump();
    }

    pump() {
      if (!this.current()) return this.finishWait(false);
      if (this.waiting && (!this.jobs.length || this.jobs.some(job => job.status === 'failed'))) {
        this.finishWait(!this.jobs.length);
      }
      let free = 2 - this.jobs.filter(job => job.status === 'uploading').length;
      for (const job of this.jobs) {
        if (!free) break;
        if (job.status === 'waiting') {
          free--;
          job.status = 'uploading';
          queueMicrotask(() => {
            if (this.current() && this.jobs.includes(job)) this.run(job);
          });
        }
      }
      this.render();
    }

    async run(job) {
      job.request = new AbortController();
      const { signal } = job.request;
      try {
        if (job.resize) {
          try { job.file = await resize(job.file); }
          catch { job.error = '无法缩小这张图片，请换一张。'; }
          job.resize = false;
        }
        if (signal.aborted) return;
        if (!this.current()) return this.finishWait(false);
        if (job.file.size > maxBytes) {
          job.error ||= '超过 8 MiB。';
          job.canResize = true;
        }
        if (!job.error) job.result = await window.ExtAttachmentEditor.upload(job.file, 'image', signal);
      } catch (error) {
        job.error = window.ExtAttachmentEditor.uploadMessage(error);
        job.canResize = /800 万像素|8 MiB|超过上传上限/.test(job.error);
      }
      if (signal.aborted) return;
      if (!this.current()) return this.finishWait(false);
      job.status = job.error ? 'failed' : 'ready';
      this.flush();
    }

    flush() {
      if (!this.jobs.length || !this.current()) return;
      // Commit in paste order even when concurrent uploads finish out of order.
      while (this.jobs.length && !this.composing && !this.editor.locked) {
        const first = this.jobs[0];
        const { start, end, type, space, batch } = first;
        let count = 0;
        while (this.jobs[count]?.batch === batch) count++;
        const group = this.jobs.slice(0, count);
        if (group.some(job => job.status !== 'ready')) break;
        // One paste is one undoable change, including a multi-file replacement.
        this.jobs.splice(0, count);
        const current = destination(this.composer, this.parser, start, end);
        if (current?.type !== type || current.start !== start || current.end !== end) {
          this.finishWait(false);
          app.alerts.show({ type: 'warning' }, '插入位置已变化，图片已保留在「我的附件」。');
          continue;
        }
        const src = 'attachment:' + first.result.id;
        const text = type === 'cover' ? (space ? ' ' : '') + JSON.stringify(src)
          : type === 'src' ? src : group.map(job => window.ExtAttachmentEditor.fileReference({
            ...job.result, kind: 'image',
          })).join('\n');
        const delta = text.length - (end - start);
        const move = point => point < start ? point : point < end ? start + text.length : point + delta;
        const [left, right] = this.editor.getSelectionRange();
        const selection = [move(left), move(right)];
        if (batch.source === this.editor.view.state.doc && batch.start !== batch.end && left === end && right === end) {
          this.editor.select(batch.start, batch.end);
        }
        this.inserting = true;
        try {
          if (window.ExtWriting.replace(this.composer, { start, end, text, selection }) === false) {
            this.finishWait(false);
            app.alerts.show({ type: 'warning' }, '编辑器已切换，已上传的图片可从「我的附件」重新插入。');
            this.remove(() => true);
            break;
          }
        } finally {
          this.inserting = false;
        }
        this.remove(job => !shift(job, { start, previousEnd: end, delta }, true));
        if (group.some(job => job.result.restored)) app.alerts.show({ type: 'success' }, '已从回收站恢复同一图片。');
      }
      this.pump();
    }

    remove(test) {
      const keep = [];
      for (const job of this.jobs) {
        if (test(job)) job.request?.abort();
        else keep.push(job);
      }
      if (keep.length === this.jobs.length) return;
      this.finishWait(false);
      this.jobs = keep;
      if (this.jobs[0]?.status === 'ready') queueMicrotask(() => this.flush());
      this.pump();
    }

    thumbnail(job) {
      if (job.file.size > maxBytes || !/^image\/(jpeg|png|gif|webp)$/i.test(job.file.type) || typeof window.URL?.createObjectURL !== 'function') return null;
      // Only live queue entries retain local blob URLs. The document never contains them.
      return m('img.ExtPaste-thumbnail[alt=""]', {
        oncreate({ dom }) { dom.src = URL.createObjectURL(job.file); },
        onremove({ dom }) { URL.revokeObjectURL(dom.src); },
      });
    }

    render() {
      const action = (label, onclick) => m('button.Button.Button--link[type=button]', { onclick }, label);
      m.render(this.host, this.jobs.map(job => m('.ExtPaste-item', { key: job.key }, [
        this.thumbnail(job),
        m('span.ExtPaste-name', job.file.name || '图片'),
        m('span', job.error || ({ ready: '等待插入', waiting: '排队中', uploading: '上传中…' })[job.status]),
        job.error && (!job.canResize || window.createImageBitmap) && action(job.canResize ? '缩为静态图并上传' : '重试', () => {
          job.resize = job.canResize;
          job.error = '';
          job.status = 'waiting';
          this.pump();
        }),
        action('取消', () => this.remove(other => other === job)),
      ])));
    }

    destroy() {
      this.finishWait(false);
      this.events.abort();
      if (sessions.get(this.fields) === this) sessions.delete(this.fields);
      for (const job of this.jobs) job.request?.abort();
      this.jobs = [];
      m.render(this.host, []);
      this.host.remove();
    }
  }

  window.ExtImagePaste = {
    preferences,
    pending(composer) { return sessions.get(composer?.fields)?.jobs.length ?? 0; },
    wait(composer) { return sessions.get(composer?.fields)?.wait() ?? Promise.resolve(true); },
    map(composer, changes) { sessions.get(composer.fields)?.map(changes); },
    undo(composer, event) { return sessions.get(composer?.fields)?.undo(event) ?? false; },
    cancel(composer) { sessions.get(composer?.fields)?.remove(() => true); },
    guard(composer) {
      const queue = sessions.get(composer?.fields);
      if (!queue?.jobs.length || !queue.current()) return true;
      if (!window.confirm('还有 ' + queue.jobs.length + ' 张图片尚未插入。确定要取消这些插入并仅提交当前正文吗？取消可返回编辑。')) return false;
      queue.remove(() => true);
      return true;
    },
  };

  app.initializers.add('local-ext-image-paste', () => {
    const { extend } = flarum.reg.get('core', 'common/extend');
    flarum.reg.onLoad('core', 'common/components/TextEditor', module => {
      const prototype = (module.default ?? module).prototype;
      function attach() {
        if (this.extPaste?.current()) {
          if (this.extPaste.jobs[0]?.status === 'ready' && !this.extPaste.inserting) {
            queueMicrotask(() => this.extPaste?.flush());
          }
          return;
        }
        this.extPaste?.destroy();
        this.extPaste = null;
        const composer = this.attrs.composer;
        if (!composer?.fields || composer.extTemplateType || !app.session.user) return;
        const field = composer.editor?.view && composer.editor.el;
        if (!field?.closest('.TextEditor-editorContainer')) return;
        this.extPaste = new Queue(composer, field);
        sessions.set(composer.fields, this.extPaste);
      }
      extend(prototype, 'onbuild', attach);
      extend(prototype, 'onupdate', attach);
      extend(prototype, 'onremove', function () { this.extPaste?.destroy(); });
    });
  });
})();
module.exports = {};
