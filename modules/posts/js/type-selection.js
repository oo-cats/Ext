(() => {
  'use strict';

  // Keep all offsets in the composer's UTF-16 coordinate space. Only the selected
  // lines are tokenised, once when the menu opens. Preview never writes the source.
  const tokens = /\\.|[\x60]+|\[font=([a-z][a-z0-9_-]*)\]|\[fontsize=(\d+)\]|\[\/(font|fontsize)\]|\[\[|\{\{|\]\(|!\[|https?:\/\/[^\s<>]+|<[^>\n]*>|\{[^}\n]*\}|\[(?:toc\*?|indent)\]|[*_~]+|[\[\]|]|\$+/gi;
  const prefix = /^(?: {0,3}>[ \t]?)*(?: {0,3}(?:#{1,6}|[-+*]|\d{1,9}[.)])[ \t]+|[ \t]*)/;
  const startTag = (name, value) => '[' + name + '=' + value + ']';
  const wrap = ({ font, size }) => [
    (font ? startTag('font', font) : '') + (size ? startTag('fontsize', size) : ''),
    (size ? '[/fontsize]' : '') + (font ? '[/font]' : ''),
  ];
  const same = (a, b) => a.font === b.font && a.size === b.size;

  function closing(text, index, open, close) {
    let depth = 0;
    for (let i = index; i < text.length; i++) {
      if (text[i] === '\\') i++;
      else if (text[i] === open) depth++;
      else if (text[i] === close && !depth--) return i + 1;
    }
    return text.length;
  }

  // Attachment IDs, destinations, code and Markdown punctuation never become text runs.
  function lineRuns(text, offset, options, number) {
    const items = [];
    const parents = [];
    let style = { font: '', size: '' };
    const append = (a, b, literal = false) => {
      if (b > a) items.push({ from: a + offset, to: b + offset, style, literal });
    };
    const unsafe = () => { throw new Error('第 ' + number + ' 行的排版标记不完整，请先核对源码。'); };
    let pos = prefix.exec(text)[0].length;
    append(0, pos, true);
    tokens.lastIndex = pos;
    let match;
    while ((match = tokens.exec(text))) {
      const [token, font, size, end] = match;
      append(pos, match.index);
      if (end) {
        if (style.name !== end.toLowerCase()) unsafe();
        style.end = offset + match.index;
        style.after = offset + tokens.lastIndex;
        style = parents.pop();
      } else if (font || size) {
        if (font && !Object.hasOwn(options.stacks, font) || size && (+size < options.size.min || +size > options.size.max)) unsafe();
        parents.push(style);
        style = { font: font || style.font, size: size || style.size, name: font ? 'font' : 'fontsize',
          before: offset + match.index, start: offset + tokens.lastIndex, outer: parents[1] };
      } else {
        let next = tokens.lastIndex;
        if (token === '[') {
          const labelEnd = text.indexOf('](', next);
          // Keep a Markdown link intact. Styling inside its '[' would produce a Wiki opener.
          if (labelEnd > next && !/[\[\]\\]/.test(text.slice(next, labelEnd))) {
            const end = closing(text, labelEnd + 2, '(', ')');
            items.push({ from: offset + match.index, to: offset + end, style,
              labelStart: offset + next, labelEnd: offset + labelEnd });
            pos = tokens.lastIndex = end;
            continue;
          }
        } else if (token === '![') {
          next = closing(text, next, '[', ']');
          if (text[next] === '(') next = closing(text, next + 1, '(', ')');
        } else if (token === '](') {
          next = closing(text, next, '(', ')');
        } else if (token === '[[' || token === '{{' || token.startsWith('$') || token.startsWith('\x60')) {
          const terminator = token === '[[' ? ']]' : token === '{{' ? '}}' : token;
          const index = text.indexOf(terminator, next);
          if (index !== -1) next = index + terminator.length;
          else if (token === '[[' || token === '{{' || token.startsWith('\x60')) next = text.length;
        }
        append(match.index, next, true);
        tokens.lastIndex = next;
      }
      pos = tokens.lastIndex;
    }
    if (parents.length) unsafe();
    append(pos, text.length);
    return items;
  }

  function edit(source, start, end, text, selection) {
    const old = source.slice(start, end);
    if (old === text) return null;
    let left = 0, right = 0;
    while (old[left] === text[left]) left++;
    while (right < Math.min(old.length, text.length) - left && old.at(-right - 1) === text.at(-right - 1)) right++;
    return { start: start + left, end: end - right, text: text.slice(left, text.length - right), selection };
  }

  function inspect(parser, selection, options, bodyStart = 0, skipLine) {
    const source = parser.value;
    const [a, b] = selection;
    const cursor = a === b;
    const first = parser.lineAt(a), last = parser.lineAt(b);
    const start = parser.lines[first].start, end = parser.lineEnd(last);
    const plain = { font: '', size: '' };
    const rows = [];
    let left = a, right = b;
    for (let i = first; i <= last; i++) {
      const { start: from, state } = parser.lines[i], to = parser.lineEnd(i);
      const line = source.slice(from, to);
      if (from < bodyStart || state.fence || state.ticks || /^(?: {4}|\t| {0,3}(?:\x60{3,}|~{3,}|:::|(?:[-=*][ \t]*){3,}$))/.test(line)
        || (!cursor && (from >= b || to <= a)) || skipLine?.(from, line, parser)) {
        rows.push({ from, to });
        continue;
      }
      const runs = lineRuns(line, from, options, i + 1);
      if (cursor) {
        const current = runs.find(r => !r.literal && r.from <= a && r.to >= a);
        if (current?.style.name) {
          left = current.style.start;
          right = current.style.end;
        } else {
          if (current?.labelStart && a > current.from && a < current.to) break;
          if (!current && (!parser.canStartReference(a) || (a > from && a < to
            && !runs.some(r => r.from === a || r.to === a)))) break;
          return { ...plain, insert: true, sample: '', change(values) {
            const [open, close] = wrap(values);
            const pos = a + open.length;
            return edit(source, a, b, open + close, [pos, pos]);
          } };
        }
      }
      rows.push({ from, to, runs });
    }

    const fonts = new Set(), sizes = new Set();
    let sample = '';
    for (const row of rows) {
      if (!row.runs) continue;
      const before = sample.length;
      for (const r of row.runs) {
        if (r.literal || r.to <= left || r.from >= right) continue;
        if (r.labelStart && (left > r.labelStart || right < r.labelEnd)) continue;
        const text = r.labelStart ? source.slice(r.labelStart, r.labelEnd)
          : source.slice(Math.max(r.from, left), Math.min(r.to, right));
        if (!text.trim()) continue;
        r.selected = true;
        fonts.add(r.style.font);
        sizes.add(r.style.size);
        if (sample.length < 40) {
          if (sample && sample.length === before) sample += ' ';
          for (const char of text) {
            if (sample.length >= 40) break;
            sample += char;
          }
        }
      }
    }
    if (!fonts.size) throw new Error('请选择正文文字。资料、引用目标、组件和代码会保留原样。');
    const value = set => set.size === 1 ? set.values().next().value : null;

    return { font: value(fonts), size: value(sizes), sample: sample.trim(), insert: false, change(values) {
      let result = '', begin, finish, caret;
      for (const row of rows) {
        if (row.from > start) result += '\n';
        const changed = row.runs?.some(r => r.selected && !same(r.style, { ...r.style, ...values }));
        if (!changed) {
          const delta = start + result.length - row.from;
          for (const run of row.runs ?? []) {
            if (!run.selected) continue;
            begin ??= Math.max(left, run.from) + delta;
            finish = Math.min(right, run.to) + delta;
          }
          result += source.slice(row.from, row.to);
          continue;
        }
        // Expand the edit only to enclosing tags and immediately adjacent, identical runs.
        // Unrelated markup on the same line must stay byte-for-byte identical.
        const runs = row.runs;
        const first = runs.findIndex(r => r.selected);
        const last = runs.findLastIndex(r => r.selected);
        const extent = r => r.style.outer ?? r.style;
        let from = extent(runs[first]).before ?? runs[first].from;
        let to = extent(runs[last]).after ?? runs[last].to;
        if (first > 0 && runs[first - 1].to <= from && left <= runs[first].from
          && same(runs[first - 1].style, { ...runs[first].style, ...values })) {
          from = extent(runs[first - 1]).before ?? runs[first - 1].from;
        }
        if (last + 1 < runs.length && runs[last + 1].from >= to && right >= runs[last].to
          && same(runs[last + 1].style, { ...runs[last].style, ...values })) {
          to = extent(runs[last + 1]).after ?? runs[last + 1].to;
        }
        result += source.slice(row.from, from);
        let active = plain;
        const switchTo = style => {
          if (same(style, active)) return;
          if (active.size) result += '[/fontsize]';
          if (active.font !== style.font) {
            if (active.font) result += '[/font]';
            if (style.font) result += startTag('font', style.font);
          }
          if (style.size) result += startTag('fontsize', style.size);
          active = style;
        };
        const emit = (from, to, style, selected = false) => {
          if (from >= to) return;
          switchTo(style);
          if (selected) begin ??= start + result.length;
          if (cursor && from <= a && a <= to) caret = start + result.length + a - from;
          result += source.slice(from, to);
          if (selected) finish = start + result.length;
        };
        for (const r of row.runs) {
          if (r.to <= from || r.from >= to) continue;
          if (!r.selected) {
            emit(r.from, r.to, r.literal ? plain : r.style);
            continue;
          }
          if (r.labelStart) {
            emit(r.from, r.to, { ...r.style, ...values }, true);
            continue;
          }
          emit(r.from, left, r.style);
          emit(Math.max(r.from, left), Math.min(r.to, right), { ...r.style, ...values }, true);
          emit(right, r.to, r.style);
        }
        switchTo(plain);
        result += source.slice(to, row.to);
      }
      return edit(source, start, end, result, cursor ? [caret ?? begin, caret ?? begin] : [begin, finish]);
    } };
  }

  window.ExtTypeSelection = inspect;
})();
module.exports = {};
