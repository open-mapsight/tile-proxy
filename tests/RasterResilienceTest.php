<?php
declare(strict_types=1);

namespace OpenMapsight\TileProxy\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use OpenMapsight\TileProxy\Base;
use OpenMapsight\TileProxy\FileLock;
use OpenMapsight\TileProxy\HttpResponse;
use OpenMapsight\TileProxy\Metadata;
use OpenMapsight\TileProxy\UpstreamCircuitBreaker;
use OpenMapsight\TileProxy\UpstreamFetcher;
use OpenMapsight\TileProxy\UpstreamFetchResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/** How raster requests combine the resilience options with locks and shared reads, and stay unchanged without them. */
class RasterResilienceTest extends TestCase
{
    private string $root;
    private string $png;
    private MockHandler $mock;
    private array $history = [];
    private array $savedGet;
    private array $savedServer;

    #[DataProvider('sharedReads')]
    public function testWithoutOptionsRepeatedFailuresNeverSkipTheUpstream(bool $sharedReads): void
    {
        $src = ['cacheServer5xxTtl' => 0] + $this->src('src');
        $this->useUpstream(array_fill(0, 12, new Response(503)));
        for ($y = 0; $y < 12; ++$y) {
            $response = $this->request([$src], $y, ['cacheSharedReads' => $sharedReads]);
            self::assertTrue($response->isNotFound());
            self::assertNull($response->cacheBrowserTtl, 'A 404 has no cache headers by default');
        }

        self::assertCount(12, $this->history);
        self::assertArrayNotHasKey('timeout', $this->history[0]['options']);
        self::assertSame(['last5xx'], $this->metadataKeys(0));
        self::assertDirectoryDoesNotExist($this->root . '/' . UpstreamCircuitBreaker::DIRECTORY);
    }

    public function testWithoutOptionsAnUpstream404UsesTheGeneral4xxCooldown(): void
    {
        $this->useUpstream([new Response(404)]);
        $this->request([$this->src('src')]);
        self::assertNull($this->request([$this->src('src')])->cacheBrowserTtl);
        self::assertCount(1, $this->history);
        self::assertSame(['last4xx'], $this->metadataKeys(0));
    }

    public function testWithoutOptionsAMergedTileKeepsTheSourceMTime(): void
    {
        self::assertSame(1000, $this->mergedTileMTimeAfterLateOverlay([]));
    }

    public function testMergedTileGetsANewMTimeWhenAMissingLayerRecovers(): void
    {
        self::assertGreaterThan(1000, $this->mergedTileMTimeAfterLateOverlay([
            'upstreamCircuitBreaker' => ['failureThreshold' => 100],
        ]));
    }

    public function testMetadataWrittenByEarlierVersionsIsStillHonoured(): void
    {
        mkdir($this->root . '/1/0', 0777, true);
        file_put_contents($this->root . '/1/0/0-.metadata', json_encode(['|src|last4xx' => time() - 10]));
        $this->useUpstream([]);
        $src = $this->src('src') + ['upstreamCircuitBreaker' => [], 'cacheServer404Ttl' => 60];
        self::assertTrue($this->request([$src])->isNotFound());
        self::assertCount(0, $this->history);
        self::assertSame(time() - 10, (new Metadata($this->root . '/1/0/0-.metadata'))->{'|src|last4xx'});
    }

    #[DataProvider('sharedReads')]
    public function testOpenCircuitServesExpiredTilesAndKeepsTheirAge(bool $sharedReads): void
    {
        $src = $this->src('src') + ['upstreamCircuitBreaker' => []];
        $path = $this->cacheExpiredTile($src);
        $this->openCircuit('src');

        $response = $this->request([$src], 0, ['cacheSharedReads' => $sharedReads]);
        self::assertSame($this->png, $response->body);
        self::assertSame(120, $response->cacheBrowserTtl);
        self::assertSame(1000, $response->cacheMTime);
        clearstatcache();
        self::assertSame(1000, filemtime($path));
        self::assertCount(0, $this->history);
    }

    public function testOpenCircuitServesExpiredTilesUnderTheSharedLock(): void
    {
        $src = $this->src('src') + ['upstreamCircuitBreaker' => []];
        $this->cacheExpiredTile($src);
        $this->openCircuit('src');

        // Another reader holds the shared lock, so an exclusive one cannot be taken.
        $reader = FileLock::acquire($this->root . '/1/0/0-.metadata', 0, false, true);
        self::assertNotNull($reader);
        try {
            self::assertSame($this->png, $this->request([$src])->body);
        } finally {
            $reader->release();
        }
    }

