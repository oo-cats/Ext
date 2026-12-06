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
      src: data.src, alt, className, loading: 'lazy', decoding: 'async',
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
    return info(block, data.infobox);
  }

  function renderDraft(root, nodes, source) {
    const key = JSON.stringify(source);
    let state = drafts.get(root);
    if (state?.key === key) {
      const previous = state.nodes;
      state.nodes = nodes;
      if (nodes.some(({ mount }) => !previous.some(node => node.mount === mount))) state.draw(state.data, state.error);
      return;
    }
    state?.request.abort();
    clearTimeout(state?.timer);
    state = { key, nodes, request: new AbortController() };
    drafts.set(root, state);
    const draw = state.draw = (data, error) => {
      state.data = data;
      state.error = error;
      for (const { mount, block } of state.nodes) {
        if (!mount.isConnected) continue;
        const body = error ? m('p', { role: 'alert' }, '无法预览资料，请检查 YAML 格式、标签和图片权限。')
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
      } catch {
        if (!state.request.signal.aborted) draw(null, true);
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

  function referenceCard(item, inert) {
    const { category, summary, image: picture } = item.card;
    const body = [
      image(picture, '', 'ExtWiki-cardImage'),
      m('span.ExtWiki-cardBody', [
        m('strong', item.title),
        category ? m('span.ExtWiki-cardCategory', category.name) : null,
        summary ? m('span.ExtWiki-cardSummary', summary) : null,
      ]),
    ];
    return inert ? m('span.ExtWiki-card', body) : link(discussionPath(item.id), body, { className: 'ExtWiki-card' });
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
            if (state.card && item?.card) renderReference(state, referenceCard(item, inert));
            else if (!state.card && item) renderReference(state, inert ? m('span', state.label) : link(discussionPath(item.id), state.label));
            else if (state.mount) renderReference(state, state.label);
          }
        }
      } catch {
        for (const id of cardIds) {
          for (const state of byId.get(id)) {
            if (!state.card || !current(state)) continue;
            renderReference(state, [state.label, ' ', m('button.Button.Button--link[type=button]', {
              onclick: () => {
                renderReference(state, state.label);
                resolveReferences(root, [state], preview);
              },
            }, '重试加载卡片')]);
          }
        }
      }
    }
  }

  function ratingDistribution(rating) {
    return m('.ExtWiki-ratingDistribution', [
      m('ol.ExtWiki-ratingHistogram', { 'aria-hidden': 'true' }, rating.histogram.map((count, index) => {
        const score = index + 1;
        const percent = count / rating.count * 100;

        return m('li', { key: score, title: `${score} 分 · ${count} 人 · ${percent.toFixed(1)}%` }, [
          m('span.ExtWiki-ratingBar', count ? m('span', { style: { height: `${percent}%` } }) : null),
          score,
        ]);
      })),
      m('details.ExtWiki-ratingDetails', [
        m('summary', '评分分布明细'),
        m('ul.ExtWiki-ratingCounts', rating.histogram.map((count, index) => m('li', `${index + 1} 分 · ${count} 人`))),
        rating.variance === null ? null : m('p', `样本方差 ${rating.variance.toFixed(2)}`),
      ]),
    ]);
  }

  function ratingView(rating, state, choose, update, preview) {
    if (rating === null) return m('p', '暂时无法读取评分');
    const score = state.score;
    const selection = score === null ? '选择分数' : `${score === rating.own ? '已评 ' : ''}${score} 分 · ${scoreLabels[score - 1]}`;
    const { overview, form } = window.ExtRating;
    return [
      overview(rating, 10, 1, rating.count ? ratingDistribution(rating) : null),
      !preview && rating.canRate ? form({
        className: 'ExtWiki-ratingForm', legend: '我的条目评分', status: selection, busy: state.busy,
        canSave: score !== null && score !== rating.own, canWithdraw: rating.own !== null,
        save: () => update(score), withdraw: () => update(null), error: state.error ? '评分保存失败' : '',
        fields: m('.ExtWiki-ratingChoices', scoreLabels.map((label, index) => {
          const value = index + 1;
          const description = `${value} 分 · ${label}`;

          return m('label.ExtWiki-ratingChoice', { key: value, title: description }, [
            m('input[type=radio]', {
              name: 'score', value, checked: score === value, 'aria-label': description,
              onchange: () => choose(value),
            }),
            m('span', value),
          ]);
        })),
      }) : null,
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
    const ratingShape = score => score ? { own: score.myScore, average: score.average, histogram: score.distribution,
      count: score.count, variance: score.variance, canRate: score.canRate } : null;
    const vote = { score: null, busy: false, error: false };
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
          content = ratingView(ratingShape(data[block].data), vote, chooseRating, updateRating, preview);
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
        m.render(mount, m('section.ExtWiki-panel', { 'aria-label': title ?? block }, [content, retry]));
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
      vote.error = false;
      draw();
    };

    const updateRating = async score => {
      if (vote.busy) return;
      vote.busy = true;
      vote.error = false;
      draw();
      try {
        const result = await get(`/entries/${entry}/rating`, { method: 'PUT', body: { score } });
        data.ratings.data = result;
        vote.score = result.myScore;
      } catch {
        vote.error = true;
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
              if (block === 'ratings' && data.ratings?.status !== 'ok') vote.score = items[index]?.data?.myScore ?? null;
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

  document.addEventListener('ext:render-content', ({ detail: { root, entry, isWiki, preview, wikiPreview, composer } }) => {
    const collection = window.ExtWikiCollection;
    collection?.render(root, { entry, isWiki, preview });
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
      const state = { node, id, card, label, viewer: viewer() };
      references.set(node, state);
      refs.push(state);
    }
    if (refs.length) resolveReferences(root, refs, preview);

    const nodes = [];
    const draftNodes = [];
    for (const node of root.querySelectorAll('.ExtWiki-component')) {
      const block = node.dataset.component;
      if (isWiki && block === 'collection' && collection) continue;
      const isDraft = preview && isWiki && ['infobox', 'cover', 'tags'].includes(block.split('|')[0]);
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
    if (draftNodes.length) {
      const source = wikiPreview ?? { content: composer?.fields.content(), entryId: entry };
      renderDraft(root, draftNodes, source);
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
