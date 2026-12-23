#!/usr/bin/env node
// Builds tools/tuner/tile-proxy-tuner.html: a single self-contained offline file
// with synth.js + ops.js + app.js, styles.css, and PHP ColorKeyOp golden hashes
// inlined under a strict hash-pinned Content-Security-Policy.
//   node tools/tuner/build.mjs [--golden tools/tuner/golden.json] [--out tools/tuner/tile-proxy-tuner.html]
import { createHash } from 'node:crypto';
import { readFileSync, writeFileSync, mkdirSync, existsSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const repoRoot = path.resolve(here, '../..');
const arg = (name, def) => {
  const i = process.argv.indexOf(name);
  return i > 0 ? process.argv[i + 1] : def;
};
const goldenPath = path.resolve(repoRoot, arg('--golden', 'tools/tuner/golden.json'));
const outPath = path.resolve(repoRoot, arg('--out', 'tools/tuner/tile-proxy-tuner.html'));

const read = (p) => readFileSync(path.join(here, p), 'utf8');
const css = read('src/styles.css');
const js = [read('src/synth.js'), read('src/ops.js'), read('src/app.js')].join('\n');

const data = {
  golden: existsSync(goldenPath) ? JSON.parse(readFileSync(goldenPath, 'utf8')) : null,
};
// JSON inside <script type="application/json">: neutralise "</script" and "<!--"
const dataText = JSON.stringify(data).replace(/</g, '\\u003c');

const sha = (text) => `'sha256-${createHash('sha256').update(text, 'utf8').digest('base64')}'`;
const csp = [
  "default-src 'none'",
  `script-src ${sha(js)}`,
  `style-src ${sha(css)}`,
  'img-src data: blob:',
  "connect-src 'none'",
  "font-src 'none'",
  "media-src 'none'",
  "object-src 'none'",
  "worker-src 'none'",
  "base-uri 'none'",
  "form-action 'none'",
].join('; ');

let html = read('template.html');
const replaceOnce = (needle, value) => {
  const i = html.indexOf(needle);
  if (i < 0) throw new Error(`template placeholder missing: ${needle}`);
  html = html.slice(0, i) + value + html.slice(i + needle.length);
};
replaceOnce('%%CSP%%', csp);
replaceOnce('/*%%STYLES%%*/', css);
replaceOnce('%%DATA%%', dataText);
replaceOnce('//%%SCRIPT%%', js);

mkdirSync(path.dirname(outPath), { recursive: true });
writeFileSync(outPath, html, 'utf8');
console.log(`wrote ${path.relative(repoRoot, outPath)} (${(html.length / 1024).toFixed(1)} KiB, golden ${data.golden ? data.golden.cases.length + ' cases' : 'missing'})`);