    public function testExpiredTileIsServedWhileAnotherRequestWaitsForTheUpstream(): void
    {
        $src = $this->src('src') + ['upstreamCircuitBreaker' => []];
        $this->cacheExpiredTile($src);
        $refresh = FileLock::acquire($this->root . '/1/0/0-.metadata', 0);
        self::assertNotNull($refresh);

        try {
            $response = $this->request([$src]);
            self::assertSame($this->png, $response->body);
            self::assertSame(120, $response->cacheBrowserTtl);
            self::assertCount(0, $this->history);

            foreach ([[$this->src('src'), []], [$src, ['cacheSharedReads' => false]]] as [$op, $options]) {
                try {
                    $this->request([$op], 0, $options);
                    self::fail('Without a circuit breaker or without shared reads the lock timeout is an error');
                } catch (RuntimeException $error) {
                    self::assertStringContainsString('Can not lock', $error->getMessage());
                }
            }
        } finally {
            $refresh->release();
        }
    }

    public function testFalseDisablesTheCircuitBreaker(): void
    {
        $this->useUpstream([new Response(503)]);
        $this->request([$this->src('src') + ['upstreamCircuitBreaker' => false]]);
        self::assertDirectoryDoesNotExist($this->root . '/' . UpstreamCircuitBreaker::DIRECTORY);
    }

    public static function sharedReads(): array
    {
        return ['shared reads' => [true], 'exclusive reads' => [false]];
    }

    /** Serve base plus missing overlay, let the overlay recover, and return the mtime of the next cache hit. */
    private function mergedTileMTimeAfterLateOverlay(array $options): ?int
    {
        file_put_contents($this->root . '/base.png', $this->png);
        $ops = [
            ['urls' => ['file://' . $this->root . '/base.png'], 'cacheServerTtl' => PHP_INT_MAX] + $this->src('base'),
            ['op' => 'merge', 'cacheServerName' => 'merged', 'ops' => [
                ['cacheServer5xxTtl' => 0, 'cacheServerTtl' => PHP_INT_MAX] + $this->src('overlay') + $options,
            ]],
        ];
        $this->useUpstream([new Response(503), new Response(200, ['Content-Type' => 'image/png'], $this->png)]);
        self::assertSame(120, $this->request($ops)->cacheBrowserTtl);
        foreach (glob($this->root . '/1/0/0-*-[0-9]') as $path) {
            touch($path, 1000);
        }
        clearstatcache();

        self::assertGreaterThan(1000, $this->request($ops)->cacheMTime, 'The overlay was merged now');
        clearstatcache();
        $hit = $this->request($ops);
        self::assertCount(2, $this->history);

        return $hit->cacheMTime;
    }

    private function cacheExpiredTile(array $src): string
    {
        $this->useUpstream([new Response(200, ['Content-Type' => 'image/png'], $this->png)]);
        $this->request([$src]);
        $path = $this->root . '/1/0/0-src-0';
        touch($path, 1000);
        clearstatcache();
        $this->useUpstream([]);

        return $path;
    }

    private function openCircuit(string $source): void
    {
        (new UpstreamCircuitBreaker($this->root, ['failureThreshold' => 1]))->fetch(
            'raster:' . $source,
            'https://upstream.test/',
            static fn () => new UpstreamFetchResult(null, 503, false)
        );
    }

    /** @return list<string> */
    private function metadataKeys(int $y): array
    {
        $data = json_decode(file_get_contents($this->root . '/1/0/' . $y . '-.metadata'), true, flags: JSON_THROW_ON_ERROR);

        return array_map(static fn (string $key): string => substr(strrchr($key, '|'), 1), array_keys($data));
    }

    private function request(array $ops, int $y = 0, array $options = []): HttpResponse
    {
        $_GET = ['z' => '1', 'x' => '0', 'y' => (string)$y];

        return Base::handleTileRequest($options + [
            'cacheServerPath' => $this->root,
            'cacheLockTimeout' => 0.05,
            'ops' => $ops,
        ]);
    }

    private function useUpstream(array $responses): void
    {
        $this->history = [];
        $this->mock = new MockHandler($responses);
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->history));
        UpstreamFetcher::setHttpClient(new Client(['handler' => $stack, 'http_errors' => false]));
    }

    private function src(string $name): array
    {
        return [
            'cacheServerName' => $name,
            'urls' => ['https://upstream.test/{z}/{x}/{y}.png'],
            'mimeType' => 'image/png',
            'cacheBrowserTtl' => 3600,
            'cacheBrowserTtlFail' => 120,
            'cacheServerTtl' => 3600,
        ];
    }

    protected function setUp(): void
    {
        $this->savedGet = $_GET;
        $this->savedServer = $_SERVER;
        unset($_SERVER['HTTP_IF_MODIFIED_SINCE']);
        $this->root = sys_get_temp_dir() . '/tile_proxy_raster_resilience_' . bin2hex(random_bytes(8));
        mkdir($this->root);
        ob_start();
        imagepng(imagecreatetruecolor(1, 1));
        $this->png = (string)ob_get_clean();
    }

    protected function tearDown(): void
    {
        $_GET = $this->savedGet;
        $_SERVER = $this->savedServer;
        UpstreamFetcher::setHttpClient(null);
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }
}
