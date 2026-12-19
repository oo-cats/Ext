(() => {
  'use strict';

  const session = window.frameElement?.extTemplate;
  if (!session) return;

  const reg = flarum.reg;
  const core = name => reg.get('core', name);
  document.documentElement.classList.add('ExtTemplateHost');

  async function open() {
    if (!app.session.user || app.session.user.id() !== session.actor) return session.failed();
    const composer = app.composer;
    const [{ default: ComposerBody }] = await Promise.all([
      reg.asyncModuleImport('flarum/forum/components/ComposerBody'),
      reg.asyncModuleImport('flarum/forum/components/ComposerPostPreview'),
      app.tagList?.load(['parent']),
    ]);
    if (!window.frameElement) return;
    const tags = session.tagIds.map(id => app.store.getById('tags', id)).filter(Boolean);
    const tagsLabel = reg.get('flarum-tags', 'common/helpers/tagsLabel');

    // Reuse the forum editor without installing DiscussionComposer's publishing hooks.
    class TemplateComposer extends ComposerBody {
      static focusOnSelector = () => '.TextEditor-editor';

      headerItems() {
        const items = super.headerItems();
        items.add('title', m('h3', '编辑模板'), 100);
        const action = (label, icon, onclick) => m('button.Button.Button--icon.Button--link[type=button]', {
          title: label, 'aria-label': label, disabled: this.loading, onclick,
        }, m('i.fas[aria-hidden=true]', { className: 'fa-' + icon }));
        const source = composer.fields.content();
        const notice = window.ExtAttachmentEditor?.templateNotice;
        items.add('template', m('.ExtTemplate-context', [
          m('span.ExtTemplate-tags', { title: tags.map(tag => tag.name()).join('、') },
            tags.length ? tagsLabel(tags) : '普通讨论默认'),
          notice && /(?:attachment:|\[\[music:track:)[a-f0-9]{32}/.test(source) &&
            m('i.fas.fa-paperclip[role=img]', { title: notice, 'aria-label': notice }),
          session.example && !source && m('button.Button.Button--link[type=button]', {
            disabled: this.loading, onclick: () => {
              if (!composer.fields.content()) composer.editor.insertBetween(0, 0, session.example);
            },
          }, '填入示例'),
          session.options && action('悬赏上限', 'coins', session.options),
          session.history && action('历史版本', 'history', session.history),
          session.canDelete && action('删除模板', 'trash-alt', () => {
            if (window.confirm('删除这份新帖模板？')) this.save(null);
          }),
        ]));
        return items;
      }

      hasChanges() {
        return composer.fields.content() !== session.initial || session.changed();
      }

      jumpToPreview() {
        window.ExtCommunity.previewPost(composer);
      }

      onsubmit() {
        return this.save(composer.fields.content());
      }

      async save(source) {
        if (this.loading) return;
        this.loading = composer.extTemplateSaving = true;
        m.redraw();
        try {
          await session.save(source);
        } finally {
          composer.extTemplateSaving = false;
          this.loaded();
        }
      }
    }

    composer.extTemplateType = session.type;
    composer.extTemplateTagIds = session.tagIds;
    composer.fields.tags = tags;
    composer.fields.title = core('common/utils/Stream')('');
    composer.hide = session.close;
    // On phones only the back control is visible. Use the actual close button there.
    reg.onLoad('core', 'forum/components/Composer', module => {
      const { extend } = core('common/extend');
      extend((module.default ?? module).prototype, 'controlItems', function (items) {
        if (!items.has('minimize') || !items.has('close')) return;
        items.get('minimize').attrs.itemClassName = '';
        items.get('close').attrs.itemClassName = 'App-backControl';
      });
    });
    await composer.load(TemplateComposer, {
      className: 'ComposerBody--discussion ExtWiki-composer ExtTemplate-composer',
      user: app.session.user, originalContent: session.initial, submitLabel: '保存模板',
      placeholder: session.type.editorKey === 'wiki' ? '输入正文，点「＋」插入链接或组件' : '输入新帖的初始正文',
      confirmExit: '放弃本次模板编辑？',
    });
    await composer.show();
    await composer.editorReady();
    composer.editor.el?.setAttribute('aria-label', '模板正文');
    session.ready(composer);
  }

  app.initializers.add('local-ext-template-composer', () => {
    class TemplatePage extends core('common/components/Page') {
      oncreate(vnode) {
        super.oncreate(vnode);
        open().catch(session.failed);
      }
      view() { return m('div'); }
    }
    app.routes['ext.post-templates.editor'] = { path: '/post-templates/editor', component: TemplatePage };
    // Following a preview link in this frame would replace the editor.
    document.addEventListener('click', event => {
      const link = event.target.closest('.Post-body a[href]');
      if (link && !link.getAttribute('href').startsWith('#')) {
        event.preventDefault();
        event.stopPropagation();
      }
    }, true);
  });
})();

module.exports = {};
