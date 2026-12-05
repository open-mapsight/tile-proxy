# `colorKey` Tuner

`tile-proxy-tuner.html` is a single-file, zero-network offline tool for tuning `colorKey` pipelines (`colors`, `fuzz`, `fromEdges`, `soft`, `feather`, `protectDarkerThan`) and exporting ready-to-paste JSONC `ops` config snippets.

Its JavaScript implementation (`src/ops.js`) mirrors PHP's `OpenMapsight\TileProxy\Ops\ColorKeyOp` using GD's 7-bit alpha model. You can preview against the built-in synthetic street-map tiles (`z14`–`z16`) or load any local tile PNG/WebP client-side.

## Use

Open [`tile-proxy-tuner.html`](tile-proxy-tuner.html) directly in a browser (`file://`, no web server or network required).

## Verify PHP parity & rebuild

Requires Node.js (stdlib only) and PHP with the `gd` extension:

```sh
node tools/tuner/verify-php-parity.mjs --write-golden
node tools/tuner/build.mjs
```

`verify-php-parity.mjs` runs both `src/ops.js` and `classes/Ops/ColorKeyOp.php` on the test cases and checks that every RGBA8 output hashes identically (SHA-256).
