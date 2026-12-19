(() => {
  'use strict';

  const core = name => flarum.reg.get('core', name);
  const hook = (component, fn) => flarum.reg.onLoad('core', 'forum/components/' + component,
    module => fn((module.default ?? module).prototype));

  app.initializers.add('local-ext-appearance', () => app.beforeMount(() => {
    const { extend } = core('common/extend');
    const LinkButton = core('common/components/LinkButton');
    const Switch = core('common/components/Switch');
    const storageKey = 'ext.appearance:' + app.forum.attribute('basePath');
    let plain = false;
    let compact = false;

    function apply() {
      document.body.classList.toggle('ExtSummer-plain', plain);
      document.body.classList.toggle('ExtSummer-compact', compact);
    }

    function save() {
      apply();
      try {
        localStorage.setItem(storageKey, JSON.stringify({ plain, compact }));
      } catch {
        app.alerts.show({ type: 'warning' }, '浏览器未允许保存外观，本次选择仅在当前页面有效。');
      }
    }

    try {
      const stored = JSON.parse(localStorage.getItem(storageKey));
      plain = stored?.plain === true;
      compact = stored?.compact === true;
    } catch { /* Use the site defaults when browser storage is unavailable. */ }
    document.body.classList.add('ExtSummer');
    apply();

    class Appearance extends core('common/components/Modal') {
      className() { return 'ExtSummer-settings Modal--small'; }
      title() { return '站点外观'; }
      content() {
        return m('.Modal-body', [
          m('fieldset', [
            m('legend', '页面背景'),
            m('.ExtSummer-swatches', ['插画', '素色'].map((name, index) =>
              m('button[type=button]', {
                'aria-pressed': String(plain === Boolean(index)),
                onclick: () => { plain = Boolean(index); save(); },
              }, [m('span', { 'aria-hidden': true }), name]))),
          ]),
          this.attrs.switcher && m('.ExtSummer-scheme', ['显示模式', m(this.attrs.switcher)]),
          m(Switch, { state: compact, onchange: value => { compact = value; save(); } }, '紧凑讨论列表'),
          m('button.Button.Button--primary.Button--block[type=button]', { onclick: () => this.hide() }, '完成'),
        ]);
      }
    }

    // Flarum mounts the last route matching defaultRoute at /. Keep /all as
    // the native index for filters and give the home page its own route key.
    if (app.forum.attribute('defaultRoute') === '/all') app.routes['ext.home'] = { ...app.routes.index };

    const home = (app.forum.attribute('basePath') || '') + '/';
    hook('HeaderPrimary', proto => extend(proto, 'items', items => {
      const tab = (name, label, href, priority, active) => items.add(name,
        m(LinkButton, { className: 'Button Button--link', href, active }, label), priority);
      tab('ext-home', '首页', home, 10);
      tab('ext-discussions', '讨论', app.route('index'), 9);
      const reading = ['ext.wiki.publications', 'ext.wiki.edition', 'ext.wiki.edition.page'].includes(app.current.get('routeName'));
      tab('ext-books', '刊物', app.route('ext.wiki.publications'), 5.5, reading || undefined);
    }));

    hook('HeaderSecondary', proto => extend(proto, 'items', items => {
      // Let the native switcher own account preferences, automatic mode and contrast options.
      const switcher = items.has('themeSwitcher') ? items.get('themeSwitcher').tag : null;
      if (switcher) items.remove('themeSwitcher');
      items.add('ext-appearance', m(core('common/components/Button'), {
        className: 'Button Button--link ExtSummer-open', icon: 'fas fa-palette',
        title: '站点外观', 'aria-label': '站点外观',
        onclick: () => { app.drawer.hide(); app.modal.show(Appearance, { switcher }); },
      }, '站点外观'), 12);
    }));

    hook('IndexPage', proto => {
      extend(proto, 'contentItems', function (items) {
        const route = this.attrs.routeName;
        if (route !== 'ext.home' && route !== 'index') return;
        const link = (label, href) => m(LinkButton, { href, className: 'Button Button--link',
          'aria-current': href === location.pathname ? 'page' : undefined }, label);
        items.add('ext-navigation', m('nav.ExtSummer-tabs', { 'aria-label': '快捷导航' }, [
          link('首页', home), link('讨论', app.route('index')),
          app.forum.attribute('extWikiDirectory') && link('Wiki', app.route('ext.wiki')),
          link('刊物', app.route('ext.wiki.publications')),
        ]), 110);
      });
      extend(proto, 'view', function (vnode) {
        if (this.attrs.routeName === 'index' && !m.route.param('q')) vnode.attrs.className += ' ExtSummerAll';
      });
      extend(proto, 'actionItems', items => {
        const text = compact ? '舒展列表' : '紧凑列表';
        items.add('ext-density', m('button.Button.Button--icon[type=button]', {
          title: text, 'aria-label': text, onclick: () => { compact = !compact; save(); },
        }, m('i.fas[aria-hidden=true]', { className: compact ? 'fa-expand-alt' : 'fa-compress-alt' })), 1);
      });
    });
  }), -20);
})();
module.exports = {};
