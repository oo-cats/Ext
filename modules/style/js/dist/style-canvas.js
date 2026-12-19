const ruleSelector = ({ part, device, state, mode }) =>
  '.ext-style-rule-' + [part.replaceAll('.', '_'), device, mode, state].join('-');

function markup(sample, appearance) {
  const scratch = document.createElement('div');
  const { theme, template, homePalette, ...style } = appearance;
  m.render(scratch, sample({ id: 'preview', ...style, css: '' }, theme, template, homePalette));
  const html = scratch.innerHTML;
  const visibleParts = style.documentType ? new Set() : undefined;
  if (visibleParts) {
    for (const node of scratch.querySelectorAll('[data-style-part]')) {
      for (const part of node.dataset.stylePart.split(/\s+/)) visibleParts.add(part);
    }
  }
  m.render(scratch, []);
  return { html, visibleParts };
}

function styleSectors(editor, sectors, allowed, fields) {
  const manager = editor.StyleManager;
  const remaining = allowed && new Set(allowed);
  const groups = [];
  for (const [name, properties] of Object.entries(sectors)) {
    manager.removeSector(name);
    const members = remaining ? properties.filter(property => remaining.delete(property)) : properties;
    if (members.length) groups.push([name, members]);
  }
  manager.removeSector('其他');
  if (remaining?.size) groups.push(['其他', [...remaining]]);
  for (const [index, [name, properties]] of groups.entries()) {
    manager.addSector(name, {
      name, open: index === 0,
      properties: properties.map(property => {
        const field = fields?.[property];
        if (field?.options) return { property, ...field, default: '', options: [{ id: '', label: '默认' }, ...field.options] };
        if (field) return { property, ...field };
        return manager.getBuiltIn(property) && property !== 'background-image' ? property : { property, type: 'text' };
      }),
    });
  }
}

