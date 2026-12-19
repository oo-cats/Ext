(() => {
  'use strict';

  const books = new WeakMap();
  const renders = new WeakMap();
  const blank = { bibliography: [], fieldCitations: [] };
  const extract = (data = {}) => ({ bibliography: data.bibliography ?? [], fieldCitations: data.fieldCitations ?? [] });
  const existing = composer => composer.body?.attrs.post;
  const get = composer => books.get(composer.fields)?.book ?? (existing(composer) ? null : blank);

  function load(composer, source) {
    const book = extract(source);
    books.set(composer.fields, { book, baseline: book, changed: false });
  }

  function set(composer, book) {
    const fields = composer.fields;
    const current = get(composer);
    const baseline = books.get(fields)?.baseline ?? blank;
    const next = extract(book);
    const serialized = JSON.stringify(next);
    if (serialized === JSON.stringify(current)) return;
    const changed = current === baseline || serialized !== JSON.stringify(baseline);
    books.set(fields, { book: changed ? next : baseline, baseline, changed });
    window.ExtPostTemplates?.restore(composer);
    m.redraw();
  }

  // An edit opened before a concurrent merge keeps the book belonging to the text in the editor.
  async function ready(composer) {
    const { fields } = composer;
    const state = books.get(fields);
    if (state?.pending) return state.pending;
    if (get(composer)) return;
    const post = existing(composer);
    const actor = app.session.user;
    const entry = post.discussion();
    const base = fields.extWikiBaseRevisionId ?? entry.attribute('extWikiBaseRevisionId');
    const request = {};
    books.set(fields, request);
    request.pending = (async () => {
      try {
        const path = '/wiki/entries/' + entry.id() + (base ? '/history/' + base : '/edit');
        const { data } = await window.ExtEditorCompletion.request(path);
        if (composer.fields !== fields || app.session.user !== actor || books.get(fields) !== request) return;
        load(composer, data.snapshot ?? data);
      } finally {
        if (books.get(fields) === request) books.delete(fields);
      }
    })();
    return request.pending;
  }

  async function fields(composer) {
    const source = window.ExtWikiPostPreview(composer)?.wikiPreview;
    const links = get(composer)?.fieldCitations ?? [];
    if (!source) return { current: [], linked: [] };
    const { data } = await window.ExtEditorCompletion.request('/wiki/preview', {
      method: 'POST', body: { ...source, fieldCitations: links },
    });
    return data;
  }

  const el = (tag, text, className) => {
    const node = document.createElement(tag);
    if (text) node.textContent = text;
    if (className) node.className = className;
    return node;
  };
  const link = (dest, text, description) => {
    const a = el('a', text);
    a.href = '#' + dest.id;
    a.setAttribute('aria-label', description);
    a.title = description;
    a.onclick = e => {
      if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
      e.preventDefault();
      dest.scrollIntoView({ block: 'center' });
      dest.focus({ preventScroll: true });
    };
    return a;
  };

  let sequence = 0;
  // Work with formatter nodes, never scan generated links, code samples or the contents of the bibliography.
  function render(root, book, anchor, preview) {
    const prior = renders.get(root);
    if (!preview && prior && prior.book === book && root.contains(prior.first)) return;
    prior?.notes?.remove();
    prior?.list?.remove();
    const rows = book?.bibliography ?? [];
    const bindings = book?.fieldCitations ?? [];
    const selector = '.ExtCite, .ExtBibliography, .ExtWiki-component[data-component^="infobox"]';
    const nodes = [...root.querySelectorAll(selector)].filter(node => !node.closest('pre,code'));
    if (!nodes.length && !bindings.length) return;
    const state = { book, first: nodes[0] };
    renders.set(root, state);
    const id = 'ext-bib-' + (preview ? ++sequence + '-preview' : anchor);
    const entries = new Map(rows.map(row => [row.key, row]));
    const numbered = new Map();
    function cite(node, keys, locator = '', field = '') {
      node.replaceChildren('[');
      for (const key of new Set(keys)) {
        if (node.childNodes.length > 1) node.append(', ');
        const row = entries.get(key);
        if (!row) {
          node.append(el('span', '出处待补 · ' + key, 'ExtCite-missing'));
          continue;
        }
        if (!numbered.has(key)) {
          const number = numbered.size + 1;
          const dest = el('li');
          dest.id = id + '-' + number;
          dest.tabIndex = -1;
          numbered.set(key, { number, dest, uses: [], row });
        }
        const { number, dest, uses } = numbered.get(key);
        const here = link(dest, String(number), '参考文献 ' + number + ' · ' + row.title);
        here.id = dest.id + '-' + (uses.length + 1);
        node.append(here);
        uses.push(link(here, '↩ ' + (field || locator || '正文 ' + (uses.length + 1)), '返回引用 ' + (uses.length + 1)));
      }
      if (locator) node.append('，' + locator);
      node.append(']');
    }

    function fieldNotes() {
      const grouped = new Map();
      for (const { key, active, label } of bindings) {
        if (active === false || !label) continue;
        if (!grouped.has(key)) grouped.set(key, new Set());
        grouped.get(key).add(label);
      }
      if (!grouped.size) return;
      const notes = state.notes = el('aside', '资料来源 · ', 'ExtCite-fields');
      for (const [key, labels] of grouped) {
        const label = [...labels].join('、');
        const target = el('span');
        cite(target, [key], '', label);
        notes.append(label + ' ', target, '　');
      }
      return notes;
    }

    let placement;
    for (const node of nodes) {
      if (node.classList.contains('ExtBibliography')) {
        placement ??= node;
        node.hidden = true;
      } else if (node.classList.contains('ExtCite')) {
        cite(node, node.dataset.keys.split(','), node.dataset.locator);
      } else if (!state.notes && bindings.length) {
        const notes = fieldNotes();
        if (notes) node.after(notes);
      }
    }
    const append = node => placement ? placement.before(node) : root.append(node);
    if (!state.notes && bindings.length) {
      const notes = fieldNotes();
      if (notes) append(notes);
    }
    if (!numbered.size) return;
    const list = state.list = el('section', '', 'ExtCite-list');
    const items = el('ol');
    list.append(el('strong', '参考文献'), items);
    for (const { dest, uses, row } of numbered.values()) {
      if (row.author) dest.append(row.author + ' · ');
      if (/^https?:\/\//i.test(row.url ?? '')) {
        const title = el('a', row.title);
        title.href = row.url;
        title.target = '_blank';
        title.rel = 'noopener noreferrer';
        dest.append(title);
      } else dest.append(row.title);
      for (const text of [row.publication, row.date, row.accessed && '访问于 ' + row.accessed]) {
        if (text) dest.append(' · ' + text);
      }
      const back = el('span', '', 'ExtCite-uses');
      back.append(...uses);
      dest.append(back);
      items.append(dest);
    }
    append(list);
    state.first ??= list;
  }

  function changes(candidate, base) {
    const rows = [];
    for (const field of ['bibliography', 'fieldCitations']) {
      const index = source => new Map((source?.[field] ?? []).map(row => [
        JSON.stringify([row.key, row.target, ['aliases', 'tags'].includes(row.target) ? row.value : null]), row,
      ]));
      const original = index(base), next = index(candidate);
      const describe = row => row.target ? row.target + ' · ' + String(row.value)
        : [row.title, row.author, row.publication, row.date, row.url, row.accessed].filter(Boolean).join(' · ');
      for (const id of new Set([...original.keys(), ...next.keys()])) {
        const before = original.get(id), after = next.get(id);
        if (JSON.stringify(before) === JSON.stringify(after)) continue;
        rows.push(m('li', [m('strong', (before ?? after).key + ' '), before && m('del', describe(before)),
          before && after ? ' → ' : '', after && m('ins', describe(after))]));
      }
    }
    return rows.length ? m('details.ExtCite-changes', [m('summary', '书目与资料引用 · ' + rows.length + ' 项变动'), m('ul', rows)]) : null;
  }

  window.ExtBibliography = { get, ready, set, load, fields, render, changes,
    dirty: composer => !!books.get(composer.fields)?.changed,
    draft(composer) {
      const state = books.get(composer.fields);
      return state?.book && (state.changed || state.book.bibliography.length || state.book.fieldCitations.length) ? state.book : {};
    },
  };
})();
module.exports = {};
