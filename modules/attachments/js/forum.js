(() => {
  'use strict';

  const ROOT = '0';
  const rootFolder = { id: ROOT, name: '根目录' };
  const { kinds, nameOf, fileReference, suggestPath } = window.ExtAttachmentEditor;
  const categories = [['all', '全部'], ...Object.entries(kinds).map(([key, { label }]) => [key, label])];
  const uploadKinds = new Map(Object.entries(kinds).flatMap(([kind, { accept }]) => accept.split(',').map(format => [format, kind])));
  const uploadAccept = [...uploadKinds.keys()].join(',');
  const { button, field, select, createPagedList, notifySuccess, notifyError } = window.ExtCommunity;
  const api = (path, method = 'GET', body) => app.request({
    url: app.forum.attribute('apiUrl') + '/ext' + path, method, background: true, errorHandler() {},
    ...(body === undefined ? {} : { body }),
  });
  const sizeOf = bytes => bytes < 1024 ? bytes + ' B'
    : (bytes < 1048576 ? bytes / 1024 : bytes / 1048576).toLocaleString(undefined, { maximumFractionDigits: 1 })
      + (bytes < 1048576 ? ' KiB' : ' MiB');
  const dateOf = iso => new Date(iso).toLocaleDateString();
  const pageUrl = ({ kind = 'all', trash = false, folderId = ROOT, q = '' } = {}) => app.route('ext.attachments', {
    ...(kind === 'all' ? {} : { kind }),
    ...(folderId === ROOT ? {} : { folderId }),
    ...(trash ? { state: 'trash' } : {}),
    ...(q ? { q } : {}),
  });

  function errorMessage(error, fallback) {
    const info = error?.response?.errors?.[0];
    if (info?.code === 'attachment_quota_exceeded') {
      const { kind } = info.meta ?? {};
      return kinds[kind] ? kinds[kind].label + '附件空间不足。' : '个人附件总空间不足。';
    }
    return {
      attachment_in_use: '文件正在使用中。',
      attachment_name_conflict: '该文件夹已有同名文件或文件夹。',
      attachment_folder_cycle: '文件夹不能移动到自身或下级文件夹。',
      attachment_path_too_deep: '文件夹最多可以嵌套 12 层。',
      attachment_folder_limit: '个人文件夹数量已达上限。',
      attachment_folder_not_found: '文件夹不存在。请重新选择目录。',
      attachment_folder_not_empty: '请先移出子文件夹和附件，包括回收站中保留的附件。',
      folder_playlist_too_large: '该文件夹超过 40 首音频。请用较小的文件夹。',
    }[info?.code] ?? (info?.source?.pointer === '/name' ? '请输入有效的文件名或文件夹名。' : fallback);
  }

  function indexFolders(rows) {
    const byId = new Map(rows.map(row => [row.id, row]));
    const children = new Map();
    for (const row of rows) {
      if (!children.has(row.folderId)) children.set(row.folderId, []);
      children.get(row.folderId).push(row);
    }
    const trail = id => {
      const path = [];
      for (let row = byId.get(id); row; row = byId.get(row.folderId)) path.push(row);
      return path.reverse();
    };
    return { byId, children, trail, path: id => '/' + trail(id).map(row => row.name + '/').join('') };
  }

  const emptyTree = indexFolders([]);
  async function readTree() {
    const { data } = await api('/attachments/folders');
    return indexFolders(data);
  }

  async function loadTree(state) {
    if (state.treeLoading) return;
    state.treeLoading = true;
    state.treeError = false;
    try {
      state.tree = await readTree();
    } catch {
      state.treeError = true;
    } finally {
      state.treeLoading = false;
      m.redraw();
    }
  }

  function readFiles({ kind, trash, folderId, q }, cursor) {
    const filters = new URLSearchParams({ kind, state: trash ? 'trash' : 'library' });
    if (folderId !== undefined) filters.set('folderId', folderId);
    if (q) filters.set('q', q);
    if (cursor !== null) filters.set('cursor', cursor);
    return api('/attachments?' + filters);
  }

  const pageControls = (list, more, busy = false) => [
    list.busy ? m('p[role=status]', '正在读取附件…') : null,
    list.failure ? m('p[role=alert]', errorMessage(list.failure.error, '读取附件失败。')) : null,
    list.failure || list.nextCursor ? button(list.failure ? '重试' : '加载更多', more, list.busy || busy) : null,
  ];

  function iconButton(icon, label, onclick, attrs = {}) {
    return m('button.Button.Button--icon.Button--link[type=button]', {
      'aria-label': label, title: label, onclick, ...attrs,
    }, m('i.icon', { className: icon, 'aria-hidden': 'true' }));
  }

  function searchBox(value, setValue, submit, clear) {
    return m('form.ExtAttachments-search[role=search]', { onsubmit: event => { event.preventDefault(); submit(); } }, [
      m('input.FormControl[type=search]', { value, oninput: event => setValue(event.target.value), maxlength: 255,
        enterkeyhint: 'search', placeholder: '搜索文件名', 'aria-label': '搜索文件名' }),
      iconButton('fas fa-search', '搜索', undefined, { type: 'submit' }),
      clear ? iconButton('fas fa-times', '清除搜索', clear) : null,
    ]);
  }

  app.initializers.add('local-ext-attachments', () => {
    const reg = flarum.reg;
    const Modal = reg.get('core', 'common/components/Modal');
    const Page = reg.get('core', 'common/components/Page');
    const Link = reg.get('core', 'common/components/Link');
    const LinkButton = reg.get('core', 'common/components/LinkButton');
    const Dropdown = reg.get('core', 'common/components/Dropdown');
    const Button = reg.get('core', 'common/components/Button');
    const DefaultResolver = reg.get('core', 'common/resolvers/DefaultResolver');

    class Preview extends Modal {
      title() { return nameOf(this.attrs.file); }
      className() { return 'ExtAttachments-preview'; }

      content() {
        const file = this.attrs.file;
        const media = { src: file.url, onerror: () => { this.failed = true; m.redraw(); } };
        return m('.Modal-body', [
          m('img', { ...media, alt: nameOf(file) }),
          this.failed ? m('p[role=alert]', '无法预览此文件，可尝试下载。') : null,
        ]);
      }
    }

    class Usage extends Modal {
      title() { return '引用位置'; }
      className() { return 'ExtAttachments-usage'; }
      oninit(vnode) {
        super.oninit(vnode);
        const owner = app.session.user?.id();
        const path = '/attachments/' + this.attrs.file.id + '/references';
        this.list = createPagedList(cursor => api(path + (cursor ? '?cursor=' + encodeURIComponent(cursor) : '')),
          () => !this.removed && app.session.user?.id() === owner);
        this.more();
      }
      onremove(vnode) { this.removed = true; super.onremove?.(vnode); }
      async more() {
        const res = await (this.list.failure ? this.list.retry() : this.list.load(this.list.nextCursor));
        if (res?.meta.unavailable) this.unavailable = true;
        m.redraw();
      }
      destination(item) {
        const { scope, subjectId, number, discussionId } = item;
        const username = app.session.user?.slug();
        if (scope === 'wiki.proposal') return ['修订提案', (item.title || '新建条目') + ' · #' + subjectId,
          app.route('ext.wiki.proposal', { id: subjectId })];
        if (scope === 'wiki.revision') return ['历史版本', item.title + ' · #' + subjectId,
          app.route('ext.wiki.history', { entry: discussionId, revision: subjectId })];
        if (discussionId) {
          return [scope === 'wiki.image' ? 'Wiki 主图' : '帖子', item.title + ' · #' + number,
            app.route('discussion.near', { id: discussionId, near: number })];
        }
        if (scope === 'music.track') return ['音乐', '曲目资料'];
        if (scope.startsWith('style-')) {
          const designId = item.designId ?? subjectId;
          return ['样式', (scope === 'style-draft' ? '草稿 #' : '发布版本 #') + subjectId,
            app.route('ext.styles.edit', { designId })];
        }
        const draft = scope === 'profile-draft';
        return ['个人主页', draft ? '编辑草稿' : (scope === 'profile-showcase' ? '已发布展柜' : '已发布主页'),
          app.route(draft ? 'ext.profile.edit' : 'user', { username })];
      }
      content() {
        const { file, editTrack } = this.attrs;
        const groups = new Map();
        for (const item of this.list.items ?? []) {
          const [group, label, href] = this.destination(item);
          if (!groups.has(group)) groups.set(group, []);
          groups.get(group).push(m('li', { key: item.id }, href ? m(Link, { href, onclick: () => this.hide() }, label)
            : editTrack ? m('button.Button.Button--link[type=button]', { onclick: editTrack }, label) : label));
        }
        return m('.Modal-body', { style: { overflowWrap: 'anywhere' } }, [
          m('strong', nameOf(file)),
          ...Array.from(groups, ([group, items]) => m('section', [m('h4', group), m('ul', items)])),
          this.unavailable ? m('p', '还有无法查看的引用。') :
            this.list.items?.length === 0 ? m('p', '目前没有引用。') : null,
          ...pageControls(this.list, () => this.more()),
        ]);
      }
    }

    class EditEntry extends Modal {
      oninit(vnode) {
        super.oninit(vnode);
        this.name = this.attrs.entry?.name ?? '';
        this.folderId = this.attrs.folderId;
      }

      title() {
        if (!this.attrs.entry) return '新建文件夹';
        return this.attrs.type === 'folder' ? '编辑文件夹' : '移动';
      }
      className() { return 'ExtAttachments-edit'; }

      content() {
        const { entry, type, destinations } = this.attrs;
        return m('.Modal-body', m('form', { onsubmit: event => this.save(event) }, [
          type === 'folder' ? field('文件夹名称', this.name, value => { this.name = value; }, { required: true, maxlength: 255 }) : null,
          entry ? select('移动到', this.folderId, destinations, value => { this.folderId = value; }) : null,
          this.error ? m('p[role=alert]', this.error) : null,
          m('button.Button.Button--primary[type=submit]', { disabled: this.busy || !this.changes() }, '保存'),
        ]));
      }

      changes() {
        const { entry, type } = this.attrs;
        const fields = {};
        if (type === 'folder') {
          if (!this.name.trim()) return null;
          if (this.name !== entry?.name) fields.name = this.name;
        }
        if (this.folderId !== entry?.folderId) fields.folderId = this.folderId;
        return Object.keys(fields).length ? fields : null;
      }

      async save(event) {
        event.preventDefault();
        const fields = this.changes();
        if (this.busy || !fields) return;
        this.busy = true;
        this.error = '';
        const { entry, type, onSaved } = this.attrs;
        try {
          const path = type === 'folder' ? '/attachments/folders' : '/attachments/files';
          await api(path + (entry ? '/' + entry.id : ''), entry ? 'PATCH' : 'POST', fields);
          this.hide();
          onSaved(fields.folderId ?? entry?.folderId);
        } catch (error) {
          this.error = errorMessage(error, '保存失败，请重试。');
        } finally {
          this.busy = false;
          m.redraw();
        }
      }
    }

    function folderLink(label, id, kind, active) {
      return m(Link, { href: pageUrl({ kind, folderId: id }), title: label, draggable: false,
        'aria-current': active ? 'page' : undefined }, label);
    }

    const menuItem = (label, icon, onclick, disabled = false) => m(Button, { icon, onclick, disabled }, label);
    const rowMenu = (label, items) => {
      const choices = items.filter(Boolean);
      return choices.length ? m(Dropdown, {
        className: 'ExtAttachments-menu', buttonClassName: 'Button Button--icon Button--link',
        menuClassName: 'Dropdown-menu--right', icon: 'fas fa-ellipsis-h', caretIcon: '', accessibleToggleLabel: label,
      }, choices) : null;
    };

    async function copyReference(reference) {
      try {
        await navigator.clipboard.writeText(reference);
        notifySuccess('已复制引用。');
      } catch {
        notifyError('无法访问剪贴板。');
      }
    }

    function renameForm(edit, commit, cancel) {
      return m('form.ExtAttachments-rename', { onsubmit: event => { event.preventDefault(); commit(edit); } }, [
        m('.ExtAttachments-renameInput', [
          m('input.FormControl', {
            'aria-label': '新的名称', value: edit.value, maxlength: 255, required: true, readonly: edit.busy,
            'aria-invalid': edit.error ? 'true' : undefined,
            'aria-describedby': edit.error ? 'ext-attachment-rename-error' : undefined,
            oncreate: ({ dom }) => { dom.focus(); dom.select(); },
            oninput: event => { edit.value = event.target.value; edit.error = ''; },
            onkeydown: event => { if (event.key === 'Escape' && !event.isComposing) { event.stopPropagation(); cancel(); } },
          }),
          iconButton('fas fa-check', '保存名称', undefined, { type: 'submit', disabled: edit.busy || !edit.value.trim() }),
          iconButton('fas fa-times', '取消改名', cancel, { disabled: edit.busy }),
        ]),
        edit.error ? m('small.ExtAttachments-renameError#ext-attachment-rename-error[role=alert]', {
          oncreate: ({ dom }) => dom.closest('form').querySelector('input').focus(),
        }, edit.error) : null,
      ]);
    }

    function treeView(tree, expanded, { kind, trash, folderId, q, disabled, createFolder, folderActions }) {
      const branch = folder => {
        const { id, name } = folder;
        const root = id === ROOT;
        const children = tree.children.get(id);
        const open = expanded.has(id);
        return m('li', { key: id }, [
          m('.ExtAttachments-treeRow', [
            !root && children ? m('button.ExtAttachments-treeToggle[type=button]', {
              'aria-label': (open ? '折叠 ' : '展开 ') + name, 'aria-expanded': String(open),
              onclick: () => open ? expanded.delete(id) : expanded.add(id),
            }, m('i.icon', { className: open ? 'fas fa-caret-down' : 'fas fa-caret-right', 'aria-hidden': 'true' }))
              : m('span.ExtAttachments-treeToggle[aria-hidden=true]'),
            folderLink(name, id, kind, !trash && !q && id === folderId),
            root ? iconButton('fas fa-plus', '在' + name + '下新建文件夹', () => createFolder(id), { disabled })
              : rowMenu(name + ' 的操作', folderActions(folder)),
          ]),
          open && children ? m('ul', children.map(branch)) : null,
        ]);
      };
      return m('nav.ExtAttachments-tree', { 'aria-label': '文件夹树' }, [
        m('ul.ExtAttachments-treeFolders', [branch(rootFolder)]),
        m('.ExtAttachments-treeRow.ExtAttachments-treeTrash', [
          m('span.ExtAttachments-treeToggle[aria-hidden=true]', m('i.icon.fas.fa-trash')),
          m(Link, { href: pageUrl({ kind, folderId, trash: true }), 'aria-current': trash ? 'page' : undefined }, '回收站'),
        ]),
      ]);
    }

    function quotaView({ used, limits }, kind) {
      const key = kind === 'all' ? 'total' : kind;
      const label = kind === 'all' ? '总空间' : kinds[kind].label;
      const remaining = Math.max(0, Math.min(limits.total - used.total, limits[key] - used[key]));
      return m('.ExtAttachments-quota', { 'aria-label': '附件用量' }, [
        `${label} ${sizeOf(used[key])} / ${sizeOf(limits[key])} · 剩余 `,
        m('strong', sizeOf(remaining)),
      ]);
    }

    function destinations(tree, moving) {
      const folders = [...tree.byId.values()]
        .filter(row => !moving || !tree.trail(row.id).some(parent => parent.id === moving))
        .map(row => [row.id, tree.path(row.id)]);
      return [[ROOT, '/'], ...folders.sort((a, b) => a[1].localeCompare(b[1]))];
    }

    async function requestList(state, filters, cursor = null, retry = false) {
      const { kind, trash } = filters;
      const actor = state.actor;
      let list = state.lists.get(kind);
      const current = () => !state.removed && app.session.user?.id() === actor && state.lists.get(kind) === list;
      if (!list) {
        list = createPagedList(value => readFiles(filters, value), current);
        state.lists.set(kind, list);
      }

      const quotaRevision = state.quotaRevision;
      const response = await (retry ? list.retry() : list.load(cursor));
      if (!current()) return;
      if (response) {
        if (quotaRevision === state.quotaRevision && response.meta?.quota) state.quota = response.meta.quota;
        const audio = trash ? [] : response.data.filter(file => file.kind === 'audio' && !file.restricted);
        if (audio.length && app.extMusicTracks) {
          app.extMusicTracks.details(audio.map(file => file.id)).then(tracks => {
            if (!current()) return;
            for (const file of audio) {
              if (list.find(file.id) !== file || file.track !== undefined) continue;
              file.track = tracks.get(file.id) ?? null;
              if (file.track) file.inUse = true;
            }
            m.redraw();
          }, () => {});
        }
      }
      m.redraw();
      return response;
    }

    function selectList({ attrs: { kind, trash, folderId, q }, state }) {
      const directory = q || trash ? undefined : folderId;
      state.actor = app.session.user?.id();
      const scope = JSON.stringify([state.actor, directory, q, trash]);
      if (state.scope !== scope) {
        state.lists.clear();
        state.scope = scope;
        state.rename = null;
      }
      state.filters = { kind, trash, folderId: directory, q };
      if (!state.lists.has(kind)) requestList(state, state.filters);
    }

    function refreshLists(state, changedKind, quotaChanged = false) {
      const filters = state.filters;
      state.lists.delete('all');
      state.lists.delete(changedKind);
      if (quotaChanged) state.quotaRevision++;
      if (!state.lists.has(filters.kind)) return requestList(state, filters);
      if (quotaChanged) return requestList(state, { ...filters, kind: changedKind });
    }

    const Manager = {
      oninit(vnode) {
        const { attrs, state } = vnode;
        state.search = attrs.q;
        state.lists = new Map();
        state.quotaRevision = 0;
        selectList(vnode);
      },

      onbeforeupdate(vnode, previous) {
        if (vnode.attrs.q !== previous.attrs.q) vnode.state.search = vnode.attrs.q;
        if (vnode.attrs.kind !== previous.attrs.kind) vnode.state.rename = null;
        if (vnode.attrs.folderId !== previous.attrs.folderId || vnode.attrs.trash !== previous.attrs.trash) {
          vnode.state.directoryOpen = false;
        }
        selectList(vnode);
      },

      onupdate({ dom, state }) {
        if (state.focusFile == null) return;
        const row = document.getElementById('ext-file-' + state.focusFile);
        const target = row?.querySelector('button.ExtAttachments-name, a.ExtAttachments-name, .Dropdown-toggle');
        (target ?? dom.querySelector('input[type=search]'))?.focus({ preventScroll: true });
        state.focusFile = null;
      },

      onremove({ state }) {
        state.removed = true;
      },

      view({ attrs: { kind, trash, folderId, q, library, expanded }, state }) {
        const list = state.lists.get(kind);
        const tree = library.tree ?? emptyTree;
        const breadcrumb = tree.trail(folderId);
        if (tree !== state.lastTree || folderId !== state.lastFolderId) {
          for (const row of breadcrumb) expanded.add(row.id);
          state.lastTree = tree;
          state.lastFolderId = folderId;
        }
        const blocked = state.busy;
        const treeBlocked = blocked || state.rename?.busy || library.treeLoading || !library.tree;
        const perform = async (action, success, failure, onSuccess) => {
          if (state.busy) return;
          const actor = state.actor;
          const current = () => !state.removed && app.session.user?.id() === actor;
          state.busy = true;
          state.uploaded = null;
          try {
            let result;
            try {
              result = await action();
            } catch (error) {
              if (current()) notifyError(errorMessage(error, failure));
              return;
            }
            if (!current()) return;
            notifySuccess(typeof success === 'function' ? success(result) : success);
            await onSuccess(result);
          } finally {
            state.busy = false;
            m.redraw();
          }
        };
        const edit = (type, entry = null, target = entry?.folderId ?? folderId) => app.modal.show(EditEntry, {
          type, entry, folderId: target, destinations: entry ? destinations(tree, type === 'folder' ? entry.id : null) : null,
          onSaved(destination) {
            state.uploaded = null;
            if (type === 'folder') {
              if (!entry || destination !== entry.folderId) {
                for (const row of tree.trail(destination)) expanded.add(row.id);
              }
              loadTree(library);
            } else refreshLists(state, entry.kind);
          },
        });
        const removeFolder = folder => perform(() => api('/attachments/folders/' + folder.id, 'DELETE'),
          '文件夹已删除。', '删除文件夹失败，请重试。', async () => {
            expanded.delete(folder.id);
            await loadTree(library);
            if (m.route.param('folderId') === folder.id) {
              m.route.set(pageUrl({ ...state.filters, folderId: folder.folderId }), null, { replace: true });
            }
          });
        const createFolder = parent => edit('folder', null, parent);
        const folderActions = folder => [
          menuItem('新建子文件夹', 'fas fa-plus', () => createFolder(folder.id), treeBlocked),
          menuItem('编辑文件夹', 'fas fa-pencil-alt', () => edit('folder', folder), treeBlocked),
          menuItem('删除空文件夹', 'fas fa-trash', () => removeFolder(folder), treeBlocked),
        ];
        const rename = entry => {
          if (state.rename?.busy) return;
          state.rename = { entry, value: nameOf(entry) };
        };
        const finishRename = current => {
          if (state.rename !== current) return;
          state.rename = null;
          state.focusFile = current.entry.id;
        };
        const saveName = async current => {
          if (current.busy || !current.value.trim()) return;
          current.busy = true;
          current.error = '';
          const { entry } = current;
          const scope = state.scope;
          const active = () => !state.removed && state.actor === app.session.user?.id() && state.scope === scope;
          try {
            const { data } = await api('/attachments/files/' + entry.id, 'PATCH', { name: current.value });
            if (!active()) return;
            // A rename affects search membership, but never the upload-time order.
            if (state.filters.q) await refreshLists(state, entry.kind);
            else for (const page of state.lists.values()) {
              const file = page.find(entry.id);
              if (file) file.name = data.name;
            }
            if (!active() || state.rename !== current) return;
            finishRename(current);
            notifySuccess('已重命名。');
          } catch (error) {
            if (!active() || state.rename !== current) return;
            const issue = error?.response?.errors?.[0];
            const message = errorMessage(error, '改名失败，请重试。');
            if (issue?.code === 'attachment_name_conflict' || issue?.source?.pointer === '/name') current.error = message;
            else notifyError(message);
          } finally {
            current.busy = false;
            m.redraw();
          }
        };
        const nameRow = (id, label) => {
          const current = state.rename;
          return current?.entry.id === id
            ? renameForm(current, saveName, () => { if (!current.busy) finishRename(current); })
            : label;
        };
        const actions = (reference, name, ...items) => m('.ExtAttachments-actions', [
          reference ? iconButton('fas fa-link', '复制引用 ' + name, () => copyReference(reference),
            { className: 'Button Button--icon Button--link ExtAttachments-copy' }) : null,
          ...items,
        ]);
        const rememberTrack = track => {
          for (const cached of state.lists.values()) {
            const file = cached.find(track.id);
            if (file) {
              file.track = track;
              file.inUse = true;
            }
          }
          notifySuccess('曲目资料已保存。');
        };
        const openFolderMusic = async (row, playlist) => {
          if (state.openingFolder) return;
          const actor = state.actor;
          const current = () => !state.removed && app.session.user?.id() === actor && state.lists.get(state.filters.kind) === list;
          state.openingFolder = true;
          try {
            const message = await app.extMusicTracks.openFolder(row, playlist);
            if (message && current()) notifyError(message);
          } catch (error) {
            if (current()) notifyError(errorMessage(error, '无法打开歌单编辑器，请重试。'));
          } finally {
            state.openingFolder = false;
            m.redraw();
          }
        };
        const upload = event => {
          const input = event.currentTarget;
          const [file] = input.files;
          input.value = '';
          if (!file || state.busy) return;
          const extension = /\.[^.]+$/.exec(file.name.toLowerCase())?.[0];
          const type = uploadKinds.get(file.type.toLowerCase()) ?? uploadKinds.get(extension);
          if (!type) {
            state.uploaded = null;
            notifyError('此文件格式不受支持。');
            return;
          }
          const format = kinds[type];
          const data = new FormData();
          data.append(type, file);
          return perform(() => api('/attachments/' + format.path + '?folderId=' + encodeURIComponent(folderId), 'POST', data),
            result => result.restored ? '已从回收站恢复同一附件。' : result.reused ? '已复用已有附件。' : format.label + '已上传。',
            '上传失败，请检查文件大小和格式。', result => {
              state.uploaded = { ...result, kind: type };
              return refreshLists(state, type, !result.reused);
            });
        };
        const rows = q || trash ? [] : (tree.children.get(folderId) ?? []).map(row => {
          const key = 'folder:' + row.id;
          const playlist = library.playlists?.get(row.id);
          const reference = playlist?.visible ? window.ExtMusicReference('playlist', playlist.id, playlist.title) : null;
          return m('li.ExtAttachments-file.ExtAttachments-folder', { key }, [
            m(Link, { className: 'ExtAttachments-name', href: pageUrl({ kind, folderId: row.id }), draggable: false }, [
              m('i.icon.fas.fa-folder.ExtAttachments-kind', { 'aria-hidden': 'true' }), m('span', row.name),
            ]),
            actions(reference, row.name, rowMenu(row.name + ' 的操作', [
              playlist ? m(LinkButton, { icon: 'fas fa-music', href: app.route('discussion', { id: playlist.id }) }, '打开歌单') : null,
              library.playlists && app.extMusicTracks?.openFolder && (!playlist || playlist.visible)
                ? menuItem(playlist ? '按文件夹替换曲目' : '发布为歌单', 'fas fa-list-ul', () => openFolderMusic(row, playlist),
                  treeBlocked || state.openingFolder) : null,
              ...folderActions(row),
            ])),
          ]);
        });
        for (const file of list.items ?? []) {
          const format = kinds[file.kind];
          const path = '/attachments/' + format.path + '/' + file.id;
          const name = nameOf(file);
          const music = !trash && !file.restricted && file.kind === 'audio' && app.extMusicTracks;
          const trackInfo = music && file.track
            ? [file.track.title === name ? '' : file.track.title, file.track.artist].filter(Boolean).join(' · ') : '';
          const reference = trash || file.restricted ? null : file.kind === 'audio'
            ? (music ? window.ExtMusicReference('track', file.id, file.track?.title ?? name) : null) : fileReference(file);
          const available = !trash && !file.restricted;
          const preview = available && file.kind === 'image';
          const download = available && file.kind === 'document' && file.url;
          const caption = [
            m('i.icon.ExtAttachments-kind', { className: music ? 'fas fa-play' : format.icon, 'aria-hidden': 'true' }),
            m('span', [name, download && m('small', ' · 下载')]),
          ];
          let label;
          if (music || preview) {
            const title = (music ? '试听 ' : '预览 ') + name;
            label = m('button.ExtAttachments-name[type=button]', { title, 'aria-label': title,
              onclick: () => music ? music.preview(file) : app.modal.show(Preview, { file }) }, caption);
          } else if (download) {
            label = m('a.ExtAttachments-name', { href: file.url, download: name }, caption);
          } else {
            label = m('span.ExtAttachments-name', caption);
          }
          rows.push(m('li.ExtAttachments-file', { key: file.id, id: 'ext-file-' + file.id }, [
            m('.ExtAttachments-info', [
              nameRow(file.id, label),
              trackInfo ? m('small', trackInfo) : null,
              q || trash ? m('small', tree.path(file.folderId)) : null,
              m('small', [sizeOf(file.bytes), file.uploadedAt ? ' · ' + dateOf(file.uploadedAt) : '',
                file.restricted ? ' · 已暂停使用' : '', file.inUse ? ' · 使用中' : '', file.trashedAt ? ' · 移入时间 ' + dateOf(file.trashedAt) : '']),
            ]),
            trash ? button('恢复', () => perform(() => api(path + '/restore', 'POST'), '附件已恢复。', '恢复失败，请重试。',
              () => refreshLists(state, file.kind)), blocked) : actions(reference, name,
              music ? iconButton('fas fa-pencil-alt', '曲目资料 ' + name, () => music.edit(file, track => {
                if (track) rememberTrack(track);
                else {
                  refreshLists(state, file.kind);
                  notifySuccess('曲目资料已清除。');
                }
              }), { disabled: blocked }) : null,
              rowMenu(name + ' 的操作', [
                menuItem('重命名', 'fas fa-pencil-alt', () => rename(file), blocked || state.rename?.busy),
                available && file.url && !download ? m('a[href][download]', { href: file.url, download: name }, [m('i.icon.fas.fa-download', { 'aria-hidden': 'true' }), ' 下载']) : null,
                file.inUse ? menuItem('查看引用', 'fas fa-link', () => app.modal.show(Usage, {
                  file, editTrack: music && file.track ? () => music.edit(file, () => refreshLists(state, file.kind)) : null,
                })) : null,
                menuItem('移动', 'fas fa-folder-open', () => edit('file', file), treeBlocked),
                menuItem('移入回收站', 'fas fa-trash', () => perform(() => api(path, 'DELETE'),
                  '附件已移入回收站。', '移入回收站失败，请重试。', () => refreshLists(state, file.kind)), blocked || file.inUse),
              ])),
          ]));
        }
        const uploaded = state.uploaded;
        const otherFolder = uploaded && uploaded.folderId !== folderId;
        const uploadOutsideList = uploaded && (otherFolder || trash || q || (kind !== 'all' && uploaded.kind !== kind));
        return m('div', [
          m('.ExtAttachments-filters', [
            m('nav.ExtPage-tabs', { 'aria-label': '附件分类' }, categories.map(([key, label]) => m(Link, {
              key, className: 'Button Button--link', href: pageUrl({ kind: key, trash, folderId, q }),
              'aria-current': key === kind ? 'page' : undefined,
            }, label))),
            state.quota ? quotaView(state.quota, kind) : null,
          ]),
          library.treeError ? m('p[role=alert]', ['读取文件夹失败。 ', button('重试', () => loadTree(library))]) : null,
          m('.ExtAttachments-layout', [
            m('aside.ExtAttachments-sidebar', { 'data-open': state.directoryOpen ? '' : undefined }, [
              m('button.Button.ExtAttachments-directoryToggle[type=button]', {
                'aria-controls': 'ext-attachments-directory', 'aria-expanded': String(!!state.directoryOpen),
                onclick: () => { state.directoryOpen = !state.directoryOpen; },
              }, ['文件夹与回收站', m('i.icon.fas', {
                className: state.directoryOpen ? 'fa-chevron-up' : 'fa-chevron-down', 'aria-hidden': 'true',
              })]),
              m('.ExtAttachments-directory#ext-attachments-directory', treeView(tree, expanded, {
                kind, trash, folderId, q, disabled: treeBlocked, createFolder, folderActions,
              })),
            ]),
            m('section.ExtAttachments-listing', [
              m('.ExtAttachments-toolbar', [
                !trash ? m('nav.ExtAttachments-breadcrumb', { 'aria-label': '当前文件夹' }, [
                  folderLink(rootFolder.name, ROOT, kind, !q && folderId === ROOT),
                  ...breadcrumb.map((row, index) => m('span', [' / ', folderLink(row.name, row.id, kind,
                    !q && index === breadcrumb.length - 1)])),
                ]) : null,
                searchBox(state.search, value => { state.search = value; },
                  () => m.route.set(pageUrl({ kind, trash, folderId, q: state.search.trim() })),
                  q ? () => m.route.set(pageUrl({ kind, trash, folderId })) : null),
                !trash && !q ? button('上传', () => state.fileInput?.click(), blocked, true) : null,
                m('input[type=file]', { hidden: true, accept: uploadAccept,
                  oncreate: vnode => { state.fileInput = vnode.dom; }, onchange: upload }),
              ]),
              m('span.sr-only[role=status]', state.busy ? '正在处理…' : ''),
              uploadOutsideList ? m('.ExtAttachments-duplicate', [
                m('span', tree.path(uploaded.folderId) + nameOf(uploaded)),
                m(Link, { href: pageUrl({ kind: uploaded.kind, folderId: uploaded.folderId }) }, '查看' + kinds[uploaded.kind].label),
                uploaded.reused && otherFolder && !trash && !q
                  ? button('移到当前文件夹', () => edit('file', uploaded, folderId), treeBlocked) : null,
              ]) : null,
              rows.length ? m('ul.ExtAttachments-files', rows) : (!list.busy && !list.failure && !library.treeLoading
                ? m('p', q ? '没有匹配的文件。' : trash ? '回收站是空的。' : '这个文件夹是空的。') : null),
              pageControls(list, () => requestList(state, state.filters, list.nextCursor, !!list.failure), state.busy),
            ]),
          ]),
        ]);
      },
    };

    class AttachmentsPage extends Page {
      oninit(vnode) {
        super.oninit(vnode);
        app.setTitle('我的附件');
        this.syncViewer();
      }

      onbeforeupdate(vnode) {
        this.syncViewer();
        return super.onbeforeupdate?.(vnode);
      }

      syncViewer() {
        const actor = app.session.user?.id();
        if (this.library && this.actor === actor) return;
        this.actor = actor;
        const library = this.library = {};
        this.expanded = new Set([ROOT]);
        if (actor) {
          loadTree(library);
          app.extMusicTracks?.folderPlaylists().then(playlists => {
            if (this.library === library) {
              library.playlists = playlists;
              m.redraw();
            }
          }, () => {});
        }
      }

      view() {
        const requestedKind = m.route.param('kind');
        const kind = Object.hasOwn(kinds, requestedKind) ? requestedKind : 'all';
        const trash = m.route.param('state') === 'trash';
        const requestedFolder = m.route.param('folderId');
        const folderId = /^[1-9][0-9]{0,18}$/.test(requestedFolder ?? '') ? requestedFolder : ROOT;
        const q = String(m.route.param('q') ?? '').trim().slice(0, 255);
        return m('.ExtAttachments-page.ExtPage.container', [
          m('header.ExtPage-heading', m('h1', trash ? '回收站' : '我的附件')),
          app.session.user ? [
            m(Manager, { key: this.actor, kind, trash, folderId, q, library: this.library, expanded: this.expanded }),
          ] : m('p', '登录后可管理自己的附件。'),
        ]);
      }
    }

    app.extAttachments = { suggestPath, async folderChoices() { return destinations(await readTree()).slice(1); } };
    class AttachmentsResolver extends DefaultResolver {
      makeKey() { return this.routeName; }
    }
    app.routes['ext.attachments'] = { path: '/attachments', component: AttachmentsPage, resolverClass: AttachmentsResolver };
  });
})();

module.exports = {};
