(() => {
  'use strict';

  const bodies = new WeakMap();
  const readers = new WeakMap();
  const stateReaders = new WeakMap();
  const headingSelector = 'h1, h2, h3, h4, h5, h6';
  const ignoredHeadings = 'blockquote, pre, [hidden], details:not([open])';
  const chapterHash = /^#[A-Za-z][A-Za-z0-9_-]{0,79}$/;
  const narrow = matchMedia('(max-width: 991px)');
  let mountNumber = 0;

  function button(label, className) {
    const node = document.createElement('button');
    node.type = 'button';
    node.className = className;
    node.textContent = label;
    return node;
  }

  function headerBottom() {
    const navigation = document.getElementById('app-navigation');
    const header = navigation?.getClientRects().length ? navigation : document.getElementById('header');
    return Math.max(0, header?.getBoundingClientRect().bottom ?? 0);
  }

  function lastBefore(items, value, position) {
    let start = 0;
    let end = items.length;
    while (start < end) {
      const middle = (start + end) >>> 1;
      if (position(items[middle]) <= value) start = middle + 1;
      else end = middle;
    }
    return items[start - 1];
  }

  function indexHeadings(root, anchor, sharedId) {
    const all = [...root.querySelectorAll(headingSelector)].filter(heading => !heading.closest('.ExtPosts-toc, .ExtWiki-component, .ExtMusic-tracklist'));
    const ancestors = [];
    const targets = new Map();
    const entries = [];
    let sections = 0;
    const included = new Set(all.filter(heading => !heading.closest(ignoredHeadings) && heading.textContent.trim()));
    const highest = [...included].reduce((level, heading) => Math.min(level, Number(heading.tagName[1])), 6);
    all.forEach((heading, index) => {
      const tail = heading.lastChild;
      const named = tail?.nodeType === Node.TEXT_NODE && tail.textContent.match(/\s+\{#([A-Za-z][A-Za-z0-9_-]{0,79})\}\s*$/);
      if (named && !targets.has(named[1])) {
        tail.textContent = tail.textContent.slice(0, named.index);
        heading.dataset.extAnchor = named[1];
        heading.id = 'ext-heading-' + anchor + '-' + named[1];
      }
      heading.id ||= 'ext-toc-' + anchor + '-' + (index + 1);
      const id = heading.dataset.extAnchor ?? (sharedId ? 'ext-toc-' + sharedId + '-' + (index + 1) : heading.id);
      targets.set(id, heading);
      heading.classList.add('ExtPosts-tocTarget');
      if (!heading.hasAttribute('tabindex')) heading.tabIndex = -1;
      if (!included.has(heading)) return;

      const level = Number(heading.tagName[1]);
      while (ancestors.length && ancestors.at(-1).level >= level) ancestors.pop();
      const parent = ancestors.at(-1);
      let number = '';
      if (level === highest) number = String(++sections);
      else if (parent?.number) number = parent.number + '.' + ++parent.children;
      const entry = { heading, id, level, parent, number, label: heading.textContent.trim(), children: 0 };
      entries.push(entry);
      ancestors.push(entry);
    });
    return { entries, targets };
  }

  function chapterLabel(entry, numbered) {
    return numbered && entry.number ? entry.number + ' ' + entry.label : entry.label;
  }

  function listFor(record, numbered, choose) {
    const list = document.createElement('ol');
    const rows = new Map();
    const groups = new Map([[undefined, list]]);
    for (const entry of record.entries) {
      let group = groups.get(entry.parent);
      if (!group) {
        group = document.createElement('ol');
        rows.get(entry.parent).item.append(group);
        groups.set(entry.parent, group);
      }
      const item = document.createElement('li');
      const link = document.createElement('a');
      link.href = record.permalink + '#' + (record.permalink ? entry.id : encodeURIComponent(entry.heading.id));
      link.textContent = chapterLabel(entry, numbered);
      link.onclick = event => {
        if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        choose(entry, link.href);
      };
      item.append(link);
      group.append(item);
      rows.set(entry, { item, link });
    }
    return { list, rows };
  }

  function markCurrent(view, entry) {
    if (view.current === entry) return;
    view.rows.get(view.current)?.link.removeAttribute('aria-current');
    view.rows.get(entry)?.link.setAttribute('aria-current', 'location');
    view.current = entry;
  }

  function scrollToHeading(heading, offset) {
    for (let parent = heading.parentElement; parent; parent = parent.parentElement) {
      if (parent.tagName === 'DETAILS') parent.open = true;
    }
    heading.focus({ preventScroll: true });
    if (offset == null) heading.scrollIntoView({ block: 'nearest', behavior: 'instant' });
    else window.scrollTo({ top: window.scrollY + heading.getBoundingClientRect().top - offset, behavior: 'instant' });
  }

  function mountInline(record, slot, previous) {
    const title = document.createElement('div');
    title.className = 'ExtPosts-tocTitle';
    title.textContent = '目录';
    const view = listFor(record, !slot.classList.contains('ExtPosts-toc--unnumbered'), (entry, href) => {
      if (record.reader) record.reader.jump(record, entry.heading, href, true);
      else scrollToHeading(entry.heading, null);
    });
    view.list.id = 'ext-toc-list-' + ++mountNumber;
    const more = button('', 'Button Button--link ExtPosts-tocMore');
    more.setAttribute('aria-controls', view.list.id);
    view.expanded = previous?.expanded ?? false;
    const update = () => {
      const hidden = Math.max(0, record.entries.length - (view.limit ?? 6));
      let shown = 0;
      for (const entry of record.entries) {
        const { item } = view.rows.get(entry);
        item.hidden = !view.expanded && shown >= (view.limit ?? 6);
        shown += 1;
      }
      more.hidden = hidden === 0;
      more.setAttribute('aria-expanded', String(view.expanded));
      more.textContent = view.expanded ? '收起目录' : '查看全部 ' + record.entries.length + ' 节';
    };
    more.onclick = () => {
      view.expanded = !view.expanded;
      update();
    };
    view.update = update;
    slot.replaceChildren(title, view.list, more);
    slot.hidden = record.entries.length === 0;
    update();
    return view;
  }

  class Reader {
    constructor(stream) {
      this.stream = stream;
      this.records = new Set();
      this.dirty = true;
      this.schedule = () => {
        if (!this.frame) this.frame = requestAnimationFrame(() => {
          this.frame = 0;
          this.update();
        });
      };
      this.invalidate = () => {
        this.dirty = true;
        this.schedule();
      };
      this.observer = new ResizeObserver(this.invalidate);
      this.observer.observe(stream.element);
      const page = stream.element.closest('.DiscussionPage');
      if (page) this.observer.observe(page);
      window.addEventListener('scroll', this.schedule, { passive: true });
      window.addEventListener('resize', this.invalidate);
      window.visualViewport?.addEventListener('resize', this.invalidate);
    }

    add(record) {
      this.records.add(record);
      this.observer.observe(record.root);
      this.invalidate();
    }

    remove(record) {
      this.records.delete(record);
      this.observer.unobserve(record.root);
      this.invalidate();
    }

    destroy() {
      window.removeEventListener('scroll', this.schedule);
      window.removeEventListener('resize', this.invalidate);
      window.visualViewport?.removeEventListener('resize', this.invalidate);
      this.observer.disconnect();
      cancelAnimationFrame(this.frame);
      this.rail?.remove();
      this.mobile?.remove();
    }

    measure() {
      const y = scrollY;
      this.layout = [];
      for (const record of this.records) {
        const rect = record.root.getBoundingClientRect();
        if (!rect.height) continue;
        record.start = rect.top + y;
        record.end = rect.bottom + y;
        record.positions = record.entries.flatMap(entry => {
          const rect = entry.heading.getBoundingClientRect();
          return rect.height ? [{ entry, top: rect.top + y }] : [];
        }).sort((a, b) => a.top - b.top);
        record.slots = [...record.inline.keys()].map(slot => {
          const bounds = slot.getBoundingClientRect();
          return { start: bounds.top + y, end: bounds.bottom + y };
        });
        this.layout.push(record);
        for (const view of record.inline.values()) {
          const firstRow = view.rows.values().next().value?.link;
          const rowHeight = firstRow?.getBoundingClientRect().height || 24;
          const limit = Math.max(2, Math.min(6, Math.floor((innerHeight / 3 - 48) / rowHeight)));
          if (view.limit !== limit) {
            view.limit = limit;
            view.update();
          }
        }
      }
      this.layout.sort((a, b) => a.start - b.start);
      this.dirty = false;
    }

    long(record) {
      return record.entries.length >= 7 || (record.entries.length >= 2 && record.root.offsetHeight > 2 * (innerHeight - headerBottom()));
    }

    railHost() {
      if (narrow.matches || innerHeight < 520) return null;
      const host = this.stream.element.closest('.DiscussionPage')?.querySelector('.ExtPosts-tocRailHost');
      const sidebar = host?.closest('.DiscussionPage-nav');
      return sidebar?.getBoundingClientRect().width >= 150 ? host : null;
    }

    update() {
      if (!this.stream.element?.isConnected) return;
      if (this.dirty) this.measure();
      if (!this.layout.length && !this.currentRecord) return;
      const header = headerBottom();
      const y = scrollY + header;
      const line = y + Math.min(56, Math.max(24, innerHeight * .08));
      let record = lastBefore(this.layout, line, body => body.start);
      const explicit = this.landed;
      const atLanding = explicit && Math.abs(explicit.y - scrollY) < 2 && this.records.has(explicit.record);
      if (atLanding) record = explicit.record;
      if (!record || record.end < line) {
        this.renderFollow(null);
        this.setCurrent(null);
        return;
      }
      const side = this.railHost();
      const visibleInline = record.slots.some(slot => slot.end > y + 2 && slot.start < scrollY + innerHeight);
      const focusedHeading = !side && explicit?.heading === document.activeElement && explicit.heading.getBoundingClientRect();
      const coversFocus = focusedHeading && focusedHeading.top < header + 44 && focusedHeading.bottom > header;
      const show = this.long(record) && record.slots[0].end <= y + 2 && !visibleInline
        && !coversFocus && (side || this.mobileRoom(header));
      const offset = show && !side ? 44 : 0;
      const heading = lastBefore(record.positions, line + offset, position => position.top)?.entry;
      const entry = (atLanding && explicit.entry) || heading;
      this.setCurrent(record, entry);
      this.renderFollow(show ? record : null, entry, side, header);
    }

    mobileRoom(header) {
      const height = window.visualViewport?.height ?? innerHeight;
      const composer = document.querySelector('#composer .Composer.visible:not(.minimized)')?.getBoundingClientRect();
      const available = composer?.height ? Math.min(height, composer.top) : height;
      return available - header >= 220;
    }

    setCurrent(record, entry) {
      if (this.currentRecord && this.currentRecord !== record) {
        for (const view of this.currentRecord.inline.values()) {
          markCurrent(view, undefined);
        }
      }
      this.currentRecord = record;
      for (const view of record?.inline.values() ?? []) {
        if (view.current === entry) continue;
        markCurrent(view, entry);
      }
    }

    mobileControls() {
      const root = document.createElement('div');
      root.className = 'ExtPosts-tocMobile';
      const trigger = button('', 'Button ExtPosts-tocTrigger');
      trigger.setAttribute('aria-haspopup', 'dialog');
      trigger.setAttribute('aria-expanded', 'false');
      const label = document.createElement('span');
      label.textContent = '目录';
      const current = document.createElement('span');
      current.className = 'ExtPosts-tocLocation';
      trigger.append(label, current);
      const dialog = document.createElement('dialog');
      dialog.className = 'ExtPosts-tocDialog';
      dialog.setAttribute('aria-label', '本楼层目录');
      dialog.id = 'ext-toc-dialog-' + ++mountNumber;
      trigger.setAttribute('aria-controls', dialog.id);
      const close = button('关闭', 'Button');
      const nav = document.createElement('nav');
      dialog.append(close, nav);
      trigger.onclick = () => {
        dialog.returnValue = '';
        dialog.showModal();
        trigger.setAttribute('aria-expanded', 'true');
        (nav.querySelector('[aria-current]') ?? nav.querySelector('a') ?? close).focus();
      };
      close.onclick = () => dialog.close();
      dialog.addEventListener('close', () => {
        trigger.setAttribute('aria-expanded', 'false');
        if (dialog.returnValue !== 'chapter' && trigger.getClientRects().length) trigger.focus({ preventScroll: true });
      });
      dialog.addEventListener('click', event => {
        if (event.target !== dialog) return;
        const rect = dialog.getBoundingClientRect();
        if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) dialog.close();
      });
      root.append(trigger, dialog);
      document.body.append(root);
      this.mobile = root;
      this.mobileDialog = dialog;
      this.mobileNav = nav;
      this.mobileCurrent = current;
    }

    renderFollow(record, entry, side, header) {
      if (!record || side) {
        if (this.mobileDialog?.open) this.mobileDialog.close();
        if (this.mobile) this.mobile.hidden = true;
      }
      if (!record || !side) {
        if (this.rail) this.rail.hidden = true;
      }
      if (!record) return;
      const first = record.inline.keys().next().value;
      const numbered = !first.classList.contains('ExtPosts-toc--unnumbered');
      if (side) {
        if (!this.rail) {
          this.rail = document.createElement('div');
          this.rail.className = 'ExtPosts-tocFollow';
        }
        if (this.rail.parentElement !== side) side.append(this.rail);
        this.rail.hidden = false;
        this.fillFollow(this.rail, record, entry, numbered);
      } else {
        if (!this.mobile) this.mobileControls();
        const headerOffset = header + 'px';
        if (this.mobile.style.getPropertyValue('--ext-toc-header') !== headerOffset) {
          this.mobile.style.setProperty('--ext-toc-header', headerOffset);
        }
        this.mobile.hidden = false;
        const label = entry ? chapterLabel(entry, numbered) : '正文开始';
        if (this.mobileCurrent.textContent !== label) this.mobileCurrent.textContent = label;
        this.fillFollow(this.mobileNav, record, entry, numbered);
      }
    }

    fillFollow(container, record, entry, numbered) {
      let view = container.extTocView;
      if (view?.record !== record) {
        const title = document.createElement('div');
        title.className = 'ExtPosts-tocTitle';
        title.textContent = '第 ' + record.floor + ' 楼目录';
        view = listFor(record, numbered, (entry, href) => this.jump(record, entry.heading, href, true));
        view.record = record;
        container.extTocView = view;
        container.replaceChildren(title, view.list);
      }
      if (view.current === entry) return;
      markCurrent(view, entry);
      const link = view.rows.get(entry)?.link;
      if (link && link.getClientRects().length) {
        const row = link.getBoundingClientRect();
        const list = view.list.getBoundingClientRect();
        if (row.top < list.top) view.list.scrollTop += row.top - list.top;
        else if (row.bottom > list.bottom) view.list.scrollTop += row.bottom - list.bottom;
      }
    }

    jump(record, heading, href, push) {
      if (!heading.isConnected) return;
      if (push) this.stream.extTocScroll = null;
      if (this.mobileDialog?.open) this.mobileDialog.close('chapter');
      this.stream.endSettling({ updatePosition: false });
      const previous = location.href;
      const header = headerBottom();
      const mobileOffset = !this.railHost() && this.long(record) && this.mobileRoom(header) ? 44 : 0;
      scrollToHeading(heading, header + mobileOffset + 12);
      this.landed = { record, heading, entry: record.entries.find(entry => entry.heading === heading), href, y: scrollY };
      this.stream.calculatePosition();
      if (push && previous !== href) {
        history.replaceState(history.state, '', previous);
        history.pushState(history.state, '', href);
      } else {
        history.replaceState(history.state, '', href);
      }
      this.schedule();
    }
  }

  function register(root, context, post, force) {
    let record = bodies.get(root);
    if (!force && record?.first === root.firstChild && record?.source === post?.contentHtml()) return;
    const slots = [...root.querySelectorAll('.ExtPosts-toc')];
    const previous = record;
    if (record?.reader) record.reader.remove(record);
    const discussion = post?.discussion();
    const streamNode = root.closest('.PostStream');
    const published = discussion && streamNode && !context.preview;
    record = { root, first: root.firstChild, source: post?.contentHtml(), inline: new Map() };
    bodies.set(root, record);
    const html = context.preview ? null : record.source;
    const hasBlocks = root.querySelector('.ExtDoc-start, .ExtDoc-reference, .ExtDoc-block');
    if (!hasBlocks && !slots.length && !(html ?? root.textContent).includes('{#') && !root.querySelector('[data-ext-anchor], [id^="p-"]')) return;
    Object.assign(record, indexHeadings(root, context.anchor, published ? post.id() : undefined));
    record.floor = post?.number();
    record.permalink = published ? app.route.discussion(discussion, post.number()) : '';
    record.reader = published ? readers.get(streamNode) : undefined;
    if (hasBlocks) window.ExtDocumentBlocks(root, record, context.anchor, (target, href) => {
      if (record.reader) record.reader.jump(record, target, href, true);
      else scrollToHeading(target, null);
    });
    for (const slot of slots) record.inline.set(slot, mountInline(record, slot, previous?.inline.get(slot)));
    if (slots.length && record.entries.length) record.reader?.add(record);
  }

  function decorate(root, context, post, force = false) {
    register(root, context, post, force);
    document.dispatchEvent(new CustomEvent('ext:render-content', { detail: { root, ...context } }));
  }

  function restore(reader, href, within = reader.stream.element) {
    const hash = new URL(href).hash;
    const floor = Number(new URL(href).pathname.match(/\/d\/[^/]+(?:\/(\d+))?\/?$/)?.[1] ?? 1);
    for (const body of within.querySelectorAll('.Post-body')) {
      const record = bodies.get(body);
      if (record?.floor !== floor) continue;
      const heading = record.targets?.get(hash.slice(1)) ?? (/^#p-[a-f0-9]{16}$/.test(hash) ? body.querySelector(hash) : null);
      if (heading) {
        reader.jump(record, heading, href, false);
        return true;
      }
    }
    return false;
  }

  document.addEventListener('ext:reveal-post-heading', event => {
    const { root, href } = event.detail;
    const reader = readers.get(root.closest('.PostStream'));
    if (reader && restore(reader, href, root)) event.preventDefault();
  });

  app.initializers.add('local-ext-formatted-content', () => {
    const registry = flarum.reg;
    const { extend, override } = registry.get('core', 'common/extend');
    class PostPreviewModal extends registry.get('core', 'common/components/Modal') {
      className() { return 'ExtWiki-previewModal Modal--large'; }
      title() { return '预览'; }
      content() {
        return m('.Modal-body', m(registry.get('core', 'forum/components/ComposerPostPreview'), {
          className: 'Post-body ExtWiki-draftPreview', composer: this.attrs.composer,
        }));
      }
    }
    // The caller supplies an authorized snapshot. The store always holds the live post.
    window.ExtCommunity.readingPost = ({ post, title, revision, html, source, context, ready }) => {
      const current = post ? window.ExtPostTheme?.activeTheme(post) : undefined;
      const theme = current?.targetVersion === 2 ? current : undefined;
      const watch = ({ dom }) => window.ExtStylePostRender?.watch(dom, theme);
      const mount = ({ dom }) => {
        if (html == null) s9e.TextFormatter.preview(source, dom);
        registry.get('core', 'forum/utils/labelDiscussionLinks')(dom);
        decorate(dom, { ...context, anchor: 'reading-' + (++mountNumber), preview: true }, undefined, true);
        ready?.(dom);
      };
      return m('article.Post.CommentPost.ExtReview-article', {
        className: theme ? 'ExtStyle-themeBoundary' : '', 'data-ext-post-theme': !theme ? current?.versionId : undefined,
      }, m('.Post-container', {
        ...(theme && window.ExtStylePostRender.scope(theme.versionId, 'post', undefined, theme.variant)),
        oncreate: watch, onupdate: watch, onremove: ({ dom }) => window.ExtStylePostRender?.watch(dom),
      }, [
        title && m('h2', title),
        m('div', [m('.Post-body.ExtWiki-reviewPreview', { key: revision, oncreate: mount }, html == null ? [] : m.trust(html))]),
      ]));
    };
    window.ExtCommunity.previewPost = composer => app.modal.show(PostPreviewModal, { composer });

    registry.onLoad('core', 'forum/components/DiscussionPage', module => {
      const prototype = (module.default ?? module).prototype;
      extend(prototype, 'sidebarItems', items => items.add('ext-toc', m('.ExtPosts-tocRailHost'), -101));
      override(prototype, 'positionChanged', function (original, start, end) {
        const url = location.href;
        const reader = this.stream && stateReaders.get(this.stream);
        const landed = reader?.landed;
        const rect = landed?.href === url && landed.heading.isConnected && landed.heading.getBoundingClientRect();
        original(start, end);
        if (rect && rect.bottom > headerBottom() && rect.top < innerHeight && location.href !== url) {
          history.replaceState(history.state, '', url);
        }
      });
    });
    registry.onLoad('core', 'forum/components/PostStream', module => {
      const prototype = (module.default ?? module).prototype;
      extend(prototype, 'oncreate', function () {
        const reader = new Reader(this);
        readers.set(this.element, reader);
        stateReaders.set(this.stream, reader);
        for (const root of this.element.querySelectorAll('.Post-body')) {
          const record = bodies.get(root);
          if (!record?.targets) continue;
          record.reader = reader;
          if (record.inline.size && record.entries.length) reader.add(record);
        }
      });
      extend(prototype, 'onremove', function (_, vnode) {
        readers.get(vnode.dom)?.destroy();
        readers.delete(vnode.dom);
        stateReaders.delete(this.stream);
      });
      override(prototype, 'scrollToItem', function (original, ...args) {
        const href = this.extTocFallbackHref ?? location.href;
        const hash = new URL(href).hash;
        this.extTocFallbackHref = null;
        const ticket = this.extTocScroll = {};
        const reader = readers.get(this.element);
        if (reader) reader.landed = null;
        const ready = original(...args);
        const target = this.stream.targetPost;
        const floor = Number(new URL(href).pathname.match(/\/d\/[^/]+(?:\/(\d+))?\/?$/)?.[1] ?? 1);
        if (!chapterHash.test(hash) || Number(target?.number) !== floor) return ready;
        return ready.then(result => {
          const active = readers.get(this.element);
          if (active && this.extTocScroll === ticket && app.current.get('stream') === this.stream && this.element.isConnected
            && (!location.hash || location.href === href)) restore(active, href);
          return result;
        });
      });
    });
    registry.onLoad('core', 'forum/components/CommentPost', module => {
      const prototype = (module.default ?? module).prototype;
      const refresh = function (_, vnode) {
        const body = this.isEditing() ? null : vnode.dom.querySelector('.Post-body');
        if (body !== this.extTocBody) {
          const previous = bodies.get(this.extTocBody);
          previous?.reader?.remove(previous);
          this.extTocBody = body;
        }
        if (!body) return;
        const post = this.attrs.post;
        const discussion = post.discussion();
        const type = post.number() === 1 && discussion?.attribute('extDocumentType');
        const isWiki = type === 'wiki';
        const anchor = body.closest('.ExtReply-item')
          ? (this.extContentAnchor ??= `nested-${post.id()}-${++mountNumber}`) : post.id();
        decorate(body, { anchor, entry: isWiki ? discussion.id() : null, isWiki, isArticle: type === 'article', postId: post.id() }, post);
      };
      extend(prototype, 'oncreate', refresh);
      extend(prototype, 'onupdate', refresh);
      extend(prototype, 'onremove', function () {
        const record = bodies.get(this.extTocBody);
        record?.reader?.remove(record);
      });
    });
    registry.onLoad('core', 'forum/components/ComposerPostPreview', module => {
      const prototype = (module.default ?? module).prototype;
      const wrap = function () {
        const { surround } = this.attrs;
        if (surround === this.extPreviewSurround) return;
        const anchor = this.extPreviewAnchor ??= `preview-${++mountNumber}`;
        this.attrs.surround = this.extPreviewSurround = render => surround(() => {
          const root = this.element;
          const composer = this.attrs.composer;
          const wiki = window.ExtWikiPostPreview?.(composer);
          if (wiki && wiki.source !== wiki.wikiPreview.content) {
            window.ExtWriting.preview(wiki.source, root);
            registry.get('core', 'forum/utils/labelDiscussionLinks')(root);
          } else {
            render();
          }
          decorate(root, { anchor, entry: wiki?.entry, isWiki: !!wiki, preview: true, composer,
            wikiPreview: wiki?.wikiPreview }, undefined, true);
        });
      };
      extend(prototype, 'oninit', wrap);
      extend(prototype, 'onbeforeupdate', wrap);
    });
  });
})();

module.exports = {};
