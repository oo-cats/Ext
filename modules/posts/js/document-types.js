(() => {
  'use strict';

  const { api } = window.ExtCommunity;
  const catalogues = new WeakMap();
  const discussions = new WeakMap();
  const inferredTypes = new WeakMap();
  const actor = () => app.session.user?.id();
  const selection = type => type && type.typeKey !== 'discussion' ? type.typeKey + '@' + type.typeVersion : 'discussion';
  const sameTags = (tags, ids) => tags.length === ids.length && tags.every((tag, i) => String(tag.id()) === ids[i]);
  let directory;
  let pending;
  let owner;
  let failed = false;

  // A catalogue is replaced as a unit. A retired root flag must not affect new discussions.
  function index(types) {
    let result = catalogues.get(types);
    if (result) return result;
    const latest = new Map(), exact = new Map();
    for (const type of types) {
      exact.set(selection(type), type);
      if ((latest.get(type.typeKey)?.typeVersion ?? 0) < type.typeVersion) latest.set(type.typeKey, type);
    }
    result = { latest, exact };
    catalogues.set(types, result);
    return result;
  }

  function findType(types, key, version) {
    const { latest, exact } = index(types);
    return (version === undefined ? latest.get(key) : exact.get(key + '@' + version)) ?? null;
  }

  function resolve(rules, tags, types, retained = []) {
    const { latest } = index(types);
    const selected = new Set(tags);
    const matched = rules.filter(rule => rule.tagIds.length && rule.tagIds.every(id => selected.has(id)));
    const roots = matched.filter(rule => latest.get(rule.typeKey)?.rootTag);
    const paused = roots.some(rule => !rule.enabled && !retained.includes(rule.tagIds[0]));
    const active = roots.length ? [] : matched.filter(rule => rule.enabled);
    const sets = active.map(rule => new Set(rule.tagIds));
    const winners = roots.length ? roots : active.filter(rule => !sets.some(other =>
      other.size > rule.tagIds.length && rule.tagIds.every(id => other.has(id))));
    const keys = [...new Set(winners.map(rule => rule.typeKey))];
    const conflicts = keys.length > 1 ? keys : [];
    const type = !paused && keys.length === 1 ? latest.get(keys[0]) ?? null : null;
    const missing = !paused && keys.length === 1 && !type;
    return { type, conflicts, paused, missing, matched, winners };
  }

  function errorOf(result, types) {
    if (result.paused) return '该栏目已暂停新建，可以继续编辑已有内容。';
    if (result.conflicts.length) {
      return '标签组合同时匹配 ' + result.conflicts.map(key => findType(types, key)?.label ?? key).join('、') + '，请调整标签。';
    }
    if (result.missing) return '所选标签的帖子类型当前不可用。';
    if (result.type?.typeKey === 'wiki' && result.winners.length > 1) return '请选择一个 Wiki 主标签。';
    return '';
  }

  function load() {
    const user = actor();
    if (pending && owner === user) return pending;
    if (owner !== user) directory = null;
    owner = user;
    failed = false;
    const request = api('/document-types', 'GET', undefined, { showError: () => false })
      .then(({ data }) => {
        if (pending !== request || actor() !== user) return null;
        directory = data;
        return data;
      })
      .catch(() => {
        if (pending === request) {
          directory = null;
          failed = true;
        }
        return null;
      })
      .finally(() => {
        if (pending === request) {
          pending = null;
          m.redraw();
        }
      });
    pending = request;
    return request;
  }

  const ready = () => !!directory && actor() === owner && !pending;
  const whenReady = () => ready() ? Promise.resolve(directory) : load();

  function inferred(composer, retained) {
    if (!directory || owner !== actor()) return { type: null, conflicts: [] };
    const tags = composer.fields.tags ?? [];
    const cached = inferredTypes.get(composer.fields);
    if (cached?.directory === directory && cached.retained === retained && sameTags(tags, cached.ids)) return cached.result;
    const ids = tags.map(tag => String(tag.id()));
    const result = resolve(directory.rules, ids, directory.types, retained);
    inferredTypes.set(composer.fields, { directory, ids, retained, result });
    return result;
  }

  function changed(composer) {
    const { fields } = composer;
    const bounty = fields.extBounty;
    return window.ExtPostTemplates?.touched(composer) || fields.extMusic?.folderId ||
      bounty?.amount || bounty?.expiresAt || bounty?.criteria || fields.extReviewSummary ||
      window.ExtBibliography?.dirty(composer) || window.ExtWikiBylines?.manualDirty(composer);
  }

  function remember(state, fields, token) {
    state.accepted = token;
    state.tags = [...(fields.tags ?? [])];
  }

  function restore(composer, token) {
    const state = discussions.get(composer.fields);
    if (!state) return;
    state.accepted = token ?? null;
    state.tags = null;
  }

  function contextFor(composer) {
    const fields = composer?.fields;
    const attrs = composer?.body?.attrs;
    const post = attrs?.post;
    const state = fields && discussions.get(fields);
    const proposal = fields?.extWikiProposal;
    const template = composer?.extTemplateType;
    const action = template ? 'template' : proposal ? 'proposal' : post ? 'edit' : state ? 'discussion' : 'reply';
    const target = template ? composer.extTemplateTagIds : proposal ? proposal.id ?? proposal.entryId :
      post?.id?.() ?? attrs?.extParentPostId ?? attrs?.extDraftReplyToPostId ?? attrs?.discussion?.id?.() ?? null;
    const result = (status, reason = '', selection = null, definition = null, inferredSelection = null) =>
      ({ action, target, selection, definition, status, reason, inferredSelection });
    if (template) return result('ready', '', selection(template), template);
    if (action === 'reply' || (post && post.number() !== 1)) return result('ready', '', 'discussion');

    // Published entries and suggestions for them never use creation rules.
    const stored = post?.discussion();
    const key = proposal?.documentType ?? stored?.attribute('extDocumentType');
    const version = proposal?.documentVersion ?? stored?.attribute('extDocumentVersion');
    const fixed = proposal || post;
    const token = fixed ? (key && version ? key + '@' + version : (proposal || key ? null : 'discussion')) : state.accepted;
    if (!directory || actor() !== owner) {
      return failed ? result('unavailable', '未能读取帖子类型。', token) : result('loading', '正在读取帖子类型。', token);
    }
    const { exact } = index(directory.types);
    const current = exact.get(token) ?? null;
    if (fixed && !current && token !== 'discussion') return result('unavailable', '此文稿的类型版本不可用，请保留源码。', token);
    if (post) return result('ready', '', token, current);
    const retained = proposal?.entryId ? proposal.originalTagIds : undefined;
    if (proposal?.entryId && (!retained || !fields.tags || (fields.tags.length === retained.length
      && fields.tags.every(tag => retained.includes(String(tag.id())))))) return result('ready', '', token, current);
    if (pending) return result('loading', '正在更新帖子类型。', token, current);

    const match = inferred(composer, retained);
    const reason = errorOf(match, directory.types);
    if (reason) return result(match.paused ? 'paused' : match.missing ? 'unavailable' : 'conflict', reason, token, current);
    const next = selection(match.type);
    if (proposal?.entryId) {
      return match.type?.typeKey === key ? result('ready', '', token, current, next)
        : result('conflict', '请保留原文的帖子类型，重新选择标签。', token, current, next);
    }
    if (token && token !== next && (proposal || !state.tags || changed(composer))) {
      const label = current?.label ?? (token === 'discussion' ? '普通讨论' : token);
      const nextLabel = match.type?.label ?? '普通讨论';
      const message = current && current.typeKey === match.type?.typeKey
        ? label + '版本已从 ' + current.typeVersion + ' 变为 ' + match.type.typeVersion + '，请核对。'
        : label + ' → ' + nextLabel + (proposal ? '，请恢复原标签或另建新稿。' : '，请核对类型。');
      return result('review', message, token, current, next);
    }
    if (!fixed && (state.accepted !== next || !state.tags || !sameTags(state.tags, inferredTypes.get(fields).ids))) {
      remember(state, fields, next);
    }
    return result('ready', '', next, match.type, next);
  }

  const forComposer = composer => contextFor(composer).definition;
  window.ExtDocumentTypes = { resolve, findType, selection, errorOf, contextFor, forComposer, inferred,
    restore, isReady: ready, reload: load, whenReady,
    async creationTags(key) {
      const data = await whenReady();
      if (!data) return [];
      const roots = new Set(data.rules.filter(rule => rule.typeKey === key && rule.enabled && rule.tagIds.length === 1)
        .map(rule => rule.tagIds[0]));
      return data.tags.filter(tag => tag.canStart && roots.has(tag.id));
    },
  };

  const componentSource = { className: 'ExtEditorCompletion-components', label: '正文组件', empty: '没有匹配的组件' };
  const supportsBibliography = type => type?.typeKey === 'article' || type?.typeKey === 'wiki';
  function componentOptions(type, query = '') {
    const labels = type.editorKey === 'wiki' ? window.ExtWikiComponentLabels : null;
    const needle = query.trim().toLowerCase();
    const options = [];
    for (const name of type.markers ?? []) {
      if (name === 'infobox|image=on') continue;
      const label = name === 'music.tracklist' ? '曲目列表' : labels && Object.hasOwn(labels, name) ? labels[name] : null;
      if (!name.toLowerCase().startsWith(needle) && !label?.includes(needle)) continue;
      const text = '{{' + name + '}}';
      options.push({ key: name, label: label ?? name, detail: label ? text : null, text });
    }
    if (supportsBibliography(type) && ('bibliography'.startsWith(needle) || '参考文献'.includes(needle))) {
      options.push({ key: 'bibliography', label: '参考文献', detail: '{{bibliography}}', text: '{{bibliography}}' });
    }
    return options;
  }

  function canInsertComponent(composer, mark, text, parser) {
    const type = forComposer(composer);
    return Boolean(type?.markers?.length || supportsBibliography(type)) && !(type.typeKey === 'wiki' && window.ExtWikiMetadataAt?.(parser, mark.start));
  }

  window.ExtEditorCompletion?.registerMatcher('component', (mark, composer, text, parser) => {
    if (!canInsertComponent(composer, mark, text, parser)) return null;
    const type = forComposer(composer);
    return { source: componentSource, query: mark.head, options: componentOptions(type, mark.head), context: type };
  });

  window.ExtEditorCompletion?.registerInsertAction('document-component', {
    label: '正文组件', detail: '{{ … }}', icon: 'fas fa-cubes', order: 48,
    available: canInsertComponent,
    submenu: composer => ({
      ...componentSource, options: componentOptions(forComposer(composer)),
      replacement(text, match, parser) {
        const edit = parser.placeBlock(text, match);
        if (edit.end === parser.value.length) edit.text += '\n\n';
        return edit;
      },
    }),
  });

  function reviewSwitch(composer, context) {
    const fields = composer.fields;
    const state = discussions.get(fields);
    const from = context.definition?.typeKey;
    const to = context.inferredSelection.split('@')[0];
    const removed = [];
    if (to !== 'bounty.question' && fields.extBounty) removed.push('悬赏设置');
    if (to !== 'music.playlist' && fields.extMusic?.folderId) removed.push('歌单来源目录');
    if (['wiki', 'article'].includes(from) && !['wiki', 'article'].includes(to)) removed.push('书目与署名');
    const accept = () => {
      const current = contextFor(composer);
      if (fields !== composer.fields || current.status !== 'review' || current.inferredSelection !== context.inferredSelection) return;
      if (to !== 'bounty.question') delete fields.extBounty;
      if (to !== 'music.playlist') delete fields.extMusic;
      if (!['wiki', 'article'].includes(to)) {
        window.ExtBibliography?.load(composer, {});
        delete fields.extWikiBylines;
        delete fields.extReviewSummary;
      }
      remember(state, fields, current.inferredSelection);
      window.ExtPostTemplates?.restore(composer, null);
      window.ExtDrafts?.markEdited(composer);
    };
    return [
      removed.length ? '切换将移除' + removed.join('、') + '，可先保存草稿。' : null,
      m('button.Button.Button--link[type=button]', { onclick: accept }, '切换类型'),
      state.tags && !sameTags(state.tags, inferredTypes.get(fields).ids) &&
        m('button.Button.Button--link[type=button]', { onclick: () => { fields.tags = [...state.tags]; } }, '还原标签'),
    ];
  }

  function statusItem(composer, items) {
    const context = contextFor(composer);
    const type = context.definition;
    if (context.status === 'ready') {
      if (context.action === 'discussion' && type && !supportsBibliography(type)) {
        items.add('ext-document-type', m('div.ExtPostType-status', type.label), 6);
      }
      return;
    }
    if (context.status === 'loading') return;
    items.add('ext-type-conflict', m('div[role=status].ExtPostType-status', [
      context.reason,
      context.status === 'review' && context.action === 'discussion' && reviewSwitch(composer, context),
      context.status === 'unavailable' && m('button.Button.Button--link[type=button]', { onclick: load }, '重试'),
    ]), 6);
  }

  app.initializers.add('local-ext-document-types', () => {
    const { extend, override } = flarum.reg.get('core', 'common/extend');
    for (const name of ['DiscussionComposer', 'EditPostComposer']) {
      flarum.reg.onLoad('core', 'forum/components/' + name, module => {
        const prototype = (module.default ?? module).prototype;
        extend(prototype, 'oninit', function () {
          if (name === 'DiscussionComposer') {
            discussions.set(this.composer.fields, { accepted: null, tags: null });
            load();
          } else if (this.attrs.post?.number() === 1 && !ready()) load();
        });
        extend(prototype, 'headerItems', function (items) {
          statusItem(this.composer, items);
        });
        if (name === 'DiscussionComposer') extend(prototype, 'data', function (data) {
          const context = contextFor(this.composer);
          if (context.status === 'ready') data.extDocumentSelection = context.selection;
        });
        override(prototype, 'onsubmit', function (original, ...args) {
          const context = contextFor(this.composer);
          if (context.status === 'ready' || (context.action === 'proposal' && context.status === 'review')) {
            return original(...args);
          }
          app.alerts.show({ type: 'warning' }, context.reason);
          if (!ready()) load();
        });
        extend(prototype, 'loaded', function (_, error) {
          const code = error?.response?.errors?.[0]?.code;
          if (['document_type_changed', 'document_creation_paused', 'conflicting_type_tags'].includes(code)) load();
        });
      });
    }
  });
})();

module.exports = {};
