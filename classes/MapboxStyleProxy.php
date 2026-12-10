<?php
declare(strict_types=1);

namespace OpenMapsight\TileProxy;

use RuntimeException;

class MapboxStyleProxy
{
    private const DEFAULT_CACHE_TTLS = [
        'style' => 86400,
        'tilejson' => 86400,
        'tile' => 604800,
        'sprite' => 2592000,
        'glyph' => 2592000,
        'font-css' => 2592000,
        'font' => 2592000,
    ];

    public static function run(array $cfg, string $requestPath): void
    {
        HttpResponse::sendRequest(
            $cfg,
            static fn () => self::handleRequest($cfg, $requestPath)
        );
    }

    public static function handleRequest(array $cfg, string $requestPath): HttpResponse
    {
        $basePath = Utils::mapAssetBasePath($cfg);
        $routePath = self::stripMapAssetBasePath($requestPath, $basePath);

        if (preg_match('#^styles/([^/]+)\.json$#', $routePath, $matches) === 1) {
            $styleName = rawurldecode($matches[1]);
            $style = self::loadUpstreamStyle($cfg, $styleName);
            $style = MapboxStyleTransforms::apply($style, self::getStyleCfg($cfg, $styleName));
            $style = self::rewriteStyle($cfg, $styleName, $style);

            return new HttpResponse(
                json_encode($style, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'application/json',
                self::getCacheTtl(self::getStyleCfg($cfg, $styleName), 'style'),
                null
            );
        }

        if (preg_match('#^tilejson/([^/]+)/([^/]+)\.json$#', $routePath, $matches) === 1) {
            $styleName = rawurldecode($matches[1]);
            $sourceName = rawurldecode($matches[2]);
            $source = self::getUpstreamSource($cfg, $styleName, $sourceName);

            if (empty($source['url']) || !is_string($source['url'])) {
                throw new UserException('Source "' . $sourceName . '" does not define a TileJSON URL');
            }

            $styleCfg = self::getStyleCfg($cfg, $styleName);
            $tileJsonUrl = $source['url'];
            $tileJson = self::decodeJson(self::fetchWithCache($cfg, $styleName, $styleCfg, 'tilejson', $tileJsonUrl));
            if (isset($source['attribution']) && is_string($source['attribution'])) {
                $tileJson['attribution'] = $source['attribution'];
            }
            $tileJson = self::rewriteTileJson($cfg, $styleName, $sourceName, $tileJson, $tileJsonUrl);

            return new HttpResponse(
                json_encode($tileJson, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'application/json',
                self::getCacheTtl($styleCfg, 'tilejson'),
                null
            );
        }

        if (preg_match('#^tiles/([^/]+)/([^/]+)/(\d+)/(\d+)/(\d+)/(\d+)\.pbf$#', $routePath, $matches) === 1) {
            $styleName = rawurldecode($matches[1]);
            $sourceName = rawurldecode($matches[2]);
            $tileIndex = (int)$matches[3];
            $z = $matches[4];
            $x = $matches[5];
            $y = $matches[6];
            $styleCfg = self::getStyleCfg($cfg, $styleName);
            self::assertTileAllowed($styleCfg, (int)$z, (int)$x, (int)$y);
            $tileUrl = self::getTileTemplate($cfg, $styleName, $sourceName, $tileIndex);
            $tileUrl = str_replace(['{z}', '{x}', '{y}'], [$z, $x, $y], $tileUrl);

            return new HttpResponse(
                self::fetchWithCache($cfg, $styleName, $styleCfg, 'tile', $tileUrl),
                'application/x-protobuf',
                self::getCacheTtl($styleCfg, 'tile'),
                null
            );
        }

        if (preg_match('#^sprites/([^/]+)/([A-Za-z0-9_-]+)(@[2-4]x)?\.(json|png)$#D', $routePath, $matches) === 1) {
            $styleName = rawurldecode($matches[1]);
            $spriteBaseUrl = self::base64UrlDecode($matches[2]);
            $scaleSuffix = $matches[3];
            $extension = $matches[4];
            $styleCfg = self::getStyleCfg($cfg, $styleName);

            return new HttpResponse(
                self::fetchWithCache($cfg, $styleName, $styleCfg, 'sprite', $spriteBaseUrl . $scaleSuffix . '.' . $extension),
                $extension === 'png' ? 'image/png' : 'application/json',
                self::getCacheTtl($styleCfg, 'sprite'),
                null
            );
        }

        if (preg_match('#^glyphs/([^/]+)/([A-Za-z0-9_-]+)/(.+)/([^/]+\.pbf)$#D', $routePath, $matches) === 1) {
            $styleName = rawurldecode($matches[1]);
            $glyphTemplate = self::base64UrlDecode($matches[2]);
            $fontstack = rawurldecode($matches[3]);
            $range = rawurldecode(substr($matches[4], 0, -4));
            $styleCfg = self::getStyleCfg($cfg, $styleName);
            $candidateUrls = [];

            foreach (self::resolveGlyphFontstackCandidates($styleCfg, $fontstack) as $candidateFontstack) {
                $glyphUrl = str_starts_with($glyphTemplate, 'file://')
                    ? str_replace(['{fontstack}', '{range}'], [$candidateFontstack, $range], $glyphTemplate)
                    : str_replace(['{fontstack}', '{range}'], [rawurlencode($candidateFontstack), rawurlencode($range)], $glyphTemplate);
                UpstreamUrlPolicy::assertAllowedUpstreamUrl($styleCfg, $glyphUrl);
                $candidateUrls[] = $glyphUrl;
            }

            return new HttpResponse(
                self::fetchFirstWithCache($cfg, $styleName, $styleCfg, 'glyph', $candidateUrls),
                'application/x-protobuf',
                self::getCacheTtl($styleCfg, 'glyph'),
                null
            );
        }

        if (preg_match('#^fonts/([^/]+)/([a-z0-9-]+)/([1-9]00)(-italic)?\.css$#D', $routePath, $matches) === 1) {
            $styleName = rawurldecode($matches[1]);
            $styleCfg = self::getStyleCfg($cfg, $styleName);
            $family = $matches[2];
            $variant = $matches[3] . ($matches[4] ?? '');
            $font = FontsourceFonts::configuration($styleCfg, $family, $variant);
            $css = '';
            if ($font !== null) {
                $url = FontsourceFonts::baseUrl($family, $font) . '/' . $font['variant'] . '.css';
                $css = FontsourceFonts::rewriteCss(
                    self::fetchWithCache($cfg, $styleName, $styleCfg, 'font-css', $url),
                    $family,
                    $variant,
                    $font,
                    self::publicUrl($cfg, 'fonts/' . rawurlencode($styleName) . '/' . $family)
                );
            }

            // Unknown faces deliberately fall back locally, never to the client's default CDN.
            return new HttpResponse($css, 'text/css', self::getCacheTtl($styleCfg, 'font-css'), null);
        }

        if (preg_match('#^fonts/([^/]+)/([a-z0-9-]+)/([a-z-]+)-([1-9]00)-(normal|italic)\.woff2$#D', $routePath, $matches) === 1) {
            $styleName = rawurldecode($matches[1]);
            $styleCfg = self::getStyleCfg($cfg, $styleName);
            [, , $family, $subset, $weight, $fontStyle] = $matches;
            $variant = $weight . ($fontStyle === 'italic' ? '-italic' : '');
            $font = FontsourceFonts::configuration($styleCfg, $family, $variant);
            if ($font === null || !in_array($subset, $font['subsets'], true)) {
                throw new UserException('Font face is not configured');
            }
            $upstreamWeight = substr($font['variant'], 0, 3);
            $upstreamStyle = str_ends_with($font['variant'], '-italic') ? 'italic' : 'normal';
            $url = FontsourceFonts::baseUrl($family, $font) . '/files/' . $family . '-' . $subset . '-' . $upstreamWeight . '-' . $upstreamStyle . '.woff2';

            return new HttpResponse(
                self::fetchWithCache($cfg, $styleName, $styleCfg, 'font', $url),
                'font/woff2',
                self::getCacheTtl($styleCfg, 'font'),
                null
            );
        }

        throw new UserException('Unsupported map asset route');
    }

    private static function stripMapAssetBasePath(string $requestPath, string $basePath): string
    {
        $path = parse_url($requestPath, PHP_URL_PATH);
        if (!is_string($path)) {
            throw new UserException('Invalid request path');
        }

        if ($basePath !== '') {
            if ($path !== $basePath && !str_starts_with($path, $basePath . '/')) {
                throw new UserException('Request path is outside the configured map asset base path');
            }

            $path = substr($path, strlen($basePath));
        }

        return ltrim($path, '/');
    }

    private static function assertTileAllowed(array $styleCfg, int $z, int $x, int $y): void
    {
        XyzTile::assertValid($z, $x, $y);
        $bounds = self::getTileBounds($styleCfg);
        if ($bounds === null) {
            return;
        }
        [$west, $south, $east, $north] = XyzTile::bbox4326($z, $x, $y);
        if ($east <= $bounds[0] || $west >= $bounds[2] || $north <= $bounds[1] || $south >= $bounds[3]) {
            throw new UserException('Tile is outside the configured tileBounds');
        }
    }

    /**
     * @return array{float, float, float, float}|null west, south, east, north in EPSG:4326
     */
    private static function getTileBounds(array $styleCfg): ?array
    {
        if (!isset($styleCfg['tileBounds'])) {
            return null;
        }
        $bounds = $styleCfg['tileBounds'];
        if (!is_array($bounds) || array_keys($bounds) !== [0, 1, 2, 3]
            || count(array_filter($bounds, static fn ($n): bool => is_numeric($n) && is_finite((float)$n))) !== 4) {
            throw new RuntimeException('Invalid tileBounds: expected [west, south, east, north]');
        }
        $bounds = array_map('floatval', $bounds);
        if ($bounds[0] >= $bounds[2] || $bounds[1] >= $bounds[3]
            || $bounds[0] < -180 || $bounds[2] > 180 || $bounds[1] < -XyzTile::MAX_LATITUDE || $bounds[3] > XyzTile::MAX_LATITUDE) {
            throw new RuntimeException('Invalid tileBounds: expected west < east and south < north within Web Mercator, without antimeridian crossing');
        }

        return $bounds;
    }

    /**
     * Narrows the bounds a TileJSON document or style source advertises to the configured tileBounds,
     * so clients do not request tiles the proxy would reject.
     */
    private static function restrictAdvertisedBounds(array $styleCfg, array $document, string $what): array
    {
        $bounds = self::getTileBounds($styleCfg);
        if ($bounds === null) {
            return $document;
        }
        $original = $document['bounds'] ?? null;
        if (!is_array($original) || array_keys($original) !== [0, 1, 2, 3]) {
            $original = [-180, -XyzTile::MAX_LATITUDE, 180, XyzTile::MAX_LATITUDE];
        }
        $document['bounds'] = [
            max($bounds[0], (float)$original[0]),
            max($bounds[1], (float)$original[1]),
            min($bounds[2], (float)$original[2]),
            min($bounds[3], (float)$original[3]),
        ];
        if ($document['bounds'][0] >= $document['bounds'][2] || $document['bounds'][1] >= $document['bounds'][3]) {
            throw new RuntimeException('tileBounds does not intersect the bounds of ' . $what);
        }

        return $document;
    }

    private static function rewriteStyle(array $cfg, string $styleName, array $style): array
    {
        $styleCfg = self::getStyleCfg($cfg, $styleName);
        $styleUrl = self::getUpstreamStyleUrl($styleCfg, $styleName);

        if (($styleCfg['olWebfonts'] ?? false) === true) {
            // Only opt-in styles receive OL metadata, including when all downloads are disabled.
            // applyStyle() treats false metadata as absent, so disabled fonts still need this local template.
            $style['metadata']['ol:webfonts'] = self::publicUrl(
                $cfg,
                'fonts/' . rawurlencode($styleName) . '/{font-family}/{fontweight}{-fontstyle}.css'
            );
        }

        if (isset($styleCfg['attribution'])) {
            $style['metadata'] ??= [];
            $style['metadata']['mapsight:attribution'] = $styleCfg['attribution'];
        }

        if (!empty($style['sources']) && is_array($style['sources'])) {
            foreach ($style['sources'] as $sourceName => $source) {
                if (!is_array($source)) {
                    continue;
                }

                if (!empty($source['url']) && is_string($source['url'])) {
                    UpstreamUrlPolicy::assertAllowedUpstreamUrl($styleCfg, UpstreamUrlPolicy::resolveUrl($source['url'], $styleUrl));
                    $style['sources'][$sourceName]['url'] = self::publicUrl(
                        $cfg,
                        'tilejson/' . rawurlencode((string)$styleName) . '/' . rawurlencode((string)$sourceName) . '.json'
                    );
                }

                if (!empty($source['tiles']) && is_array($source['tiles'])) {
                    $style['sources'][$sourceName] = self::restrictAdvertisedBounds(
                        $styleCfg,
                        $style['sources'][$sourceName],
                        'source "' . $sourceName . '"'
                    );
                    $style['sources'][$sourceName]['tiles'] = self::rewriteTileTemplates(
                        $cfg,
                        $styleName,
                        (string)$sourceName,
                        $source['tiles'],
                        $styleUrl
                    );
                }
            }
        }

        if (!empty($style['sprite']) && is_string($style['sprite'])) {
            $spriteUrl = UpstreamUrlPolicy::resolveUrl($style['sprite'], $styleUrl);
            UpstreamUrlPolicy::assertAllowedUpstreamUrl($styleCfg, $spriteUrl);
            $style['sprite'] = self::publicUrl(
                $cfg,
                'sprites/' . rawurlencode($styleName) . '/' . self::base64UrlEncode($spriteUrl)
            );
        } elseif (!empty($style['sprite']) && is_array($style['sprite'])) {
            foreach ($style['sprite'] as $index => $entry) {
                if (is_array($entry) && !empty($entry['url']) && is_string($entry['url'])) {
                    $spriteUrl = UpstreamUrlPolicy::resolveUrl($entry['url'], $styleUrl);
                    UpstreamUrlPolicy::assertAllowedUpstreamUrl($styleCfg, $spriteUrl);
                    $style['sprite'][$index]['url'] = self::publicUrl(
                        $cfg,
                        'sprites/' . rawurlencode($styleName) . '/' . self::base64UrlEncode($spriteUrl)
                    );
                }
            }
        }

        if (!empty($style['glyphs']) && is_string($style['glyphs'])) {
            $glyphUrl = UpstreamUrlPolicy::resolveUrl($style['glyphs'], $styleUrl);
            UpstreamUrlPolicy::assertAllowedUpstreamUrl($styleCfg, $glyphUrl);
            $style['glyphs'] = self::publicUrl(
                $cfg,
                'glyphs/' . rawurlencode($styleName) . '/' . self::base64UrlEncode($glyphUrl) . '/{fontstack}/{range}.pbf'
            );
        }

        return $style;
    }

    private static function rewriteTileJson(array $cfg, string $styleName, string $sourceName, array $tileJson, string $tileJsonUrl): array
    {
        $tileJson = self::restrictAdvertisedBounds(self::getStyleCfg($cfg, $styleName), $tileJson, 'the upstream TileJSON');
        if (!empty($tileJson['tiles']) && is_array($tileJson['tiles'])) {
            $tileJson['tiles'] = self::rewriteTileTemplates($cfg, $styleName, $sourceName, $tileJson['tiles'], $tileJsonUrl);
        }

        return $tileJson;
    }

    private static function rewriteTileTemplates(
        array $cfg,
        string $styleName,
        string $sourceName,
        array $tileTemplates,
        string $baseUrl
    ): array
    {
        $styleCfg = self::getStyleCfg($cfg, $styleName);
        $rewritten = [];

        foreach (array_values($tileTemplates) as $tileIndex => $tileTemplate) {
            if (!is_string($tileTemplate)) {
                continue;
            }

            UpstreamUrlPolicy::assertAllowedUpstreamUrl($styleCfg, UpstreamUrlPolicy::resolveUrl($tileTemplate, $baseUrl));
            $rewritten[] = self::publicUrl(
                $cfg,
                'tiles/' . rawurlencode($styleName) . '/' . rawurlencode($sourceName) . '/' . $tileIndex . '/{z}/{x}/{y}.pbf'
            );
        }

        return $rewritten;
    }

    private static function getTileTemplate(array $cfg, string $styleName, string $sourceName, int $tileIndex): string
    {
        $source = self::getUpstreamSource($cfg, $styleName, $sourceName);

        if (!empty($source['tiles']) && is_array($source['tiles'])) {
            if (!isset(array_values($source['tiles'])[$tileIndex])) {
                throw new UserException('Tile template index is not configured');
            }

            return array_values($source['tiles'])[$tileIndex];
        }

        if (!empty($source['url']) && is_string($source['url'])) {
            $styleCfg = self::getStyleCfg($cfg, $styleName);
            $tileJson = self::decodeJson(self::fetchWithCache($cfg, $styleName, $styleCfg, 'tilejson', $source['url']));
            if (empty($tileJson['tiles']) || !is_array($tileJson['tiles']) || !isset(array_values($tileJson['tiles'])[$tileIndex])) {
                throw new UserException('TileJSON does not define the requested tile template');
            }

            return UpstreamUrlPolicy::resolveUrl(array_values($tileJson['tiles'])[$tileIndex], $source['url']);
        }

        throw new UserException('Source "' . $sourceName . '" does not define vector tiles');
    }

    private static function getUpstreamSource(array $cfg, string $styleName, string $sourceName): array
    {
        $style = self::loadUpstreamStyle($cfg, $styleName);
        $styleCfg = self::getStyleCfg($cfg, $styleName);
        $styleUrl = self::getUpstreamStyleUrl($styleCfg, $styleName);

        if (empty($style['sources'][$sourceName]) || !is_array($style['sources'][$sourceName])) {
            throw new UserException('Source "' . $sourceName . '" is not configured');
        }

        $source = $style['sources'][$sourceName];
        if (!empty($source['url']) && is_string($source['url'])) {
            $source['url'] = UpstreamUrlPolicy::resolveUrl($source['url'], $styleUrl);
        }

        if (!empty($source['tiles']) && is_array($source['tiles'])) {
            $source['tiles'] = array_map(
                static fn ($tileUrl) => is_string($tileUrl) ? UpstreamUrlPolicy::resolveUrl($tileUrl, $styleUrl) : $tileUrl,
                $source['tiles']
            );
        }

        return $source;
    }

    private static function loadUpstreamStyle(array $cfg, string $styleName): array
    {
        $styleCfg = self::getStyleCfg($cfg, $styleName);
        $styleUrl = self::getUpstreamStyleUrl($styleCfg, $styleName);

        return self::decodeJson(self::fetchWithCache($cfg, $styleName, $styleCfg, 'style', $styleUrl));
    }

    private static function getUpstreamStyleUrl(array $styleCfg, string $styleName): string
    {
        if (empty($styleCfg['upstreamStyleUrl']) || !is_string($styleCfg['upstreamStyleUrl'])) {
            throw new RuntimeException('Missing upstreamStyleUrl for style "' . $styleName . '"');
        }

        return $styleCfg['upstreamStyleUrl'];
    }

    /**
     * Resolves candidate upstream PBF fontstacks for a requested glyph fontstack.
     *
     * Styles that rename fonts via `mapFonts` (for example for browser CSS webfonts)
     * still point MapLibre clients at the upstream PBF glyph endpoint. Reverse-mapping
     * transformed font names lets PBF clients fetch the original upstream glyph packs
     * without affecting OpenLayers CSS webfonts.
     *
     * @param array<string, mixed> $styleCfg
     * @return non-empty-list<string>
     */
    private static function resolveGlyphFontstackCandidates(array $styleCfg, string $fontstack): array
    {
        $reverseMap = self::buildGlyphFontMap($styleCfg);
        if ($reverseMap === []) {
            return [$fontstack];
        }

        $parts = array_map('trim', explode(',', $fontstack));
        $hasMappedPart = false;
        $partCandidates = [];

        foreach ($parts as $part) {
            if (isset($reverseMap[$part])) {
                $hasMappedPart = true;
                $partCandidates[] = $reverseMap[$part];
            } else {
                $partCandidates[] = [$part];
            }
        }

        if (!$hasMappedPart) {
            return [$fontstack];
        }

        $combinations = [[]];
        $maxCandidates = 8;

        foreach ($partCandidates as $options) {
            $next = [];
            foreach ($combinations as $prefix) {
                foreach ($options as $option) {
                    $next[] = [...$prefix, $option];
                    if (count($next) >= $maxCandidates) {
                        break 2;
                    }
                }
            }
            $combinations = $next;
        }

        $candidates = [];
        foreach ($combinations as $combo) {
            $joined = implode(',', array_values(array_unique($combo)));
            if ($joined !== '' && !in_array($joined, $candidates, true)) {
                $candidates[] = $joined;
            }
        }

        if (!in_array($fontstack, $candidates, true)) {
            $candidates[] = $fontstack;
        }

        return $candidates;
    }

    /**
     * @param array<string, mixed> $styleCfg
     * @return array<string, non-empty-list<string>>
     */
    private static function buildGlyphFontMap(array $styleCfg): array
    {
        $map = [];

        if (isset($styleCfg['glyphFontMap'])) {
            if (!is_array($styleCfg['glyphFontMap'])) {
                throw new RuntimeException('Invalid glyphFontMap: expected an object mapping requested font names to upstream font names');
            }

            foreach ($styleCfg['glyphFontMap'] as $requested => $targets) {
                if (!is_string($requested) || $requested === '') {
                    throw new RuntimeException('Invalid glyphFontMap: font keys must be non-empty strings');
                }

                $targetList = is_string($targets) ? [$targets] : $targets;
                if (!is_array($targetList) || $targetList === []) {
                    throw new RuntimeException('Invalid glyphFontMap: targets must be a non-empty string or list of strings');
                }

                foreach ($targetList as $target) {
                    if (!is_string($target) || $target === '') {
                        throw new RuntimeException('Invalid glyphFontMap: targets must be non-empty strings');
                    }
                    if (!isset($map[$requested]) || !in_array($target, $map[$requested], true)) {
                        $map[$requested][] = $target;
                    }
                }
            }
        }

        foreach (($styleCfg['transforms'] ?? []) as $transform) {
            if (!is_array($transform) || ($transform['op'] ?? null) !== 'mapFonts' || !is_array($transform['fonts'] ?? null)) {
                continue;
            }

            foreach ($transform['fonts'] as $from => $to) {
                if (!is_string($from) || $from === '' || !is_string($to) || $to === '' || $from === $to) {
                    continue;
                }
                if (!isset($map[$to]) || !in_array($from, $map[$to], true)) {
                    $map[$to][] = $from;
                }
            }
        }

        return $map;
    }

    /**
     * @param non-empty-list<string> $upstreamUrls
     */
    private static function fetchFirstWithCache(
        array $cfg,
        string $styleName,
        array $styleCfg,
        string $resourceType,
        array $upstreamUrls
    ): string {
        if (count($upstreamUrls) === 1) {
            return self::fetchWithCache($cfg, $styleName, $styleCfg, $resourceType, $upstreamUrls[0]);
        }

        $cacheTtl = self::getCacheTtl($styleCfg, $resourceType);
        $alternateContentTypes = self::alternateContentTypesFor($cfg, $styleCfg, $resourceType);
        $prepared = [];

        foreach ($upstreamUrls as $upstreamUrl) {
            UpstreamUrlPolicy::assertAllowedUpstreamUrl($styleCfg, $upstreamUrl);
            $cachePath = self::getCachePath($cfg, $styleName, $resourceType, $upstreamUrl);
            $cached = DiskCache::readFresh($cachePath, $cacheTtl);
            if ($cached !== null) {
                return $cached;
            }
            $prepared[] = [$upstreamUrl, $cachePath];
        }

        foreach ($prepared as [$upstreamUrl, $cachePath]) {
            $expectedContentType = self::expectedContentTypeFor($resourceType, $upstreamUrl);
            $fetchResult = UpstreamFetcher::fetch(
                $upstreamUrl,
                $cfg['upstreamHttp'] ?? [],
                $expectedContentType,
                $expectedContentType,
                $alternateContentTypes
            );
            if ($fetchResult->isSuccess()) {
                DiskCache::write($cachePath, $fetchResult->body);

                return $fetchResult->body;
            }
        }

        foreach ($prepared as [, $cachePath]) {
            $stale = DiskCache::read($cachePath);
            if ($stale !== null) {
                return $stale;
            }
        }

        throw new UserException('Could not fetch upstream map asset');
    }

    private static function fetchWithCache(
        array $cfg,
        string $styleName,
        array $styleCfg,
        string $resourceType,
        string $upstreamUrl
    ): string {
        UpstreamUrlPolicy::assertAllowedUpstreamUrl($styleCfg, $upstreamUrl);

        $cachePath = self::getCachePath($cfg, $styleName, $resourceType, $upstreamUrl);
        $cacheTtl = self::getCacheTtl($styleCfg, $resourceType);
        $expectedContentType = self::expectedContentTypeFor($resourceType, $upstreamUrl);
        $alternateContentTypes = self::alternateContentTypesFor($cfg, $styleCfg, $resourceType);

        $cached = DiskCache::readFresh($cachePath, $cacheTtl);
        if ($cached !== null) {
            return $cached;
        }

        $fetchResult = UpstreamFetcher::fetch(
            $upstreamUrl,
            $cfg['upstreamHttp'] ?? [],
            $expectedContentType,
            $expectedContentType,
            $alternateContentTypes
        );
        if (!$fetchResult->isSuccess()) {
            $stale = DiskCache::read($cachePath);
            if ($stale !== null) {
                return $stale;
            }

            throw new UserException('Could not fetch upstream map asset');
        }

        DiskCache::write($cachePath, $fetchResult->body);

        return $fetchResult->body;
    }

    private static function expectedContentTypeFor(string $resourceType, string $upstreamUrl): ?string
    {
        return match ($resourceType) {
            'style', 'tilejson' => 'application/json',
            'tile', 'glyph' => 'application/x-protobuf',
            'font-css' => 'text/css',
            'font' => 'font/woff2',
            'sprite' => str_ends_with($upstreamUrl, '.png') ? 'image/png' : 'application/json',
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    private static function alternateContentTypesFor(array $cfg, array $styleCfg, string $resourceType): array
    {
        $lax = $styleCfg['laxContentTypes'] ?? $cfg['laxContentTypes'] ?? false;

        if (is_array($lax)) {
            return array_values(array_filter($lax, 'is_string'));
        }

        if ($lax !== true) {
            return [];
        }

        return match ($resourceType) {
            'tile', 'glyph' => ['application/octet-stream'],
            default => [],
        };
    }

    private static function decodeJson(string $json): array
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new UserException('Upstream JSON response must be an object');
        }

        return $decoded;
    }

    private static function publicUrl(array $cfg, string $route): string
    {
        $basePath = Utils::mapAssetBasePath($cfg);

        return $basePath . '/' . ltrim($route, '/');
    }

    private static function getStyleCfg(array $cfg, string $styleName): array
    {
        if (empty($cfg['styles'][$styleName]) || !is_array($cfg['styles'][$styleName])) {
            throw new UserException('Style "' . $styleName . '" is not configured');
        }

        return $cfg['styles'][$styleName];
    }

    private static function getCacheTtl(array $styleCfg, string $resourceType): int
    {
        return (int)($styleCfg['cacheTtls'][$resourceType] ?? self::DEFAULT_CACHE_TTLS[$resourceType]);
    }

    private static function getCachePath(array $cfg, string $styleName, string $resourceType, string $upstreamUrl): string
    {
        if (empty($cfg['cacheServerPath']) || !is_string($cfg['cacheServerPath'])) {
            throw new RuntimeException('Missing cacheServerPath');
        }

        return rtrim($cfg['cacheServerPath'], '/')
            . '/mapbox-style-proxy/'
            . rawurlencode($styleName)
            . '/'
            . $resourceType
            . '/'
            . sha1($upstreamUrl);
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        if ($decoded === false) {
            throw new UserException('Invalid encoded asset URL');
        }

        return $decoded;
    }
}
