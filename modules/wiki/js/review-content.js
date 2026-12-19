(() => {
  'use strict';

  // Matching a stable ID to its old index separates moves from insertions before an unchanged block.
  function orderedParagraphs(previous, paragraphs) {
    const tails = [], prior = new Map();
    for (const { id } of paragraphs) {
      if (!previous.has(id)) continue;
      const index = previous.get(id).index;
      let lo = 0, hi = tails.length;
      while (lo < hi) {
        const mid = (lo + hi) >> 1;
        if (tails[mid].index < index) lo = mid + 1;
        else hi = mid;
      }
      if (lo) prior.set(id, tails[lo - 1].id);
      tails[lo] = { id, index };
    }
    const ordered = new Set();
    for (let id = tails.at(-1)?.id; id; id = prior.get(id)) ordered.add(id);
    return ordered;
  }
  function changedParagraphs(base, candidate) {
    const previous = new Map((base.paragraphs ?? []).map((p, index) => [p.id, { p, index }]));
    const ordered = orderedParagraphs(previous, candidate.paragraphs ?? []);
    const changes = [];
    for (const [index, p] of (candidate.paragraphs ?? []).entries()) {
      const old = previous.get(p.id);
      previous.delete(p.id);
      const moved = old && !ordered.has(p.id);
      if (old && !moved && old.p.hash === p.hash) continue;
      const kind = !old ? '新增' : moved ? '移动自第 ' + (old.index + 1) + ' 段' : '修改';
      changes.push({ p, label: '第 ' + (index + 1) + ' 段 · ' + kind });
    }
    for (const { p, index } of previous.values()) changes.push({ removed: p, label: '删除原第 ' + (index + 1) + ' 段' });
    return changes;
  }

  function mergeDraft(base, candidate, current, meta, focusId) {
    const old = new Map(base.paragraphs.map(p => [p.id, p]));
    const proposed = new Map(candidate.paragraphs.map(p => [p.id, p]));
    const pieces = [];
    let offset = 0, delta = 0, selection;
    for (const p of current.paragraphs) {
      if (p.id === focusId) selection = [p.start + delta, p.end + delta];
      const edit = proposed.get(p.id);
      if (!edit || edit.hash === p.hash) continue;
      const explicit = meta.resolutions?.get(p.id);
      if (explicit === undefined && old.get(p.id)?.hash !== p.hash) continue;
      const replacement = explicit ?? candidate.content.slice(edit.start, edit.end);
      pieces.push(current.content.slice(offset, p.start), replacement);
      delta += replacement.length - (p.end - p.start);
      if (p.id === focusId) selection[1] = p.end + delta;
      offset = p.end;
    }
    pieces.push(current.content.slice(offset));
    return {
      ...(selection && { selection }),
      content: pieces.join(''),
      title: meta.title ?? (current.title === base.title ? candidate.title : current.title),
      tagIds: meta.tagIds ?? (JSON.stringify(current.tagIds) === JSON.stringify(base.tagIds) ? candidate.tagIds : current.tagIds),
    };
  }

  // Resolve against the user's live UTF-16 text. A selection whose boundaries were
  // edited cannot be safely guessed. Only re-anchor an intact, unique paragraph.
  function liveRange(source, text, range) {
    if (!range || source === text) return range;
    const [start, end] = range, paragraph = source.slice(start, end);
    const at = text.indexOf(paragraph);
    if (!paragraph || at < 0 || text.indexOf(paragraph, at + 1) !== -1 || source.indexOf(paragraph) !== start
        || source.indexOf(paragraph, start + 1) !== -1) return;
    // A prefix/suffix typed into this very paragraph must not be mistaken for a shift.
    const left = (s, i) => i ? s[i - 1] : '\n';
    const right = (s, i) => s[i] ?? '\n';
    if (left(source, start) !== left(text, at) || right(source, end) !== right(text, at + paragraph.length)) return;
    return [at, at + paragraph.length];
  }

  window.ExtWikiReviewContent = { changedParagraphs, mergeDraft, liveRange };
})();
module.exports = {};
