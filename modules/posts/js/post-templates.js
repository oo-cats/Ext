(() => {
  'use strict';

  const registry = flarum.reg;
  const { api } = window.ExtCommunity;
  const editors = new WeakMap();
  const tagSignature = fields => [...new Set((fields.tags ?? []).map(tag => String(tag.id())))].sort().join(',');

  window.ExtPostTemplates = {
    load: loadTemplate,
    baseline: composer => editors.get(composer.fields)?.baseline,
    restore(composer) {
      const state = editors.get(composer.fields);
      if (state) state.touched = true;
    },
  };

  function loadTemplate(composer) {
    const fields = composer.fields;
    const state = editors.get(fields);
    if (!state || state.touched || fields.content() !== state.baseline || !app.session.user) return;
    const signature = tagSignature(fields);
    if (state.signature === signature) return state.pending;
    state.signature = signature;
    const version = ++state.request;
    const current = () => editors.get(fields) === state && fields === composer.fields && !state.touched
      && state.request === version && tagSignature(fields) === signature && fields.content() === state.baseline;

    state.pending = (async () => {
      try {
        const { data } = await api('/post-templates?tagIds=' + encodeURIComponent(signature));
        const source = typeof data.source === 'string' ? data.source.replace(/\r\n?/g, '\n') : null;
        if (!current() || source === null || source === state.baseline) return;
        await composer.editorReady();
        if (!current() || !composer.editor) return;

        const focus = document.activeElement;
        const previous = state.baseline;
        state.baseline = source;
        state.applying = true;
        try {
          composer.editor.insertBetween(0, previous.length, state.baseline, false);
        } finally {
          state.applying = false;
          if (focus?.isConnected && focus !== document.body && focus !== document.activeElement) {
            focus.focus({ preventScroll: true });
          }
        }
        m.redraw();
      } catch {
        // Post type conflicts are displayed by the existing tag resolver.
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
        editors.set(fields, { baseline, touched: !!baseline || !!this.attrs.extDraftId, request: 0 });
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
        if (!state) return;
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
