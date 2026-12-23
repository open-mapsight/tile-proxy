/* Raster-op pipeline — exact JavaScript twin of OpenMapsight\TileProxy\Ops\ColorKeyOp.
 * Uses PHP GD pixel words with 7-bit alpha (0 = opaque, 127 = transparent). */
(function (root) {
  'use strict';

  const ALPHA_MAX = 127;

  const red = (p) => (p >>> 16) & 0xff;
  const green = (p) => (p >>> 8) & 0xff;
  const blue = (p) => p & 0xff;
  const alpha = (p) => (p >>> 24) & 0x7f;
  const pack = (r, g, b, a) => ((a << 24) | (r << 16) | (g << 8) | b) >>> 0;
  const a7ToA8 = (a7) => 255 - ((a7 << 1) + (a7 >> 6));
  const a8ToA7 = (a8) => ALPHA_MAX - (a8 >> 1);

  /* PHP casts used by ColorKeyOp::parseOptions() */
  function phpInt(v) {
    if (v === null || v === undefined || v === false) return 0;
    if (v === true) return 1;
    if (typeof v === 'number') return Number.isFinite(v) ? Math.trunc(v) : 0;
    const m = /^\s*([+-]?\d+(\.\d*)?([eE][+-]?\d+)?)/.exec(String(v));
    return m ? Math.trunc(Number(m[1])) : 0;
  }
  function phpBool(v) {
    if (Array.isArray(v)) return v.length > 0;
    if (typeof v === 'string') return v !== '' && v !== '0';
    return Boolean(v);
  }

  function parseHex(v) {
    if (typeof v !== 'string' || !/^#[0-9a-fA-F]{6}$/.test(v)) return null;
    return [parseInt(v.slice(1, 3), 16), parseInt(v.slice(3, 5), 16), parseInt(v.slice(5, 7), 16)];
  }
  function parseHexList(raw, what) {
    const list = Array.isArray(raw) ? raw : raw && typeof raw === 'object' ? Object.values(raw) : null;
    if (!list) throw new Error(`${what} must be a list`);
    return list.map((c) => {
      const p = parseHex(c);
      if (!p) throw new Error(`${what} must be #RRGGBB`);
      return p;
    });
  }

  function colorKeyOptions(cfg) {
    let colors;
    try {
      colors = parseHexList(cfg.colors ?? [], 'colorKey colors');
    } catch (e) {
      throw new Error('colorKey colors must be #RRGGBB');
    }
    const fuzz = phpInt(cfg.fuzz ?? 0);
    const fromEdges = cfg.fromEdges == null ? true : phpBool(cfg.fromEdges);
    const soft = cfg.soft == null ? false : phpBool(cfg.soft);
    const feather = cfg.feather == null ? 0 : phpInt(cfg.feather);
    if (feather < 0) throw new Error('colorKey feather must be >= 0');
    let protect = null;
    if (cfg.protectDarkerThan != null) {
      protect = phpInt(cfg.protectDarkerThan);
      if (protect < 0 || protect > 255) throw new Error('colorKey protectDarkerThan must be 0-255');
    }
    return { colors, fuzz, fromEdges, soft, feather, protect };
  }

  function minChebyshev(r, g, b, colors) {
    let best = 255;
    for (const c of colors) {
      const d = Math.max(Math.abs(r - c[0]), Math.abs(g - c[1]), Math.abs(b - c[2]));
      if (d < best) best = d;
    }
    return best;
  }

  function isKeyPixel(p, colors, fuzz) {
    if (alpha(p) >= ALPHA_MAX) return false;
    return minChebyshev(red(p), green(p), blue(p), colors) <= fuzz;
  }

  function softGdAlpha(distance, fuzz) {
    if (distance === 0) return ALPHA_MAX;
    if (fuzz <= 0 || distance >= fuzz) return 0;
    return Math.round((1.0 - distance / fuzz) * 127.0);
  }

  function globalTargets(img, o) {
    const out = [];
    for (let i = 0; i < img.px.length; i++) if (isKeyPixel(img.px[i], o.colors, o.fuzz)) out.push(i);
    return out;
  }

  function edgeFloodTargets(img, o) {
    const w = img.width, h = img.height, px = img.px;
    const visited = new Uint8Array(px.length);
    const queue = [];
    const enqueue = (x, y) => {
      if (x < 0 || y < 0 || x >= w || y >= h) return;
      const i = y * w + x;
      if (visited[i]) return;
      visited[i] = 1;
      queue.push(i);
    };
    const key = (x, y) => isKeyPixel(px[y * w + x], o.colors, o.fuzz);
    for (let x = 0; x < w; x++) {
      if (key(x, 0)) enqueue(x, 0);
      if (key(x, h - 1)) enqueue(x, h - 1);
    }
    for (let y = 0; y < h; y++) {
      if (key(0, y)) enqueue(0, y);
      if (key(w - 1, y)) enqueue(w - 1, y);
    }
    for (let y = 0; y < h; y++) {
      for (let x = 0; x < w; x++) {
        if (alpha(px[y * w + x]) < ALPHA_MAX) continue;
        enqueue(x + 1, y);
        enqueue(x - 1, y);
        enqueue(x, y + 1);
        enqueue(x, y - 1);
      }
    }
    const targets = [];
    for (let head = 0; head < queue.length; head++) {
      const i = queue[head];
      const x = i % w, y = (i - x) / w;
      if (!key(x, y)) continue;
      targets.push(i);
      const nb = [[1, 0], [-1, 0], [0, 1], [0, -1]];
      for (const [dx, dy] of nb) {
        const nx = x + dx, ny = y + dy;
        if (nx < 0 || ny < 0 || nx >= w || ny >= h) continue;
        const ni = ny * w + nx;
        if (visited[ni] || !key(nx, ny)) continue;
        visited[ni] = 1;
        queue.push(ni);
      }
    }
    return targets;
  }

  function featherAlpha(img, passes) {
    const w = img.width, h = img.height;
    let opacity = new Int32Array(img.px.length);
    for (let i = 0; i < img.px.length; i++) opacity[i] = ALPHA_MAX - alpha(img.px[i]);
    let next = new Int32Array(opacity);
    for (let p = 0; p < passes; p++) {
      for (let y = 0; y < h; y++) {
        for (let x = 0; x < w; x++) {
          let sum = 0;
          for (let dy = -1; dy <= 1; dy++) {
            const ny = Math.min(Math.max(y + dy, 0), h - 1);
            for (let dx = -1; dx <= 1; dx++) {
              const nx = Math.min(Math.max(x + dx, 0), w - 1);
              const k = Math.abs(dx) + Math.abs(dy);
              sum += opacity[ny * w + nx] * (k === 0 ? 4 : k === 1 ? 2 : 1);
            }
          }
          next[y * w + x] = Math.floor((sum + 8) / 16);
        }
      }
      const t = opacity; opacity = next; next = t;
    }
    for (let i = 0; i < img.px.length; i++) {
      const p = img.px[i];
      img.px[i] = pack(red(p), green(p), blue(p), ALPHA_MAX - opacity[i]);
    }
  }

  function protectDark(img, maxLum) {
    for (let i = 0; i < img.px.length; i++) {
      const p = img.px[i];
      const a = alpha(p);
      if (a === 0 || a === ALPHA_MAX) continue;
      const lum = Math.floor((red(p) * 299 + green(p) * 587 + blue(p) * 114) / 1000);
      if (lum > maxLum) continue;
      img.px[i] = pack(red(p), green(p), blue(p), 0);
    }
  }

  function colorKey(img, o) {
    if (!o.colors.length) throw new Error('colorKey requires `colors`');
    const targets = o.fromEdges ? edgeFloodTargets(img, o) : globalTargets(img, o);
    for (const i of targets) {
      const p = img.px[i];
      const r = red(p), g = green(p), b = blue(p);
      const a = o.soft ? softGdAlpha(minChebyshev(r, g, b, o.colors), o.fuzz) : ALPHA_MAX;
      img.px[i] = pack(r, g, b, a);
    }
    if (o.feather > 0) featherAlpha(img, o.feather);
    if (o.protect !== null) protectDark(img, o.protect);
  }

  /** Parse one op config -> apply(img) closure (throws the PHP error text). */
  function parseOp(cfg) {
    const op = cfg && cfg.op;
    switch (op) {
      case 'colorKey': {
        const o = colorKeyOptions(cfg);
        return (img) => colorKey(img, o);
      }
      case 'colorFilter':
        throw new Error('colorFilter runs on Imagick in PHP; this tuner previews GD colorKey ops');
      default:
        throw new Error(`No op handler for \`${op}\``);
    }
  }

  function cloneImage(img) {
    return { width: img.width, height: img.height, px: new Uint32Array(img.px) };
  }

  function applyOps(img, list) {
    for (const cfg of list) parseOp(cfg)(img);
    return img;
  }

  function fromRgba8(width, height, rgba) {
    const px = new Uint32Array(width * height);
    for (let i = 0; i < px.length; i++) {
      px[i] = pack(rgba[i * 4], rgba[i * 4 + 1], rgba[i * 4 + 2], a8ToA7(rgba[i * 4 + 3]));
    }
    return { width, height, px };
  }

  function toRgba8(img) {
    const out = new Uint8Array(img.px.length * 4);
    for (let i = 0; i < img.px.length; i++) {
      const p = img.px[i];
      out[i * 4] = red(p);
      out[i * 4 + 1] = green(p);
      out[i * 4 + 2] = blue(p);
      out[i * 4 + 3] = a7ToA8(alpha(p));
    }
    return out;
  }

  function alphaCounts(img) {
    let transparent = 0, partial = 0;
    for (let i = 0; i < img.px.length; i++) {
      const a = alpha(img.px[i]);
      if (a === ALPHA_MAX) transparent++;
      else if (a > 0) partial++;
    }
    return { transparent, partial };
  }

  /* --- SHA-256 (FIPS 180-4), for golden-hash checks without crypto.subtle --- */
  const K = new Uint32Array([
    0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
    0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
    0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
    0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
    0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
    0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
    0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
    0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2,
  ]);
  function sha256Hex(bytes) {
    const len = bytes.length;
    const total = Math.ceil((len + 9) / 64) * 64;
    const buf = new Uint8Array(total);
    buf.set(bytes);
    buf[len] = 0x80;
    const bits = len * 8;
    const dv = new DataView(buf.buffer);
    dv.setUint32(total - 8, Math.floor(bits / 0x100000000));
    dv.setUint32(total - 4, bits >>> 0);
    const H = new Uint32Array([0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19]);
    const W = new Uint32Array(64);
    const rotr = (x, n) => (x >>> n) | (x << (32 - n));
    for (let off = 0; off < total; off += 64) {
      for (let t = 0; t < 16; t++) W[t] = dv.getUint32(off + t * 4);
      for (let t = 16; t < 64; t++) {
        const s0 = rotr(W[t - 15], 7) ^ rotr(W[t - 15], 18) ^ (W[t - 15] >>> 3);
        const s1 = rotr(W[t - 2], 17) ^ rotr(W[t - 2], 19) ^ (W[t - 2] >>> 10);
        W[t] = (W[t - 16] + s0 + W[t - 7] + s1) >>> 0;
      }
      let [a, b, c, d, e, f, g, h] = H;
      for (let t = 0; t < 64; t++) {
        const S1 = rotr(e, 6) ^ rotr(e, 11) ^ rotr(e, 25);
        const ch = (e & f) ^ (~e & g);
        const t1 = (h + S1 + ch + K[t] + W[t]) >>> 0;
        const S0 = rotr(a, 2) ^ rotr(a, 13) ^ rotr(a, 22);
        const maj = (a & b) ^ (a & c) ^ (b & c);
        const t2 = (S0 + maj) >>> 0;
        h = g; g = f; f = e; e = (d + t1) >>> 0; d = c; c = b; b = a; a = (t1 + t2) >>> 0;
      }
      H[0] += a; H[1] += b; H[2] += c; H[3] += d; H[4] += e; H[5] += f; H[6] += g; H[7] += h;
    }
    return Array.from(H, (x) => x.toString(16).padStart(8, '0')).join('');
  }

  const api = {
    ALPHA_MAX, red, green, blue, alpha, pack, a7ToA8, a8ToA7,
    parseHex, colorKeyOptions, softGdAlpha, parseOp, applyOps, cloneImage, fromRgba8, toRgba8, alphaCounts, sha256Hex,
  };
  if (typeof module === 'object' && module.exports) module.exports = api;
  else root.TPOps = api;
})(typeof globalThis !== 'undefined' ? globalThis : this);
