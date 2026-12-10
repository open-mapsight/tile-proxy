<?php
declare(strict_types=1);

namespace OpenMapsight\TileProxy\Tests;

use OpenMapsight\TileProxy\MapboxStyleProxy;
use OpenMapsight\TileProxy\UserException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MapboxStyleProxyTest extends TestCase
{
    private string $tempDir;
    private string $assetDir;
    private string $cacheDir;
    private array $cfg;

    public function testStyleResponseRewritesUrlsAndAppliesTransforms(): void
    {
        $response = MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/styles/city-default.json');

        $this->assertSame('application/json', $response->mimeType);

        $style = json_decode($response->body, true);
        $this->assertSame('/map-assets/tilejson/city-default/fromTileJson.json', $style['sources']['fromTileJson']['url']);
        $this->assertSame(['/map-assets/tiles/city-default/directTiles/0/{z}/{x}/{y}.pbf'], $style['sources']['directTiles']['tiles']);
        $this->assertStringStartsWith('/map-assets/sprites/city-default/', $style['sprite']);
        $this->assertStringStartsWith('/map-assets/glyphs/city-default/', $style['glyphs']);
        $this->assertStringEndsWith('/{fontstack}/{range}.pbf', $style['glyphs']);
        $this->assertSame(
            'City map attribution, Darstellung verandert',
            $style['metadata']['mapsight:attribution']
        );

        $this->assertSame(['keep-layer', 'Symbol_Keep'], array_column($style['layers'], 'id'));
    }

    public function testTileJsonResponseRewritesTileTemplates(): void
    {
        $response = MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/tilejson/city-default/fromTileJson.json');

        $this->assertSame('application/json', $response->mimeType);

        $tileJson = json_decode($response->body, true);
        $this->assertSame(['/map-assets/tiles/city-default/fromTileJson/0/{z}/{x}/{y}.pbf'], $tileJson['tiles']);
        $this->assertSame('Source-specific attribution', $tileJson['attribution']);
    }

    public function testFontMetadataOverridesUpstreamAndUnknownFontsStayLocal(): void
    {
        $this->cfg['styles']['city-default']['olWebfonts'] = true;
        $this->cfg['styles']['city-default']['webfonts'] = [];
        $path = $this->assetDir . '/styles/city.json';
        $upstream = json_decode(file_get_contents($path), true);
        $upstream['metadata']['ol:webfonts'] = 'https://external.example/{font-family}.css';
        file_put_contents($path, json_encode($upstream));
        $style = json_decode(MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/styles/city-default.json')->body, true);
        $this->assertSame('/map-assets/fonts/city-default/{font-family}/{fontweight}{-fontstyle}.css', $style['metadata']['ol:webfonts']);
        $response = MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/fonts/city-default/unknown-font/400.css');
        $this->assertSame('text/css', $response->mimeType);
        $this->assertSame('', $response->body);
    }

    public function testUnconfiguredWebfontsLeaveMetadataAbsent(): void
    {
        unset($this->cfg['styles']['city-default']['attribution']);
        $style = json_decode(MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/styles/city-default.json')->body, true);
        $this->assertArrayNotHasKey('metadata', $style);
    }

    #[DataProvider('upstreamFontMetadata')]
    public function testStylesWithoutOlWebfontsOptInPreserveUpstreamMetadata(array $metadata, array $fontCfg): void
    {
        $this->cfg['styles']['city-default'] = array_replace($this->cfg['styles']['city-default'], $fontCfg);
        $path = $this->assetDir . '/styles/city.json';
        $upstream = json_decode(file_get_contents($path), true);
        $upstream['metadata'] = $metadata;
        file_put_contents($path, json_encode($upstream));
        unset($this->cfg['styles']['city-default']['attribution']);
        $style = json_decode(MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/styles/city-default.json')->body, true);
        $this->assertSame($metadata, $style['metadata']);
    }

    public static function upstreamFontMetadata(): array
    {
        return [
            'other metadata only' => [['custom' => 'retained'], ['webfonts' => false]],
            'upstream template' => [
                ['custom' => 'retained', 'ol:webfonts' => 'https://external.example/{font-family}.css'],
                ['webfonts' => ['ubuntu' => ['version' => '5.2.8', 'faces' => ['400']]]],
            ],
            'explicit opt-out' => [
                ['custom' => 'retained', 'ol:webfonts' => false],
                ['olWebfonts' => false, 'webfonts' => ['ubuntu' => ['version' => '5.2.8', 'faces' => ['400']]]],
            ],
        ];
    }

    public function testOlWebfontsOptInWithoutConfiguredFacesUsesLocalEmptyCss(): void
    {
        $this->cfg['styles']['city-default']['olWebfonts'] = true;
        $style = json_decode(MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/styles/city-default.json')->body, true);
        $this->assertSame('/map-assets/fonts/city-default/{font-family}/{fontweight}{-fontstyle}.css', $style['metadata']['ol:webfonts']);
        $this->assertSame('', MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/fonts/city-default/ubuntu/400.css')->body);
    }

    public function testFontCssAndBytesUsePinnedCachedAssetsAndSelectedSubsets(): void
    {
        $this->cfg['styles']['city-default']['webfonts'] = ['ubuntu' => [
            'version' => '5.2.8', 'faces' => ['600' => '500'], 'subsets' => ['latin', 'latin-ext'],
        ]];
        $this->cfg['styles']['city-default']['allowedHosts'][] = 'cdn.jsdelivr.net';
        $this->cfg['styles']['city-default']['allowedPathPrefixes'][] = '/npm/@fontsource/ubuntu@5.2.8/';
        $css = '@import "https://external.example/unwanted.css";';
        foreach (['latin', 'latin-ext', 'greek'] as $subset) {
            $css .= "@font-face {font-family: 'Ubuntu'; font-style: normal; font-weight: 500; src: url(./files/ubuntu-$subset-500-normal.woff2) format('woff2'), url(./files/ubuntu-$subset-500-normal.woff) format('woff'); unicode-range: U+0000-00FF;}";
        }
        foreach (['font-css' => ['500.css', $css], 'font' => ['files/ubuntu-latin-500-normal.woff2', 'font bytes']] as $type => [$file, $body]) {
            $dir = $this->cacheDir . '/mapbox-style-proxy/city-default/' . $type;
            mkdir($dir, 0777, true);
            file_put_contents($dir . '/' . sha1('https://cdn.jsdelivr.net/npm/@fontsource/ubuntu@5.2.8/' . $file), $body);
        }
        $response = MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/fonts/city-default/ubuntu/600.css');
        $this->assertSame(2, substr_count($response->body, '@font-face'));
        $this->assertSame(2, substr_count($response->body, 'font-weight: 600;'));
        $this->assertStringContainsString('unicode-range: U+0000-00FF;', $response->body);
        $this->assertStringContainsString('/map-assets/fonts/city-default/ubuntu/latin-ext-600-normal.woff2', $response->body);
        $this->assertStringNotContainsString('https:', $response->body);
        $this->assertStringNotContainsString('greek', $response->body);
        $this->assertStringNotContainsString("format('woff')", $response->body);
        $unconfigured = MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/fonts/city-default/ubuntu/500.css');
        $this->assertSame('', $unconfigured->body);
        $font = MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/fonts/city-default/ubuntu/latin-600-normal.woff2');
        $this->assertSame('font/woff2', $font->mimeType);
        $this->assertSame('font bytes', $font->body);

        $this->expectException(UserException::class);
        MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/fonts/city-default/ubuntu/greek-600-normal.woff2');
    }

    public function testFontFetchingStillEnforcesUpstreamAllowList(): void
    {
        $this->cfg['styles']['city-default']['webfonts'] = ['ubuntu' => ['version' => '5.2.8', 'faces' => ['400']]];
        $this->expectException(UserException::class);
        $this->expectExceptionMessage('Upstream URL is not allowed');
        MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/fonts/city-default/ubuntu/400.css');
    }

    public function testItalicWeightAliasAndDisabledWeightAreIndependent(): void
    {
        $this->cfg['styles']['city-default']['webfonts'] = ['ubuntu' => [
            'version' => '5.2.8', 'faces' => ['600-italic' => '500-italic', '700' => false], 'subsets' => ['latin'],
        ]];
        $this->cfg['styles']['city-default']['allowedHosts'][] = 'cdn.jsdelivr.net';
        $this->cfg['styles']['city-default']['allowedPathPrefixes'][] = '/npm/@fontsource/ubuntu@5.2.8/';
        $css = "@font-face {font-family: 'Ubuntu'; font-style: italic; font-weight: 500; src: url('./files/ubuntu-latin-500-italic.woff2') format('woff2'); unicode-range: U+0000-00FF;}";
        foreach (['font-css' => ['500-italic.css', $css], 'font' => ['files/ubuntu-latin-500-italic.woff2', 'italic bytes']] as $type => [$file, $body]) {
            $dir = $this->cacheDir . '/mapbox-style-proxy/city-default/' . $type;
            mkdir($dir, 0777, true);
            file_put_contents($dir . '/' . sha1('https://cdn.jsdelivr.net/npm/@fontsource/ubuntu@5.2.8/' . $file), $body);
        }
        $response = MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/fonts/city-default/ubuntu/600-italic.css');
        $this->assertStringContainsString('font-weight: 600;', $response->body);
        $this->assertStringContainsString('font-style: italic;', $response->body);
        $this->assertStringContainsString('/map-assets/fonts/city-default/ubuntu/latin-600-italic.woff2', $response->body);
        $font = MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/fonts/city-default/ubuntu/latin-600-italic.woff2');
        $this->assertSame('italic bytes', $font->body);
        foreach (['600', '700'] as $variant) {
            $this->assertSame('', MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/fonts/city-default/ubuntu/' . $variant . '.css')->body);
        }
    }

    #[DataProvider('disabledWebfonts')]
    public function testDisabledFontsKeepLocalMetadataAndCannotFetchAssets(array|false $webfonts): void
    {
        // No CDN URL is allowed: either route fetching upstream would fail this test.
        $this->cfg['styles']['city-default']['olWebfonts'] = true;
        $this->cfg['styles']['city-default']['webfonts'] = $webfonts;
        $style = json_decode(MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/styles/city-default.json')->body, true);
        $this->assertSame('/map-assets/fonts/city-default/{font-family}/{fontweight}{-fontstyle}.css', $style['metadata']['ol:webfonts']);
        $css = MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/fonts/city-default/ubuntu/700.css');
        $this->assertSame('text/css', $css->mimeType);
        $this->assertSame('', $css->body);

        $this->expectException(UserException::class);
        $this->expectExceptionMessage('Font face is not configured');
        MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/fonts/city-default/ubuntu/latin-700-normal.woff2');
    }

    public static function disabledWebfonts(): array
    {
        return [
            'empty configuration' => [[]],
            'all fonts' => [false],
            'family' => [['ubuntu' => false]],
            'weight' => [['ubuntu' => ['version' => '5.2.8', 'faces' => ['400' => '400', '700' => false]]]],
            'omitted weight' => [['ubuntu' => ['version' => '5.2.8', 'faces' => ['400']]]],
        ];
    }

    public function testFontMappingAndMetadataUseTransformedStyleAndConfiguredBasePath(): void
    {
        $path = $this->assetDir . '/styles/city.json';
        $upstream = json_decode(file_get_contents($path), true);
        $upstream['metadata'] = ['custom' => 'retained', 'ol:webfonts' => 'https://external.example/fonts.css'];
        $upstream['layers'][5]['layout']['text-font'] = ['Noto Sans Regular', 'sans-serif'];
        file_put_contents($path, json_encode($upstream));
        $this->cfg['mapAssetBasePath'] = '/assets/maps';
        $this->cfg['styles']['city-default']['olWebfonts'] = true;
        $this->cfg['styles']['city-default']['webfonts'] = ['ubuntu' => ['version' => '5.2.8', 'faces' => ['400']]];
        $this->cfg['styles']['city-default']['transforms'][] = [
            'op' => 'mapFonts', 'fonts' => ['Noto Sans Regular' => 'Ubuntu Regular'],
        ];
        $style = json_decode(MapboxStyleProxy::handleRequest($this->cfg, '/assets/maps/styles/city-default.json')->body, true);
        $this->assertSame('/assets/maps/fonts/city-default/{font-family}/{fontweight}{-fontstyle}.css', $style['metadata']['ol:webfonts']);
        $this->assertSame('retained', $style['metadata']['custom']);
        $this->assertSame(['Ubuntu Regular', 'sans-serif'], $style['layers'][1]['layout']['text-font']);
    }

    public function testVectorTileResponseIsProxiedAndCached(): void
    {
        $path = '/map-assets/tiles/city-default/directTiles/0/12/2200/1340.pbf';

        $response = MapboxStyleProxy::handleRequest($this->cfg, $path);
        $this->assertSame('application/x-protobuf', $response->mimeType);
        $this->assertSame('vector tile bytes', $response->body);

        unlink($this->assetDir . '/tiles/12/2200/1340.pbf');

        $cachedResponse = MapboxStyleProxy::handleRequest($this->cfg, $path);
        $this->assertSame('vector tile bytes', $cachedResponse->body);
    }

    public function testTileBoundsRejectsRemoteTilesBeforeAnyUpstreamFetch(): void
    {
        $this->cfg['styles']['city-default']['tileBounds'] = [10.50, 52.25, 10.55, 52.28];
        $this->expectException(UserException::class);
        $this->expectExceptionMessage('outside the configured tileBounds');
        MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/tiles/city-default/directTiles/0/12/2200/1340.pbf');
    }

    public function testTileJsonAdvertisesTheRestrictedExtent(): void
    {
        $this->cfg['styles']['city-default']['tileBounds'] = [10.50, 52.25, 10.55, 52.28];
        $response = MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/tilejson/city-default/fromTileJson.json');
        $this->assertSame([10.50, 52.25, 10.55, 52.28], json_decode($response->body, true)['bounds']);
    }

    public function testStyleAdvertisesTileBoundsOnInlineTileSources(): void
    {
        $this->cfg['styles']['city-default']['tileBounds'] = [10.50, 52.25, 10.55, 52.28];
        $style = json_decode(MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/styles/city-default.json')->body, true);
        $this->assertSame([10.50, 52.25, 10.55, 52.28], $style['sources']['directTiles']['bounds']);
        $this->assertArrayNotHasKey('bounds', $style['sources']['fromTileJson']);
    }

    public function testMalformedTileBoundsAreAConfigurationError(): void
    {
        $this->cfg['styles']['city-default']['tileBounds'] = [10.55, 52.25, 10.50, 52.28];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid tileBounds');
        MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/tiles/city-default/directTiles/0/12/2200/1340.pbf');
    }

    public function testInvalidTileCoordinatesAreRejected(): void
    {
        $this->expectException(UserException::class);
        $this->expectExceptionMessage('out of range');
        MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/tiles/city-default/directTiles/0/31/0/0.pbf');
    }

    public function testTileBoundsKeepsAnIntersectingCachedTile(): void
    {
        $bounds = \OpenMapsight\TileProxy\XyzTile::bbox4326(12, 2200, 1340);
        $this->cfg['styles']['city-default']['tileBounds'] = [$bounds[0]+0.001, $bounds[1]+0.001, $bounds[2]-0.001, $bounds[3]-0.001];
        $response = MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/tiles/city-default/directTiles/0/12/2200/1340.pbf');
        $this->assertSame('vector tile bytes', $response->body);
    }

    public function testSpriteAndGlyphResponsesAreProxied(): void
    {
        $style = json_decode(
            MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/styles/city-default.json')->body,
            true
        );

        $spriteJsonPath = $style['sprite'] . '.json';
        $spriteJsonResponse = MapboxStyleProxy::handleRequest($this->cfg, $spriteJsonPath);
        $this->assertSame('application/json', $spriteJsonResponse->mimeType);
        $this->assertSame('{"sprite":true}', $spriteJsonResponse->body);

        $spritePngResponse = MapboxStyleProxy::handleRequest($this->cfg, $style['sprite'] . '.png');
        $this->assertSame('image/png', $spritePngResponse->mimeType);
        $this->assertSame('png bytes', $spritePngResponse->body);

        $glyphPath = str_replace(
            ['{fontstack}', '{range}'],
            ['Open%20Sans%20Regular', '0-255'],
            $style['glyphs']
        );
        $glyphResponse = MapboxStyleProxy::handleRequest($this->cfg, $glyphPath);
        $this->assertSame('application/x-protobuf', $glyphResponse->mimeType);
        $this->assertSame('glyph bytes', $glyphResponse->body);
    }

    public function testHighDpiSpritesAreProxiedAndInvalidScaleSuffixesAreRejected(): void
    {
        file_put_contents($this->assetDir . '/sprites/city_sprite@2x.json', '{"sprite2x":true}');
        file_put_contents($this->assetDir . '/sprites/city_sprite@2x.png', 'png 2x bytes');
        file_put_contents($this->assetDir . '/sprites/city_sprite@3x.png', 'png 3x bytes');

        $style = json_decode(
            MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/styles/city-default.json')->body,
            true
        );

        $json2x = MapboxStyleProxy::handleRequest($this->cfg, $style['sprite'] . '@2x.json');
        $this->assertSame('application/json', $json2x->mimeType);
        $this->assertSame('{"sprite2x":true}', $json2x->body);

        $png2x = MapboxStyleProxy::handleRequest($this->cfg, $style['sprite'] . '@2x.png');
        $this->assertSame('image/png', $png2x->mimeType);
        $this->assertSame('png 2x bytes', $png2x->body);

        $png3x = MapboxStyleProxy::handleRequest($this->cfg, $style['sprite'] . '@3x.png');
        $this->assertSame('image/png', $png3x->mimeType);
        $this->assertSame('png 3x bytes', $png3x->body);

        $this->expectException(UserException::class);
        $this->expectExceptionMessage('Unsupported map asset route');
        MapboxStyleProxy::handleRequest($this->cfg, $style['sprite'] . '@5x.png');
    }

    public function testMultiSpriteArrayUrlsAreRewrittenAndProxied(): void
    {
        file_put_contents($this->assetDir . '/sprites/secondary@2x.json', '{"secondary":true}');
        $path = $this->assetDir . '/styles/city.json';
        $upstream = json_decode(file_get_contents($path), true);
        $upstream['sprite'] = [
            ['id' => 'default', 'url' => '../sprites/city_sprite'],
            ['id' => 'secondary', 'url' => '../sprites/secondary'],
        ];
        file_put_contents($path, json_encode($upstream, JSON_THROW_ON_ERROR));

        $style = json_decode(
            MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/styles/city-default.json')->body,
            true
        );

        $this->assertCount(2, $style['sprite']);
        $this->assertStringStartsWith('/map-assets/sprites/city-default/', $style['sprite'][0]['url']);
        $this->assertStringStartsWith('/map-assets/sprites/city-default/', $style['sprite'][1]['url']);

        $secondary2x = MapboxStyleProxy::handleRequest($this->cfg, $style['sprite'][1]['url'] . '@2x.json');
        $this->assertSame('{"secondary":true}', $secondary2x->body);
    }

    public function testGlyphsReverseMapFontsTransformsForPbfClients(): void
    {
        mkdir($this->assetDir . '/fonts/Roboto Regular', 0777, true);
        file_put_contents($this->assetDir . '/fonts/Roboto Regular/0-255.pbf', 'roboto glyph bytes');

        // Both Missing Font and Roboto Regular map to Ubuntu Regular; Missing Font does not exist upstream.
        $this->cfg['styles']['city-default']['transforms'][] = [
            'op' => 'mapFonts',
            'fonts' => [
                'Missing Font Regular' => 'Ubuntu Regular',
                'Roboto Regular' => 'Ubuntu Regular',
            ],
        ];

        $style = json_decode(
            MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/styles/city-default.json')->body,
            true
        );
        $glyphPath = str_replace(
            ['{fontstack}', '{range}'],
            ['Ubuntu%20Regular', '0-255'],
            $style['glyphs']
        );

        $response = MapboxStyleProxy::handleRequest($this->cfg, $glyphPath);
        $this->assertSame('application/x-protobuf', $response->mimeType);
        $this->assertSame('roboto glyph bytes', $response->body);

        // Removing the upstream file verifies the resolved candidate is served directly from fresh cache.
        unlink($this->assetDir . '/fonts/Roboto Regular/0-255.pbf');
        $cachedResponse = MapboxStyleProxy::handleRequest($this->cfg, $glyphPath);
        $this->assertSame('roboto glyph bytes', $cachedResponse->body);
    }

    public function testExplicitGlyphFontMapTakesPrecedenceOverMapFontsReverseLookup(): void
    {
        mkdir($this->assetDir . '/fonts/Noto Sans Regular', 0777, true);
        mkdir($this->assetDir . '/fonts/Roboto Regular', 0777, true);
        file_put_contents($this->assetDir . '/fonts/Noto Sans Regular/0-255.pbf', 'noto glyph bytes');
        file_put_contents($this->assetDir . '/fonts/Roboto Regular/0-255.pbf', 'roboto glyph bytes');

        $this->cfg['styles']['city-default']['transforms'][] = [
            'op' => 'mapFonts',
            'fonts' => [
                'Noto Sans Regular' => 'Ubuntu Regular',
                'Roboto Regular' => 'Ubuntu Regular',
            ],
        ];
        $this->cfg['styles']['city-default']['glyphFontMap'] = [
            'Ubuntu Regular' => 'Roboto Regular',
        ];

        $style = json_decode(
            MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/styles/city-default.json')->body,
            true
        );
        $glyphPath = str_replace(
            ['{fontstack}', '{range}'],
            ['Ubuntu%20Regular', '0-255'],
            $style['glyphs']
        );

        $response = MapboxStyleProxy::handleRequest($this->cfg, $glyphPath);
        $this->assertSame('roboto glyph bytes', $response->body);
    }

    public function testGlyphFontstackCannotLeaveTheAllowedPath(): void
    {
        mkdir($this->tempDir . '/secret');
        file_put_contents($this->tempDir . '/secret/0-255.pbf', 'secret bytes');
        $style = json_decode(
            MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/styles/city-default.json')->body,
            true
        );
        $glyphPath = str_replace(['{fontstack}', '{range}'], ['..%2F..%2Fsecret', '0-255'], $style['glyphs']);

        try {
            $response = MapboxStyleProxy::handleRequest($this->cfg, $glyphPath);
            $this->fail('The glyph request left the allowed path and returned "' . $response->body . '"');
        } catch (UserException $error) {
            $this->assertSame('Upstream URL is not allowed', $error->getMessage());
        }
    }

    public function testSpriteUrlCannotLeaveTheAllowedPath(): void
    {
        file_put_contents($this->tempDir . '/secret.json', '{"secret":true}');
        $spriteUrl = 'file://' . $this->assetDir . '/sprites/../../secret';
        $encoded = rtrim(strtr(base64_encode($spriteUrl), '+/', '-_'), '=');

        try {
            $response = MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/sprites/city-default/' . $encoded . '.json');
            $this->fail('The sprite request left the allowed path and returned "' . $response->body . '"');
        } catch (UserException $error) {
            $this->assertSame('Upstream URL is not allowed', $error->getMessage());
        }
    }

    public function testDisallowedUpstreamUrlsAreRejected(): void
    {
        $stylePath = $this->assetDir . '/blocked-style.json';
        file_put_contents($stylePath, json_encode([
            'version' => 8,
            'sources' => [
                'blocked' => [
                    'type' => 'vector',
                    'url' => 'https://evil.example.test/tilejson.json',
                ],
            ],
            'layers' => [],
        ], JSON_THROW_ON_ERROR));

        $cfg = $this->cfg;
        $cfg['styles']['blocked'] = $cfg['styles']['city-default'];
        $cfg['styles']['blocked']['upstreamStyleUrl'] = 'file://' . $stylePath;

        $this->expectException(UserException::class);
        $this->expectExceptionMessage('Upstream URL is not allowed');

        MapboxStyleProxy::handleRequest($cfg, '/map-assets/styles/blocked.json');
    }

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/mapbox_style_proxy_test_' . uniqid();
        $this->assetDir = $this->tempDir . '/assets';
        $this->cacheDir = $this->tempDir . '/cache';

        mkdir($this->assetDir . '/styles', 0777, true);
        mkdir($this->assetDir . '/tilejson', 0777, true);
        mkdir($this->assetDir . '/tiles/12/2200', 0777, true);
        mkdir($this->assetDir . '/sprites', 0777, true);
        mkdir($this->assetDir . '/fonts/Open Sans Regular', 0777, true);

        file_put_contents($this->assetDir . '/tiles/12/2200/1340.pbf', 'vector tile bytes');
        file_put_contents($this->assetDir . '/sprites/city_sprite.json', '{"sprite":true}');
        file_put_contents($this->assetDir . '/sprites/city_sprite.png', 'png bytes');
        file_put_contents($this->assetDir . '/fonts/Open Sans Regular/0-255.pbf', 'glyph bytes');
        file_put_contents($this->assetDir . '/tilejson/source.json', json_encode([
            'tilejson' => '3.0.0',
            'tiles' => ['../tiles/{z}/{x}/{y}.pbf'],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($this->assetDir . '/styles/city.json', json_encode([
            'version' => 8,
            'name' => 'City map',
            'sprite' => '../sprites/city_sprite',
            'glyphs' => '../fonts/{fontstack}/{range}.pbf',
            'sources' => [
                'fromTileJson' => [
                    'type' => 'vector',
                    'attribution' => 'Source-specific attribution',
                    'url' => '../tilejson/source.json',
                ],
                'directTiles' => [
                    'type' => 'vector',
                    'tiles' => ['../tiles/{z}/{x}/{y}.pbf'],
                ],
            ],
            'layers' => [
                ['id' => 'keep-layer', 'type' => 'background'],
                ['id' => 'remove-by-id', 'type' => 'symbol'],
                ['id' => 'RailTrack_Main', 'type' => 'line'],
                ['id' => 'Symbol_Remove', 'type' => 'symbol'],
                ['id' => 'Gebaeudepunkt_Remove', 'type' => 'symbol'],
                ['id' => 'Symbol_Keep', 'type' => 'symbol'],
            ],
        ], JSON_THROW_ON_ERROR));

        $this->cfg = [
            'cacheServerPath' => $this->cacheDir,
            'mapAssetBasePath' => '/map-assets',
            'styles' => [
                'city-default' => [
                    'upstreamStyleUrl' => 'file://' . $this->assetDir . '/styles/city.json',
                    'allowedSchemes' => ['file', 'https'],
                    'allowedHosts' => ['tiles.example.test'],
                    'allowedPathPrefixes' => [
                        $this->assetDir . '/styles/',
                        $this->assetDir . '/tilejson/',
                        $this->assetDir . '/tiles/',
                        $this->assetDir . '/sprites/',
                        $this->assetDir . '/fonts/',
                        '/vector/',
                    ],
                    'cacheTtls' => [
                        'style' => 86400,
                        'tilejson' => 86400,
                        'tile' => 604800,
                        'sprite' => 2592000,
                        'glyph' => 2592000,
                    ],
                    'transforms' => [
                        ['op' => 'removeLayersById', 'ids' => ['remove-by-id']],
                        ['op' => 'removeLayersByIdContains', 'contains' => 'RailTrack'],
                        [
                            'op' => 'removeLayersByIdPrefixExcept',
                            'prefixes' => ['Symbol_', 'Gebaeudepunkt_'],
                            'except' => ['Symbol_Keep'],
                        ],
                    ],
                    'attribution' => 'City map attribution, Darstellung verandert',
                ],
            ],
        ];
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . '/' . $entry;
            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                unlink($path);
            }
        }

        rmdir($dir);
    }
}
