(() => {
  'use strict';

  const registry = flarum.reg;
  const core = id => registry.get('core', id);
  const whenLoaded = (id, install) => registry.onLoad('core', id, module => install(module.default ?? module));
  const button = (label, attrs) => m('button.Button.Button--link', { type: 'button', ...attrs }, label);
  const request = (path, options = {}) => app.request({ url: app.forum.attribute('apiUrl') + path, background: true, ...options });
  const maxDepth = () => Number(app.forum.attribute('extShortReplyDepth'));
  const floorFallbacks = new WeakSet();
  const positionedReplies = new WeakMap();
  const mountedBranches = new WeakMap();
  const localReplyIndexes = new WeakMap();
  const publishedByStream = new WeakMap();
  const replyEditors = new WeakMap();
  const replyComposer = 'flarum/forum/components/ReplyComposer';
  let branchMountNumber = 0;
  let referenceJump;

  function floorTarget(post, discussion) {
    if (app.current.get('discussion') !== discussion) return;
    const target = app.current.get('stream')?.targetPost;
    if (Number(target?.number) === post.number() || (target?.index != null && !target.reply && discussion.postIds()?.[target.index] === post.id())) {
      return target;
    }
  }

  function showAtFloor(post, discussion) {
    const parent = app.store.getById('posts', String(post.attribute('extParentPostId')));
    const parentUnavailable = parent?.attribute('contentType') ? parent.isHidden() : post.attribute('extNestedParentVisible') === false;
    return parentUnavailable || (floorFallbacks.has(app.current.get('stream')?.targetPost) && floorTarget(post, discussion));
  }

  function positionReferencedReply(jump, element = jump.element) {
    jump.element = element;
    if (!jump.rootPositioned || !element || jump.positioning) return;
    jump.positioning = true;
    requestAnimationFrame(() => {
      if (referenceJump !== jump || app.current.get('stream') !== jump.view.stream || jump.view.stream.targetPost !== jump.rootTarget) return;
      if (!element.isConnected) {
        jump.positioning = false;
        return;
      }
      if (jump.chapter && !document.dispatchEvent(new CustomEvent('ext:reveal-post-heading', {
        cancelable: true, detail: { root: element, href: jump.chapter },
      }))) {
        referenceJump = null;
        return;
      }
      jump.view.endSettling({ updatePosition: false });
      element.focus({ preventScroll: true });
      window.scrollTo(0, window.scrollY + element.getBoundingClientRect().top - jump.view.getMarginTop());
      jump.view.flashItem($(element));
      positionedReplies.set(jump.view, { element, target: jump.rootTarget, number: jump.post.number() });
      jump.view.calculatePosition();
      referenceJump = null;
    });
  }

  async function revealReference(view, post, fallback, chapter) {
    const stream = view.stream;
    const origin = stream.targetPost;
    const discussion = post.discussion();
    if (!discussion) return fallback();
    const children = new Map();
    const jump = referenceJump = { view, post, children, chapter };
    let root = post;
    try {
      while (root.attribute('extParentPostId') && root.attribute('extNestedParentVisible') !== false) {
        const id = String(root.attribute('extParentPostId'));
        const cached = app.store.getById('posts', id);
        const parent = cached?.discussion() === discussion && cached.attribute('extParentPostId') !== undefined ? cached
          : await app.store.find('posts', id, {}, { background: true, errorHandler: error => ![403, 404].includes(error.status) ? false : undefined });
        if (!parent || parent.discussion() !== discussion || parent.contentType() !== 'comment' || parent.isHidden() || parent.number() >= root.number()) break;
        children.set(parent.id(), root);
        root = parent;
      }
    } catch {
      // A missing or inaccessible ancestor leaves the highest available reply in the stream.
    }
    if (referenceJump !== jump || app.current.get('stream') !== stream || stream.targetPost !== origin) return;
    if (root === post) {
      referenceJump = null;
      if (origin) floorFallbacks.add(origin);
      m.redraw();
      return fallback();
    }
    const ready = stream.goToNumber(root.number(), true);
    jump.rootTarget = stream.targetPost;
    if (root.attribute('extParentPostId')) floorFallbacks.add(jump.rootTarget);
    return ready;
  }

  function scrollToReply(view, post, fallback, chapter) {
    if (!post?.attribute('extParentPostId') || post.isHidden() || floorFallbacks.has(view.stream.targetPost)) {
      return fallback();
    }
    return revealReference(view, post, fallback, chapter);
  }

  function floorDepth(post, limit) {
    let depth = 0;
    let id = post.attribute('extParentPostId');
    while (id) {
      if (++depth > limit || post.attribute('extNestedParentVisible') === false) return Infinity;
      post = app.store.getById('posts', String(id));
      if (post?.isHidden()) return Infinity;
      id = post?.attribute('extParentPostId');
      if (id === undefined) return null;
    }
    return depth;
  }

  function replyMention(post) {
    const mention = post && app.mentionFormats?.mentionable('post')?.replacement(post);
    return mention ? `${mention} ` : '';
  }

  function isNestedReply(discussion) {
    return app.composer.composingReplyTo(discussion) && Boolean(app.composer.body.attrs.extParentPostId);
  }

  async function setReplyTarget(attrs, mention) {
    const composer = app.composer;
    const component = replyEditors.get(composer.fields);
    if (component?.loading) return false;
    const current = composer.body.attrs;
    const relocated = current.extParentPostId !== attrs.extParentPostId
      || current.extDraftReplyToPostId !== attrs.extDraftReplyToPostId;
    if (!relocated && (current.originalContent ?? '') === (mention ?? '')) return true;
    if (window.ExtDrafts && !await window.ExtDrafts.prepareRetarget(composer)) return false;
    if (composer.body?.attrs !== current || component?.loading || attrs.user !== app.session.user) return false;
    const original = current.originalContent ?? '';
    const content = composer.fields.content();
    Object.assign(current, attrs);
    // Leave a manually edited reference in place when retargeting the composer.
    const canReplaceMention = original ? content.startsWith(original) : !content.trimStart().startsWith('@');
    if (content === original || (mention !== undefined && canReplaceMention)) {
      current.originalContent = mention ?? '';
      if (original !== current.originalContent) {
        if (composer.editor) composer.editor.insertBetween(0, original.length, current.originalContent, false);
        else composer.fields.content(current.originalContent + content.slice(original.length));
      }
    }
    if (relocated) {
      current.extDraftId = current.extDraftReplyNumber = undefined;
      window.ExtWriting.reset(composer);
      window.ExtDrafts?.retargetReply(composer);
    }
    m.redraw.sync();
    component?.$().find('.TextEditor-editor').get(0)?.focus({ preventScroll: true });
    return true;
  }

  function openReply(discussion, post, parentId) {
    const composer = app.composer;
    const attrs = {
      user: app.session.user,
      discussion,
      extParentPostId: parentId ? Number(parentId) : undefined,
      extDraftReplyToPostId: parentId ? undefined : post.id(),
    };
    const mention = replyMention(post);
    if (composer.composingReplyTo(discussion)) {
      return setReplyTarget(attrs, mention).then(changed => changed && composer.show());
    }
    return composer.load(() => registry.asyncModuleImport(replyComposer), {
      ...attrs, originalContent: mention,
    }).then(loaded => { if (loaded) return composer.show(); });
  }

  function installReplyComposer(extend, override) {
    whenLoaded('forum/components/ReplyComposer', Component => {
      extend(Component.prototype, 'oninit', function () {
        replyEditors.set(this.composer.fields, this);
      });
      extend(Component.prototype, 'data', function (data) {
        if (this.attrs.extParentPostId) data.extParentPostId = this.attrs.extParentPostId;
      });
    });
    override(core('forum/utils/DiscussionControls'), 'replyAction', function (original, goToLast, forceRefresh) {
      // The discussion buttons request a top-level reply. The mentions quote action can keep the current target.
      if (goToLast && !forceRefresh && app.session.user && this.canReply() && isNestedReply(this)) {
        return setReplyTarget({ user: app.session.user, extParentPostId: undefined, extDraftReplyToPostId: null })
          .then(changed => changed && original(goToLast, forceRefresh));
      }
      const opening = original(goToLast, forceRefresh);
      if (goToLast) return opening;
      // Native replyAction also resolves after a cancelled load. Mentions
      // treats a resolution as permission to insert a quote into that editor.
      return opening.then(async composer => {
        if (!composer?.composingReplyTo(this)) return Promise.reject();
        const fields = composer.fields;
        await composer.editorReady();
        if (fields !== composer.fields || !composer.composingReplyTo(this)) return Promise.reject();
        return composer;
      });
    });
  }

  function localReplies(parent) {
    const discussion = parent.discussion();
    const stream = app.current.get('stream');
    if (!stream || app.current.get('discussion') !== discussion) return;
    // Use linkage directly to bound the work before visiting any floor models.
    const floors = discussion.data.relationships?.posts?.data;
    if (!Array.isArray(floors) || floors.length > 20) return;
    const actor = app.session.user;
    let index = localReplyIndexes.get(stream);
    if (index?.floors !== floors || index.actor !== actor) {
      const branches = new Map();
      for (const { id } of floors) {
        const post = app.store.getById('posts', id);
        if (!post?.exists || post.discussion() !== discussion || !post.contentType()) return;
        if (post.contentType() !== 'comment' || post.isHidden()) continue;
        const target = post.attribute('extParentPostId');
        if (target === undefined || post.attribute('contentHtml') == null) return;
        if (!target) continue;
        const key = String(target);
        if (!branches.has(key)) branches.set(key, []);
        branches.get(key).push(id);
      }
      index = { floors, actor, branches };
      localReplyIndexes.set(stream, index);
    }
    return index.branches.get(parent.id());
  }

  function refreshParent(post, deleted = false) {
    const stream = app.current.get('stream');
    if (stream) localReplyIndexes.delete(stream);
    const id = post.attribute('extParentPostId');
    const parent = id && app.store.getById('posts', String(id));
    if (!parent) return;
    const state = mountedBranches.get(parent);
    if (state) {
      const pending = state.loading?.cursor;
      state.loading = null;
      if (deleted || post.isHidden()) {
        state.ids = state.ids.filter(replyId => replyId !== post.id());
        state.published?.delete(post.id());
        if (state.open && pending) loadBranch(state, parent, pending);
      } else {
        state.ready = false;
        if (state.open) loadBranch(state, parent);
      }
    }
    app.store.find('posts', String(id), {}, { background: true }).then(() => m.redraw(), () => {});
  }

  async function loadBranch(state, parent, cursor = {}) {
    const stream = app.current.get('stream');
    const actor = app.session.user;
    const loading = state.loading = { cursor };
    const inCurrentView = () => app.current.get('stream') === stream && app.session.user === actor;
    state.failedAt = null;
    try {
      const params = new URLSearchParams({ format: 'posts', ...cursor });
      const document = await request(`/ext/posts/${parent.id()}/short-replies?${params}`);
      if (state.loading !== loading || !inCurrentView()) return;
      const { next, previous } = document.meta.extReplyBranch;
      const visible = app.store.pushPayload(document).map(post => post.id());
      if (cursor.before) state.ids = visible.concat(state.ids);
      else state.ids = cursor.after ? state.ids.concat(visible) : visible;
      state.ready = true;
      for (const id of visible) state.published?.delete(id);
      if (!cursor.before) state.next = next;
      if (!cursor.after) state.previous = previous;
      if (!cursor.after && !cursor.before && !visible.length && !state.published?.size && !next && !previous) {
        parent.pushData({ attributes: { extHasVisibleNestedReplies: false } });
      }
    } catch {
      if (state.loading === loading && inCurrentView()) state.failedAt = cursor;
    } finally {
      if (state.loading === loading) {
        state.loading = null;
        if (inCurrentView()) {
          const jump = state.jump;
          const target = jump?.children.get(parent.id());
          if (state.open && referenceJump === jump && target && !state.ids.includes(target.id()) && !state.published?.has(target.id())) {
            referenceJump = null;
            jump.view.extTocFallbackHref = jump.chapter;
            const stream = jump.view.stream;
            stream.goToNumber(jump.post.number(), true);
            floorFallbacks.add(stream.targetPost);
          }
          m.redraw();
        }
      }
    }
  }

  function openBranch(state, parent, target) {
    state.open = true;
    if (!state.ids.length && !state.published?.size) state.ready = false;
    if (!state.ready && !state.loading) {
      const ids = localReplies(parent);
      if (ids?.length) {
        state.ids = ids;
        for (const id of ids) state.published?.delete(id);
        state.ready = true;
        state.next = state.previous = state.failedAt = null;
      }
    }
    if (target && !state.ids.includes(target.id()) && !state.published?.has(target.id())) {
      if (state.loading?.cursor.near !== target.number()) loadBranch(state, parent, { near: target.number() });
    } else if (!state.ready && !state.loading) {
      loadBranch(state, parent);
    }
  }

  function publishInBranch(post, parent) {
    const state = mountedBranches.get(parent);
    if (!state || !app.viewingDiscussion(post.discussion())) return;
    if (!state.open) openBranch(state, parent, state.ready ? undefined : post);
    // Keep locally confirmed replies outside the fetched range so they cannot advance a paging cursor.
    if (!state.ids.includes(post.id())) {
      state.published ??= new Set();
      state.published.add(post.id());
    }
    const stream = app.current.get('stream');
    if (!publishedByStream.has(stream)) publishedByStream.set(stream, new Map());
    publishedByStream.get(stream).set(post.number(), { post, parent, state });
  }

  function expandForReference({ attrs: { parent, jump }, state }) {
    const child = jump?.children.get(parent.id());
    if (!child || state.jump === jump) return;
    state.jump = jump;
    openBranch(state, parent, child);
  }

  const Branch = {
    oninit(vnode) {
      vnode.state.ids = [];
      vnode.state.panelId = 'ext-replies-' + vnode.attrs.parent.id() + '-' + ++branchMountNumber;
      mountedBranches.set(vnode.attrs.parent, vnode.state);
      expandForReference(vnode);
    },
    onbeforeupdate: expandForReference,
    onremove({ attrs: { parent }, state }) {
      if (mountedBranches.get(parent) === state) mountedBranches.delete(parent);
      state.loading = null;
    },
    view({ attrs: { PostType, discussion, parent, jump }, state }) {
      if (!parent.attribute('extHasVisibleNestedReplies') && !jump?.children.has(parent.id())) return null;
      const toggle = event => {
        if (!state.open) return openBranch(state, parent);
        if (document.getElementById(state.panelId)?.contains(document.activeElement)) event.currentTarget.focus({ preventScroll: true });
        state.open = false;
        state.focus = null;
      };
      const expanded = Boolean(state.open);
      const toggleLabel = expanded ? '收起回复' : '展开回复';
      const ids = expanded ? (state.published?.size ? state.ids.concat([...state.published]) : state.ids) : [];
      const posts = ids.map(id => app.store.getById('posts', id))
        .filter(post => post && !post.isHidden() && !showAtFloor(post, discussion));
      if (state.published?.size) posts.sort((a, b) => a.number() - b.number());
      const toggleButton = button([m(core('common/components/Icon'), {
        name: expanded ? 'fas fa-caret-down' : 'fas fa-caret-right',
      }), toggleLabel], { onclick: toggle, 'aria-expanded': String(expanded), 'aria-controls': state.panelId });
      return m('section.ExtReply-branch', [
        window.ExtPostTheme.branch(parent, toggleButton),
        m('.ExtReply-items', { id: state.panelId, hidden: !expanded }, expanded ? [
          state.previous && !state.loading && state.failedAt == null ? button('加载更早的嵌套回复', { onclick: () => loadBranch(state, parent, { before: state.previous }) }) : null,
          m('div', posts.map(post => {
            const attrs = { key: post.id() };
            if (jump?.post === post) {
              attrs.tabindex = -1;
              attrs.oncreate = attrs.onupdate = ({ dom }) => positionReferencedReply(jump, dom);
            } else if (state.focus === post) {
              attrs.tabindex = -1;
              attrs.oncreate = attrs.onupdate = ({ dom }) => requestAnimationFrame(() => {
                if (state.focus !== post || !dom.isConnected) return;
                state.focus = null;
                dom.focus({ preventScroll: true });
                dom.scrollIntoView({ block: 'nearest' });
              });
            }
            return m('.ExtReply-item', attrs, m(PostType, { post, extInBranch: true }));
          })),
          state.loading ? m('p', { role: 'status' }, '正在加载嵌套回复…') : null,
          state.failedAt != null ? m('p[role=status]', button('加载失败，重试', { onclick: () => loadBranch(state, parent, state.failedAt) })) : null,
          state.next && !state.loading && state.failedAt == null ? button('加载更多', { onclick: () => loadBranch(state, parent, { after: state.next }) }) : null,
        ] : null),
      ]);
    },
  };

  app.initializers.add('local-ext-reply-action', () => {
    const { extend } = core('common/extend');
    const Button = core('common/components/Button');
    whenLoaded('forum/components/CommentPost', CommentPost => {
      extend(CommentPost.prototype, 'actionItems', function (items) {
        const { post } = this.attrs;
        const discussion = post.discussion();
        if (!app.session.user || post.isHidden() || !discussion?.canReply()) return;
        const limit = maxDepth();
        const depth = floorDepth(post, limit);
        if (depth > limit) {
          if (items.has('reply')) items.remove('reply');
          return;
        }
        const parentId = post.attribute('extParentPostId');
        const canNest = depth !== null && depth < limit;
        const native = items.has('reply') ? items.get('reply') : null;
        const normal = m(native?.tag ?? Button, {
          ...native?.attrs,
          className: 'Button Button--icon ExtPosts-actionIcon ExtReply-normal',
          icon: 'fas fa-reply',
          title: '同层回复',
          'aria-label': '同层回复',
          onclick: () => openReply(discussion, post, parentId),
        });
        const action = canNest ? m('span.ExtReply-combo', { role: 'group', 'aria-label': '回复方式' }, [
          normal,
          m(Button, {
            className: 'Button Button--icon ExtPosts-actionIcon ExtReply-write',
            icon: 'fas fa-level-down-alt',
            title: '深层回复',
            'aria-label': '深层回复',
            onclick: () => openReply(discussion, post, post.id()),
          }),
        ]) : normal;
        if (native) items.setContent('reply', action);
        else items.add('reply', action);
      });
    });
  }, -10);

  app.initializers.add('local-ext-posts', () => {
    const { extend, override } = core('common/extend');
    installReplyComposer(extend, override);
    whenLoaded('forum/components/Composer', Composer => {
      extend(Composer.prototype, 'oncreate', function () {
        const viewport = window.visualViewport;
        if (!viewport) return;
        const element = this.element;
        const phone = window.matchMedia('(max-width: 767px)');
        const update = () => {
          if (this.extHeightFrame || !phone.matches) return;
          this.extHeightFrame = requestAnimationFrame(() => {
            this.extHeightFrame = null;
            // Let CSS follow ordinary resizes. Only override it for an on-screen keyboard.
            if (viewport.scale === 1 && viewport.height < window.innerHeight - 1) {
              element.style.setProperty('--ext-editor-height', viewport.height + 'px');
              element.style.setProperty('--ext-editor-top', viewport.offsetTop + 'px');
            } else {
              element.style.removeProperty('--ext-editor-height');
              element.style.removeProperty('--ext-editor-top');
            }
          });
        };
        this.extViewport = new AbortController();
        const { signal } = this.extViewport;
        viewport.addEventListener('resize', update, { signal });
        viewport.addEventListener('scroll', update, { signal });
        update();
      });
      extend(Composer.prototype, 'onremove', function () {
        this.extViewport?.abort();
        cancelAnimationFrame(this.extHeightFrame);
      });
    });
    whenLoaded('forum/states/PostStreamState', PostStreamState => {
      override(PostStreamState.prototype, 'goToNumber', function (original, number, noAnimation) {
        const replies = publishedByStream.get(this);
        const published = replies?.get(number);
        if (!published || noAnimation) return original(number, noAnimation);
        replies.delete(number);
        const { post, parent, state } = published;
        // Replace the composer's jump to the main floor only while its inline branch is still mounted.
        if (app.current.get('stream') !== this || mountedBranches.get(parent) !== state) return original(number, noAnimation);
        if (state.open) {
          state.focus = post;
          m.redraw();
        }
        return Promise.resolve();
      });
    });
    whenLoaded('forum/components/PostStream', PostStream => {
      override(PostStream.prototype, 'emitPosition', function (original, start, end) {
        const reply = positionedReplies.get(this);
        if (reply && reply.target === this.stream.targetPost && reply.element.isConnected) {
          const rect = reply.element.getBoundingClientRect();
          if (rect.bottom > this.getMarginTop() && rect.top < window.innerHeight) {
            // Keep the reply URL while the native viewport still reports its host floor.
            return original(reply.number, end);
          }
        }
        if (reply) positionedReplies.delete(this);
        return original(start, end);
      });
      override(PostStream.prototype, 'scrollToNumber', function (original, number, animate) {
        // Scroll to the host floor first, then position the actual reply within it.
        const jump = referenceJump;
        if (jump?.view === this && jump.rootTarget === this.stream.targetPost) {
          return original(number, animate).then(() => {
            jump.rootPositioned = true;
            positionReferencedReply(jump);
          });
        }
        const chapterPostId = !this.extTocFallbackHref && location.hash.match(/^#ext-toc-(\d+)-\d+$/)?.[1];
        const chapterPost = chapterPostId && app.store.getById('posts', chapterPostId);
        const fallback = () => original(number, animate);
        if (chapterPost?.number() === Number(number) && chapterPost.discussion() === this.attrs.discussion) {
          return scrollToReply(this, chapterPost, fallback, location.href);
        }
        const id = this.$(`.PostStream-item[data-number="${Number(number)}"]`).attr('data-id');
        return scrollToReply(this, app.store.getById('posts', id), fallback);
      });
      override(PostStream.prototype, 'scrollToIndex', function (original, index, animate, reply) {
        if (reply) return original(index, animate, reply);
        const id = this.$(`.PostStream-item[data-index="${Number(index)}"]`).attr('data-id');
        return scrollToReply(this, app.store.getById('posts', id), () => original(index, animate, reply));
      });
    });
    const Model = core('common/Model');
    extend(Model.prototype, 'save', function (promise, data) {
      if (this.data.type !== 'posts') return;
      if (data.extParentPostId) {
        const fromComposer = !this.exists && app.composer.body?.attrs.extParentPostId === data.extParentPostId;
        promise.then(post => {
          const stream = app.current.get('stream');
          if (stream) localReplyIndexes.delete(stream);
          const parent = app.store.getById('posts', String(post.attribute('extParentPostId')));
          parent?.pushData({ attributes: { extHasVisibleNestedReplies: true } });
          if (parent && fromComposer) publishInBranch(post, parent);
          m.redraw();
        }, () => {});
      } else if ('isHidden' in data) {
        promise.then(() => refreshParent(this), () => {});
      }
    });
    extend(Model.prototype, 'delete', function (promise) {
      if (this.data.type === 'posts') promise.then(() => refreshParent(this, true), () => {});
    });
    whenLoaded('forum/components/PostType', PostType => {
      override(PostType.prototype, 'view', function (original) {
        const { post, extInBranch } = this.attrs;
        const discussion = post.discussion();
        if (!discussion || post.contentType() !== 'comment' || post.isHidden()) return original();
        const attached = post.attribute('extParentPostId');
        const jump = referenceJump?.rootTarget && referenceJump.view.stream === app.current.get('stream')
          && referenceJump.rootTarget === referenceJump.view.stream.targetPost ? referenceJump : null;
        // Keep a measurable floor for the native scrubber and permalink targets.
        if (attached && !extInBranch && !showAtFloor(post, discussion)) return m('.ExtReply-floorAnchor', { 'aria-hidden': 'true' });
        const branch = m(Branch, {
          PostType,
          discussion,
          parent: post,
          jump,
        });
        if (!attached || extInBranch) return [original(), branch];
        return m('.ExtReply-items.ExtReply-direct', [original(), branch]);
      });
    });
    whenLoaded('forum/components/Notification', Notification => {
      app.notificationComponents.extShortReply = class extends Notification {
        icon() { return 'fas fa-reply'; }
        href() {
          const { discussionId, number } = this.attrs.notification.content();
          return app.route('discussion.near', { id: discussionId, near: number });
        }
        content() { return `${this.attrs.notification.fromUser()?.displayName() ?? '一位用户'} 给你的帖子写了嵌套回复`; }
        excerpt() { return null; }
      };
    });
  });
})();

module.exports = {};
