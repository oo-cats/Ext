(() => {
  'use strict';

  const registry = flarum.reg;
  const { api } = window.ExtCommunity;
  const editors = new WeakMap();
  const tagSignature = fields => [...new Set((fields.tags ?? []).map(tag => String(tag.id())))].sort().join(',');

  window.ExtPostTemplates = {
    load: loadTemplate,
    touch(composer) {
      const state = editors.get(composer.fields);
      if (state && !state.applying) state.touched = true;
    },
    touched: composer => !!editors.get(composer.fields)?.touched,
    baseline: composer => editors.get(composer.fields)?.baseline,
    digest: composer => editors.get(composer.fields)?.digest,
    restore(composer, digest) {
      const state = editors.get(composer.fields);
      if (!state) return;
      state.touched = true;
      if (digest !== undefined) state.digest = digest;
    },
  };

  async function loadTemplate(composer) {
    const fields = composer.fields;
    const state = editors.get(fields);
    const user = app.session.user;
    if (!state || !user || state.touched || fields.extWikiProposal) return;
    const types = window.ExtDocumentTypes;
    const current = () => editors.get(fields) === state && composer.fields === fields && !state.touched
      && app.session.user === user && !fields.extWikiProposal && !composer.editor?.composing
      && !window.ExtImagePaste?.pending(composer);
    let context = types.contextFor(composer);
    if (context.status === 'loading') {
      if (!await types.whenReady() || !current()) return;
      context = types.contextFor(composer);
    }
    if (context.status !== 'ready' || context.action !== 'discussion') return;
    const { selection } = context;
    const signature = tagSignature(fields);
    const key = selection + ':' + signature;
    if (state.key === key) return state.pending;
    if (!current() || fields.content() !== state.baseline) return;
    state.key = key;
    const request = ++state.request;
    const valid = () => {
      if (!current() || state.request !== request || tagSignature(fields) !== signature) return false;
      const now = types.contextFor(composer);
      return now.status === 'ready' && now.selection === selection && fields.content() === state.baseline;
    };

    state.pending = (async () => {
      try {
        const { data } = await api('/post-templates?tagIds=' + encodeURIComponent(signature), 'GET', undefined, {
          showError: () => false,
        });
        if (!valid()) return;
        if (data.selection !== selection) {
          types.reload();
          return;
        }
        if (typeof data.source !== 'string') return;
        const source = data.source.replace(/\r\n?/g, '\n');
        await composer.editorReady();
        if (!valid() || !composer.editor) return;

        const focus = document.activeElement;
        const previous = state.baseline;
        state.applying = true;
        try {
          if (previous !== source) composer.editor.insertBetween(0, previous.length, source, false);
          state.baseline = source;
          state.digest = source ? data.templateDigest ?? '0'.repeat(64) : null;
          window.ExtDrafts?.templateBaseline(composer, previous, source);
        } finally {
          state.applying = false;
          if (focus?.isConnected && focus !== document.body && focus !== document.activeElement) {
            focus.focus({ preventScroll: true });
          }
        }
        m.redraw();
      } catch (error) {
        if (!valid()) return;
        const code = error?.response?.errors?.[0]?.code;
        if (['conflicting_type_tags', 'document_creation_paused', 'document_type_unavailable'].includes(code)) types.reload();
        else app.alerts.show({ type: 'warning' }, '未能读取新帖模板。可以继续撰写正文。');
      }
    })();
    return state.pending;
  }

  app.initializers.add('local-ext-post-templates', () => {
    const { extend, override } = registry.get('core', 'common/extend');
    registry.onLoad('core', 'forum/components/DiscussionComposer', module => {
      const prototype = (module.default ?? module).prototype;
      extend(prototype, 'oninit', function () {
        const fields = this.extTemplateFields = this.composer.fields;
        const baseline = fields.content();
        const digest = baseline && !this.attrs.extWikiProposal ? '0'.repeat(64) : null;
        editors.set(fields, { baseline, digest, touched: !!baseline || !!this.attrs.extDraftId || !!this.attrs.extWikiProposal, request: 0 });
      });
      extend(prototype, 'oncreate', function () { loadTemplate(this.composer); });
      extend(prototype, 'onupdate', function () { loadTemplate(this.composer); });
      extend(prototype, 'onremove', function () {
        if (this.extTemplateFields) editors.delete(this.extTemplateFields);
      });
      override(prototype, 'hasChanges', function (original) {
        const fields = this.composer.fields;
        const state = editors.get(fields);
        return state && !state.touched && fields.content() === state.baseline ? this.title() : original();
      });
    });
    registry.onLoad('core', 'common/components/TextEditor', module => {
      extend((module.default ?? module).prototype, 'buildEditorParams', function (params) {
        const state = this.attrs.composer && editors.get(this.attrs.composer.fields);
        if (!state || this.kernel) return;
        const oninput = params.oninput;
        params.oninput = value => {
          if (!state.applying) state.touched = true;
          oninput(value);
        };
      });
    });
  });
})();

module.exports = {};
