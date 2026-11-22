<?php
declare(strict_types=1);

namespace OpenMapsight\TileProxy\Tests;

use OpenMapsight\TileProxy\Metadata;
use OpenMapsight\TileProxy\MetadataScope;
use PHPUnit\Framework\TestCase;

class MetadataTest extends TestCase
{
    private string $tempFile;

    public function testMetadataReadWrite(): void
    {
        $meta = new Metadata($this->tempFile);
        $meta->foo = 'bar';
        $this->assertEquals('bar', $meta->foo);

        Metadata::save($meta);
        $this->assertFileExists($this->tempFile);

        $json = json_decode(file_get_contents($this->tempFile), true);
        $this->assertEquals(['foo' => 'bar'], $json);

        $meta2 = new Metadata($this->tempFile);
        $this->assertEquals('bar', $meta2->foo);
    }

    public function testUserMetadataCanStillStoreCacheRootKey(): void
    {
        $meta = new Metadata($this->tempFile, cacheRoot: '/cache');
        $meta->cacheRoot = 'metadata value';
        Metadata::save($meta);
        self::assertSame('/cache', $meta->getCacheRoot());
        self::assertSame('metadata value', (new Metadata($this->tempFile))->cacheRoot);
    }

    public function testMetadataScope(): void
    {
        $meta = new Metadata($this->tempFile);
        $scope = new MetadataScope($meta, 'prefix');

        $scope->test = 'value';
        $this->assertEquals('value', $scope->test);
        $this->assertEquals('value', $meta->{'prefix|test'});
        $scope->setLast4xx(123);
        $this->assertSame(123, $scope->getLast4xx());

        Metadata::save($meta);

        $json = json_decode(file_get_contents($this->tempFile), true);
        $this->assertEquals(['prefix|test' => 'value', 'prefix|last4xx' => 123], $json);
    }

    public function testMetadataScopeSaveDelegatesToRootMetadata(): void
    {
        $meta = new Metadata($this->tempFile);
        $scope = new MetadataScope(new MetadataScope($meta, 'outer'), 'inner');

        $scope->retryAt = 123;
        MetadataScope::save($scope);

        $json = json_decode(file_get_contents($this->tempFile), true);
        $this->assertEquals(['outer|inner|retryAt' => 123], $json);
    }

    public function testSaveReplacesMetadataInsteadOfRewritingItInPlace(): void
    {
        $meta = new Metadata($this->tempFile);
        $meta->{'source|last5xx'} = 100;
        Metadata::save($meta);
        // A reader that opened the previous metadata must never see it truncated or half rewritten.
        $reader = fopen($this->tempFile, 'rb');

        try {
            $next = new Metadata($this->tempFile);
            $next->{'source|last4xx'} = 200;
            Metadata::save($next);

            $this->assertSame('{"source|last5xx":100}', stream_get_contents($reader));
            $this->assertSame(
                ['source|last5xx' => 100, 'source|last4xx' => 200],
                json_decode(file_get_contents($this->tempFile), true)
            );
        } finally {
            fclose($reader);
        }
    }

    protected function setUp(): void
    {
        $this->tempFile = tempnam(sys_get_temp_dir(), 'metadata_test');
    }

    protected function tearDown(): void
    {
        if (file_exists($this->tempFile)) {
            unlink($this->tempFile);
        }
    }
}
