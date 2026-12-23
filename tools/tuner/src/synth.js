/* Deterministic synthetic street-map tiles for offline colorKey tuning.
 * Uses only IEEE-754 + - * / sqrt floor and 32-bit integer hashing.
 * Pixels are GD words: (a7 << 24) | (r << 16) | (g << 8) | b, a7 0 = opaque. */
(function (root) {
  'use strict';

  const CX = 8879043.0;
  const CY = 5521755.0;
  const TILE = 256;

  const LAND = [242, 239, 233];
  const PARK = [205, 235, 176];
  const BUILDING = [217, 208, 201];
  const BUILDING_LINE = [196, 184, 174];
  const CASING = [208, 208, 208];
  const MINOR = [255, 255, 255];
  const PRIMARY = [255, 248, 189];
  const WATER = [170, 211, 223];
  const MOTORWAY = [233, 144, 160];
  const MOTORWAY_CASING = [194, 110, 125];
  const RAIL = [150, 150, 150];
  const INK = [51, 51, 51];
  const HALO = [255, 255, 255];

  const PARKS = [[-300, 1900, 700, 380], [2300, -700, 520, 650], [1250, 250, 260, 330], [-2600, 300, 600, 900]];
  const OKER = [[-900, 5200], [-1100, 3800], [-1350, 2600], [-1250, 1500], [-1180, 600], [-1220, -300],
    [-1050, -1200], [-700, -2000], [-450, -3000], [-600, -4200], [-500, -5600]];
  const BYPASS = [[-3700, -7000], [-3900, -2500], [-3850, 0], [-3600, 3000], [-3200, 7000]];
  const RAILWAY = [[-2600, 4600], [-600, 2600], [700, 2050], [2400, 1500], [5200, 1300]];
  const RADIALS = [[3, -4], [5, 1], [1, 5], [-4, 3], [-5, -1], [-1, -5]];

  const FONT = {
    A: [14, 17, 17, 31, 17, 17, 17], B: [30, 17, 17, 30, 17, 17, 30], C: [14, 17, 16, 16, 16, 17, 14],
    D: [30, 17, 17, 17, 17, 17, 30], E: [31, 16, 16, 30, 16, 16, 31], F: [31, 16, 16, 30, 16, 16, 16],
    G: [14, 17, 16, 23, 17, 17, 15], H: [17, 17, 17, 31, 17, 17, 17], I: [14, 4, 4, 4, 4, 4, 14],
    J: [7, 2, 2, 2, 2, 18, 12], K: [17, 18, 20, 24, 20, 18, 17], L: [16, 16, 16, 16, 16, 16, 31],
    M: [17, 27, 21, 21, 17, 17, 17], N: [17, 17, 25, 21, 19, 17, 17], O: [14, 17, 17, 17, 17, 17, 14],
    P: [30, 17, 17, 30, 16, 16, 16], Q: [14, 17, 17, 17, 21, 18, 13], R: [30, 17, 17, 30, 20, 18, 17],
    S: [15, 16, 16, 14, 1, 1, 30], T: [31, 4, 4, 4, 4, 4, 4], U: [17, 17, 17, 17, 17, 17, 14],
    V: [17, 17, 17, 17, 17, 10, 4], W: [17, 17, 17, 21, 21, 21, 10], X: [17, 17, 10, 4, 10, 17, 17],
    Y: [17, 17, 10, 4, 4, 4, 4], Z: [31, 1, 2, 4, 8, 16, 31], ' ': [0, 0, 0, 0, 0, 0, 0],
  };

  const LABELS = [
    ['BRAUNSCHWEIG', 0, -120, 0, 14],
    ['ALTSTADT', -150, 250, 15, 30],
    ['BURGPLATZ', 60, -280, 16, 30],
    ['OKER', -1260, 1400, 14, 30],
    ['BUERGERPARK', -300, 1900, 14, 30],
    ['WALLRING', 900, -820, 15, 30],
    ['HBF', 700, 2150, 14, 30],
    ['PRINZ ALBRECHT PARK', 2300, -700, 15, 30],
  ];

  function glyph(c) {
    return FONT[c] || FONT[' '];
  }

  function hash3(a, b, seed) {
    let h = (Math.imul(a, 374761393) + Math.imul(b, 668265263) + Math.imul(seed, 2246822519)) >>> 0;
    h = Math.imul(h ^ (h >>> 13), 1274126177) >>> 0;
    return (h ^ (h >>> 16)) >>> 0;
  }

  function cov(sd, pw) {
    const v = 0.5 - sd / pw;
    return v < 0 ? 0 : v > 1 ? 1 : v;
  }

  function blend(c, l, k) {
    if (k > 0) {
      c[0] += (l[0] - c[0]) * k;
      c[1] += (l[1] - c[1]) * k;
      c[2] += (l[2] - c[2]) * k;
    }
  }

  function polylineDist(px, py, pts) {
    let best = Infinity;
    for (let i = 0; i < pts.length - 1; i++) {
      const ax = pts[i][0];
      const ay = pts[i][1];
      const ex = pts[i + 1][0] - ax;
      const ey = pts[i + 1][1] - ay;
      const len2 = ex * ex + ey * ey;
      let t = ((px - ax) * ex + (py - ay) * ey) / len2;
      t = t < 0 ? 0 : t > 1 ? 1 : t;
      const qx = ax + t * ex;
      const qy = ay + t * ey;
      const ddx = px - qx;
      const ddy = py - qy;
      const d = Math.sqrt(ddx * ddx + ddy * ddy);
      if (d < best) best = d;
    }
    return best;
  }

  function ringRadius(dx, dy, a, b, oy) {
    const tx = dx / a;
    const ty = (dy - oy) / b;
    return Math.sqrt(tx * tx + ty * ty);
  }

  function zoomScale(z) {
    let s = 1.0;
    let i = z;
    while (i < 16) { s *= 2.0; i++; }
    while (i > 16) { s /= 2.0; i--; }
    return s;
  }

  function sample(dx, dy, pw) {
    const c = [LAND[0], LAND[1], LAND[2]];
    const re = ringRadius(dx, dy, 1150.0, 950.0, -60.0);
    const inner = re < 1.0;
    const sp = inner ? 110.0 : 180.0;
    let u, v;
    if (inner) {
      u = (4.0 * dx + 3.0 * dy) / 5.0;
      v = (-3.0 * dx + 4.0 * dy) / 5.0;
    } else {
      u = (12.0 * dx + 5.0 * dy) / 13.0;
      v = (-5.0 * dx + 12.0 * dy) / 13.0;
    }
    const iu = Math.floor(u / sp);
    const iv = Math.floor(v / sp);
    const fu = u - iu * sp;
    const fv = v - iv * sp;

    let park = 0.0;
    for (const p of PARKS) {
      const q = ringRadius(dx - p[0], dy - p[1], p[2], p[3], 0.0);
      const k = cov((q - 1.0) * Math.min(p[2], p[3]), pw);
      if (k > park) park = k;
    }

    const h = hash3(iu | 0, iv | 0, inner ? 7 : 3);
    if (h % 7 !== 0) {
      const m = 14.0 + ((h >>> 3) % 18);
      const half = sp / 2.0;
      let x0 = m, x1 = sp - m, y0 = m, y1 = sp - m;
      if (((h >>> 8) & 1) === 1) {
        if (fu < half) x1 = half - 4.0; else x0 = half + 4.0;
      }
      if (((h >>> 9) & 1) === 1) {
        if (fv < half) y1 = half - 4.0; else y0 = half + 4.0;
      }
      const cxr = (x0 + x1) / 2.0;
      const cyr = (y0 + y1) / 2.0;
      const qx = Math.abs(fu - cxr) - (x1 - x0) / 2.0;
      const qy = Math.abs(fv - cyr) - (y1 - y0) / 2.0;
      const ox = Math.max(qx, 0.0);
      const oy = Math.max(qy, 0.0);
      const sd = Math.sqrt(ox * ox + oy * oy) + Math.min(Math.max(qx, qy), 0.0);
      blend(c, BUILDING, cov(sd, pw) * (1.0 - park));
      blend(c, BUILDING_LINE, cov(Math.abs(sd) - 0.75, pw) * (1.0 - park));
    }

    blend(c, PARK, park);

    const du = Math.min(fu, sp - fu);
    const dv = Math.min(fv, sp - fv);
    const ds = Math.min(du, dv);
    blend(c, CASING, cov(ds - 8.5, pw) * (1.0 - park));
    blend(c, MINOR, cov(ds - 5.0, pw) * (1.0 - park));

    blend(c, RAIL, cov(polylineDist(dx, dy, RAILWAY) - 3.0, pw));

    const dw = polylineDist(dx, dy, OKER) - 26.0;
    const dring = Math.abs(re - 1.0) * 1000.0 - 22.0;
    blend(c, WATER, cov(Math.min(dw, dring), pw));

    const rw = ringRadius(dx, dy, 1330.0, 1120.0, -40.0);
    let dp = Math.abs(rw - 1.0) * 1225.0;
    for (const r of RADIALS) {
      const mag = Math.sqrt(r[0] * r[0] + r[1] * r[1]);
      const ux = r[0] / mag;
      const uy = r[1] / mag;
      const t = dx * ux + dy * uy;
      let d;
      if (t > 1000.0) {
        d = Math.abs(dx * uy - dy * ux);
      } else {
        const ex = dx - ux * 1000.0;
        const ey = dy - uy * 1000.0;
        d = Math.sqrt(ex * ex + ey * ey);
      }
      if (d < dp) dp = d;
    }
    blend(c, CASING, cov(dp - 14.5, pw));
    blend(c, PRIMARY, cov(dp - 10.0, pw));

    const dm = polylineDist(dx, dy, BYPASS);
    blend(c, MOTORWAY_CASING, cov(dm - 17.0, pw));
    blend(c, MOTORWAY, cov(dm - 13.0, pw));
    return c;
  }

  function quantize(v) {
    const f = Math.floor(v + 0.5);
    return f < 0 ? 0 : f > 255 ? 255 : f;
  }

  function placeLabels(z, scale) {
    const k = z >= 15 ? 2 : 1;
    return LABELS.filter((l) => z >= l[3] && z <= l[4]).map(([text, ax, ay]) => {
      const chars = Array.from(text).map(glyph);
      const w = chars.length * 6 * k - k;
      const gx = Math.floor((CX + ax) / scale);
      const gy = Math.floor((CY + ay) / scale);
      return { chars, x0: gx - Math.trunc(w / 2), y0: gy - Math.trunc((7 * k) / 2), w, k };
    });
  }

  function inkAt(l, gx, gy) {
    const lx = gx - l.x0;
    const ly = gy - l.y0;
    if (lx < 0 || ly < 0 || lx >= l.w || ly >= 7 * l.k) return false;
    const cell = 6 * l.k;
    const ci = Math.floor(lx / cell);
    const col = Math.floor((lx % cell) / l.k);
    if (col >= 5) return false;
    const row = Math.floor(ly / l.k);
    return ((l.chars[ci][row] >> (4 - col)) & 1) === 1;
  }

  /** Render tile (z, x, y) → { width, height, px: Uint32Array } (opaque GD words). */
  function renderTile(z, x, y) {
    const scale = zoomScale(z);
    const tx0 = x * TILE - 1;
    const ty0 = y * TILE - 1;
    const labels = placeLabels(z, scale).filter(
      (l) => l.x0 < tx0 + TILE + 2 && l.x0 + l.w > tx0 && l.y0 < ty0 + TILE + 2 && l.y0 + 7 * l.k > ty0,
    );
    const px = new Uint32Array(TILE * TILE);
    for (let py = 0; py < TILE; py++) {
      const gy = y * TILE + py;
      const dy = (gy + 0.5) * scale - CY;
      for (let pxi = 0; pxi < TILE; pxi++) {
        const gx = x * TILE + pxi;
        const dx = (gx + 0.5) * scale - CX;
        const c = sample(dx, dy, scale);
        let r = quantize(c[0]), g = quantize(c[1]), b = quantize(c[2]);
        if (labels.length) {
          if (labels.some((l) => inkAt(l, gx, gy))) {
            [r, g, b] = INK;
          } else {
            let halo = false;
            for (let ny = -1; ny <= 1 && !halo; ny++) {
              for (let nx = -1; nx <= 1; nx++) {
                if ((nx !== 0 || ny !== 0) && labels.some((l) => inkAt(l, gx + nx, gy + ny))) {
                  halo = true;
                  break;
                }
              }
            }
            if (halo) [r, g, b] = HALO;
          }
        }
        px[py * TILE + pxi] = (r << 16) | (g << 8) | b;
      }
    }
    return { width: TILE, height: TILE, px };
  }

  function centerTile(z) {
    const s = zoomScale(z);
    return [Math.floor(CX / s / TILE), Math.floor(CY / s / TILE)];
  }

  const api = { CX, CY, TILE, hash3, zoomScale, sample, renderTile, centerTile };
  if (typeof module === 'object' && module.exports) module.exports = api;
  else root.TPSynth = api;
})(typeof globalThis !== 'undefined' ? globalThis : this);
