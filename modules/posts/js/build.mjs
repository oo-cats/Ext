import { readFile } from 'node:fs/promises';
import { build } from 'esbuild';

const options = {
  entryPoints: ['writing-editor.mjs'], bundle: true, minify: true, format: 'esm',
  splitting: true, outdir: 'dist', entryNames: 'ext-writing-editor', chunkNames: 'ext-writing-[hash]', metafile: true, write: false,
};
const result = await build(options);
const licenses = new Set();
for (const file of Object.keys(result.metafile.inputs)) {
  const pkg = file.match(/^node_modules\/(?:@[^/]+\/)?[^/]+/);
  if (!pkg) continue;
  const license = await readFile(pkg[0] + '/LICENSE', 'utf8');
  licenses.add(license.trim());
}
await build({ ...options, metafile: false, write: true, banner: { js: '/*!\n' + [...licenses].join('\n') + '\n*/' } });
