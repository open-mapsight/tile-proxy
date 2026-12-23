#!/usr/bin/env node
// Verifies pixel-for-pixel SHA-256 parity between the browser tuner
// (tools/tuner/src/ops.js) and PHP's OpenMapsight\TileProxy\Ops\ColorKeyOp.
//   node tools/tuner/verify-php-parity.mjs [--write-golden]
import { createHash } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { readFileSync, writeFileSync, existsSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const repoRoot = path.resolve(here, '../..');
const require = createRequire(import.meta.url);
const S = require('./src/synth.js');
const O = require('./src/ops.js');

const writeGolden = process.argv.includes('--write-golden');
const goldenPath = path.join(here, 'golden.json');

const TILES = [
  { z: 13, x: 4335, y: 2696 },
  { z: 14, x: 8670, y: 5392 },
  { z: 15, x: 17340, y: 10785 },
  { z: 15, x: 17341, y: 10784 },
  { z: 16, x: 34683, y: 21569 },
];

const CASES = [
  {
    name: 'readme-stadtplan-ink',
    tile: { z: 15, x: 17341, y: 10784 },
    ops: [{ op: 'colorKey', colors: ['#ffffff', '#fff8bd', '#d0d0d0'], fuzz: 8, fromEdges: false, soft: true, feather: 2, protectDarkerThan: 80 }],
  },
  {
    name: 'hard-edge-flood-land',
    tile: { z: 15, x: 17341, y: 10784 },
    ops: [{ op: 'colorKey', colors: ['#f2efe9'], fuzz: 6 }],
  },
  {
    name: 'global-hard-key',
    tile: { z: 14, x: 8670, y: 5392 },
    ops: [{ op: 'colorKey', colors: ['#f2efe9', '#cdebb0'], fuzz: 4, fromEdges: false }],
  },
  {
    name: 'soft-global-fuzz-24',
    tile: { z: 15, x: 17340, y: 10785 },
    ops: [{ op: 'colorKey', colors: ['#ffffff', '#fff8bd'], fuzz: 24, fromEdges: false, soft: true }],
  },
  {
    name: 'edge-flood-soft-feather',
    tile: { z: 16, x: 34683, y: 21569 },
    ops: [{ op: 'colorKey', colors: ['#f2efe9'], fuzz: 12, fromEdges: true, soft: true, feather: 3 }],
  },
  {
    name: 'protect-dark-ink-zero-feather',
    tile: { z: 15, x: 17341, y: 10784 },
    ops: [{ op: 'colorKey', colors: ['#ffffff', '#d0d0d0'], fuzz: 32, fromEdges: false, soft: true, protectDarkerThan: 90 }],
  },
  {
    name: 'chained-edge-then-global',
    tile: { z: 14, x: 8670, y: 5392 },
    ops: [
      { op: 'colorKey', colors: ['#f2efe9'], fuzz: 6, fromEdges: true },
      { op: 'colorKey', colors: ['#ffffff', '#fff8bd'], fuzz: 8, fromEdges: false, soft: true, feather: 1, protectDarkerThan: 70 },
    ],
  },
];

const PHP_RUNNER = String.raw`
$repo = $argv[1];
require_once $repo . '/classes/Ops/OpHandler.php';
require_once $repo . '/classes/Ops/ColorKeyOp.php';

use OpenMapsight\TileProxy\Ops\ColorKeyOp;

$payload = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$w = (int)$payload['width'];
$h = (int)$payload['height'];
$raw = base64_decode($payload['rgbaBase64'], true);

$img = imagecreatetruecolor($w, $h);
imagealphablending($img, false);
imagesavealpha($img, true);

for ($y = 0; $y < $h; $y++) {
    for ($x = 0; $x < $w; $x++) {
        $off = ($y * $w + $x) * 4;
        $r = ord($raw[$off]);
        $g = ord($raw[$off + 1]);
        $b = ord($raw[$off + 2]);
        $a8 = ord($raw[$off + 3]);
        $a7 = 127 - ($a8 >> 1);
        imagesetpixel($img, $x, $y, imagecolorallocatealpha($img, $r, $g, $b, $a7));
    }
}

foreach ($payload['ops'] as $cfg) {
    ColorKeyOp::cutImage(
        $img,
        ColorKeyOp::parseColors($cfg['colors'] ?? []),
        (int)($cfg['fuzz'] ?? 0),
        (bool)($cfg['fromEdges'] ?? true),
        ColorKeyOp::parseOptions($cfg),
    );
}

$out = str_repeat("\0", $w * $h * 4);
for ($y = 0; $y < $h; $y++) {
    for ($x = 0; $x < $w; $x++) {
        $p = imagecolorat($img, $x, $y);
        $a7 = ($p >> 24) & 0x7f;
        $r = ($p >> 16) & 0xff;
        $g = ($p >> 8) & 0xff;
        $b = $p & 0xff;
        $a8 = 255 - (($a7 << 1) + ($a7 >> 6));
        $off = ($y * $w + $x) * 4;
        $out[$off] = chr($r);
        $out[$off + 1] = chr($g);
        $out[$off + 2] = chr($b);
        $out[$off + 3] = chr($a8);
    }
}
echo hash('sha256', $out);
`;

const sha = (bytes) => createHash('sha256').update(bytes).digest('hex');

function runPhp(img, ops) {
  const input = JSON.stringify({
    width: img.width,
    height: img.height,
    rgbaBase64: Buffer.from(O.toRgba8(img)).toString('base64'),
    ops,
  });
  return execFileSync('php', ['-r', PHP_RUNNER, '--', repoRoot], {
    input,
    encoding: 'utf8',
    maxBuffer: 4 * 1024 * 1024,
  }).trim();
}

let failures = 0;
function check(ok, label, detail) {
  console.log(`${ok ? 'OK  ' : 'FAIL'} ${label}${detail ? ' — ' + detail : ''}`);
  if (!ok) failures++;
}

const tileCache = new Map();
const tileEntries = [];
for (const t of TILES) {
  const img = S.renderTile(t.z, t.x, t.y);
  const rgba = O.toRgba8(img);
  const nodeHash = sha(rgba);
  const jsHash = O.sha256Hex(rgba);
  check(nodeHash === jsHash, `tile ${t.z}/${t.x}/${t.y} SHA-256 self-check`);
  tileCache.set(`${t.z}/${t.x}/${t.y}`, img);
  tileEntries.push({ ...t, rgbaSha256: nodeHash });
}

const caseEntries = [];
for (const c of CASES) {
  const base = tileCache.get(`${c.tile.z}/${c.tile.x}/${c.tile.y}`);
  const jsOut = O.applyOps(O.cloneImage(base), c.ops);
  const jsHash = sha(O.toRgba8(jsOut));
  const phpHash = runPhp(base, c.ops);
  check(jsHash === phpHash, `case ${c.name} (JS === PHP ColorKeyOp)`, jsHash === phpHash ? jsHash.slice(0, 12) : `js=${jsHash} php=${phpHash}`);
  caseEntries.push({ ...c, rgbaSha256: phpHash });
}

// Error-message parity checks
const err = (cfg) => { try { O.parseOp(cfg); return null; } catch (e) { return e.message; } };
check(err({ op: 'colorKey', colors: ['#fff'] }) === 'colorKey colors must be #RRGGBB', 'colorKey hex validation');
check(err({ op: 'colorKey', colors: ['#ffffff'], feather: -1 }) === 'colorKey feather must be >= 0', 'colorKey feather validation');
check(err({ op: 'colorKey', colors: ['#ffffff'], protectDarkerThan: 256 }) === 'colorKey protectDarkerThan must be 0-255', 'colorKey protectDarkerThan validation');
check(err({ op: 'nope' }) === 'No op handler for `nope`', 'unknown op rejection');

const golden = {
  generator: 'OpenMapsight\\TileProxy\\Ops\\ColorKeyOp (PHP GD)',
  alphaModel: 'GD 7-bit alpha, exported as RGBA8 with a8 = 255 - ((a7 << 1) + (a7 >> 6))',
  tiles: tileEntries,
  cases: caseEntries,
};

if (writeGolden && failures === 0) {
  writeFileSync(goldenPath, JSON.stringify(golden, null, 2) + '\n', 'utf8');
  console.log(`wrote ${path.relative(repoRoot, goldenPath)}`);
} else if (!writeGolden && existsSync(goldenPath)) {
  const existing = JSON.parse(readFileSync(goldenPath, 'utf8'));
  check(JSON.stringify(existing) === JSON.stringify(golden), 'tools/tuner/golden.json matches PHP output');
}

console.log(failures ? `\n${failures} parity failure(s)` : `\nparity OK: ${tileEntries.length} tiles + ${caseEntries.length} cases pixel-identical to PHP ColorKeyOp`);
process.exit(failures ? 1 : 0);
