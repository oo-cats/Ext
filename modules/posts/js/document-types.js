(() => {
  'use strict';

  const { api } = window.ExtCommunity;
  let directory;
  let pending;
  const discussions = new WeakSet();
  const values = new WeakMap();

  function resolve(rules, tags, types) {
    const selected = new Set(tags);
    const matches = rules.filter(rule => rule.enabled && rule.tagIds.length && rule.tagIds.every(id => selected.has(id)));
    const rootTypes = new Set(types.filter(type => type.rootTag).map(type => type.typeKey));
    const roots = [...new Set(matches.filter(rule => rootTypes.has(rule.typeKey)).map(rule => rule.typeKey))];
    if (roots.length === 1) return { type: findType(types, roots[0]), conflicts: [] };
    if (roots.length > 1) return { type: null, conflicts: roots };
    matches.sort((left, right) => right.tagIds.length - left.tagIds.length);
    const maximal = [];
    for (const rule of matches) {
      if (!maximal.some(other => other.tagIds.length > rule.tagIds.length && rule.tagIds.every(id => other.tagIds.includes(id)))) {
        maximal.push(rule);
      }
    }
    const keys = [...new Set(maximal.map(rule => rule.typeKey))];
    if (keys.length !== 1) return { type: null, conflicts: keys };
    const type = findType(types, keys[0]);
    return { type, conflicts: [], missing: !type };
  }

  function findType(types, key, version) {
    let latest = null;
    for (const type of types) {
      if (type.typeKey !== key) continue;
      if (type.typeVersion === version) return type;
      if (version === undefined && (!latest || type.typeVersion > latest.typeVersion)) latest = type;
    }
    return latest;
  }

  const selection = type => type ? type.typeKey + '@' + type.typeVersion : 'discussion';

  function load() {
    if (pending) return pending;
    pending = api('/document-types').then(({ data }) => { directory = data; return data; })
      .catch(() => null).finally(() => { pending = null; m.redraw(); });
    return pending;
  }

  function inferred(composer) {
    if (!directory) return { type: null, conflicts: [] };
    const tags = (composer.fields.tags ?? []).map(tag => tag.id());
    return resolve(directory.rules, tags, directory.types);
  }

  function forComposer(composer) {
    if (composer?.extTemplateType) return composer.extTemplateType;
    if (!composer?.body || !directory) return null;
    const post = composer.body.attrs.post;
    if (post?.number() === 1) {
      const discussion = post.discussion();
      const version = discussion?.attribute('extDocumentVersion');
      return findType(directory.types, discussion?.attribute('extDocumentType'), version);
    }
    return discussions.has(composer.fields) ? inferred(composer).type : null;
  }

  const errorOf = (result, types) => result.conflicts.length
    ? '标签组合同时匹配 ' + result.conflicts.map(key => findType(types, key)?.label ?? key).join('、')
    : result.missing ? '所选标签的帖子类型当前不可用。' : '';

  window.ExtDocumentTypes = { resolve, findType, selection, errorOf, forComposer, inferred };

  const componentSource = { className: 'ExtEditorCompletion-components', label: '正文组件', empty: '没有匹配的组件' };
  window.ExtEditorCompletion?.registerMatcher('component', (mark, composer) => {
    const type = forComposer(composer);
    if (!type?.markers?.length) return null;
    const options = [];
    for (const name of type.markers) {
      if (!name.startsWith(mark.head)) continue;
      options.push({ key: name, label: name, text: '{{' + name + '}}' });
      if (options.length === 8) break;
    }
    return { source: componentSource, query: mark.head, options, context: type };
  });

  app.initializers.add('local-ext-document-types', () => {
    const { extend, override } = flarum.reg.get('core', 'common/extend');
    flarum.reg.onLoad('core', 'forum/components/DiscussionComposer', module => {
      const prototype = (module.default ?? module).prototype;
      extend(prototype, 'oninit', function () {
        discussions.add(this.composer.fields);
        load();
      });
      extend(prototype, 'headerItems', function (items) {
        const result = inferred(this.composer);
        const error = errorOf(result, directory?.types ?? []);
        if (error) items.add('ext-type-conflict', m('div[role=alert].ExtPostType-status', error), 6);
        else if (result.type) {
          const { type } = result;
          if (type.editorKey !== 'wiki') items.add('ext-document-type', m('div.ExtPostType-status', type.label), 6);
          if (!type.editorKey && Object.keys(type.fieldSchema?.properties ?? {}).length) {
            const fields = values.get(this.composer.fields) ?? {};
            values.set(this.composer.fields, fields);
            items.add('ext-document-fields', m('.ExtWiki-fields', window.ExtCommunity.schemaFields(
              type.fieldSchema, fields[selection(type)] ??= {},
            )), 5);
          }
        }
      });
      extend(prototype, 'data', function (data) {
        if (!directory) return;
        const { type } = inferred(this.composer);
        data.extDocumentSelection = selection(type);
        const fields = values.get(this.composer.fields)?.[selection(type)];
        if (fields && type && !type.editorKey) data.extDocumentFields = fields;
      });
      override(prototype, 'onsubmit', function (original, ...args) {
        const error = errorOf(inferred(this.composer), directory?.types ?? []);
        if (error || (!directory && this.composer.fields.tags?.length)) {
          app.alerts.show({ type: 'warning' }, error || '正在读取帖子类型规则，请稍后提交。');
          if (!directory) load();
          return;
        }
        return original(...args);
      });
      extend(prototype, 'loaded', function (_, error) {
        if (error?.response?.errors?.[0]?.code === 'document_type_changed') load();
      });
    });
    flarum.reg.onLoad('core', 'forum/components/EditPostComposer', module => {
      extend((module.default ?? module).prototype, 'oninit', function () {
        if (!directory) load();
      });
    });
  });
})();

module.exports = {};
