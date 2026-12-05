<?php
declare(strict_types=1);

namespace OpenMapsight\TileProxy\Tests;

use OpenMapsight\TileProxy\Base;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class NotFoundCleanupTest extends TestCase
{
    private string $tempDir;
    private array $savedGet;

    public function testMissingUpstreamTileLeavesNoLockFileOrDirectories(): void
    {
        $this->assertTrue(Base::handleTileRequest($this->config())->isNotFound());

        $this->assertSame([], $this->cacheEntries());
    }

    public function testEmptyLockFileFromAnEarlierMissIsRemoved(): void
    {
        mkdir($this->tempDir . '/cache/3/4', 0777, true);
        touch($this->metadataPath());

        $this->assertTrue(Base::handleTileRequest($this->config())->isNotFound());

        $this->assertSame([], $this->cacheEntries());
    }

    public function testUpstreamCooldownStateIsKept(): void
    {
        mkdir($this->tempDir . '/cache/3/4', 0777, true);
        $metadata = json_encode(['source|last4xx' => time()]);
        file_put_contents($this->metadataPath(), $metadata);

        $this->assertTrue(Base::handleTileRequest($this->config())->isNotFound());

        // The 4xx marker is what keeps cacheServer4xxTtl from re-fetching a missing tile on every request.
        $this->assertSame($metadata, file_get_contents($this->metadataPath()));
    }

    public function testLockFileIsKeptWhileOtherCacheFilesOfTheTileRemain(): void
    {
        mkdir($this->tempDir . '/cache/3/4', 0777, true);
        file_put_contents($this->tempDir . '/cache/3/4/5-overlay-0', 'overlay');

        $this->assertTrue(Base::handleTileRequest($this->config())->isNotFound());

        // CachePruner only expires tile files that still have their metadata file.
        $this->assertFileExists($this->metadataPath());
        $this->assertFileExists($this->tempDir . '/cache/3/4/5-overlay-0');
    }

    public function testSiblingTilesKeepTheirDirectory(): void
    {
        mkdir($this->tempDir . '/upstream/3/4', 0777, true);
        file_put_contents($this->tempDir . '/upstream/3/4/6.png', 'tile 3/4/6');
        $_GET = ['z' => '3', 'x' => '4', 'y' => '6'];
        $this->assertSame('tile 3/4/6', Base::handleTileRequest($this->config())->body);

        $_GET = ['z' => '3', 'x' => '4', 'y' => '5'];
        $this->assertTrue(Base::handleTileRequest($this->config())->isNotFound());

        $this->assertSame(['3', '3/4', '3/4/6-.metadata', '3/4/6-source-0'], $this->cacheEntries());
    }

    private function config(): array
    {
        return [
            'cacheServerPath' => $this->tempDir . '/cache',
            'cacheLockTimeout' => 0,
            'ops' => [[
                'cacheServerName' => 'source',
                'urls' => ['file://' . $this->tempDir . '/upstream/{z}/{x}/{y}.png'],
                'mimeType' => 'image/png',
                'cacheBrowserTtl' => 60,
                'cacheServerTtl' => 3600,
            ]],
        ];
    }

    private function metadataPath(): string
    {
        return $this->tempDir . '/cache/3/4/5-.metadata';
    }

    /** @return list<string> */
    private function cacheEntries(): array
    {
        $root = $this->tempDir . '/cache';
        $entries = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $file) {
            $entries[] = substr($file->getPathname(), strlen($root) + 1);
        }
        sort($entries);

        return $entries;
    }

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/tile_proxy_404_' . bin2hex(random_bytes(8));
        mkdir($this->tempDir . '/cache', 0777, true);
        mkdir($this->tempDir . '/upstream');
        $this->savedGet = $_GET;
        $_GET = ['z' => '3', 'x' => '4', 'y' => '5'];
    }

    protected function tearDown(): void
    {
        $_GET = $this->savedGet;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tempDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->tempDir);
    }
}
