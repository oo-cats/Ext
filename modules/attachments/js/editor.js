(() => {
  'use strict';

  const kinds = {
    image: { label: '图片', path: 'images', icon: 'far fa-image', accept: 'image/jpeg,image/png,image/gif,image/webp,.jpg,.jpeg,.png,.gif,.webp' },
    audio: { label: '音频', path: 'audio', icon: 'fas fa-headphones', accept: 'audio/mpeg,audio/mp4,audio/x-m4a,audio/ogg,audio/flac,audio/x-flac,audio/wav,audio/x-wav,.m4a,.mp3,.ogg,.flac,.wav' },
    document: { label: '文档', path: 'documents', icon: 'fas fa-file-alt', accept: '.pdf,.txt,application/pdf,text/plain' },
  };
  const { register, registerInsertAction, request } = window.ExtEditorCompletion;
  const { button, select } = window.ExtCommunity;
  const nameOf = file => file.name || file.filename || kinds[file.kind].label + '附件 ' + file.id.slice(0, 8);
  const fileReference = file => (file.kind === 'image' ? '!' : '') + '['
    + nameOf(file).replace(/[\\[\]<>*_~!]/g, '\\$&') + '](attachment:' + file.id + ')';
  const reference = file => file.kind === 'audio'
    ? window.ExtMusicReference('track', file.id, file.trackTitle ?? nameOf(file)) : fileReference(file);
  const templateNotice = '保存模板后，使用这份模板的新帖可引用所选附件。';

  async function suggestPath(path, kind, prefix, signal) {
    const endpoint = kind === 'all' || kind === 'audio' ? '/music/attachment-paths' : '/attachments/paths';
    const { data } = await request(endpoint, { method: 'POST', body: { path, kind }, signal });
    return data.map(item => {
      const folder = item.type === 'folder';
      const marker = prefix === '/' ? '[[' : '[[' + prefix;
      return { key: item.type + ':' + item.id, label: item.name, title: item.path,
        detail: folder ? '文件夹' : kinds[item.kind].label, text: folder ? marker + item.path : reference(item), continue: folder };
    });
  }

  function registerPathSource(prefix, kind, menu) {
    register(prefix, {
      className: 'ExtAttachments-suggestions',
      available: () => !!app.session.user,
      label: '附件路径补全',
      menu,
      empty: '没有匹配的附件或文件夹',
      query: value => prefix === '/' || !value.startsWith('/') ? '/' + value : value,
      search: (path, signal) => suggestPath(path, kind, prefix, signal),
    });
  }

  registerPathSource('/', 'all');
  registerPathSource('image:', 'image', { label: '图片附件', order: 40 });
  registerPathSource('file:', 'document', { label: '文档附件', order: 30 });

  function openAttachment({ composer, match, source, insert }, kind) {
    const wikiImage = window.ExtWikiImageField?.(match, composer, source);
    window.ExtAttachmentEditor.pick({
      kind: wikiImage ? 'image' : kind,
      template: !!composer?.extTemplateType,
      onpick: file => insert(wikiImage ? JSON.stringify('attachment:' + file.id) : reference(file)),
    });
  }

  window.ExtAttachmentEditor = { kinds, nameOf, fileReference, suggestPath, openAttachment, templateNotice };
  registerInsertAction('owned-attachment', {
    label: '选择附件', detail: '我的附件或上传', order: 45,
    available: composer => !!app.session.user && !!composer,
    open: context => openAttachment(context),
  });

  app.initializers.add('local-ext-attachment-picker', () => {
    const Modal = flarum.reg.get('core', 'common/components/Modal');
    class AttachmentPicker extends Modal {
      oninit(vnode) {
        super.oninit(vnode);
        this.kind = this.attrs.kind ?? 'image';
        this.files = [];
        this.q = this.search = '';
        this.load();
      }

      onremove(vnode) {
        this.removed = true;
        super.onremove(vnode);
      }

      title() { return '从我的附件选择'; }
      className() { return 'ExtAttachmentPicker'; }

      async load(cursor) {
        if (this.loading || this.uploading) return;
        this.loading = true;
        this.loadError = false;
        try {
          const filters = new URLSearchParams({ kind: this.kind, state: 'active', limit: 12 });
          if (this.search) filters.set('q', this.search);
          if (cursor) filters.set('cursor', cursor);
          const { data, meta } = await request('/attachments?' + filters);
          this.files = cursor ? [...this.files, ...data] : data;
          this.cursor = meta.nextCursor;
        } catch {
          this.loadError = true;
          this.retryCursor = cursor;
        } finally {
          this.loading = false;
          m.redraw();
        }
      }

      choose(file) {
        this.attrs.onpick(file);
        this.hide();
      }

      async upload(event) {
        const input = event.currentTarget;
        const [file] = input.files;
        input.value = '';
        if (!file || this.uploading || this.loading) return;
        const kind = this.kind;
        const format = kinds[kind];
        const data = new FormData();
        data.append(kind, file);
        this.uploading = true;
        this.uploadError = '';
        try {
          const uploaded = await app.request({
            url: app.forum.attribute('apiUrl') + '/ext/attachments/' + format.path,
            method: 'POST', body: data, background: true, errorHandler() {},
          });
          if (!this.removed) this.choose({ ...uploaded, kind });
        } catch (error) {
          const detail = error.response?.errors?.[0];
          this.uploadError = detail?.code === 'attachment_quota_exceeded'
            ? (detail.meta?.kind ? format.label + '附件空间不足。' : '个人附件总空间不足。')
            : '上传失败，请检查文件大小和格式。';
        } finally {
          this.uploading = false;
          m.redraw();
        }
      }

      content() {
        const format = kinds[this.kind];
        const busy = this.loading || this.uploading;
        return m('.Modal-body', [
          this.attrs.template ? m('p.ExtAttachmentPicker-note', templateNotice) : null,
          m('.ExtAttachmentPicker-tools', [
            this.attrs.kind ? null : select('附件类型', this.kind, Object.entries(kinds).map(([kind, { label }]) => [kind, label]), kind => {
              if (busy || kind === this.kind) return;
              this.kind = kind;
              this.q = this.search = '';
              this.files = [];
              this.cursor = null;
              this.load();
            }),
            m('form.ExtAttachmentPicker-search[role=search]', { onsubmit: event => {
              event.preventDefault();
              if (busy) return;
              this.search = this.q.trim();
              this.files = [];
              this.cursor = null;
              this.load();
            } }, [
              m('input.FormControl[type=search]', { value: this.q, maxlength: 255, 'aria-label': '搜索附件',
                placeholder: '搜索' + format.label, oninput: event => { this.q = event.target.value; } }),
              m('button.Button[type=submit]', { disabled: busy }, '搜索'),
            ]),
            button(this.uploading ? '正在上传…' : '上传并插入', () => this.fileInput?.click(), busy),
            m('input[type=file]', { hidden: true, accept: format.accept,
              oncreate: ({ dom }) => { this.fileInput = dom; }, onchange: event => this.upload(event) }),
          ]),
          this.uploadError ? m('p[role=alert]', this.uploadError) : null,
          m('ul.ExtAttachmentPicker-items', this.files.map(file => m('li', { key: file.id },
            m('button.Button[type=button]', { disabled: busy, onclick: () => this.choose(file) }, [
              file.kind === 'image' ? m('img', { src: file.url, alt: '', loading: 'lazy' })
                : m('i', { className: kinds[file.kind].icon, 'aria-hidden': 'true' }),
              m('span', nameOf(file)),
            ])))),
          this.loading ? m('p[role=status]', '正在读取附件…') : null,
          this.loadError ? m('p[role=alert]', '附件加载失败。') : null,
          !this.loading && !this.loadError && !this.files.length ? m('p', '没有找到' + format.label + '。') : null,
          this.loadError || this.cursor ? button(this.loadError ? '重试' : '加载更多',
            () => this.load(this.loadError ? this.retryCursor : this.cursor), busy) : null,
        ]);
      }
    }
    window.ExtAttachmentEditor.pick = attrs => app.modal.show(AttachmentPicker, attrs);
  });
})();

module.exports = {};
