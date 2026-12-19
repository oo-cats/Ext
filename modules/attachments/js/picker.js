(() => {
  'use strict';

  const attachments = window.ExtAttachmentEditor;
  const { kinds, nameOf, upload, uploadMessage } = attachments;
  const { createPagedList, button, notifyError } = window.ExtCommunity;
  const { request } = window.ExtEditorCompletion;

  // A cursor belongs to the submitted search. Typing alone must not change the next request.
  function browser({ kind = 'image', limit = 12, current, received }) {
    const owner = app.session.user;
    const active = () => !!owner && owner === app.session.user && current();
    const state = {
      kind, search: '', query: '', folder: '', active,
      get files() { return list.items ?? []; },
      get loading() { return list.busy; },
      get cursor() { return list.nextCursor; },
      get failure() { return list.failure; },
      async load(cursor = null, retry = false) {
        if (!active() || list.busy) return;
        if (cursor === null && !retry) {
          state.query = state.search.trim();
          list.replace([], null);
        }
        const result = await list.load(cursor);
        if (!active()) return;
        if (result) received?.(result.data);
        m.redraw();
      },
      async showFolders() {
        if (state.pending || state.folders || !active()) return;
        state.pending = true;
        try {
          const folders = await app.extAttachments.folderChoices();
          if (active()) state.folders = [['', '全部文件夹'], ['0', '/'], ...folders];
        } catch {
          if (active()) notifyError('未能读取文件夹，请重试。');
        } finally {
          state.pending = false;
          if (active()) m.redraw();
        }
      },
      folderControl(disabled) {
        return state.folders ? m('select.FormControl.ExtAttachmentPicker-folder', {
          'aria-label': '文件夹', value: state.folder, disabled: disabled || list.busy,
          onchange: event => {
            state.folder = event.target.value;
            state.load();
          },
        }, state.folders.map(([id, path]) => m('option', { value: id }, path))) :
          m('button.Button.Button--icon[type=button]', {
            title: '选择文件夹', 'aria-label': '选择文件夹', disabled: disabled || state.pending,
            onclick: () => state.showFolders(),
          }, m('i.icon[aria-hidden=true]', { className: state.pending ? 'fas fa-spinner fa-spin' : 'far fa-folder-open' }));
      },
    };
    const list = createPagedList(cursor => {
      const params = new URLSearchParams({ kind: state.kind, state: 'active', limit });
      if (state.query) params.set('q', state.query);
      if (state.folder) params.set('folderId', state.folder);
      if (cursor) params.set('cursor', cursor);
      return request('/attachments?' + params);
    }, active);
    return state;
  }
  attachments.browser = browser;

  app.initializers.add('local-ext-attachment-picker', () => {
    const Modal = flarum.reg.get('core', 'common/components/Modal');

    class AttachmentPicker extends Modal {
      oninit(vnode) {
        super.oninit(vnode);
        this.selected = new Map((this.attrs.selected ?? []).map(id => [id, null]));
        this.list = browser({
          kind: this.attrs.kind, current: () => !this.removed,
          received: files => {
            for (const file of files) if (this.selected.has(file.id)) this.selected.set(file.id, file);
          },
        });
        this.list.load();
      }

      onremove(vnode) {
        this.removed = true;
        this.attrs.onDismiss?.();
        super.onremove(vnode);
      }

      title() { return this.attrs.title ?? '从我的附件选择'; }
      className() { return 'ExtAttachmentPicker'; }

      choose(file) {
        if (!this.list.active() || this.attrs.canPick && !this.attrs.canPick(file)) return;
        if (this.attrs.multiple) {
          if (this.selected.has(file.id)) this.selected.delete(file.id);
          else if (this.selected.size < this.attrs.limit) this.selected.set(file.id, file);
        } else {
          this.attrs.onpick(file);
          this.hide();
        }
      }

      async upload(event) {
        const input = event.currentTarget;
        const [file] = input.files;
        input.value = '';
        if (!file || this.uploading || this.list.loading) return;
        const modal = app.modal.modal;
        const { kind, folder } = this.list;
        this.uploading = true;
        try {
          const uploaded = await upload(file, kind, null, folder);
          if (app.modal.modal === modal) this.choose({ ...uploaded, kind });
        } catch (error) {
          if (this.list.active()) notifyError(uploadMessage(error));
        } finally {
          this.uploading = false;
          if (this.list.active()) m.redraw();
        }
      }

      tile(file) {
        const { multiple, limit, canPick } = this.attrs;
        const name = nameOf(file);
        const selected = this.selected.has(file.id);
        return m('li', { key: file.id }, m('button.Button[type=button]', {
          title: name, 'aria-pressed': multiple ? String(selected) : undefined,
          disabled: this.uploading || (canPick && !canPick(file)) || (multiple && !selected && this.selected.size >= limit),
          onclick: () => this.choose(file),
        }, [
          file.thumbnailUrl ? m('img', { src: file.thumbnailUrl, alt: '', loading: 'lazy', decoding: 'async' })
            : m('i', { className: kinds[file.kind].icon, 'aria-hidden': 'true' }),
          m('span', name),
        ]));
      }

      content() {
        const list = this.list;
        if (!list.active()) return null;
        const { kind, multiple, canPick, limit, template, imageHint } = this.attrs;
        const busy = list.loading || this.uploading;
        const format = kinds[list.kind];
        return m('.Modal-body', [
          (template || imageHint) && m('p.ExtAttachmentPicker-note', imageHint ?? attachments.templateNotice),
          m('form.ExtAttachmentPicker-tools[role=search]', { onsubmit: event => {
            event.preventDefault();
            if (!busy) list.load();
          } }, [
            !kind && m('select.FormControl.ExtAttachmentPicker-kind', {
              value: list.kind, 'aria-label': '附件类型', disabled: busy, onchange: event => {
                list.kind = event.target.value;
                list.search = '';
                list.load();
              },
            }, Object.entries(kinds).map(([key, { label }]) => m('option', { value: key }, label))),
            list.folderControl(this.uploading),
            m('.ExtAttachmentPicker-search', [
              m('input.FormControl[type=search]', { value: list.search, maxlength: 255, 'aria-label': '搜索附件',
                placeholder: '搜索' + format.label, oninput: event => { list.search = event.target.value; } }),
              m('button.Button[type=submit]', { disabled: busy }, '搜索'),
            ]),
            this.attrs.upload && button(this.uploading ? '正在上传…' : this.attrs.upload, () => this.fileInput.click(), busy),
            this.attrs.upload && m('input[type=file]', { hidden: true, accept: format.accept,
              oncreate: ({ dom }) => { this.fileInput = dom; }, onchange: event => this.upload(event) }),
          ]),
          !this.attrs.imageOnly && list.kind === 'image' && window.ExtImagePaste?.preferences(),
          list.files.length > 0 && m('ul.ExtAttachmentPicker-items', { className: list.kind === 'image' ? 'is-images' : '' },
            list.files.map(file => this.tile(file))),
          list.loading && m('p[role=status]', '正在读取附件…'),
          list.failure && m('p[role=alert]', '附件加载失败。'),
          !busy && !list.failure && (!list.files.length || canPick && !list.files.some(canPick))
            && m('p', '没有找到符合条件的' + format.label + '。'),
          m('.ExtAttachmentPicker-footer', [
            (list.failure || list.cursor) && button(list.failure ? '重试' : '加载更多',
              () => list.failure ? list.load(list.failure.cursor, true) : list.load(list.cursor), busy),
            multiple && m('span[role=status]', '已选 ' + this.selected.size + ' / ' + limit + ' 张'),
            multiple && button('确认选中', () => {
              this.attrs.onpick([...this.selected.keys()], [...this.selected.values()].filter(Boolean));
              this.hide();
            }, !!this.uploading, true),
          ]),
        ]);
      }
    }

    attachments.pick = attrs => app.modal.show(AttachmentPicker, { upload: '上传并插入', ...attrs });
    attachments.pickImage = (attrs, stack) => app.modal.show(AttachmentPicker, {
      ...attrs, kind: 'image', imageOnly: true, upload: attrs.upload && '上传并选用',
      onpick: attrs.multiple ? attrs.onpick : file => attrs.onpick(file.id),
    }, stack);
  });
})();

module.exports = {};
