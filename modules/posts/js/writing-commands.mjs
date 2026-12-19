const inline = { bold: '**', italic: '_', strikethrough: '~~', code: '\x60' };
const block = { header: '### ', quote: '> ', spoiler: '>! ', unordered_list: '- ', ordered_list: '1. ' };
export const formatKeys = [...Object.keys(inline), ...Object.keys(block), 'link', 'image'];

export function format(driver, key) {
  const { doc, selection } = driver.view.state;
  let { from: start, to: end } = selection.main;
  let text = doc.sliceString(start, end);
  const edit = (value, offset = 0, length = value.length) => {
    const first = start + offset;
    driver.replace({ start, end, text: value, selection: [first, first + length] });
    driver.focus();
  };
  if (Object.hasOwn(block, key)) {
    const left = doc.lineAt(start);
    const right = doc.lineAt(end > start && doc.lineAt(end).from === end ? end - 1 : end);
    start = left.from;
    end = right.to;
    const rows = doc.sliceString(start, end).split('\n');
    const marker = block[key];
    const remove = rows.every(row => key === 'ordered_list' ? /^\d+[.)] /.test(row) : row.startsWith(marker));
    const result = rows.map((row, i) => {
      if (remove) return key === 'ordered_list' ? row.replace(/^\d+[.)] /, '') : row.slice(marker.length);
      return (key === 'ordered_list' ? (i + 1) + '. ' : marker) + row;
    }).join('\n');
    return selection.main.empty ? edit(result, Math.max(0, selection.main.head - start + result.length - (end - start)), 0) : edit(result);
  }
  if (key === 'link' || key === 'image') {
    const open = key === 'link' ? '[' : '![';
    if (/^https?:\/\/\S+$/.test(text)) return edit(open + '](' + text + ')', open.length, 0);
    const prefix = open + text + '](';
    return edit(prefix + 'https://)', text ? prefix.length : open.length, text ? 8 : 0);
  }
  const token = inline[key];
  if (!token) return;
  if (text.trim()) {
    start += text.length - text.trimStart().length;
    end -= text.length - text.trimEnd().length;
    text = text.trim();
  }
  const multi = key === 'code' && text.includes('\n');
  const left = multi ? '\x60\x60\x60\n' : token;
  const right = multi ? '\n\x60\x60\x60' : token;
  if (start >= left.length && doc.sliceString(start - left.length, start) === left && doc.sliceString(end, end + right.length) === right) {
    start -= left.length;
    end += right.length;
    return edit(text);
  }
  if (text.length >= left.length + right.length && text.startsWith(left) && text.endsWith(right)) {
    return edit(text.slice(left.length, -right.length));
  }
  edit(left + text + right, left.length, text.length);
}

// Retain the forum's numbered-list punctuation and spacing, including when highlighters are loading.
export function continueList(driver) {
  const { doc, selection } = driver.view.state;
  if (!selection.main.empty) return false;
  const end = selection.main.head;
  const line = doc.lineAt(end);
  const match = /^(\s*)(?:(\d+)([.)])|([-*+]))([ \t]+)(.*)$/.exec(line.text.slice(0, end - line.from));
  if (!match || driver.parser.lines[line.number - 1].state.fence) return false;
  const [, indent, number, punct, bullet, space, body] = match;
  const marker = number ? String(Number(number) + 1) + punct : bullet;
  return body.trim() ? driver.replace({ start: end, end, text: '\n' + indent + marker + space })
    : driver.replace({ start: line.from, end, text: '' });
}
