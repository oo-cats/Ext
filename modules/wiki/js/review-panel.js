(() => {
  'use strict';

  // A single browser-history entry owns the panel. The underlying PostStream / edition
  // stays mounted. Its URL and scroll handling are left alone for all unrelated routes.
  window.ExtReviewPanel = Panel => {
    let session, generation = 0;
    const parse = href => {
      const url = new URL(href, location.href);
      if (url.origin !== location.origin) return;
      const args = Object.fromEntries(url.searchParams);
      const path = url.pathname;
      const proposals = app.route('ext.wiki.proposals');
      if (path === proposals) return { ...args, id: null, entry: null };
      const match = path.match(/\/wiki\/(history|proposals)\/([1-9]\d*)$/);
      if (match) return { ...args, entry: match[1] === 'history' ? match[2] : null, id: match[1] === 'proposals' ? match[2] : null };
    };
    const active = () => !!session;
    const close = () => { if (session && history.state?.extPanel === session.id) history.back(); };
    function dispose(restore) {
      const s = session;
      if (!s) return;
      session = null;
      m.mount(s.root, null);
      s.root.remove();
      document.body.classList.remove('ExtReview-open');
      if (s.content) s.content.inert = s.inert;
      if (restore) {
        const anchor = s.anchor?.isConnected ? s.anchor : s.paragraph && document.getElementById(s.paragraph);
        const position = anchor ? scrollY + anchor.getBoundingClientRect().top - s.top : s.y;
        window.scrollTo({ top: position, behavior: 'instant' });
        s.trigger?.focus({ preventScroll: true });
      }
    }
    function replace(args) {
      if (!session) return;
      const url = new URL(location.href);
      for (const [name, value] of Object.entries(args)) {
        if (value == null) url.searchParams.delete(name);
        else url.searchParams.set(name, value);
      }
      history.replaceState(history.state, '', url);
    }
    function open(href, trigger) {
      const params = parse(href);
      if (!params) return false;
      if (!session) {
        const root = document.createElement('div');
        root.className = 'ExtReview-layer';
        const content = document.querySelector('#content');
        const width = document.querySelector('.PostStream .Post-body, .ExtEditions-article')?.clientWidth;
        if (width > 400) root.style.setProperty('--ext-reading-width', width + 'px');
        const anchor = document.elementFromPoint(innerWidth / 2, Math.min(innerHeight / 2, 180))
          ?.closest('[id^="p-"], .PostStream-item, .ExtEditions-article');
        session = { id: ++generation, root, trigger, content, inert: content?.inert, origin: location.href,
          anchor, paragraph: anchor?.id, top: anchor?.getBoundingClientRect().top, y: scrollY, key: 0 };
        history.pushState({ extPanel: session.id }, '', href);
        document.body.append(root);
        if (content) content.inert = true;
        document.body.classList.add('ExtReview-open');
        session.params = params;
        const s = session;
        m.mount(root, {
          view: () => m('section.ExtReview-sheet[role=dialog][aria-label=修订与提案]', [
            m('.ExtReview-bar', { key: 'bar' }, [
              m('button.Button.Button--link[type=button]', { onclick: close }, [m('i.icon.fas.fa-chevron-left[aria-hidden=true]'), ' 回到正文']),
              m('a.Button.Button--link', { href: location.href, target: '_blank', rel: 'noopener', title: '在新标签页打开' },
                m('i.icon.fas.fa-external-link-alt[aria-hidden=true]')),
            ]),
            m(Panel, { key: s.key, params: s.params }),
          ]),
        });
        root.querySelector('button')?.focus({ preventScroll: true });
      } else {
        history.replaceState(history.state, '', href);
        session.params = params;
        session.key++;
        session.root.scrollTop = 0;
        m.redraw();
      }
      return true;
    }
    function navigate(href, options) {
      if (!session || !open(href)) m.route.set(href, null, options);
    }
    function follow(event, href) {
      if (event.button !== 0 || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
      if (open(href, event.currentTarget)) {
        event.preventDefault();
        event.stopPropagation();
      }
    }
    const entry = (href, text, cls = '') => m('a', { href, className: cls, onclick: event => follow(event, href) }, text);
    document.addEventListener('click', event => {
      if (!session || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
      const a = event.target.closest?.('a[href]');
      if (!a || a.target || a.matches('[download], [data-proposal-row]')) return;
      if (session.root.contains(a) && parse(a.href)) {
        // Keep links and modifier-clicks usable even when JavaScript routing is bypassed.
        event.preventDefault();
        event.stopPropagation();
        open(a.href);
      }
    }, true);
    window.addEventListener('popstate', event => {
      if (!session) return;
      const returning = location.href === session.origin;
      if (returning) event.stopImmediatePropagation();
      dispose(returning);
    }, true);
    document.addEventListener('keydown', event => {
      if (!session || event.defaultPrevented || event.isComposing || event.key !== 'Escape') return;
      if (document.querySelector('.Modal, .Composer:not(.minimized) textarea:focus') || event.target.closest?.('.Composer, .Modal')) return;
      event.preventDefault();
      if (session.root.contains(event.target) && event.target.matches?.('textarea,input,select,[contenteditable=true]')) {
        event.target.blur();
        return;
      }
      close();
    });
    // A normal SPA navigation (e.g. clicking a referenced discussion) must release the overlay.
    const cleanup = () => {
      if (session && history.state?.extPanel !== session.id) dispose(false);
    };
    function restoreList(top, id) {
      if (!session) return;
      session.root.scrollTop = top || 0;
      session.root.querySelector('[data-revision="' + id + '"] button')?.focus({ preventScroll: true });
    }
    return { active, entry, open, navigate, replace, cleanup, restoreList,
      scrollTop: () => session?.root.scrollTop, top: () => session?.root.scrollTo(0, 0) };
  };
})();
module.exports = {};
