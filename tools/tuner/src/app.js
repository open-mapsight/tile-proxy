/* tile-proxy colorKey tuner UI. Depends on TPSynth (synth.js) and TPOps (ops.js).
 * No network, no storage beyond an optional theme preference. */
(function () {
  'use strict';
  const S = window.TPSynth;
  const O = window.TPOps;
  const DATA = JSON.parse(document.getElementById('tp-data').textContent);

  // ---------- tiny DOM helpers ----------
  function h(tag, attrs, ...kids) {
    const el = document.createElement(tag);
    for (const [k, v] of Object.entries(attrs || {})) {
      if (v === false || v == null) continue;
      if (k === 'class') el.className = v;
      else if (k === 'text') el.textContent = v;
      else if (k.startsWith('on')) el.addEventListener(k.slice(2), v);
      else el.setAttribute(k, v === true ? '' : String(v));
    }
    for (const kid of kids.flat()) {
      if (kid == null || kid === false) continue;
      el.append(kid instanceof Node ? kid : String(kid));
    }
    return el;
  }
  const $ = (id) => document.getElementById(id);
  const hex2 = (n) => n.toString(16).padStart(2, '0');
  const rgbHex = (r, g, b) => `#${hex2(r)}${hex2(g)}${hex2(b)}`;

  // ---------- theme ----------
  const THEMES = ['auto', 'light', 'dark'];
  let theme = 'auto';
  try { theme = localStorage.getItem('tp-theme') || 'auto'; } catch (e) { /* storage unavailable */ }
  if (!THEMES.includes(theme)) theme = 'auto';
  function applyTheme() {
    if (theme === 'auto') document.documentElement.removeAttribute('data-theme');
    else document.documentElement.setAttribute('data-theme', theme);
    $('theme-btn').textContent = `Theme: ${theme}`;
    try { localStorage.setItem('tp-theme', theme); } catch (e) { /* ignore */ }
  }
  $('theme-btn').addEventListener('click', () => {
    theme = THEMES[(THEMES.indexOf(theme) + 1) % THEMES.length];
    applyTheme();
  });
  applyTheme();

  // =====================================================================
  // Tuner
  // =====================================================================
  const defaultColorKey = () => ({ op: 'colorKey', colors: ['#ffffff'], fuzz: 8, fromEdges: false, soft: true, feather: 1 });
  const OP_HELP = 'Knock out key colours (PHP ColorKeyOp): Chebyshev distance <= fuzz, flood from tile edges or global, optional soft alpha ramp, feather blur, and dark-ink protection.';
  const PRESETS = [
    { id: 'readme-ink', name: 'README "stadtplan ink" overlay', ops: [{ op: 'colorKey', colors: ['#ffffff', '#fff8bd', '#d0d0d0'], fuzz: 8, fromEdges: false, soft: true, feather: 2, protectDarkerThan: 80 }] },
    { id: 'land', name: 'Hard edge-flood of land', ops: [{ op: 'colorKey', colors: ['#f2efe9'], fuzz: 6 }] },
    { id: 'aerial-nodata', name: 'README aerial nodata (#000000)', ops: [{ op: 'colorKey', colors: ['#000000'], fuzz: 8 }] },
    { id: 'soft24', name: 'Soft global key, fuzz 24', ops: [{ op: 'colorKey', colors: ['#ffffff', '#fff8bd'], fuzz: 24, fromEdges: false, soft: true }] },
    { id: 'none', name: 'No ops (source tile)', ops: [] },
  ];

  const state = {
    zoom: 15,
    backdrop: 'aerial',
    split: 50,
    ops: JSON.parse(JSON.stringify(PRESETS[0].ops)),
    preset: 'readme-ink',
    selected: 0,
    eyedrop: false,
    prefix: 'ink',
    customTile: null, // { name, img } when a local image is loaded
  };
  const COLS = 3, ROWS = 2, T = 256;
  const baseCache = new Map();
  let processed = [];
  let lastError = null;

  function viewTiles(z) {
    const [cx, cy] = S.centerTile(z);
    const out = [];
    for (let r = 0; r < ROWS; r++) for (let c = 0; c < COLS; c++) out.push({ x: cx - 1 + c, y: cy - 1 + r, col: c, row: r });
    return out;
  }
  function baseTiles(z) {
    if (state.customTile) {
      return [{ x: 0, y: 0, col: 0, row: 0, img: state.customTile.img, label: state.customTile.name }];
    }
    if (!baseCache.has(z)) {
      baseCache.set(z, viewTiles(z).map((t) => ({ ...t, img: S.renderTile(z, t.x, t.y) })));
    }
    return baseCache.get(z);
  }

  function resizeCanvases(w, hPx) {
    for (const id of ['cv-before', 'cv-after']) {
      const c = $(id);
      if (c.width !== w || c.height !== hPx) { c.width = w; c.height = hPx; }
    }
  }

  function drawTiles(canvas, list, key) {
    const ctx = canvas.getContext('2d');
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    for (const t of list) {
      const img = t[key];
      const rgba = O.toRgba8(img);
      ctx.putImageData(new ImageData(new Uint8ClampedArray(rgba.buffer), img.width, img.height), t.col * T, t.row * T);
    }
  }

  let pending = false;
  function schedule() {
    if (pending) return;
    pending = true;
    requestAnimationFrame(() => { pending = false; renderPreview(); });
  }

  function renderPreview() {
    const base = baseTiles(state.zoom);
    const canvasW = state.customTile ? state.customTile.img.width : COLS * T;
    const canvasH = state.customTile ? state.customTile.img.height : ROWS * T;
    resizeCanvases(canvasW, canvasH);
    const t0 = performance.now();
    lastError = null;
    try {
      processed = base.map((t) => ({ ...t, out: O.applyOps(O.cloneImage(t.img), state.ops) }));
    } catch (e) {
      lastError = e.message;
      processed = base.map((t) => ({ ...t, out: t.img }));
    }
    const ms = performance.now() - t0;
    drawTiles($('cv-before'), base, 'img');
    drawTiles($('cv-after'), processed, 'out');
    let tr = 0, pa = 0, total = 0;
    for (const p of processed) {
      const c = O.alphaCounts(p.out);
      tr += c.transparent;
      pa += c.partial;
      total += p.out.px.length;
    }
    const st = $('stats');
    st.replaceChildren(
      h('span', {}, 'transparent ', h('b', { text: `${((tr / total) * 100).toFixed(1)}%` })),
      h('span', {}, 'partial alpha ', h('b', { text: `${((pa / total) * 100).toFixed(1)}%` })),
      h('span', {}, 'pipeline ', h('b', { text: `${ms.toFixed(0)} ms` }),
        state.customTile
          ? ` for ${state.customTile.name} (${state.customTile.img.width}x${state.customTile.img.height})`
          : ` for ${processed.length} tiles, each processed on its own like tile-proxy`),
    );
    $('op-error').textContent = lastError ? `Warning: ${lastError}` : '';
    renderExport();
  }

  // ---------- controls ----------
  function slider(label, value, min, max, step, onInput, unit) {
    const num = h('input', { type: 'number', min, max, step, value, 'aria-label': `${label} value` });
    const rng = h('input', { type: 'range', min, max, step, value, 'aria-label': label });
    const shown = h('span', { text: `${value}${unit || ''}` });
    const set = (v) => {
      let n = Number(v);
      if (!Number.isFinite(n)) return;
      n = Math.min(max, Math.max(min, Math.round(n)));
      rng.value = n; num.value = n; shown.textContent = `${n}${unit || ''}`;
      onInput(n);
    };
    rng.addEventListener('input', () => set(rng.value));
    num.addEventListener('change', () => set(num.value));
    return h('div', { class: 'slider' }, h('div', { class: 'k' }, h('span', { text: label }), shown), rng, num);
  }

  function check(label, value, onChange) {
    const cb = h('input', { type: 'checkbox' });
    cb.checked = value;
    cb.addEventListener('change', () => onChange(cb.checked));
    return h('label', { class: 'check' }, cb, label);
  }

  function colorInput(value, onChange, label) {
    const pick = h('input', { type: 'color', value, 'aria-label': `${label} colour picker` });
    const txt = h('input', { type: 'text', value, 'aria-label': `${label} hex`, spellcheck: 'false' });
    pick.addEventListener('input', () => { txt.value = pick.value; onChange(pick.value); });
    txt.addEventListener('change', () => {
      const v = txt.value.trim();
      if (O.parseHex(v)) { pick.value = v.toLowerCase(); onChange(v.toLowerCase()); }
      else txt.value = pick.value;
    });
    return [pick, txt];
  }

  function colorList(op, key, label) {
    const box = h('div', { class: 'colors' });
    op[key].forEach((c, i) => {
      const [pick, txt] = colorInput(c, (v) => { op[key][i] = v; changed(); }, `${label} ${i + 1}`);
      const rm = h('button', { class: 'btn icon', type: 'button', 'aria-label': `Remove ${label} ${i + 1}`, text: '×',
        onclick: () => { op[key].splice(i, 1); changed(true); } });
      box.append(h('div', { class: 'color-row' }, pick, txt, op[key].length > 1 ? rm : null));
    });
    const add = h('button', { class: 'btn', type: 'button', text: '+ colour', onclick: () => { op[key].push('#ffffff'); changed(true); } });
    const drop = h('button', {
      class: 'btn', type: 'button', 'aria-pressed': String(state.eyedrop === true && state.ops[state.selected] === op),
      text: 'Pick from map', onclick: () => {
        const on = !(state.eyedrop && state.ops[state.selected] === op);
        state.eyedrop = on; state.selected = state.ops.indexOf(op);
        renderControls();
      },
    });
    return h('div', { class: 'field' }, h('span', { class: 'label', text: label }), box, h('div', { class: 'row' }, add, drop));
  }

  function opBody(op) {
    const b = [];
    if (op.op === 'colorKey') {
      b.push(colorList(op, 'colors', 'Key colours'));
      b.push(slider('fuzz (Chebyshev distance)', op.fuzz ?? 0, 0, 96, 1, (v) => { op.fuzz = v; changed(); }));
      b.push(check('fromEdges: flood from tile border (default)', op.fromEdges !== false, (v) => { if (v) delete op.fromEdges; else op.fromEdges = false; changed(); }));
      b.push(check('soft: alpha ramps with distance', !!op.soft, (v) => { if (v) op.soft = true; else delete op.soft; changed(); }));
      b.push(slider('feather (blur passes)', op.feather ?? 0, 0, 6, 1, (v) => { if (v) op.feather = v; else delete op.feather; changed(); }));
      b.push(check('protectDarkerThan: keep dark ink opaque', op.protectDarkerThan != null, (v) => { if (v) op.protectDarkerThan = 80; else delete op.protectDarkerThan; changed(true); }));
      if (op.protectDarkerThan != null) b.push(slider('protect luminance <=', op.protectDarkerThan, 0, 255, 1, (v) => { op.protectDarkerThan = v; changed(); }));
      b.push(h('p', { class: 'hint', text: OP_HELP }));
    } else {
      b.push(h('p', { class: 'err', text: `Unsupported op ${op.op}` }));
    }
    return b;
  }

  function changed(rebuild) {
    state.preset = 'custom';
    $('preset').value = 'custom';
    if (rebuild) renderControls();
    schedule();
  }

  function renderControls() {
    const list = $('op-list');
    list.replaceChildren();
    state.ops.forEach((op, i) => {
      const move = (d) => {
        const j = i + d;
        if (j < 0 || j >= state.ops.length) return;
        [state.ops[i], state.ops[j]] = [state.ops[j], state.ops[i]];
        state.selected = j;
        changed(true);
      };
      const head = h('div', { class: 'op-head' },
        h('span', { class: 'name', text: `${i + 1}. ${op.op}` }),
        h('span', { class: 'badge php', text: 'ColorKeyOp' }),
        h('button', { class: 'btn icon', type: 'button', 'aria-label': 'Move up', text: '↑', disabled: i === 0, onclick: () => move(-1) }),
        h('button', { class: 'btn icon', type: 'button', 'aria-label': 'Move down', text: '↓', disabled: i === state.ops.length - 1, onclick: () => move(1) }),
        h('button', { class: 'btn icon', type: 'button', 'aria-label': `Remove ${op.op}`, text: '×', onclick: () => { state.ops.splice(i, 1); state.selected = 0; changed(true); } }),
      );
      const card = h('div', { class: `op${i === state.selected ? ' selected' : ''}` }, head, h('div', { class: 'op-body' }, opBody(op)));
      card.addEventListener('focusin', () => { if (state.selected !== i) { state.selected = i; list.querySelectorAll('.op').forEach((el, k) => el.classList.toggle('selected', k === i)); } });
      list.append(card);
    });
    if (!state.ops.length) list.append(h('p', { class: 'hint', text: 'Empty pipeline: the source tile is served unchanged.' }));
    $('stage').classList.toggle('eyedrop', state.eyedrop);
    $('eyedrop-hint').textContent = state.eyedrop ? 'Click the map to add the colour under the pointer to the highlighted colorKey op.' : '';
  }

  function fmtOp(op) {
    const parts = Object.entries(op).map(([k, v]) =>
      `${JSON.stringify(k)}: ${Array.isArray(v) ? `[${v.map((x) => JSON.stringify(x)).join(', ')}]` : JSON.stringify(v)}`);
    return `{${parts.join(', ')}}`;
  }

  function exportOps() {
    const prefixes = state.prefix.split(',').map((p) => p.trim()).filter(Boolean);
    return state.ops.map((op) => (prefixes.length ? { ...op, prefixes } : { ...op }));
  }

  function renderExport() {
    const ops = exportOps();
    const lines = [
      '// tile-proxy "ops" entries: paste after your src op (the one with cacheServerName/urls)',
      ...ops.map((o, i) => `${fmtOp(o)}${i < ops.length - 1 ? ',' : ''}`),
    ];
    $('snippet').textContent = lines.join('\n');
  }

  function copySnippet() {
    const text = $('snippet').textContent;
    const done = () => { $('copy-btn').textContent = 'Copied'; setTimeout(() => { $('copy-btn').textContent = 'Copy JSONC'; }, 1200); };
    const fallback = () => {
      const ta = h('textarea', {});
      ta.value = text;
      document.body.append(ta);
      ta.select();
      try { document.execCommand('copy'); done(); } catch (e) { /* ignore */ }
      ta.remove();
    };
    if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(text).then(done, fallback);
    else fallback();
  }

  function downloadCenterPng() {
    const t = state.customTile ? processed[0] : (processed.find((p) => p.col === 1 && p.row === 1) || processed[0]);
    if (!t) return;
    const w = t.out.width, hPx = t.out.height;
    const c = h('canvas', { width: w, height: hPx });
    c.getContext('2d').putImageData(new ImageData(new Uint8ClampedArray(O.toRgba8(t.out).buffer), w, hPx), 0, 0);
    c.toBlob((blob) => {
      if (!blob) return;
      const dl = state.customTile ? `keyed-${state.customTile.name.replace(/\.[^.]+$/, '')}.png` : `tile-z${state.zoom}-${t.x}-${t.y}.png`;
      const a = h('a', { href: URL.createObjectURL(blob), download: dl });
      document.body.append(a);
      a.click();
      setTimeout(() => { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
    }, 'image/png');
  }

  function loadCustomFile(file) {
    if (!file) return;
    const url = URL.createObjectURL(file);
    const imgEl = new Image();
    imgEl.onload = () => {
      const maxDim = 1024;
      const scale = Math.min(1, maxDim / Math.max(imgEl.naturalWidth || 1, imgEl.naturalHeight || 1));
      const w = Math.max(1, Math.round(imgEl.naturalWidth * scale));
      const hPx = Math.max(1, Math.round(imgEl.naturalHeight * scale));
      const c = h('canvas', { width: w, height: hPx });
      const ctx = c.getContext('2d');
      ctx.drawImage(imgEl, 0, 0, w, hPx);
      const id = ctx.getImageData(0, 0, w, hPx);
      URL.revokeObjectURL(url);
      state.customTile = { name: file.name, img: O.fromRgba8(w, hPx, id.data) };
      $('clear-file-btn').hidden = false;
      schedule();
    };
    imgEl.onerror = () => {
      URL.revokeObjectURL(url);
      $('op-error').textContent = `Could not decode image: ${file.name}`;
    };
    imgEl.src = url;
  }

  function importOps() {
    const raw = $('import-text').value;
    const msg = $('import-msg');
    try {
      const text = raw.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|\s)\/\/.*$/gm, '$1');
      let v = JSON.parse(text.trim().startsWith('{') && !/"ops"\s*:/.test(text) ? `[${text}]` : text);
      if (!Array.isArray(v)) v = Array.isArray(v.ops) ? v.ops : [v];
      const ops = v.filter((o) => o && typeof o === 'object' && o.op).map((o) => { const c = { ...o }; delete c.prefixes; return c; });
      ops.forEach((o) => O.parseOp(o));
      state.ops = ops;
      state.selected = 0;
      msg.className = 'hint';
      msg.textContent = `Imported ${ops.length} op(s).`;
      changed(true);
    } catch (e) {
      msg.className = 'err';
      msg.textContent = `Import failed: ${e.message}`;
    }
  }

  function setupTuner() {
    const presetSel = h('select', { id: 'preset', 'aria-label': 'Preset' },
      PRESETS.map((p) => h('option', { value: p.id, text: p.name })), h('option', { value: 'custom', text: 'Custom' }));
    presetSel.value = state.preset;
    presetSel.addEventListener('change', () => {
      const p = PRESETS.find((x) => x.id === presetSel.value);
      if (!p) return;
      state.ops = JSON.parse(JSON.stringify(p.ops));
      state.preset = p.id; state.selected = 0; state.eyedrop = false;
      renderControls(); schedule();
    });
    const addBtn = h('button', { class: 'btn primary', type: 'button', text: '+ Add colorKey pass', onclick: () => {
      state.ops.push(defaultColorKey());
      state.selected = state.ops.length - 1;
      changed(true);
    } });
    $('controls').replaceChildren(
      h('div', { class: 'field' }, h('label', { for: 'preset', text: 'Preset' }), presetSel),
      h('div', { class: 'field' }, h('span', { class: 'label', text: 'Pipeline (after the src op)' }), h('div', { class: 'op-list', id: 'op-list' })),
      h('div', { class: 'row' }, addBtn),
      h('p', { class: 'err', id: 'op-error', role: 'status' }),
      h('p', { class: 'hint', id: 'eyedrop-hint', role: 'status' }),
      h('details', {}, h('summary', { class: 'hint', text: 'Import ops JSON / JSONC' }),
        h('div', { class: 'field' },
          h('textarea', { id: 'import-text', rows: 5, spellcheck: 'false', 'aria-label': 'Ops JSON', placeholder: '[{"op": "colorKey", "colors": ["#ffffff"], "fuzz": 8}]' }),
          h('div', { class: 'row' }, h('button', { class: 'btn', type: 'button', text: 'Import', onclick: importOps }), h('span', { id: 'import-msg', class: 'hint' })))),
    );

    const seg = (name, options, get, set) => h('div', { class: 'seg', role: 'group', 'aria-label': name },
      options.map(([v, label]) => {
        const b = h('button', { type: 'button', 'aria-pressed': String(get() === v), text: label });
        b.addEventListener('click', () => { set(v); b.parentNode.querySelectorAll('button').forEach((x) => x.setAttribute('aria-pressed', String(x === b))); });
        return b;
      }));
    const splitR = h('input', { type: 'range', min: 0, max: 100, value: state.split, 'aria-label': 'Before/after split' });
    splitR.addEventListener('input', () => { state.split = Number(splitR.value); applySplit(); });
    const fileIn = h('input', { type: 'file', accept: 'image/png,image/webp,image/jpeg', hidden: true, 'aria-label': 'Load local tile image' });
    fileIn.addEventListener('change', () => { if (fileIn.files && fileIn.files[0]) loadCustomFile(fileIn.files[0]); fileIn.value = ''; });
    const loadBtn = h('button', { class: 'btn', type: 'button', text: 'Load tile PNG…', onclick: () => fileIn.click() });
    const clearBtn = h('button', { class: 'btn ghost', id: 'clear-file-btn', type: 'button', text: 'Use synthetic tiles', hidden: true, onclick: () => {
      state.customTile = null; clearBtn.hidden = true; schedule();
    } });

    $('preview-toolbar').replaceChildren(
      seg('Zoom', [[14, 'z14'], [15, 'z15'], [16, 'z16']], () => state.zoom, (v) => { state.customTile = null; clearBtn.hidden = true; state.zoom = v; schedule(); }),
      seg('Backdrop', [['checker', 'Checker'], ['white', 'White'], ['dark', 'Dark'], ['aerial', 'Aerial']], () => state.backdrop, (v) => { state.backdrop = v; applyBackdrop(); }),
      fileIn, loadBtn, clearBtn,
      h('label', { class: 'grow split-ctl hint' }, h('span', { text: 'before' }), splitR, h('span', { text: 'after' })),
    );

    const prefixIn = h('input', { type: 'text', value: state.prefix, 'aria-label': 'Limit to prefixes', placeholder: 'e.g. ink' });
    prefixIn.addEventListener('input', () => { state.prefix = prefixIn.value; renderExport(); });
    $('export').replaceChildren(
      h('div', { class: 'row' }, h('h3', { text: 'JSONC ops snippet' }), h('span', { class: 'badge php', text: 'ColorKeyOp' }),
        h('span', { class: 'hint', text: 'prefixes:' }), prefixIn,
        h('button', { class: 'btn primary', id: 'copy-btn', type: 'button', text: 'Copy JSONC', onclick: copySnippet }),
        h('button', { class: 'btn', type: 'button', text: 'Download PNG', onclick: downloadCenterPng })),
      h('pre', { id: 'snippet', tabindex: '0', 'aria-label': 'Exported ops' }),
      h('div', { class: 'parity-line', id: 'parity-line' }, h('span', { class: 'hint', text: 'Verifying parity against PHP ColorKeyOp golden hashes…' })),
    );

    const stage = $('stage');
    const locate = (ev) => {
      const r = stage.getBoundingClientRect();
      const cv = $('cv-before');
      const px = Math.floor(((ev.clientX - r.left) / r.width) * cv.width);
      const py = Math.floor(((ev.clientY - r.top) / r.height) * cv.height);
      if (px < 0 || py < 0 || px >= cv.width || py >= cv.height) return null;
      if (state.customTile) {
        const t = processed[0];
        if (!t) return null;
        return { t, i: py * t.img.width + px, lx: px, ly: py, tag: state.customTile.name };
      }
      const t = processed.find((p) => p.col === Math.floor(px / T) && p.row === Math.floor(py / T));
      if (!t) return null;
      const i = (py % T) * T + (px % T);
      return { t, i, lx: px % T, ly: py % T, tag: `z${state.zoom}/${t.x}/${t.y}` };
    };
    const desc = (p) => {
      const a7 = O.alpha(p);
      return [h('span', { class: 'swatch', 'data-rgb': '' }), ` ${rgbHex(O.red(p), O.green(p), O.blue(p))} · a7 ${a7}${a7 === 127 ? ' (transparent)' : a7 === 0 ? ' (opaque)' : ''}`];
    };
    stage.addEventListener('pointermove', (ev) => {
      const hit = locate(ev);
      const insp = $('inspector');
      if (!hit) { insp.replaceChildren(h('span', { class: 'hint', text: 'Hover the map to inspect pixels.' })); return; }
      const b = hit.t.img.px[hit.i], a = hit.t.out.px[hit.i];
      const bd = desc(b), ad = desc(a);
      bd[0].style.background = rgbHex(O.red(b), O.green(b), O.blue(b));
      ad[0].style.background = rgbHex(O.red(a), O.green(a), O.blue(a));
      ad[0].style.opacity = String(1 - O.alpha(a) / 127);
      insp.replaceChildren(
        h('span', { class: 'hint', text: `${hit.tag} px ${hit.lx},${hit.ly}` }),
        h('span', {}, 'before ', ...bd), h('span', {}, 'after ', ...ad));
    });
    stage.addEventListener('click', (ev) => {
      if (!state.eyedrop) return;
      const hit = locate(ev);
      const op = state.ops[state.selected];
      if (!hit || !op) return;
      const p = hit.t.img.px[hit.i];
      const c = rgbHex(O.red(p), O.green(p), O.blue(p));
      if (Array.isArray(op.colors) && !op.colors.includes(c)) op.colors.push(c);
      state.eyedrop = false;
      changed(true);
    });
    applyBackdrop();
    applySplit();
    renderControls();
  }

  function applyBackdrop() {
    const st = $('stage');
    st.classList.remove('checker', 'white', 'dark', 'aerial');
    st.classList.add(state.backdrop);
  }
  function applySplit() {
    $('cv-before').style.clipPath = `inset(0 ${100 - state.split}% 0 0)`;
    $('cv-after').style.clipPath = `inset(0 0 0 ${state.split}%)`;
    $('split-line').style.left = `calc(${state.split}% - 1px)`;
    $('tag-before').style.left = '8px';
    $('tag-after').style.right = '8px';
    $('tag-before').style.display = state.split > 8 ? '' : 'none';
    $('tag-after').style.display = state.split < 92 ? '' : 'none';
  }

  // Verify the browser pipeline against PHP ColorKeyOp golden hashes, off the first paint.
  function verifyGolden() {
    const g = DATA.golden;
    const line = $('parity-line');
    if (!g || !g.cases) { line.replaceChildren(h('span', { class: 'hint', text: 'No golden file embedded.' })); return; }
    const results = [];
    const tiles = new Map();
    const tileImg = (t) => {
      const k = `${t.z}/${t.x}/${t.y}`;
      if (!tiles.has(k)) tiles.set(k, S.renderTile(t.z, t.x, t.y));
      return tiles.get(k);
    };
    let tileOk = 0;
    const jobs = [
      ...g.tiles.map((t) => () => { if (O.sha256Hex(O.toRgba8(tileImg(t))) === t.rgbaSha256) tileOk++; }),
      ...g.cases.map((c) => () => {
        const img = O.applyOps(O.cloneImage(tileImg(c.tile)), c.ops);
        results.push({ name: c.name, ok: O.sha256Hex(O.toRgba8(img)) === c.rgbaSha256 });
      }),
    ];
    const step = () => {
      const job = jobs.shift();
      if (job) { job(); setTimeout(step, 0); return; }
      const ok = results.filter((r) => r.ok).length;
      const all = ok === results.length && tileOk === g.tiles.length;
      line.replaceChildren(
        h('span', { class: `badge ${all ? 'php' : 'bad'}`, text: all ? 'pixel-exact' : 'MISMATCH' }),
        h('span', { text: `PHP ColorKeyOp parity in this browser: ${tileOk}/${g.tiles.length} tiles and ${ok}/${results.length} cases hash identically (SHA-256 over RGBA8).` }),
        h('details', {}, h('summary', { class: 'hint', text: 'cases' }),
          h('ul', { class: 'notes' }, results.map((r) => h('li', { text: `${r.ok ? '✓' : '✗'} ${r.name}` })))),
      );
      document.body.dataset.parity = all ? 'ok' : 'fail';
    };
    setTimeout(step, 50);
  }

  setupTuner();
  requestAnimationFrame(() => {
    renderPreview();
    verifyGolden();
    document.body.dataset.ready = '1';
  });
})();