export function createStyleCanvas(grapesjs, canvas, inspector, config) {
  const { grapesCss, devices, sectors, parts, properties, fields, rules, sample, onPart, onChange, sourceTheme } = config;
  let { appearance } = config;
  let content = markup(sample, appearance);
  const css = document.createElement('style');
  css.textContent = grapesCss;
  canvas.closest('.ExtStyle-editor').prepend(css);

  const sizes = Object.entries(devices).map(([id, device]) => ({ id, name: device.name, width: device.width || '1080px' }));
  const styles = [...document.querySelectorAll('link[rel="stylesheet"]')]
    .map(link => link.href).filter(href => href.startsWith(location.origin + '/'));
  const editor = grapesjs.init({
    container: canvas, height: '100%', width: 'auto',
    fromElement: false, storageManager: false, telemetry: false, noticeOnUnload: false,
    panels: { defaults: [] }, assetManager: { upload: false },
    deviceManager: { devices: sizes }, selectorManager: { componentFirst: false, states: [] },
    canvas: { styles, scripts: [] },
    protectedCss: '',
    styleManager: { appendTo: inspector, sectors: [] },
    components: content.html,
  });
  if (!properties && !sourceTheme) styleSectors(editor, sectors);

  const undo = editor.UndoManager;
  const known = new Map();
  const frames = new WeakSet();
  let selected;
  let preview = '';
  let dead = false;
  let selectionVisible = true;
  let viewportWidth = Number.parseInt(sizes[0].width, 10);
  const sizeById = new Map(sizes.map(size => [size.id, size]));

  function fit() {
    const zoom = Math.min(100, Math.floor((canvas.clientWidth - 24) * 100 / viewportWidth));
    if (zoom <= 0) return;
    canvas.style.setProperty('--ext-style-preview-scale', zoom / 100);
    if (zoom !== editor.Canvas.getZoom()) editor.Canvas.setZoom(zoom);
  }
  const resize = new ResizeObserver(fit);
  resize.observe(canvas);

  function lockTree(component) {
    component.set({ draggable: false, droppable: false, removable: false, copyable: false, editable: false,
      selectable: false, hoverable: false, highlightable: false, toolbar: [] });
    component.components().forEach(lockTree);
  }

  function ensure(spec) {
    const selector = ruleSelector(spec);
    known.set(selector, { part: spec.part, device: spec.device, mode: spec.mode, state: spec.state });
    return editor.Css.getRule(selector) ?? editor.Css.setRule(selector, {});
  }

  function snapshot() {
    return [...known].flatMap(([selector, spec]) => {
      const entries = Object.entries(editor.Css.getRule(selector)?.getStyle() ?? {}).filter(([, value]) => value !== '');
      return entries.length ? [{ ...spec, style: Object.fromEntries(entries) }] : [];
    });
  }

  function frame() {
    return editor.Canvas.getDocument();
  }

  function paint() {
    const doc = frame();
    if (!doc?.head) return;
    const theme = appearance.theme === 'forum' ? document.documentElement.dataset.theme : appearance.theme;
    if (theme) doc.documentElement.dataset.theme = theme;
    else delete doc.documentElement.dataset.theme;
    let sheet = doc.querySelector('style[data-ext-style-sheet]');
    if (!sheet) {
      sheet = doc.createElement('style');
      sheet.dataset.extStyleSheet = '';
      doc.head.append(sheet);
    }
    if (sheet.textContent !== preview) sheet.textContent = preview;
    doc.querySelectorAll('[data-ext-style-selected]').forEach(node => node.removeAttribute('data-ext-style-selected'));
    if (selected && selectionVisible) doc.querySelectorAll(`[data-style-part~="${selected.part}"]`)
      .forEach(node => node.setAttribute('data-ext-style-selected', ''));
    doc.documentElement.toggleAttribute('data-ext-style-editing', selectionVisible);
  }

  function connectFrame() {
    const doc = frame();
    if (!doc?.body) return;
    if (!frames.has(doc)) {
      frames.add(doc);
      const marker = doc.createElement('style');
      marker.textContent = 'body{margin:0;padding:12px;background:var(--body-bg);color:var(--text-color)}'
        + '[data-ext-style-selected]{outline:2px solid #5c8eda;outline-offset:-2px}'
        + '[data-ext-style-editing] [data-style-part]{cursor:pointer}';
      doc.head.append(marker);
      doc.addEventListener('click', event => {
        if (sourceTheme && !selectionVisible) {
          if (event.target.closest?.('a')) event.preventDefault();
          return;
        }
        event.preventDefault();
        event.stopImmediatePropagation();
        if (!selectionVisible) return;
        const tagged = event.target.closest?.('[data-style-part]');
        const part = tagged?.dataset.stylePart.split(/\s+/).find(key => Object.hasOwn(parts, key));
        if (part) onPart(part);
      }, true);
      editor.Canvas.getFrameEl()?.setAttribute('title', '样式预览画布');
    }
    paint();
  }

  function select(spec) {
    if (!sourceTheme && properties && selected?.part !== spec.part) styleSectors(editor, sectors, properties[spec.part], fields);
    selected = spec;
    if (!sourceTheme) {
      const rule = undo.skip(() => ensure(spec)) ?? editor.Css.getRule(ruleSelector(spec));
      if (rule) editor.StyleManager.select(rule);
    }
    paint();
  }

  undo.skip(() => {
    lockTree(editor.getWrapper());
    for (const rule of rules ?? []) ensure(rule).setStyle(rule.style);
  });
  undo.clear();
  editor.on('canvas:frame:load:body', connectFrame);
  editor.on('load', () => { connectFrame(); fit(); if (selected) select(selected); });
  editor.on('update', () => { if (!dead) onChange(); });

  return {
    snapshot, select, visibleParts: () => content.visibleParts,
    computed(selector) {
      const doc = frame();
      if (!doc) return undefined;
      const target = doc.querySelector(selector.replace(/^:scope\b/, '[data-ext-style-root="preview"]'));
      return target ? doc.defaultView?.getComputedStyle(target) : undefined;
    },
    getStyle: spec => editor.Css.getRule(ruleSelector(spec))?.getStyle() ?? {},
    setStyle(spec, values) { ensure(spec).setStyle(values); select(spec); onChange(); },
    undo() { undo.undo(); if (selected) select(selected); onChange(); },
    redo() { undo.redo(); if (selected) select(selected); onChange(); },
    history: () => ({ undo: undo.hasUndo(), redo: undo.hasRedo() }),
    show(next) {
      appearance = next;
      content = markup(sample, appearance);
      undo.skip(() => { editor.setComponents(content.html); lockTree(editor.getWrapper()); });
      connectFrame();
      if (selected) select(selected);
    },
    device(name) {
      const device = sizeById.get(name);
      viewportWidth = Number.parseInt(device.width, 10);
      editor.setDevice(device.name);
      fit();
      if (selected) select(selected);
    },
    showSelection(visible) { selectionVisible = visible; paint(); },
    paint(next) { preview = next; paint(); },
    destroy() { dead = true; resize.disconnect(); editor.destroy(); css.remove(); },
  };
}
