# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [2.10.0] - 2026-12-23

### Added

- `upstreamCircuitBreaker` for raster sources and Mapbox styles: after repeated temporary failures, all PHP workers stop asking that upstream for a while, serve expired copies, and let a single request probe for recovery. Off by default.
- `upstreamFailureCache` for Mapbox styles: retry cooldowns for each asset, a shorter browser TTL for stale responses, 503 with `Retry-After` for missing assets, and validation of refreshed documents before they replace the cached copy. Off by default.
- `cacheServer404Ttl` and `cacheBrowser404Ttl` for raster sources and Mapbox styles: separate server and browser caching of upstream tile 404s. Off by default.
- `HttpResponse::$statusCode` and `HttpResponse::$retryAfter`, set by responses that use these options.

### Fixed

- `Proxy`: route `/fonts/` requests to the style proxy when one configuration defines both `ops` and `styles`. They reached the raster pipeline and were answered with 400, so the web font URLs in the proxied styles did not work. Without `mapAssetBasePath`, a raster endpoint whose own path starts with `/fonts/` now reaches the style proxy as well, as already for `/styles/`, `/tiles/`, `/sprites/`, `/glyphs/` and `/tilejson/`.

## [2.9.0] - 2026-12-23

### Added

- `cacheSharedReads` (default `true`): fresh raster cache hits are served under a shared lock, so concurrent requests for a hot tile no longer queue behind each other. Misses, refreshes, cooldowns and 404s still use the exclusive lock.

### Changed

- Contended cache locks are retried with exponential backoff from 0.5 ms to 10 ms instead of every 50 ms.
- 400 responses are sent as `text/plain; charset=UTF-8` with `X-Content-Type-Options: nosniff`, since their message can echo request input.

### Fixed

- Write raster tiles, map asset cache files and metadata atomically (temporary file plus `rename()`), so concurrent readers never see truncated tiles or half-written JSON.
- Reject raster `x`, `y` and `z` values that are not decimal integers with 400. Dot segments, backslashes and NUL bytes could create files outside the cache root and read `file://` upstream files outside the configured directory.
- Reject dot segments and NUL bytes in map asset upstream paths, which let crafted glyph and sprite URLs leave `allowedPathPrefixes`.
- Remove the empty lock file and directories left behind by a 404 for a missing upstream tile.
- `colorFilter`: avoid a division by zero for grey pixels in `rgbToHsl()`, and process every pixel of non-square images in `manipulatePixelsHsl()`.
- Throw a `RuntimeException` instead of a `ValueError` when `Utils::bytesToImage()` receives an empty body.

## [2.8.0] - 2026-11-20

### Added

- Document upstream failure handling and the `cacheServer4xxTtl`, `cacheServer5xxTtl` and `cacheBrowserTtlFail` options.
- Per-style `webfonts: false`, per-family disabling, and per-face `false` entries to control proxy font downloads.

### Changed

- Treat transport errors and timeouts, unexpected content types, empty bodies, undecodable images and HTTP 408, 425 and 429 like HTTP 5xx: retry after `cacheServer5xxTtl` and send the `cacheBrowserTtlFail` browser TTL. Previously these failures were retried on every request, and tiles missing a layer kept the full browser TTL.
- Lower a merged tile's browser TTL to the merge's `cacheBrowserTtlFail` when its sub-pipeline fails, and log the failure.
- Log HTTP 5xx responses and empty bodies from upstreams when logging is enabled.
- Only generate local `ol:webfonts` metadata when the style configuration sets `olWebfonts: true`; otherwise preserve upstream font metadata and renderer behavior.

### Fixed

- Do not cache image responses that cannot be decoded. They were checkpointed before decoding and then failed every request for that tile with HTTP 500 until the server TTL expired.
- Keep failure cooldowns recorded during a request that ends in an error.

## [2.7.0] - 2026-10-29

### Added

- Same-origin CSS/WOFF2 font proxy for allow-listed, version-pinned Fontsource faces, with selectable subsets and weight aliases.
- `mapFonts` style transform for reusing host fonts, including formatted text font stacks.

### Fixed

- Override style `ol:webfonts` metadata with a local fallback endpoint so OpenLayers does not silently request fonts from third-party CDNs.

## [2.6.1] - 2026-10-29

### Fixed

- Stop calling `imagedestroy()` in the `encode` op. It is deprecated in PHP 8.5 and has had no effect since PHP 8.0, so PHP 8.5 logged a deprecation for every re-encoded tile.

## [2.6.0] - 2026-10-22

### Added

- `setLayerProperties` vector style transform for selective recolouring, label/layout changes, filters and zoom ranges.
- Optional per-style `tileBounds` for regional vector tile extracts, advertised in TileJSON and inline style sources and checked before upstream access.

### Fixed

- Validate XYZ coordinates on vector tile routes before resolving or fetching upstream templates.
- Preserve explicit source attribution in rewritten TileJSON responses.

