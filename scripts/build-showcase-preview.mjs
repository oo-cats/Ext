import { readFileSync, writeFileSync } from 'node:fs';
import { posix } from 'node:path';

const [mapPath, outputPath] = process.argv.slice(2);
if (!mapPath || !outputPath) throw new Error('Usage: node build-showcase-preview.mjs <Flarum forum.js.map> <output.js>');

const marker = '/node_modules/mithril/';
const map = JSON.parse(readFileSync(mapPath, 'utf8'));
const files = new Map();
for (const [index, path] of map.sources.entries()) {
  if (path.includes(marker)) files.set(path.split(marker).pop(), map.sourcesContent[index]);
}

const modules = new Map();
function include(name) {
  if (modules.has(name)) return;
  const source = files.get(name);
  if (typeof source !== 'string') throw new Error('Missing Flarum dependency: mithril/' + name);
  modules.set(name, source.replace(/\brequire\(["'](\.[^"']*)["']\)/g, (_, reference) => {
    const path = posix.normalize(posix.join(posix.dirname(name), reference));
    const dependency = files.has(path) ? path : path + '.js';
    include(dependency);
    return 'require(' + JSON.stringify(dependency) + ')';
  }));
}

for (const entry of ['hyperscript.js', 'mount-redraw.js', 'render.js']) include(entry);

const preamble = readFileSync(new URL('../modules/profile/js/mithril-preview-LICENSE.txt', import.meta.url), 'utf8');
const entries = [...modules].map(([name, code]) =>
  JSON.stringify(name) + ': function(module, exports, require) {\n' + code.trimEnd() + '\n}');
writeFileSync(outputPath, '/* Derived from the Mithril sources bundled by Flarum.\n' + preamble.trimEnd() + '\n*/\n' +
  '(() => {\nconst modules = {\n' + entries.join(',\n') + '\n};\n' +
  'const loaded = Object.create(null);\n' +
  'function require(name) {\n' +
  '  if (loaded[name]) return loaded[name].exports;\n' +
  '  const module = loaded[name] = { exports: {} };\n' +
  '  modules[name](module, module.exports, require);\n' +
  '  return module.exports;\n}\n' +
  'const m = require("hyperscript.js");\n' +
  'const { mount, redraw } = require("mount-redraw.js");\n' +
  'Object.assign(m, { mount, redraw, render: require("render.js"), m, Fragment: "[" });\n' +
  'window.m = m;\n})();\n');
