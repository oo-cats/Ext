'use strict';

const fs = require('node:fs');
const path = require('node:path');
const createBrush = require('./brush.cjs');

const entry = require.resolve('perfect-freehand');
const upstream = fs.readFileSync(entry, 'utf8').replace(/^\/\/# sourceMappingURL=.*$/gm, '').trim();
const dist = path.join(__dirname, 'dist');

const bundle = `/* Ext Canvas with perfect-freehand (MIT). See perfect-freehand.LICENSE. */
(function (createBrush) {
  'use strict';
  const upstream = { exports: {} };
  (function (module, exports) {
${upstream}
  })(upstream, upstream.exports);
  const brush = createBrush(upstream.exports.getStroke);
  if (typeof window === 'undefined') module.exports = brush;
  else window.ExtCanvasBrush = brush;
})(${createBrush});
`;

fs.mkdirSync(dist, { recursive: true });
fs.writeFileSync(path.join(dist, 'brush.js'), bundle);
fs.copyFileSync(path.resolve(path.dirname(entry), '../../LICENSE'), path.join(dist, 'perfect-freehand.LICENSE'));

const packages = [
  ['konva', 'konva.min.js'],
  ['danmaku', 'dist/danmaku.dom.min.js'],
];
const browser = packages.map(([name, file]) => {
  const root = path.join(__dirname, 'node_modules', name);
  fs.copyFileSync(path.join(root, 'LICENSE'), path.join(dist, name + '.LICENSE'));
  const source = fs.readFileSync(path.join(root, file), 'utf8').replace(/^\/\/# sourceMappingURL=.*$/gm, '').trim();
  return '(function (module, exports, define) {\n' + source + '\n})();';
});
fs.writeFileSync(path.join(dist, 'interaction.js'), '/* Konva and Danmaku. See accompanying license files. */\n' + browser.join('\n;\n') + '\n');
