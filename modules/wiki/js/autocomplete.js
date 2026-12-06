(() => {
  'use strict';

  const { register, registerReferenceContext, request } = window.ExtEditorCompletion;
  function placeCard(card, match, parser) {
    const { value, lines } = parser;
    const line = parser.lineAt(match.start);
    const lineText = index => lines[index] ? value.slice(lines[index].start, parser.lineEnd(index)) : '';
    const start = lines[line].start;
    const end = parser.lineEnd(line);
    const emptyLine = !value.slice(start, match.start).trim() && !value.slice(match.end, end).trim();
    const before = !!lineText(line - 1).trim();
    const after = !!lineText(line + 1).trim();

    if (emptyLine && !(before && after)) {
      return { start, end, text: (before ? '\n' : '') + card + (after ? '\n' : '') };
    }

    let last = line;
    // Preserve the rest of this paragraph; a following fence belongs to a different block.
    while (lineText(last + 1).trim() && !lines[last + 2]?.state.fence) last++;
    const blockEnd = parser.lineEnd(last);
    const remaining = value.slice(emptyLine ? lines[line + 1].start : match.end, blockEnd);
    return {
      start: emptyLine ? start : match.start,
      end: blockEnd,
      text: remaining + '\n\n' + card + (lineText(last + 1).trim() ? '\n' : ''),
    };
  }

  const wikiSource = card => ({
    className: 'ExtWiki-suggestions',
    label: card ? 'Wiki 卡片搜索' : 'Wiki 链接搜索',
    menu: card ? { label: 'Wiki 卡片', detail: '独立段落', order: 49 } : { label: 'Wiki 链接', detail: '正文链接', order: 50 },
    hint: '输入 Wiki 条目名称或别名',
    empty: '没有找到条目',
    query: value => value.length > 200 || /\||(?:^|\s)@\S*$/.test(value) ? null : value.trim(),
    replacement: card ? placeCard : undefined,
    async search(query, signal, composer) {
      const params = new URLSearchParams({ q: query });
      if (composer?.extTemplateType) params.set('scope', 'public');
      const { data } = await request('/wiki/suggestions?' + params, { signal });
      return data.map(item => {
        const title = item.title.replaceAll('[', '［').replaceAll(']', '］').replaceAll('|', '｜')
          .replaceAll('\x60', '｀').replace(/[\r\n]+/g, ' ').trim();
        const label = title.slice(0, 160).replace(/[\uD800-\uDBFF]$/u, '') || `Wiki ${item.id}`;
        const category = item.category?.name ?? 'Wiki';
        return { key: item.id, label: item.title, detail: `${category} · #${item.id}`,
          text: `[[wiki:${item.id}|${label}${card ? '|card' : ''}]]` };
      });
    },
  });
  const imageSource = {
    className: 'ExtAttachments-suggestions',
    label: 'Wiki 主图',
    empty: '没有匹配的图片或文件夹',
    async search(path, signal) {
      const { data } = await request('/attachments/paths', { method: 'POST', body: { path, kind: 'image' }, signal });
      return data.map(item => {
        const folder = item.type === 'folder';
        return { key: item.type + ':' + item.id, label: item.name, title: item.path,
          detail: folder ? '文件夹' : '用作条目主图', continue: folder,
          text: folder ? '[[image:' + item.path : JSON.stringify('attachment:' + item.id) };
      });
    },
  };
  function imageField(mark, composer, text) {
    if (!app.session.user || window.ExtDocumentTypes.forComposer(composer)?.editorKey !== 'wiki') return false;
    const opening = /^---[ \t]*\r?\n/.exec(text);
    if (!opening || mark.start < opening[0].length) return false;
    const lineStart = text.lastIndexOf('\n', mark.start - 1) + 1;
    return /^image:[ \t]*$/.test(text.slice(lineStart, mark.start))
      && !/^---[ \t]*\r?$/m.test(text.slice(opening[0].length, lineStart));
  }
  window.ExtWikiImageField = imageField;
  registerReferenceContext((mark, composer, text) => {
    if (!mark.head.toLowerCase().startsWith('image:/') || !imageField(mark, composer, text)) return null;
    return { source: imageSource, query: mark.head.slice('image:'.length), context: 'wiki-image' };
  });

  const inline = wikiSource(false);
  register('', inline);
  register('wiki:', inline);
  register('wiki-card:', wikiSource(true));
})();

module.exports = {};
