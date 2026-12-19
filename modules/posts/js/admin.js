(() => {
  'use strict';

  const { api, field, button, tab, work, notifyError, notifySuccess } = window.ExtCommunity;
  const path = '/admin/typography';
  const errors = {
    font_catalogue_changed: '其他管理员已修改排版设置，请重新载入后核对。',
    font_key_invalid: '请使用不重复的英文小写字体键。',
    font_key_in_use: '请保留原字体键，可以停用不需要的字体。',
    font_file_invalid: '无法读取字体，请检查文件格式和内容。',
    font_too_large: '字体文件超过了站点的上传限制。',
    font_upload_failed: '字体上传失败，请重试。',
    font_stack_invalid: '请输入逗号分隔的本地字体名称。',
  };

  function clearPreviews(state) {
    for (const face of state.faces.values()) document.fonts.delete(face);
    state.faces.clear();
  }

  function preview(state, font, source) {
    const face = new FontFace('ExtPreview-' + ++state.serial, source, { display: 'swap' });
    state.faces.set(font, face);
    document.fonts.add(face);
    return face;
  }

  function setData(state, { data, meta }) {
    if (state.closed) return;
    clearPreviews(state);
    state.data = data;
    state.meta = meta;
    state.saved = JSON.stringify(data);
    state.fixed = new Set(data.fonts);
    state.target = null;
    state.expanded = null;
    state.sizes = data.presets.join(', ');
    for (const font of data.fonts) {
      if (font.file) preview(state, font, 'url(' + JSON.stringify(meta.web[font.key]) + ')');
    }
    state.error = '';
  }

  function load(state) {
    return work(state, async () => setData(state, await api(path)));
  }

  function chooseFile(state, font = null) {
    state.target = font;
    state.picker.click();
  }

  function addWebFont(state, file) {
    const target = state.target;
    if (!file) return;
    const dot = file.name.lastIndexOf('.');
    if (dot < 0 || !state.meta.formats.includes(file.name.slice(dot + 1).toLowerCase())) return notifyError(errors.font_file_invalid);
    const max = state.meta.maxUpload;
    if (max > 0 && file.size > max) return notifyError('单个字体文件不能超过 ' + (max / 1048576).toFixed(1) + ' MB。');
    return work(state, async () => {
      const font = target || newFont(state.data.fonts, file.name.slice(0, dot));
      const bytes = await file.arrayBuffer();
      if (state.closed) return;
      const previous = state.faces.get(font);
      const face = preview(state, font, bytes);
      try {
        await face.load();
        if (previous) document.fonts.delete(previous);
        if (state.closed) return;
        font.file = file;
        if (!target) add(state, font);
      } catch {
        document.fonts.delete(face);
        if (previous && !state.closed) state.faces.set(font, previous);
        else state.faces.delete(font);
        if (!state.closed) notifyError(errors.font_file_invalid);
      }
    });
  }

  function newFont(fonts, name) {
    const label = name.replace(/[-_]+/g, ' ').trim().slice(0, 40);
    const stem = label.toLowerCase().replace(/^[^a-z]+/, '').replace(/[^a-z0-9_-]+/g, '-').slice(0, 29) || 'web';
    const used = new Set(fonts.map(f => f.key));
    let key = stem;
    for (let i = 2; used.has(key); i++) key = stem + '-' + i;
    return { key, label: label || key, stack: 'sans-serif', enabled: true };
  }

  function add(state, font) {
    state.data.fonts.push(font);
    state.expanded = font;
  }

  function saveBody(data) {
    if (!data.fonts.some(f => f.file instanceof File)) return data;
    const form = new FormData();
    form.append('catalogue', JSON.stringify(data));
    data.fonts.forEach(({ file }, i) => {
      if (file instanceof File) form.append('fonts[' + i + ']', file);
    });
    return form;
  }

  function validate(state) {
    const used = new Set();
    for (const font of state.data.fonts) {
      if (!/^[a-z][a-z0-9_-]{0,31}$/.test(font.key) || used.has(font.key)) return '字体键以小写字母开头，支持小写字母、数字、下划线和短横线，不能重复。';
      if (!font.label.trim()) return '请填写显示名称。';
      if (font.stack.split(',').some(name => !/^[\p{L}\p{N}\p{M}_ -]{1,64}$/u.test(name.trim()))) return '请用逗号分隔本机字体名称，无需引号。';
      used.add(font.key);
    }
    if (state.data.presets.length > 25 || state.data.presets.some(px => !Number.isInteger(px) || px < 12 || px > 36)) return '推荐字号可填写 12 到 36 之间的整数。';
    return '';
  }

  const move = (list, from, to) => { list.splice(to, 0, list.splice(from, 1)[0]); };
  function row(state, font, index) {
    const fonts = state.data.fonts;
    const fixed = state.fixed.has(font);
    const face = state.faces.get(font);
    const expanded = state.expanded === font;
    const name = font.label.trim() || '未命名字体';
    const filename = font.file instanceof File ? font.file.name : font.file;
    const format = filename?.split('.').pop();
    const sample = state.sample.trim();
    const style = { fontFamily: face ? face.family + ', ' + font.stack : font.stack };
    const remove = () => {
      if (face) document.fonts.delete(face);
      state.faces.delete(font);
      if (expanded) state.expanded = null;
      if (fixed) {
        delete font.file;
        font.enabled = false;
      } else fonts.splice(index, 1);
    };
    const icon = (label, symbol, onclick, disabled) => m('button.Button.Button--icon.Button--link[type=button]', {
      'aria-label': label + ' ' + name, title: label, onclick, disabled,
    }, m('i.fas[aria-hidden=true]', { className: 'fa-' + symbol }));
    return m('.ExtFont-row', { className: expanded ? 'is-open' : '' }, [
      m('.ExtFont-line', [
        m('button.ExtFont-heading[type=button]', {
          'aria-expanded': String(expanded), 'aria-label': '编辑 ' + name, title: name,
          onclick: () => state.expanded = expanded ? null : font,
        }, [
          m('i.fas[aria-hidden=true]', { className: expanded ? 'fa-chevron-down' : 'fa-chevron-right' }),
          m('span.ExtFont-sample', { style: sample ? {} : style }, name),
        ]),
        sample && m('span.ExtFont-trial', { style, title: sample }, sample),
        m('small.ExtFont-format', format?.toUpperCase() || '本机'),
        m('.ExtFont-buttons', [
          icon('上移', 'arrow-up', () => move(fonts, index, index - 1), index === 0),
          icon('下移', 'arrow-down', () => move(fonts, index, index + 1), index + 1 === fonts.length),
          fixed ? m('button.ExtFont-switch[type=button][role=switch]', {
            'aria-checked': String(font.enabled), 'aria-label': '启用 ' + name,
            title: font.enabled ? '停用' : '启用', onclick: () => font.enabled = !font.enabled,
          }) : icon('移除', 'times', remove),
        ]),
      ]),
      expanded && m('.ExtFont-edit', [
        field('显示名称', font.label, v => font.label = v, { maxlength: 40 }),
        field('字体键', font.key, v => font.key = v, { maxlength: 32, disabled: fixed }),
        field(font.file ? '备用字体' : '本机字体', font.stack, v => font.stack = v.replaceAll('，', ','), { maxlength: 240 }),
        fixed && m('.ExtFont-file', [
          button(font.file ? '更换文件' : '选择文件', () => chooseFile(state, font)),
          font.file && m('button.Button.Button--link[type=button]', { onclick: remove }, '解除引用'),
          font.file && m('small', '解除后旧帖使用备用字体，原文件仍公开。'),
        ]),
      ]),
    ]);
  }

  tab('admin', 'post-typography', '文字排版', {
    oninit({ state }) { state.sample = ''; state.faces = new Map(); state.serial = 0; },
    onremove({ state }) { state.closed = true; clearPreviews(state); },
    view({ state }) {
      const data = state.data;
      const changed = data && state.saved !== JSON.stringify(data);
      const error = changed && validate(state);
      const save = () => work(state, async () => {
        setData(state, await api(path, 'PUT', saveBody(data), { messages: errors }));
        notifySuccess('文字排版已保存，刷新论坛页面即可使用。');
      });
      const local = () => add(state, { key: '', label: '', stack: '', enabled: true });
      return m('details.ExtFont-admin', { ontoggle: e => {
        if (e.currentTarget.open && !data && !state.busy) load(state);
      } }, [
        m('summary', '文字排版'),
        !data ? state.busy ? m('p[role=status]', '正在读取字体…') : button('读取字体', () => load(state))
          : m('fieldset', { disabled: state.busy }, [
            m('.ExtFont-options', [
              field('试排文字（可选）', state.sample, v => state.sample = v, { maxlength: 120 }),
              field('推荐字号（px，逗号分隔）', state.sizes, v => {
                state.sizes = v;
                data.presets = v.trim().split(/[,，\s]+/).filter(Boolean).map(Number);
              }),
            ]),
            m('.ExtFont-list', data.fonts.map((font, i) => row(state, font, i))),
            m('small.ExtFont-hint', [
              m('span', state.meta.formats.join('、').toUpperCase()),
              m('span', (state.meta.maxUpload > 0 ? '单个文件上限 ' + Number((state.meta.maxUpload / 1048576).toFixed(2)) + ' MiB，' : '') + '保存后公开'),
            ]),
            error && m('p[role=alert]', error),
            m('input[type=file][hidden][aria-label=选择字体文件]', {
              accept: state.meta.formats.map(ext => '.' + ext).join(','),
              oncreate: ({ dom }) => state.picker = dom,
              onchange({ target }) {
                const file = target.files[0];
                target.value = '';
                return addWebFont(state, file);
              },
            }),
            m('.ExtFont-toolbar', [
              button('添加本机字体', local, data.fonts.length >= 32),
              button('安装 Web 字体', () => chooseFile(state), data.fonts.length >= 32),
              button('撤销更改', () => setData(state, { data: JSON.parse(state.saved), meta: state.meta }), !changed),
              button('保存排版', save, !changed || !!error, true)]),
          ]),
      ]);
    },
  });

  app.initializers.add('local-ext-posts', () => {
    app.registry.for('local-ext').registerSetting({
      setting: 'local-ext.postThemesEnabled',
      type: 'switch',
      label: '显示帖子主题',
      help: '关闭时所有楼层使用站点外观，已经选好的装备会保留。',
    });
    app.registry.for('local-ext').registerSetting({
      setting: 'local-ext.shortReplyDepth',
      type: 'number',
      label: '嵌套回复最大深度',
      help: '设为 0 时关闭新增嵌套回复。设为 1 时可在首帖或普通回复下发帖。从 2 开始可继续回复嵌套回复。',
      min: 0,
    });
    app.registry.for('local-ext').registerSetting({
      setting: 'local-ext.draftLimit',
      type: 'number',
      label: '每个账号的草稿数量上限',
      help: '所有类型的草稿共用此上限。设为 0 时暂停新建，已有草稿仍可编辑、发表或删除。',
      min: 0,
      max: 2147483647,
      step: 1,
    });
    app.registry.registerPermission({ icon: 'fas fa-star', label: '评价帖子', permission: 'local-ext.posts.rate' }, 'reply', -20);
    app.registry.registerPermission({ icon: 'fas fa-coins', label: '打赏帖子', permission: 'local-ext.posts.tip' }, 'reply', -21);
  });
})();

module.exports = {};
