(() => {
  'use strict';

  const { register, registerFieldMatcher, request } = window.ExtEditorCompletion;

  window.ExtWikiComponentLabels = {
    infobox: '资料卡', cover: '主图', tags: '标签', related: '关联条目', backlinks: '反向链接',
    ratings: '评分统计', collection: '个人收藏',
    'collection|mode=watch': '收藏与观看状态', 'collection|mode=play': '收藏与游玩状态',
    'infobox|image=off': '资料卡（隐藏主图）', 'infobox|image=on': '资料卡（显示主图）',
  };

  function linkLabel(title, id) {
    const label = title.replaceAll('[', '［').replaceAll(']', '］').replaceAll('|', '｜')
      .replaceAll('\x60', '｀').replace(/[\r\n]+/g, ' ').trim();
    return label.slice(0, 160).replace(/[\uD800-\uDBFF]$/u, '') || 'Wiki ' + id;
  }

  async function entries(query, signal, composer) {
    const params = new URLSearchParams({ q: query });
    if (composer?.extTemplateType) params.set('scope', 'public');
    const { data } = await request('/wiki/suggestions?' + params, { signal });
    return data.map(item => ({ key: item.id, label: item.title, detail: (item.category?.name ?? 'Wiki') + ' · #' + item.id }));
  }

  const wikiSource = card => ({
    className: 'ExtWiki-suggestions',
    label: card ? 'Wiki 卡片搜索' : 'Wiki 链接搜索',
    available: (_, mark) => mark.label === null,
    menu: card ? { label: 'Wiki 卡片', detail: '独立段落', icon: 'far fa-id-card', order: 49 }
      : { label: 'Wiki 链接', detail: '行内引用', icon: 'fas fa-link', order: 50 },
    hint: '输入条目名称或别名。名称后加 # 可选择小节',
    empty: '没有匹配的条目或小节',
    query: value => value.length > 200 || /\||(?:^|\s)@\S*$/.test(value) ? null : value.trim(),
    replacement(text, match, parser) {
      const old = parser.value.slice(match.start, match.end);
      const alias = old.match(/(\|[^\[\]\n]+)\]\]$/u);
      if (alias && text.endsWith(']]')) {
        const target = text.slice(0, -2).split('|')[0];
        return { start: match.start, end: match.end, text: target + alias[1] + ']]' };
      }
      return card && text.endsWith(']]') ? parser.placeBlock(text, match) : null;
    },
    async search(query, signal, composer) {
      const section = /^([1-9]\d*)#(.*)$/.exec(query);
      if (section) {
        const { data } = await request('/wiki/entries/' + section[1] + '/headings' + (composer?.extTemplateType ? '?scope=public' : ''), { signal });
        const needle = section[2].trim().toLocaleLowerCase();
        return data.filter(h => (h.title + ' ' + h.anchor).toLocaleLowerCase().includes(needle)).map(h => ({
          key: h.anchor, label: h.title, detail: '#' + h.anchor,
          text: '[[wiki:' + section[1] + '#' + h.anchor + '|' + linkLabel(h.title, h.anchor) + (card ? '|card' : '') + ']]',
        }));
      }
      const byTitle = /^(.+?)#(.*)$/.exec(query);
      const items = await entries(byTitle ? byTitle[1].trim() : query, signal, composer);
      return items.map(item => byTitle
        ? { ...item, detail: item.detail + ' · 选择小节', continue: true,
            text: '[[' + (card ? 'wiki-card:' : 'wiki:') + item.key + '#' + byTitle[2] }
        : { ...item, text: '[[wiki:' + item.key + (card ? '|card' : '') + ']]' });
    },
  });

  const relatedSource = {
    className: 'ExtWiki-suggestions', label: '关联条目', hint: '输入条目名称或别名', empty: '没有匹配的条目',
    async search(query, signal, composer) {
      const items = await entries(query, signal, composer);
      const self = composer?.fields?.extWikiProposal?.entryId
        ?? composer?.body?.attrs?.post?.discussion()?.id();
      return items.filter(item => String(item.key) !== String(self)).map(item => ({ ...item, text: item.key }));
    },
  };
  const tagSource = {
    className: 'ExtWiki-suggestions', label: 'Wiki 标签', hint: '输入标签名称', empty: '可直接填写新标签',
    async search(query, signal) {
      const { data } = await request('/wiki/tag-suggestions?' + new URLSearchParams({ q: query }), { signal });
      return data.slice(0, 8).map(({ key, label }) => ({ key, label, text: JSON.stringify(label) }));
    },
  };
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

  function bodyStart(value) {
    if (value.doc) {
      if (value.bodyOffset !== undefined) return value.bodyOffset;
      const doc = value.doc;
      if (!value.startsWith('---') || doc.lines < 2 || !/^---[ \t]*$/.test(doc.line(1).text)) return value.bodyOffset = 0;
      for (let n = 2; n <= doc.lines; n++) {
        const line = doc.line(n);
        if (/^---[ \t]*$/.test(line.text)) return value.bodyOffset = Math.min(doc.length, line.to + 1);
      }
      return value.bodyOffset = doc.length + 1;
    }
    const opening = /^---[ \t]*\r?\n/.exec(value);
    if (!opening) return 0;
    const closing = /^---[ \t]*(?:\r?\n|$)/gm;
    closing.lastIndex = opening[0].length;
    return closing.exec(value) ? closing.lastIndex : value.length + 1;
  }

  window.ExtWikiBodyStart = bodyStart;
  const metadataAt = ({ value }, caret) => caret < bodyStart(value);
  window.ExtWikiMetadataAt = metadataAt;
  window.ExtWikiImageField = (mark, composer, text) => {
    if (!app.session.user || window.ExtDocumentTypes.forComposer(composer)?.typeKey !== 'wiki') return false;
    const lineStart = text.lastIndexOf('\n', mark.start - 1) + 1;
    return /^image:[ \t]*$/.test(text.slice(lineStart, mark.start)) && metadataAt({ value: text }, mark.start);
  };

  // Match only the scalar being edited. Quoted commas in earlier list items belong to their value.
  function listItem(parser, line, before) {
    const flow = /^(relatedIds|tags):[ \t]*\[[ \t]*/.exec(before);
    if (flow) {
      const sibling = /(?:"(?:[^"\\]|\\.)*"[ \t]*|'(?:[^']|'')*'[ \t]*|[^,'"\[\]#]+),[ \t]*/y;
      let offset = flow[0].length;
      sibling.lastIndex = offset;
      while (sibling.exec(before)) offset = sibling.lastIndex;
      return { key: flow[1], offset, flow: true };
    }
    const dash = /^ +-[ \t]+/.exec(before);
    if (!dash) return null;
    for (let previous = line - 1; previous > 0; previous--) {
      const text = parser.value.slice(parser.lines[previous].start, parser.lineEnd(previous));
      if (/^ +-[ \t]/.test(text)) continue;
      const field = /^(relatedIds|tags):[ \t]*$/.exec(text);
      return field && { key: field[1], offset: dash[0].length, flow: false };
    }
    return null;
  }

  const fieldSource = { className: 'ExtWiki-suggestions', label: '资料字段' };
  const fields = {
    summary: { title: '简介' }, aliases: { title: '别名', type: 'array' },
    tags: { title: '标签', type: 'array' }, relatedIds: { title: '关联条目', type: 'array' },
    image: { title: '主图' }, extra: { title: '扩展资料', type: 'object' },
  };

  function fieldNames(composer, parser, line, before, caret, explicit) {
    const match = /^( *)([\p{L}\d_]*)$/u.exec(before);
    if (!match || (!match[2] && !explicit) || parser.lineEnd(line) !== caret) return null;
    const [, indent, name] = match;
    const query = name.toLowerCase();
    let properties = fields;
    let first = 1;
    if (indent) {
      let parent = line - 1;
      for (; parent > 0; parent--) {
        const text = parser.value.slice(parser.lines[parent].start, parser.lineEnd(parent));
        if (!/^\s*(?:#|$)/.test(text) && !text.startsWith(' ')) break;
      }
      if (parent < 1 || !/^extra:\s*(?:#.*)?$/.test(parser.value.slice(parser.lines[parent].start, parser.lineEnd(parent)))) return null;
      properties = window.ExtDocumentTypes.forComposer(composer)?.fieldSchema?.properties ?? {};
      first = parent + 1;
    }
    const used = new Set();
    for (let i = first; i < parser.lines.length; i++) {
      const text = parser.value.slice(parser.lines[i].start, parser.lineEnd(i));
      if (/^---\s*$/.test(text) || (indent && /^[^\s#]/.test(text))) break;
      if (i !== line && text.startsWith(indent) && text.includes(':')) used.add(text.slice(indent.length).split(':', 1)[0]);
    }
    const options = [];
    for (const [key, definition] of Object.entries(properties)) {
      const label = definition.title || key;
      if (used.has(key) || (!key.toLowerCase().startsWith(query) && !label.includes(query))) continue;
      const date = ['date', 'month-day-or-date'].includes(definition.format);
      const value = date ? ' ""' : definition.type === 'array' ? '\n' + indent + '  - '
        : definition.type === 'object' ? '\n  ' : ' ';
      const text = key + ':' + value;
      options.push({ key, label, detail: key, text, caretOffset: text.length - Number(date) });
    }
    if (!options.length) return null;
    return { kind: 'field', source: fieldSource, query, start: caret - name.length, caret, end: caret, options };
  }

  registerFieldMatcher('wiki', (caret, composer, parser, explicit) => {
    if (!app.session.user || !parser.value.startsWith('---') || window.ExtDocumentTypes.forComposer(composer)?.typeKey !== 'wiki') return null;
    const line = parser.lineAt(caret);
    const from = parser.lines[line].start;
    const before = parser.value.slice(from, caret);
    const image = /^image:[ \t]*/.exec(before);
    const item = image ? null : listItem(parser, line, before);
    if (!metadataAt(parser, caret)) return null;
    if (!image && !item) return fieldNames(composer, parser, line, before, caret, explicit);
    const start = from + (image ? image[0].length : item.offset);
    const prefix = parser.value.slice(start, caret);
    const after = parser.value.slice(caret, parser.lineEnd(line));
    const range = { kind: 'field', start, caret, end: caret };
    if (image) {
      const path = /^(?:\[\[(?:image:)?)?(\/.*)$/i.exec(prefix);
      const close = prefix.startsWith('[[') ? after.indexOf(']]') : -1;
      const suffix = close < 0 ? 0 : close + 2;
      if ((path || /^\[\[image:$/i.test(prefix)) && !prefix.endsWith(']]') && /^[ \t]*(?:#|$)/.test(after.slice(suffix))) {
        return { ...range, end: caret + suffix, source: imageSource, query: path?.[1] ?? '/', context: 'wiki-image' };
      }
      const value = (prefix + after).trimEnd();
      const replaceable = /^(?:null|~|""|''|["']?attachment:[a-f0-9]{32}["']?)?$/.test(value);
      if (value !== '[[' && !(explicit && replaceable)) return null;
      return { ...range, end: start + value.length, source: imageSource, query: '', context: 'wiki-image', options: [
        { key: 'image', label: '查找图片', detail: '按附件路径', text: '[[image:/', continue: true },
        { key: 'choose', label: '选择附件', detail: '我的图片或上传', open: context => window.ExtAttachmentEditor.openAttachment(context, 'image') },
      ] };
    }
    const related = item.key === 'relatedIds';
    const boundary = item.flow ? /^[ \t]*(?:[,\]]|$)/ : /^[ \t]*(?:#|$)/;
    // In relatedIds: [[name]], the outer brackets are also the YAML list delimiters.
    const marker = related && /^(\[{1,2})(?:wiki:)?(.*)$/i.exec(prefix);
    const suffix = marker && after.startsWith(']]') ? marker[1].length : 0;
    if (!boundary.test(after.slice(suffix))) return null;
    const query = (marker ? marker[2] : prefix).trim();
    if ((!query && !explicit && !marker) || query.length > (related ? 200 : 80) || /[\[\]"'#,]/.test(query) || (related && /^\d+$/.test(query))) return null;
    return { ...range, end: caret + suffix, source: related ? relatedSource : tagSource, query, context: item.key };
  });

  const inline = wikiSource(false);
  register('', inline);
  register('wiki:', inline);
  register('wiki-card:', wikiSource(true));
})();

module.exports = {};
