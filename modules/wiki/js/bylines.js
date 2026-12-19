(() => {
  'use strict';

  const notify = (type, text) => app.alerts.show({ type }, text);
  const button = (label, action, attrs = {}) => m('button.Button[type=button]', { onclick: action, ...attrs }, label);
  const name = p => p.anonymous ? '匿名' : p.names?.join('、') || '';
  const credit = p => p && [name(p), p.source && '来源 · ' + p.source].filter(Boolean).join('  ');
  const unresolved = p => p.choices?.some(c => c.authors.length || c.anonymous || c.source || c.skipAuto);
  const excerpt = (text, p) => text.slice(p.start, p.end).trim().replace(/\s+/g, ' ').slice(0, 68);
  const rendered = new WeakMap();

  function node(tag, className, label) {
    const el = document.createElement(tag);
    el.className = className;
    if (label) el.textContent = label;
    return el;
  }

  // Each note and its original block share a grid row, also for tall notes or short paragraphs.
  function render(root, bylines = null, prefix = '', baseUrl = location.href) {
    const previous = rendered.get(root);
    if (previous && root.contains(previous.first) && previous.bylines === bylines && previous.prefix === prefix && previous.baseUrl === baseUrl) return;
    if (previous) {
      previous.toggle?.remove();
      for (const row of root.querySelectorAll(':scope > .ExtWiki-paragraph, :scope > .ExtDoc-block > .ExtWiki-paragraph')) row.replaceWith(row.firstElementChild);
      root.classList.remove('ExtWiki-hasNames');
    }
    const url = new URL(baseUrl, location.href);
    let first, signed = false;
    for (const block of root.querySelectorAll('[id]')) {
      const id = block.id.slice(prefix.length);
      if (!block.id.startsWith(prefix) || !/^p-[a-f0-9]{16}$/.test(id)) continue;
      const data = bylines?.[id];
      const row = node('div', 'ExtWiki-paragraph');
      const aside = node('aside', 'ExtWiki-margin');
      const copy = node('a', 'ExtWiki-copy');
      url.hash = block.id;
      copy.href = url.href;
      copy.title = '复制段落链接';
      copy.setAttribute('aria-label', copy.title);
      copy.append(node('i', 'fas fa-link'));
      copy.onclick = async event => {
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        try {
          await navigator.clipboard.writeText(copy.href);
          notify('success', '已复制段落链接。');
        } catch { notify('warning', '浏览器未允许复制。请长按或右键复制此链接。'); }
      };
      if (credit(data)) {
        signed = true;
        const mark = node('details', 'ExtWiki-byline');
        const label = name(data) || '来源';
        let hue = 0;
        for (const ch of label) hue = (hue * 31 + ch.codePointAt(0)) % 360;
        mark.style.setProperty('--byline-hue', hue);
        const summary = node('summary', '', label);
        summary.title = credit(data);
        mark.append(summary, node('span', '', data.source ? '来源 · ' + data.source : '本段作者 · ' + label));
        aside.append(mark);
      }
      aside.append(copy);
      block.tabIndex = -1;
      block.before(row);
      row.append(block, aside);
      first ??= row;
    }
    if (!first) return;
    let toggle;
    if (signed) {
      toggle = node('button', 'Button Button--link ExtWiki-toggleNames');
      toggle.type = 'button';
      const update = () => {
        const visible = !root.classList.contains('ExtWiki-hideNames');
        toggle.textContent = visible ? '隐藏署名' : '显示署名';
        toggle.setAttribute('aria-pressed', String(visible));
      };
      toggle.onclick = () => { root.classList.toggle('ExtWiki-hideNames'); update(); };
      root.classList.add('ExtWiki-hasNames');
      update();
      root.prepend(toggle);
    }
    rendered.set(root, { first, toggle, bylines, prefix, baseUrl });
  }

  // Drafts contain decisions only. A preview never turns a suggestion into a stored author.
  const sessions = new WeakMap();
  const preference = user => user.preferences()?.extAutoByline === true;
  const manual = p => p.authors.length > 0 || p.anonymous || p.skipAuto || !!p.source?.trim();
  const eligible = p => p.autoEligible && !manual(p);
  const sameIds = (a, b) => a.length === b.length && a.every((id, i) => b[i] === id);
  const changed = (p, old) => p.id !== old.id || !!p.skipAuto !== !!old.skipAuto || p.anonymous !== old.anonymous
    || !sameIds(p.authors, old.authors) || p.source.trim() !== old.source;

  function typeOf(composer) {
    if (!app.session.user || composer.extTemplateType || !composer.body) return;
    const post = composer.body.attrs?.post;
    if (post && post.number() !== 1) return;
    const type = post?.discussion()?.attribute('extDocumentType') ?? window.ExtDocumentTypes.forComposer(composer)?.typeKey;
    return type === 'wiki' || type === 'article' ? type : undefined;
  }

  function session(composer) {
    const fields = composer.fields;
    let state = sessions.get(fields);
    if (!state) {
      const actor = app.session.user;
      state = { actor, initial: fields.extWikiBylines?.autoByline ?? preference(actor), manualDirty: false };
      sessions.set(fields, state);
    }
    return state;
  }

  const enabled = composer => composer.fields.extWikiBylines?.autoByline ?? session(composer).initial;
  const manualDirty = composer => !!sessions.get(composer.fields)?.manualDirty;
  const dirty = composer => !!typeOf(composer) && (manualDirty(composer) || enabled(composer) !== session(composer).initial);

  function serialize({ paragraphs = [], bylineReason } = {}) {
    return { paragraphs: paragraphs.map(({ id, hash, start, end, authors, anonymous, source, origins, skipAuto }) =>
      ({ id, hash, start, end, authors, anonymous, source, origins, ...(skipAuto && { skipAuto: true }) })),
      ...(bylineReason ? { bylineReason } : {}) };
  }

  function settings(composer) {
    const saved = composer.fields.extWikiBylines;
    return {
      autoByline: enabled(composer),
      templateDigest: window.ExtPostTemplates.digest(composer) ?? null,
      ...(saved?.conflictDraft && { conflictDraft: true }),
    };
  }

  function serializeDraft(composer) {
    const restoring = composer.fields.extWikiBylines && window.ExtDocumentTypes.isReady?.() === false;
    if ((!typeOf(composer) && !restoring) || !app.session.user || session(composer).actor !== app.session.user) return;
    return { ...settings(composer), ...serialize(composer.fields.extWikiBylines) };
  }

  function restoreDraft(composer, data) {
    // Tag rules can still be loading. Do not infer the document type, the user's defaults
    // or a paragraph/content match while restoring private choices.
    sessions.delete(composer.fields);
    composer.fields.extWikiBylines = { ...serialize(data ?? {}), autoByline: data?.autoByline === true,
      templateDigest: data?.templateDigest ?? null, conflictDraft: data?.conflictDraft === true };
  }

  // One completed or in-flight parse per editor. The switch does not affect structural eligibility.
  function snapshot(composer) {
    const { fields, body, editor } = composer, state = session(composer);
    const context = fields.extWikiProposal;
    const entry = body.attrs?.post?.discussion();
    const entryId = context?.entryId ?? entry?.id();
    const baseRevisionId = context?.baseRevisionId ?? fields.extWikiBaseRevisionId ?? entry?.attribute('extWikiBaseRevisionId');
    const tagIds = (fields.tags ?? []).map(t => t.id());
    const { autoByline, ...options } = settings(composer);
    const target = { ...options, ...(entryId ? { entryId } : { tagIds }), ...(baseRevisionId && { baseRevisionId }),
      ...(context?.id && { proposalId: context.id, expectedCandidateId: context.expectedCandidateId }),
      ...(context?.fromRevision && { fromRevision: context.fromRevision }) };
    return { fields, body, editor, state, target, saved: fields.extWikiBylines, content: fields.content(), autoByline,
      signature: JSON.stringify([typeOf(composer), tagIds, target]) };
  }

  function current(composer, before) {
    if (composer.fields !== before.fields || composer.body !== before.body || composer.editor !== before.editor
      || before.state.actor !== app.session.user || before.state !== sessions.get(composer.fields)
      || before.saved !== composer.fields.extWikiBylines || before.content !== composer.fields.content()) return false;
    return before.signature === snapshot(composer).signature;
  }

  function preview(before) {
    const { content, state, saved, target, signature } = before;
    const last = state.last;
    if (state.actor !== app.session.user) return Promise.reject(new Error('账户已切换，请重新打开编辑器。'));
    if (last && last.editor === before.editor && last.body === before.body && last.content === content
      && last.signature === signature && last.paragraphs === saved?.paragraphs) return last.pending;
    if (!content.trim()) return Promise.resolve({ paragraphs: [] });
    const request = { editor: before.editor, body: before.body, content, signature, paragraphs: saved?.paragraphs };
    state.last = request;
    request.pending = app.request({
      url: app.forum.attribute('apiUrl') + '/ext/wiki/bylines/preview', method: 'POST', background: true, errorHandler() {},
      body: { content, ...target, ...(saved?.paragraphs?.length && { paragraphs: serialize(saved).paragraphs }) },
    }).then(({ data }) => data).catch(error => {
      if (state.last === request) state.last = null;
      throw error;
    });
    return request.pending;
  }

  async function submission(composer, content) {
    if (!typeOf(composer)) return {};
    const before = snapshot(composer);
    const data = settings(composer);
    let decisions = before.saved;
    if (decisions?.paragraphs?.length && decisions.content !== content) {
      const parsed = await preview(before);
      if (parsed.paragraphs.some(unresolved)) throw new Error('多段文字同时更改，请在「段落署名」中核对原段落。');
      decisions = { ...decisions, paragraphs: parsed.paragraphs };
    }
    if (content !== before.content || !current(composer, before)) throw new Error('正文或署名已变化，请再次提交。');
    if (decisions?.paragraphs?.length) data.paragraphs = serialize(decisions).paragraphs;
    if (decisions?.bylineReason) data.bylineReason = decisions.bylineReason;
    return data;
  }

  const action = (label, onclick, attrs = {}) => button(label, onclick, { className: 'Button--link', ...attrs });
  const check = (label, checked, set) => m('label.ExtWiki-bylineCheck', [
    m('input[type=checkbox]', { checked, 'aria-label': label, onchange: e => set(e.target.checked) }), label,
  ]);
  function clear(rows, anonymous, skipAuto) {
    for (const p of rows) Object.assign(p, { authors: [], names: [], anonymous, skipAuto });
  }

  let serial = 0;
  const Menu = {
    oninit({ state }) { state.id = 'ext-wiki-byline-' + ++serial; },
    onremove({ state }) { state.cancel(); },
    cancel(keepLayout = false) {
      this.before = this.rows = this.selected = this.originals = this.matches = this.sources = null;
      clearTimeout(this.timer);
      this.search?.abort();
      if (!keepLayout) this.layout?.abort();
    },
    close(composer, jump) {
      const { editor, fields, content } = this.before;
      this.menu.hidePopover();
      if (editor !== composer.editor || fields !== composer.fields || content !== fields.content()) return;
      editor.focus?.();
      if (jump === undefined) editor.select?.(...this.range);
      else {
        editor.moveCursorTo(jump);
        editor.reveal?.(jump);
      }
    },
    async open(composer, trigger) {
      if (!composer.editor) return;
      const retry = !!this.before && !!this.error;
      this.cancel(retry);
      const before = this.before = snapshot(composer);
      this.range = composer.editor.getSelectionRange();
      this.trigger = trigger;
      if (!retry) {
        this.auto = before.autoByline;
        this.setDefault = false;
        this.reason = before.saved?.bylineReason ?? '';
      }
      this.error = '';
      this.expanded = new Set();
      this.limits = new Map();
      this.menu.scrollTop = 0;
      try {
        const data = await preview(before);
        if (this.before !== before || !current(composer, before)) return;
        this.paused = data.autoReason;
        this.originals = new Map(data.paragraphs.map(p => [p.start, p]));
        this.rows = data.paragraphs.map(p => ({ ...p, authors: [...p.authors], names: [...(p.names ?? [])] }));
        this.matches = this.rows.filter(unresolved);
        const [start, end] = this.range;
        this.select(this.rows.filter(p => start === end ? p.start <= start && start <= p.end : p.start < end && p.end > start));
      } catch {
        if (this.before === before) this.error = '段落预览暂不可用，仍可设置本篇开关。';
      } finally { if (this.before === before) m.redraw(); }
    },
    select(rows) {
      this.selected = rows;
      this.sources = rows.map(p => p.source);
      this.find('');
      this.mixed = rows.some(p => p.source !== rows[0].source);
      this.source = this.mixed ? '' : rows[0]?.source ?? '';
    },
    find(query) {
      clearTimeout(this.timer);
      this.search?.abort();
      this.query = query;
      this.results = [];
      this.empty = false;
      if (!query.trim()) return;
      const request = this.search = new AbortController();
      this.timer = setTimeout(async () => {
        const params = new URLSearchParams({ 'filter[q]': query.trim(), 'page[limit]': '6', 'fields[users]': 'username,displayName' });
        try {
          const { data } = await app.request({ url: app.forum.attribute('apiUrl') + '/users?' + params,
            signal: request.signal, background: true, errorHandler() {} });
          if (request.signal.aborted) return;
          this.results = data;
          this.empty = !data.length;
          m.redraw();
        } catch { if (!request.signal.aborted) notify('error', '未能查找用户，请稍后重试。'); }
      }, 220);
    },
    add(id, label, rows = this.selected) {
      if (rows.some(p => !p.authors.includes(id) && p.authors.length >= 12)) {
        notify('warning', '每段最多可署名 12 人。');
        return;
      }
      for (const p of rows) {
        // A restored anonymous row has a display label but no corresponding author ID.
        if (p.anonymous) p.names = [];
        if (!p.authors.includes(id)) { p.authors.push(id); p.names.push(label); }
        p.anonymous = p.skipAuto = false;
      }
      this.find('');
    },
    apply(composer) {
      const before = this.before;
      if (!current(composer, before)) {
        notify('warning', '稿件已变化，请重新打开段落署名。');
        this.menu.hidePopover();
        return;
      }
      const reason = this.reason.trim();
      const rows = this.rows ?? [];
      const changedRows = !!this.matches?.length || rows.some(p => changed(p, this.originals.get(p.start)));
      if (changedRows) {
        const ids = rows.map(p => p.id).filter(Boolean);
        if (new Set(ids).size !== ids.length) { notify('warning', '同一原段落只能保留一次。'); return; }
      }
      const edited = changedRows || reason !== (before.saved?.bylineReason ?? '');
      if (edited || this.auto !== before.autoByline) {
        const next = { ...before.saved, ...settings(composer), autoByline: this.auto, bylineReason: reason };
        if (edited) {
          if (changedRows) {
            next.paragraphs = serialize({ paragraphs: rows }).paragraphs;
            for (const p of next.paragraphs) p.source = p.source.trim();
            next.content = before.content;
          }
          before.state.manualDirty = true;
          window.ExtPostTemplates.restore(composer);
        }
        if (window.ExtWriting) window.ExtWriting.transaction(composer, () => { composer.fields.extWikiBylines = next; });
        else composer.fields.extWikiBylines = next;
        const root = before.state.previewRoot;
        if (root?.isConnected) previewNotes(root, composer);
      }
      this.close(composer);
      const me = before.state.actor;
      if (this.setDefault && preference(me) !== this.auto) {
        // savePreferences mutates the existing preferences object before a failed request can roll back.
        me.save({ preferences: { ...me.preferences(), extAutoByline: this.auto } }).catch(() => {
          notify('warning', '本篇设置已应用，但未能保存以后的默认值。');
        });
      }
    },
    choice(p, index) {
      const choice = p.choices[index];
      p.choice = index;
      p.id = choice?.id ?? null;
      p.origins = (this.originals.get(p.start).origins ?? []).filter(id => id !== p.id);
      p.anonymous = !!choice?.anonymous;
      p.skipAuto = !choice || !!choice.skipAuto;
      p.source = choice?.source ?? '';
      p.authors = [...(choice?.authors ?? [])];
      p.names = [...(choice?.names ?? [])];
      if (this.selected.length === 1) this.source = p.source;
    },
    choices(rows) {
      return rows.filter(p => p.choices?.length).map(p => m('label', [
        m('.ExtWiki-bylineExcerpt', excerpt(this.before.content, p)),
        m('select.FormControl', { value: p.choice ?? (this.matches.length ? '' : 'new'),
          onchange: e => this.choice(p, e.target.value) }, [
          this.matches.length ? m('option', { value: '', disabled: true }, '请选择原段落') : null,
          m('option', { value: 'new' }, '作为新段落，不保留原署名'),
          ...p.choices.map((c, i) => m('option', { value: String(i) },
            '原第 ' + c.position + ' 段 · ' + (credit(c) || (c.skipAuto ? '不显示署名' : '未署名')))),
        ]),
      ]));
    },
    tools() {
      const rows = this.selected, me = app.session.user;
      if (!rows.length) return null;
      const authors = new Map(rows.flatMap(p => p.authors.map((id, i) => [id, p.names?.[i]])));
      const remove = id => rows.forEach(p => {
        const index = p.authors.indexOf(id);
        if (index >= 0) {
          p.authors.splice(index, 1);
          p.names.splice(index, 1);
          if (!p.authors.length) p.skipAuto = true;
        }
      });
      const overrides = rows.filter(p => p.autoEligible && (p.anonymous || p.authors.length || p.skipAuto));
      const names = [...new Set(overrides.map(name).filter(Boolean))];
      return m('.ExtWiki-bylineSelection', [
        m('.ExtWiki-bylineExcerpt', [m('strong', rows.length === 1 ? '当前段 · ' : '已选 ' + rows.length + ' 段 · '),
          excerpt(this.before.content, rows[0])]),
        ...this.choices(rows),
        m('.ExtWiki-bylineTools', [
          button('本人', () => this.add(me.id(), me.displayName())),
          button('匿名', () => clear(rows, true, false), { 'aria-pressed': String(rows.every(p => p.anonymous)) }),
          button('不显示署名', () => clear(rows, false, true), { 'aria-pressed': String(rows.every(p => p.skipAuto)) }),
        ]),
        authors.size ? m('.ExtWiki-bylineTools', [...authors].map(([id, label]) =>
          button((label || '作者') + ' ×', () => remove(id), { 'aria-label': '移除 ' + label }))) : null,
        m('input.FormControl[type=search]', { placeholder: '添加共同作者', 'aria-label': '查找共同作者', value: this.query,
          oninput: e => this.find(e.target.value) }),
        ...this.results.map(({ id, attributes: user }) => action((user.displayName || user.username) + ' @' + user.username,
          () => this.add(id, user.displayName || user.username))),
        this.empty && m('small[role=status]', '没有匹配的用户'),
        m('input.FormControl', { 'aria-label': '来源', placeholder: this.mixed ? '来源不同，留空保留原值' : '注明来源（可选）',
          maxlength: 500, value: this.source, oninput: e => {
            this.source = e.target.value;
            rows.forEach((p, i) => { p.source = this.mixed && !this.source.trim() ? this.sources[i] : this.source; });
          } }),
        overrides.length ? m('.ExtWiki-bylineLine', [
          m('small', (names.length ? '撤回「' + names.join('、') + '」及覆盖选择' : '撤回排除选择') + '，保留来源'),
          action('恢复自动', () => clear(overrides, false, false)),
        ]) : null,
      ]);
    },
    list(composer, group, rows) {
      const limit = this.limits.get(group) ?? 6;
      const line = p => {
        const automatic = this.auto && eligible(p);
        const label = automatic ? '本人 · 自动' : eligible(p) ? '可署本人'
          : name(p) || (p.skipAuto ? '已排除' : p.source ? '仅来源' : '未署名');
        return m('div.ExtWiki-bylineRow[role=listitem]', [
          action(excerpt(this.before.content, p), () => this.close(composer, p.start),
            { className: 'Button--link ExtWiki-bylineJump', title: '定位正文' }),
          m('small', { title: credit(p) || label }, label),
          automatic ? action('排除', () => clear([p], false, true)) : null,
          action('编辑', () => { this.select([p]); this.menu.scrollTop = 0; }),
        ]);
      };
      return [
        m('div.ExtWiki-bylineList[role=list]', rows.slice(0, limit).map(line)),
        rows.length > limit && action('显示更多 · 余 ' + (rows.length - limit) + ' 段', () => this.limits.set(group, limit + 16)),
      ];
    },
    overview(composer) {
      const me = app.session.user;
      const candidates = [], visible = [], groups = new Map();
      let inherited = 0;
      for (const p of this.rows) {
        if (eligible(p)) {
          candidates.push(p);
          visible.push(p);
        } else if (changed(p, this.originals.get(p.start)) || manual(p) && !p.inherited) {
          visible.push(p);
        } else {
          if (p.inherited) inherited++;
          const group = p.autoReason || (p.inherited ? '沿用原稿' : '未自动署名');
          if (!groups.has(group)) groups.set(group, []);
          groups.get(group).push(p);
        }
      }
      const n = candidates.length;
      return [
        m('.ExtWiki-bylineStatus[role=status]', [
          (this.auto ? '自动署本人 ' : '可署本人 ') + n + ' 段',
          '手动指定 ' + (visible.length - n) + ' 段', '沿用原稿 ' + inherited + ' 段',
        ].map(label => m('span', label))),
        !this.auto && n > 0 ? button('为本次新增的 ' + n + ' 段署名', () => this.add(me.id(), me.displayName(), candidates)) : null,
        this.list(composer, '', visible),
        ...[...groups].map(([label, list]) => {
          const expanded = this.expanded.has(label);
          return m('div', [
            action((expanded ? '▾ ' : '▸ ') + label + ' · ' + list.length + ' 段',
              () => { if (expanded) this.expanded.delete(label); else this.expanded.add(label); }, { 'aria-expanded': String(expanded) }),
            expanded ? this.list(composer, label, list) : null,
          ]);
        }),
      ];
    },
    options(composer) {
      if (!current(composer, this.before)) return m('span[role=status]', '稿件已变化，请重新打开段落署名。');
      const editing = !!(composer.body.attrs?.post || composer.fields.extWikiProposal);
      const resolving = !!this.matches?.length;
      const replacing = this.rows?.some(p => {
        const old = this.originals.get(p.start);
        return old.id && (old.authors.some(id => !p.authors.includes(id)) || old.anonymous && !p.anonymous);
      });
      const disabled = resolving && this.matches.some(p => !p.choice) || replacing && !this.reason.trim();
      const showTools = this.rows && !resolving;
      return [
        m('.ExtWiki-bylineLine', [
          check('新增正文自动署本人', this.auto, value => { this.auto = value; }),
          check('设为以后默认', this.setDefault, value => { this.setDefault = value; }),
        ]),
        m('small', '包括粘贴的普通正文。引用原文建议使用 > 引文块。'),
        this.error ? m('.ExtWiki-bylineLine[role=status]', [this.error, action('重试', () => this.open(composer, this.trigger))])
          : !this.rows && m('span[role=status]', '正在读取段落…'),
        this.rows && this.paused && m('small[role=status]', this.paused),
        resolving && [m('strong', '核对改写段落的署名'), ...this.choices(this.matches)],
        showTools && this.tools(),
        (editing || replacing || this.before.saved?.bylineReason) && m('input.FormControl', {
          'aria-label': '署名变更理由', placeholder: replacing ? '请说明调整原署名的理由' : '调整原署名的理由（如有）',
          maxlength: 1000, value: this.reason, oninput: e => this.reason = e.target.value,
        }),
        showTools && this.overview(composer),
        m('.ExtWiki-bylineFooter', [
          action('取消', () => this.close(composer)),
          button(resolving ? '确认对应关系' : '应用', () => this.apply(composer), { disabled, className: 'Button--primary' }),
        ]),
      ];
    },
    view({ attrs: { composer } }) {
      const TextEditorButton = flarum.reg.get('core', 'common/components/TextEditorButton');
      const auto = enabled(composer);
      const title = auto ? '段落署名，自动署名已开启' : '段落署名';
      return [
        m(TextEditorButton, { type: 'button', icon: 'fas fa-signature', title, 'aria-label': title, 'data-byline-auto': String(auto),
          popovertarget: this.id, 'aria-controls': this.id, onclick: e => {
            if (!composer.editor) { e.preventDefault(); return; }
            if (this.menu.matches(':popover-open') && this.before) {
              e.preventDefault();
              this.close(composer);
            } else this.open(composer, e.currentTarget);
          } }),
        m('.ExtWiki-bylineMenu', { id: this.id, popover: 'auto', role: 'group', 'aria-label': '段落署名',
          oncreate: ({ dom }) => { this.menu = dom; },
          ontoggle: e => {
            if (e.newState !== 'open') { this.cancel(); return; }
            this.layout = new AbortController();
            const position = () => {
              const box = this.trigger.getBoundingClientRect();
              this.menu.style.setProperty('--byline-left', box.left + 'px');
              this.menu.style.bottom = Math.max(8, Math.min(innerHeight - box.top + 6, innerHeight - this.menu.offsetHeight - 8)) + 'px';
            };
            const observer = new ResizeObserver(position);
            observer.observe(this.menu);
            this.layout.signal.addEventListener('abort', () => observer.disconnect());
            window.addEventListener('resize', position, { signal: this.layout.signal });
            position();
          },
          onkeydown: e => {
            if (e.key === 'Escape') { e.stopPropagation(); e.preventDefault(); this.close(composer); }
            if (e.key === 'Enter' && e.target.tagName === 'INPUT') e.preventDefault();
          },
        }, this.before && this.options(composer)),
      ];
    },
  };

  function review(candidate, base = null, record, confirm) {
    const old = new Map((base?.paragraphs ?? []).map(p => [p.id, p]));
    const pending = new Map();
    for (const item of record?.pendingBylines ?? []) {
      if (!pending.has(item.paragraphId)) pending.set(item.paragraphId, new Set());
      pending.get(item.paragraphId).add(String(item.userId));
    }
    const rows = [];
    const add = (p, prior) => {
      const block = p || prior, status = pending.get(block.id);
      const before = credit(prior), after = credit(p);
      if (!status && (!before && !after || base && before === after && prior?.hash === p?.hash)) return;
      const waiting = p?.authors?.flatMap((id, i) => status?.has(String(id)) ? [p.names?.[i]] : []) ?? [];
      rows.push(m('li', [
        m('.ExtWiki-bylineExcerpt', excerpt((p ? candidate : base).content, block)),
        before && before !== after && m('del', before),
        after && m('span', after),
        status?.size && m('small', '待确认 · ' + (waiting.join('、') || status.size + ' 人')),
        confirm && status?.has(String(app.session.user?.id())) && button('确认本段署名', () => confirm(block.id)),
      ]));
    };
    for (const p of candidate.paragraphs ?? []) {
      add(p, old.get(p.id));
      old.delete(p.id);
    }
    for (const p of old.values()) add(null, p);
    return rows.length || record?.bylineReason ? m('section.ExtWiki-bylineReview', [
      m('strong', base ? '段落署名变更' : '段落署名'),
      record?.bylineReason && m('p', '变更理由 · ' + record.bylineReason),
      m('ul', rows),
    ]) : null;
  }

  function project(mount, data, { autoByline, content }) {
    const rows = data.paragraphs.filter(p => credit(p) || autoByline && eligible(p));
    const show = limit => {
      const paragraphs = rows.slice(0, limit).map(p => autoByline && eligible(p) ? { ...p, names: ['本人 · 自动'] } : p);
      m.render(mount, [
        data.autoReason ? m('p', data.autoReason) : null,
        data.paragraphs.some(unresolved) ? m('p', '请在「段落署名」中核对改写段落。') : null,
        review({ content, paragraphs }),
        rows.length > limit ? action('显示更多署名 · 余 ' + (rows.length - limit) + ' 段', () => show(limit + 24)) : null,
      ]);
    };
    show(12);
  }

  const previews = new WeakMap();
  function previewNotes(root, composer) {
    const previous = previews.get(root);
    clearTimeout(previous?.timer);
    previous?.mount.remove();
    if (!typeOf(composer)) return;
    const before = snapshot(composer);
    before.state.previewRoot = root;
    if (!before.autoByline && !before.saved?.paragraphs?.length && !before.target.entryId && !before.target.proposalId) return;
    const mount = node('div', 'ExtWiki-previewNotes');
    const state = { mount };
    previews.set(root, state);
    root.append(mount);
    const active = () => mount.isConnected && current(composer, before);
    const draw = async () => {
      if (!active()) return;
      try {
        const data = await preview(before);
        if (active()) project(mount, data, before);
      } catch {
        if (active()) m.render(mount, ['署名预览暂不可用。', action('重试', draw)]);
      }
    };
    if (before.state.last?.content === before.content) draw();
    else state.timer = setTimeout(draw, 300);
  }

  window.ExtWikiBylines = { render, Menu, serialize, serializeDraft, restoreDraft, dirty, manualDirty, submission, review, previewNotes };
})();

module.exports = {};
