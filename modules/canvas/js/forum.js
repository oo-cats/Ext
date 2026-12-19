(() => {
  'use strict';

  app.initializers.add('local-ext-canvas', () => {
    const Page = flarum.reg.get('core', 'common/components/Page');
    const { lazyComponent, loadModule } = window.ExtCommunity;
    const Editor = lazyComponent('画板编辑器', async () => {
      const [{ default: create }, { default: DraftSaver }] = await Promise.all([
        'canvas-editor.js', 'draft-saver.js', 'brush.js', 'interaction.js',
      ].map(name => loadModule(name, 'forum')));

      return create(DraftSaver, window.ExtCanvasBrush.drawStroke);
    });

    class CanvasPage extends Page {
      oninit(vnode) {
        super.oninit(vnode);
        app.setTitle('画板');
      }

      view() { return m(Editor); }
    }

    app.routes['ext.canvas.edit'] = { path: '/canvas/edit', component: CanvasPage };
  });
})();