## [2.5.0] - 2026-10-08

### Added

- `cacheLockTimeout` to configure the raster cache lock wait independently of upstream HTTP timeouts.
- `CachePruner::prune()` for scheduled raster tile retention, including obsolete namespaces and unused metadata.

### Fixed

- Close cache lock handles on successful and failed requests, and retry when a cleaner replaces the metadata inode or removes an empty cache directory.
- Preserve checkpoints created by failed requests during pruning, and exclude shared Mapbox asset caches from raster cleanup.
- Handle concurrent directory removal and recreation during pruning, including caches with an empty namespace.

## [2.4.1] - 2026-08-28

### Fixed

- Retag the 2.4.0 colorKey options. Packagist `v2.4.0` was published against the previous commit.

## [2.4.0] - 2026-08-28

### Added

- `colorKey` options `soft` (distance-based alpha), `feather` (alpha blur, pixels), and `protectDarkerThan` (restore partial-alpha pixels darker than that luminance so labels stay crisp).

## [2.3.0] - 2026-08-26

### Added

- `colorKey` pipeline operation to make nodata fill colors transparent. Defaults to a flood from the tile edge and existing alpha so isolated interior matches stay put.

## [2.2.0] - 2026-08-26

### Added

- WMS `GetMap` sources for raster `src` operations. A `wms` block or `{bbox}` / `{bbox3857}` / `{bbox4326}` URL placeholders map public XYZ tiles onto an internal WMS layer.
- `encode` pipeline operation to re-encode tiles (JPEG/WebP/PNG) after fetch.

## [2.1.2] - 2026-06-26

### Changed

- Adopt MIT license and Contributor Covenant 3.0 code of conduct, matching the public Mapsight framework baseline.

## [2.1.1] - 2026-06-25

### Added

- `laxContentTypes` configuration for Mapbox style proxying. When enabled, vector tile and glyph fetches also accept
  `application/octet-stream` upstream responses. Supports a boolean or a list of additional MIME types per style.

## [2.1.0] - 2026-06-25

### Added

- Optional `prefixes` array on pipeline operations. When set, the operation runs only for listed tile prefixes.

## [2.0.0] - 2026-06-24

### Added

- Root-level `upstreamHttp` configuration for proxy, timeouts, redirects, and request headers. When set, it applies to tile source fetches and `MapboxStyleProxy` unless a `src` operation defines its own `upstreamHttp` block.
- `logErrors` configuration and optional PSR-3 logging via `Log::setLogger()` for upstream fetch warnings and request handler failures.
- `HttpResponse` value object with shared HTTP header/output handling.
- `Proxy` entry point for combined raster tile and Mapbox style asset configs.
- `MapboxStyleProxy::run()` for map asset requests with automatic response headers.
- `mapAssetBasePath` configuration for the URL prefix of proxied Mapbox/MapLibre style assets.

### Changed

- **Breaking:** tile source HTTP options use `upstreamHttp` instead of PHP `streamContext` (see migration below). Per-op overrides on `src` operations are still supported.
- **Breaking:** `publicBasePath` renamed to `mapAssetBasePath`. The old key still works as a fallback.
- `ext-imagick` is no longer a required dependency; install it only when using `colorFilter` ops (missing extension throws a clear runtime error).
- Upstream responses with an unexpected `Content-Type` are treated as fetch failures.
- Invalid JSONC config and failed cache file writes now throw exceptions instead of failing silently.
- `cacheBrowserTtlFail` on `src` ops defaults to 300 seconds when omitted.
- `Base::run()`, `MapboxStyleProxy::run()`, and `Proxy::run()` send HTTP responses through `HttpResponse::sendRequest()`.

### Removed

- Per-op `streamContext` on tile `src` operations (replaced by `upstreamHttp`).
- `debug` configuration option that printed exceptions in the browser response. Use `logErrors` or `Log::setLogger()` instead.
- `TileResponse` and `MapboxStyleProxyResponse` (replaced by `HttpResponse`).

### Migration from 1.x

Rename `streamContext` to `upstreamHttp` and convert PHP stream-context keys to Guzzle-style options. You can set shared defaults at the config root, keep per-`src` overrides, or both:

```jsonc
// before (1.x) — per-op only
"ops": [{
    "cacheServerName": "source-1",
    "urls": ["https://example.com/tiles/{z}/{x}/{y}.png"],
    "streamContext": {
        "http": {
            "proxy": "tcp://proxy.example.com:8080",
            "timeout": 30,
            "user_agent": "mapsight-tile-proxy"
        }
    }
}]

// after (2.x) — shared defaults at root
"upstreamHttp": {
    "proxy": "tcp://proxy.example.com:8080",
    "timeout": 30,
    "headers": {
        "User-Agent": "mapsight-tile-proxy"
    }
},
"ops": [{
    "cacheServerName": "source-1",
    "urls": ["https://example.com/tiles/{z}/{x}/{y}.png"]
}]

// after (2.x) — per-src override (same as 1.x, new format)
"upstreamHttp": {
    "timeout": 30,
    "headers": {
        "User-Agent": "mapsight-tile-proxy"
    }
},
"ops": [{
    "cacheServerName": "corp-tiles",
    "urls": ["https://tiles.internal.example/{z}/{x}/{y}.png"],
    "upstreamHttp": {
        "proxy": "tcp://corp-proxy.example.com:8080",
        "timeout": 30,
        "headers": {
            "User-Agent": "mapsight-tile-proxy"
        }
    }
}, {
    "cacheServerName": "public-tiles",
    "urls": ["https://tiles.example.com/{z}/{x}/{y}.png"]
}]
```

