(() => {
  'use strict';

  const kinds = {
    image: { label: '图片', path: 'images', icon: 'far fa-image', accept: 'image/jpeg,image/png,image/gif,image/webp,.jpg,.jpeg,.png,.gif,.webp' },
    audio: { label: '音频', path: 'audio', icon: 'fas fa-headphones', accept: 'audio/mpeg,audio/mp4,audio/x-m4a,audio/ogg,audio/flac,audio/x-flac,audio/wav,audio/x-wav,.m4a,.mp3,.ogg,.flac,.wav' },
    document: { label: '文档', path: 'documents', icon: 'fas fa-file-alt', accept: '.pdf,.txt,application/pdf,text/plain' },
  };
  const { register, registerInsertAction, request } = window.ExtEditorCompletion;
  const nameOf = file => file.name || file.filename || kinds[file.kind].label + '附件 ' + file.id.slice(0, 8);
  const fileReference = file => (file.kind === 'image' ? '!' : '') + '['
    + nameOf(file).replace(/[\\[\]<>*_~!]/g, '\\$&') + '](attachment:' + file.id + ')';
  const reference = file => file.kind === 'audio'
    ? window.ExtMusicReference('track', file.id, file.trackTitle ?? nameOf(file)) : fileReference(file);
  const previewImages = new WeakSet();
  document.addEventListener('ext:render-content', ({ detail: { root, preview } }) => {
    if (!preview) return;
    const prefix = app.forum.attribute('apiUrl') + '/ext/attachments/images/';
    for (const img of root.querySelectorAll('img[src]')) {
      if (!img.src.startsWith(prefix) || previewImages.has(img)) continue;
      previewImages.add(img);
      const fail = () => {
        if (!img.isConnected || !img.src.startsWith(prefix)) return;
        img.alt = '图片无法加载' + (img.alt ? ' · ' + img.alt : '');
        img.title = '请检查图片是否存在以及访问权限。';
      };
      if (img.complete && !img.naturalWidth) fail();
      else img.addEventListener('error', fail, { once: true });
    }
  });

  const templateNotice = '保存模板后，使用这份模板的新帖可引用所选附件。';

  async function suggestPath(path, kind, prefix, signal) {
    const { data } = await request('/attachments/paths', { method: 'POST', body: { path, kind }, signal });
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
  registerPathSource('image:', 'image', { label: '图片附件', icon: kinds.image.icon, order: 40 });
  registerPathSource('file:', 'document', { label: '文档附件', icon: kinds.document.icon, order: 30 });

  function openAttachment({ composer, match, source, insert }, kind) {
    const wikiImage = window.ExtWikiImageField?.(match, composer, source);
    window.ExtAttachmentEditor.pick({
      kind: wikiImage ? 'image' : kind,
      template: !!composer?.extTemplateType,
      onpick: file => insert(wikiImage ? JSON.stringify('attachment:' + file.id) : reference(file)),
    });
  }

  function upload(file, kind, signal, folder = null) {
    const data = new FormData();
    data.append(kind, file);
    return app.request({
      url: app.forum.attribute('apiUrl') + '/ext/attachments/' + kinds[kind].path + (folder ? '?folderId=' + folder : ''),
      method: 'POST', body: data, background: true, errorHandler() {},
      config(xhr) {
        if (signal) signal.addEventListener('abort', () => xhr.abort(), { once: true });
        return xhr;
      },
    });
  }

  function uploadMessage(error) {
    const detail = error.response?.errors?.[0];
    if (detail?.code === 'attachment_quota_exceeded') {
      const format = kinds[detail.meta?.kind];
      return format ? format.label + '附件空间不足。' : '个人附件总空间不足。';
    }
    const status = Number(error.status ?? detail?.status);
    if (status === 401 || status === 403) return '当前账号无法上传这种附件。';
    if (status === 413) return '文件超过上传上限。';
    if (status === 422 && detail?.detail) return detail.detail;
    return '上传失败，请检查网络或文件格式后重试。';
  }

  window.ExtAttachmentEditor = { kinds, nameOf, fileReference, suggestPath, openAttachment, templateNotice, upload, uploadMessage };
  registerInsertAction('owned-attachment', {
    label: '选择附件', detail: '我的附件或上传', icon: 'fas fa-paperclip', order: 45,
    available: composer => !!app.session.user && !!composer,
    open: context => openAttachment(context),
  });
})();

module.exports = {};
