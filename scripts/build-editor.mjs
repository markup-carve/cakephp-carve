/** Builds webroot/js/carve-editor.js and the license texts of the packages in it. */
import { build } from 'esbuild';
import { copyFile, readdir, readFile, writeFile } from 'node:fs/promises';

const { metafile } = await build({
  entryPoints: ['assets/carve-editor.js'],
  outfile: 'webroot/js/carve-editor.js',
  bundle: true,
  format: 'esm',
  minify: true,
  target: 'es2022',
  legalComments: 'none',
  metafile: true,
});
await copyFile('assets/carve-editor.css', 'webroot/css/carve-editor.css');

const roots = new Set();
for (const input of Object.keys(Object.values(metafile.outputs)[0].inputs)) {
  const root = input.match(/^(.*node_modules\/(?:@[^/]+\/)?[^/]+)\//)?.[1];
  if (root) roots.add(root);
}
const notices = [];
for (const root of [...roots].sort()) {
  const { name, version, license } = JSON.parse(await readFile(`${root}/package.json`, 'utf8'));
  const file = (await readdir(root)).find(entry => /^licen[cs]e/i.test(entry));
  const text = file ? (await readFile(`${root}/${file}`, 'utf8')).replace(/\r\n?/g, '\n').trim() : `License: ${license}`;
  notices.push(`${name} ${version}\n\n${text}\n`);
}
await writeFile('webroot/js/carve-editor.LICENSES.txt', notices.join('\n----------\n\n'));
