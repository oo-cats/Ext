(() => {
  'use strict';

  const core = path => flarum.reg.get('core', path);
  const icon = name => m('i.fas', { className: 'fa-' + name, 'aria-hidden': 'true' });
  const select = (value, choices, onchange, disabled = false) => m('select.FormControl', { value, disabled, onchange: e => onchange(e.target.value) },
    choices.map(([key, text]) => m('option', { value: key }, text)));
  const field = (label, child) => m('label.ExtProfile-field', [m('span', label), child]);
  const POST_THEME = 'post.theme';
  const STYLE_PAGE_PATH = '/styles/edit';
  const headSamples = new Set(['music.playlist', 'bounty.question']);
  const postExamples = [['layout', '正文排版'], ['branch', '楼层与回复'], ['cards', '业务卡片']];
  const templates = () => Object.values(app.forum.attribute('extShowcaseTemplates')).filter(item => item.key !== 'custom.shell');
  const themes = [['forum', '跟随论坛'], ['light', '白天'], ['dark', '黑夜']];
  const homePalettes = [['', '款式原色'], ['forum', '论坛色'], ['forest', '松林'], ['ocean', '海蓝'], ['sakura', '樱色'], ['amber', '琥珀']];
  const themeSelect = (theme, change) => field('预览模式', select(theme, themes, change));
  const mode = theme => theme === 'forum' ? (document.documentElement.dataset.theme?.startsWith('dark') ? 'dark' : 'light') : theme;
  const frameTarget = target => target === 'showcase.frame';
  function postSample(style, theme, example) {
    const part = name => ({ 'data-style-part': name });
    const selectedTheme = theme === 'forum' ? undefined : theme;
    const demoLink = { href: '#', onclick: event => event.preventDefault() };
    const contents = {
      layout: [
        m('h2', part('markdown.heading'), '城里的旧唱片店'),
        m('p', ['在这里写下旅途中的见闻，或分享一段', m('a', { ...demoLink, ...part('markdown.link') }, '音乐'), '。']),
        m('blockquote', part('markdown.quote'), '那天我们沿着河走了很远。'),
        m('p', ['在段落里穿插 ', m('code', part('markdown.inline-code'), 'Markdown'), '。']),
        m('pre', part('markdown.code'), m('code', 'print("hello, forum")')),
        m('table', part('markdown.table'), [
          m('thead', m('tr', [m('th', part('markdown.table-header'), '地点'), m('th', '时间')])),
          m('tbody', m('tr', [m('td', '唱片店'), m('td', '周日 下午')]))
        ]),
        m('details', { ...part('markdown.details'), open: true }, [m('summary', '店里最受欢迎的唱片'), m('p', '夜色和路灯')]),
        m('nav.ExtPosts-toc', part('markdown.toc'), [m('strong', '目录'), m('ol', m('li', m('a', demoLink, '城里的旧唱片店')))]),
      ],
      branch: [m('p', '如果你也去过这家店，欢迎在回复里分享你的发现。')],
      cards: [
        m('a.ExtWiki-card', { ...demoLink, ...part('wiki.card') }, m('.ExtWiki-cardBody', [m('strong', '周末地图'), m('p', '条目 · 城市记忆')])),
        m('.ExtMusic-ref', { ...part('music.track'), 'data-kind': 'track' }, [m('strong', '夜色和路灯'), m('p', '单曲')]),
        m('.ExtMusic-ref', { ...part('music.playlist'), 'data-kind': 'playlist' }, [m('strong', '城市的声音'), m('p', '歌单 · 3 首')]),
        m('.ExtBounty-card', part('bounty.card'), [m('strong', '寻找最早的唱片店'), m('p', '悬赏 · 20')]),
        m('.ExtCanvas-archiveEmbed', part('canvas.archive'), '画板归档 · 傍晚的街景'),
        m('figure', [
          m('img.ExtStyle-exampleImage', { ...part('attachment.image'), alt: '附件图片示例',
            src: 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7' }),
          m('figcaption', '唱片店的橱窗')
        ]),
        m('a.ExtAttachments-postDocument', { ...demoLink, ...part('attachment.document') }, '唱片清单.pdf'),
      ],
    };
    const samplePost = (content, themed = true) => m('article.Post.CommentPost', {
      ...part('post.frame'), 'data-ext-post-theme': themed ? style.id : undefined, 'data-ext-post-theme-mode': selectedTheme,
    }, m('.Post-container', [
      m('.Post-side', m('span.Avatar.ExtStyle-sampleAvatar', { 'aria-hidden': 'true' }, themed ? '发' : '回')),
      m('.Post-main', [
        m('header.Post-header', part('post.author'), m('strong', themed ? '发帖作者' : '回复作者')),
        m('.Post-body', part('post.body'), content),
        m('aside.Post-actions', [m('button.Button.Button--icon.ExtPosts-actionIcon', { type: 'button', title: '评分', 'aria-label': '评分',
          ...part('post.action') }, icon('star')),
          m('button.Button.Button--icon.ExtPosts-actionIcon.ExtPosts-tipButton', { type: 'button', title: '打赏', 'aria-label': '打赏',
            ...part('post.action') }, icon('coins'))]),
        m('footer.Post-footer', part('post.footer'), '今天'),
      ]),
    ]));
    return m('.ExtStyle-postSample', { 'data-theme': selectedTheme }, [
      style.css ? m('style', style.css) : null,
      samplePost(contents[example] ?? contents.layout),
      example === 'branch' ? [
        m('.ExtReply-actions', { ...part('reply.branch'), 'data-ext-reply-theme': style.id, 'data-ext-post-theme-mode': selectedTheme },
          m('button.Button', { ...part('reply.toggle'), type: 'button' }, '收起回复')),
        m('.ExtReply-item', samplePost(m('p', '子楼按自己作者的主题显示。'), false)),
      ] : null,
    ]);
  }

  const sample = (style, theme, template, homePalette) => style.targetKey === POST_THEME
    ? (style.targetVersion === 2 ? window.ExtPostThemeSample(style, theme, template) : postSample(style, theme, template))
    : window.ExtShowcases.sample(style, theme, template, homePalette);

  const PreviewSample = {
    onbeforeupdate({ attrs }, previous) {
      return Boolean(attrs.style?.showcaseTemplate?.assetUrl)
        || ['style', 'theme', 'forumMode', 'template', 'homePalette', 'comparing'].some(key => attrs[key] !== previous.attrs[key]);
    },
    view({ attrs: { style, theme, template, homePalette, comparing } }) {
      return sample(comparing ? { ...style, css: null, id: null, layers: [] } : style, theme, template, homePalette);
    },
  };

  window.ExtStylePreviewContent = {
    oninit({ state }) { state.theme = 'forum'; state.homePalette = ''; },
    view({ state, attrs: { style } }) {
      const { theme, template, homePalette, comparing } = state;
      const postTheme = style.targetKey === POST_THEME;
      const withTypeSample = headSamples.has(style.variant);
      const examples = withTypeSample ? [['head', '类型首帖'], ...postExamples] : postExamples;
      const example = examples.some(([key]) => key === template) ? template : examples[0][0];
      const currentTheme = themeSelect(theme, value => { state.theme = value; });
      return m('.ExtStyle-previewContent.ExtStyle-setup', [
        postTheme ? m('.ExtStyle-previewControls', [
          m('.ExtStyle-previewOptions', [
            currentTheme,
            field('样例', select(example, examples, value => { state.template = value; })),
          ]),
          m('button.Button.ExtStyle-compare[type=button]', {
            'aria-pressed': String(!!comparing), onclick: () => { state.comparing = !comparing; },
          }, '对比站点外观'),
        ]) : currentTheme,
        window.ExtShowcases.canFollowHome(style) ? field('搭配主页', select(homePalette, homePalettes,
          value => { state.homePalette = value; })) : null,
        frameTarget(style.targetKey) ? field('样例模板', select(template ?? 'wiki.covers', templates().map(item => [item.key, item.name]),
          value => { state.template = value; })) : null,
        m(PreviewSample, { style, theme, forumMode: theme === 'forum' ? mode(theme) : undefined,
          template: postTheme ? example : template, homePalette, comparing }),
      ]);
    },
  };

  async function loadEditor() {
    const { loadModule } = window.ExtCommunity;
    const [module, styles, source, { ThemeEditor }] = await Promise.all([
      loadModule('style-canvas.js'), loadModule('grapes-css.js'), loadModule('theme-source.js'),
      loadModule('theme-editor.js'), loadModule('grapes.min.js'),
    ]);
    if (!window.grapesjs) throw new Error('GrapesJS failed to initialize');
    return {
      ThemeEditor, source,
      createCanvas: (canvas, inspector, options) =>
        module.createStyleCanvas(window.grapesjs, canvas, inspector, { ...options, grapesCss: styles.default }),
    };
  }

  app.initializers.add('local-ext-showcase-styles', () => {
    const Modal = core('common/components/Modal');

    class Preview extends Modal {
      title() { return this.attrs.style.name; }
      className() { return 'ExtStyle-previewModal'; }
      async equip() {
        if (this.equipping || this.equipped) return;
        this.equipping = true;
        const modal = app.modal.modal;
        try {
          await this.attrs.onEquip();
          this.equipped = true;
          if (app.modal.modal === modal) this.hide();
        } catch {
          // The equipment request reports the error in the site's alerts.
        } finally {
          this.equipping = false;
          m.redraw();
        }
      }
      content() {
        const { style, onEquip } = this.attrs;
        const label = style.targetLabel ?? (style.targetKey === POST_THEME ? '帖子主题' : '展柜样式');
        const period = typeof style.days === 'number' ? ' · ' + (style.days ? style.days + ' 天' : '永久') : '';
        return m('.Modal-body.ExtStyle-setup', [
          m('.ExtStyle-previewActions', [
            m('p', label + period),
            onEquip && !this.equipped ? m('button.Button.Button--primary.ExtStyle-equip[type=button]', {
              'aria-disabled': String(!!this.equipping), onclick: () => this.equip(),
            }, this.equipping ? '正在装备…' : '确认装备') : null,
          ]),
          m(window.ExtStylePreviewContent, { style }),
        ]);
      }
    }
    window.ExtStylePreview = (style, { onEquip } = {}) => app.modal.show(Preview, { style, onEquip });

    const Studio = window.ExtCommunity.lazyComponent('样式设计器', async () => {
      if (app.forum.attribute('extCanDesignStyles')) loadEditor().catch(() => {});
      const { default: create } = await window.ExtCommunity.loadModule('style-studio.js');
      return create({
        POST_THEME, STYLE_PAGE_PATH, headSamples, postExamples, templates, homePalettes,
        field, select, icon, themes, themeSelect, mode, frameTarget, sample, loadEditor,
      });
    });

    class ProductStudio extends Modal {
      static isDismissibleViaCloseButton = false;
      static isDismissibleViaEscKey = false;
      static isDismissibleViaBackdropClick = false;
      oninit(vnode) {
        super.oninit(vnode);
        this.dialog = app.modal.modal;
      }
      title() { return this.attrs.targetKey === POST_THEME ? '编辑帖子主题' : '编辑展柜样式'; }
      className() { return 'ExtStyle-productStudio'; }
      inner() { return this.content(); }
      content() {
        const { targetKey, targetVersion, name, designId, recoveryKey, onSave, onPublish } = this.attrs;
        return m(Studio, {
          targetKey, targetVersion, name, designId, recoveryKey, onSave, onReturn: () => this.hide(), onReady: studio => { this.studio = studio; },
          onSavedReturn: () => this.closeStudio(),
          onPublish: result => { onPublish(result); this.closeStudio(); },
        });
      }
      hide() {
        if (!this.studio?.busy && (!this.studio || this.studio.confirmSwitch())) this.closeStudio();
      }
      closeStudio() {
        if (app.modal.modal === this.dialog) app.modal.close();
      }
      onbeforeremove(vnode) {
        vnode.dom.classList.remove('in');
        return super.onbeforeremove(vnode);
      }
    }
    window.ExtStyleWorkbench = ({ opener, ...options }) => {
      opener?.focus({ preventScroll: true });
      return app.modal.show(ProductStudio, options);
    };

    if (!app.routes.user) return;
    const Page = core('common/components/Page');
    class StudioPage extends Page {
      view() {
        const id = m.route.param('designId');
        return m(Studio, { designId: typeof id === 'string' && /^[1-9][0-9]{0,18}$/.test(id) ? id : undefined });
      }
    }
    app.routes['ext.styles.edit'] = { path: STYLE_PAGE_PATH, component: StudioPage };
  });
})();
