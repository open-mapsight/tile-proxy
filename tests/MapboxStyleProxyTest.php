<?php
declare(strict_types=1);

namespace OpenMapsight\TileProxy\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use OpenMapsight\TileProxy\FileLock;
use OpenMapsight\TileProxy\MapboxStyleProxy;
use OpenMapsight\TileProxy\UpstreamFetcher;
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

    public function testOptInCooldownAndStaleStyleCapTheDependentTileTtl(): void
    {
        $this->configureRemoteStyle(['upstreamFailureCache' => ['cacheBrowserTtlFail' => 45]]);
        $styleUrl = 'https://tiles.example.test/vector/style.json';
        $styleCache = $this->cacheDir . '/mapbox-style-proxy/city-default/style/' . sha1($styleUrl);
        $stylePath = '/map-assets/styles/city-default.json';
        $tilePath = '/map-assets/tiles/city-default/directTiles/0/1/0/0.pbf';

        $mock = $this->mockUpstream([$this->remoteStyleResponse()]);
        MapboxStyleProxy::handleRequest($this->cfg, $stylePath);
        touch($styleCache, time() - 90000);

        $mock->append(
            new Response(200, ['Content-Type' => 'application/json'], '<html>unavailable</html>'),
            new Response(200, ['Content-Type' => 'application/x-protobuf'], 'tile bytes'),
        );
        $response = MapboxStyleProxy::handleRequest($this->cfg, $tilePath);
        self::assertSame(45, $response->cacheBrowserTtl);
        self::assertSame('tile bytes', $response->body);
        self::assertSame(45, MapboxStyleProxy::handleRequest($this->cfg, $stylePath)->cacheBrowserTtl);
        self::assertLessThanOrEqual(time() - 90000, filemtime($styleCache));

        file_put_contents($styleCache . '.failure.json', json_encode([
            'kind' => 'temporary', 'at' => time() - 301,
        ], JSON_THROW_ON_ERROR));
        $mock->append($this->remoteStyleResponse());
        self::assertSame(86400, MapboxStyleProxy::handleRequest($this->cfg, $stylePath)->cacheBrowserTtl);
        self::assertFileDoesNotExist($styleCache . '.failure.json');
    }

    public function testMapboxCircuitSkipsOtherColdTilesAndDoesNotStoreACooldownForThem(): void
    {
        $this->configureRemoteStyle([
            'upstreamFailureCache' => [],
            'upstreamCircuitBreaker' => ['failureThreshold' => 1],
        ]);
        $mock = $this->mockUpstream([$this->remoteStyleResponse(), new Response(429)]);
        $first = '/map-assets/tiles/city-default/directTiles/0/1/0/0.pbf';
        $second = '/map-assets/tiles/city-default/directTiles/0/1/0/1.pbf';

        foreach ([$first, $first, $second] as $path) {
            $response = MapboxStyleProxy::handleRequest($this->cfg, $path);
            self::assertSame(503, $response->statusCode);
            self::assertSame(0, $response->cacheBrowserTtl);
        }
        self::assertCount(1, glob($this->cacheDir . '/mapbox-style-proxy/city-default/tile/*.failure.json'));

        $paths = glob($this->cacheDir . '/.upstream-circuits/*.json');
        self::assertCount(1, $paths);
        $state = json_decode(file_get_contents($paths[0]), true, flags: JSON_THROW_ON_ERROR);
        $state['openUntil'] = time() - 1;
        file_put_contents($paths[0], json_encode($state, JSON_THROW_ON_ERROR));
        $mock->append(new Response(200, ['Content-Type' => 'application/x-protobuf'], 'recovered'));
        self::assertSame('recovered', MapboxStyleProxy::handleRequest($this->cfg, $second)->body);
    }

    public function testMapboxWithoutOptInKeepsItsColdFailureBehavior(): void
    {
        $this->configureRemoteStyle([]);
        $this->mockUpstream([$this->remoteStyleResponse(), new Response(503)]);
        $this->expectException(UserException::class);
        $this->expectExceptionMessage('Could not fetch upstream map asset');
        MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/tiles/city-default/directTiles/0/1/0/0.pbf');
    }

    public function testVectorTile404UsesAnIndependentNegativeCacheAndCanRecover(): void
    {
        $this->configureRemoteStyle([
            'upstreamFailureCache' => [],
            'cacheServer404Ttl' => 120,
            'cacheBrowser404Ttl' => 60,
        ]);
        $mock = $this->mockUpstream([$this->remoteStyleResponse(), new Response(404, [], 'upstream error page')]);
        $path = '/map-assets/tiles/city-default/directTiles/0/1/0/0.pbf';
        $cachePath = $this->cacheDir . '/mapbox-style-proxy/city-default/tile/'
            . sha1('https://tiles.example.test/vector/1/0/0.pbf');
        for ($request = 0; $request < 2; ++$request) {
            $missing = MapboxStyleProxy::handleRequest($this->cfg, $path);
            self::assertTrue($missing->isNotFound());
            self::assertSame(60, $missing->cacheBrowserTtl);
            self::assertNull($missing->cacheMTime);
        }
        self::assertFileDoesNotExist($cachePath);
        file_put_contents($cachePath . '.failure.json', json_encode([
            'kind' => 'notFound', 'at' => time() - 121,
        ], JSON_THROW_ON_ERROR));

        $mock->append(new Response(200, ['Content-Type' => 'application/x-protobuf'], 'new tile'));
        self::assertSame('new tile', MapboxStyleProxy::handleRequest($this->cfg, $path)->body);
        self::assertFileDoesNotExist($cachePath . '.failure.json');

        touch($cachePath, time() - 700000);
        $mock->append(new Response(404));
        $stale = MapboxStyleProxy::handleRequest($this->cfg, $path);
        self::assertSame('new tile', $stale->body);
        self::assertSame(60, $stale->cacheBrowserTtl);
        self::assertLessThanOrEqual(time() - 700000, filemtime($cachePath));
    }

    public function testTile404PolicyDoesNotApplyToMissingStyles(): void
    {
        $this->configureRemoteStyle(['cacheServer404Ttl' => 120, 'cacheBrowser404Ttl' => 60]);
        $this->mockUpstream([new Response(404)]);
        $this->expectException(UserException::class);
        $this->expectExceptionMessage('Could not fetch upstream map asset');
        MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/styles/city-default.json');
    }

    public function testUnusableCacheStorageStillAnswersFromUpstreamAndKeepsReadableStaleData(): void
    {
        $this->configureRemoteStyle(['upstreamFailureCache' => ['cacheBrowserTtlFail' => 7]]);
        $path = '/map-assets/styles/city-default.json';
        $mock = $this->mockUpstream([$this->remoteStyleResponse()]);
        mkdir($this->cacheDir . '/mapbox-style-proxy/city-default', 0777, true);
        file_put_contents($this->cacheDir . '/mapbox-style-proxy/city-default/style', 'blocks the directory');

        $started = hrtime(true);
        self::assertStringContainsString('directTiles', MapboxStyleProxy::handleRequest($this->cfg, $path)->body);
        self::assertLessThan(1.0, (hrtime(true) - $started) / 1e9, 'There is no lock worth waiting for');
        $mock->append(new Response(503));
        self::assertSame(503, MapboxStyleProxy::handleRequest($this->cfg, $path)->statusCode);
        unlink($this->cacheDir . '/mapbox-style-proxy/city-default/style');

        $cachePath = $this->remoteStyleCachePath();
        $this->writeCacheFixture($cachePath, (string)$this->remoteStyleResponse()->getBody(), 90000);
        mkdir($cachePath . '.lock');
        $mock->append(new Response(503));
        $stale = MapboxStyleProxy::handleRequest($this->cfg, $path);
        self::assertSame(7, $stale->cacheBrowserTtl);
        self::assertStringContainsString('directTiles', $stale->body);
    }

    public function testCooldownWriteFailureKeepsStaleDataAndReturns503OnColdMiss(): void
    {
        $this->configureRemoteStyle(['upstreamFailureCache' => ['cacheBrowserTtlFail' => 7]]);
        $path = '/map-assets/styles/city-default.json';
        $cachePath = $this->remoteStyleCachePath();
        $this->writeCacheFixture($cachePath, (string)$this->remoteStyleResponse()->getBody(), 90000);
        mkdir($cachePath . '.failure.json');
        $this->mockUpstream([new Response(503), new Response(503)]);

        $stale = MapboxStyleProxy::handleRequest($this->cfg, $path);
        self::assertSame(7, $stale->cacheBrowserTtl);
        self::assertStringContainsString('directTiles', $stale->body);

        unlink($cachePath);
        self::assertSame(503, MapboxStyleProxy::handleRequest($this->cfg, $path)->statusCode);
    }

    public function testRefreshesLeaveNoLockFilesBehind(): void
    {
        $this->configureRemoteStyle(['upstreamCircuitBreaker' => ['failureThreshold' => 1]]);
        $this->mockUpstream([
            $this->remoteStyleResponse(),
            new Response(200, ['Content-Type' => 'application/x-protobuf'], 'tile bytes'),
            new Response(503),
        ]);

        $statuses = [];
        for ($tile = 0; $tile < 20; ++$tile) {
            $statuses[] = MapboxStyleProxy::handleRequest(
                $this->cfg,
                "/map-assets/tiles/city-default/directTiles/0/9/0/$tile.pbf",
            )->statusCode;
        }

        self::assertSame([null, ...array_fill(0, 19, 503)], $statuses);
        self::assertSame([], glob($this->cacheDir . '/mapbox-style-proxy/*/*/*.lock'));
        self::assertCount(1, glob($this->cacheDir . '/mapbox-style-proxy/city-default/tile/*'));
    }

    public function testStaleAssetIsServedWithoutWaitingForARunningRefresh(): void
    {
        $this->configureRemoteStyle(['upstreamCircuitBreaker' => []]);
        $this->cfg['cacheLockTimeout'] = 5;
        $cachePath = $this->remoteStyleCachePath();
        $this->writeCacheFixture($cachePath, (string)$this->remoteStyleResponse()->getBody(), 90000);
        $this->mockUpstream([]);
        $lock = FileLock::acquire($cachePath . '.lock', 0);
        self::assertNotNull($lock);

        try {
            $started = hrtime(true);
            $response = MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/styles/city-default.json');
            self::assertLessThan(1.0, (hrtime(true) - $started) / 1e9);
            self::assertSame(300, $response->cacheBrowserTtl);
        } finally {
            $lock->release();
        }
    }

    public function testRefreshOfOneTileDoesNotBlockAnyOther(): void
    {
        $this->configureRemoteStyle(['upstreamCircuitBreaker' => []]);
        $this->cfg['cacheLockTimeout'] = 0;
        $busy = $this->cacheDir . '/mapbox-style-proxy/city-default/tile/'
            . sha1('https://tiles.example.test/vector/9/0/0.pbf');
        $lock = FileLock::acquire($busy . '.lock', 0);
        self::assertNotNull($lock);

        try {
            $mock = $this->mockUpstream([$this->remoteStyleResponse()]);
            for ($tile = 1; $tile <= 300; ++$tile) {
                $mock->append(new Response(200, ['Content-Type' => 'application/x-protobuf'], 'tile bytes'));
                self::assertNull(MapboxStyleProxy::handleRequest(
                    $this->cfg,
                    "/map-assets/tiles/city-default/directTiles/0/9/0/$tile.pbf",
                )->statusCode);
            }
        } finally {
            $lock->release();
        }
    }

    #[DataProvider('emptyTileResponses')]
    public function testEmptyVectorTilesDoNotOpenTheCircuit(Response $empty): void
    {
        $this->configureRemoteStyle(['upstreamCircuitBreaker' => ['failureThreshold' => 1]]);
        $this->mockUpstream([
            $this->remoteStyleResponse(),
            $empty,
            new Response(200, ['Content-Type' => 'application/x-protobuf'], 'tile bytes'),
        ]);
        $path = '/map-assets/tiles/city-default/directTiles/0/1/0/';

        self::assertSame(503, MapboxStyleProxy::handleRequest($this->cfg, $path . '0.pbf')->statusCode);
        self::assertSame('tile bytes', MapboxStyleProxy::handleRequest($this->cfg, $path . '1.pbf')->body);
    }

    public static function emptyTileResponses(): array
    {
        return [
            '204' => [new Response(204)],
            'zero-length protobuf' => [new Response(200, ['Content-Type' => 'application/x-protobuf'], '')],
        ];
    }

    public function testFalseDisablesTheMapboxOptions(): void
    {
        $this->configureRemoteStyle(['upstreamCircuitBreaker' => false, 'upstreamFailureCache' => false]);
        $this->mockUpstream([new Response(503)]);
        $this->expectException(UserException::class);
        MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/styles/city-default.json');
    }

    public function testCooldownFromAClockFarAheadIsIgnored(): void
    {
        $this->configureRemoteStyle(['upstreamFailureCache' => []]);
        $this->writeCacheFixture($this->remoteStyleCachePath() . '.failure.json', json_encode([
            'kind' => 'temporary', 'at' => time() + 86400 * 365,
        ], JSON_THROW_ON_ERROR));
        $this->mockUpstream([$this->remoteStyleResponse()]);
        self::assertNull(MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/styles/city-default.json')->statusCode);
    }

    #[DataProvider('unusableStyleResponses')]
    public function testUnusableStyleResponseDoesNotReplaceValidStaleStyle(int $status, string $body): void
    {
        $this->configureRemoteStyle(['upstreamFailureCache' => ['cacheBrowserTtlFail' => 7]]);
        $cachePath = $this->remoteStyleCachePath();
        $original = (string)$this->remoteStyleResponse()->getBody();
        $this->writeCacheFixture($cachePath, $original, 90000);
        $this->mockUpstream([new Response($status, ['Content-Type' => 'application/json'], $body)]);

        $stale = MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/styles/city-default.json');
        self::assertSame(7, $stale->cacheBrowserTtl);
        self::assertStringContainsString('directTiles', $stale->body);
        self::assertSame($original, file_get_contents($cachePath));
    }

    public static function unusableStyleResponses(): array
    {
        return [
            'error object' => [200, '{"error":"maintenance"}'],
            'list' => [200, '[{"version":8,"sources":{},"layers":[]}]'],
            'unusable tile template' => [200, '{"version":8,"sources":{"directTiles":{"tiles":[123]}},"layers":[]}'],
            'vector source without tiles or URL' => [200, '{"version":8,"sources":{"directTiles":{"type":"vector"}},"layers":[]}'],
            'string version' => [200, '{"version":"8","sources":{},"layers":[]}'],
            'partial response' => [206, '{"version":8,"sources":{},"layers":[]}'],
        ];
    }

    public function testNumericFloatingPointStyleVersionIsAccepted(): void
    {
        $this->configureRemoteStyle(['upstreamFailureCache' => []]);
        $this->mockUpstream([
            new Response(200, ['Content-Type' => 'application/json'], '{"version":8.0,"sources":{},"layers":[]}'),
        ]);
        self::assertSame('application/json', MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/styles/city-default.json')->mimeType);
    }

    public function testExistingMalformedStyleCacheIsIgnoredEvenWhenFresh(): void
    {
        $this->configureRemoteStyle(['upstreamFailureCache' => []]);
        $this->writeCacheFixture($this->remoteStyleCachePath(), '{');
        $this->mockUpstream([new Response(503)]);

        $response = MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/styles/city-default.json');
        self::assertSame(503, $response->statusCode);
    }

    public function testInvalidTileJsonCannotReplaceTheTemplateUsedByDependentTiles(): void
    {
        $this->configureRemoteStyle(['upstreamFailureCache' => ['cacheBrowserTtlFail' => 7]]);
        $tileJsonUrl = 'https://tiles.example.test/vector/tilejson.json';
        $tileJsonCache = $this->cacheDir . '/mapbox-style-proxy/city-default/tilejson/' . sha1($tileJsonUrl);
        $this->writeCacheFixture($this->remoteStyleCachePath(), json_encode([
            'version' => 8,
            'sources' => ['directTiles' => ['type' => 'vector', 'url' => $tileJsonUrl]],
            'layers' => [],
        ], JSON_THROW_ON_ERROR));
        $original = '{"tiles":["https://tiles.example.test/vector/{z}/{x}/{y}.pbf"]}';
        $this->writeCacheFixture($tileJsonCache, $original, 90000);
        $this->mockUpstream([
            new Response(200, ['Content-Type' => 'application/json'], '{"tiles":[{"error":"maintenance"}]}'),
            new Response(200, ['Content-Type' => 'application/x-protobuf'], 'vector bytes'),
        ]);

        $tile = MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/tiles/city-default/directTiles/0/1/0/0.pbf');
        self::assertSame('vector bytes', $tile->body);
        self::assertSame(7, $tile->cacheBrowserTtl);
        self::assertSame($original, file_get_contents($tileJsonCache));
    }

    public function testGifWithPngContentTypeDoesNotReplacePngSprite(): void
    {
        $this->configureRemoteStyle(['upstreamFailureCache' => ['cacheBrowserTtlFail' => 7]]);
        $url = 'https://tiles.example.test/vector/sprite';
        $encoded = rtrim(strtr(base64_encode($url), '+/', '-_'), '=');
        $cachePath = $this->cacheDir . '/mapbox-style-proxy/city-default/sprite/' . sha1($url . '.png');
        $image = imagecreatetruecolor(1, 1);
        ob_start();
        imagepng($image);
        $png = ob_get_clean();
        ob_start();
        imagegif($image);
        $gif = ob_get_clean();
        $this->writeCacheFixture($cachePath, $png, 3000000);
        $this->mockUpstream([new Response(200, ['Content-Type' => 'image/png'], $gif)]);

        $stale = MapboxStyleProxy::handleRequest($this->cfg, "/map-assets/sprites/city-default/$encoded.png");
        self::assertSame($png, $stale->body);
        self::assertSame(7, $stale->cacheBrowserTtl);
        self::assertSame($png, file_get_contents($cachePath));
    }

    #[DataProvider('refreshModes')]
    public function testStyleRefreshCannotReplaceWorkingRouteWithDisallowedTemplate(array $options): void
    {
        $this->configureRemoteStyle($options);
        $stylePath = '/map-assets/styles/city-default.json';
        $tilePath = '/map-assets/tiles/city-default/directTiles/0/1/0/0.pbf';
        $cachePath = $this->remoteStyleCachePath();
        $original = (string)$this->remoteStyleResponse()->getBody();
        $mock = $this->mockUpstream([$this->remoteStyleResponse()]);
        $working = MapboxStyleProxy::handleRequest($this->cfg, $stylePath)->body;
        touch($cachePath, time() - 90000);

        $invalid = new Response(200, ['Content-Type' => 'application/json'],
            str_replace('tiles.example.test', 'blocked.example.test', $original));
        $mock->append($invalid);
        self::assertSame($working, MapboxStyleProxy::handleRequest($this->cfg, $stylePath)->body);
        self::assertSame($original, file_get_contents($cachePath));

        if (!isset($options['upstreamFailureCache'])) {
            $mock->append($invalid);
        }
        $mock->append(new Response(200, ['Content-Type' => 'application/x-protobuf'], 'tile bytes'));
        self::assertSame('tile bytes', MapboxStyleProxy::handleRequest($this->cfg, $tilePath)->body);
    }

    #[DataProvider('refreshModes')]
    public function testTileJsonRefreshCannotReplaceWorkingRouteWithDisallowedTemplate(array $options): void
    {
        $this->configureRemoteStyle($options);
        $upstream = 'https://tiles.example.test/vector/source.json';
        $this->writeCacheFixture($this->remoteStyleCachePath(),
            '{"version":8,"sources":{"directTiles":{"type":"vector","url":"' . $upstream . '"}},"layers":[]}');
        $cachePath = $this->cacheDir . '/mapbox-style-proxy/city-default/tilejson/' . sha1($upstream);
        $original = '{"tiles":["https://tiles.example.test/vector/{z}/{x}/{y}.pbf"]}';
        $this->writeCacheFixture($cachePath, $original, 90000);

        $this->mockUpstream([
            new Response(200, ['Content-Type' => 'application/json'],
                str_replace('tiles.example.test', 'blocked.example.test', $original)),
            new Response(200, ['Content-Type' => 'application/x-protobuf'], 'tile bytes'),
        ]);
        $response = MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/tiles/city-default/directTiles/0/1/0/0.pbf');
        self::assertSame('tile bytes', $response->body);
        self::assertSame($original, file_get_contents($cachePath));
    }

    #[DataProvider('refreshModes')]
    public function testFontCssRefreshKeepsConfiguredSubsetsAndIgnoresBadCachedCss(array $options): void
    {
        $this->configureRemoteStyle($options);
        $this->cfg['styles']['city-default']['webfonts'] = ['ubuntu' => [
            'version' => '5.2.8', 'faces' => ['400'], 'subsets' => ['latin'],
        ]];
        $this->cfg['styles']['city-default']['allowedHosts'][] = 'cdn.jsdelivr.net';
        $this->cfg['styles']['city-default']['allowedPathPrefixes'][] = '/npm/@fontsource/ubuntu@5.2.8/';
        $upstream = 'https://cdn.jsdelivr.net/npm/@fontsource/ubuntu@5.2.8/400.css';
        $cachePath = $this->cacheDir . '/mapbox-style-proxy/city-default/font-css/' . sha1($upstream);
        $original = "@font-face { font-family: Ubuntu; src: url(./files/ubuntu-latin-400-normal.woff2) format('woff2'); }";
        $bad = '/* no configured faces */';
        $path = '/map-assets/fonts/city-default/ubuntu/400.css';
        $this->writeCacheFixture($cachePath, $original, 3000000);
        $mock = $this->mockUpstream([
            new Response(200, ['Content-Type' => 'text/css'], $bad),
        ]);
        $stale = MapboxStyleProxy::handleRequest($this->cfg, $path);
        self::assertStringContainsString('/map-assets/fonts/city-default/ubuntu/latin-400-normal.woff2', $stale->body);
        self::assertSame($original, file_get_contents($cachePath));

        // A previously cached comment must not be served, even while its mtime is fresh.
        $this->writeCacheFixture($cachePath, $bad);
        if (is_file($cachePath . '.failure.json')) {
            unlink($cachePath . '.failure.json');
        }
        $mock->append(new Response(200, ['Content-Type' => 'text/css'], $bad));
        self::assertSame(503, MapboxStyleProxy::handleRequest($this->cfg, $path)->statusCode);
        self::assertCount(0, $mock, 'The proxy tried a refresh before returning the cold failure');
    }

    public static function refreshModes(): array
    {
        return [
            'with cooldown' => [['upstreamFailureCache' => []]],
            'with breaker' => [['upstreamCircuitBreaker' => []]],
        ];
    }

    public function testRejectedHalfOpenStyleProbeKeepsTheOldRouteAndReopensTheCircuit(): void
    {
        $this->configureRemoteStyle(['upstreamCircuitBreaker' => ['failureThreshold' => 1]]);
        $original = (string)$this->remoteStyleResponse()->getBody();
        $this->writeCacheFixture($this->remoteStyleCachePath(), $original, 90000);
        $tileCache = $this->cacheDir . '/mapbox-style-proxy/city-default/tile/'
            . sha1('https://tiles.example.test/vector/1/0/0.pbf');
        $this->writeCacheFixture($tileCache, 'cached tile');
        $mock = $this->mockUpstream([new Response(503)]);
        $path = '/map-assets/tiles/city-default/directTiles/0/1/0/0.pbf';
        self::assertSame('cached tile', MapboxStyleProxy::handleRequest($this->cfg, $path)->body);

        [$statePath] = glob($this->cacheDir . '/.upstream-circuits/*.json');
        $state = json_decode(file_get_contents($statePath), true, flags: JSON_THROW_ON_ERROR);
        $state['openUntil'] = time() - 1;
        file_put_contents($statePath, json_encode($state, JSON_THROW_ON_ERROR));
        $mock->append(new Response(200, ['Content-Type' => 'application/json'],
            str_replace('tiles.example.test', 'blocked.example.test', $original)));

        self::assertSame('cached tile', MapboxStyleProxy::handleRequest($this->cfg, $path)->body);
        self::assertSame($original, file_get_contents($this->remoteStyleCachePath()));
        $updated = json_decode(file_get_contents($statePath), true, flags: JSON_THROW_ON_ERROR);
        self::assertGreaterThan(time(), $updated['openUntil']);
        self::assertNotSame($state['generation'], $updated['generation']);
    }

    #[DataProvider('legacyMetadata')]
    public function testDefaultPathServesStylesAndWarmTilesWithWildcardMetadata(mixed $metadata): void
    {
        $this->configureRemoteStyle([]);
        unset($this->cfg['styles']['city-default']['attribution']);
        $style = json_decode((string)$this->remoteStyleResponse()->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $style['metadata'] = $metadata;
        $this->writeCacheFixture($this->remoteStyleCachePath(), json_encode($style, JSON_THROW_ON_ERROR));
        $this->writeWarmRemoteTile();
        $this->mockUpstream([]);

        $response = MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/styles/city-default.json');
        self::assertSame($metadata, json_decode($response->body, true, flags: JSON_THROW_ON_ERROR)['metadata']);
        $tile = MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/tiles/city-default/directTiles/0/1/0/0.pbf');
        self::assertSame('cached tile', $tile->body);
    }

    public static function legacyMetadata(): array
    {
        return ['scalar' => ['v17'], 'list' => [['archive', '2026']]];
    }

    public function testDefaultWarmTileIgnoresAnUnrelatedDisallowedSource(): void
    {
        $this->configureRemoteStyle([]);
        $style = json_decode((string)$this->remoteStyleResponse()->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $style['sources']['unrelated'] = ['type' => 'vector', 'url' => 'mapbox://other.tiles'];
        $this->writeCacheFixture($this->remoteStyleCachePath(), json_encode($style, JSON_THROW_ON_ERROR));
        $this->writeWarmRemoteTile();
        $this->mockUpstream([]);

        try {
            MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/styles/city-default.json');
            self::fail('The full style route must still apply the existing URL policy');
        } catch (UserException $error) {
            self::assertSame('Upstream URL is not allowed', $error->getMessage());
        }

        $tile = MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/tiles/city-default/directTiles/0/1/0/0.pbf');
        self::assertSame('cached tile', $tile->body);
    }

    public function testWarmTilesDoNotPrepareTheCompleteStyleAgain(): void
    {
        $this->configureRemoteStyle(['upstreamCircuitBreaker' => [], 'upstreamFailureCache' => []]);
        $style = json_decode((string)$this->remoteStyleResponse()->getBody(), true, flags: JSON_THROW_ON_ERROR);
        // Preparing the public style would reject this source. The requested tile does not depend on it.
        $style['sources']['unrelated'] = ['type' => 'vector', 'url' => 'mapbox://other.tiles'];
        $this->writeCacheFixture($this->remoteStyleCachePath(), json_encode($style, JSON_THROW_ON_ERROR));
        $this->writeWarmRemoteTile();
        $this->mockUpstream([]);

        $tile = MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/tiles/city-default/directTiles/0/1/0/0.pbf');
        self::assertSame('cached tile', $tile->body);
        self::assertSame(604800, $tile->cacheBrowserTtl);
    }

    public function testHalfOpenStyleProbeMustSerializeBeforeReplacingBytesOrClosingCircuit(): void
    {
        $this->configureRemoteStyle(['upstreamCircuitBreaker' => ['failureThreshold' => 1]]);
        $original = (string)$this->remoteStyleResponse()->getBody();
        $cachePath = $this->remoteStyleCachePath();
        $this->writeCacheFixture($cachePath, $original);
        $path = '/map-assets/styles/city-default.json';
        $expected = MapboxStyleProxy::handleRequest($this->cfg, $path)->body;
        touch($cachePath, time() - 90000);

        $mock = $this->mockUpstream([new Response(503)]);
        self::assertSame($expected, MapboxStyleProxy::handleRequest($this->cfg, $path)->body);
        [$statePath] = glob($this->cacheDir . '/.upstream-circuits/*.json');
        $state = json_decode(file_get_contents($statePath), true, flags: JSON_THROW_ON_ERROR);
        $state['openUntil'] = time() - 1;
        file_put_contents($statePath, json_encode($state, JSON_THROW_ON_ERROR));
        $mock->append(new Response(200, ['Content-Type' => 'application/json'],
            substr($original, 0, -1) . ',"extension":1e400}'));

        self::assertSame($expected, MapboxStyleProxy::handleRequest($this->cfg, $path)->body);
        self::assertSame($original, file_get_contents($cachePath));
        $updated = json_decode(file_get_contents($statePath), true, flags: JSON_THROW_ON_ERROR);
        self::assertGreaterThan(time(), $updated['openUntil']);
        self::assertNotSame($state['generation'], $updated['generation']);
        self::assertSame($expected, MapboxStyleProxy::handleRequest($this->cfg, $path)->body);
    }

    public function testTileJsonRefreshMustSerializeBeforeReplacingWorkingBytes(): void
    {
        $this->configureRemoteStyle(['upstreamFailureCache' => ['cacheBrowserTtlFail' => 7]]);
        $url = 'https://tiles.example.test/vector/source.json';
        $this->writeCacheFixture($this->remoteStyleCachePath(),
            '{"version":8,"sources":{"directTiles":{"type":"vector","url":"' . $url . '"}},"layers":[]}');
        $path = '/map-assets/tilejson/city-default/directTiles.json';
        $cachePath = $this->cacheDir . '/mapbox-style-proxy/city-default/tilejson/' . sha1($url);
        $original = '{"tiles":["https://tiles.example.test/vector/{z}/{x}/{y}.pbf"]}';
        $this->writeCacheFixture($cachePath, $original);
        $expected = MapboxStyleProxy::handleRequest($this->cfg, $path)->body;
        touch($cachePath, time() - 90000);

        $this->mockUpstream([new Response(200, ['Content-Type' => 'application/json'],
            substr($original, 0, -1) . ',"extension":1e400}')]);
        $response = MapboxStyleProxy::handleRequest($this->cfg, $path);
        self::assertSame($expected, $response->body);
        self::assertSame(7, $response->cacheBrowserTtl);
        self::assertSame($original, file_get_contents($cachePath));
    }

    public function testOptInStyleAllowsWildcardMetadataUntilARewriteWritesIt(): void
    {
        $this->configureRemoteStyle(['upstreamFailureCache' => []]);
        $style = json_decode((string)$this->remoteStyleResponse()->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $style['metadata'] = 'version marker';
        $cachePath = $this->remoteStyleCachePath();
        $raw = json_encode($style, JSON_THROW_ON_ERROR);
        $this->writeCacheFixture($cachePath, $raw);
        $this->mockUpstream([]);
        $path = '/map-assets/styles/city-default.json';
        $cfg = $this->cfg;
        unset($cfg['styles']['city-default']['attribution']);

        $response = MapboxStyleProxy::handleRequest($cfg, $path);
        self::assertSame('version marker', json_decode($response->body, true, flags: JSON_THROW_ON_ERROR)['metadata']);

        $this->mockUpstream([new Response(200, ['Content-Type' => 'application/json'], $raw)]);
        self::assertSame(503, MapboxStyleProxy::handleRequest($this->cfg, $path)->statusCode);
    }

    public function testOptInStyleResolvesRelativeTileJsonNamedZero(): void
    {
        $this->configureRemoteStyle(['upstreamFailureCache' => []]);
        $style = '{"version":8,"sources":{"directTiles":{"type":"vector","url":"0"}},"layers":[]}';
        $tileJson = '{"tiles":["https://tiles.example.test/vector/{z}/{x}/{y}.pbf"]}';
        $mock = $this->mockUpstream([
            new Response(200, ['Content-Type' => 'application/json'], $style),
            new Response(200, ['Content-Type' => 'application/json'], $tileJson),
            new Response(200, ['Content-Type' => 'application/x-protobuf'], 'tile bytes'),
        ]);

        $response = MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/styles/city-default.json');
        $source = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR)['sources']['directTiles'];
        self::assertSame('/map-assets/tilejson/city-default/directTiles.json', $source['url']);
        MapboxStyleProxy::handleRequest($this->cfg, $source['url']);
        self::assertSame('https://tiles.example.test/vector/0', (string)$mock->getLastRequest()->getUri());
        $tile = MapboxStyleProxy::handleRequest($this->cfg, '/map-assets/tiles/city-default/directTiles/0/1/0/0.pbf');
        self::assertSame('tile bytes', $tile->body);
    }

    #[DataProvider('spriteIndexModes')]
    public function testSpriteIndexAcceptsIntegralJsonNumbers(array $options): void
    {
        $this->configureRemoteStyle($options);
        $index = '{"marker":{"width":32.0,"height":1e1,"x":0,"y":0,"pixelRatio":1}}';
        $url = 'https://tiles.example.test/vector/sprite';
        $encoded = rtrim(strtr(base64_encode($url), '+/', '-_'), '=');
        $this->mockUpstream([new Response(200, ['Content-Type' => 'application/json'], $index)]);
        $response = MapboxStyleProxy::handleRequest($this->cfg, "/map-assets/sprites/city-default/$encoded.json");
        self::assertSame($index, $response->body);
    }

    public static function spriteIndexModes(): array
    {
        return ['default' => [[]], 'with validation' => [['upstreamFailureCache' => []]]];
    }

    private function writeWarmRemoteTile(): void
    {
        $cachePath = $this->cacheDir . '/mapbox-style-proxy/city-default/tile/'
            . sha1('https://tiles.example.test/vector/1/0/0.pbf');
        $this->writeCacheFixture($cachePath, 'cached tile');
    }

    private function remoteStyleCachePath(): string
    {
        return $this->cacheDir . '/mapbox-style-proxy/city-default/style/'
            . sha1('https://tiles.example.test/vector/style.json');
    }

    private function writeCacheFixture(string $path, string $body, int $age = 0): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $body);
        touch($path, time() - $age);
    }

    private function mockUpstream(array $responses): MockHandler
    {
        $mock = new MockHandler($responses);
        UpstreamFetcher::setHttpClient(new Client(['handler' => $mock, 'http_errors' => false]));
        return $mock;
    }

    private function configureRemoteStyle(array $options): void
    {
        $this->cfg['styles']['city-default']['upstreamStyleUrl'] = 'https://tiles.example.test/vector/style.json';
        $this->cfg['styles']['city-default'] += $options;
    }

    private function remoteStyleResponse(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'version' => 8,
            'sources' => ['directTiles' => [
                'type' => 'vector',
                'tiles' => ['https://tiles.example.test/vector/{z}/{x}/{y}.pbf'],
            ]],
            'layers' => [],
        ], JSON_THROW_ON_ERROR));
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
        UpstreamFetcher::setHttpClient(null);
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
