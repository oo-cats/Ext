(() => {
  'use strict';

  const maxMarker = 7000;
  const maxOptionTag = 64;
  const imageOptionsLimit = 120;
  const musicOptionsLimit = 64;
  const musicReference = /\[\[music:(?:track:[a-f0-9]{32}|playlist:[1-9][0-9]{0,9})\|[^\[\]\x60\r\n]{1,160}\]\]$/u;
  const musicTracklist = /^[ \t]{0,3}\{\{music\.tracklist\}\}$/;
  const optionTag = /^([a-z][a-z0-9_-]{1,23})(?:=([\p{L}\p{N}_.+-]*))?$/iu;
  const backtick = '\x60';
  // Positive values count the opening backticks. A comment is another
  // multiline literal, ended by --> instead of a matching run.
  const comment = -1;
  const closingSymbols = { '[': ']', '(': ')', '{': '}' };
  const normal = { fence: '', ticks: 0, quote: 0, indent: 0 };
  const sameState = (a, b) => a.fence === b.fence && a.ticks === b.ticks && a.quote === b.quote && a.indent === b.indent;

  function ticksAfter(line, ticks, bracket) {
    for (let i = 0; i < line.length; i++) {
      if (ticks === comment) {
        const end = line.indexOf('-->', i);
        if (end < 0) return comment;
        ticks = 0;
        i = end + 2;
      } else if (!ticks && line[i] === '<' && line.startsWith('<!--', i)) {
        ticks = comment;
        i += 3;
      } else if (!ticks && line[i] === '\\') {
        i++;
      } else if (line[i] === backtick) {
        let end = i + 1;
        while (line[end] === backtick) end++;
        const run = end - i;
        if (!ticks) ticks = run;
        else if (run === ticks) ticks = 0;
        i = end - 1;
      } else if (bracket && !ticks && (line[i] === '[' || line[i] === ']')) {
        i = bracket(line[i], i) ?? i;
      }
    }
    return ticks;
  }

  function markdownLine(line, state) {
    if (state.ticks === comment) {
      return { code: false, ticks: comment, after: { ...normal, ticks: ticksAfter(line, comment) } };
    }
    const quoted = /^(?: {0,3}>[ \t]?)+/.exec(line)?.[0] ?? '';
    const quote = quoted.match(/>/g)?.length ?? 0;
    const content = line.slice(quoted.length);
    const marker = /^ {0,3}(\x60{3,}|~{3,})(.*)$/;
    const inContainer = quote >= state.quote
      && (state.indent === 0 || !content.trim() || content.startsWith(' '.repeat(state.indent)));
    if (state.fence && inContainer) {
      const raw = state.quote ? content : line;
      const closing = (!state.quote || state.quote === quote) && marker.exec(raw.slice(state.indent));
      const closes = closing && closing[1][0] === state.fence[0] && closing[1].length >= state.fence.length && !closing[2].trim();
      return { code: true, after: closes ? normal : state };
    }
    const list = /^ {0,3}(?:[-+*]|[0-9]{1,9}[.)]) {1,4}(?=(?:\x60{3,}|~{3,}))/.exec(content);
    const indent = list?.[0].length ?? 0;
    const fence = marker.exec(content.slice(indent));
    if (fence && (fence[1][0] === '~' || !fence[2].includes(backtick))) {
      return { code: true, after: { fence: fence[1], ticks: 0, quote, indent } };
    }
    if (!content.trim()) return { code: false, after: normal };
    const ticks = !state.fence && state.quote === quote ? state.ticks : 0;
    if (/^( {4}|\t)/.test(content) && !ticks) return { code: true, after: normal };
    return { code: false, ticks, after: { ...normal, quote, ticks: ticksAfter(content, ticks) } };
  }

  function changedRange(before, after, hint) {
    if (hint?.value === before) {
      const { start, end, type } = hint;
      const delta = after.length - before.length;
      if (/^(insertText|insertLineBreak|insertParagraph|insertFromPaste)$/.test(type) && end + delta >= start) {
        return [start, end + delta];
      }
      if (/^deleteContent(Backward|Forward)$/.test(type) && delta < 0) {
        const from = start === end && type === 'deleteContentBackward' ? start + delta : start;
        if (from >= 0) return [from, from];
      }
    }

    let start = 0;
    const max = Math.min(before.length, after.length);
    while (start < max && before[start] === after[start]) start++;
    let end = before.length;
    let next = after.length;
    while (end > start && next > start && before[end - 1] === after[next - 1]) {
      end--;
      next--;
    }
    return [start, next];
  }

  function escaped(text, index) {
    let start = index;
    while (start > 0 && text.charAt(start - 1) === '\\') start--;
    return (index - start) % 2 !== 0;
  }

  function imageLabel(text, opening) {
    return text.charAt(opening - 1) === '!' && !escaped(text, opening - 1);
  }

  function readOptionTag(text, start, caret, limit) {
    const before = optionTag.exec(text.slice(start + 1, caret));
    if (!before) return null;
    const close = text.slice(caret, Math.min(limit, start + maxOptionTag + 1)).indexOf(']');
    const closed = close >= 0 && optionTag.test(text.slice(start + 1, caret + close));
    const valueOnly = closed && before[2] !== undefined;

    return { kind: 'option-tag', caret, start: valueOnly ? start + before[1].length + 2 : start,
      end: closed ? caret + close + (valueOnly ? 0 : 1) : caret,
      name: before[1].toLowerCase(), value: before[2] ?? null, closed };
  }

  function visitLabels(text, ticks, visit) {
    const openings = [];
    ticksAfter(text, ticks, (char, index) => {
      if (char === '[') {
        openings.push(index);
      } else {
        const opening = openings.pop();
        if (opening !== undefined) return visit(opening, index);
      }
    });
  }

  function isSpace(char) {
    return char === ' ' || char === '\t';
  }

  function readBraceOptions(text, opening, caret, limit, target) {
    const size = target === 'image' ? imageOptionsLimit : musicOptionsLimit;
    const allowed = target === 'image' ? /^[a-z0-9% =\t]*$/ : /^[a-z= \t]*$/;
    const raw = text.slice(opening + 1, Math.min(limit, opening + size + 2));
    const close = raw.indexOf('}');
    const body = close === -1 ? raw : raw.slice(0, close);
    const offset = caret - opening - 1;
    if (offset > body.length || body.length > size || !allowed.test(body)) return null;
    if (target === 'tracklist' && close !== -1 && text.slice(opening + close + 2, limit).trim()) return null;

    let from = offset;
    let to = offset;
    while (from > 0 && !isSpace(body[from - 1])) from--;
    while (to < body.length && !isSpace(body[to])) to++;
    const used = (body.slice(0, from) + ' ' + body.slice(to)).trim().split(/[ \t]+/)
      .filter(Boolean).map(token => token.split('=', 1)[0]);

    return { kind: 'brace-options', target, start: opening + 1 + from, end: opening + 1 + to,
      caret, query: body.slice(from, offset), used };
  }

  function findClosing(text, opening, limit) {
    const open = text[opening];
    const close = closingSymbols[open];
    const link = open === '(';
    let first = opening + 1;
    while (link && isSpace(text[first])) first++;
    let depth = 0;
    let delimiter = '';
    for (let i = first; i < limit; i++) {
      const char = text[i];
      if (char === '\\') {
        i++;
      } else if (delimiter) {
        if (char === delimiter) delimiter = '';
      } else if (link && i === first && char === '<') {
        delimiter = '>';
      } else if (link && depth === 0 && (char === '"' || char === "'") && isSpace(text[i - 1])) {
        delimiter = char;
      } else if (char === open) {
        depth++;
      } else if (char === close) {
        if (depth === 0) return i;
        depth--;
      }
    }
    return -1;
  }

  // Read bounded slices from CodeMirror's persistent Text. The parser also works on
  // immutable strings for offline document transforms and server-returned snippets.
  class DocumentSource {
    constructor(doc) {
      this.doc = doc;
      this.length = doc.length;
    }
    slice(from = 0, to = this.length) {
      if (from < 0) from = Math.max(0, this.length + from);
      if (to < 0) to = this.length + to;
      return from < to && from < this.length ? this.doc.sliceString(from, Math.min(this.length, to)) : '';
    }
    charAt(i) { return i < 0 ? '' : this.slice(i, i + 1); }
    startsWith(prefix) { return this.slice(0, prefix.length) === prefix; }
    indexOf(char, from = 0) {
      if (char !== '\n') throw new Error('Expected a line break');
      const to = this.doc.lineAt(from).to;
      return to === this.length ? -1 : to;
    }
    lastIndexOf(char, at) {
      if (char !== '\n') throw new Error('Expected a line break');
      return this.doc.lineAt(Math.min(this.length, Math.max(0, at + 1))).from - 1;
    }
  }

  class DocumentLine {
    constructor(owner, index, state) {
      this.owner = owner;
      this.index = index;
      this.state = state;
    }
    get start() { return this.owner.value.doc.line(this.index + 1).from; }
  }

  class CompletionParser {
    constructor() {
      this.value = '';
      this.lines = [{ start: 0, state: normal }];
      this.mediaLines = new Set();
      this.bodyStart = 0;
    }

    // Only a change of document kind or edits touching the preamble invalidate the boundary.
    setPreamble(locate) {
      if (this.locatePreamble === locate) return;
      this.locatePreamble = locate;
      if (this.value.doc) this.updateDocument(this.value.doc, null, true);
    }

    lineAt(offset) {
      if (this.value.doc) return this.value.doc.lineAt(offset).number - 1;
      let first = 0;
      let last = this.lines.length;
      while (first + 1 < last) {
        const middle = (first + last) >>> 1;
        if (this.lines[middle].start <= offset) first = middle;
        else last = middle;
      }
      return first;
    }

    lineEnd(line) {
      return (this.lines[line + 1]?.start ?? this.value.length + 1) - 1;
    }

    // The change set already knows both boundaries. Never diff or copy the manuscript.
    updateDocument(doc, changes, reset = false) {
      if (!reset && this.value.doc === doc) return;
      let first = 0, last = doc.lines - 1;
      const previous = this.value.doc;
      if (previous && changes) {
        first = doc.lines;
        changes.iterChangedRanges((_a, _b, from, to) => {
          first = Math.min(first, doc.lineAt(from).number - 1);
          last = doc.lineAt(to).number - 1;
        });
        if (first === doc.lines) return;
      }
      const old = this.lines;
      const delta = doc.lines - old.length;
      const rebuilt = [];
      let resume = old.length;
      this.value = new DocumentSource(doc);
      if (this.locatePreamble || this.bodyStart) {
        const previousBoundary = this.bodyStart;
        if (first > 0 && doc.line(first + 1).from >= previousBoundary) {
          this.value.bodyOffset = previousBoundary;
        }
        this.bodyStart = this.locatePreamble?.(this.value) ?? 0;
        // A new delimiter may turn any subsequent line into body or metadata.
        if (this.bodyStart !== previousBoundary) last = doc.lines - 1;
      }
      let state = first ? old[first]?.state ?? normal : normal;
      for (let i = first; i < doc.lines; i++) {
        if (i > last && old[i - delta] && sameState(state, old[i - delta].state)) {
          resume = i - delta;
          break;
        }
        const record = new DocumentLine(this, i, state);
        rebuilt.push(record);
        if (this.positionLines) this.indexPosition(record, this.value);
        if (i + 1 < doc.lines) state = this.bodyStart && record.start < this.bodyStart
          ? normal : markdownLine(doc.line(i + 1).text, state).after;
      }
      if (this.positionLines) {
        for (let i = first; i < resume; i++) if (this.positionLines.delete(old[i])) this.positionOrder = null;
      }
      if (delta) for (let i = resume; i < old.length; i++) old[i].index += delta;
      if (rebuilt.length > 512) this.lines = old.slice(0, first).concat(rebuilt, old.slice(resume));
      else old.splice(first, resume - first, ...rebuilt);
    }

    update(value, hint) {
      if (value === this.value) return null;
      const [from, next] = changedRange(this.value, value, hint);
      const delta = value.length - this.value.length;
      const first = this.lineAt(from);
      const rebuilt = [];
      let { start, state } = this.lines[first];
      let resume = first;
      while (start <= value.length) {
        if (start >= next) {
          while (resume < this.lines.length && this.lines[resume].start + delta < start) resume++;
          const old = this.lines[resume];
          if (old && old.start + delta === start && sameState(old.state, state)) break;
        }
        const newline = value.indexOf('\n', start);
        rebuilt.push({ start, state });
        if (newline < 0) {
          resume = this.lines.length;
          break;
        }
        state = markdownLine(value.slice(start, newline), state).after;
        start = newline + 1;
      }
      if (this.mediaLines.size) {
        for (let i = first; i < resume; i++) this.mediaLines.delete(this.lines[i]);
      }
      for (const line of rebuilt) {
        if (line.state.fence) continue;
        const end = value.indexOf('\n', line.start);
        if (/(?:\]\(attachment:|\[\[music:track:)[a-f0-9]{32}/.test(value.slice(line.start, end < 0 ? undefined : end))) {
          this.mediaLines.add(line);
        }
      }
      if (this.positionLines) {
        for (let i = first; i < resume; i++) {
          if (this.positionLines.delete(this.lines[i])) this.positionOrder = null;
        }
        for (const line of rebuilt) this.indexPosition(line, value);
      }
      if (delta) for (let i = resume; i < this.lines.length; i++) this.lines[i].start += delta;
      // Keep large multi-line pastes within the engine's argument limit.
      if (rebuilt.length > 512) {
        this.lines = this.lines.slice(0, first).concat(rebuilt, this.lines.slice(resume));
      } else {
        this.lines.splice(first, resume - first, ...rebuilt);
      }
      this.value = value;
      return { start: from, previousEnd: next - delta, delta };
    }

    indexPosition(line, value) {
      if (!line.state.fence && line.state.ticks !== comment && /^ {0,3}(?:#{1,6}[ \t]|:::)/.test(value.slice(line.start, line.start + 10))) {
        this.positionLines.add(line);
        this.positionOrder = null;
      }
    }

    // Keep references to incremental line records, so ordinary edits only shift offsets.
    positions() {
      if (!this.positionLines) {
        this.positionLines = new Set();
        for (const line of this.lines) this.indexPosition(line, this.value);
      }
      return this.positionOrder ??= [...this.positionLines].sort((a, b) => a.start - b.start);
    }

    inlineBefore(caret) {
      const line = this.lineAt(caret);
      const { start, state } = this.lines[line];
      const context = markdownLine(this.value.slice(start, this.lineEnd(line)), state);

      return context.code ? null : { text: this.value.slice(start, caret), ticks: context.ticks ?? 0 };
    }

    placeBlock(block, match) {
      const { value, lines } = this;
      const line = this.lineAt(match.start);
      const lineText = index => lines[index] ? value.slice(lines[index].start, this.lineEnd(index)) : '';
      const start = lines[line].start;
      const end = this.lineEnd(line);
      const emptyLine = !value.slice(start, match.start).trim() && !value.slice(match.end, end).trim();
      const before = !!lineText(line - 1).trim();
      const after = !!lineText(line + 1).trim();

      if (emptyLine && !(before && after)) {
        return { start, end, text: (before ? '\n' : '') + block + (after ? '\n' : '') };
      }

      let last = line;
      // Preserve the rest of this paragraph; a following fence belongs to a different block.
      const startsBlock = /^ {0,3}(?:#{1,6}(?:\s|$)|>|(?:[-+*]|\d+[.)])\s|:::|~~~|\x60{3}|\{\{|\[toc\*?\]|(?:[-*_][ \t]*){3,}$)/i;
      while (lineText(last + 1).trim() && !lines[last + 2]?.state.fence && !startsBlock.test(lineText(last + 1))) last++;
      const blockEnd = this.lineEnd(last);
      const remaining = value.slice(emptyLine ? lines[line + 1].start : match.end, blockEnd);
      return {
        start: emptyLine ? start : match.start,
        end: blockEnd,
        text: remaining + '\n\n' + block + (lineText(last + 1).trim() ? '\n' : ''),
      };
    }

    canStartReference(caret) {
      if (this.value.charAt(caret - 1) === '[' || escaped(this.value, caret) || imageLabel(this.value, caret)) return false;
      const inline = this.inlineBefore(caret);
      return inline !== null && ticksAfter(inline.text, inline.ticks) === 0;
    }

    // A bulk lookup should walk a dense line once, not rescan the prefix
    // for every bracket. Use the same escape, code and comment rules.
    visitReferences(line, text, visit) {
      const context = markdownLine(text, line.state);
      if (context.code) return;
      ticksAfter(text, context.ticks ?? 0, (char, offset) => {
        if (char === '[' && text[offset + 1] === '[' && text[offset - 1] !== '[' && !imageLabel(text, offset)) {
          visit(offset);
        }
      });
    }

    closingFor(open, caret) {
      const close = closingSymbols[open];
      if (open?.length !== 1 || !close || this.value.charAt(caret) === close) return null;
      switch (open) {
        case '[': {
          if (!imageLabel(this.value, caret)) return null;
          const inline = this.inlineBefore(caret);
          return inline && !ticksAfter(inline.text, inline.ticks) ? close : null;
        }
        case '(':
          return this.canOpenLink(caret) ? close : null;
        case '{': {
          const target = this.braceOptionsTarget(caret);
          if (target === 'tracklist' && this.value.slice(caret, this.lineEnd(this.lineAt(caret))).trim()) {
            return null;
          }
          return target ? close : null;
        }
      }
    }

    canOpenLink(caret) {
      if (this.value.charAt(caret - 1) !== ']') return false;
      const inline = this.inlineBefore(caret);
      if (!inline) return false;
      const { text, ticks } = inline;
      let matches = false;
      visitLabels(text, ticks, (opening, end) => {
        if (end === text.length - 1) {
          matches = imageLabel(text, opening) || (text[opening - 1] !== '[' && text[opening + 1] !== '[');
        }
      });
      return matches;
    }

    canOpenImageLayout(caret) {
      let end = caret;
      while (isSpace(this.value.charAt(end - 1))) end--;
      if (this.value.charAt(end - 1) !== ')') return false;
      const inline = this.inlineBefore(end);
      if (!inline) return false;
      const { text, ticks } = inline;
      let matches = false;
      visitLabels(text, ticks, (opening, closing) => {
        if (text[closing + 1] !== '(') return;
        const end = findClosing(text, closing + 1, text.length);
        // Skip destinations so their brackets and punctuation stay inside the link.
        if (end === -1) return text.length;
        if (end === text.length - 1) matches = imageLabel(text, opening);
        return end;
      });
      return matches;
    }

    musicTarget(caret) {
      const end = this.value.slice(caret - 2, caret);
      if (end !== ']]' && end !== '}}') return null;
      const inline = this.inlineBefore(caret);
      if (!inline) return null;
      const { text, ticks } = inline;
      if (end === '}}') return !ticks && musicTracklist.test(text) ? 'tracklist' : null;

      const match = musicReference.exec(text.slice(-368));
      if (!match) return null;
      const start = text.length - match[0].length;
      return text[start - 1] !== '[' && !escaped(text, start) && !ticksAfter(text.slice(0, start), ticks)
        ? 'reference' : null;
    }

    braceOptionsTarget(caret) {
      let end = caret;
      while (end && isSpace(this.value.charAt(end - 1))) end--;
      return this.musicTarget(end) ?? (this.canOpenImageLayout(caret) ? 'image' : null);
    }

    matchesPair(opening, caret) {
      const open = this.value.charAt(opening);
      const close = closingSymbols[open];
      if (!close || this.value.charAt(caret) !== close || this.lineAt(opening) !== this.lineAt(caret)) return false;
      if (open !== '[') return findClosing(this.value.slice(opening, caret + 1), 0, caret + 1 - opening) === caret - opening;

      const text = this.value.slice(opening, caret + 1);
      let matches = false;
      visitLabels(text, 0, (start, end) => {
        if (start === 0) matches = end === text.length - 1;
      });
      return matches;
    }

    read(caret) {
      const value = this.value;
      const line = this.lineAt(caret);
      const record = this.lines[line];
      const limit = this.lineEnd(line);
      const near = Math.max(record.start, caret - maxMarker);
      const before = value.slice(near, caret);
      if (near === record.start && caret === limit && before.length <= 40) {
        const block = /^ {0,3}:::[ \t]*([\p{L}][\p{L}0-9_-]{0,31})?$/u.exec(before);
        if (block && !record.state.ticks && !markdownLine(before, record.state).code) {
          return { kind: 'document-block', start: near, end: caret, caret, head: block[1] ?? '' };
        }
      }
      const brace = before.lastIndexOf('{');
      if (brace >= 0 && before.length - brace <= imageOptionsLimit + 1 && before.indexOf('}', brace + 1) === -1) {
        const target = this.braceOptionsTarget(near + brace);
        if (target) return readBraceOptions(value, near + brace, caret, limit, target);
      }
      const reference = before.lastIndexOf('[[');
      const component = before.lastIndexOf('{{');
      const bracket = before.lastIndexOf('[');
      const option = bracket >= 0 && before.length - bracket <= maxOptionTag
        && value.charAt(near + bracket - 1) !== '[' && !imageLabel(value, near + bracket) ? bracket : -1;
      const open = Math.max(reference, component, option);
      if (open < 0) return null;
      const start = near + open;
      const kind = open === option ? 'option-tag' : open === reference ? 'reference' : 'component';
      if (value.charAt(start - 1) === value.charAt(start) || escaped(value, start)) return null;
      const atOpening = value.slice(record.start, start);
      if (kind === 'component' && !/^ {0,3}$/.test(atOpening)) return null;
      const context = markdownLine(value.slice(record.start, limit), record.state);
      if (context.code || ticksAfter(atOpening, context.ticks ?? 0)) return null;
      if (kind === 'option-tag') return readOptionTag(value, start, caret, limit);

      const fragment = value.slice(start + 2, caret);
      const invalid = kind === 'reference' ? /[\[\]\x60\r]/u : /[{}\x60\r]/u;
      if (invalid.test(fragment)) return null;
      const after = value.slice(caret, Math.min(limit, start + maxMarker + 2));
      const close = after.indexOf(kind === 'reference' ? ']]' : '}}');
      const end = close >= 0 && !invalid.test(after.slice(0, close)) ? caret + close + 2 : caret;
      if (kind === 'component' && value.slice(end, limit).trim()
        && (!/^\{[a-z= \t]{0,64}\}[ \t]*$/.test(value.slice(end, limit)) || this.musicTarget(end) !== 'tracklist')) return null;
      const separator = kind === 'reference' ? fragment.indexOf('|') : -1;
      return { kind, start, end, caret, head: separator === -1 ? fragment : fragment.slice(0, separator),
        label: separator === -1 ? null : fragment.slice(separator + 1) };
    }
  }

  globalThis.ExtCompletionParser = CompletionParser;
  module.exports = CompletionParser;
})();
