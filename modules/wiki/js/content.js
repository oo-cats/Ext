(() => {
  'use strict';

  const references = new WeakMap();
  const pendingReads = new Map();
  const viewer = () => app.session.user?.id() ?? 'guest';
  const components = new WeakMap();
  const drafts = new WeakMap();
  const refresh = new WeakMap();
  const previewReads = new WeakMap();
  const titles = {
    infobox: '条目资料', cover: '封面', tags: '标签', related: '关联条目', ratings: '条目评分', backlinks: '反向链接',
  };
  const scoreLabels = [
    '难以推荐', '很失望', '有明显不足', '稍逊预期', '中规中矩',
    '还不错', '值得体验', '很推荐', '非常出色', '心中满分',
  ];
  const get = (path, options = {}) => app.request({
    url: app.forum.attribute('apiUrl') + '/ext/wiki' + path, background: true, ...options,
  }).then(response => response.data);
  window.ExtWikiComponentRenderers ??= new Map();
  const link = (href, text, attrs) => m(flarum.reg.get('core', 'common/components/Link'), { href, ...attrs }, text);
  const discussionPath = (id, number = 1) => number === 1
    ? app.route('discussion', { id })
    : app.route('discussion.near', { id, near: number });

  function image(data, alt = '', className = '') {
    return data?.src ? m('img.ExtWiki-image', {
      src: data.src, alt, className, loading: 'lazy', decoding: 'async', referrerpolicy: 'no-referrer',
      ...(Number.isInteger(data.width) && data.width > 0 && Number.isInteger(data.height) && data.height > 0
        ? { width: data.width, height: data.height } : {}),
      onerror: event => { event.currentTarget.hidden = true; },
    }) : null;
  }
  function info(block, { title, category, aliases, summary, facts, image: picture }) {
    return [
      block.endsWith('|image=off') ? null : image(picture, title),
      m('strong', title), m('p', category?.name ?? '未分类'),
      aliases.length ? m('p', `别名 · ${aliases.join('、')}`) : null,
      summary ? m('p.ExtWiki-summary', summary) : null,
      facts?.length ? m('dl.ExtWiki-facts', facts.map(({ key, label, values }) =>
        m.fragment({ key }, [m('dt', label), m('dd', values.map(String).join('、'))]))) : null,
    ];
  }

  function tagsView(items, preview = false) {
    if (!items.length) return m('p.ExtWiki-note', '暂无标签');
    return m('ul.ExtWiki-tags', items.map(({ key, label }) => m('li', { key },
      preview ? m('span.ExtWiki-tagChip', label) : link(
        app.route('ext.wiki') + '?' + new URLSearchParams([['tags[]', key]]), label, { className: 'ExtWiki-tagChip' }
      ))));
  }

  function draftBlock(block, data) {
    if (block === 'cover') return image(data.image, data.infobox.title);
    if (block === 'tags') return tagsView(data.tags, true);
    if (block === 'related') {
      const items = data.related?.items ?? [];
      if (!items.length) return m('p.ExtWiki-note', '暂无关联条目');
      return [
        m('ul', items.map(item => m('li', { key: item.id }, [image(item.image, '', 'ExtWiki-thumb'), item.title]))),
        data.related.next ? m('small', '预览前 ' + items.length + ' 个条目') : null,
      ];
    }
    return info(block, data.infobox);
  }

  function renderDraft(root, nodes, source, composer, book, sample) {
    const key = JSON.stringify([source, book, sample?.url, sample?.cover]);
    let state = drafts.get(root);
    if (state?.key === key) {
      const previous = state.nodes;
      state.nodes = nodes;
      if (book?.fieldCitations?.length || sample || nodes.some(({ mount }) => !previous.some(node => node.mount === mount))) state.draw(state.data, state.error);
      return;
    }
    state?.request.abort();
    clearTimeout(state?.timer);
    state = { key, nodes, request: new AbortController() };
    drafts.set(root, state);
    const draw = state.draw = (data, error) => {
      if (data && sample?.cover) {
        const image = { src: sample.cover };
        data = { ...data, image, infobox: { ...data.infobox, image } };
      }
      state.data = data;
      state.error = error;
      if (data && (book?.fieldCitations?.length || sample)) {
        const labels = data.linked ?? [];
        if (sample) {
          const row = { key: 'sample', title: sample.title, url: sample.url, publication: 'Bangumi' };
          window.ExtBibliography.render(root, { bibliography: [row], fieldCitations:
            (data.addedFields ?? []).map(field => ({ ...field, key: row.key })) }, null, true);
        } else window.ExtBibliography.render(root, { ...book, fieldCitations: labels }, null, true);
      }
      for (const { mount, block } of state.nodes) {
        if (!mount.isConnected) continue;
        const line = Number(error?.detail?.match(/第\s*(\d+)\s*行/)?.[1]);
        const body = error ? m('p', { role: 'alert' }, [
          /[\u4e00-\u9fff]/.test(error.detail) ? error.detail : '无法预览资料，请检查 YAML 格式、标签和图片权限。',
          line && composer?.editor ? m('button.Button.Button--link[type=button]', {
            onclick: () => window.ExtEditorCompletion.focusLine(composer, line, source.content),
          }, '定位') : null,
        ])
          : data ? draftBlock(block, data)
            : m('p', { role: 'status' }, '正在读取资料预览…');
        m.render(mount, m('section.ExtWiki-panel', { 'aria-label': titles[block.split('|')[0]] }, body));
      }
    };
    draw(null, false);
    state.timer = setTimeout(async () => {
      if (!root.isConnected) return;
      try {
        const { data } = await window.ExtEditorCompletion.request('/wiki/preview', {
          method: 'POST', body: source, signal: state.request.signal,
        });
        if (drafts.get(root) === state) draw(data, false);
      } catch (error) {
        if (!state.request.signal.aborted) draw(null, error);
      }
    }, 200);
  }

  function read(root, path, preview) {
    const actor = viewer();
    const key = `${actor}:${path}`;
    const run = () => {
      if (!pendingReads.has(key)) pendingReads.set(key, get(path).finally(() => pendingReads.delete(key)));
      return pendingReads.get(key);
    };
    if (!preview) return run();
    let cache = previewReads.get(root);
    if (cache?.viewer !== actor) {
      cache = { viewer: actor, requests: new Map() };
      previewReads.set(root, cache);
    }
    const { requests } = cache;
    if (!requests.has(path)) {
      if (requests.size === 24) requests.delete(requests.keys().next().value);
      const request = run().catch(error => {
        if (requests.get(path) === request) requests.delete(path);
        throw error;
      });
      requests.set(path, request);
    }
    return requests.get(path);
  }

  function referenceCard(item, inert, anchor, label) {
    const { category, summary, image: picture } = item.card;
    const body = [
      image(picture, '', 'ExtWiki-cardImage'),
      m('span.ExtWiki-cardBody', [
        m('strong', label || item.title),
        category ? m('span.ExtWiki-cardCategory', category.name) : null,
        summary ? m('span.ExtWiki-cardSummary', summary) : null,
      ]),
    ];
    return inert ? m('span.ExtWiki-card', body) : link(discussionPath(item.id) + anchor, body, { className: 'ExtWiki-card' });
  }

  function renderReference(state, content) {
    if (!state.mount) {
      state.mount = document.createElement('span');
      state.node.replaceChildren(state.mount);
    }
    m.render(state.mount, content);
  }

  async function resolveReferences(root, nodes, preview) {
    const byId = new Map();
    for (const state of nodes) {
      if (!byId.has(state.id)) byId.set(state.id, []);
      byId.get(state.id).push(state);
    }

    const current = state => references.get(state.node) === state && root.contains(state.node)
      && state.node.isConnected && state.viewer === viewer() && state.node.dataset.entry === state.id
      && (state.mount ? state.mount.parentNode === state.node : state.node.textContent === state.label);
    const ids = [...byId.keys()];
    const inert = preview && !app.routes?.discussion;
    for (let offset = 0; offset < ids.length; offset += 50) {
      if (nodes[0].viewer !== viewer()) return;
      const batch = ids.slice(offset, offset + 50);
      const cardIds = batch.filter(id => byId.get(id).some(state => state.card));
      const path = `/entries?ids=${batch.join(',')}${cardIds.length ? '&cardIds=' + cardIds.join(',') : ''}`;
      try {
        const items = new Map((await read(root, path, preview)).map(item => [String(item.id), item]));
        for (const id of batch) {
          const item = items.get(id);
          for (const state of byId.get(id)) {
            if (!current(state)) continue;
            if (state.card && item?.card) renderReference(state, referenceCard(item, inert, state.fragment, state.label));
            else if (!state.card && item) {
              const label = state.label || item.title;
              renderReference(state, inert ? m('span', label) : link(discussionPath(item.id) + state.fragment, label));
            } else renderReference(state, state.label || '条目不可用');
          }
        }
      } catch {
        for (const id of batch) {
          for (const state of byId.get(id)) {
            if (!current(state)) continue;
            renderReference(state, [state.label, ' ', m('button.Button.Button--link[type=button]', {
              onclick: () => {
                renderReference(state, state.label);
                resolveReferences(root, [state], preview);
              },
            }, '重新加载引用')]);
          }
        }
      }
    }
  }

  // Rank is one-based. Each bin represents all votes for one integer score.
  function medianScore({ distribution, count }) {
    const lower = Math.ceil(count / 2);
    const upper = Math.floor(count / 2) + 1;
    let total = 0;
    let first;
    for (const [index, votes] of distribution.entries()) {
      total += votes;
      if (total >= lower) first ??= index + 1;
      if (total >= upper) return (first + index + 1) / 2;
    }
  }

  function ratingStats(rating) {
    if (!rating.count) return null;
    return m('.ExtWiki-ratingStats', [
      m('span', ['中位数', m('b', medianScore(rating))]),
      rating.variance == null ? null : m('span', ['样本方差', m('b', rating.variance.toFixed(2))]),
    ]);
  }

  const compactCount = new Intl.NumberFormat('zh-CN', { notation: 'compact', maximumSignificantDigits: 3 });

  function voteShare(count, total) {
    const percent = count / total * 100;
    if (count && percent < .1) return '<0.1%';
    if (count < total && percent > 99.9) return '>99.9%';
    return percent.toFixed(1) + '%';
  }

  function ratingDistribution(rating, selected, choose) {
    const peak = Math.max(...rating.distribution);
    return m('.ExtWiki-ratingHistogram', {
      role: 'group', 'aria-label': '各分数的评分人数', className: peak >= 1000 ? 'is-dense' : '',
    },
      rating.distribution.map((count, index) => {
        const value = index + 1;
        const description = `${value} 分 · ${scoreLabels[index]}`;
        const detail = peak ? `${count.toLocaleString()} 人 · ${voteShare(count, rating.count)}` : null;
        return m(choose ? 'label.ExtWiki-ratingChoice' : 'span.ExtWiki-ratingChoice', {
          key: value, role: choose ? undefined : 'img', tabindex: choose ? undefined : 0,
          'aria-label': choose ? undefined : `${value} 分 · ${detail}`,
        }, [
          choose ? m('input[type=radio]', {
            name: 'score', value, checked: selected === value,
            'aria-label': detail ? description + '，' + detail : description,
            onchange: () => choose(value),
          }) : null,
          peak ? m('span.ExtWiki-ratingBar', { 'aria-hidden': 'true' }, count ? [
            m('span.ExtWiki-ratingCount', count < 10000 ? count : compactCount.format(count)),
            m('span.ExtWiki-ratingFill', { style: { height: `${count / peak * 100}%` } }),
          ] : null) : null,
          m('span.ExtWiki-ratingNumber', value),
          detail ? m('span.ExtWiki-ratingDetail', { 'aria-hidden': 'true' }, `${value} 分 · ${detail}`) : null,
        ]);
      }));
  }

  function ratingView(rating, state, choose, update, preview) {
    if (!rating) return m('p', '暂时无法读取评分');
    const score = state.score;
    const saved = score !== null && score === rating.myScore;
    const selection = score === null ? '选择分数' : [
      `${saved ? '已评 ' : ''}${score} 分`, m('span.ExtWiki-ratingLabel', ' · ' + scoreLabels[score - 1]),
    ];
    const { overview, form } = window.ExtRating;
    return [
      overview(rating, 10, 1, ratingStats(rating)),
      !preview && rating.canRate ? form({
        className: 'ExtWiki-ratingForm', legend: '我的条目评分', status: selection, busy: state.busy,
        canSave: score !== null && !saved, canWithdraw: saved,
        save: saved ? null : () => update(score), withdraw: () => update(null),
        fields: ratingDistribution(rating, score, choose),
      }) : rating.count ? ratingDistribution(rating) : null,
    ];
  }

  function renderBlocks(root, nodes, entry, preview) {
    const requested = [...new Set(nodes.map(node => node.block))];
    const contentPath = `/entries/${entry}/content`;
    const query = (blocks, cursor) => {
      const list = blocks.map(block => {
        const [key, ...args] = block.split('|');
        return { key, ...(args.length ? { params: Object.fromEntries(args.map(arg => arg.split('='))) } : {}) };
      });
      return `${contentPath}?blocks=${encodeURIComponent(JSON.stringify(list))}${cursor ? `&cursor=${encodeURIComponent(cursor)}` : ''}`;
    };
    const vote = { score: null, busy: false };
    const loadingMore = new Set();
    const listErrors = new Set();
    const blockErrors = new Set();
    const data = Object.create(null);
    let loading = false;
    let refreshAgain = false;

    const draw = () => {
      let announceError = true;
      for (const { node, mount, block } of nodes) {
        if (!mount.isConnected) continue;
        let content;
        let hidden = false;
        const title = titles[block] ?? titles[block.split('|')[0]];
        const unavailable = preview ? `组件暂不可用 · {{${block}}}` : `${title ?? 'Wiki 组件'}暂不可用`;
        if (!data[block]) {
          if (!blockErrors.has(block)) content = m('p', { role: 'status' }, '正在加载…');
        } else if (data[block].status !== 'ok') {
          content = m('p.ExtWiki-note', unavailable);
        } else if (block === 'cover') {
          const picture = data[block].data;
          hidden = !picture.image && !blockErrors.has(block);
          content = image(picture.image, picture.title);
        } else if (block.split('|')[0] === 'infobox') {
          content = info(block, data[block].data);
        } else if (block === 'tags') {
          content = tagsView(data[block].data.items);
        } else if (block === 'ratings') {
          const { data: stats, viewer } = data[block];
          content = ratingView(stats && { ...stats, ...viewer }, vote, chooseRating, updateRating, preview);
        } else if (block === 'related' || block === 'backlinks') {
          const page = data[block];
          content = [
            page.data.items.length ? m('ul', page.data.items.map(item => m('li', { key: item.id },
              link(discussionPath(item.discussionId ?? item.id, item.number), [
                image(item.image, '', 'ExtWiki-thumb'),
                item.number > 1 ? `${item.title} · #${item.number}` : item.title,
              ], block === 'backlinks' && item.number > 1 ? { 'data-ext-post-id': item.id } : undefined))))
              : m('p', block === 'backlinks' ? '暂无反向链接' : '暂无条目'),
            page.nextCursor ? m('button.Button[type=button]', {
              disabled: loadingMore.has(block), onclick: () => more(block, page.nextCursor),
            }, '加载更多') : null,
            listErrors.has(block) ? m('p', { role: 'alert' }, '加载失败，请重试') : null,
          ];
        } else {
          const component = data[block];
          const renderer = window.ExtWikiComponentRenderers.get(component.rendererKey);
          content = renderer ? m(renderer, { entryId: entry, data: component.data, preview }) : m('p.ExtWiki-note', unavailable);
        }
        let retry;
        if (blockErrors.has(block)) {
          retry = m('.ExtWiki-loadError', [
            m('p', { role: announceError ? 'status' : undefined }, loading ? '正在重试…' : '组件加载失败'),
            m('button.Button[type=button]', { disabled: loading, onclick: () => load(true) }, '重试'),
          ]);
          announceError = false;
        }
        node.hidden = hidden;
        m.render(mount, m('section.ExtWiki-panel', { className: block === 'ratings' ? 'ExtWiki-ratings' : '', 'aria-label': title ?? block }, [content, retry]));
      }
    };

    const more = async (block, before) => {
      if (loadingMore.has(block)) return;
      const previous = data[block];
      loadingMore.add(block);
      listErrors.delete(block);
      draw();
      try {
        const { components: [page] } = await read(root, query([block], before), preview);
        if (data[block] !== previous) return;
        if (page.status !== 'ok') throw new Error('unavailable');
        data[block] = { ...page, data: { ...page.data, items: previous.data.items.concat(page.data.items) } };
      } catch {
        if (data[block] === previous) listErrors.add(block);
      } finally {
        loadingMore.delete(block);
        draw();
      }
    };

    const chooseRating = score => {
      vote.score = score;
      draw();
    };

    const updateRating = async score => {
      if (vote.busy) return;
      vote.busy = true;
      draw();
      try {
        const result = await get(`/entries/${entry}/rating`, { method: 'PUT', body: { score }, errorHandler() {} });
        const { myScore, canRate, ...statistics } = result;
        data.ratings.data = statistics;
        data.ratings.viewer = { myScore, canRate };
        vote.score = myScore;
      } catch {
        app.alerts.show({ type: 'error' }, '评分保存失败，请重试。');
      } finally {
        vote.busy = false;
        draw();
      }
    };

    const load = async (retry = false) => {
      if (loading) {
        if (!retry) refreshAgain = true;
        return;
      }
      const blocks = retry ? requested.filter(block => blockErrors.has(block)) : requested;
      if (!blocks.length || !nodes.some(({ mount }) => mount.isConnected)) return;
      loading = true;
      draw();
      try {
        for (let offset = 0; offset < blocks.length; offset += 12) {
          if (!nodes.some(({ mount }) => mount.isConnected)) return;
          const batch = blocks.slice(offset, offset + 12);
          try {
            const { components: items } = await read(root, query(batch), preview);
            if (!Array.isArray(items) || items.length !== batch.length) throw new Error('incomplete Wiki response');
            batch.forEach((block, index) => {
              if (block === 'ratings' && data.ratings?.status !== 'ok') vote.score = items[index]?.viewer?.myScore ?? null;
              data[block] = items[index];
              blockErrors.delete(block);
            });
          } catch {
            for (const block of batch) blockErrors.add(block);
          }
        }
      } finally {
        loading = false;
        draw();
        if (refreshAgain) {
          refreshAgain = false;
          load();
        }
      }
    };
    if (!preview) refresh.set(root, load);
    load();
  }

  document.addEventListener('ext:render-content', ({ detail: { root, entry, postId, isWiki, isArticle, preview, wikiPreview, composer, book, anchor, reading } }) => {
    if ((isWiki || isArticle) && !preview && postId) {
      const post = app.store.getById('posts', postId);
      if (post) window.ExtBibliography.render(root, post.attribute('extBibliography'), anchor, false);
      if (post) window.ExtWikiBylines.render(root, post.attribute('extWikiBylines'), '', app.route.discussion(post.discussion(), 1));
    }
    if (preview && composer && (isWiki || window.ExtDocumentTypes.forComposer(composer)?.typeKey === 'article')) {
      window.ExtWikiBylines?.previewNotes(root, composer);
    }
    if (preview && (isWiki || isArticle || (composer && window.ExtDocumentTypes.forComposer(composer)?.typeKey === 'article'))) {
      book ??= composer && window.ExtBibliography.get(composer);
      window.ExtBibliography.render(root, book, anchor, true);
    }
    const collection = window.ExtWikiCollection;
    let collectionAnchor;
    const refs = [];
    for (const node of root.querySelectorAll('.ExtWiki-reference, .ExtWiki-reference-card')) {
      const id = node.dataset.entry;
      const card = node.classList.contains('ExtWiki-reference-card');
      const prior = references.get(node);
      const mounted = prior?.mount?.parentNode === node;
      const label = mounted ? prior.label : node.textContent;
      if (prior?.id === id && prior.card === card && prior.viewer === viewer()
        && (mounted || (!prior.mount && prior.label === label))) continue;
      if (mounted) node.textContent = label;
      const state = { node, id, card, label, fragment: node.dataset.anchor ? '#' + node.dataset.anchor : '', viewer: viewer() };
      references.set(node, state);
      refs.push(state);
    }
    if (refs.length) resolveReferences(root, refs, preview);

    const nodes = [];
    const draftNodes = [];
    for (const node of root.querySelectorAll('.ExtWiki-component')) {
      const block = node.dataset.component;
      const key = block.split('|', 1)[0];
      if (isWiki && key === 'collection' && collection) {
        if (node.closest('pre, code')) continue;
        const match = /^collection(?:\|mode=(watch|play))?$/.exec(block);
        if (!match) continue;
        if (collectionAnchor) {
          if (preview && collectionAnchor.kind !== (match[1] ?? null)) {
            node.hidden = false;
            node.textContent = '收藏模式重复，请只保留一种。';
          } else node.hidden = true;
        } else collectionAnchor = { node, kind: match[1] ?? null };
        continue;
      }
      const isDraft = preview && isWiki && ['infobox', 'cover', 'tags', 'related'].includes(key);
      const existing = components.get(node);
      if (existing?.parentNode === node) {
        if (isDraft) draftNodes.push({ node, mount: existing, block });
        continue;
      }
      if (!isWiki) {
        node.replaceWith(document.createTextNode(node.textContent));
        continue;
      }
      const mount = document.createElement('div');
      components.set(node, mount);
      node.replaceChildren(mount);
      (isDraft ? draftNodes : nodes).push({ node, mount, block });
    }
    if (reading && collectionAnchor) {
      collectionAnchor.node.hidden = true;
    } else collection?.render(root, { entry, preview, anchor: collectionAnchor });
    const sample = preview && composer?.extTemplateType && window.ExtWikiBangumiSample(composer);
    if (reading) {
      for (const { mount, block } of draftNodes) {
        const body = reading.fields ? draftBlock(block, reading.fields) : m('p.ExtWiki-note', '此版资料暂不可用');
        m.render(mount, m('section.ExtWiki-panel', { 'aria-label': titles[block.split('|')[0]] }, body));
      }
      for (const { node } of nodes) {
        const label = document.createElement('small');
        label.className = 'ExtWiki-note';
        label.textContent = '当前统计';
        node.prepend(label);
      }
    } else if (draftNodes.length || (preview && isWiki && (book?.fieldCitations?.length || sample))) {
      const source = wikiPreview ?? { content: composer?.fields.content(), entryId: entry };
      const request = book?.fieldCitations?.length ? { ...source, fieldCitations: book.fieldCitations } : source;
      renderDraft(root, draftNodes, request, composer, book, sample);
    } else if (preview && drafts.has(root)) {
      const previous = drafts.get(root);
      previous.request.abort();
      clearTimeout(previous.timer);
      drafts.delete(root);
    }
    if (!nodes.length) return;
    if (!entry) {
      for (const { mount, block } of nodes) {
        const label = `${titles[block] ?? block} · 发布后显示`;
        m.render(mount, m('p.ExtWiki-note', label));
      }
      return;
    }
    if (!preview) root.dataset.extWikiEntry = entry;
    renderBlocks(root, nodes, entry, preview);
  });

  document.addEventListener('ext:wiki-fields-saved', ({ detail: { entry } }) => {
    for (const root of document.querySelectorAll('[data-ext-wiki-entry]')) {
      if (root.dataset.extWikiEntry === String(entry)) refresh.get(root)?.();
    }
  });
})();

module.exports = {};