In the per-src example, `corp-tiles` uses its own `upstreamHttp` block; `public-tiles` inherits the root defaults. Use separate `src` operations (including in `merge` sub-pipelines) when different upstreams need different HTTP settings.

Use the same root `upstreamHttp` block for Mapbox style proxy deployments.

Replace `debug: true` with logging:

```jsonc
"logErrors": true
```

Or wire a PSR-3 logger in your bootstrap PHP before calling `Proxy::run()`, `Base::run()`, or `MapboxStyleProxy::run()`.

For combined tile and Mapbox style configs, prefer `Proxy::runFromJsonConfigFile()` over calling `Base` and `MapboxStyleProxy` separately.

Rename `publicBasePath` to `mapAssetBasePath` in Mapbox style configs. The old key still works in 2.0.

## [1.1.0] - 2026-06-22

### Added

- `MapboxStyleProxy` for proxying Mapbox/MapLibre style assets through same-origin URLs.
- `MapboxStyleProxyResponse` value object for proxied asset responses.
- Support for style JSON, TileJSON, vector tiles, sprites, and glyphs with allow-listed upstream hosts and path prefixes.
- Server-side style transforms: `removeLayersById`, `removeLayersByIdContains`, and `removeLayersByIdPrefixExcept`.
- Optional attribution metadata injection via style configuration.
- On-demand disk caching with configurable TTLs per resource type.
- README documentation and unit tests for the Mapbox style proxy.
- Opt-in basemap.de integration test (`RUN_BASEMAPDE_INTEGRATION_TESTS=1`).

## [1.0.2] - 2026-05-24

### Added

- Tests for README configuration examples.
- `.gitattributes` export rules for Composer archives.

### Changed

- Improved error handling when `cacheServerName` is missing.
- Documented tile layering and the `merge` operation in README.

### Fixed

- Miscellaneous cleanup and fixes.

## [1.0.1] - 2026-05-24

### Changed

- Cleanup, fixes, and README updates.

## [1.0.0] - 2026-05-24

### Added

- Initial release of the PHP tile proxy with operation pipeline, caching, and tests.

[Unreleased]: https://github.com/open-mapsight/tile-proxy/compare/v2.10.0...HEAD
[2.10.0]: https://github.com/open-mapsight/tile-proxy/compare/v2.9.0...v2.10.0
[2.9.0]: https://github.com/open-mapsight/tile-proxy/compare/v2.8.0...v2.9.0
[2.8.0]: https://github.com/open-mapsight/tile-proxy/compare/v2.7.0...v2.8.0
[2.7.0]: https://github.com/open-mapsight/tile-proxy/compare/v2.6.1...v2.7.0
[2.6.1]: https://github.com/open-mapsight/tile-proxy/compare/v2.6.0...v2.6.1
[2.6.0]: https://github.com/open-mapsight/tile-proxy/compare/v2.5.0...v2.6.0
[2.5.0]: https://github.com/open-mapsight/tile-proxy/compare/v2.4.1...v2.5.0
[2.4.1]: https://github.com/open-mapsight/tile-proxy/compare/v2.4.0...v2.4.1
[2.4.0]: https://github.com/open-mapsight/tile-proxy/compare/v2.3.0...v2.4.0
[2.3.0]: https://github.com/open-mapsight/tile-proxy/compare/v2.2.0...v2.3.0
[2.2.0]: https://github.com/open-mapsight/tile-proxy/compare/v2.1.2...v2.2.0
[2.1.2]: https://github.com/open-mapsight/tile-proxy/compare/v2.1.1...v2.1.2
[2.1.1]: https://github.com/open-mapsight/tile-proxy/compare/v2.1.0...v2.1.1
[2.1.0]: https://github.com/open-mapsight/tile-proxy/compare/v2.0.0...v2.1.0
[2.0.0]: https://github.com/open-mapsight/tile-proxy/compare/v1.1.0...v2.0.0
[1.1.0]: https://github.com/open-mapsight/tile-proxy/compare/v1.0.2...v1.1.0
[1.0.2]: https://github.com/open-mapsight/tile-proxy/compare/v1.0.1...v1.0.2
[1.0.1]: https://github.com/open-mapsight/tile-proxy/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/open-mapsight/tile-proxy/releases/tag/v1.0.0
