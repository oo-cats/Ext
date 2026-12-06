import { readFile } from 'node:fs/promises';
import { build } from 'esbuild';

const license = await readFile(new URL('./node_modules/culori/LICENSE', import.meta.url), 'utf8');
await build({
  entryPoints: ['palette.js'],
  outfile: 'dist/profile-palette.js',
  bundle: true,
  minify: true,
  format: 'esm',
  banner: { js: `/*! Culori 4.0.2\n${license.trim()}\n*/` },
});
