'use strict';

const { createCanvas, loadImage } = require('@napi-rs/canvas');
const fs = require('node:fs');
const vm = require('node:vm');
const sandbox = { window: {} };
vm.runInNewContext(fs.readFileSync(require.resolve('../js/dist/brush.js'), 'utf8'), sandbox);
const { drawStroke } = sandbox.window.ExtCanvasBrush;

async function main() {
  const inputs = [];
  let length = 0;
  for await (const chunk of process.stdin) {
    length += chunk.length;
    if (length > 4_200_000) throw new Error('Canvas input exceeds the renderer budget');
    inputs.push(chunk);
  }
  const { width, height, content, thumbnailWidth } = JSON.parse(Buffer.concat(inputs));
  const outputWidth = Math.min(width, thumbnailWidth ?? width);
  const outputHeight = Math.max(1, Math.round(height * outputWidth / width));
  const layer = createCanvas(outputWidth, outputHeight);
  const context = layer.getContext('2d');
  context.scale(outputWidth / width, outputHeight / height);
  for (const sticker of content.stickers) {
    const image = await loadImage(sticker.path);
    context.save();
    context.translate(sticker.x, sticker.y);
    context.rotate(sticker.rotation * Math.PI / 180);
    context.drawImage(image, -sticker.width / 2, -sticker.height / 2, sticker.width, sticker.height);
    context.restore();
  }
  const ink = createCanvas(outputWidth, outputHeight);
  const inkContext = ink.getContext('2d');
  inkContext.scale(outputWidth / width, outputHeight / height);
  for (const stroke of content.strokes) drawStroke(inkContext, stroke);
  context.drawImage(ink, 0, 0, width, height);
  process.stdout.write(await layer.encode('png'));
}

main().catch(error => {
  process.stderr.write(error.message + '\n');
  process.exitCode = 1;
});
