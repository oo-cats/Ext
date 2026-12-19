(() => {
  'use strict';

  const registry = flarum.reg;
  const styles = new Map();
  const pendingStyles = new Set();
  const editComposer = 'flarum/forum/components/EditPostComposer';
  const typeKey = /^[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)*$/;
  const styleKey = (version, variant) => variant ? `${version}/${variant}` : version;
  let expiry = Infinity;
  let expiryTimer;
  let redrawFrame;
  let lastScroll = -Infinity;

  function readingPosition() {
    const state = app.current.get('stream');
    const stream = document.querySelector('.PostStream');
    if (!state || !stream || performance.now() - lastScroll < 140) return undefined;

    const bounds = stream.getBoundingClientRect();
    if (bounds.width <= 0 || bounds.top >= window.innerHeight || bounds.bottom <= 0) return undefined;
    const nav = document.getElementById('app-navigation');
    const header = nav?.getClientRects().length ? nav : document.getElementById('header');
    const top = Math.max(Math.ceil(bounds.top), Math.ceil(header?.getBoundingClientRect().bottom ?? 0), 0) + 1;
    if (top >= window.innerHeight) return undefined;

    const focused = document.activeElement?.closest('.ExtPosts-tocTarget, .ExtReply-item[tabindex]');
    const focusBounds = focused?.getBoundingClientRect();
    const center = Math.max(0, Math.min(window.innerWidth - 1, bounds.left + bounds.width / 2));
    const atReadingLine = document.elementFromPoint(center, top);
    const element = focusBounds && focusBounds.bottom > top && focusBounds.top < window.innerHeight && stream.contains(focused)
      ? focused
      : atReadingLine?.closest('.Post-body :is(h1,h2,h3,h4,h5,h6,p,li,pre,blockquote,table,figure,img)')
        ?? atReadingLine?.closest('.CommentPost, .PostStream-item');
    if (!element || !stream.contains(element)) return undefined;

    return {
      element, top: element.getBoundingClientRect().top, state, target: state.targetPost,
      href: location.href, scrollY: window.scrollY,
    };
  }

  function scheduleRedraw() {
    if (redrawFrame !== undefined) return;
    redrawFrame = requestAnimationFrame(() => {
      redrawFrame = undefined;

      // Take the reading position before any newly available stylesheet can affect it.
      const saved = readingPosition();
      for (const style of pendingStyles) style.ready = true;
      pendingStyles.clear();
      m.redraw.sync();

      if (!saved || !saved.element.isConnected || app.current.get('stream') !== saved.state ||
        saved.state.targetPost !== saved.target || location.href !== saved.href) return;

      const delta = saved.element.getBoundingClientRect().top - saved.top;
      // Leave native navigation and the browser's own scroll anchoring in charge when they moved the viewport.
      if (Math.abs(delta) >= 1 && window.scrollY === saved.scrollY) {
        window.scrollBy({ top: delta, behavior: 'instant' });
      }
    });
  }

  function checkExpiry() {
    clearTimeout(expiryTimer);
    expiry = Infinity;
    scheduleRedraw();
  }

  function scheduleExpiry(until) {
    if (until >= expiry) return;
    clearTimeout(expiryTimer);
    expiry = until;
    expiryTimer = setTimeout(checkExpiry, Math.min(2_147_483_647, until - Date.now()));
  }

  function stylesheetReady(version, variant) {
    const key = styleKey(version, variant);
    const existing = styles.get(key);
    if (existing && (existing.retryAt === undefined || existing.retryAt > Date.now())) return existing.ready;
    const apiUrl = app.forum.attribute('apiUrl');
    if (typeof apiUrl !== 'string') return false;
    const url = new URL(apiUrl.replace(/\/$/, '') + '/ext/styles/post-themes/' + version + '.css', document.baseURI);
    if (url.origin !== location.origin) return false;
    if (variant) url.searchParams.set('variant', variant);

    const style = { ready: false };
    const link = document.createElement('link');
    link.rel = 'stylesheet';
    link.href = url.href;
    link.onload = () => {
      pendingStyles.add(style);
      scheduleRedraw();
    };
    link.onerror = () => {
      style.retryAt = Date.now() + 30_000;
      link.remove();
    };
    styles.set(key, style);
    document.head.append(link);
    return false;
  }

  function activeTheme(post) {
    const theme = post?.attribute('extPostTheme');
    const version = theme?.versionId;
    const variant = theme?.variant;
    if (typeof version !== 'string' || !/^[1-9][0-9]{0,18}$/.test(version) ||
      post.contentType() !== 'comment' || post.isHidden() || !post.user()?.id?.() ||
      (post.number() === 1 && post.discussion()?.attribute('extDocumentType') === 'wiki') ||
      app.composer.bodyMatches(editComposer, { post })) return undefined;
    if (variant !== undefined && (theme.targetVersion !== 2 || typeof variant !== 'string' || variant.length > 96 || !typeKey.test(variant))) {
      return undefined;
    }

    const until = theme.validUntil === null ? Infinity : Date.parse(theme.validUntil);
    if (!(until > Date.now()) || !stylesheetReady(version, variant)) return undefined;
    scheduleExpiry(until);
    return theme;
  }

  function branch(post, toggle) {
    const theme = activeTheme(post);
    const scoped = theme?.targetVersion === 2 ? theme : undefined;
    const legacy = scoped ? undefined : theme?.versionId;
    return m('.ExtReply-actions', { className: scoped ? 'ExtStyle-themeBoundary' : undefined }, m('.ExtStyle-replyScope', {
      // Keep the toggle mounted through stylesheet loading and expiry to preserve keyboard focus.
      className: legacy ? 'ExtReply-actions' : undefined,
      'data-ext-reply-theme': legacy,
      ...(scoped ? window.ExtStylePostRender.scope(scoped.versionId, 'reply', undefined, scoped.variant) : {}),
      oncreate: ({ dom }) => window.ExtStylePostRender.watch(dom, scoped),
      onupdate: ({ dom }) => window.ExtStylePostRender.watch(dom, scoped),
      onremove: ({ dom }) => window.ExtStylePostRender.watch(dom),
    }, toggle));
  }

  window.ExtPostTheme = { branch, activeTheme };

  app.initializers.add('local-ext-post-theme', () => {
    const { extend, override } = registry.get('core', 'common/extend');
    const Model = registry.get('core', 'common/Model');
    override(Model.prototype, 'pushData', function (original, data) {
      const attrs = data?.attributes;
      const incoming = attrs?.extPostThemeCheckedAt;
      if (typeof incoming !== 'number' || (data.type ?? this.data?.type) !== 'posts') return original(data);

      const previous = this.attribute('extPostThemeCheckedAt');
      if (Object.hasOwn(attrs, 'extPostTheme') && !(incoming < previous)) return original(data);

      // Native fields still update when an older or sparse payload arrives.
      return original({ ...data, attributes: { ...attrs,
        extPostThemeCheckedAt: previous, extPostTheme: this.attribute('extPostTheme'),
      } });
    });
    registry.onLoad('core', 'forum/components/CommentPost', module => {
      const prototype = (module.default ?? module).prototype;
      function theme() {
        return this.loading ? undefined : activeTheme(this.attrs.post);
      }
      function update(vnode) {
        const root = vnode.dom.querySelector(':scope > .Post-container');
        if (root) {
          const current = theme.call(this);
          window.ExtStylePostRender.watch(root, current?.targetVersion === 2 ? current : undefined);
        }
      }
      extend(prototype, 'oninit', function () {
        this.subtree.check(() => {
          const current = theme.call(this);
          return current?.targetVersion === 2
            ? styleKey(current.versionId, current.variant) + '/' + window.ExtStylePostRender.mode() : current?.versionId;
        });
      });
      extend(prototype, 'elementAttrs', function (attrs) {
        const current = theme.call(this);
        if (current && current.targetVersion !== 2) attrs['data-ext-post-theme'] = current.versionId;
      });
      override(prototype, 'view', function (original, vnode) {
        const view = original(vnode);
        const current = theme.call(this);
        if (current?.targetVersion !== 2) return view;
        const container = view.children?.find?.(child => child?.attrs?.className?.split(/\s+/).includes('Post-container'));
        if (!container) return view;
        view.attrs.className += ' ExtStyle-themeBoundary';
        Object.assign(container.attrs, window.ExtStylePostRender.scope(current.versionId, 'post', undefined, current.variant));
        return view;
      });
      extend(prototype, 'oncreate', function (_, vnode) { update.call(this, vnode); });
      extend(prototype, 'onupdate', function (_, vnode) { update.call(this, vnode); });
      extend(prototype, 'onremove', function (_, vnode) {
        const root = vnode.dom.querySelector(':scope > .Post-container');
        if (root) window.ExtStylePostRender.watch(root);
      });
    });

    window.addEventListener('scroll', () => { lastScroll = performance.now(); }, { passive: true });
    new MutationObserver(scheduleRedraw).observe(document.documentElement, { attributeFilter: ['data-theme'] });
    document.addEventListener('visibilitychange', () => {
      if (!document.hidden && expiry <= Date.now()) checkExpiry();
    });
  });
})();
