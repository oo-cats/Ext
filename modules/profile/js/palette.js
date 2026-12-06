import { formatHex, modeLrgb, modeOklab, modeOklch, modeRgb, toGamut, useMode, wcagContrast } from 'culori/fn';

const rgb = useMode(modeRgb);
const linear = useMode(modeLrgb);
useMode(modeOklab);
const oklch = useMode(modeOklch);
const mapRgb = toGamut('rgb', 'oklch');

export const modes = ['light', 'dark'];
export const labels = { page: '主页底色', pageText: '主页文字', surface: '展柜底色', header: '标题栏底色',
  heading: '标题文字', text: '正文文字', muted: '次要文字', link: '链接', border: '边框' };
const textBackgrounds = { pageText: 'page', heading: 'header', text: 'surface', muted: 'surface', link: 'surface' };

export function readBases() {
  const probe = document.createElement('div');
  probe.hidden = true;
  document.body.append(probe);
  try {
    return Object.fromEntries(modes.map(mode => {
      probe.dataset.theme = mode;
      const style = getComputedStyle(probe);
      const read = (name, fallback) => formatHex(rgb(style.getPropertyValue(name).trim())) ?? fallback;
      const text = mode === 'light' ? '#20232a' : '#e2e7ee';
      return [mode, { background: read('--body-bg', mode === 'light' ? '#ffffff' : '#141a20'),
        text: read('--text-color', text), heading: read('--heading-color', text),
        muted: read('--muted-color', text), primary: read('--primary-color', '#486e9b') }];
    }));
  } finally {
    probe.remove();
  }
}

function tinted(base, reference, amount) {
  const background = oklch(base);
  const color = oklch(reference);
  return formatHex(mapRgb({ mode: 'oklch', l: background.l + (color.l - background.l) * amount * .25,
    c: color.c < .0001 ? 0 : Math.min(color.c * amount, .045), h: color.h }));
}

function mix(a, b, fraction) {
  return formatHex({ mode: a.mode, r: a.r + (b.r - a.r) * fraction,
    g: a.g + (b.g - a.g) * fraction, b: a.b + (b.b - a.b) * fraction });
}

function readable(foreground, background) {
  if (wcagContrast(foreground, background) >= 4.5) return foreground;
  const start = linear(foreground);
  let best = { fraction: Infinity, color: foreground };
  for (const color of ['#000000', '#ffffff']) {
    if (wcagContrast(color, background) < 4.5) continue;
    const end = linear(color);
    let low = 0;
    let high = 1;
    for (let step = 0; step < 14; step++) {
      const middle = (low + high) / 2;
      if (wcagContrast(mix(start, end, middle), background) >= 4.5) high = middle;
      else low = middle;
    }
    if (high < best.fraction) best = { fraction: high, color: mix(start, end, high) };
  }
  return best.color;
}

export function generate(primary, bases, previous, page) {
  const input = previous ?? {};
  const fixed = (mode, role) => input[mode]?.locked.includes(role) ? input[mode].colors[role] : undefined;
  const scheme = (mode, other) => {
    const base = bases[mode];
    const surface = (role, amount) => fixed(mode, role) ?? tinted(base.background, fixed(other, role) ?? primary, amount);
    const colors = {};
    if (page) {
      colors.page = surface('page', .07);
      colors.pageText = fixed(mode, 'pageText') ?? readable(base.text, colors.page);
    }
    colors.surface = surface('surface', .1);
    colors.header = surface('header', .23);
    colors.heading = fixed(mode, 'heading') ?? readable(base.heading, colors.header);
    colors.text = fixed(mode, 'text') ?? readable(base.text, colors.surface);
    colors.muted = fixed(mode, 'muted') ?? readable(base.muted, colors.surface);
    colors.link = fixed(mode, 'link') ?? readable(primary, colors.surface);
    colors.border = fixed(mode, 'border') ?? mix(rgb(colors.surface), rgb(colors.text), .14);
    return { colors, locked: Object.keys(colors).filter(role => fixed(mode, role) !== undefined) };
  };
  return { primary, version: 1, light: scheme('light', 'dark'), dark: scheme('dark', 'light') };
}

export function conflicts(palette, mode) {
  const { colors } = palette[mode];
  return Object.entries(textBackgrounds).flatMap(([role, background]) => {
    if (!colors[role]) return [];
    const ratio = wcagContrast(colors[role], colors[background]);
    return ratio < 4.5 ? [{ role, background, ratio }] : [];
  });
}
