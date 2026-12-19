(() => {
  'use strict';

  const { register, registerReferenceContext, request } = window.ExtEditorCompletion;
  window.ExtMusicReference = (kind, id, title) => {
    const safeTitle = title.replaceAll('[', '［').replaceAll(']', '］').replaceAll('\x60', '｀').replace(/[\r\n]+/g, ' ').trim();
    // The formatter's label length includes UTF-16 units in the browser preview.
    const label = safeTitle.slice(0, 160).replace(/[\uD800-\uDBFF]$/u, '') || id;
    return '[[music:' + kind + ':' + id + '|' + label + ']]';
  };

  for (const [kind, label, menu] of [
    ['track', '曲目', { label: '单曲', icon: 'fas fa-music', order: 20 }],
    ['playlist', '歌单', { label: '歌单', icon: 'fas fa-list', order: 10 }],
  ]) {
    const prefix = 'music:' + kind + ':';
    const isPath = query => kind === 'track' && query.startsWith('/');
    const source = {
      className: 'ExtMusic-suggestions', available: () => !!app.session.user, label: label + '搜索',
      menu,
      hint: kind === 'track' ? '输入曲名、艺人、文件名或 /附件路径' : '输入歌单标题',
      empty: '没有匹配的' + label,
      query: value => isPath(value) ? value : value.length <= 200 ? value.trim() : null,
      emptyOptions: kind !== 'track' ? undefined : () => [{
        key: 'owned-audio', label: '选择或上传音频', detail: '也可输入曲名或 /路径',
        open: context => window.ExtAttachmentEditor.openAttachment(context, 'audio'),
      }],
      async search(query, signal, composer) {
        if (isPath(query)) return window.ExtAttachmentEditor.suggestPath(query, 'audio', prefix, signal);
        const params = new URLSearchParams({ kind, q: query });
        if (kind === 'playlist' && composer?.extTemplateType) params.set('scope', 'public');
        const { data } = await request('/music/suggestions?' + params, { signal });
        return data.map(item => ({ key: item.id, label: item.title, detail: item.artist || label,
          text: window.ExtMusicReference(kind, item.id, item.title) }));
      },
    };
    register(prefix, source);
    if (kind === 'track') {
      registerReferenceContext((mark, composer, _text, parser) => {
        if (!source.available() || !window.ExtMusicTracklist?.isTrackRow(mark, composer, parser)) return null;
        const explicit = mark.head.toLowerCase().startsWith(prefix);
        const query = source.query(mark.label ?? (explicit ? mark.head.slice(prefix.length) : mark.head));
        return query === null ? null : { source, query, context: 'music-tracklist' };
      });
    }
  }
})();

module.exports = {};
