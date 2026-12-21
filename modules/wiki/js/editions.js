(() => {
  'use strict';
  const core = name => flarum.reg.get('core', name);
  const api = path => app.forum.attribute('apiUrl') + '/ext/wiki' + path;
  const request = (path, body, method = body ? 'POST' : 'GET') => app.request({
    url: api(path), method, body, background: true, errorHandler() {},
  }).then(r => r.data);
  const manage = () => app.forum.attribute('extCanPublishDocuments');
  const index = (id, manuscript) => id ? app.route('ext.wiki.editions', { catalogue: id, ...(manuscript && { manuscript }) }) : app.route('ext.wiki.desk');
  const versionLabel = row => [row.issueLabel || row.issueDate, '第 ' + row.number + ' 版'].filter(Boolean).join(' · ');
  const read = (version, entry) => app.route(entry ? 'ext.wiki.edition.page' : 'ext.wiki.edition', { version, ...(entry && { entry }) });
  const listUrl = list => list?.url || app.route('ext.wiki.publications', list?.params || {});
  function listOrigin(catalogueId, manuscriptId) {
    const origin = window.ExtPublicationState('list').last;
    if (origin && origin.catalogueId === catalogueId && origin.manuscriptId === manuscriptId) return origin;
  }
  function rememberOrigin(event, book, list, state) {
    if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    const anchor = event.target.closest('a');
    const { catalogueId, manuscriptId, editionId } = book;
    if (!anchor || (!anchor.pathname.startsWith(read(editionId)) &&
        anchor.href !== new URL(index(catalogueId, manuscriptId), location.href).href)) return;
    const origin = { ...list, catalogueId, manuscriptId };
    // A list page may have more cards than the navigation cache. Refresh the card we leave from.
    const current = window.ExtPublicationState(editionId);
    if (state && current !== state) Object.assign(current, state);
    current.list = origin;
    window.ExtPublicationState('list').last = origin;
  }
  const link = (href, label, className = '', attrs = {}) => m(core('common/components/Link'), { href, className, ...attrs }, label);
  const action = (text, onclick, disabled = false) => m('button.Button[type=button]', { onclick, disabled }, text);
  const failure = e => ({
    edition_pending: '正在生成上一版，请稍后再试。',
    export_scope_too_large: '收录内容超过单册限制，请调整规则或分卷出版。',
    publication_plan_changed: '发布计划或发布者已有变更，请重新确认计划。',
    publication_review_required: '来源已改变，请核对内容后重新预览。',
    catalogue_conflict: '目录已在别处修改，请重新打开。',
    export_preview_changed: '收录内容已更新，请重新预览目录。',
    export_access_changed: '部分内容或图片已不可用。',
    export_anchor_mismatch: '段落与署名不匹配，请检查相关条目。',
    correction_target_missing: '找不到所选位置，请刷新后重试。',
    correction_changed: '勘误已有新进展，请刷新处理记录。',
    correction_version_invalid: '该版未收录本篇修订，请核对版号。',
    invalid_field: '请检查填写的内容和版号。',
    edition_unavailable: '此版本暂不可用，或你没有阅读权限。',
  })[e?.response?.errors?.[0]?.code] ?? '操作失败，请重试。';
  class Archive {
    oninit({ attrs }) {
      this.catalogue = attrs.catalogue;
      this.actor = app.session.user;
      this.items = [];
    }
    onremove() { this.gone = true; }
    async load() {
      if (this.busy) return;
      this.busy = true;
      this.error = false;
      try {
        const params = new URLSearchParams({ view: 'books', catalogueId: this.catalogue });
        if (this.next) params.set('cursor', this.next);
        const result = await request('/publications?' + params);
        if (this.gone || this.actor !== app.session.user) return;
        this.items.push(...result.items);
        this.next = result.next;
        this.subscribed = result.subscribed;
        this.loaded = true;
      } catch { this.error = true; }
      finally { this.busy = false; if (!this.gone) m.redraw(); }
    }
    async subscribe() {
      if (this.busy) return;
      this.busy = true;
      try {
        const result = await request('/catalogues/' + this.catalogue + '/subscription', { subscribed: !this.subscribed }, 'PUT');
        if (this.gone || this.actor !== app.session.user) return;
        this.subscribed = result.subscribed;
        app.alerts.show({ type: 'success' }, this.subscribed ? '已订阅，新刊发行时会收到站内提醒。' : '已取消订阅。');
      } catch (e) { if (!this.gone) app.alerts.show({ type: 'error' }, failure(e)); }
      finally { this.busy = false; if (!this.gone) m.redraw(); }
    }
    view({ attrs }) {
      if (this.catalogue !== attrs.catalogue || this.actor !== app.session.user) return null;
      return m('section.ExtPress-archive', [
        m('.ExtPress-actions', [
          m('button.Button.Button--link[type=button]', {
            'aria-expanded': String(!!this.open),
            onclick: () => {
              this.open = !this.open;
              if (this.open && !this.loaded) this.load();
            },
          }, this.open ? '收起往期' : this.actor ? '往期与订阅' : '往期'),
          this.open && this.actor && this.loaded && action(this.subscribed ? '取消订阅' : '订阅新刊', () => this.subscribe(), this.busy),
        ]),
        this.open && m('.ExtPress-issues', [
          m('div', this.items.map(row => m('.ExtEditions-row', { key: row.editionId }, [
            link(read(row.editionId), versionLabel(row)),
            row.editionId === attrs.edition && m('small', '正在阅读'),
            m('a.Button.Button--link', { href: api('/releases/' + row.editionId + '/pdf?inline=1'), target: '_blank', rel: 'noopener' }, '查看 PDF'),
          ]))),
          this.error ? action('重试', () => this.load()) : this.busy ? m('small[role=status]', '正在读取…')
            : this.next ? action('更多往期', () => this.load()) : !this.items.length && m('p', '暂无可读刊期。'),
        ]),
      ]);
    }
  }

  // Store only identifiers and the ordinal. Keeping them beyond this tab is opt-in per edition.
  class ReadingPosition {
    constructor(version) {
      this.owner = app.session.user;
      this.key = 'ext-reading:' + (this.owner?.id() || 'guest') + ':' + version;
      for (const storage of ['localStorage', 'sessionStorage']) {
        try {
          const saved = JSON.parse(window[storage].getItem(this.key));
          if (storage === 'localStorage' && saved?.persistent === true) this.persistent = true;
          if (!/^[1-9]\d*$/.test(saved?.entry) || (saved.anchor &&
              (typeof saved.anchor !== 'string' || !saved.anchor.startsWith('doc-' + saved.entry + '-')))) continue;
          this.saved = saved;
          this.persistent ||= storage === 'localStorage';
          break;
        } catch {}
      }
    }
    remember(entry, anchor, position) {
      if (this.owner !== app.session.user || this.saved?.entry === entry && this.saved.anchor === anchor && this.saved.position === position) return;
      this.saved = { entry, anchor, position };
      const value = JSON.stringify(this.saved);
      try { sessionStorage.setItem(this.key, value); } catch {}
      if (this.persistent) {
        try { localStorage.setItem(this.key, value); } catch {}
      }
    }
    persist(enabled) {
      try {
        if (enabled) localStorage.setItem(this.key, JSON.stringify(this.saved ?? { persistent: true }));
        else localStorage.removeItem(this.key);
        this.persistent = enabled;
      } catch { app.alerts.show({ type: 'warning' }, '无法更改本机进度设置，请检查浏览器存储权限。'); }
    }
  }

  window.ExtWikiEditions = { request, index, failure, manage, versionLabel, Archive, ReadingPosition, rememberOrigin };

  app.initializers.add('local-ext-wiki-editions', () => {
    const Page = core('common/components/Page');
    class Library extends Page {
      oninit(vnode) {
        super.oninit(vnode);
        app.setTitle('版本记录');
        this.catalogue = m.route.param('catalogue');
        this.manuscript = m.route.param('manuscript');
        this.origin = listOrigin(this.catalogue, this.manuscript);
        this.items = [];
        if (this.catalogue) this.load();
      }
      onremove(vnode) { this.gone = true; super.onremove(vnode); }
      async load(before) {
        if (this.loading) return;
        this.loading = true;
        this.error = false;
        try {
          const args = new URLSearchParams();
          if (this.manuscript) args.set('manuscriptId', this.manuscript);
          if (before) args.set('before', before);
          const result = await request('/catalogues/' + this.catalogue + '/releases?' + args);
          if (this.gone) return;
          this.canManage = result.canManage;
          this.publish = result.publish;
          this.items = before ? [...this.items, ...result.items] : result.items;
          this.next = result.next;
        } catch (e) { this.error = failure(e); }
        finally { this.loading = false; if (!this.gone) m.redraw(); }
      }
      async change(row, op) {
        if (this.busy) return;
        if (op === 'promote' && !window.confirm('将此版设为这一册的当前版本？')) return;
        if (op === 'withdraw' && !window.confirm('撤下这份已发行版本？读者将无法通过原链接阅读或下载它。')) return;
        this.busy = true;
        try {
          await request('/releases/' + row.id + '/' + op, {});
          if (this.gone) return;
          app.alerts.show({ type: 'success' }, op === 'promote' ? '已切换当前版本。' : op === 'withdraw' ? '已撤下这一版。' : '已重新提交章节生成任务。');
          await this.load();
        } catch (e) { app.alerts.show({ type: 'error' }, failure(e)); }
        finally { this.busy = false; if (!this.gone) m.redraw(); }
      }
      view() {
        return m('main.container.ExtPage.ExtEditions', [
          m('header.ExtEditions-head', [
            m('h1', '版本记录'),
            m('.ExtEditions-actions', [
              link(listUrl(this.origin), '返回' + (this.origin?.name || '刊物'), 'Button Button--link'),
              this.manuscript && link(index(this.catalogue), '全部期次', 'Button Button--link'),
              this.canManage && link(app.route('ext.wiki.desk', { catalogue: this.catalogue }), '编务', 'Button'),
            ]),
          ]),
          this.items.map(r => m('.ExtEditions-row', { key: r.id }, [
            m('div', [
              m('strong', link(read(r.id), r.title + ' · ' + versionLabel(r))),
              m('small', (r.current ? '当前版本' : '历史版本') + ' · ' + new Date(r.publishedAt).toLocaleDateString()),
              r.note && m('small', r.note),
            ]),
            m('.ExtEditions-actions', [
              this.canManage && link(app.route('ext.wiki.manuscript', { publication: this.catalogue, manuscript: r.manuscriptId }), '前往稿本', 'Button Button--link'),
              this.publish && !r.current && action('设为当前版', () => this.change(r, 'promote'), this.busy),
              this.publish && action('撤下此版', () => this.change(r, 'withdraw'), this.busy),
              this.publish && r.failedChapters?.map(chapter =>
                action('重试「' + chapter.title + '」', () => this.change(r, 'chapters/' + chapter.id + '/retry'), this.busy)),
            ]),
          ])),
          this.error ? m('p', [this.error, action('重试', () => this.load(this.next))])
            : this.loading ? m(core('common/components/LoadingIndicator'))
            : this.next ? action('加载更多', () => this.load(this.next)) : !this.items.length && m('p', '暂无已发行版本。'),
        ]);
      }
    }

    const tool = (icon, label, onclick) => m('button.Button.Button--link[type=button]', { onclick },
      [m('i.icon.fas[aria-hidden=true]', { className: 'fa-' + icon }), ' ' + label]);
    const panels = { search: '搜索本版', references: '本版引用', corrections: '勘误与反馈', copy: '引用这一版',
      contents: '章节目录', more: '阅读工具' };
    const statuses = { received: '已收到', accepted: '已采纳，待出版', resolved: '已修复', closed: '已处理' };
    const shorten = (text, length) => text.length > length ? text.slice(0, length) + '…' : text;
    const replyTarget = anchor => /^doc-\d+-reply-\d+/.exec(anchor)?.[0];
    const elementOf = node => node.nodeType === Node.ELEMENT_NODE ? node : node.parentElement;

    class Reader extends Page {
      oninit(vnode) {
        super.oninit(vnode);
        this.version = m.route.param('version');
        this.entry = m.route.param('entry');
        this.base = '/releases/' + this.version;
        this.progress = new ReadingPosition(this.version);
        this.state = window.ExtPublicationState(this.version);
        this.sections = [];
        this.targets = [];
        this.query = this.state.query || '';
        this.message = '';
        this.sequence = 0;
        this.mobile = window.matchMedia('(max-width: 767px)');
        this.onLayout = () => m.redraw();
        this.mobile.addEventListener('change', this.onLayout);
        this.onHistory = () => {
          if (location.pathname === read(this.version, this.edition.page.id) ||
              (!this.entry && location.pathname === read(this.version))) this.scrollTo(location.hash.slice(1));
        };
        this.onScroll = () => {
          const y = window.scrollY;
          if (y > this.previousY + 2 && y > 180) this.controls?.classList.add('is-scrolling');
          else if (y < this.previousY || y < 180) this.controls?.classList.remove('is-scrolling');
          this.previousY = y;
          clearTimeout(this.scrollTimer);
          this.scrollTimer = setTimeout(() => {
            this.controls?.classList.remove('is-scrolling');
            this.track();
          }, 240);
        };
        this.onSelection = () => {
          clearTimeout(this.selectionTimer);
          this.selectionTimer = setTimeout(() => this.captureSelection(), 160);
        };
        this.load();
      }
      onremove(vnode) {
        this.gone = true;
        this.sequence++;
        window.ExtWikiReviews.cleanup();
        clearTimeout(this.selectionTimer);
        clearTimeout(this.scrollTimer);
        this.mobile.removeEventListener('change', this.onLayout);
        window.removeEventListener('scroll', this.onScroll);
        window.removeEventListener('popstate', this.onHistory);
        document.removeEventListener('selectionchange', this.onSelection);
        super.onremove(vnode);
      }
      async load() {
        this.error = null;
        try {
          const result = await request(this.base + (this.entry ? '/entries/' + this.entry : ''));
          if (this.gone || this.progress.owner !== app.session.user) return;
          if (!result.page) { this.error = '此版本暂不可用。'; return; }
          this.edition = result;
          this.onIntro = !!result.introduction && (!location.hash || location.hash === '#intro');
          this.state.list = listOrigin(result.catalogueId, result.manuscriptId) || this.state.list;
          this.order = result.outline.flatMap(c => c.items);
          this.position = this.order.findIndex(r => r.id === result.page.id);
          this.titles = new Map(this.order.map(r => [r.id, r.title]));
          this.title = this.titles.get(result.page.id);
          app.setTitle(this.title + ' · ' + result.title);
          const saved = this.progress.saved;
          if (!this.entry && !location.hash && this.titles.has(saved?.entry) &&
              (saved.entry !== result.page.id || saved.anchor)) this.resume = saved;
        } catch (e) { this.error = failure(e); }
        finally { if (!this.gone) m.redraw(); }
      }
      remember(anchor = '') {
        this.progress.remember(this.edition.page.id, anchor, this.position + 1);
      }
      // The published top-level blocks are in reading order. Inspect only O(log n) boxes at scroll rest.
      track(target) {
        if (this.gone || !this.root?.isConnected || this.panel) return;
        // Near the end of a page, scrolling can stop well before the requested paragraph.
        // Keep the explicit target until the viewport actually moves from that position.
        if (!target && window.scrollY === this.jumpY) return;
        this.jumpY = target ? window.scrollY : undefined;
        const edge = target ? target.getBoundingClientRect().top
          : Math.max(0, document.getElementById('header')?.getBoundingClientRect().bottom || 0)
          + (this.controls?.offsetHeight || 0) + 28;
        const onIntro = !!this.intro && (target ? target === this.intro : this.intro.getBoundingClientRect().bottom > edge);
        if (this.onIntro !== onIntro) { this.onIntro = onIntro; m.redraw(); }
        if (onIntro) return;
        const active = nodes => {
          let lo = 0, hi = nodes.length;
          while (lo < hi) {
            const mid = (lo + hi) >>> 1;
            if (nodes[mid].getBoundingClientRect().top <= edge) lo = mid + 1;
            else hi = mid;
          }
          return nodes[lo - 1]?.id;
        };
        const heading = active(this.headings);
        if (heading !== this.highlight) { this.highlight = heading; m.redraw(); }
        const block = target ? (target.id === this.top ? '' : target.id) : active(this.blocks);
        // Leave the previous-visit shortcut in place until used. Removing it on scroll shifts the text.
        if (!this.resume || block) this.remember(block);
      }
      scrollTo(anchor) {
        if (!this.root?.isConnected) return;
        const article = this.root.closest('article');
        const start = !anchor && location.pathname === read(this.version);
        const target = anchor ? document.getElementById(anchor) : (start && this.intro || article);
        if (!target || (target !== this.intro && target !== article && !this.root.contains(target))) {
          app.alerts.show({ type: 'warning' }, '本版未找到此处。');
          return;
        }
        if (start || (!this.intro && target === article)) {
          window.scrollTo({ top: 0, left: 0, behavior: 'instant' });
        } else {
          target.scrollIntoView({ block: 'start', behavior: 'instant' });
          if (!target.hasAttribute('tabindex') && target.tagName !== 'A') target.tabIndex = -1;
          target.focus({ preventScroll: true });
        }
        this.track(target);
      }
      jump(entry, anchor, event, after) {
        if (event && (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0)) return;
        event?.preventDefault();
        if (this.panel === 'search') this.state.hit = { entry, anchor, after };
        this.close();
        this.resume = null;
        const href = read(this.version, entry) + (anchor ? '#' + anchor : '');
        if (entry !== this.edition.page.id && !(anchor === 'intro' && this.intro)) { m.route.set(href); return; }
        history.pushState(history.state, '', href);
        m.redraw();
        requestAnimationFrame(() => this.scrollTo(anchor));
      }
      destination(entry, anchor, text, attrs, after) {
        const href = read(this.version, entry) + (anchor ? '#' + anchor : '');
        return m('a', { href, onclick: event => this.jump(entry, anchor, event, after), ...attrs }, text);
      }
      article(root) {
        this.root = root;
        const { id, page } = this.edition;
        this.top = 'doc-' + page.id;
        // Anchors come from the edition, before the byline renderer adds any wrappers.
        this.blocks = root.querySelectorAll(':scope > [id], .ExtRead-reply > [id]');
        this.replies = new Map(Array.from(root.querySelectorAll('.ExtRead-replyCredit'), credit =>
          [credit.id, credit.parentElement.dataset]));
        this.targets = Array.from(root.querySelectorAll('[id]:not(a):not(.ExtRead-replyTitle)'), block => {
          const reply = this.replies.get(replyTarget(block.id));
          const label = reply ? '第 ' + reply.number + ' 楼 · ' : '';
          return { anchor: block.id, text: label + shorten(block.textContent.replace(/\s+/g, ' ').trim() || '插图', 48) };
        });
        this.headings = root.querySelectorAll('h1[id],h2[id],h3[id],h4[id],h5[id],h6[id],.ExtRead-replyTitle');
        this.sections = Array.from(this.headings, h => ({
          anchor: h.id, text: h.textContent, level: h.matches('div') ? 0 : Math.max(0, Number(h.tagName[1]) - 3),
        }));
        root.querySelectorAll('a[href^="#doc-"]').forEach(a => {
          const match = /^#doc-(\d+)(-.*)?$/.exec(a.hash);
          if (!match) return;
          const anchor = match[2] ? a.hash.slice(1) : '';
          a.href = read(id, match[1]) + (anchor ? '#' + anchor : '');
          a.onclick = event => this.jump(match[1], anchor, event);
        });
        window.ExtWikiBylines.render(root, page.bylines, this.top + '-s-', read(id, page.id));
        this.names = root.querySelector('.ExtWiki-toggleNames');
        window.addEventListener('popstate', this.onHistory);
        window.addEventListener('scroll', this.onScroll, { passive: true });
        document.addEventListener('selectionchange', this.onSelection);
        m.redraw();
        requestAnimationFrame(() => this.scrollTo(location.hash.slice(1)));
      }
      captureSelection() {
        if (this.gone || this.panel) return;
        const selection = window.getSelection();
        let picked;
        if (selection?.rangeCount && !selection.isCollapsed) {
          const range = selection.getRangeAt(0);
          const block = elementOf(range.startContainer)?.closest('[id]:not(a)');
          const end = elementOf(range.endContainer)?.closest('[id]:not(a)');
          if (block && end && this.root.contains(block) && this.root.contains(end)
            && block.id.startsWith(this.top + '-') && !block.matches('.ExtRead-replyTitle')
            && block.closest('.ExtRead-reply') === end.closest('.ExtRead-reply')) {
            const bounds = range.getBoundingClientRect();
            // Corrections are checked against one indexed block. Quotes can span the same source.
            const first = range.cloneRange();
            if (!block.contains(range.endContainer)) first.setEnd(block, block.childNodes.length);
            const quote = selection.rangeCount === 1 ? selection.toString() : range.toString();
            picked = { anchor: block.id, text: first.toString().trim().replace(/\s+/g, ' ').slice(0, 180),
              quote: shorten(quote.trim().replace(/\s+/g, ' '), 80),
              above: bounds.top > window.innerHeight / 2 ? bounds.top + 'px' : null };
          }
        }
        if (picked || this.picked) { this.picked = picked; m.redraw(); }
      }
      async cite(picked, bib = false) {
        this.close();
        const { title, number, page } = this.edition;
        const url = new URL(read(this.version, page.id), location.href);
        if (picked) url.hash = picked.anchor;
        const quote = picked?.quote ? '「' + picked.quote + '」\n' : '';
        const reply = this.replies.get(replyTarget(picked?.anchor));
        const source = reply ? this.title + ' · 第 ' + reply.number + ' 楼' : this.title;
        this.citation = bib ? window.ExtDocumentBlocks.bibtex({ title: source, authors: reply ? [reply.author] : [],
          book: title, version: this.version, number, entry: page.id, anchor: picked?.anchor, url: url.href,
          date: this.edition.publishedAt?.slice(0, 10) })
          : quote + [title, versionLabel(this.edition), source, reply?.author].filter(Boolean).join(' · ') + '\n' + url.href;
        try {
          await navigator.clipboard.writeText(this.citation);
          app.alerts.show({ type: 'success' }, bib ? '已复制 BibTeX。' : '已复制出处和本版链接。');
        } catch { this.open('copy'); }
      }
      open(panel, picked) {
        this.close();
        this.panel = panel;
        const draft = panel === 'corrections' && this.message.trim() && this.draftLocation;
        this.target = draft ? draft.anchor : picked?.anchor || '';
        this.context = draft ? draft.text : picked?.text || '';
        this.otherLocation = draft && picked && this.target !== picked.anchor ? picked : null;
        this.picked = null;
        this.results = null;
        this.problem = null;
        this.submitError = null;
        this.review = null;
        if (panel === 'references' || panel === 'corrections') this.fetchPanel();
        if (panel === 'search' && this.query.trim()) this.fetchPanel(this.state.hit?.after);
      }
      close() {
        if (this.panel === 'corrections') this.draftLocation = { anchor: this.target, text: this.context };
        this.sequence++;
        this.panel = null;
        this.pending = false;
        this.picked = null;
      }
      async panelPage(panel, after) {
        if (panel === 'search') {
          const { data, meta } = await window.ExtWikiSearch({ edition: this.version, q: this.query.trim() }, after);
          return {
            items: data.map(hit => ({ entry: hit.entryId, anchor: hit.anchor, text: hit.snippet, replyCredit: hit.replyCredit, after })),
            next: meta.nextCursor,
          };
        }
        const params = new URLSearchParams();
        if (after) params.set('after', after);
        if (panel === 'references') {
          params.set('entry', this.edition.page.id);
          if (this.target) params.set('anchor', this.target);
        }
        return request(this.base + '/' + panel + (params.size ? '?' + params : ''));
      }
      async fetchPanel(after) {
        const seq = ++this.sequence;
        this.pending = true;
        this.problem = null;
        this.review = null;
        if (!after) this.results = null;
        if (this.panel === 'search') this.state.query = this.query;
        try {
          const data = await this.panelPage(this.panel, after);
          if (seq !== this.sequence) return;
          if (after && this.results) {
            this.results.items.push(...data.items);
            data.items = this.results.items;
          }
          this.results = data;
        } catch (e) {
          if (seq !== this.sequence) return;
          if ([403, 404].includes(Number(e?.status))) this.results = null;
          this.problem = failure(e);
        } finally {
          if (seq === this.sequence) { this.pending = false; m.redraw(); }
        }
      }
      async submit(review) {
        if (this.saving) return;
        const seq = ++this.sequence;
        if (review) review.problem = null;
        else this.submitError = null;
        this.pending = false;
        this.saving = true;
        try {
          if (review) {
            const { revision, status, reply, proposalId, number } = review;
            const body = { revision, status, reply };
            if (status === 'resolved') body.number = Number(number);
            if (this.results.canLinkProposal && review.changedLink) body.proposalId = proposalId || null;
            await request('/corrections/' + review.id, body, 'PATCH');
          } else {
            await request(this.base + '/corrections', {
              entry: this.edition.page.id, anchor: this.target || this.top,
              message: this.message.trim(), selection: this.context,
            });
            this.message = '';
            this.draftLocation = null;
            this.otherLocation = null;
          }
          app.alerts.show({ type: 'success' }, review ? '已更新处理记录。' : '已将勘误私下交给维护者。');
          if (seq === this.sequence) await this.fetchPanel();
        } catch (e) {
          if (seq !== this.sequence) app.alerts.show({ type: 'error' }, failure(e));
          else if (review) review.problem = failure(e);
          else this.submitError = failure(e);
        } finally { this.saving = false; if (!this.gone) m.redraw(); }
      }
      positionSelector() {
        return m('select.FormControl[aria-label=选择位置]', {
          value: this.target, disabled: this.saving,
          onchange: e => {
            this.target = e.target.value;
            this.context = '';
            this.otherLocation = null;
            if (this.panel === 'references') this.fetchPanel();
          },
        }, [
          m('option[value=""]', '整篇 · ' + this.title),
          this.targets.map((row, i) => m('option', { value: row.anchor }, (i + 1) + '　' + row.text)),
        ]);
      }
      async loadProposals(review) {
        if (review.loading) return;
        review.loading = true;
        review.failed = false;
        const query = new URLSearchParams({ entryId: review.entry });
        if (review.cursor) query.set('before', review.cursor);
        try {
          const result = await app.request({ url: api('/proposals?' + query), background: true, errorHandler() {} });
          for (const item of result.data) review.options.set(item.id, item);
          review.cursor = result.meta.nextCursor;
        } catch (e) {
          review.failed = ![403, 404].includes(Number(e.status));
        } finally {
          review.loading = false;
          if (this.review === review && !this.gone) m.redraw();
        }
      }
      proposalSelector(r) {
        if (!r.options.size && !r.proposalId && !r.failed && !r.loading) return null;
        const states = { open: '开放中', closed: '已关闭', merged: '已合并' };
        return m('.ExtRead-form', [
          m('select.FormControl[aria-label=关联本篇提案]', {
            value: r.proposalId || '', onchange: e => { r.proposalId = e.target.value; r.changedLink = true; },
          }, [
            m('option[value=""]', r.loading ? '正在查找本篇提案…' : '不关联提案'),
            r.proposalId && !r.options.has(r.proposalId) && m('option', { value: r.proposalId }, '#' + r.proposalId),
            Array.from(r.options.values(), item => m('option', { value: item.id },
              '#' + item.id + ' · ' + states[item.status] + ' · ' + (item.summary || item.title))),
          ]),
          (r.failed || r.cursor) && action(r.failed ? '重新查找提案' : '更多提案', () => this.loadProposals(r), r.loading),
          r.proposalId && link(app.route('ext.wiki.proposal', { id: r.proposalId }), '核对所选提案'),
        ]);
      }
      reviewForm() {
        const r = this.review;
        return m('form.ExtRead-form', { onsubmit: e => { e.preventDefault(); this.submit(r); } }, [
          m('select.FormControl[aria-label=处理状态]', { value: r.status, onchange: e => r.status = e.target.value },
            Object.entries(statuses).map(([value, label]) => m('option', { value }, label))),
          r.status === 'resolved' && m('input.FormControl[type=number][required]', {
            'aria-label': '修复版号', placeholder: '已核对修订内容的新版版号', min: this.edition.number + 1,
            value: r.number, oninput: e => r.number = e.target.value,
          }),
          this.results.canLinkProposal && !replyTarget(r.anchor) && this.proposalSelector(r),
          m('textarea.FormControl[rows=2][maxlength=500]', {
            'aria-label': '处理说明', placeholder: '处理说明（提交人可见）', value: r.reply, oninput: e => r.reply = e.target.value,
          }),
          r.problem && m('p.ExtRead-error[role=alert]', r.problem),
          m('.ExtEditions-actions', [
            m('button.Button.Button--primary[type=submit]', { disabled: this.saving }, this.saving ? '保存中…' : '保存处理记录'),
            action('取消', () => this.review = null, this.saving),
          ]),
        ]);
      }
      correction(row) {
        return m('section.ExtRead-record', [
          m('.ExtEditions-head', [
            this.destination(row.entry, row.anchor, this.titles.get(row.entry)),
            m('small', [new Date(row.createdAt).toLocaleDateString(), ' · ', statuses[row.status]]),
          ]),
          row.replyCredit && m('small.ExtEditions-meta', row.replyCredit),
          row.context && m('blockquote', row.context),
          m('p', row.message),
          row.reply && m('p.ExtEditions-meta', '处理说明　' + row.reply),
          m('.ExtEditions-actions', [
            row.resolved && link(read(row.resolved.id, row.entry), '查看第 ' + row.resolved.number + ' 版修订'),
            row.proposalId && link(app.route('ext.wiki.proposal', { id: row.proposalId }), '提案 #' + row.proposalId),
            this.results.canReview && link(app.route('discussion', { id: row.entry }), '查看原帖'),
            this.results.canReview && this.review?.id !== row.id && action('处理', () => {
              this.review = { ...row, number: row.resolved?.number || '', options: new Map() };
              if (this.results.canLinkProposal && !replyTarget(row.anchor)) this.loadProposals(this.review);
            }, this.saving),
          ]),
          this.review?.id === row.id && this.reviewForm(),
        ]);
      }
      panelBody() {
        const { panel, results } = this;
        if (panel === 'contents') return this.nav(true);
        if (panel === 'more') return this.more();
        if (panel === 'copy') return m('textarea.FormControl[readonly][rows=5][aria-label=复制引用]', {
          value: this.citation, oncreate: ({ dom }) => requestAnimationFrame(() => dom.select()),
        });
        return [
          panel === 'search' && m('form.ExtRead-search', {
            onsubmit: event => {
              event.preventDefault();
              this.state.hit = null;
              if (this.query.trim()) this.fetchPanel();
            },
          }, [
            m('input.FormControl[type=search][maxlength=100][autofocus][aria-label=搜索本版]', {
              value: this.query, placeholder: '搜索标题与正文', oninput: e => {
                this.query = e.target.value;
                this.state.hit = null;
                this.state.query = '';
                this.sequence++;
                this.results = null;
                this.pending = false;
                this.problem = null;
              },
            }),
            m('button.Button.Button--primary[type=submit]', { disabled: !this.query.trim() || this.pending }, '搜索'),
          ]),
          panel === 'references' && this.positionSelector(),
          panel === 'corrections' && m('form.ExtRead-form', {
            onsubmit: e => { e.preventDefault(); if (this.message.trim()) this.submit(); },
          }, [
            m('small', [versionLabel(this.edition), ' · ', this.title]),
            this.positionSelector(),
            this.context && m('blockquote', this.context),
            this.otherLocation && action('改用这次选中的段落', () => {
              this.target = this.otherLocation.anchor;
              this.context = this.otherLocation.text;
              this.otherLocation = null;
            }, this.saving),
            m('textarea.FormControl[rows=3][maxlength=3000][required][aria-label=勘误建议]', {
              value: this.message, disabled: this.saving, placeholder: '描述问题与修改建议。', oninput: e => this.message = e.target.value,
            }),
            m('small', '私下提交，仅你和维护者可见。'),
            m('.ExtEditions-actions', [
              m('button.Button.Button--primary[type=submit]', { disabled: this.saving || !this.message.trim() },
                this.saving && !this.review ? '提交中…' : '提交勘误'),
              link(app.route('discussion', { id: this.edition.page.id }), '到原帖公开讨论', 'Button Button--link'),
            ]),
          ]),
          this.submitError && m('p.ExtRead-error[role=alert]', [this.submitError, ' 填写内容已保留。']),
          this.problem && m('p.ExtRead-error[role=alert]', [this.problem, action('重试', () => this.fetchPanel(results?.next))]),
          results && panel === 'corrections' && m('h3', results.canReview ? '本版勘误' : '我的勘误'),
          results && results.items.map(row => {
            if (panel === 'corrections') return this.correction(row);
            const hit = panel === 'search' && this.state.hit;
            const current = hit && hit.entry === row.entry && hit.anchor === row.anchor;
            return this.destination(row.entry, row.anchor, [m('strong', this.titles.get(row.entry)),
              row.replyCredit && row.replyCredit !== row.text && m('small.ExtEditions-meta', row.replyCredit), m('span', row.text)], {
              className: 'ExtRead-result', 'aria-current': current ? 'location' : null,
              oncreate: ({ dom }) => {
                if (current) requestAnimationFrame(() => dom.isConnected && dom.scrollIntoView({ block: 'nearest' }));
              },
            }, row.after);
          }),
          results && !results.items.length && m('p.ExtEditions-meta[role=status]', {
            search: '本版中没有找到相关内容。', references: '本版暂无指向这里的引用。', corrections: '还没有勘误记录。',
          }[panel]),
          this.pending ? m(core('common/components/LoadingIndicator')) : !this.problem && results?.next &&
            action('加载更多', () => this.fetchPanel(results.next), this.saving),
        ];
      }
      dialog() {
        if (!this.panel) return null;
        return m('dialog.ExtRead-dialog[aria-labelledby=ExtRead-title]', {
          key: this.panel,
          oncreate: ({ dom }) => {
            dom.showModal();
            if (this.panel === 'contents') dom.querySelector('a[aria-current]')?.scrollIntoView({ block: 'center' });
          },
          oncancel: e => { if (this.saving) e.preventDefault(); else this.close(); },
          onbeforeremove: ({ dom }) => dom.close(),
          onclick: event => { if (!this.saving && event.target === event.currentTarget) this.close(); },
        }, m('.ExtRead-inner', [
          m('header.ExtEditions-head', [
            m('h2#ExtRead-title', panels[this.panel]),
            m('button.Button.Button--icon[type=button][aria-label=关闭]', { disabled: this.saving, onclick: () => this.close() },
              m('i.icon.fas.fa-times[aria-hidden=true]')),
          ]),
          this.panelBody(),
        ]));
      }
      nav(mobile = false) {
        const { page, outline } = this.edition;
        const tab = (name, local) => m('button.Button.Button--link[type=button]', {
          'aria-pressed': String(!!this.local === local), onclick: () => this.local = local,
        }, name);
        return m('nav.ExtEditions-contents', { 'aria-label': '章节目录' }, [
          m('div', { id: mobile ? 'ExtRead-mobileChapters' : 'ExtEditions-chapters' }, [
            this.sections.length > 0 && m('.ExtRead-tabs', [tab('全书', false), tab('本篇', true)]),
            !this.local && this.edition.hasIntroduction &&
              this.destination(null, 'intro', '编者按', { 'aria-current': this.onIntro ? 'location' : undefined }),
            this.local ? this.sections.map(h => this.destination(page.id, h.anchor, h.text, {
              style: { marginInlineStart: h.level * .6 + 'rem' },
              'aria-current': this.highlight === h.anchor ? 'location' : undefined,
            })) : outline.map(c => m('.ExtRead-group', { style: { marginInlineStart: (c.depth || 0) * .65 + 'rem' } }, [
              c.title && m('h3', c.title),
              c.items.map(item => this.destination(item.id, '', item.title, {
                'aria-current': !this.onIntro && page.id === item.id ? 'page' : undefined,
              })),
            ])),
          ]),
        ]);
      }
      tools(picked = null) {
        const positions = this.edition.page.pdfPositions;
        const target = picked?.anchor || this.highlight || this.top;
        const page = positions?.[target] || positions?.[replyTarget(target)] || (!picked && positions?.[this.top]);
        return [
          page && m('a.Button.Button--link', { target: '_blank', rel: 'noopener', href: api(this.base + '/pdf?inline=1#page=' + page) }, 'PDF 第 ' + page + ' 页'),
          tool('quote-right', '引用这一版', () => this.cite(picked)),
          tool('book', 'BibTeX', () => this.cite(picked, true)),
          tool('link', '反链', () => this.open('references', picked)),
          app.session.user && tool('comment-alt', '勘误', () => this.open('corrections', picked)),
        ];
      }
      more() {
        const { id, page, catalogueId, manuscriptId, note } = this.edition;
        const published = this.order[this.position]?.revisionId;
        const source = app.route('discussion', { id: page.id });
        const review = (name, args, label) => window.ExtWikiReviews.entry(app.route('ext.wiki.' + name, args), label, 'Button Button--link');
        return [
          m('small', [this.edition.title, ' · ', versionLabel(this.edition)]),
          note && m('p.ExtEditions-meta', note),
          !this.onIntro && m('.ExtRead-tools', this.tools()),
          !this.onIntro && m('h3', '原帖与修订'),
          !this.onIntro && m('.ExtRead-tools', {
            // The review panel opens its own overlay and stops bubbling its link click.
            oncreate: ({ dom }) => dom.addEventListener('click', e => {
              if (e.target.closest('a') && !e.ctrlKey && !e.metaKey && !e.shiftKey && !e.altKey) this.close();
            }, true),
          }, [
            link(source, '在论坛查看', 'Button Button--link'),
            page.collaborative && app.session.user && review('proposals', { entryId: page.id }, '提案'),
            page.collaborative && review('history', { entry: page.id }, '原帖历史'),
            page.collaborative && !!published && review('history', { entry: page.id, published }, '与原帖最新修订对比'),
            page.canSuggest && tool('pen', this.replies?.size ? '建议修改首帖' : '建议修改', () => {
              this.close();
              window.ExtWikiReviews.suggest(page.id, published);
            }),
          ]),
          m('h3', '刊物'),
          m('.ExtRead-tools', [
            link(index(catalogueId, manuscriptId), '版本记录', 'Button Button--link'),
            this.names && tool('signature', this.names.textContent, () => this.names.click()),
          ]),
          m(Archive, { catalogue: catalogueId, edition: id }),
          m('label.ExtRead-persist', [m('input[type=checkbox]', {
            checked: !!this.progress.persistent, onchange: e => this.progress.persist(e.target.checked),
          }), '在本机保留这一版的阅读进度']),
        ];
      }
      header() {
        const { title, current, currentEdition } = this.edition;
        const back = this.state.list;
        return [
          m('header.ExtRead-heading', [
            link(listUrl(back), [
              m('i.fas.fa-chevron-left[aria-hidden=true]'), ' ' + (back?.name || '刊物'),
            ], 'ExtRead-back'),
            m('h1', title),
            m('small', versionLabel(this.edition)),
          ]),
          !current && m('.ExtRead-history[role=status]', [
            '正在阅读历史版 · 第 ' + this.edition.number + ' 版',
            currentEdition && link(read(currentEdition.id, currentEdition.entry), '查看当前第 ' + currentEdition.number + ' 版'),
          ]),
          m('nav.ExtRead-controls[aria-label=阅读操作]', {
            oncreate: ({ dom }) => this.controls = dom,
            style: { '--read-progress': this.onIntro ? '0%' : (this.position + 1) * 100 / this.order.length + '%' },
          }, [
            tool('list-ul', '目录', () => this.open('contents')),
            m('span.ExtRead-index', this.onIntro ? '编者按' : (this.position + 1) + ' / ' + this.order.length + ' 篇'),
            tool('search', '搜索', () => this.open('search')),
            m('a.Button.Button--link', { href: api(this.base + '/pdf'), download: true, 'aria-label': '下载 PDF' },
              [m('i.icon.fas.fa-download[aria-hidden=true]'), ' PDF']),
            tool('ellipsis-h', '更多', () => this.open('more')),
          ]),
        ];
      }
      introduction() {
        const { introduction, introPage, page } = this.edition;
        if (!introduction) return null;
        return m('section.ExtRead-intro#intro', {
          'aria-label': '编者按', oncreate: ({ dom }) => this.intro = dom,
        }, [
          m('header', [
            m('h2', '编者按'),
            m('.ExtRead-tools', [
              this.destination(page.id, '', '进入正文', { className: 'Button Button--link' }),
              introPage && m('a.Button.Button--link', {
                target: '_blank', rel: 'noopener', href: api(this.base + '/pdf?inline=1#page=' + introPage),
              }, 'PDF 第 ' + introPage + ' 页'),
            ]),
          ]),
          m('p', introduction),
        ]);
      }
      view() {
        if (this.progress.owner !== app.session.user) return null;
        if (this.error) return m('main.container.ExtPage.ExtEditions', [m('p[role=alert]', this.error),
          action('重试', () => this.load()), link(listUrl(this.state.list), '返回刊物', 'Button')]);
        if (!this.edition) return m(core('common/components/LoadingIndicator'));
        const { id, page } = this.edition;
        const turn = (offset, label) => {
          const item = this.order[this.position + offset];
          return item && link(read(id, item.id), label + ' · ' + item.title, 'Button Button--link', { rel: offset > 0 ? 'next' : 'prev' });
        };
        return m('main.container.ExtEditions.ExtRead', { className: this.edition.web === 'magazine' ? 'ExtEditions--magazine' : '',
          onclick: () => this.controls?.classList.remove('is-scrolling') }, [
          this.header(),
          this.resume && this.destination(this.resume.entry, this.resume.anchor,
            '继续阅读 · ' + this.titles.get(this.resume.entry), { className: 'ExtRead-resume' }),
          this.introduction(),
          m('.ExtEditions-reader', [
            !this.mobile.matches && this.nav(),
            m('article.ExtEditions-article', { id: 'doc-' + page.id }, [
              m('h2', this.title),
              m('.Post-body', { oncreate: ({ dom }) => this.article(dom) }, m.trust(page.html)),
              m('footer.ExtEditions-footer', [
                m('nav.ExtEditions-head[aria-label=翻篇]', [turn(-1, '上一篇'), turn(1, '下一篇')]),
                app.session.user && m('.ExtEditions-actions', [
                  tool('comment-alt', '提交勘误', () => this.open('corrections')),
                  page.canSuggest && tool('pen', this.replies?.size ? '建议修改首帖' : '建议修改', () =>
                    window.ExtWikiReviews.suggest(page.id, this.order[this.position]?.revisionId)),
                ]),
              ]),
            ]),
          ]),
          this.picked && m('.ExtEditions-actions.ExtRead-selection[role=group][aria-label=选中文本操作]',
            { className: this.picked.above ? 'is-above' : '', style: { '--selection-y': this.picked.above } }, [
            ...this.tools(this.picked),
            m('button.Button.Button--icon[type=button][aria-label=关闭]', { onclick: () => this.picked = null }, m('i.icon.fas.fa-times')),
          ]),
          m('div', [this.dialog()]),
        ]);
      }
    }
    class HistoryResolver extends core('common/resolvers/DefaultResolver') {
      makeKey() { return location.pathname + location.search; }
    }
    app.routes['ext.wiki.editions'] = { path: '/wiki/editions', component: Library, resolverClass: HistoryResolver };
    app.routes['ext.wiki.edition'] = { path: '/wiki/editions/:version', component: Reader };
    app.routes['ext.wiki.edition.page'] = { path: '/wiki/editions/:version/:entry', component: Reader };
  });
})();
module.exports = {};
