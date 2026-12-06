(() => {
  'use strict';

  const { button, field, select, toggle } = window.ExtCommunity;
  const types = { boolean: '开关', integer: '整数', string: '文本', enum: '选项' };
  const commonParts = new Set(['frame', 'header', 'title', 'body', 'action']);
  const size = value => Array.from(value).length;
  const isObject = value => value !== null && typeof value === 'object' && !Array.isArray(value);
  const typeOf = spec => Array.isArray(spec.enum) ? 'enum' : spec.type;
  const stringify = value => JSON.stringify(value, null, 2);

  function read(value, schema = false) {
    try {
      const object = JSON.parse(value.trim() || '{}');
      if (!isObject(object)) return null;
      if (!schema) return Object.values(object).every(label => typeof label === 'string') ? object : null;
      const properties = object.properties ?? {};
      return isObject(properties) && Object.values(properties).every(spec => isObject(spec)
        && ['boolean', 'integer', 'string'].includes(spec.type)
        && (spec.enum === undefined || (spec.type === 'string' && Array.isArray(spec.enum) && spec.enum.every(value => typeof value === 'string'))))
        ? { ...object, properties } : null;
    } catch {
      return null;
    }
  }

  function replace(object, oldKey, key, value) {
    const entries = Object.entries(object).flatMap(([name, entry]) => name === oldKey
      ? key === null ? [] : [[key, value]] : [[name, entry]]);
    if (oldKey === undefined) entries.push([key, value]);
    return Object.fromEntries(entries);
  }

  function setParameter(schema, oldKey, key, spec) {
    const next = { type: 'object', additionalProperties: false, ...schema,
      properties: replace(schema.properties, oldKey, key, spec) };
    if (Array.isArray(next.required) && oldKey !== key) {
      next.required = next.required.flatMap(name => name === oldKey ? key === null ? [] : [key] : [name]);
    }
    return next;
  }

  function integer(value) {
    if (!/^-?\d+$/.test(String(value))) return NaN;
    return Number(value);
  }

  function property(draft) {
    const { kind, title } = draft;
    const result = { type: kind === 'enum' ? 'string' : kind, title };
    if (kind === 'boolean') return { ...result, default: draft.default };
    if (kind === 'integer') {
      const [minimum, maximum, value] = [draft.minimum, draft.maximum, draft.default].map(integer);
      if (!([minimum, maximum, value].every(Number.isSafeInteger)
        && minimum >= -1000000 && maximum <= 1000000 && minimum <= value && value <= maximum)) {
        throw Error('请输入有效的整数范围，默认值须在范围内。');
      }
      return { ...result, minimum, maximum, default: value };
    }
    const [minLength, maxLength] = [draft.minLength, draft.maxLength].map(integer);
    if (!([minLength, maxLength].every(Number.isSafeInteger) && minLength >= 0 && minLength <= maxLength && maxLength <= 240)) {
      throw Error('请输入 0 至 240 之间的有效文本长度范围。');
    }
    const validLength = value => size(value) >= minLength && size(value) <= maxLength;
    if (kind === 'string') {
      if (!validLength(draft.default)) throw Error('默认文本的长度须在范围内。');
      return { ...result, minLength, maxLength, default: draft.default };
    }
    const values = draft.choices;
    if (!values.length || new Set(values).size !== values.length || !values.every(validLength)) {
      throw Error('请填写长度合适且互不重复的选项。');
    }
    return { ...result, minLength, maxLength, enum: values, default: values[draft.selected] };
  }

  function initial(kind) {
    return {
      kind, default: kind === 'boolean' ? false : kind === 'integer' ? 0 : '', minimum: -1000000,
      maximum: 1000000, minLength: 0, maxLength: 80, choices: [''], selected: 0,
    };
  }

  app.initializers.add('local-ext-showcase-settings', () => {
    const Modal = flarum.reg.get('core', 'common/components/Modal');

    class EditEntry extends Modal {
      oninit(vnode) {
        super.oninit(vnode);
        const { oldKey, value, schema } = this.attrs;
        const spec = schema && value ? value : {};
        const choices = spec.enum ?? [''];
        this.input = { ...initial(typeOf(spec) ?? 'boolean'), ...spec, key: oldKey ?? '',
          title: schema ? spec.title ?? '' : value ?? '', choices: choices.slice(), selected: Math.max(0, choices.indexOf(spec.default)) };
      }

      className() { return 'ExtTemplateSettings-modal'; }

      title() {
        return (this.attrs.oldKey === undefined ? '添加' : '编辑') + (this.attrs.schema ? '参数' : '样式部位');
      }

      save() {
        if (this.applied) return;
        const { oldKey, entries, schema, onapply } = this.attrs;
        const key = this.input.key.trim();
        const title = this.input.title.trim() || (schema ? key : '');
        const validKey = (schema ? /^[a-zA-Z][a-zA-Z0-9_]{0,39}$/ : /^[a-z][a-z0-9-]{0,39}$/).test(key);
        if (!validKey || ['constructor', 'prototype'].includes(key)) {
          this.error = schema ? '参数键须以英文字母开头，可包含数字和下划线。' : '部位键须以小写字母开头，可包含数字和短横线。';
        } else if ((!schema && commonParts.has(key)) || (key !== oldKey && Object.hasOwn(entries, key))) {
          this.error = '这个键已在使用，请换一个。';
        } else if (!title || size(title) > 60) {
          this.error = '请填写 60 字以内的名称。';
        } else {
          try {
            onapply(oldKey, key, schema ? property({ ...this.input, title }) : title);
            this.applied = true;
            this.hide();
          } catch (error) {
            this.error = error.message;
          }
        }
      }

      content() {
        const draft = this.input;
        const set = key => value => { draft[key] = value; this.error = ''; };
        const number = (label, key) => field(label, draft[key], set(key), { type: 'number', step: 1 });
        const enumFields = () => [
          m('fieldset.ExtTemplateSettings-choices', [m('legend', '选项'), draft.choices.map((value, index) =>
            m('.ExtTemplateSettings-choice', [field(`选项 ${index + 1}`, value, text => { draft.choices[index] = text; this.error = ''; }),
              button('移除', () => {
                draft.choices.splice(index, 1);
                if (draft.selected > index) draft.selected--;
                else if (draft.selected === index) draft.selected = 0;
              }, draft.choices.length === 1)])),
          button('添加选项', () => { draft.choices.push(''); }, draft.choices.length >= 24)]),
          select('默认选项', String(draft.selected), draft.choices.map((value, index) => [String(index), value || '（空值）']),
            value => { draft.selected = Number(value); this.error = ''; }),
        ];
        return m('form.Modal-body.ExtTemplateSettings-fields', { onsubmit: event => { event.preventDefault(); this.save(); } }, [
          m('.ExtTemplateSettings-pair', [
            field(this.attrs.schema ? '参数键' : '部位键', draft.key, set('key'), { required: true, spellcheck: false, maxlength: 40 }),
            field('显示名称', draft.title, set('title'), { required: !this.attrs.schema }),
          ]),
          this.attrs.schema ? [
            select('类型', draft.kind, Object.entries(types), value => { Object.assign(draft, initial(value)); this.error = ''; }),
            draft.kind === 'boolean' ? toggle('默认开启', draft.default, set('default')) : null,
            draft.kind === 'integer' ? [m('.ExtTemplateSettings-pair', [number('最小值', 'minimum'), number('最大值', 'maximum')]),
              number('默认值', 'default')] : null,
            draft.kind === 'string' || draft.kind === 'enum' ? m('.ExtTemplateSettings-pair', [
              number('最短长度', 'minLength'), number('最长长度', 'maxLength'),
            ]) : null,
            draft.kind === 'string' ? field('默认文本', draft.default, set('default')) : null,
            draft.kind === 'enum' ? enumFields() : null,
          ] : null,
          this.error ? m('p.ExtCommunity-error[role=alert]', this.error) : null,
          m('.ExtAdmin-toolbar.ExtTemplateSettings-actions', [
            m('button.Button.Button--primary[type=submit]', { disabled: this.applied }, '确定'),
            button('取消', () => this.hide()),
          ]),
        ]);
      }
    }

    function group(title, label, entries, schema, onapply) {
      const edit = oldKey => app.modal.show(EditEntry, { oldKey, entries, schema,
        value: oldKey === undefined ? undefined : entries[oldKey], onapply });
      const rows = entries && Object.entries(entries);
      return m('section.ExtTemplateSettings-group', { 'aria-label': title }, [
        m('.ExtAdmin-heading', [m('h3', title),
          button('添加' + label, () => edit(undefined), !rows || rows.length >= (schema ? 16 : 24))]),
        !rows ? m('p.ExtAdmin-meta', '请在下方修正 JSON。') : !rows.length ? m('p.ExtAdmin-meta', '暂无' + label) :
          m('ul.ExtAdmin-list', rows.map(([key, value]) => m('li.ExtAdmin-row', { key }, [
            m('.ExtTemplateSettings-entry', [m('strong', schema ? value.title || key : value), m('small.ExtAdmin-meta',
              [m('code', schema ? `options.${key}` : `part('${key}')`), schema ? ' · ' + types[typeOf(value)] : null])]),
            m('.ExtAdmin-toolbar', [
              m('button.Button.Button--link[type=button]', { onclick: () => edit(key), 'aria-label': '编辑 ' + key }, '编辑'),
              m('button.Button.Button--link[type=button]', { onclick: () => onapply(key, null), 'aria-label': '移除 ' + key }, '移除'),
            ]),
          ]))),
      ]);
    }

    window.ExtTemplateSettings = {
      view({ state, attrs }) {
        const params = read(attrs.schema, true);
        const parts = read(attrs.parts);
        const change = (name, value) => attrs.onchange(name, stringify(value));
        const json = (key, label) => m('label.ExtCommunity-field', [label, m('textarea.FormControl.ExtShowcaseStudio-code', {
          value: attrs[key], rows: 7, spellcheck: false, oninput: event => attrs.onchange(key, event.target.value),
        })]);
        return m('.ExtAdmin-stack.ExtTemplateSettings', [
          group('可调参数', '参数', params?.properties, true,
            (oldKey, key, spec) => change('schema', setParameter(params, oldKey, key, spec))),
          group('样式部位', '部位', parts, false,
            (oldKey, key, label) => change('parts', replace(parts, oldKey, key, label))),
          m('details', { open: state.raw || !params || !parts,
            ontoggle: event => { event.redraw = false; state.raw = event.currentTarget.open; } }, [m('summary', '编辑 JSON'),
            json('schema', '参数定义'), json('parts', '部位名称')]),
        ]);
      },
    };
  });
})();
