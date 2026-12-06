app.initializers.add('local-ext-style-permissions', () => {
  app.registry.registerPermission({ icon: 'fas fa-palette', label: '设计和发布展柜样式与帖子主题', permission: 'local-ext.styles.design' }, 'moderate');
});
