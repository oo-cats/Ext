const closing = { '(': ')', '[': ']', '{': '}' };
const propertyName = /^(?:--[a-zA-Z0-9_-]+|-?[a-zA-Z][a-zA-Z0-9-]*)$/;
const important = /\s*!\s*important\s*$/i;

function skipComment(source, start) {
  const end = source.indexOf('*/', start + 2);
  if (end < 0) throw new Error('CSS 注释未闭合。');
  return end + 2;
}

function trivia(source, start, end) {
  while (start < end) {
    if (/\s/.test(source[start])) start++;
    else if (source.startsWith('/*', start)) start = skipComment(source, start);
    else break;
  }
  return start;
}

function boundary(source, start, end, stops) {
  const stack = [];
  let quote;
  for (let i = start; i < end; i++) {
    const ch = source[i];
    if (ch === '\\') { i++; continue; }
    if (quote) {
      if (ch === quote) quote = undefined;
      continue;
    }
    if (ch === "'" || ch === '"') { quote = ch; continue; }
    if (source.startsWith('/*', i)) {
      i = skipComment(source, i) - 1;
      continue;
    }
    if (stack.length === 0 && stops.includes(ch)) return i;
    if (Object.hasOwn(closing, ch)) stack.push(closing[ch]);
    else if (ch === ')' || ch === ']' || ch === '}') {
      if (stack.pop() !== ch) throw new Error('CSS 括号不匹配。');
    }
  }
  if (quote || stack.length) throw new Error('CSS 字符串或括号未闭合。');
  return end;
}

function statements(source, from, end, visit) {
  let start = trivia(source, from, end);
  while (start < end) {
    const delimiter = boundary(source, start, end, ';{');
    const text = source.slice(start, delimiter).trimEnd();
    if (delimiter < end && source[delimiter] === '{') {
      const close = boundary(source, delimiter + 1, end, '}');
      if (close === end) throw new Error('CSS 规则未闭合。');
      visit({ start, end: close + 1, body: delimiter + 1, close, text });
      start = trivia(source, close + 1, end);
    } else {
      visit({ start, end: Math.min(delimiter + 1, end), stop: delimiter, text });
      start = trivia(source, delimiter + 1, end);
    }
  }
}

function declarations(source, from, end) {
  const result = [];
  statements(source, from, end, entry => {
    if (entry.body !== undefined) return;
    const colon = boundary(source, entry.start, entry.stop, ':');
    const name = source.slice(entry.start, colon).trim();
    if (colon === entry.stop || !propertyName.test(name)) return;
    const valueStart = trivia(source, colon + 1, entry.stop);
    const value = source.slice(valueStart, endOfValue(source, valueStart, entry.stop));
    result.push({ ...entry, name: name.startsWith('--') ? name : name.toLowerCase(), value, valueStart });
  });
  return result;
}

function endOfValue(source, start, end) {
  let tail = start;
  let quote;
  for (let i = start; i < end; i++) {
    const ch = source[i];
    if (ch === '\\') {
      tail = ++i + 1;
    } else if (quote) {
      if (ch === quote) quote = undefined;
      tail = i + 1;
    } else if (ch === "'" || ch === '"') {
      quote = ch;
      tail = i + 1;
    } else if (source.startsWith('/*', i)) {
      i = skipComment(source, i) - 1;
    } else if (!/\s/.test(ch)) {
      tail = i + 1;
    }
  }
  return tail;
}

