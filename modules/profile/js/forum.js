(() => {
  'use strict';

  const palettes = { forum: '跟随论坛', forest: '松林', ocean: '海蓝', sakura: '樱色', amber: '琥珀', custom: '自定义' };
  const hexColor = /^#[0-9a-f]{6}$/i;
  const core = path => flarum.reg.get('core', path);
  const api = (path, method = 'GET', body) => app.request({
    url: app.forum.attribute('apiUrl') + '/ext/' + path, method, body, background: true, errorHandler() {},
  });
  const button = (label, onclick, attrs = {}) => m('button.Button', { type: 'button', onclick, ...attrs }, label);
  const icon = name => m('i.fas', { className: 'fa-' + name, 'aria-hidden': 'true' });
  const select = (value, options, change) => m('select.FormControl', { value, onchange: ({ target }) => change(target.value, target) },
    (Array.isArray(options) ? options : Object.entries(options)).map(([key, label]) => m('option', { value: key }, label)));
  const field = (label, input) => m('label.ExtProfile-field', [m('span', label), input]);
  const attachmentUrl = id => app.forum.attribute('apiUrl') + '/ext/attachments/images/' + id;
  const visibility = { public: '公开', private: '仅本人' };
  const presets = { classic: '经典双列', editorial: '杂志封面', sidebar: '侧栏作品集' };
  const defaultFrame = { kind: 'flarum' };
  const tabRoute = 'ext.profile.tab';
  const activityTabs = { 'user.posts': 'posts', 'user.discussions': 'discussions' };
  const activityDate = new Intl.DateTimeFormat('zh-CN', { dateStyle: 'medium' });
  const activityCacheTime = 60_000;
  const backgroundImageLimit = 1024 * 1024;
  const presetHero = { mode: 'palette' };
  const artwork = { coast: '海风', stars: '星夜' };
  const heroModes = { palette: '跟随配色', color: '纯色', ...artwork, image: '附件图片' };
  const postUrl = post => post.number === 1 ? app.route('discussion', { id: post.discussionId })
    : app.route('discussion.near', { id: post.discussionId, near: post.number });
  const showcaseIcons = { bio: 'user', recent: 'comments', wiki: 'book-open', 'wiki-collection': 'heart', 'anime-grid': 'th',
    achievements: 'medal', gallery: 'images', music: 'music', canvas: 'paint-brush' };
  const pickerLabels = { recent: '帖子', ownPosts: '我的帖子', wiki: 'Wiki 条目', 'anime-grid': 'Wiki 条目',
    achievements: '成就', music: '歌单', canvas: '往期展出' };
  const postScopes = { all: '全部', topics: '首帖', replies: '回复' };
  const nativePreviewTypes = ['recent', 'achievements', 'canvas', 'wiki-collection'];
  const nativeSource = config => config.source ?? 'recent';
  const nativeCriteria = card => JSON.stringify([nativeSource(card.config),
    card.config.scope ?? (card.type === 'wiki-collection' ? 'favorite' : 'all'),
    card.config.count ?? (card.type === 'wiki-collection' ? 6 : 4)]);
  const ratios = { single: '通栏', equal: '等宽双列', leading: '左宽右窄', trailing: '左窄右宽' };
  const maxShowcaseTitleLength = 64;
  const newSection = (ratio, columns) => ({ id: crypto.randomUUID(), ratio, columns });
  const templateChoice = ({ key, version }) => key + '@' + version;

  function presetLayout(preset, cards) {
    const ids = cards.map(card => card.id);
    if (preset === 'editorial') {
      const split = 1 + Math.ceil((ids.length - 1) / 2);
      const sections = [newSection('single', [ids.slice(0, 1)])];
      if (ids.length > 1) sections.push(newSection('equal', [ids.slice(1, split), ids.slice(split)]));
      return { preset, sections };
    }
    if (preset === 'sidebar') {
      const sidebar = cards.filter(card => ['bio', 'achievements'].includes(card.type)).map(card => card.id);
      return { preset, sections: [newSection('trailing', [sidebar, ids.filter(id => !sidebar.includes(id))])] };
    }
    const sections = [];
    for (let index = 0; index < cards.length; index++) {
      const card = cards[index];
      if (card.width === 'half' && cards[index + 1]?.width === 'half') {
        sections.push(newSection('equal', [[card.id], [cards[++index].id]]));
      } else {
        sections.push(card.width === 'half' ? newSection('equal', [[card.id], []]) : newSection('single', [[card.id]]));
      }
    }
    return { preset, sections: sections.length ? sections : [newSection('single', [[]])] };
  }

  function placement(layout, id) {
    for (const section of layout.sections) {
      for (const [column, ids] of section.columns.entries()) {
        const index = ids.indexOf(id);
        if (index !== -1) return { section, column, index, ids };
      }
    }
  }

  let removeEditorGuard;
  function guardEditorNavigation(canLeave) {
    removeEditorGuard?.();
    const url = location.href;
    const state = history.state;
    const entry = window.navigation?.currentEntry;
    let restoring = false;
    const set = m.route.set;
    const guardedSet = function (...args) {
      if (canLeave()) return set.apply(this, args);
    };
    const onPopState = event => {
      const current = window.navigation?.currentEntry;
      if (restoring) {
        event.stopImmediatePropagation();
        restoring = current?.key !== entry?.key;
        return;
      }
      if (canLeave()) return;
      // Let Mithril retain the mounted editor while restoring the history entry.
      event.stopImmediatePropagation();
      if (entry?.index >= 0 && current?.index >= 0 && entry.index !== current.index) {
        restoring = true;
        history.go(entry.index - current.index);
      } else {
        history.pushState(state, '', url);
      }
    };
    m.route.set = guardedSet;
    window.addEventListener('popstate', onPopState, true);
    const remove = () => {
      if (m.route.set === guardedSet) m.route.set = set;
      window.removeEventListener('popstate', onPopState, true);
      if (removeEditorGuard === remove) removeEditorGuard = undefined;
    };
    removeEditorGuard = remove;
    return remove;
  }

  function bioRowProblem(row, key) {
    const value = row[key].trim();
    if (!row.label.trim() && !value) return '';
    if (!row.label.trim()) return '请填写名称。';
    if (!value) return key === 'url' ? '请填写链接地址。' : '请填写字段内容。';
    if (key === 'url') {
      try {
        if (/^https?:\/\//i.test(value) && !/\s/.test(value)) {
          if (new URL(value).href.length <= 300) return '';
          return '链接地址不能超过 300 字。';
        }
      } catch { /* A URL may be temporarily incomplete while editing. */ }
      return '请输入完整的 http 或 https 地址。';
    }
    return '';
  }

  function bioConfig(config) {
    const result = { ...config };
    for (const [list, key] of [['fields', 'value'], ['links', 'url']]) {
      if (!config[list]) continue;
      result[list] = config[list].flatMap(row => {
        const label = row.label.trim();
        if (!label || bioRowProblem(row, key)) return [];
        const value = row[key].trim();
        return [{ label, [key]: key === 'url' ? new URL(value).href : value }];
      });
    }
    return result;
  }

  function profilePage(profile, tabId) {
    if (!profile) return null;
    const tab = profile.tabs?.find(item => item.id === tabId);
    if (tabId && !tab) return null;
    const layout = tab?.layout ?? profile.layout;
    if (!layout || !profile.tabs?.length) return profile;
    const ids = new Set(layout.sections.flatMap(section => section.columns.flat()));
    return { ...profile, layout, cards: profile.cards.filter(card => ids.has(card.id)) };
  }

  const errorMessage = (error, fallback) => ({
    profile_revision_conflict: '另一处已保存了更新的草稿。当前输入仍在此处，可以复制后重新打开编辑页。',
    style_unavailable: '所选样式已失效或与模板不兼容。请检查展柜外观。',
    style_color_unavailable: '款式的可调颜色已不可用，请重新选择款式或恢复默认配色。',
    showcase_template_unavailable: '所选模板暂不可用。请检查该展柜所用的款式。',
    showcase_content_field_unavailable: '展柜模板的内容设置已变更。请重新打开主页编辑器。',
    showcase_content_limit: '展柜所选内容超出模板允许的数量。',
    showcase_image_unavailable: '部分图片已不可用。请在展柜内容中重新选择。',
    showcase_post_unavailable: '部分帖子已不可用。请在展柜内容中重新选择。',
    profile_background_unavailable: '请选择自己附件中 1 MiB 以内的可用 JPG 图片作为页面背景。',
  }[error.response?.errors?.[0]?.code] ?? fallback);

  app.initializers.add('local-ext-profile', () => {
    const UserPage = core('forum/components/UserPage');
    const UserCard = core('forum/components/UserCard');
    const Avatar = core('common/components/Avatar');
    const LinkButton = core('common/components/LinkButton');
    const Link = core('common/components/Link');
    const LoadingIndicator = core('common/components/LoadingIndicator');
    const Modal = core('common/components/Modal');
    const Switch = core('common/components/Switch');
    const { extend, override } = core('common/extend');
    const profileRoute = (name, user, params) => app.route(name, { username: user.slug(), ...params });
    const { paletteTools, board, cover: profileCover, types, collectionScopes, showcaseTemplates, templateKey, compatible, shellAttrs,
      thumbnailUrl,
      paletteAccent, canFollowHome } = window.ExtShowcases;
    const homePage = { key: 'home', label: '主页', route: 'user', icon: 'home', item: 'ext-profile-home' };
    const systemPages = [
      { key: 'posts', label: '帖子', route: 'user.posts', icon: 'comment', item: 'posts' },
      { key: 'discussions', label: '讨论', route: 'user.discussions', icon: 'bars', item: 'discussions' },
      { key: 'likes', label: '点赞', route: 'user.likes', icon: 'thumbs-up', item: 'likes' },
      { key: 'mentions', label: '提及', route: 'user.mentions', icon: 'at', item: 'mentions' },
      { key: 'settings', label: '设置', route: 'settings', icon: 'cog', item: 'settings', owner: true },
      { key: 'security', label: '安全', route: 'user.security', icon: 'shield-alt', item: 'security', owner: true },
    ];
    const assetPages = [
      { key: 'wallet', label: '钱包', route: 'ext.wallet.profile', icon: 'wallet', item: 'ext-wallet', owner: true },
      { key: 'backpack', label: '背包', route: 'ext.shop.backpack', icon: 'box-open', item: 'ext-shop-backpack', owner: true },
    ];
    const builtInPages = [...systemPages, ...assetPages];
    const pagesByRoute = new Map([homePage, ...builtInPages].map(page => [page.route, page]));
    const systemItemNames = new Set(builtInPages.map(page => page.item));
    const managedRoutes = new Set([...pagesByRoute.keys(), tabRoute]);
    const appearances = new Map();
    const appearanceKey = user => (app.session.user?.id() ?? 'guest') + '/' + user.id();
    const isOwner = user => app.session.user?.id() === user.id();
    const assetChoices = owner => owner ? assetPages.filter(page => app.routes[page.route]) : [];

    function pageChoices(profile, owner) {
      return [...systemPages.filter(page => app.routes[page.route] && (owner || !page.owner)),
        ...(profile?.tabs ?? []).filter(tab => owner || tab.visibility !== 'private').map(tab => ({
          key: 'tab:' + tab.id, route: tabRoute, tabId: tab.id, label: tab.title.trim() || '未命名栏目',
          icon: 'columns', item: 'ext-profile-tab-' + tab.id, owner: tab.visibility === 'private', tab,
        }))];
    }

    function navigationPages(profile, choices) {
      const keys = profile?.navigation?.items ?? [
        ...(profile?.frame?.publicLinks ?? ['posts', 'discussions']), 'likes', 'mentions',
        ...choices.filter(page => page.tabId || page.owner && !page.tab).map(page => page.key),
      ];
      const byKey = new Map(choices.map(page => [page.key, page]));
      return keys.map(key => byKey.get(key)).filter(Boolean);
    }

    const pageHref = (page, user) => page.route === 'settings' ? app.route('settings')
      : profileRoute(page.route, user, page.tabId ? { tabId: page.tabId } : undefined);
    const activePage = (page, route, tabId) => page.route === route && page.tabId === (tabId ?? undefined);
    const stayOnPage = event => {
      if (event.button === 0 && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
        event.preventDefault();
        event.redraw = false;
        return false;
      }
    };

    function rememberAppearance(key, profile) {
      if (appearances.size >= 16 && !appearances.has(key)) appearances.delete(appearances.keys().next().value);
      const { radius, gap, background } = profile?.appearance ?? {};
      const value = profile && { palette: profile.palette, customPalette: profile.customPalette,
        appearance: profile.frame?.kind === 'showcase' && profile.appearance
          ? { radius, gap, background } : profile.appearance,
        frame: profile.frame, navigation: profile.navigation, tabs: profile.tabs?.map(({ id, title }) => ({ id, title })) };
      appearances.set(key, { profile: value, expires: Date.now() + 30_000 });
    }

    class ProfileIdentity extends UserCard {
      avatar() {
        return this.attrs.preview ? m('.UserCard-avatar', m(Avatar, { user: this.attrs.user, loading: 'eager' })) : super.avatar();
      }

      infoItems() {
        const items = super.infoItems();
        if (this.attrs.preview && !this.attrs.owner && this.attrs.user.attribute('preferences')?.discloseOnline === false) {
          items.remove('lastSeen');
        }
        return items;
      }

      controlsItems() {
        const list = super.controlsItems();
        if (this.attrs.preview) list.remove('controls');
        if (this.attrs.actions) list.add('ext-profile-actions', this.attrs.actions, 110);
        return list;
      }

      view() {
        if (this.attrs.native) return super.view();
        return [m('.UserCard-profile', this.profileItems().toArray()),
          this.attrs.preview ? null : m('.UserCard-controls', this.controlsItems().toArray())];
      }
    }

    function nativeHero({ user, profile, compact, preview = false, owner, actions }) {
      const hero = profile?.appearance?.hero ?? presetHero;
      const image = hero.mode === 'image' && hero.imageId;
      let foreground;
      if (hero.mode === 'color' && hexColor.test(hero.color)) {
        const rgb = [1, 3, 5].map(index => parseInt(hero.color.slice(index, index + 2), 16) / 255);
        const linear = rgb.map(value => value <= .04045 ? value / 12.92 : ((value + .055) / 1.055) ** 2.4);
        foreground = linear[0] * .2126 + linear[1] * .7152 + linear[2] * .0722 > .179 ? '#000' : '#fff';
      }
      return m('.ExtProfileHero', {
        'data-compact': compact ? '' : undefined,
        'data-tone': image || hero.art ? 'image' : foreground ? 'color' : 'palette',
        style: foreground ? { '--ext-profile-hero-bg': hero.color, '--ext-profile-hero-text': foreground } : undefined,
      }, [
        hero.art ? m('span.ExtProfileHero-image', { key: 'art', 'data-profile-art': hero.art }) :
        image ? m('img.ExtProfileHero-image', { key: image, src: attachmentUrl(image), alt: '', decoding: 'async', hidden: true,
          style: { objectPosition: `${hero.focus?.x ?? 50}% ${hero.focus?.y ?? 50}%` },
          onload: ({ target }) => { target.hidden = false; },
          onerror: ({ target }) => { target.hidden = true; } }) : null,
        m(ProfileIdentity, { key: 'identity', className: 'Hero UserHero', native: true, user, preview, owner, actions,
          editable: !preview && (user.canEdit() || user.canEditAvatar()), controlsButtonClassName: 'Button' }),
      ].filter(Boolean));
    }

    function heroActions(user, route, tabId) {
      const account = route === 'settings' || route === 'user.security';
      const params = account ? { panel: 'hero', preview: route } : tabId ? { tab: tabId } : undefined;
      return m('.ExtProfileHero-actions',
        m(LinkButton, { className: 'Button ExtProfileHero-edit', icon: 'fas fa-pen',
          href: profileRoute('ext.profile.edit', user, params) }, '编辑主页'));
    }

    function profileFrame({ user, profile, route, tabId, content, cover, owner, onCover, onNavigate }) {
      const home = route === 'user';
      const boardPage = home || route === tabRoute;
      const frame = profile?.frame ?? defaultFrame;
      const choices = pageChoices(profile, owner);
      const pages = [homePage, ...navigationPages(profile, choices), ...assetChoices(owner)];
      const current = route === tabRoute ? choices.find(page => page.tabId === tabId) : pagesByRoute.get(route);
      const link = page => button(page.label, () => onNavigate(page.route, page.tabId), {
        className: 'ExtProfileShell-navLink', 'aria-current': activePage(page, route, tabId) ? 'page' : undefined,
      });
      return m('.ExtProfileShell.ExtProfileTheme.ExtProfileShell--preview', { ...shellAttrs(profile),
        'data-frame': frame.kind, 'data-nav': '', 'data-compact': boardPage ? undefined : '',
        'data-preset': profile?.layout?.preset,
      }, [
        m('header.ExtProfileShell-heading', frame.kind === 'flarum' ? nativeHero({ user, profile, compact: !boardPage, preview: true, owner,
          actions: onCover ? button([icon('image'), m('span', '编辑横幅')], onCover, { className: 'ExtProfileHero-edit' }) : null }) : [
          home && cover ? (onCover ? button(cover, onCover, { className: 'ExtProfileShell-editCover', 'aria-label': '更换封面' }) : cover) : null,
          m('.ExtProfileShell-identity', m(ProfileIdentity, { user, preview: true, owner, editable: false })),
        ]),
        m('.ExtProfileShell-layout', [
          m('nav.ExtProfileShell-nav', { 'aria-label': '资料页菜单' }, pages.map(link)),
          m('.ExtProfileShell-body', [!home && current ? m('.ExtProfile-previewPageTitle', [
            m('h2.ExtProfile-tabTitle', current.label),
            owner && !pages.includes(current) ? m('span.ExtProfile-muted', '未加入菜单') : null,
          ]) : null, content]),
        ]),
      ]);
    }

    class ShowcasePicker extends Modal {
      oninit(vnode) {
        super.oninit(vnode);
        this.q = '';
        this.items = [];
        this.scope = this.attrs.scope ?? 'all';
        if (this.attrs.onConfirm) {
          this.selection = new Map(this.attrs.selectedIds.map(id => [id, this.attrs.knownItems?.get(id) ?? null]));
        }
        this.load();
      }
      title() { return this.attrs.pickerTitle ?? '选择' + pickerLabels[this.attrs.type]; }
      className() { return 'ExtProfile-picker' + (this.selection ? ' ExtProfile-ownPostPicker' : ''); }
      onremove(vnode) {
        this.request = null;
        this.attrs.onDismiss?.();
        super.onremove?.(vnode);
      }
      async load(append = false) {
        if (append && this.loading) return;
        const request = this.request = {};
        this.loading = true;
        this.error = false;
        if (!append) {
          this.query = this.q.trim();
          this.items = [];
          this.offset = 0;
          this.more = false;
        }
        const params = new URLSearchParams({ q: this.query, offset: String(this.offset) });
        if (this.attrs.type === 'ownPosts' || this.attrs.type === 'recent') {
          params.set('scope', this.scope);
        }
        try {
          const { data, meta } = await api('profiles/me/showcase-options/' + this.attrs.type + '?' + params);
          if (this.request !== request) return;
          const seen = new Set(this.items.map(item => item.id));
          this.items.push(...data.filter(item => !seen.has(item.id)));
          for (const item of data) if (this.selection?.has(item.id)) this.selection.set(item.id, item);
          this.offset += data.length;
          this.more = Boolean(meta?.hasMore);
        } catch {
          if (this.request === request) this.error = true;
        } finally {
          if (this.request === request) {
            this.loading = false;
            m.redraw();
          }
        }
      }
      toggle(item) {
        if (this.selection.has(item.id)) this.selection.delete(item.id);
        else if (this.selection.size < this.attrs.limit) this.selection.set(item.id, item);
      }
      done() {
        this.attrs.onConfirm(this.selection);
        this.hide();
      }
      content() {
        const { selection } = this;
        const single = this.attrs.single;
        const count = selection?.size ?? 0;
        const visibleIds = new Set(this.items.map(item => item.id));
        const elsewhere = this.attrs.type !== 'ownPosts' && selection
          ? [...selection].filter(([id]) => !visibleIds.has(id)) : [];
        const canFilterPosts = this.attrs.type === 'recent' || (this.attrs.type === 'ownPosts' && this.attrs.scope === 'all');
        return m('.Modal-body', [
          m('.ExtProfile-search', [m('input.FormControl', { type: 'search', value: this.q, maxlength: 80, placeholder: '搜索标题', 'aria-label': '搜索内容',
            oninput: e => { this.q = e.target.value; }, onkeydown: e => {
              if (e.key === 'Enter' && !e.isComposing) {
                e.preventDefault();
                if (!this.loading || this.query !== this.q.trim()) this.load();
              }
            } }),
          button('搜索', () => this.load(), { disabled: this.loading && this.query === this.q.trim() })]),
          canFilterPosts ? field('帖子范围',
            m('select.FormControl', { value: this.scope, disabled: this.loading, onchange: ({ target }) => { this.scope = target.value; this.load(); } },
              Object.entries(postScopes).map(([value, label]) => m('option', { value }, label)))) : null,
          this.items.length ? m('ul.ExtProfile-options', {
            'aria-label': '可选择的' + pickerLabels[this.attrs.type],
          }, this.items.map(item => {
            const selected = selection ? selection.has(item.id) : this.attrs.selected(item);
            const disabled = selection ? !selected && count >= this.attrs.limit : selected;
            const detail = [item.number ? (item.number === 1 ? '首帖' : '回复 #' + item.number) : '',
              item.author, item.meta, Number.isInteger(item.trackCount) ? item.trackCount + ' 首曲目' : ''].filter(Boolean).join(' · ');
            const thumbnail = item.thumbnail ?? (item.image && thumbnailUrl(item.image));
            return m('li', { key: item.id }, button([
              m('span.ExtProfile-pickerCandidate', [
                thumbnail ? m('img.ExtProfile-pickerThumb', { src: thumbnail, alt: '', loading: 'lazy' }) : null,
                m('span', [item.title, detail ? m('small.ExtProfile-optionDetail', detail) : null]),
              ]),
              selected ? m('small', '已选') : null,
            ], () => {
              if (selection) this.toggle(item);
              else {
                this.attrs.pick(item);
                if (single) this.hide();
              }
            }, { disabled, className: single ? 'ExtProfile-animeOption' : undefined,
              'aria-pressed': selection ? String(selected) : undefined }));
          })) : !this.loading && !this.error ? m('p', this.attrs.type === 'anime-grid' ? '没有找到含收藏组件的 Wiki 条目。' : '没有找到可选内容。') : null,
          this.loading ? m(LoadingIndicator) : null,
          this.error ? m('.ExtProfile-styleNotice', [m('span', { role: 'alert' }, '加载失败。'),
            button('重试', () => this.load(Boolean(this.items.length)), { className: 'Button--link' })]) : null,
          this.more && !this.error && !this.loading ? button('加载更多', () => this.load(true)) : null,
          elsewhere.length ? m('details', [m('summary', '其他已选 · ' + elsewhere.length),
            m('ul.ExtProfile-options', elsewhere.map(([id, item]) => m('li', { key: id },
              button([item?.title ?? '内容 #' + id, m('small', '移除')], () => this.selection.delete(id))))),
          ]) : null,
          selection ? m('.ExtProfile-pickerActions', [
            m('span', { role: 'status' }, '已选 ' + count + ' / ' + this.attrs.limit + ' 项'),
            m('.ExtProfile-inlineActions', [
              this.attrs.type !== 'ownPosts' ? button('取消', () => this.hide()) : null,
              button('确认选中', () => this.done(), { className: 'Button--primary' }),
            ]),
          ]) : null,
        ]);
      }
    }

    const catalogPageSize = 10;
    const searchText = value => value.normalize('NFKC').toLowerCase().trim();

    class ProfileEditorModal extends Modal {
      className() { return 'ExtProfile-picker'; }

      // Committing an editor operation should not wait on a CSS transition.
      hide() { this.attrs.state.close(); }
    }

    class AddShowcase extends ProfileEditorModal {
      oninit(vnode) {
        super.oninit(vnode);
        this.filter = 'all';
        this.query = '';
        this.buildEntries([]);
        this.load();
      }

      async load() {
        this.pending = true;
        this.failed = false;
        try {
          const { templates } = await this.attrs.load();
          this.buildEntries(templates);
        } catch { this.failed = true; }
        finally { this.pending = false; m.redraw(); }
      }

      buildEntries(templates) {
        const builtin = Object.entries(showcaseTemplates()).filter(([type]) => type !== 'custom').map(([type, template]) => ({
          key: type, type, label: template.label, detail: '内置展柜',
        }));
        const counts = new Map();
        for (const { key } of templates) counts.set(key, (counts.get(key) ?? 0) + 1);
        const label = template => template.name + (template.version > 1 || counts.get(template.key) > 1 ? ' · v' + template.version : '');
        const direct = templates.filter(template => template.availability === 'direct' && !template.archived).map(template => ({
          key: templateChoice(template), type: template.type, label: label(template), detail: '开放模板', template,
        }));
        const owned = templates.filter(template => template.availability === 'style' || template.archived).flatMap(template =>
          this.attrs.styles(template).map(style => ({
            key: String(style.id), type: template.type, label: style.name, detail: label(template), template, style,
          })));
        this.entries = [...builtin, ...direct, ...owned].map(entry => ({
          ...entry, search: searchText(entry.label + ' ' + entry.detail),
        }));
        this.updateMatches();
      }

      title() { return '添加展柜'; }

      updateMatches() {
        const term = searchText(this.query);
        this.matches = this.entries.filter(entry => (this.filter === 'all' || Boolean(entry.style) === (this.filter === 'style'))
          && entry.search.includes(term));
        this.page = 0;
      }

      content() {
        const pages = Math.max(1, Math.ceil(this.matches.length / catalogPageSize));
        const pageOffset = this.page * catalogPageSize;
        return m('.Modal-body.ExtProfile-addCatalog', [
          m('p.ExtProfile-muted', ['添加到 ', m('strong', this.attrs.destination)]),
          m('input.FormControl', { type: 'search', placeholder: '搜索展柜或款式', 'aria-label': '搜索展柜或款式', value: this.query,
            oninput: ({ target }) => { this.query = target.value; this.updateMatches(); } }),
          m('.ExtProfile-catalogFilters', { role: 'group', 'aria-label': '展柜筛选' },
            [['all', '全部'], ['template', '模板'], ['style', '款式']].map(([key, label]) =>
              button(label, () => { this.filter = key; this.updateMatches(); }, { 'aria-pressed': String(this.filter === key) }))),
          this.pending ? m('p.ExtProfile-muted[role=status]', '正在读取其他展柜…') : null,
          this.failed ? m('.ExtProfile-styleNotice[role=alert]', [
            m('span', '读取其他展柜失败。'), button('重试', () => this.load()),
          ]) : null,
          this.matches.length ? m('ul.ExtProfile-catalogList', this.matches.slice(pageOffset, pageOffset + catalogPageSize)
            .map(({ key, label, detail, type, template, style }) => m('li.ExtProfile-addCatalogRow', { key }, [
              icon(showcaseIcons[type] ?? 'columns'), m('.ExtProfile-catalogLabel', [m('strong', label), m('small', detail)]),
              button('添加', () => { this.attrs.pick(type, template, style); this.hide(); }, { 'aria-label': '添加 ' + label }),
            ]))) : !this.pending && !this.failed ? m('.ExtProfile-catalogEmpty', [
              m('p.ExtProfile-muted', '没有符合条件的展柜。'),
              button('清空筛选', () => { this.query = ''; this.filter = 'all'; this.updateMatches(); }),
            ]) : null,
          pages > 1 ? m('.ExtProfile-catalogPages', [
            button('上一页', () => this.page--, { disabled: this.page === 0 }),
            m('span', { role: 'status' }, String(this.page + 1) + ' / ' + pages),
            button('下一页', () => this.page++, { disabled: this.page + 1 >= pages }),
          ]) : null,
        ]);
      }
    }

    class NavigationSettings {
      onupdate(vnode) {
        if (!this.focusedKey) return;
        const row = vnode.dom.querySelector(`[data-nav-key="${this.focusedKey}"]`);
        const step = this.focusedStep;
        this.focusedKey = this.focusedStep = null;
        const control = step && row?.querySelector(`[data-nav-step="${step}"]:not(:disabled)`);
        (control || row?.querySelector('input'))?.focus();
      }

      view({ attrs: { editor } }) {
        const { profile } = editor;
        const keys = profile.navigation.items;
        const choices = pageChoices(profile, true);
        const enabled = navigationPages(profile, choices);
        const positions = new Map(enabled.map((page, index) => [page.key, index]));
        const hidden = choices.filter(page => !positions.has(page.key));
        const move = (key, target) => {
          const from = keys.indexOf(key);
          const to = keys.indexOf(target);
          if (from < 0 || to < 0 || from === to) return;
          keys.splice(from, 1);
          keys.splice(to, 0, key);
        };
        const row = ({ key, label, route, tabId, owner, icon: glyph }) => {
          const index = positions.get(key);
          const shown = index !== undefined;
          return m('li.ExtProfile-navRow', { key, 'data-nav-key': key,
            ondragover: shown ? event => { if (this.dragged) event.preventDefault(); } : undefined,
            ondrop: shown ? event => {
              if (!this.dragged) return;
              event.preventDefault();
              move(this.dragged, key);
              this.dragged = null;
            } : undefined,
          }, [
            m('span.ExtProfile-navGrip', { draggable: shown, title: shown ? '拖动排序' : undefined,
              ondragstart: shown ? event => {
                this.dragged = key;
                event.dataTransfer.setData('text/plain', key);
                event.dataTransfer.effectAllowed = 'move';
              } : undefined,
              ondragend: () => { this.dragged = null; },
            }, icon(shown ? 'grip-vertical' : glyph)),
            m('.ExtProfile-navIdentity', [
              m('strong', label),
              owner ? m('small', '仅本人') : null,
            ]),
            m('.ExtProfile-navControls', [
              shown ? m('.ExtProfile-navOrder', { role: 'group', 'aria-label': '调整' + label + '的顺序' },
                [[-1, '上移', 'arrow-up'], [1, '下移', 'arrow-down']].map(([step, action, symbol]) =>
                  button(icon(symbol), event => {
                    if (event.currentTarget.matches(':focus-visible')) {
                      this.focusedKey = key;
                      this.focusedStep = step;
                    }
                    move(key, enabled[index + step]?.key);
                  }, { disabled: !enabled[index + step], 'data-nav-step': step, title: action + label, 'aria-label': action + label })))
                : button(icon('eye'), () => { editor.selectPreviewPage(route, tabId); editor.showPreview(); }, {
                  className: 'Button--link ExtProfile-navPeek', title: '预览' + label, 'aria-label': '预览' + label,
                }),
              m(Switch, { className: 'ExtProfile-navToggle', state: shown,
                inputAttrs: { role: 'switch', 'aria-label': '在资料页菜单中显示' + label },
                onchange: (checked, component) => {
                  if (component.element.querySelector('input:focus-visible')) this.focusedKey = key;
                  if (checked) keys.push(key);
                  else keys.splice(keys.indexOf(key), 1);
                },
              }),
            ]),
          ]);
        };

        return m('.ExtProfile-navSettings', [
          m('.ExtProfile-navActions', button([icon('plus'), ' 新建栏目'], () => {
            editor.addTab();
            editor.showPanel('layout');
          }, { className: 'Button--link', disabled: (profile.tabs?.length ?? 0) >= 8 })),
          m('ul.ExtProfile-navList', [
            ...enabled.map(row),
            ...(hidden.length ? [m('li.ExtProfile-navGroup', { key: 'hidden-group' }, m('h3', '可加入菜单')), ...hidden.map(row)] : []),
          ]),
        ]);
      }
    }

    class PresetConfirmation extends ProfileEditorModal {
      className() { return 'Modal--small'; }
      title() { return '套用' + this.attrs.label; }

      content() {
        return m('.Modal-body.ExtProfile-presetConfirmation', [
          m('p', this.attrs.home
            ? '资料页的页头和菜单位置将应用所选版式，主页展柜将重新排布。'
            : '当前栏目的展柜将按所选版式重新排布。'),
          m('label', [m('input', { type: 'checkbox', onchange: ({ target }) => { this.keepSections = target.checked; } }),
            ' 保留现有分区']),
          m('.ExtProfile-pickerActions', [
            button('取消', () => this.hide()),
            button('套用版式', () => { this.attrs.apply(this.keepSections); this.hide(); }, { className: 'Button--primary' }),
          ]),
        ]);
      }
    }

    const presetFrame = key => key === 'classic' ? 'flarum' : 'showcase';

    class ProfilePage extends UserPage {
      oninit(vnode) {
        super.oninit(vnode);
        this.editing = app.current.get('routeName') === 'ext.profile.edit' || (m.route.get() ?? '').split('?')[0].endsWith('/customize');
        this.tabId = this.editing ? null : m.route.param('tabId');
        this.previewTheme = 'forum';
        this.ownerPreview = new Map();
        this.pickedPreview = new Map();
        this.animeSlots = new Map();
        this.templates = new Map();
        this.stylesByTarget = new Map();
        this.styleVersions = new Map();
        this.loadingStyles = new Set();
        this.failedStyles = new Set();
        this.layoutHistory = [];
        this.layoutFuture = [];
        this.cardPane = 'content';
        this.panel = 'layout';
        this.mobileView = 'preview';
        this.sectionByPage = new Map();
        this.storageWrites = 0;
        if (this.editing) {
          this.activityPreview = new Map();
          this.bodyClass = 'App--profileEditor';
          this.workspaceMedia = matchMedia('(max-width: 1079px)');
          this.workspaceResize = () => m.redraw();
          this.workspaceMedia.addEventListener('change', this.workspaceResize);
          const accent = getComputedStyle(document.documentElement).getPropertyValue('--primary-color').trim();
          this.forumAccent = hexColor.test(accent) ? accent : undefined;
          this.beforeUnload = event => {
            if (this.dirty) {
              event.preventDefault();
              event.returnValue = '';
            }
          };
          window.addEventListener('beforeunload', this.beforeUnload);
          this.removeLeaveGuard = guardEditorNavigation(() => !this.busy && !this.storageWrites
            && (!this.dirty || window.confirm('退出编辑并丢弃本次尚未保存的修改？')));
          if (m.route.param('panel') === 'hero') {
            this.panel = 'appearance';
            this.mobileView = 'settings';
            this.focusCoverSettings = true;
            this.previewRoute = ['settings', 'user.security'].includes(m.route.param('preview')) ? m.route.param('preview') : 'user';
          }
        }
        this.loadUser(m.route.param('username'));
      }

      onremove(vnode) {
        this.removed = true;
        this.activityPreview?.clear();
        clearTimeout(this.previewTimer);
        this.workspaceMedia?.removeEventListener('change', this.workspaceResize);
        this.headerObserver?.disconnect();
        this.removeLeaveGuard?.();
        if (this.beforeUnload) window.removeEventListener('beforeunload', this.beforeUnload);
        super.onremove?.(vnode);
      }

      show(user) {
        super.show(user);
        if (this.editing) app.setTitle('编辑个人主页');
        this.owner = app.session.user?.id() === user.id();
        this.read();
      }

      view(vnode) {
        if (!this.editing) return super.view(vnode);
        return m('.container.ExtProfile-editorPage', { oncreate: ({ dom }) => { this.editorPage = dom; } },
          this.user ? this.content() : m(LoadingIndicator));
      }

      async read() {
        if (this.editing && !this.owner) return;
        this.loading = true;
        this.error = '';
        const key = appearanceKey(this.user);
        try {
          const path = this.editing ? 'profiles/me/draft' : 'profiles/' + this.user.id() + (this.tabId ? '/tabs/' + encodeURIComponent(this.tabId) : '');
          const { data } = await api(path);
          if (this.removed) return;
          if (this.editing) {
            this.loadSnapshot(data);
            const tab = m.route.param('tab');
            if (data.profile.tabs?.some(item => item.id === tab)) this.selectTab(tab);
            if (this.profile.palette === 'custom' || this.profile.cards.some(card => card.palette === 'custom')) {
              this.loadPaletteTools();
            }
            this.loadOwnerPreview();
          } else {
            this.profile = data;
            rememberAppearance(key, data);
            if (data?.tab) app.setTitle(data.tab.title + ' – ' + this.user.displayName());
          }
        } catch (error) {
          this.missingTab = this.tabId && error.status === 404;
          this.error = this.missingTab ? '该栏目暂不可查看。' : '资料页加载失败。';
        } finally {
          this.loading = false;
          m.redraw();
        }
      }

      async loadOwnerPreview() {
        clearTimeout(this.previewTimer);
        if (this.removed) return;
        const marker = this.previewRequest = {};
        this.ownerPreviewPending = true;
        this.ownerPreviewError = false;
        const versions = new Set(this.profile.cards.map(card => card.styleVersionId).filter(Boolean));
        try {
          const { data } = await api('profiles/me/preview', 'POST', { profile: this.profileForRequest(), audience: 'owner' });
          if (!this.removed && marker === this.previewRequest) {
            this.ownerPreview = new Map(data.cards.map(card => [card.id, card]));
            for (const id of versions) {
              const style = data.styles?.[id];
              if (style) this.rememberStyle(style);
              else this.styleVersions.delete(id);
            }
          }
        } catch {
          if (!this.removed && marker === this.previewRequest) this.ownerPreviewError = true;
        } finally {
          if (!this.removed && marker === this.previewRequest) {
            this.ownerPreviewReady = true;
            this.ownerPreviewPending = false;
            m.redraw();
          }
        }
      }

      scheduleOwnerPreview() {
        this.previewRequest = null;
        this.ownerPreviewPending = true;
        this.ownerPreviewError = false;
        clearTimeout(this.previewTimer);
        this.previewTimer = setTimeout(() => this.loadOwnerPreview(), 180);
      }

      rememberStyle(style) {
        const previous = this.styleVersions.get(style.id);
        if (!previous || previous.showcaseTemplate?.releaseId !== style.showcaseTemplate?.releaseId) {
          this.styleVersions.set(style.id, style);
        }
        this.failedStyles.delete(style.id);
      }

      async loadStyle(id) {
        if (this.styleVersions.has(id) || this.loadingStyles.has(id)) return;
        this.loadingStyles.add(id);
        this.failedStyles.delete(id);
        try {
          const { data } = await api('styles/versions/' + id);
          if (!this.removed) this.rememberStyle(data);
        } catch {
          this.failedStyles.add(id);
        } finally {
          this.loadingStyles.delete(id);
          if (!this.removed) m.redraw();
        }
      }

      cardTemplate(card) {
        return this.templates.get(templateChoice({ key: templateKey(card), version: card.templateVersion ?? 1 }));
      }

      templateStyles(template) {
        return this.stylesByTarget.get(templateChoice(template)) ?? [];
      }

      loadCatalog() {
        const owner = app.session.user;
        if (this.removed || !owner || owner.id() !== this.user.id()) return Promise.reject(new Error('主页账号已变化。'));
        if (this.catalog && this.catalog.owner === owner && Date.now() < this.catalog.expires) {
          return Promise.resolve(this.catalog.data);
        }
        if (this.catalogPromise) return this.catalogPromise;
        this.catalogFailed = false;
        this.catalogPromise = api('profiles/me/showcase-catalog').then(({ data }) => {
          if (this.removed || app.session.user !== owner) throw new Error('主页账号已变化。');
          this.rememberCatalog(data);
          this.catalog = { owner, data, expires: Date.now() + 60000 };
          return data;
        }).catch(error => {
          this.catalogFailed = true;
          throw error;
        }).finally(() => {
          this.catalogPromise = null;
          if (!this.removed) m.redraw();
        });
        return this.catalogPromise;
      }

      rememberCatalog(data) {
        for (const template of data.templates ?? []) this.templates.set(templateChoice(template), template);
        if (data.styleChoices) {
          this.stylesByTarget.clear();
          for (const style of data.styleChoices) {
            const target = templateChoice({ key: style.targetKey, version: style.targetVersion });
            if (!this.stylesByTarget.has(target)) this.stylesByTarget.set(target, []);
            this.stylesByTarget.get(target).push(style);
          }
        }
      }

      loadSnapshot(data) {
        data.profile.layout ??= presetLayout('classic', data.profile.cards);
        data.profile.frame ??= structuredClone(defaultFrame);
        data.profile.navigation ??= { items: navigationPages(data.profile, pageChoices(data.profile, true)).map(page => page.key) };
        this.rememberCatalog(data);
        if (data.contentChoices) {
          this.imageChoices = new Map(Object.entries(data.contentChoices.images ?? {}));
          this.postChoices = new Map(Object.entries(data.contentChoices.ownPosts ?? {}));
        }
        this.imageChoices ??= new Map();
        this.postChoices ??= new Map();
        this.snapshot = data;
        this.storagePending = new Set(data.storagePending);
        this.savedProfile = JSON.stringify(data.profile);
        this.profile = structuredClone(data.profile);
      }

      canPersistTemplateStorage(card) {
        const template = card.showcaseTemplate ?? this.cardTemplate(card);
        if (this.removed || !template) return false;
        const matches = item => item.id === card.id && templateKey(item) === template.key
          && (item.templateVersion ?? 1) === template.version;
        return this.profile.cards.some(matches) && this.snapshot.profile.cards.some(matches);
      }

      onTemplateStorageChange(card, state) {
        if (!this.canPersistTemplateStorage(card) || typeof state.pending !== 'boolean') return;
        if (state.pending) this.storagePending.add(card.id);
        else this.storagePending.delete(card.id);
        m.redraw();
      }

      async writeTemplateStorage(action) {
        if (this.busy || this.removed) throw window.ExtShowcaseStorage.failure('showcase_storage_busy');
        this.storageWrites++;
        m.redraw();
        try {
          return await action();
        } finally {
          this.storageWrites--;
          if (!this.removed) m.redraw();
        }
      }

      get dirty() { return JSON.stringify(this.profile) !== this.savedProfile; }
      get editPage() { return this.profile.tabs?.find(tab => tab.id === this.editorTab) ?? this.profile; }

      selectTab(id) {
        this.editorTab = id || null;
        this.previewTab = this.editorTab;
        this.previewRoute = this.editorTab ? tabRoute : 'user';
        this.selected = undefined;
        const remembered = this.sectionByPage.get(this.editorTab);
        this.activeSection = this.editPage.layout.sections.find(section => section.id === remembered)?.id;
        this.addPlacement = this.activeSection ? 'section' : undefined;
        this.undo = null;
        this.resetLayoutHistory();
      }

      selectPreviewPage(route, tabId = null) {
        if (this.guestProfile === undefined) {
          if (route === 'user' || route === tabRoute) {
            if ((this.editorTab ?? null) !== tabId || !['user', tabRoute].includes(this.previewRoute ?? 'user')) {
              this.selectTab(tabId);
              if (this.panel === 'cards') this.panel = 'layout';
            }
          } else if (this.panel !== 'appearance') this.panel = 'layout';
        }
        this.previewRoute = route;
        this.previewTab = tabId;
        this.loadActivity(route, this.guestProfile !== undefined);
      }

      addTab() {
        const tabs = this.profile.tabs ??= [];
        const tab = { id: crypto.randomUUID(), title: '新栏目', visibility: 'public', layout: presetLayout('classic', []) };
        tabs.push(tab);
        this.profile.navigation.items.push('tab:' + tab.id);
        this.selectTab(tab.id);
        this.focusTabTitle = true;
      }

      removeTab() {
        const tabs = this.profile.tabs;
        const index = tabs.indexOf(this.editPage);
        if (index < 0 || this.editPage.layout.sections.some(section => section.columns.some(ids => ids.length))) return;
        const [tab] = tabs.splice(index, 1);
        this.profile.navigation.items = this.profile.navigation.items.filter(key => key !== 'tab:' + tab.id);
        this.sectionByPage.delete(tab.id);
        if (!tabs.length) delete this.profile.tabs;
        this.selectTab(null);
      }

      moveCardToPage(card, tabId) {
        const source = placement(this.editPage.layout, card.id);
        const target = this.profile.tabs?.find(tab => tab.id === tabId) ?? this.profile;
        source.ids.splice(source.index, 1);
        target.layout.sections[0].columns[0].push(card.id);
        this.selectTab(tabId);
        this.selectCard(card.id);
      }

      async loadPaletteTools() {
        this.paletteLoading = true;
        try {
          this.paletteTools = await paletteTools();
          this.paletteBases ??= this.paletteTools.readBases();
          return true;
        } catch {
          app.alerts.show({ type: 'error' }, '配色工具加载失败，请重试。');
          return false;
        } finally {
          this.paletteLoading = false;
          m.redraw();
        }
      }

      async setPalette(target, value, page) {
        const request = this.paletteRequest = {};
        if (value === 'custom' && !target.customPalette) {
          if (!this.paletteTools && !await this.loadPaletteTools()) return;
          if (this.removed || this.paletteRequest !== request) return;
          this.generateColors(target, this.paletteBases.light.primary, page);
        }
        target.palette = value;
        m.redraw();
      }

      generateColors(target, primary, page) {
        target.customPalette = this.paletteTools.generate(primary, this.paletteBases, target.customPalette, page);
      }

      colorInput(label, value, change, key) {
        return m('.ExtProfile-colorField', [
          m('input', { key: key + '-picker', type: 'color', value, 'aria-label': label + '拾色器', onchange: event => change(event.target.value) }),
          m('input.FormControl', { key, value, maxlength: 7, spellcheck: false, 'aria-label': label,
            oninput: event => { event.redraw = false; }, onchange: event => {
              const input = event.target.value.trim().toLowerCase();
              if (hexColor.test(input)) change(input);
              else {
                event.target.value = value;
                app.alerts.show({ type: 'error' }, '请输入六位十六进制颜色，例如 #386c9b。');
              }
            } }),
        ]);
      }

      colorMode() {
        if (this.previewTheme !== 'forum') return this.previewTheme;
        return document.documentElement.dataset.theme?.startsWith('dark') ? 'dark' : 'light';
      }

      colorSettings(target, page) {
        if (target.palette !== 'custom') return null;
        if (!this.paletteTools) return button(this.paletteLoading ? '正在加载配色工具…' : '加载配色工具',
          () => this.loadPaletteTools(), { disabled: this.paletteLoading });
        const tools = this.paletteTools;
        const palette = target.customPalette;
        const mode = this.colorMode();
        const { colors, locked } = palette[mode];
        const modeName = name => name === 'light' ? '白天' : '黑夜';
        const conflicts = tools.modes.flatMap(name => tools.conflicts(palette, name).map(conflict => ({ name, ...conflict })));
        const rebuild = primary => this.generateColors(target, primary, page);
        const restore = (name, role) => {
          const current = target.customPalette;
          current[name].locked = current[name].locked.filter(key => key !== role);
          rebuild(current.primary);
        };
        return m('.ExtProfile-colorSettings', [
          m('span', '主色'), this.colorInput('主色', palette.primary, rebuild, 'primary'),
          conflicts.length ? m('p.ExtProfile-muted', { role: 'status' }, '对比度建议，可保留当前颜色并发布。') : null,
          ...conflicts.map(({ name, role, background, ratio }) =>
            m('.ExtProfile-colorConflict', [
              m('span', `${modeName(name)}的${tools.labels[role]}与${tools.labels[background]}对比度为 ${ratio.toFixed(2)}∶1。`),
              button('将文字恢复自动', () => restore(name, role), { 'aria-label': `${modeName(name)}${tools.labels[role]}恢复自动` }),
            ])),
          m('details.ExtProfile-colorDetails', [m('summary', `逐项调整 · ${modeName(mode)}`),
            button('按论坛配色重新生成', () => { this.paletteBases = tools.readBases(); rebuild(target.customPalette.primary); }),
            ...Object.entries(colors).map(([role, color]) => m('.ExtProfile-colorRole', [
              m('span', tools.labels[role] + (locked.includes(role) ? ' · 已固定' : '')),
              this.colorInput(tools.labels[role], color, value => {
                const current = target.customPalette;
                const variant = current[mode];
                variant.colors[role] = value;
                if (!variant.locked.includes(role)) variant.locked.push(role);
                rebuild(current.primary);
              }, mode + role),
              locked.includes(role) ? button('恢复自动', () => restore(mode, role), { 'aria-label': tools.labels[role] + '恢复自动' }) : null,
            ])),
          ]),
        ]);
      }

      compactWorkspace() { return this.workspaceMedia.matches; }

      showSettings() {
        if (this.compactWorkspace() && this.mobileView !== 'settings') this.editorPage?.scrollIntoView({ block: 'start' });
        this.mobileView = 'settings';
      }

      showPanel(panel) {
        if (this.panel !== panel) this.inspectorElement?.scrollTo({ top: 0 });
        this.panel = panel;
        this.showSettings();
        if (panel === 'cards') this.selected ??= this.editPage.layout.sections.flatMap(section => section.columns.flat())[0];
      }

      showPreview(card = false) {
        this.mobileView = 'preview';
        this.focusPreviewCard = card;
        if (card) {
          this.previewTab = this.editorTab;
          this.previewRoute = this.editorTab ? tabRoute : 'user';
        }
        if (!card) this.editorPage?.scrollIntoView({ block: 'start' });
      }

      showCoverSettings() {
        this.focusCoverSettings = true;
        this.showPanel('appearance');
      }

      selectCard(id, fromPreview = false, explicit = true) {
        if (this.selected !== id) this.inspectorElement?.scrollTo({ top: 0 });
        this.focusInspector = fromPreview && this.compactWorkspace();
        if (fromPreview && ['user', tabRoute].includes(this.previewRoute ?? 'user') && this.editorTab !== this.previewTab) {
          this.selectTab(this.previewTab);
        }
        this.selected = id;
        this.addPlacement = explicit && id ? 'card' : undefined;
        const section = placement(this.editPage.layout, id)?.section;
        if (section) this.activeSection = section.id;
        this.showPanel('cards');
      }

      currentSection() {
        const sections = this.editPage.layout.sections;
        return sections.find(section => section.id === this.activeSection) ?? sections[0];
      }

      selectSection(id) {
        this.activeSection = id;
        this.sectionByPage.set(this.editorTab ?? null, id);
        this.addPlacement = 'section';
        this.showPanel('layout');
      }

      arrangingLayout() { return this.panel === 'layout' && this.addPlacement === 'section'; }

      showcaseSection(sectionId) {
        const { layout } = this.editPage;
        if (sectionId) return layout.sections.find(section => section.id === sectionId) ?? this.currentSection();
        if (this.addPlacement === 'card') return placement(layout, this.selected)?.section ?? this.currentSection();
        return layout.preset === 'editorial' ? layout.sections.at(-1) : layout.sections[0];
      }

      addShowcaseButton(sectionId) {
        return button([icon('plus'), ' 添加展柜'], () => this.openAddShowcase(sectionId), {
          className: 'Button--link', disabled: this.busy || this.profile.cards.length >= 12, 'aria-label': '添加展柜',
          title: this.profile.cards.length >= 12 ? '展柜已达上限' : '添加展柜',
        });
      }

      openAddShowcase(sectionId) {
        if (this.profile.cards.length >= 12) return;
        const page = this.editorTab ? this.editPage.title.trim() || '未命名栏目' : '主页';
        const section = this.showcaseSection(sectionId);
        const index = this.editPage.layout.sections.indexOf(section);
        app.modal.show(AddShowcase, {
          destination: page + ' · 分区 ' + (index + 1),
          load: () => this.loadCatalog(),
          styles: template => this.templateStyles(template),
          pick: (type, template, style) => this.add(type, template, style, section, Boolean(sectionId)),
        });
      }

      add(type, template, style, section, explicitSection) {
        if (!type || this.profile.cards.length >= 12 || (type === 'custom' && !template)) return;
        const { title, config } = types[type];
        const { key, width } = showcaseTemplates()[type];
        const id = crypto.randomUUID();
        const index = this.profile.cards.findIndex(card => card.id === this.selected);
        const { layout } = this.editPage;
        const target = this.addPlacement === 'card' ? placement(layout, this.selected) : undefined;
        const name = template ? [...template.name].slice(0, maxShowcaseTitleLength).join('') : title;
        const card = { id, type, title: name, width,
          templateKey: template?.key ?? key, visibility: type === 'wiki-collection' ? 'private' : 'public', palette: 'forum', config: config() };
        if (template) card.templateVersion = template.version;
        this.profile.cards.splice(index < 0 ? this.profile.cards.length : index + 1, 0, card);
        if (explicitSection) section.columns[0].push(id);
        else if (target?.section === section) target.ids.splice(target.index + 1, 0, id);
        else if (layout.preset === 'classic' && section.columns.every(column => !column.length)) {
          section.ratio = width === 'half' ? 'equal' : 'single';
          section.columns = width === 'half' ? [[id], []] : [[id]];
        } else {
          const column = section.ratio === 'trailing' ? Number(!['bio', 'achievements'].includes(type))
            : section.ratio === 'equal' && section.columns[0].length > section.columns[1].length ? 1 : 0;
          section.columns[column].push(id);
        }
        this.resetLayoutHistory();
        this.undo = null;
        this.cardPane = 'content';
        this.selectCard(id, false, false);
        if (style) this.setStyle(card, style.id);
        if (nativePreviewTypes.includes(type)) this.scheduleOwnerPreview();
      }

      resetLayoutHistory() {
        this.layoutHistory = [];
        this.layoutFuture = [];
      }

      changeLayout(change, frame = this.profile.frame) {
        const previous = { layout: this.editPage.layout, frame: this.profile.frame };
        const layout = change ? change(structuredClone(previous.layout)) : previous.layout;
        const next = { layout, frame };
        if (JSON.stringify(next) === JSON.stringify(previous)) return;
        this.layoutHistory.push(previous);
        if (this.layoutHistory.length > 30) this.layoutHistory.shift();
        this.layoutFuture = [];
        this.editPage.layout = next.layout;
        this.profile.frame = next.frame;
        this.undo = null;
      }

      layoutStep(from, to) {
        if (!from.length) return;
        to.push({ layout: this.editPage.layout, frame: this.profile.frame });
        const previous = from.pop();
        this.editPage.layout = previous.layout;
        this.profile.frame = previous.frame;
      }

      moveCard(id, sectionId, column, before = null) {
        if (before === id) return;
        this.changeLayout(layout => {
          const source = placement(layout, id);
          const target = layout.sections.find(section => section.id === sectionId)?.columns[column];
          if (!source || !target || (before && !target.includes(before))) return layout;
          source.ids.splice(source.index, 1);
          target.splice(before ? target.indexOf(before) : target.length, 0, id);
          return layout;
        });
      }

      nudgeCard(id, direction) {
        const { section, column, index, ids } = placement(this.editPage.layout, id);
        this.moveCard(id, section.id, column, ids[index + (direction < 0 ? -1 : 2)]);
      }

      dragAttrs(id) {
        return {
          draggable: !this.busy,
          ondragstart: event => {
            event.redraw = false;
            if (this.busy) { event.preventDefault(); return; }
            this.dragging = id;
            event.dataTransfer.effectAllowed = 'move';
            event.dataTransfer.setData('text/plain', id);
          },
          ondragend: event => {
            event.redraw = false;
            this.finishDrag();
          },
        };
      }

      finishDrag() {
        this.dropTarget?.classList.remove('is-dropTarget');
        this.dropTarget = null;
        this.dragging = null;
      }

      dropAttrs(sectionId, column, before) {
        return {
          ondragover: event => {
            event.redraw = false;
            if (this.dragging && this.dragging !== before && !this.busy) {
              event.preventDefault();
              event.stopPropagation();
              event.dataTransfer.dropEffect = 'move';
              if (this.dropTarget !== event.currentTarget) {
                this.dropTarget?.classList.remove('is-dropTarget');
                this.dropTarget = event.currentTarget;
                this.dropTarget.classList.add('is-dropTarget');
              }
            }
          },
          ondrop: event => {
            if (!this.dragging || this.busy) return;
            event.preventDefault();
            event.stopPropagation();
            this.moveCard(this.dragging, sectionId, column, before);
            this.finishDrag();
          },
        };
      }

      remove(index) {
        const [card] = this.profile.cards.splice(index, 1);
        this.undo = { card, index, layout: structuredClone(this.editPage.layout), picked: this.pickedPreview.get(card.id) };
        this.pickedPreview.delete(card.id);
        this.animeSlots.delete(card.id);
        const source = placement(this.editPage.layout, card.id);
        source.ids.splice(source.index, 1);
        this.resetLayoutHistory();
        this.selected = source.ids[Math.min(source.index, source.ids.length - 1)];
      }

      profileForRequest(check = false) {
        let incomplete;
        const cards = this.profile.cards.map(card => {
          if (card.type !== 'bio') return card;
          if (check && (card.config.fields?.some(row => bioRowProblem(row, 'value'))
            || card.config.links?.some(row => bioRowProblem(row, 'url')))) {
            incomplete ??= card;
          }
          return { ...card, config: bioConfig(card.config) };
        });
        if (check && incomplete) {
          const tab = this.profile.tabs?.find(item => placement(item.layout, incomplete.id));
          if ((tab?.id ?? null) !== (this.editorTab ?? null)) this.selectTab(tab?.id);
          this.selectCard(incomplete.id);
          this.cardPane = 'content';
          m.redraw();
          requestAnimationFrame(() => {
            if (this.removed || this.selected !== incomplete.id) return;
            const fields = this.editorPage?.querySelector('.ExtProfile-bioFields');
            if (fields) {
              fields.open = true;
              fields.querySelector('[aria-invalid="true"]')?.focus();
            }
          });
          return null;
        }
        return { ...this.profile, cards };
      }

      openHistory() {
        const owner = this.user.id();
        window.ExtCommunity.openOwnerHistory({
          path: '/profiles/me/history', draftPath: '/profiles/me/draft',
          current: () => !this.removed && app.session.user?.id() === owner && !this.busy && !this.storageWrites,
          revision: () => this.snapshot.revision, dirty: () => this.dirty || this.storagePending.size > 0,
          applyDraft: data => {
            this.loadSnapshot(data);
            this.sectionByPage.clear();
            this.pickedPreview.clear();
            this.ownerPreview.clear();
            this.animeSlots.clear();
            this.guestProfile = undefined;
            this.selectTab(data.profile.tabs?.some(tab => tab.id === this.editorTab) ? this.editorTab : null);
            this.panel = 'layout';
            this.historyReload = (this.historyReload ?? 0) + 1;
            this.loadOwnerPreview();
          },
        });
      }

      async write(publish) {
        if (this.busy || this.storageWrites) return;
        const profile = this.profileForRequest(true);
        if (!profile) return;
        this.busy = publish ? 'publish' : 'save';
        try {
          if (this.dirty || this.snapshot.revision === 0) {
            const { data } = await api('profiles/me/draft', 'PUT', { revision: this.snapshot.revision, profile });
            this.loadSnapshot(data);
            this.undo = null;
          }
          if (publish) {
            const { data } = await api('profiles/me/publications', 'POST', { revision: this.snapshot.revision });
            this.snapshot = data;
            this.storagePending = new Set(data.storagePending);
            rememberAppearance(appearanceKey(this.user), data.profile);
            const tab = this.previewRoute === tabRoute && data.profile.tabs?.find(item => item.id === this.previewTab);
            const system = !tab && pagesByRoute.get(this.previewRoute);
            const href = tab ? profileRoute(tabRoute, this.user, { tabId: tab.id })
              : pageHref(system || homePage, this.user);
            const label = tab ? '查看已发布栏目' : '查看' + (system?.label || homePage.label);
            app.alerts.show({ type: 'success', controls: [m(Link, { href, className: 'Button Button--link' }, label)] }, '主页已发布。');
          } else {
            app.alerts.show({ type: 'success' }, '修改已存入草稿。');
          }
        } catch (error) {
          app.alerts.show({ type: 'error' }, errorMessage(error, publish ? '发布失败，请检查设置后重试。' : '保存失败，请检查设置后重试。'));
        } finally {
          this.busy = false;
          m.redraw();
        }
      }

      closePreviewOptions() {
        this.previewOptions.open = false;
        this.previewOptions.querySelector('summary').focus({ preventScroll: true });
      }

      async previewGuest() {
        if (this.busy) return;
        const profile = this.profileForRequest(true);
        if (!profile) return;
        this.busy = 'guest';
        try {
          const { data } = await api('profiles/me/preview', 'POST', { profile, audience: 'guest' });
          if (this.previewOptions) this.previewOptions.open = false;
          this.previewBeforeGuest = [this.previewRoute, this.previewTab];
          this.guestProfile = data;
          this.loadActivity(this.previewRoute, true);
        } catch {
          app.alerts.show({ type: 'error' }, '访客预览加载失败，请检查展柜设置后重试。');
        } finally {
          this.busy = false;
          m.redraw();
        }
      }

      leaveGuestPreview() {
        this.guestProfile = undefined;
        [this.previewRoute, this.previewTab] = this.previewBeforeGuest;
        this.previewBeforeGuest = undefined;
        this.loadActivity(this.previewRoute, false);
      }

      sectionControls(section, index) {
        const { cards } = this.profile;
        const { layout } = this.editPage;
        const byId = new Map(cards.map(card => [card.id, card]));
        return m('.ExtProfile-layoutSection', [
          m('.ExtProfile-groupHeading', [
            m('h3', '分区 ' + (index + 1)),
            this.compactWorkspace() ? this.addShowcaseButton(section.id) : null,
            button('↑', () => this.moveSection(index, -1), { disabled: index === 0, 'aria-label': '上移分区 ' + (index + 1) }),
            button('↓', () => this.moveSection(index, 1), { disabled: index === layout.sections.length - 1, 'aria-label': '下移分区 ' + (index + 1) }),
            button('移除', () => this.changeLayout(layout => { layout.sections.splice(index, 1); return layout; }), {
              disabled: layout.sections.length === 1 || section.columns.some(ids => ids.length), 'aria-label': '移除空分区 ' + (index + 1),
            }),
          ]),
          field('分栏比例', select(section.ratio, ratios, ratio => this.changeLayout(layout => {
            const current = layout.sections[index];
            current.ratio = ratio;
            if (ratio === 'single') current.columns = [current.columns.flat()];
            else if (current.columns.length === 1) current.columns.push([]);
            return layout;
          }))),
          ...section.columns.map((ids, column) => m('.ExtProfile-outlineColumn', this.dropAttrs(section.id, column), [
            section.columns.length === 2 ? m('h4', column ? '右栏' : '左栏') : null,
            m('ol.ExtProfile-outline', ids.map((id, position) => {
              const card = byId.get(id);
              return m('li', { key: id, ...this.dropAttrs(section.id, column, id) }, [
                m('span.ExtProfile-handle', { 'aria-hidden': 'true', ...this.dragAttrs(id) }, '⠿'),
                button(card.title || types[card.type].title, () => this.selectCard(id), { 'aria-pressed': String(this.selected === id) }),
                button('↑', () => this.nudgeCard(id, -1), { disabled: position === 0, 'aria-label': '上移 ' + card.title }),
                button('↓', () => this.nudgeCard(id, 1), { disabled: position === ids.length - 1, 'aria-label': '下移 ' + card.title }),
              ]);
            })),
            ids.length ? null : m('p.ExtProfile-muted', '空列'),
          ])),
        ]);
      }

      moveSection(index, direction) {
        this.changeLayout(layout => {
          const target = index + direction;
          if (target >= 0 && target < layout.sections.length) {
            layout.sections.splice(target, 0, layout.sections.splice(index, 1)[0]);
          }
          return layout;
        });
      }

      moveOptions(card) {
        const current = placement(this.editPage.layout, card.id);
        const choices = {};
        for (const [index, section] of this.editPage.layout.sections.entries()) {
          for (const [column] of section.columns.entries()) {
            choices[section.id + '/' + column] = '分区 ' + (index + 1) + (section.columns.length === 1 ? '' : column ? ' · 右栏' : ' · 左栏');
          }
        }
        const tabs = this.profile.tabs ?? [];
        return [tabs.length ? field('所在栏目', select(this.editorTab ?? '', [['', '主页'], ...tabs.map(tab => [tab.id, tab.title])],
          value => this.moveCardToPage(card, value))) : null,
        field('移到分区', select(current.section.id + '/' + current.column, choices, value => {
          const [id, column] = value.split('/');
          this.moveCard(card.id, id, Number(column));
        })), m('.ExtProfile-inlineActions', [
          button('上移', () => this.nudgeCard(card.id, -1), { disabled: current.index === 0 }),
          button('下移', () => this.nudgeCard(card.id, 1), { disabled: current.index === current.ids.length - 1 }),
        ])];
      }

      selectedItems(card) {
        const ids = card.config.ids ?? [];
        const label = pickerLabels[card.type];
        const knownItems = new Map(this.contentItems(card).map(item => [item.id, item]));
        return [ids.length ? m('ol.ExtProfile-outline.ExtProfile-selectedItems', ids.map((id, i) => {
          const item = knownItems.get(id);
          return m('li', { key: id }, [
            m('span', [item?.title ?? '所选' + label + ' #' + id,
              item?.number ? m('small.ExtProfile-optionDetail', item.number === 1 ? '首帖' : '回复 #' + item.number) : null]),
            button('↑', () => { [ids[i - 1], ids[i]] = [id, ids[i - 1]]; }, { disabled: i === 0, 'aria-label': '上移所选内容' }),
            button('↓', () => { [ids[i], ids[i + 1]] = [ids[i + 1], id]; }, { disabled: i === ids.length - 1, 'aria-label': '下移所选内容' }),
            button('移除', () => { ids.splice(i, 1); this.pickedPreview.get(card.id)?.delete(id); }),
          ]);
        })) : m('p.ExtProfile-muted', '还没有选择' + label + '。'), button('选择' + label, () => app.modal.show(ShowcasePicker, {
          type: card.type, selectedIds: ids, knownItems, limit: 12,
          onConfirm: selection => {
            card.config.ids = [...selection.keys()];
            this.pickedPreview.set(card.id, selection);
          },
        }))];
      }

      nativePreviewState(card) {
        if (!nativePreviewTypes.includes(card.type)) return;
        const projection = this.ownerPreview.get(card.id);
        if (nativeSource(card.config) === 'selected') {
          if (!card.config.ids?.length || projection?.config.source === 'selected'
            || this.contentItems(card).length === card.config.ids.length) return;
        } else if (projection && nativeCriteria(projection) === nativeCriteria(card)) return;
        if (this.ownerPreviewPending) return 'loading';
        if (this.ownerPreviewError) return 'error';
      }

      contentItems(card) {
        const projection = this.ownerPreview.get(card.id);
        const items = projection?.items ?? [];
        if (nativePreviewTypes.includes(card.type) && nativeSource(card.config) !== 'selected') {
          return projection && nativeCriteria(projection) === nativeCriteria(card) ? items : [];
        }
        if (card.type === 'anime-grid') {
          const known = new Map(items.map(item => [item.id, item]));
          const picked = this.pickedPreview.get(card.id);
          return card.config.slots.flatMap(({ id }, index) => {
            const item = picked?.get(id) ?? known.get(id);
            return item ? [{ ...item, slot: index }] : [];
          });
        }
        if (card.config.source !== 'selected' && !['wiki', 'music'].includes(card.type)) return items;
        const known = new Map(items.map(item => [item.id, item]));
        const picked = this.pickedPreview.get(card.id);
        return (card.config.ids ?? []).map(id => picked?.get(id) ?? known.get(id)).filter(Boolean);
      }

      textRows(config, key, detail, label) {
        const rows = config[key] ?? [];
        return [rows.map((row, i) => {
          const error = bioRowProblem(row, detail);
          const errorId = 'profile-bio-' + key + '-' + i;
          const invalid = error ? { 'aria-invalid': 'true', 'aria-describedby': errorId } : {};
          const labelMissing = !row.label.trim();
          return m('.ExtProfile-settings', [
            field('名称', m('input.FormControl', { ...(labelMissing ? invalid : {}), value: row.label, maxlength: detail === 'url' ? 64 : 48,
              oninput: e => { row.label = e.target.value; } })),
            field(label, m('input.FormControl', { ...(labelMissing ? {} : invalid), value: row[detail], maxlength: detail === 'url' ? 300 : 160,
              type: detail === 'url' ? 'url' : 'text', oninput: e => { row[detail] = e.target.value; } })),
            error ? m('p.ExtProfile-bioFieldError', { id: errorId }, error) : null,
            button('移除此项', () => rows.splice(i, 1)),
          ]);
        }), button('添加' + label, () => (config[key] ??= []).push({ label: '', [detail]: '' }), { disabled: rows.length >= 8 })];
      }

      sharingRestriction(card) {
        if (this.profile.visibility !== 'public') return '主页仅本人可见。';
        if (this.editPage.visibility === 'private') return '此栏目仅本人可见。';
        if (card.visibility !== 'public') return '此展柜仅本人可见。';
        return '';
      }

      sourceSettings(card) {
        const config = card.config;
        if (card.type === 'wiki-collection') {
          return m('section.ExtProfile-collectionSettings', [
            m('.ExtProfile-collectionFields', [
              field('收藏范围', select(config.scope, collectionScopes, value => {
                config.scope = value;
                this.scheduleOwnerPreview();
              })),
              field('最多展示', select(config.count, Array.from({ length: 9 }, (_, i) => [i + 1, (i + 1) + ' 项']), value => {
                config.count = Number(value);
                this.scheduleOwnerPreview();
              })),
              field('可见性', select(card.visibility, visibility, value => { card.visibility = value; })),
            ]),
            m('p.ExtProfile-muted.ExtProfile-contentHint', { 'aria-live': 'polite' },
              (this.sharingRestriction(card) || '发布后公开，随收藏自动更新。') + '较新的 Wiki 条目在前。'),
          ]);
        }
        if (['wiki', 'music'].includes(card.type)) return this.selectedItems(card);
        const modes = {
          recent: { recent: '本人近期', selected: '手选论坛帖子' },
          achievements: { recent: '近期获得', selected: '手选成就' },
          canvas: { recent: '我的已发布图层', selected: '手选往期展出' },
        }[card.type];
        const selected = config.source === 'selected';
        return [field('内容来源', select(config.source ?? 'recent', modes, value => { config.source = value; this.scheduleOwnerPreview(); })),
          selected ? this.selectedItems(card) : [
            card.type === 'recent' ? field('帖子范围', select(config.scope ?? 'all', postScopes,
              value => { config.scope = value; this.scheduleOwnerPreview(); })) : null,
            field('显示条数', select(config.count ?? 4, Object.fromEntries(Array.from({ length: 8 }, (_, i) => [i + 1, (i + 1) + ' 条'])),
              value => { config.count = Number(value); this.scheduleOwnerPreview(); })),
          ],
        ];
      }

      animeGridContent(card) {
        const { labels, labelLimit } = showcaseTemplates()[card.type];
        const slots = card.config.slots;
        const items = new Map(this.contentItems(card).map(item => [item.slot, item]));
        const index = this.animeSlots.get(card.id) ?? 0;
        const { id, label } = slots[index] ?? {};
        const fallback = labels[index];
        const title = items.get(index)?.title;
        const change = update => {
          card.config.slots = labels.map((_, position) => position === index ? { ...card.config.slots[position], ...update }
            : card.config.slots[position] ?? {});
        };
        const pick = () => app.modal.show(ShowcasePicker, {
          type: card.type, single: true, pickerTitle: `选择 Wiki 条目 · 第 ${index + 1} 格`,
          selected: item => id === item.id,
          pick: item => {
            if (!this.pickedPreview.has(card.id)) this.pickedPreview.set(card.id, new Map());
            this.pickedPreview.get(card.id).set(item.id, item);
            change({ id: item.id });
          },
        });
        return m('fieldset.ExtProfile-animeSettings', [
          m('legend.sr-only', 'Wiki 九宫格内容'),
          m('ol.ExtProfile-animeChooser', labels.map((fallback, position) => {
            const slotLabel = (slots[position]?.label ?? fallback) || `第 ${position + 1} 格`;
            const name = items.get(position)?.title ?? (slots[position]?.id ? '条目暂不可用' : '未选条目');
            return m('li', { key: position }, button([m('span', slotLabel), m('small', name)], () => this.animeSlots.set(card.id, position), {
              'aria-label': `第 ${position + 1} 格，${slotLabel}，${name}`, 'aria-pressed': String(position === index),
            }));
          })),
          m('.ExtProfile-animeSlotEditor', [
            field('格子标题', m('.ExtProfile-animeSlotLabel', [
              m('input.FormControl', {
                value: label ?? fallback, maxlength: labelLimit, placeholder: '留空时隐藏',
                'aria-label': `第 ${index + 1} 格标题`, oninput: ({ target }) => {
                  change({ label: target.value === fallback ? null : target.value });
                },
              }),
              label != null && label !== fallback ? button(icon('undo'), event => {
                change({ label: null });
                event.currentTarget.parentElement.querySelector('input')?.focus();
              }, { className: 'Button--icon', title: '恢复默认标题', 'aria-label': `恢复第 ${index + 1} 格默认标题` }) : null,
            ])),
            m('.ExtProfile-animeSlotActions', [
              button(id ? '更换条目' : '选择条目', pick, {
                className: 'ExtProfile-animePick', title, 'aria-label': `第 ${index + 1} 格 · ${id ? '更换条目' : '选择条目'}`,
              }),
              id ? button(icon('times'), event => {
                event.currentTarget.parentElement.querySelector('.ExtProfile-animePick')?.focus();
                change({ id: null });
              }, { className: 'Button--icon', title: '清空此格', 'aria-label': `清空第 ${index + 1} 格的条目` }) : null,
              button('下一格', () => this.animeSlots.set(card.id, index + 1), { disabled: index === labels.length - 1 }),
            ]),
          ]),
        ]);
      }

      setStyle(card, value) {
        if ((card.styleVersionId ?? '') === value) return;
        card.styleVersionId = value || null;
        delete card.styleAppearance;
        if (value) this.loadStyle(value);
      }

      setStyleAppearance(card, scheme, colors = {}) {
        const appearance = {};
        if (scheme === 'original') appearance.scheme = scheme;
        if (Object.keys(colors).length) appearance.colors = colors;
        if (Object.keys(appearance).length) card.styleAppearance = appearance;
        else delete card.styleAppearance;
      }

      styleColors(card, style) {
        const adaptive = canFollowHome(style);
        const options = style.colorOptions?.filter(option => option.editable) ?? [];
        if (!adaptive && !options.length) return null;
        const { scheme = 'home', colors = {} } = card.styleAppearance ?? {};
        const mode = this.colorMode();
        const homeAccent = paletteAccent(this.profile, mode) ?? this.paletteBases?.[mode]?.primary ?? this.forumAccent;
        return m('.ExtProfile-styleColors', [
          adaptive ? field('配色来源', select(scheme, { home: '跟随主页', original: '款式原色' }, value =>
            this.setStyleAppearance(card, value, colors))) : null,
          options.map(option => {
            const follows = adaptive && scheme === 'home' && option.followHome;
            const override = colors[option.id];
            const set = color => {
              const next = { ...colors };
              if (color) next[option.id] = color;
              else delete next[option.id];
              this.setStyleAppearance(card, scheme, next);
            };
            return m('.ExtProfile-styleColor', { key: option.id }, [
              m('.ExtProfile-styleColorHeading', [m('span', option.label), m('.ExtProfile-styleColorMeta', [
                m('small', override ? '自选色' : follows ? '跟随主页' : '款式原色'),
                override ? button('恢复', () => set(null), { className: 'Button--link', 'aria-label': '恢复' + option.label }) : null,
              ])]),
              this.colorInput(option.label, override ?? (follows ? homeAccent : undefined) ?? option[mode], set, card.id + option.id),
            ]);
          }),
          scheme === 'original' || Object.keys(colors).length > 1
            ? button('恢复默认配色', () => this.setStyleAppearance(card, 'home')) : null,
        ]);
      }

      cardAppearance(card) {
        if (!this.catalog && !this.catalogPromise && !this.catalogFailed) this.loadCatalog().catch(() => {});
        const id = card.styleVersionId ?? '';
        const style = this.styleVersions.get(id);
        const target = { key: templateKey(card), version: card.templateVersion ?? 1 };
        const template = this.cardTemplate(card);
        const native = Object.values(showcaseTemplates()).some(item => item.key === target.key && item.key !== 'custom.shell');
        const useFrame = native || template?.availability === 'direct';
        const exactStyles = this.templateStyles(target);
        const frameStyles = useFrame ? this.templateStyles({ key: 'showcase.frame', version: 1 }) : [];
        const options = [...exactStyles, ...frameStyles].filter(item => compatible(card, item));
        const pending = id && !style && (this.loadingStyles.has(id) || !this.ownerPreviewReady);
        const fallback = [field('基础配色', select(card.palette, { ...palettes, forum: '继承主页' },
          value => this.setPalette(card, value, false))), this.colorSettings(card, false)];
        return [
          m('.ExtProfile-templateName', [m('span', '展柜模板'), m('strong', template?.name ?? (native
            ? showcaseTemplates()[card.type].label : '暂不可用'))]),
          field('展柜款式', select(id, [
            ...(useFrame ? [['', '基础外观']] : !id ? [['', this.catalogFailed ? '款式列表暂不可用'
              : this.catalog ? '请选择可用的款式' : '正在读取款式…']] : []),
            ...(id && !options.some(item => item.id === id) ? [[id, style?.name ?? (pending ? '正在载入…' : '原款式不可用')]] : []),
            ...options.map(item => [item.id, item.name])], value => this.setStyle(card, value))),
          pending ? m('p.ExtProfile-muted', { role: 'status' }, '正在载入款式…') : null,
          this.catalogFailed ? button('重试读取款式列表', () => this.loadCatalog().catch(() => {})) : null,
          id && !pending && !style ? m('.ExtProfile-styleNotice', [
            m('span', this.failedStyles.has(id) ? '款式加载失败。' : useFrame ? '当前显示基础外观。' : '展柜所需的款式暂不可用。'),
            (this.failedStyles.has(id) || options.some(item => item.id === id)) ? button('重试', () => this.loadStyle(id)) : null,
          ]) : null,
          style ? this.styleColors(card, style) : null,
          !pending && (!style || (!style.palette && !canFollowHome(style))) ? fallback : null,
          style && card.palette !== 'forum' && (style.palette || canFollowHome(style))
            ? m('details.ExtProfile-colorDetails', [m('summary', '基础外观配色'), ...fallback]) : null,
          m('.ExtProfile-styleActions', [
            m(Link, { href: app.route('ext.shop', { template: target.key, templateVersion: target.version, ...(useFrame && { frame: '1' }) }) },
              '浏览适用款式'),
            button('查看此展柜', () => this.showPreview(true)),
          ]),
        ];
      }

      updateContent(card, key, items) {
        if (JSON.stringify(this.selectedContent(card, key)) === JSON.stringify(items)) return;
        if (items.length) (card.content ??= {})[key] = items;
        else {
          delete card.content[key];
          if (!Object.keys(card.content).length) delete card.content;
        }
      }

      selectedContent(card, key) {
        return card.content && Object.hasOwn(card.content, key) ? card.content[key] : [];
      }

      async pickTemplateContent(rendered, key) {
        const card = this.profile.cards.find(item => item.id === rendered.id);
        if (this.removed || this.busy || this.guestProfile !== undefined || !card
          || templateChoice({ key: templateKey(card), version: card.templateVersion ?? 1 })
            !== templateChoice({ key: templateKey(rendered), version: rendered.templateVersion ?? 1 })) return;
        const fields = this.cardTemplate(card)?.contentFields ?? {};
        if (!Object.hasOwn(fields, key)) return;
        const definition = fields[key];
        const items = this.selectedContent(card, key);

        return new Promise(resolve => {
          const onDismiss = () => resolve(undefined);
          const apply = (value, ids, choices, records) => {
            if (this.removed || this.guestProfile !== undefined || !this.profile.cards.includes(card)) {
              onDismiss();
              return;
            }
            for (const record of records) if (record) choices.set(record.id, record);
            this.updateContent(card, key, value);
            resolve(ids);
          };

          if (definition.type === 'images') {
            const saved = new Map(items.map(item => [item.id, item]));
            window.ExtAttachmentEditor.pickImage({
              title: '选择' + definition.label, multiple: true, limit: definition.maxItems, selected: [...saved.keys()], onDismiss,
              onpick: (ids, files) => apply(ids.map(id => saved.get(id) ?? { id, caption: '' }), ids, this.imageChoices, files),
            });
            return;
          }

          app.modal.show(ShowcasePicker, {
            type: 'ownPosts', scope: definition.scope ?? 'all', limit: definition.maxItems, selectedIds: items, onDismiss,
            onConfirm: selected => {
              const ids = [...selected.keys()];
              apply(ids, ids, this.postChoices, selected.values());
            },
          });
        });
      }

      contentField(card, key, definition) {
        const images = definition.type === 'images';
        const items = this.selectedContent(card, key);
        const move = (index, step) => {
          const updated = [...items];
          [updated[index], updated[index + step]] = [updated[index + step], updated[index]];
          this.updateContent(card, key, updated);
        };
        const title = definition.label;
        const pick = () => this.pickTemplateContent(card, key);
        return m('section.ExtProfile-contentField', { key, 'aria-label': title }, [
          m('.ExtProfile-contentHeading', [
            m('h3', title),
            m('small', items.length + ' / ' + definition.maxItems),
          ]),
          items.length ? m('ol.ExtProfile-contentItems', items.map((item, index) => {
            const id = images ? item.id : item;
            const choice = images ? this.imageChoices.get(id) : this.postChoices.get(id);
            const name = (images ? choice?.name : choice?.title) || (images ? '图片 ' + (index + 1) : '帖子 #' + id);
            const detail = !choice ? '暂不可用' : !images && choice.number > 1 ? '回复 #' + choice.number : null;
            const accessibleName = detail ? name + ' ' + detail : name;
            const action = (glyph, label, onclick, disabled = false) => button(icon(glyph), onclick,
              { disabled, title: label, 'aria-label': label + ' ' + accessibleName });
            return m('li', { key: id }, [
              m('.ExtProfile-contentRow', [
                images && choice ? m('img', { src: choice.url, alt: '', loading: 'lazy' }) : null,
                m('span', [
                  !images && choice?.discussionId
                    ? m('a', { href: postUrl(choice), target: '_blank', rel: 'noopener' }, name) : name,
                  detail ? m('small.ExtProfile-optionDetail', detail) : null,
                ]),
                m('.ExtProfile-contentActions', [
                  action('arrow-up', '上移', () => move(index, -1), index === 0),
                  action('arrow-down', '下移', () => move(index, 1), index === items.length - 1),
                  action('times', '移除', () => this.updateContent(card, key, items.filter((_, offset) => offset !== index))),
                ]),
              ]),
              images && definition.captions ? field('图片说明', m('input.FormControl', { value: item.caption, maxlength: 100,
                oninput: ({ target }) => { item.caption = target.value; } })) : null,
            ]);
          })) : m('p.ExtProfile-muted', images ? '还没有选择图片。' : '还没有选择帖子。'),
          button(images ? '选择图片' : '选择帖子', pick),
        ]);
      }

      templateContent(card, template) {
        if (!template?.contentFields) return undefined;
        return Object.fromEntries(Object.entries(template.contentFields).map(([key, field]) => {
          const items = this.selectedContent(card, key);
          return [key, field.type === 'images' ? items.filter(image => this.imageChoices.has(image.id)).map(image => ({
            ...image, url: this.imageChoices.get(image.id).url,
          })) : items.filter(id => this.postChoices.has(id))];
        }));
      }

      gallerySettings(card) {
        const config = card.config;
        const onpick = ids => {
          const retained = new Set(ids);
          config.images = ids;
          for (const id of Object.keys(config.captions ?? {})) if (!retained.has(id)) delete config.captions[id];
        };
        const pick = () => window.ExtAttachmentEditor.pickImage({
          title: '选择展柜图片', multiple: true, limit: 9, selected: config.images, onpick,
        });
        return [
          m('p.ExtProfile-muted.ExtProfile-contentHint', this.sharingRestriction(card) || '发布主页后，所选图片会同时公开。'),
          m('ul.ExtProfile-galleryEdit', config.images.map((id, i) => {
            const label = '第 ' + (i + 1) + ' 张图片';
            return m('li', { key: id }, [
              m('.ExtProfile-tools', [
                m('img', { src: thumbnailUrl(attachmentUrl(id)), alt: '', loading: 'lazy' }),
                button('↑', () => { [config.images[i - 1], config.images[i]] = [id, config.images[i - 1]]; },
                  { disabled: i === 0, 'aria-label': '上移' + label }),
                button('↓', () => { [config.images[i], config.images[i + 1]] = [config.images[i + 1], id]; },
                  { disabled: i === config.images.length - 1, 'aria-label': '下移' + label }),
                button('移除', () => onpick(config.images.filter(image => image !== id)), { 'aria-label': '移除' + label }),
              ]),
              field('图片说明', m('input.FormControl', { value: config.captions?.[id] ?? '', maxlength: 160,
                'aria-label': label + '说明', oninput: e => { config.captions = { ...config.captions, [id]: e.target.value }; } })),
            ]);
          })),
          button('从附件选图', pick),
        ];
      }

      cardContent(card) {
        const config = card.config;
        const template = this.cardTemplate(card);
        const contentFields = template?.contentFields ?? {};
        const storageKeys = Object.values(template?.storageKeys ?? {});
        return [
          field('展柜名称', m('input.FormControl', { value: card.title, maxlength: maxShowcaseTitleLength,
            oninput: e => { card.title = e.target.value; } })),
          storageKeys.length ? m('p.ExtProfile-muted.ExtProfile-contentHint',
            !this.canPersistTemplateStorage(card) ? '保存主页草稿后，可在预览中保存这个展柜的数据。'
              : storageKeys.some(key => key.publish) ? '在预览中操作。可公开的数据随「发布主页」更新。'
                : '在预览中操作。保存的展柜数据仅自己可见。') : null,
          card.type !== 'gallery' && Object.values(contentFields).some(field => field.type === 'images')
            ? m('p.ExtProfile-muted.ExtProfile-contentHint', this.sharingRestriction(card) || '发布主页后，所选图片会同时公开。') : null,
          Object.entries(contentFields).map(([key, definition]) => this.contentField(card, key, definition)),
          card.type === 'bio' ? [field('介绍', m('textarea.FormControl', { rows: 5, maxlength: 2000,
            value: config.text, oninput: e => { config.text = e.target.value; } })),
          m('details.ExtProfile-bioFields', [
            m('summary', '公开字段与链接'), this.textRows(config, 'fields', 'value', '字段内容'), this.textRows(config, 'links', 'url', '链接'),
          ])]
            : card.type === 'gallery' ? this.gallerySettings(card) : card.type === 'anime-grid' ? this.animeGridContent(card)
              : card.type === 'custom' ? null : this.sourceSettings(card),
        ];
      }

      cardSettings(card, index) {
        return m('.ExtProfile-settings', [
          m('nav.ExtProfile-cardTabs', { 'aria-label': '展柜设置' },
            [['content', '内容'], ['appearance', '外观'], ['placement', '摆放']].map(([pane, label]) =>
              button(label, () => { this.cardPane = pane; },
                { 'aria-pressed': String(pane === this.cardPane) }))),
          this.cardPane === 'appearance' ? this.cardAppearance(card) : this.cardPane === 'content' ? this.cardContent(card) : [
            this.moveOptions(card),
            card.type !== 'wiki-collection' ? field('可见性', select(card.visibility, visibility, value => { card.visibility = value; })) : null,
            button('移除展柜', () => this.remove(index)),
          ],
        ]);
      }

      applyPreset(key) {
        const { frame, cards } = this.profile;
        const { layout } = this.editPage;
        const home = !this.editorTab;
        const nextFrame = home ? { ...frame, kind: presetFrame(key) } : frame;
        if (layout.preset === key) {
          this.changeLayout(null, nextFrame);
          return;
        }

        const order = layout.sections.flatMap(section => section.columns.flat());
        const byId = new Map(cards.map(card => [card.id, card]));
        const proposed = presetLayout(key, order.map(id => byId.get(id)));
        const arrangement = sections => JSON.stringify(sections.map(({ ratio, columns }) => [ratio, columns]));
        const unchanged = arrangement(layout.sections) === arrangement(proposed.sections);
        const apply = keepSections => this.changeLayout(current => keepSections || unchanged
          ? { ...current, preset: key } : proposed, nextFrame);

        if (order.length && !unchanged) app.modal.show(PresetConfirmation, { label: presets[key], home, apply });
        else apply(false);
      }

      navigationControls(defaultOpen = false) {
        const open = this.navigationOpen ?? defaultOpen;
        return m('details.ExtProfile-navigationSettings', { open, ontoggle: ({ currentTarget }) => {
          if (currentTarget.isConnected && currentTarget.open !== open) this.navigationOpen = currentTarget.open;
        } }, [
          m('summary', m('span', '资料页菜单')),
          open ? m(NavigationSettings, { editor: this }) : null,
        ]);
      }

      layoutControls(boardPage, pageLabel) {
        if (!boardPage) return [m('section.ExtProfile-inspectorGroup', [
          m('h2.ExtProfile-inspectorTitle', pageLabel),
        ]), this.navigationControls(true)];
        const page = this.editPage;
        const home = !this.editorTab;
        const { sections, preset } = page.layout;
        const { frame } = this.profile;
        const mixed = home && frame.kind !== presetFrame(preset);
        const chosenPreset = mixed ? '' : preset;
        const active = this.arrangingLayout() ? this.currentSection() : null;
        const cardsById = new Map(this.profile.cards.map(card => [card.id, card]));
        const presetSettings = m('section.ExtProfile-inspectorGroup', [
          m('.ExtProfile-groupHeading', [m('h2', home ? '主页版式' : '栏目版式'),
            mixed ? m('span.ExtProfile-muted', '自定义') : null, ...[
            ['撤销布局', 'undo', this.layoutHistory, this.layoutFuture], ['重做布局', 'redo', this.layoutFuture, this.layoutHistory],
          ].map(([label, glyph, from, to]) => button(icon(glyph), () => this.layoutStep(from, to), {
            disabled: !from.length, title: label, 'aria-label': label,
          }))]),
          m('p.ExtProfile-presetScope', home ? '决定页头、菜单位置与主页展柜排布。' : '调整本栏目展柜的排布。'),
          this.compactWorkspace() ? field('选用版式', select(chosenPreset,
            mixed ? [['', '自定义'], ...Object.entries(presets)] : presets, (key, control) => {
              control.value = chosenPreset;
              if (key) this.applyPreset(key);
            }))
            : m('.ExtProfile-optionTiles', Object.entries(presets).map(([key, label]) => {
              const kind = home ? presetFrame(key) : frame.kind;
              return button([
                m('.ExtProfile-presetPreview', { 'data-frame': kind, 'aria-hidden': 'true' }, [
                  m('.ExtProfile-presetHeader'), m('.ExtProfile-presetNav'),
                  m('.ExtProfile-presetDiagram', { 'data-preset': key }, [m('span'), m('span'), m('span')]),
                ]), m('span', label), home ? m('small', kind === 'flarum' ? '侧栏菜单' : '顶部菜单') : null,
              ], () => this.applyPreset(key), { key, 'aria-pressed': String(!mixed && key === preset) });
            })),
        ]);
        const sectionSettings = m('section.ExtProfile-inspectorGroup', [
          m('.ExtProfile-groupHeading', [m('h2', home ? '主页分区' : '分区'), button('添加分区', () => {
            const section = newSection('equal', [[], []]);
            this.changeLayout(layout => { layout.sections.push(section); return layout; });
            this.selectSection(section.id);
          }, { className: 'Button--link', disabled: sections.length >= 12 })]),
          m('.ExtProfile-sectionChoices', sections.map((section, index) => {
            const selected = section === active;
            const titles = section.columns.flat().map(id => {
              const card = cardsById.get(id);
              return card.title || types[card.type].title;
            });
            return button([m('span', [m('strong', '分区 ' + (index + 1)), m('small', titles.join(' · ') || '空分区')]),
              icon(selected ? 'chevron-down' : 'chevron-right')], () => {
              if (selected) {
                this.addPlacement = undefined;
                this.sectionByPage.delete(this.editorTab ?? null);
              } else this.selectSection(section.id);
            }, { key: section.id, 'aria-expanded': String(selected), 'aria-label': '分区 ' + (index + 1) });
          })),
          active ? this.sectionControls(active, sections.indexOf(active)) : null,
        ]);
        const menu = this.navigationControls();
        if (home) return [presetSettings, menu, sectionSettings];

        const focusTitle = ({ dom }) => {
          if (!this.focusTabTitle) return;
          this.focusTabTitle = false;
          dom.focus();
          dom.select();
        };
        return [
          m('section.ExtProfile-inspectorGroup', [
            m('.ExtProfile-groupHeading', [m('h2.ExtProfile-inspectorTitle', pageLabel),
              button('删除空栏目', () => this.removeTab(), {
                className: 'Button--link', disabled: sections.some(section => section.columns.some(ids => ids.length)),
              })]),
            field('栏目名称', m('input.FormControl', { value: page.title, maxlength: 32,
              oninput: ({ target }) => { page.title = target.value; }, oncreate: focusTitle, onupdate: focusTitle })),
            field('访问范围', select(page.visibility, visibility, value => { page.visibility = value; })),
          ]),
          menu, presetSettings, sectionSettings,
        ];
      }

      setHero(hero) {
        this.profile.appearance = { radius: 8, gap: 16, ...this.profile.appearance, hero };
      }

      pickHeroImage() {
        window.ExtAttachmentEditor.pickImage({ title: '选择横幅图片', upload: true, onpick: imageId =>
          this.setHero({ mode: 'image', imageId, focus: this.profile.appearance?.hero?.focus ?? { x: 50, y: 50 } }),
        });
      }

      heroControls() {
        const hero = this.profile.appearance?.hero ?? presetHero;
        const focus = hero.focus ?? { x: 50, y: 50 };
        const updateFocus = event => {
          const box = event.currentTarget.getBoundingClientRect();
          const percent = (offset, size) => Math.max(0, Math.min(100, Math.round(100 * offset / size)));
          this.setHero({ ...hero, focus: { x: percent(event.clientX - box.left, box.width), y: percent(event.clientY - box.top, box.height) } });
        };
        const background = select(hero.art ?? hero.mode, heroModes, (mode, control) => {
          if (mode === 'image') {
            control.value = hero.art ?? hero.mode;
            this.pickHeroImage();
          }
          if (artwork[mode]) this.setHero({ mode: 'art', art: mode });
          if (mode === 'color') this.setHero({ mode, color: '#386c9b' });
          if (mode === 'palette') this.setHero(presetHero);
        });
        return [m('h2', '资料横幅'), field('横幅背景', background),
        hero.mode === 'color' ? this.colorInput('横幅颜色', hero.color, color => this.setHero({ ...hero, color }), 'heroColor') : null,
        hero.mode === 'image' ? [
          m('.ExtProfile-focalImage', {
            onpointerdown: event => { event.currentTarget.setPointerCapture(event.pointerId); updateFocus(event); },
            onpointermove: event => {
              if (event.currentTarget.hasPointerCapture(event.pointerId)) updateFocus(event);
              else event.redraw = false;
            },
          }, [m('img', { src: attachmentUrl(hero.imageId), alt: '横幅原图' }),
            m('span', { 'aria-hidden': 'true', style: { left: `${focus.x}%`, top: `${focus.y}%` } })]),
          m('.ExtProfile-fieldPair', [['x', '水平焦点'], ['y', '垂直焦点']].map(([key, label]) => field(label, m('input', {
            type: 'range', min: 0, max: 100, value: focus[key], oninput: ({ target }) =>
              this.setHero({ ...hero, focus: { ...focus, [key]: Number(target.value) } }),
          })))),
        ] : null,
        m('.ExtProfile-inlineActions', [button(hero.mode === 'image' ? '更换图片' : '从附件选图', () => this.pickHeroImage()),
          this.profile.cover && hero.imageId !== this.profile.cover ? button('使用已有封面', () => this.setHero({ mode: 'image', imageId: this.profile.cover })) : null,
          hero.mode === 'image' ? button('移除图片', () => this.setHero(presetHero)) : null,
        ]),
        ];
      }

      imageSettings(cover) {
        const { profile } = this;
        const settings = profile.appearance;
        const art = cover ? settings?.coverArt : settings?.background?.art;
        const image = cover ? profile.cover : settings?.background?.imageId;
        const current = art ?? (image ? 'image' : 'default');
        const change = (preset, imageId) => {
          const appearance = profile.appearance ??= {};
          if (cover) {
            profile.cover = imageId ?? null;
            if (preset) appearance.coverArt = preset;
            else delete appearance.coverArt;
          } else if (imageId || preset) {
            appearance.background = imageId ? { imageId } : { art: preset };
          } else delete appearance.background;
          if (!Object.keys(appearance).length) delete profile.appearance;
        };
        const pick = () => window.ExtAttachmentEditor.pickImage({
          title: cover ? '选择封面' : '选择页面背景',
          ...(!cover && {
            imageHint: '支持 1 MiB 以内的 JPG 图片，建议选用约 1600 像素宽的横图。',
            canPick: file => file.mime === 'image/jpeg' && file.bytes <= backgroundImageLimit,
          }),
          onpick: id => change(null, id),
        });
        return [
          m('h2', cover ? '封面' : '页面背景'),
          field(cover ? '封面图片' : '背景图片', select(current, { default: cover ? '无封面' : '跟随配色', ...artwork, image: '附件图片' }, (value, control) => {
            if (value !== 'image') return change(artwork[value] ? value : null);
            control.value = current;
            pick();
          })),
          image && m('img.ExtProfile-coverThumb', { src: attachmentUrl(image), alt: '', decoding: 'async',
            onload: ({ currentTarget }) => { currentTarget.hidden = false; },
            onerror: ({ currentTarget }) => { currentTarget.hidden = true; },
          }),
          image && m('.ExtProfile-inlineActions', [
            button('更换图片', pick),
            button('移除图片', ({ currentTarget }) => {
              currentTarget.closest('section').querySelector('select')?.focus({ preventScroll: true });
              change(null);
            }, { className: 'Button--link' }),
          ]),
        ];
      }

      appearanceControls() {
        const { profile } = this;
        const mode = this.colorMode();
        return [
          m('section.ExtProfile-inspectorGroup.ExtProfile-coverSettings', profile.frame.kind === 'flarum' ? this.heroControls() : this.imageSettings(true)),
          m('section.ExtProfile-inspectorGroup', [m('h2', '主页配色'),
            m('.ExtProfile-optionTiles', Object.entries(palettes).map(([key, label]) => button([
              m('.ExtProfile-swatch', { style: { '--swatch': paletteAccent({ palette: key, customPalette: profile.customPalette }, mode)
                ?? 'var(--primary-color)' }, 'aria-hidden': 'true' }, key === 'custom' ? icon('palette') : null), m('span', label),
            ], () => this.setPalette(profile, key, true), { key, 'aria-pressed': String(profile.palette === key) }))),
            this.colorSettings(profile, true),
          ]),
          m('section.ExtProfile-inspectorGroup.ExtProfile-backgroundSettings', this.imageSettings(false)),
          m('section.ExtProfile-inspectorGroup', [m('h2', '卡片'), m('.ExtProfile-fieldPair', [
            field('卡片圆角', select(profile.appearance?.radius ?? 8, { 0: '直角', 8: '小圆角', 16: '大圆角', 24: '圆润' }, value => {
            profile.appearance = { gap: 16, ...profile.appearance, radius: Number(value) };
            })),
            field('展柜间距', select(profile.appearance?.gap ?? 16, { 8: '紧凑', 16: '标准', 24: '宽松', 32: '舒展' }, value => {
              profile.appearance = { radius: 8, ...profile.appearance, gap: Number(value) };
            })),
          ])]),
          m('section.ExtProfile-inspectorGroup', field('主页可见性', select(profile.visibility, visibility,
            value => { profile.visibility = value; }))),
        ];
      }

      cardControls() {
        const { profile } = this;
        const cards = profilePage(profile, this.editorTab).cards;
        const selected = profile.cards.findIndex(card => card.id === this.selected);
        return [
          this.compactWorkspace() ? m('.ExtProfile-groupHeading', [
            m('h2', '展柜'), this.addShowcaseButton(this.addPlacement === 'section' ? this.currentSection().id : undefined),
          ]) : null,
          this.compactWorkspace() && cards.length ? field('选择展柜', select(this.selected ?? '', { ...(selected < 0 ? { '': '选择展柜…' } : {}), ...Object.fromEntries(
            cards.map(card => [card.id, card.title || types[card.type].title])) }, id => this.selectCard(id || null))) : null,
          cards.length ? null : m('p.ExtProfile-muted', '添加展柜后即可编辑内容和外观。'),
          this.undo && profile.cards.length < 12 ? button('撤销移除', () => {
            profile.cards.splice(this.undo.index, 0, this.undo.card);
            this.editPage.layout = this.undo.layout;
            this.selected = this.undo.card.id;
            if (this.undo.picked) this.pickedPreview.set(this.selected, this.undo.picked);
            this.undo = null;
          }) : null,
          selected < 0 ? null : this.cardSettings(profile.cards[selected], selected),
        ];
      }

      ownerBoard(profile) {
        const used = {};
        const cards = profile.cards.map(card => {
          const version = this.styleVersions.get(card.styleVersionId);
          const style = version && compatible(card, version) ? version : null;
          if (style) used[style.id] = style;
          const definition = this.cardTemplate(card);
          const template = style?.showcaseTemplate ?? (definition?.availability === 'direct' ? definition : null);
          const options = style?.showcaseTemplate ? style.templateOptions
            : template ? Object.fromEntries(Object.entries(template.optionsSchema?.properties ?? {})
              .filter(([, property]) => 'default' in property).map(([key, property]) => [key, property.default])) : undefined;
          const state = template ? undefined : this.nativePreviewState(card);
          return { ...card, templateKey: template?.key ?? showcaseTemplates()[card.type].key,
            config: card.type === 'bio' ? bioConfig(card.config) : card.config,
            showcaseTemplate: template, templateOptions: options, appliedStyleId: style?.id,
            content: this.templateContent(card, definition),
            ...(card.type === 'custom' ? {} : { items: this.contentItems(card),
              nativePending: state === 'loading', nativeError: state === 'error' }) };
        });
        const previous = this.previewSheets;
        const ids = Object.keys(used);
        if (!previous || Object.keys(previous).length !== ids.length || !ids.every(id => previous[id] === used[id])) {
          this.previewSheets = used;
        }
        return { ...profile, cards, styles: this.previewSheets };
      }

      async loadActivity(route, visitor) {
        const tab = activityTabs[route];
        if (!tab || this.removed) return;
        const audience = visitor ? 'guest' : 'owner';
        const key = audience + ':' + tab;
        const cached = this.activityPreview.get(key);
        if (cached?.pending || cached?.expires > Date.now()) return;

        const list = { pending: true };
        this.activityPreview.set(key, list);
        try {
          const { data } = await api('profiles/me/preview-activity?' + new URLSearchParams({ tab, audience }));
          list.items = data.items;
          list.expires = Date.now() + activityCacheTime;
        } catch (error) {
          list.unavailable = error.response?.errors?.[0]?.code === 'profile_activity_unavailable';
        } finally {
          list.pending = false;
          if (!this.removed) m.redraw();
        }
      }

      activityBody(route, visitor) {
        const tab = activityTabs[route];
        const label = tab === 'posts' ? '帖子' : '讨论';
        const list = this.activityPreview.get((visitor ? 'guest:' : 'owner:') + tab);
        let status;
        let content;
        if (!list || list.pending) {
          status = '正在读取' + label + '。';
          content = m('.ExtProfile-activityState', { 'aria-hidden': 'true' }, m(LoadingIndicator));
        } else if (list.unavailable) {
          status = visitor ? '当前访客无法查看此栏目的内容。' : '此栏目的内容暂不可查看。';
        } else if (!list.items) {
          status = label + '加载失败。';
          content = m('.ExtProfile-activityState', [
            m('span', status),
            button('重试', ({ currentTarget }) => {
              currentTarget.closest('.ExtProfile-activity')?.focus({ preventScroll: true });
              this.loadActivity(route, visitor);
            }, { className: 'Button--link' }),
          ]);
        } else if (!list.items.length) {
          status = '暂无可显示的' + label + '。';
        } else {
          status = '已加载 ' + list.items.length + ' 条' + label + '。';
          content = m('ul.ExtProfile-activityList', { 'aria-label': label + '预览' }, list.items.map(item => {
            const context = tab === 'posts' ? (item.number === 1 ? '首帖' : '第 ' + item.number + ' 楼') : item.replyCount + ' 条回复';
            return m('li', { key: item.id }, [
              m(Avatar, { user: this.user, className: 'ExtProfile-activityAvatar' }),
              m('.ExtProfile-activityEntry', [
                m('h3', item.title),
                item.excerpt ? m('p', item.excerpt) : null,
                m('.ExtProfile-activityMeta', [
                  m('span', item.hidden ? '已隐藏' : context),
                  m('time', { datetime: item.createdAt }, activityDate.format(new Date(item.createdAt))),
                ]),
              ]),
            ]);
          }));
        }

        return m('section.ExtProfile-activity', { tabindex: -1, 'aria-label': label + '预览' }, [
          m('div', { role: 'status', className: content ? 'sr-only' : 'ExtProfile-activityState' }, status),
          content,
        ]);
      }

      previewBody(sample, visitor, route) {
        if (activityTabs[route]) return this.activityBody(route, visitor);
        const account = {
          'ext.wallet.profile': ['余额', '交易流水'],
          'ext.shop.backpack': ['我的物品', '订单'],
          'user.security': ['登录会话', '访问令牌'],
          settings: ['修改密码', '修改邮箱'],
        }[route];
        if (account) return m('.ExtProfile-previewSample.ExtProfile-settingsSample', [
          m('small.ExtProfile-muted', '布局示例'),
          account.map(label => m('div', m('strong', label))),
        ]);
        if (route !== 'user' && route !== tabRoute) return m('.ExtProfile-previewSample', [
          m('strong', '示例'), m('ul', [m('li', '示例条目'), m('li', '另一条示例')]),
        ]);
        if (sample === null) return m('p.ExtProfile-muted', this.profile.visibility === 'private'
          ? '主页设为仅本人可见。' : '当前论坛未向访客开放此主页。');
        return visitor ? board(sample, this.user, null, true, this.previewTheme)
          : board(this.ownerBoard(sample), this.user, this, false, this.previewTheme);
      }

      editor() {
        const { profile } = this;
        const busy = Boolean(this.busy);
        const savingStorage = this.storageWrites > 0;
        const visitor = this.guestProfile !== undefined;
        const dirty = this.dirty;
        const storagePending = this.storagePending.size > 0;
        const panel = this.panel;
        const sample = visitor ? this.guestProfile : profile;
        const previewPages = [homePage, ...pageChoices(sample, !visitor), ...assetChoices(!visitor)];
        const page = previewPages.find(item => activePage(item, this.previewRoute ?? 'user', this.previewTab)) ?? homePage;
        const { route, tabId } = page;
        const boardPage = route === 'user' || route === tabRoute;
        const showStageStatus = !visitor && (route === 'user' || tabId)
          && !profilePage(profile, tabId)?.cards.some(card => templateKey(card) === showcaseTemplates()[card.type].key && this.nativePreviewState(card));
        const status = { publish: '正在发布…', save: '正在保存…', guest: '正在加载访客预览…' }[this.busy]
          ?? (savingStorage ? '正在保存展柜数据…' : dirty ? '有未保存的修改' : storagePending ? '展柜数据待发布' : this.snapshot.publishedRevision === this.snapshot.revision
            ? '已发布 · ' + visibility[profile.visibility] : this.snapshot.revision ? '草稿待发布' : '尚未发布');
        return [m('header.ExtProfile-editorTop', { oncreate: ({ dom }) => {
          const page = dom.closest('.ExtProfile-editorPage');
          this.headerObserver = new ResizeObserver(() => page.style.setProperty('--ext-profile-editor-bar', dom.offsetHeight + 'px'));
          this.headerObserver.observe(dom);
        } }, [
          m('.ExtProfile-toolbar', [
            m('.ExtProfile-editorHeading', [m(LinkButton, {
              href: profileRoute('user', this.user), icon: 'fas fa-arrow-left', className: 'Button Button--link',
            }, '主页'), m('h1', '编辑个人主页')]),
            m('.ExtProfile-editorActions', [
              m('span.ExtProfile-editorStatus', { role: 'status' }, status),
              button(icon('history'), () => this.openHistory(), { className: 'Button--icon', title: '历史版本', 'aria-label': '历史版本', disabled: busy || savingStorage }),
              button('保存草稿', () => this.write(false), { disabled: busy || savingStorage || !dirty }),
              button('发布主页', () => this.write(true), { disabled: busy || savingStorage || (!dirty && !storagePending && this.snapshot.revision === this.snapshot.publishedRevision),
                className: 'Button--primary' }),
            ]),
          ]),
          visitor ? null : m('nav.ExtProfile-workspaceSwitch', { 'aria-label': '主页工作区' }, [
            button('预览', () => this.showPreview(), { 'aria-pressed': String(this.mobileView === 'preview'), disabled: busy }),
            button('设置', () => this.showSettings(), { 'aria-pressed': String(this.mobileView === 'settings'), disabled: busy }),
          ]),
        ]), m('fieldset.ExtProfile-edit', { disabled: busy }, m('.ExtProfile-workspace', {
          key: this.historyReload ?? 0, 'data-view': visitor ? 'guest' : this.mobileView,
        }, [
          m('section.ExtProfile-previewStage', { 'aria-label': visitor ? '访客预览' : '实时预览' }, [
            m('.ExtProfile-previewTools', [
              m('h2', visitor ? '访客预览' : '实时预览'),
              !visitor && boardPage && !this.arrangingLayout() ? this.addShowcaseButton() : null,
              visitor ? button('返回编辑', () => this.leaveGuestPreview()) : button('访客预览', () => this.previewGuest()),
              m('details.ExtProfile-previewOptions', {
                oncreate: ({ dom }) => {
                  this.previewOptions = dom;
                  this.dismissPreviewOptions = event => { if (!dom.contains(event.target)) dom.open = false; };
                },
                ontoggle: ({ currentTarget }) => {
                  if (currentTarget.open) document.addEventListener('pointerdown', this.dismissPreviewOptions, true);
                  else document.removeEventListener('pointerdown', this.dismissPreviewOptions, true);
                },
                onremove: () => document.removeEventListener('pointerdown', this.dismissPreviewOptions, true),
                onfocusout: event => {
                  if (event.relatedTarget && !event.currentTarget.contains(event.relatedTarget)) event.currentTarget.open = false;
                },
                onkeydown: event => {
                  if (event.key !== 'Escape' || !event.currentTarget.open || event.isComposing) return;
                  event.stopPropagation();
                  event.preventDefault();
                  this.closePreviewOptions();
                },
                onchange: () => this.closePreviewOptions(),
              }, [
                m('summary.Button.Button--icon', { title: '预览设置', 'aria-label': '预览设置' }, icon('sliders-h')), m('.ExtProfile-previewFields', [
                  field('预览配色', select(this.previewTheme, { forum: '跟随论坛', light: '白天', dark: '黑夜' }, v => { this.previewTheme = v; })),
                  field('预览宽度', select(this.previewWidth ?? 'auto', { auto: '自适应', narrow: '手机布局' }, v => { this.previewWidth = v; })),
                ]),
              ]),
            ]),
            showStageStatus && this.ownerPreviewError ? m('.ExtProfile-stageNotice', [m('span', '展柜内容加载失败。'),
              button('重试', () => this.loadOwnerPreview())]) : null,
            showStageStatus && this.ownerPreviewPending ? m('.ExtProfile-stageNotice', { role: 'status' }, '正在读取展柜内容…') : null,
            m('.ExtProfile-preview', { 'data-width': this.previewWidth,
              'data-theme': this.previewTheme === 'forum' ? undefined : this.previewTheme,
              onupdate: ({ dom }) => {
                if (this.focusPreviewCard) {
                  this.focusPreviewCard = false;
                  const card = dom.querySelector('.ExtProfile-card.is-selected');
                  card?.scrollIntoView({ block: 'start' });
                  card?.querySelector('.ExtProfile-cardTitle')?.focus({ preventScroll: true });
                }
              } }, profileFrame({ user: this.user, profile: sample, route, tabId, content: this.previewBody(profilePage(sample, tabId), visitor, route),
              cover: route === 'user' && sample ? profileCover(sample) : null, owner: !visitor,
              onCover: visitor ? undefined : () => this.showCoverSettings(), onNavigate: (value, tab) => this.selectPreviewPage(value, tab),
            })),
          ]),
          visitor ? null : m('aside.ExtProfile-inspector', { 'aria-label': '主页设置', tabindex: -1,
            oncreate: ({ dom }) => { this.inspectorElement = dom; this.focusAppearance(dom); },
            onupdate: ({ dom }) => {
              this.focusAppearance(dom);
              if (this.focusInspector) {
                this.focusInspector = false;
                dom.focus({ preventScroll: true });
              }
            } },
            [m('nav.ExtProfile-editorTabs', { 'aria-label': '主页设置功能' },
              [['layout', '布局'], ['appearance', '主页外观'], ['cards', '展柜']].filter(([key]) => boardPage || key !== 'cards').map(([key, label]) =>
                button(label, () => this.showPanel(key), { 'aria-pressed': String(panel === key), disabled: busy }))),
            panel === 'appearance' ? this.appearanceControls()
              : panel === 'cards' && boardPage ? this.cardControls() : this.layoutControls(boardPage, page.label)]),
        ]))];
      }

      focusAppearance(dom) {
        if (!this.focusCoverSettings) return;
        const control = dom.querySelector('.ExtProfile-coverSettings :is(select, .Button)');
        if (!control) return;
        this.focusCoverSettings = false;
        control.focus();
      }

      content() {
        if (this.editing && !this.owner) return m('p', '只有主页本人可以编辑。');
        if (this.loading) return m(LoadingIndicator);
        if (this.error) return m('.ExtProfile-tools', [m('span', { role: 'alert' }, this.error), this.missingTab
          ? m(LinkButton, { href: profileRoute('user', this.user) }, '返回主页') : button('重试', () => this.read())]);
        if (this.editing) return m('.ExtProfile', this.editor());
        if (this.profile === null) return m('p.ExtProfile-muted', '此主页当前不可见。');
        return m('.ExtProfile', [
          this.profile.tab ? m('h2.ExtProfile-tabTitle', this.profile.tab.title) : null,
          board(this.profile, this.user),
          this.reportMenu(),
        ]);
      }

      reportMenu() {
        const { reportVersion, tab, cards } = this.profile;
        if (!reportVersion || !window.extOperations) return null;
        const owner = this.user.id();
        const action = (title, type, id, version) => m(core('common/components/Button'), {
          onclick: () => window.extOperations.report(type, id, version),
        }, title);
        const choices = [action('举报主页', 'profile', owner, reportVersion)];
        if (tab) choices.push(action('举报当前栏目', 'tab', owner + ':' + tab.id, tab.reportVersion));
        const styles = new Set();
        for (const card of cards) {
          choices.push(action('展柜 · ' + card.title, 'card', owner + ':' + card.id, card.reportVersion));
          if (card.appliedStyleId && !styles.has(card.appliedStyleId)) {
            choices.push(action('样式 · ' + card.title, 'style', card.appliedStyleId, null));
            styles.add(card.appliedStyleId);
          }
        }
        return m(core('common/components/Dropdown'), { buttonClassName: 'Button Button--link', label: '举报',
          icon: 'far fa-flag', accessibleToggleLabel: '举报主页、栏目或展柜' }, choices);
      }
    }

    const native = app.routes.user;
    app.routes.user = { ...native, component: ProfilePage };
    app.routes['user.posts'] = { ...app.routes['user.posts'], path: '/u/:username/posts' };
    app.routes['ext.profile.edit'] = { ...native, path: '/u/:username/customize', component: ProfilePage };
    app.routes[tabRoute] = { path: '/u/:username/tabs/:tabId', component: ProfilePage };

    const optedOut = (route, user) => !managedRoutes.has(route) || (pagesByRoute.get(route)?.owner && !isOwner(user));
    const appearance = (page, user) => page instanceof ProfilePage && page.profile !== undefined
      ? page.profile : appearances.get(appearanceKey(user))?.profile;

    extend(UserPage.prototype, 'sidebarItems', function (items) {
      const user = this.user;
      const route = app.current.get('routeName');
      if (!user || optedOut(route, user) || !items.has('nav')) return;
      const profile = appearance(this, user);
      if (profile === null && !isOwner(user)) return;

      const nav = items.get('nav');
      if (!Array.isArray(nav.children)) return;
      const nativeItems = new Map(nav.children.map(child => [child.itemName, child]));
      const owner = isOwner(user);
      const choices = pageChoices(profile, owner).filter(page => page.tab || nativeItems.has(page.item));
      const pages = [homePage, ...navigationPages(profile, choices)];
      const assets = assetChoices(owner);
      const selected = [...pages, ...assets].find(page => activePage(page, route, this.tabId));
      const current = selected ?? choices.find(page => activePage(page, route, this.tabId)) ?? pagesByRoute.get(route);
      const pageLink = page => {
        const original = nativeItems.get(page.item) ?? m(LinkButton, {
          href: pageHref(page, user), icon: 'fas fa-' + page.icon,
        }, page === homePage && !selected ? '返回主页' : page.label);
        const active = selected === page;
        return { ...original, itemName: page.item, attrs: { ...original.attrs, active,
          'aria-current': active ? 'page' : undefined,
          ...(active && { href: m.route.get(), onclick: stayOnPage }),
        } };
      };
      const children = pages.map(pageLink);
      for (const [name, item] of nativeItems) {
        if (!systemItemNames.has(name) && !['separator', 'security-separator'].includes(name)
          || name === 'security' && !owner && app.forum.attribute('canModerateAccessTokens')) children.push(item);
      }
      children.push(...assets.map(pageLink));
      items.setContent('nav', { ...nav, children, attrs: { ...nav.attrs, defaultLabel: current?.label ?? '个人资料栏目',
        accessibleToggleLabel: '个人资料栏目' } });
    });

    flarum.reg.onLoad('core', 'forum/components/SettingsPage', module => {
      extend((module.default ?? module).prototype, 'accountItems', function (items) {
        const page = pagesByRoute.get('user.security');
        if (!this.user || !app.routes[page.route]) return;
        items.add('ext-account-security', m(LinkButton, {
          className: 'Button', icon: 'fas fa-' + page.icon, href: pageHref(page, this.user),
        }, page.label), 80);
      });
    });

    extend(UserPage.prototype, 'show', function (_, user) {
      const route = app.current.get('routeName');
      if (!user || this instanceof ProfilePage || optedOut(route, user)) return;
      const key = appearanceKey(user);
      const cached = appearances.get(key);
      if (cached?.pending || cached?.expires > Date.now()) return;
      const pending = { pending: true, profile: cached?.profile };
      if (appearances.size >= 16 && !cached) appearances.delete(appearances.keys().next().value);
      appearances.set(key, pending);
      api('profiles/' + user.id() + '/appearance').then(({ data }) => {
        if (appearances.get(key) === pending) rememberAppearance(key, data);
      }).catch(() => {
        if (appearances.get(key) === pending) appearances.set(key, { profile: pending.profile, expires: Date.now() + 5_000 });
      }).finally(() => m.redraw());
    });

    override(UserPage.prototype, 'hero', function (original) {
      const user = this.user;
      const route = app.current.get('routeName');
      if (!user || optedOut(route, user)) return original();
      const owner = isOwner(user);
      const profile = appearance(this, user);
      if (profile === null && !owner) return original();
      const compact = route !== 'user' && route !== tabRoute;
      const actions = owner ? heroActions(user, route, this.tabId) : null;
      if (profile?.frame?.kind === 'showcase') {
        const cover = route === 'user' && profileCover(profile);
        return m('.container.ExtProfileShell.ExtProfileShowcaseHeader', { 'data-compact': compact ? '' : undefined }, [
          cover || null,
          m('.ExtProfileShell-identity', [m(ProfileIdentity, { user, owner,
            editable: user.canEdit() || user.canEditAvatar(), controlsButtonClassName: 'Button' }),
            actions,
          ]),
        ]);
      }

      return nativeHero({ user, profile, compact, owner, actions });
    });
    override(UserPage.prototype, 'view', function (original, vnode) {
      const route = app.current.get('routeName');
      const user = this.user;
      if (!user || optedOut(route, user)) return original(vnode);
      const profile = appearance(this, user);

      return m('.ExtProfileNative.ExtProfileTheme', { ...shellAttrs(profile), 'data-frame': profile?.frame?.kind ?? 'flarum' }, original(vnode));
    });
  });
})();
