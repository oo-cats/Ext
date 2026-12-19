(() => {
  'use strict';

  const types = () => app.forum.attribute('extDocumentBlocks') ?? {};
  const labels = { label: '内容块', empty: '没有匹配的内容块', className: 'ExtEditorCompletion-components' };
  const heading = /^ {0,3}#{1,6}[ \t]+(.+?)[ \t]+\{#([a-zA-Z][a-zA-Z0-9_-]{0,79})\}[ \t]*#*[ \t]*$/;
  const opening = /^ {0,3}:::[ \t]+([a-z][a-z0-9_-]{0,31})(?:[ \t]+\[([^\[\]\r\n]{1,160})\])?(?:[ \t]+\{#([a-zA-Z][a-zA-Z0-9_-]{0,79})\})?[ \t]*$/;

  function insertAnchor(position, key, { start, end }) {
    const anchor = ' {#' + key + '}';
    const ref = '[[#' + key + ']]';
    return {
      changes: [{ from: position, insert: anchor }, { from: start, to: end, insert: ref }],
      selection: { anchor: start + ref.length + (position < start ? anchor.length : 0) },
      scrollIntoView: true,
    };
  }

  const outlines = new WeakMap();
  // Hold line records, not absolute positions. A prose edit above a heading just moves its line.
  function structure(composer, parser) {
    const blocks = types();
    const wiki = window.ExtDocumentTypes?.forComposer(composer)?.typeKey === 'wiki';
    const body = wiki ? window.ExtWikiBodyStart?.(parser.value) ?? 0 : 0;
    const lines = parser.positions();
    const cached = outlines.get(parser);
    if (cached?.lines === lines && cached.body === body) return cached;
    const entries = [], headings = [], issues = [];
    const definitions = new Map();
    const add = entry => {
      entries.push(entry);
      if (!entry.anchor) return;
      const rows = definitions.get(entry.anchor) ?? [];
      if (rows.length) issues.push({ line: entry.line, label: '重复锚点 #' + entry.anchor });
      rows.push(entry);
      definitions.set(entry.anchor, rows);
    };
    let block;
    for (const record of lines) {
      const { start } = record;
      if (start < body) continue;
      const newline = parser.value.indexOf('\n', start);
      const line = parser.value.slice(start, newline < 0 ? undefined : newline);
      if (line.trimStart().startsWith('#')) {
        const plain = /^ {0,3}(#{1,6})[ \t]+(.+?)(?:[ \t]+#+)?[ \t]*$/.exec(line);
        if (!plain || !plain[2].trim()) continue;
        const named = heading.exec(line);
        const entry = { line: record, anchor: named?.[2], label: (named?.[1] ?? plain[2]).trim(), depth: plain[1].length,
          offset: named ? line.lastIndexOf('{#') + 2 : line.trimEnd().replace(/[ \t]+#+$/, '').length };
        headings.push(entry);
        if (named || !/\{#[^}]*\}/.test(line)) add(entry);
      } else {
        const match = opening.exec(line);
        if (match && Object.hasOwn(blocks, match[1])) {
          if (block) issues.push({ line: block.line, label: '内容块可能缺少结束行 :::' });
          block = { line: record, anchor: match[3], label: match[2] ?? blocks[match[1]], offset: line.lastIndexOf('{#') + 2 };
        } else if (block && /^ {0,3}:::[ \t]*$/.test(line)) {
          if (block.anchor) add(block);
          block = null;
        }
      }
    }
    if (block) issues.push({ line: block.line, label: '内容块可能缺少结束行 :::' });
    const index = { body, lines, entries, headings, issues, definitions };
    outlines.set(parser, index);
    return index;
  }

  const localLink = /\[\[#([a-zA-Z][a-zA-Z0-9_-]{0,79})(?:\|[^\[\]|\r\n]{1,160})?\]\]/gu;
  const linkAt = new RegExp(localLink.source, 'uy');

  function anchorAt(composer, parser, left, right) {
    const line = parser.lines[parser.lineAt(left)];
    const text = parser.value.slice(line.start, parser.lineEnd(parser.lineAt(left)));
    if (right > line.start + text.length || left < parser.bodyStart) return;
    if (text.includes('[[#')) {
      for (const match of text.matchAll(localLink)) {
        const start = line.start + match.index;
        if (start <= left && right <= start + match[0].length && parser.canStartReference(start)) return match[1];
      }
    }
    if (!text.includes('{#')) return;
    const key = heading.exec(text)?.[2] ?? opening.exec(text)?.[3];
    if (key && structure(composer, parser).definitions.get(key)?.some(entry => entry.line === line)) return key;
  }

  // Scan references only for an explicit lookup. Keep aliases, external links and examples untouched.
  function occurrences(composer, parser, key) {
    const { definitions, body } = structure(composer, parser);
    const named = definitions.get(key) ?? [];
    const results = named.map(({ line, offset, label }) => ({ start: line.start + offset, label, definition: true }));
    for (const [index, line] of parser.lines.entries()) {
      const start = line.start;
      if (start < body || line.state.fence) continue;
      const text = parser.value.slice(start, parser.lineEnd(index));
      if (!text.includes('[[#')) continue;
      parser.visitReferences(line, text, offset => {
        linkAt.lastIndex = offset;
        const match = linkAt.exec(text);
        if (!match || match[1] !== key) return;
        const label = text.slice(Math.max(0, match.index - 24), match.index + match[0].length + 24);
        results.push({ start: start + match.index + 3, label });
      });
    }
    return { definitions, results, unique: named.length === 1 };
  }

  function localOptions(composer, query, parser, mark) {
    const { entries, definitions } = structure(composer, parser);
    const options = [];
    const seen = new Set();
    let serial = 1;
    for (const { anchor: key, label, line, offset } of entries) {
      if (!((key ?? '') + ' ' + label).toLowerCase().includes(query)) continue;
      if (key) {
        if (seen.has(key)) continue;
        seen.add(key);
        options.push({ key, label, detail: '#' + key, text: '[[#' + key + ']]' });
      } else {
        if (parser.lines[parser.lineAt(mark.start)] === line) continue;
        const position = line.start + offset;
        while (definitions.has('section-' + serial)) serial++;
        const id = 'section-' + serial++;
        options.push({ key: id, label, detail: '添加 #' + id, edit: m => insertAnchor(position, id, m) });
      }
      if (options.length === 30) break;
    }
    return options;
  }

  window.ExtEditorCompletion.register('#', {
    className: 'ExtDoc-completion', label: '本篇位置',
    menu: { label: '本篇位置', detail: '[[#…]]', icon: 'fas fa-bookmark', order: 15 },
    hint: '输入标题或位置名称',
    empty: '没有匹配的位置',
    query: value => value.length <= 160 ? value.toLocaleLowerCase() : null,
    localOptions,
  });

  window.ExtEditorCompletion.registerMatcher('document-block', ({ head, start }, composer, text, parser) => {
    if (window.ExtDocumentTypes?.forComposer(composer)?.typeKey === 'wiki' && window.ExtWikiMetadataAt?.(parser, start)) return null;
    // A closing delimiter should never turn Enter into an insertion.
    if (!head) {
      for (let i = parser.lineAt(start) - 1; i >= 0; i--) {
        if (parser.lines[i].state.fence) continue;
        const previous = text.slice(parser.lines[i].start, parser.lineEnd(i));
        if (/^ {0,3}:::[ \t]*$/.test(previous)) break;
        if (opening.test(previous)) return null;
      }
    }
    const options = [];
    for (const [key, label] of Object.entries(types())) {
      if (!key.startsWith(head.toLowerCase()) && !label.includes(head)) continue;
      const start = '::: ' + key;
      options.push({ key, label, detail: start + ' [标题] {#name}', text: start + '\n\n:::', caretOffset: start.length + 1 });
    }
    return { source: labels, query: head, options };
  });

  function group(root, record, namespace) {
    const definitions = types();
    let start;
    for (const node of root.querySelectorAll(':scope > .ExtDoc-start, :scope > .ExtDoc-end')) {
      if (node.classList.contains('ExtDoc-start')) {
        start = node;
        continue;
      }
      if (!start) continue;
      const { kind, title, anchor } = start.dataset;
      if (!Object.hasOwn(definitions, kind)) {
        start = null;
        continue;
      }
      const box = document.createElement('div');
      box.className = 'ExtDoc-block';
      box.dataset.kind = kind;
      if (title?.trim()) box.dataset.title = title.trim();
      if (anchor) box.dataset.extAnchor = anchor;
      const label = document.createElement('div');
      label.className = 'ExtDoc-label';
      const name = document.createElement('strong');
      name.textContent = definitions[kind];
      label.append(name, title?.trim() ? '　' + title.trim() : '');
      box.append(label);
      while (start.nextSibling && start.nextSibling !== node) box.append(start.nextSibling);
      start.replaceWith(box);
      node.remove();
      start = null;
    }

    for (const box of root.querySelectorAll('.ExtDoc-block[data-ext-anchor]')) {
      const key = box.dataset.extAnchor;
      if (record.targets.has(key)) continue;
      box.id = 'ext-block-' + namespace + '-' + key;
      box.tabIndex = -1;
      record.targets.set(key, box);
    }
  }

  // Export plain BibTeX. User strings are data, never TeX commands.
  function bibtex({ title, book, version, number, entry, anchor, url, authors = [], date }) {
    const escape = raw => String(raw ?? '').replace(/\s+/gu, ' ').trim()
      .replace(/[\\{}%#&_$^~]/g, char => {
        if (char === '\\') return '\\textbackslash{}';
        if (char === '^') return '\\textasciicircum{}';
        if (char === '~') return '\\textasciitilde{}';
        return '\\' + char;
      });
    const key = ['ext', entry, version, anchor].filter(Boolean).map(v => String(v).replace(/[^A-Za-z0-9_-]/g, '')).join('-');
    const fields = { title: escape(title || book) };
    const names = authors.map(escape).filter(Boolean);
    if (names.length) fields.author = names.map(name => '{' + name + '}').join(' and ');
    const year = /^(\d{4})\b/.exec(date ?? '')?.[1];
    if (year) fields.year = year;
    const note = [book !== title && book, number && '第 ' + number + ' 版'].filter(Boolean);
    if (note.length) fields.note = escape(note.join(' · '));
    // Fixed edition routes are HTTP(S). Keep URI fragments intact so links can be followed.
    if (/^https?:\/\/[^\\{}\s]+$/i.test(url)) fields.url = url;
    const entries = Object.entries(fields).map(([key, value]) => '  ' + key + ' = {' + value + '}');
    return '@misc{' + key + ',\n' + entries.join(',\n') + '\n}\n';
  }

  window.ExtDocumentBlocks = function (root, record, namespace, jump) {
    group(root, record, namespace);
    for (const link of root.querySelectorAll('.ExtDoc-reference')) {
      const { anchor, label } = link.dataset;
      const dest = record.targets.get(anchor) ??
        (/^p-[a-f0-9]{16}$/.test(anchor) ? root.querySelector('#' + anchor) : null);
      if (!dest) {
        link.textContent = (label || '#' + anchor) + '〔未找到此处〕';
        continue;
      }
      const a = document.createElement('a');
      a.href = record.permalink + '#' + anchor;
      a.textContent = label || dest.dataset.title || dest.querySelector('.ExtDoc-label')?.textContent || dest.textContent.trim().slice(0, 80);
      a.onclick = event => {
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        jump(dest, a.href);
      };
      link.replaceChildren(a);
    }
    record.first = root.firstChild;
  };
  window.ExtDocumentBlocks.bibtex = bibtex;
  window.ExtDocumentBlocks.structure = structure;
  window.ExtDocumentBlocks.anchorAt = anchorAt;
  window.ExtDocumentBlocks.occurrences = occurrences;
})();

module.exports = {};