const normalizeMedia = text => text.replace(/^@media\s*\(\s*max-width\s*:\s*(\d+)px\s*\)$/i, '@media (max-width: $1px)');
const normalizeSelector = text => text.replace(
  /\[\s*(data-style-(?:layer|mode|part)|data-ext-style-kind)\s*(~=|=)\s*(['"])([a-z0-9.-]+)\3\s*\]/gi, '[$1$2"$4"]',
);

export function themeSelector(selector, mode, state) {
  if (mode === 'all') return selector + (state ? ':' + state : '');
  const scope = `:scope[data-style-mode="${mode}"]`;
  if (selector.startsWith(':scope')) return scope + selector.slice(6) + (state ? ':' + state : '');
  return scope + ' ' + selector + (state ? ':' + state : '');
}

export function layerSelector(key) {
  return `[data-style-layer="${key}"]`;
}

export class ThemeStyleSource {
  constructor(source) {
    this.source = source;
    this.rules = [];
    this.readRules(0, source.length, []);
  }

  readRules(from, end, conditions) {
    statements(this.source, from, end, entry => {
      if (entry.body === undefined) return;
      if (/^@(media|supports|container|layer|scope)\b/i.test(entry.text)) {
        this.readRules(entry.body, entry.close, [...conditions, entry.text]);
        return;
      }
      if (entry.text.startsWith('@')) return;
      const rule = { ...entry, selector: normalizeSelector(entry.text), conditions, declarations: declarations(this.source, entry.body, entry.close) };
      this.rules.push(rule);
    });
  }

  matching({ selector, media }) {
    const key = normalizeSelector(selector);
    return this.rules.filter(rule => rule.selector === key && (
      media ? rule.conditions.length === 1 && normalizeMedia(rule.conditions[0]) === media : rule.conditions.length === 0
    ));
  }

  style(context) {
    const rules = this.matching(context);
    const styles = new Map();
    for (const rule of rules) {
      for (const declaration of rule.declarations) {
        const previous = styles.get(declaration.name);
        if (!previous || important.test(declaration.value) || !important.test(previous.value)) {
          styles.set(declaration.name, { ...declaration, rule });
        }
      }
    }
    return { rules, styles };
  }

  set(context, changes) {
    const { rules, styles } = this.style(context);
    const patches = [];
    const additions = [];
    for (const [property, input] of Object.entries(changes)) {
      const value = input.trim();
      const declaration = styles.get(property);
      if (!declaration && value) {
        additions.push([property, value]);
      } else if (declaration && !value) {
        patches.push({ start: declaration.start, end: declaration.end, value: '' });
      } else if (declaration && declaration.value !== value) {
        patches.push({ start: declaration.valueStart, end: declaration.valueStart + declaration.value.length, value });
      }
    }

    if (additions.length) {
      const rule = rules.at(-1);
      if (rule) {
        const last = rule.declarations.at(-1);
        const separator = last?.stop === rule.close ? ';' : '';
        const text = additions.map(([key, value]) => `  ${key}: ${value};`).join('\n');
        patches.push({ start: rule.close, end: rule.close, value: separator + '\n' + text + '\n' });
      } else {
        const indent = context.media ? '  ' : '';
        const text = additions.map(([key, value]) => `${indent}  ${key}: ${value};`).join('\n');
        const ruleText = `${indent}${context.selector} {\n${text}\n${indent}}`;
        const block = context.media ? `${context.media} {\n${ruleText}\n}` : ruleText;
        patches.push({ start: this.source.length, end: this.source.length, value: (this.source ? '\n\n' : '') + block + '\n' });
      }
    }

    return this.apply(patches);
  }

  removeLayer(key) {
    const selector = layerSelector(key);
    const candidates = new Set(['all', 'light', 'dark'].flatMap(mode =>
      ['', 'hover', 'focus-within'].map(state => themeSelector(selector, mode, state))));
    return this.apply(this.rules.filter(rule => candidates.has(rule.selector)).map(rule => ({ start: rule.start, end: rule.end, value: '' })));
  }

  apply(patches) {
    if (!patches.length) return this.source;
    // Edits refer to the same document and are applied without moving any untouched source.
    const pieces = [];
    let from = 0;
    for (const { start, end, value } of patches.sort((a, b) => a.start - b.start)) {
      pieces.push(this.source.slice(from, start), value);
      from = end;
    }
    pieces.push(this.source.slice(from));
    return pieces.join('');
  }
}

export function supportsDeclaration(property, value) {
  if (!propertyName.test(property)) return false;
  if (!value) return true;
  try {
    if (boundary(value, 0, value.length, ';{') !== value.length) return false;
  } catch { return false; }
  return CSS.supports(property, value.replace(important, ''));
}
