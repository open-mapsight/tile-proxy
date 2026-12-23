<?php
declare(strict_types=1);

namespace OpenMapsight\TileProxy\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use OpenMapsight\TileProxy\Proxy;
use OpenMapsight\TileProxy\UpstreamFetcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class ProxyTest extends TestCase
{
    public function testDetectsMapboxAssetRequests(): void
    {
        $cfg = [
            'mapAssetBasePath' => '/map-assets',
            'styles' => ['city-default' => []],
            'ops' => [['cacheServerName' => 'base']],
        ];

        $this->assertTrue(Proxy::isMapboxAssetRequest($cfg, '/map-assets/styles/city-default.json'));
        $this->assertTrue(Proxy::isMapboxAssetRequest($cfg, '/map-assets/tiles/city-default/source/0/0/0/0.pbf'));
        $this->assertFalse(Proxy::isMapboxAssetRequest($cfg, '/tiles?x=0&y=0&z=0'));
        $this->assertFalse(Proxy::isMapboxAssetRequest($cfg, '/other/styles/city-default.json'));
    }

    /**
     * Every kind of URL that the style proxy hands out has to reach it again in a combined configuration.
     */
    #[DataProvider('mapAssetRoutes')]
    public function testCombinedConfigurationRoutesMapAssets(string $path): void
    {
        $cfg = [
            'mapAssetBasePath' => '/map-assets',
            'styles' => ['city-default' => []],
            'ops' => [['cacheServerName' => 'base']],
        ];

        $this->assertTrue(Proxy::isMapboxAssetRequest($cfg, '/map-assets/' . $path));
        $this->assertFalse(Proxy::isMapboxAssetRequest($cfg, '/' . $path));
        $this->assertFalse(Proxy::isMapboxAssetRequest(['ops' => $cfg['ops']], '/map-assets/' . $path));
    }

    public static function mapAssetRoutes(): array
    {
        return [
            'style' => ['styles/city-default.json'],
            'TileJSON' => ['tilejson/city-default/source.json'],
            'vector tile' => ['tiles/city-default/source/0/0/0/0.pbf'],
            'sprite' => ['sprites/city-default/c3ByaXRl.png'],
            'glyphs' => ['glyphs/city-default/Z2x5cGhz/Noto%20Sans/0-255.pbf'],
            'font CSS' => ['fonts/city-default/ubuntu/400.css'],
            'font file' => ['fonts/city-default/ubuntu/latin-400-normal.woff2'],
        ];
    }

    public function testCombinedConfigurationServesFonts(): void
    {
        $css = "@font-face { font-family: Ubuntu; src: url(./files/ubuntu-latin-400-normal.woff2) format('woff2'); }";
        $cacheDir = sys_get_temp_dir() . '/tile_proxy_fonts_' . bin2hex(random_bytes(8));
        $savedServer = $_SERVER;
        UpstreamFetcher::setHttpClient(new Client(['http_errors' => false, 'handler' => new MockHandler([
            new Response(200, ['Content-Type' => 'text/css'], $css),
            new Response(200, ['Content-Type' => 'font/woff2'], 'font bytes'),
        ])]));
        $cfg = [
            'cacheServerPath' => $cacheDir,
            'mapAssetBasePath' => '/map-assets',
            'ops' => [['cacheServerName' => 'base']],
            'styles' => ['city-default' => [
                'upstreamStyleUrl' => 'https://tiles.example.test/style.json',
                'allowedHosts' => ['cdn.jsdelivr.net'],
                'allowedPathPrefixes' => ['/npm/@fontsource/ubuntu@5.2.8/'],
                'webfonts' => ['ubuntu' => ['version' => '5.2.8', 'faces' => ['400'], 'subsets' => ['latin']]],
            ]],
        ];

        try {
            $response = $this->respond($cfg, '/map-assets/fonts/city-default/ubuntu/400.css');
            $this->assertStringContainsString('/map-assets/fonts/city-default/ubuntu/latin-400-normal.woff2', $response);
            $this->assertSame(
                'font bytes',
                $this->respond($cfg, '/map-assets/fonts/city-default/ubuntu/latin-400-normal.woff2')
            );
        } finally {
            $_SERVER = $savedServer;
            UpstreamFetcher::setHttpClient(null);
            if (is_dir($cacheDir)) {
                $files = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($cacheDir, RecursiveDirectoryIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($files as $file) {
                    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
                }
                rmdir($cacheDir);
            }
        }
    }

    private function respond(array $cfg, string $path): string
    {
        $_SERVER['REQUEST_URI'] = $path;
        ob_start();
        try {
            @Proxy::run($cfg);
        } finally {
            $output = (string)ob_get_clean();
        }

        return $output;
    }

    public function testPublicBasePathAliasStillWorks(): void
    {
        $cfg = [
            'publicBasePath' => '/map-assets',
            'styles' => ['city-default' => []],
        ];

        $this->assertTrue(Proxy::isMapboxAssetRequest($cfg, '/map-assets/styles/city-default.json'));
    }

    public function testDetectsMapboxRoutesWithoutMapAssetBasePath(): void
    {
        $cfg = [
            'styles' => ['city-default' => []],
        ];

        $this->assertTrue(Proxy::isMapboxAssetRequest($cfg, '/styles/city-default.json'));
        $this->assertFalse(Proxy::isMapboxAssetRequest($cfg, '/health'));
    }
}
