(() => {
  'use strict';

  const partSelectors = {
    'post.author': '.Post-header',
    'post.author.avatar': '.Post-avatar',
    'post.author.name': '.PostUser-name > a',
    'post.author.time': '.PostMeta > .Button',
    'post.body': '.Post-body',
    'post.footer': '.Post-footer',
    'post.action': '.Post-actions :is(.ExtPosts-actionIcon,.ExtPosts-tipButton)',
    'markdown.h1': '.Post-body h1',
    'markdown.h2': '.Post-body h2',
    'markdown.h3': '.Post-body h3',
    'markdown.h4': '.Post-body h4',
    'markdown.h5': '.Post-body h5',
    'markdown.h6': '.Post-body h6',
    'markdown.paragraph': '.Post-body > p',
    'markdown.link': '.Post-body a:not(.Button,.ExtWiki-card,.ExtAttachments-postDocument,.ExtPosts-toc a)',
    'markdown.list': '.Post-body :is(ol,ul):not(.ExtMusic-card-tracks)',
    'markdown.quote': '.Post-body blockquote',
    'markdown.code': '.Post-body pre',
    'markdown.inline-code': '.Post-body :not(pre) > code',
    'markdown.table': '.Post-body table',
    'markdown.table-header': '.Post-body th',
    'markdown.table-cell': '.Post-body td',
    'markdown.details': '.Post-body details',
    'markdown.toc': '.Post-body .ExtPosts-toc',
    'markdown.toc.title': '.ExtPosts-toc :is(.ExtPosts-tocTitle,strong)',
    'markdown.toc.link': '.ExtPosts-toc a',
    'attachment.image': '.Post-body img:not(.ExtWiki-cardImage,.ExtCanvas-bannerImage,.ExtCanvas-bannerHighlight)',
    'attachment.document': '.Post-body .ExtAttachments-postDocument',
    'wiki.card': '.Post-body .ExtWiki-card',
    'wiki.card.title': '.ExtWiki-cardBody > strong',
    'wiki.card.cover': '.ExtWiki-cardImage',
    'wiki.card.meta': '.ExtWiki-cardCategory',
    'wiki.card.summary': '.ExtWiki-cardSummary',
    'music.track': '.Post-body .ExtMusic-ref[data-kind="track"]',
    'music.track.title': '.ExtMusic-ref[data-kind="track"] .ExtMusic-ref-title, .ExtMusic-card-track-title',
    'music.track.meta': '.ExtMusic-card-meta small:not(.ExtMusic-ref-now)',
    'music.track.status': '.ExtMusic-ref[data-kind="track"] :is(.ExtMusic-ref-now,.ExtMusic-ref-status), .ExtMusic-card-track .ExtMusic-ref-now',
    'music.track.action': '.ExtMusic-ref[data-kind="track"] .ExtMusic-ref-control, .ExtMusic-card-play',
    'music.playlist': '.Post-body :is(.ExtMusic-ref[data-kind="playlist"],.ExtMusic-tracklist)',
    'music.playlist.title': '.ExtMusic-ref[data-kind="playlist"] .ExtMusic-ref-title, .ExtMusic-tracklist-heading strong',
    'music.playlist.meta': '.ExtMusic-tracklist-heading small',
    'music.playlist.row': '.ExtMusic-card-track',
    'music.playlist.status': '.ExtMusic-ref[data-kind="playlist"] .ExtMusic-ref-status, .ExtMusic-tracklist-status',
    'music.playlist.action': '.ExtMusic-ref[data-kind="playlist"] .ExtMusic-ref-control, .ExtMusic-tracklist-actions .ExtMusic-ref-control',
    'bounty.card': '.Post-body .ExtBounty-card',
    'bounty.card.amount': '.ExtBounty-cardAmount > strong',
    'bounty.card.status': '.ExtBounty-card .ExtBounty-status',
    'bounty.card.criteria': '.ExtBounty-cardCriteria',
    'bounty.card.meta': '.ExtBounty-dates',
    'bounty.card.action': '.ExtBounty-winnerLink',
    'canvas.archive': '.Post-body .ExtCanvas-archiveEmbed',
    'canvas.archive.panel': '.ExtCanvas-archiveEmbed .ExtCanvas-banner',
    'canvas.archive.artwork': '.ExtCanvas-archiveEmbed .ExtCanvas-bannerArtwork',
    'canvas.archive.toolbar': '.ExtCanvas-archiveEmbed .ExtCanvas-bannerBar',
    'canvas.archive.action': '.ExtCanvas-archiveEmbed .ExtCanvas-bannerActions .Button',
    'canvas.archive.status': '.ExtCanvas-archiveEmbed .ExtCanvas-archiveStatus',
    'reply.toggle': '.ExtStyle-replyScope > .Button',
  };
  const parts = Object.entries(partSelectors);
  const chromeSelector = '.Dropdown-menu,.UserCard--popover,.ExtMusic-ref-menu,.ExtCanvas-layerPopup,.ExtCanvas-danmakuPopup';
  const ownedSelector = parts.map(([, selector]) => selector).join(', ');
  const ownedNodes = new WeakMap();
  const renderedLayers = new WeakMap();
  const active = new WeakMap();
  const lifted = new Map();
  const noLayers = new Map();

  const mode = () => document.documentElement.dataset.theme?.startsWith('dark') ? 'dark' : 'light';
  const scope = (version, kind, scheme = mode(), variant) => ({
    'data-ext-style-root': version, 'data-ext-style-kind': kind, 'data-style-mode': scheme, 'data-ext-style-variant': variant,
  });

  function sameLayerHosts(layers, next) {
    return layers.length === next.length && layers.every((item, index) => item.key === next[index].key && item.part === next[index].part);
  }

  /** Inject only platform-owned decorative nodes. The native component owns its content and event handlers. */
  function paintLayers(node, layers) {
    let rendered = renderedLayers.get(node);
    if (!layers.length) {
      rendered?.decoration.remove();
      renderedLayers.delete(node);
      if (node.classList.contains('ExtStyle-layerHost')) node.classList.remove('ExtStyle-layerHost');
      return;
    }
    if (rendered?.decoration.parentNode === node && sameLayerHosts(rendered.layers, layers)) return;
    rendered?.decoration.remove();
    const doc = node.ownerDocument;
    const decoration = doc.createElement('span');
    decoration.className = 'ExtStyle-themeLayers';
    decoration.setAttribute('aria-hidden', 'true');
    for (const { key } of layers) {
      const layer = doc.createElement('span');
      layer.dataset.styleLayer = key;
      decoration.append(layer);
    }
    node.classList.add('ExtStyle-layerHost');
    node.prepend(decoration);
    renderedLayers.set(node, { layers, decoration });
  }

  function setPart(node, keys, layerKeys) {
    const applied = ownedNodes.get(node) ?? new Set();
    const known = new Set(node.getAttribute('data-style-part')?.split(/\s+/).filter(Boolean).filter(key => !applied.has(key)));
    for (const key of keys) known.add(key);
    if (known.size) node.setAttribute('data-style-part', [...known].join(' '));
    else if (applied.size) node.removeAttribute('data-style-part');
    ownedNodes.set(node, new Set(keys));
    paintLayers(node, keys.flatMap(key => layerKeys.get(key) ?? []));
  }

  function assignPart(root, node, layerKeys) {
    if (!root.contains(node) || node.closest(chromeSelector)) return;
    if (node === root) {
      setPart(root, [root.dataset.extStyleKind === 'reply' ? 'reply.branch' : 'post.frame'], layerKeys);
    } else if (ownedNodes.has(node) || node.matches(ownedSelector)) {
      setPart(node, parts.filter(([, selector]) => node.matches(selector)).map(([key]) => key), layerKeys);
    }
  }

  function assignNodes(root, subtree, layerKeys) {
    if (subtree.nodeType !== 1 || !root.contains(subtree) || subtree.closest(chromeSelector)) return;
    assignPart(root, subtree, layerKeys);
    for (const node of subtree.querySelectorAll(chromeSelector)) node.dataset.extStyleChrome = '';
    for (const node of subtree.querySelectorAll(ownedSelector)) assignPart(root, node, layerKeys);
  }

  function groupLayers(layers) {
    const groups = new Map();
    for (const layer of layers ?? []) {
      let group = groups.get(layer.part);
      if (!group) groups.set(layer.part, group = []);
      group.push(layer);
    }
    return groups;
  }

  function layoutPopup(node, popup) {
    if (!node.isConnected || !popup.host.isConnected) return;
    const anchor = popup.host.getBoundingClientRect();
    const size = node.matches(':popover-open') ? node.getBoundingClientRect() : popup;
    const x = Math.max(4, Math.min(anchor.left + popup.dx, innerWidth - size.width - 4));
    const y = Math.max(4, Math.min(anchor.top + popup.dy, innerHeight - size.height - 4));
    node.style.setProperty('--ext-popup-left', x + 'px');
    node.style.setProperty('--ext-popup-top', y + 'px');
  }

  function lowerPopup(node) {
    lifted.delete(node);
    if (node.matches(':popover-open')) node.hidePopover();
    node.classList.remove('ExtStyle-popover');
    node.removeAttribute('popover');
    node.style.removeProperty('--ext-popup-left');
    node.style.removeProperty('--ext-popup-top');
  }

  function syncPopups(root) {
    for (const node of root.querySelectorAll(chromeSelector)) {
      node.dataset.extStyleChrome = '';
      if (!node.showPopover || node.classList.contains('ExtStyle-popover') && !lifted.has(node)) continue;
      const dropdown = node.closest('.Dropdown');
      const opened = !node.hidden && (!node.classList.contains('Dropdown-menu') || dropdown?.classList.contains('open'));
      if (!opened) {
        if (lifted.has(node)) lowerPopup(node);
        continue;
      }
      if (lifted.has(node)) continue;
      const rect = node.getBoundingClientRect();
      if (!rect.width || !rect.height) continue;
      const host = dropdown ?? node.parentElement;
      const anchor = host.getBoundingClientRect();
      const popup = { host, dx: rect.left - anchor.left, dy: rect.top - anchor.top, width: rect.width, height: rect.height };
      node.setAttribute('popover', 'manual');
      node.classList.add('ExtStyle-popover');
      layoutPopup(node, popup);
      try {
        node.showPopover();
        lifted.set(node, popup);
        layoutPopup(node, popup);
      } catch {
        lowerPopup(node);
      }
    }
  }

  function clearNodes(root) {
    for (const node of root.querySelectorAll('[data-style-part]')) if (ownedNodes.has(node)) setPart(node, [], noLayers);
    if (ownedNodes.has(root)) setPart(root, [], noLayers);
    for (const node of root.querySelectorAll('[data-ext-style-chrome]')) {
      if (lifted.has(node)) lowerPopup(node);
      delete node.dataset.extStyleChrome;
    }
  }

  function watch(root, theme) {
    const state = active.get(root);
    if (state?.version === theme?.versionId && state?.variant === theme?.variant) {
      if (state) syncPopups(root);
      return;
    }
    if (state) {
      state.observer.disconnect();
      active.delete(root);
      clearNodes(root);
    }
    if (!theme) return;
    const layerKeys = groupLayers(theme.layers);
    assignNodes(root, root, layerKeys);
    syncPopups(root);
    const observer = new MutationObserver(records => {
      let sync = false;
      for (const record of records) {
        if (record.type === 'attributes') {
          const node = record.target;
          if (node.matches('.Dropdown') || node.matches(chromeSelector)) sync = true;
          if (record.attributeName === 'data-kind') assignNodes(root, node, layerKeys);
          else if (record.attributeName === 'class') assignPart(root, node, layerKeys);
          continue;
        }
        for (const node of record.addedNodes) {
          if (node.nodeType !== 1 || node.classList.contains('ExtStyle-themeLayers')) continue;
          if (node.matches(chromeSelector)) node.dataset.extStyleChrome = '';
          assignNodes(root, node, layerKeys);
          sync = true;
        }
        for (const node of record.removedNodes) {
          if (node.nodeType !== 1) continue;
          if (lifted.has(node)) lowerPopup(node);
          for (const popup of node.querySelectorAll('.ExtStyle-popover')) if (lifted.has(popup)) lowerPopup(popup);
        }
        // Native components may redraw their own children in a styled host.
        const rendered = renderedLayers.get(record.target);
        if (rendered && rendered.decoration.parentNode !== record.target && root.contains(record.target)) {
          paintLayers(record.target, rendered.layers);
        }
      }
      if (sync) syncPopups(root);
    });
    observer.observe(root, { childList: true, subtree: true, attributes: true, attributeFilter: ['class', 'data-kind', 'hidden'] });
    active.set(root, { version: theme.versionId, variant: theme.variant, observer });
  }

  let reflow;
  function repositionPopups() {
    if (!lifted.size || reflow !== undefined) return;
    reflow = requestAnimationFrame(() => {
      reflow = undefined;
      for (const [node, popup] of lifted) {
        if (!node.isConnected) lowerPopup(node);
        else layoutPopup(node, popup);
      }
    });
  }

  // The module is shared with admin/workbench, but ordinary views never register their own global handlers.
  window.addEventListener('resize', repositionPopups);
  window.addEventListener('scroll', repositionPopups, { passive: true, capture: true });
  window.ExtStylePostRender = { mode, scope, watch };

  const icon = name => m('i.fas', { className: 'fa-' + name, 'aria-hidden': 'true' });
  const button = (label, classes = '') => m('button.Button', { type: 'button', className: classes }, label);
  const demoLink = { href: '#', onclick: event => event.preventDefault() };
  const emptyImage = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

  const play = classes => button(icon('play'), 'ExtMusic-ref-control ' + classes);

  function tracklistSample() {
    const tracks = [['夜色和路灯', '城市的声音'], ['沿河漫步', '城市的声音'], ['旧唱片商店', '城市的声音']];
    return m('.ExtMusic-tracklist', m('.ExtMusic-ref-ui', [
      m('.ExtMusic-tracklist-actions', [
        m('.ExtMusic-tracklist-heading', [icon('music'), m('strong', '曲目'), m('small', `${tracks.length} 首`)]),
        m('span.ExtMusic-ref-controls', play('ExtMusic-ref-play')),
      ]),
      m('.ExtMusic-card-list', m('ol.ExtMusic-card-tracks', tracks.map(([title, album], index) => m('li.ExtMusic-card-track', [
        m('span.ExtMusic-card-number', index + 1),
        m('.ExtMusic-card-meta', [
          m('span.ExtMusic-card-track-title', title), m('small', album),
          index === 0 ? m('small.ExtMusic-ref-now', '正在播放') : null,
        ]),
        play('ExtMusic-card-play'),
      ])))),
      m('.ExtMusic-tracklist-status', '已加入队列'),
    ]));
  }

  function musicSample() {
    const status = message => m('span.ExtMusic-ref-feedback', m('span.ExtMusic-ref-status[role=status]', message));
    return [
      m('span.ExtMusic-ref[data-kind=track]', m('span.ExtMusic-ref-ui', [
        m('span.ExtMusic-ref-title', [icon('music'), m('span', '夜色和路灯')]),
        m('span.ExtMusic-ref-now', '正在播放'),
        m('span.ExtMusic-ref-controls', play('ExtMusic-ref-play')),
        status('已加入队列'),
      ])),
      m('span.ExtMusic-ref[data-kind=playlist]', m('span.ExtMusic-ref-ui', [
        m('span.ExtMusic-ref-title', [icon('list-ul'), m('span', '城市的声音')]),
        button('查看曲目', 'ExtMusic-ref-control ExtMusic-ref-listToggle'),
        m('span.ExtMusic-ref-controls', play('ExtMusic-ref-play')),
        status('已加入队列'),
      ])),
      tracklistSample(),
    ];
  }

  function bountySample() {
    return m('section.ExtBounty-card[data-phase=awarded]', [
      m('.ExtBounty-cardTop', [
        m('.ExtBounty-cardAmount', [icon('coins'), m('strong', '20'), m('span', '已托管')]),
        m('span.ExtBounty-status', '已采纳'),
      ]),
      m('p.ExtBounty-cardCriteria', [m('strong', '采纳标准'), '寻找最早的唱片店']),
      m('.ExtBounty-dates', '最迟周日发放'),
      m('a.Button.Button--link.ExtBounty-winnerLink', demoLink, ['查看获奖回复 #2 ', icon('arrow-right')]),
    ]);
  }

  function cardSample() {
    return [
      m('a.ExtWiki-card', demoLink, [
        m('img.ExtWiki-cardImage.ExtStyle-exampleImage', { src: emptyImage, alt: '条目封面示例', width: 72, height: 72 }),
        m('span.ExtWiki-cardBody', [
          m('strong', '周末地图'), m('span.ExtWiki-cardCategory', '条目 · 城市记忆'),
          m('span.ExtWiki-cardSummary', '收藏关于城市声音与旧唱片的小故事。'),
        ]),
      ]),
      ...musicSample(),
      bountySample(),
      m('.ExtCanvas-archiveEmbed', [
        m('.ExtCanvas-banner', [
          m('.ExtCanvas-bannerArtwork', m('img.ExtCanvas-bannerImage.ExtStyle-exampleImage', {
            src: emptyImage, alt: '画板作品示例', width: 480, height: 240,
          })),
          m('.ExtCanvas-bannerBar', [
            m('strong', '傍晚的街景'),
            m('.ExtCanvas-bannerActions', button('查看归档')),
          ]),
        ]),
        m('p.ExtCanvas-archiveStatus[role=status]', '已存档'),
      ]),
      m('figure', [
        m('img.ExtStyle-exampleImage', { src: emptyImage, alt: '附件图片示例' }),
        m('figcaption', '唱片店的橱窗'),
      ]),
      m('a.ExtAttachments-postDocument', demoLink, '唱片清单.pdf'),
    ];
  }

  const documentSamples = {
    'music.playlist': () => [tracklistSample(), m('p', '收录三首适合在城市漫步时听的歌。')],
    'bounty.question': () => [bountySample(), m('p', '这家唱片店最早开在哪条街上？')],
  };

  function layoutSample() {
    return [
      m('h1', '城市漫步'),
      m('h2', '城里的旧唱片店'),
      m('p', ['在这里写下旅途中的见闻，或分享一段', m('a', demoLink, '音乐'), '。']),
      m('h3', '沿河步行'), m('h4', '路线'), m('h5', '停留点'), m('h6', '补充说明'),
      m('blockquote', '那天我们沿着河走了很远。'),
      m('ul', [m('li', '旧唱片'), m('li', '独立音乐')]),
      m('p', ['在段落里穿插 ', m('code', 'Markdown'), '。']),
      m('pre', m('code', 'print("hello, forum")')),
      m('table', [
        m('thead', m('tr', [m('th', '地点'), m('th', '时间')])),
        m('tbody', m('tr', [m('td', '唱片店'), m('td', '周日 下午')])),
      ]),
      m('details[open]', [m('summary', '店里最受欢迎的唱片'), m('p', '夜色和路灯')]),
      m('nav.ExtPosts-toc', [
        m('strong.ExtPosts-tocTitle', '目录'), m('ol', m('li', m('a', demoLink, '城里的旧唱片店'))),
      ]),
    ];
  }

  function samplePost(content, version, scheme, layers, reply = false, variant) {
    function decorate({ dom }) {
      if (version) assignNodes(dom, dom, groupLayers(layers));
      else clearNodes(dom);
    }
    const username = reply ? '回复作者' : '发帖作者';
    const avatar = m('span.Avatar.Post-avatar.ExtStyle-sampleAvatar', { 'aria-hidden': 'true' }, reply ? '回' : '发');
    return m('article.Post.CommentPost', { className: version ? 'ExtStyle-themeBoundary' : '' }, [
      m('.Post-container', { ...(version ? scope(version, 'post', scheme, variant) : {}), oncreate: decorate, onupdate: decorate },
        [
          m('.Post-side', avatar),
          m('.Post-main', [
            m('header.Post-header', m('ul', [
              m('li.item-user', m('.PostUser', m('h3.PostUser-name', m('a', demoLink, username)))),
              m('li.item-meta', m('.Dropdown.PostMeta', button('今天', 'Button--text Button--link Dropdown-toggle'))),
            ])),
            m('.Post-body', content),
            m('aside.Post-actions', m('ul', [
              m('li', m('button.Button.Button--icon.ExtPosts-actionIcon', { type: 'button', title: '评分', 'aria-label': '评分' }, icon('star'))),
              m('li', m('button.Button.Button--icon.ExtPosts-actionIcon.ExtPosts-tipButton', { type: 'button', title: '打赏', 'aria-label': '打赏' }, icon('coins'))),
            ])),
            m('footer.Post-footer', m('ul', m('li', '2 条回复'))),
          ]),
        ]),
    ]);
  }

  window.ExtPostThemeSample = (style, theme, example) => {
    const appearance = theme === 'forum' ? mode() : theme;
    const type = style.documentType ?? style.variant;
    const hasTypeSample = Object.hasOwn(documentSamples, type);
    const content = example === 'cards' ? cardSample() : example === 'branch'
      ? m('p', '如果你也去过这家店，欢迎在回复里分享你的发现。')
      : example === 'head' && hasTypeSample ? documentSamples[type]() : layoutSample();
    function decorateBranch({ dom }) { if (style.id) assignNodes(dom, dom, groupLayers(style.layers)); }
    const toggle = m('button.Button', { type: 'button', 'aria-expanded': 'true' }, [icon('caret-down'), '收起回复']);
    return m('.ExtStyle-postSample.ExtStyle-postSample--source', {
      'data-theme': theme === 'forum' ? undefined : appearance,
    }, [
      style.css ? m('style', style.css) : null,
      samplePost(content, style.id, appearance, style.layers, false, style.variant),
      example === 'branch' ? m('section.ExtReply-branch', [
        style.id ? m('.ExtReply-actions.ExtStyle-themeBoundary', m('.ExtStyle-replyScope', {
          ...scope(style.id, 'reply', appearance, style.variant), oncreate: decorateBranch, onupdate: decorateBranch,
        }, toggle)) : m('.ExtReply-actions', toggle),
        m('.ExtReply-items', m('.ExtReply-item', samplePost(m('p', '子楼按自己作者的主题显示。'), undefined, appearance, [], true))),
      ]) : null,
    ]);
  };
})();
