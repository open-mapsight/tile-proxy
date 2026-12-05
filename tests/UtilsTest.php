<?php
declare(strict_types=1);

namespace OpenMapsight\TileProxy\Tests;

use JsonException;
use OpenMapsight\TileProxy\Utils;
use PHPUnit\Framework\TestCase;

class UtilsTest extends TestCase
{
    public function testParseJsoncStringRemovesComments(): void
    {
        $jsonc = <<<JSON
        {
            // single line comment
            "key": "value", /* block
            comment */
            "another": "val" // end of line comment
        }
        JSON;

        $expected = [
            'key' => 'value',
            'another' => 'val'
        ];

        $this->assertEquals($expected, Utils::parseJsoncString($jsonc));
    }

    public function testParseJsoncStringThrowsOnInvalidJson(): void
    {
        $this->expectException(JsonException::class);
        Utils::parseJsoncString('{ "key": invalid }');
    }

    public function testParseJsoncStringRequiresObjectRoot(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Configuration JSON must be an object');
        Utils::parseJsoncString('"just a string"');
    }

    public function testAssertImageMimeTypePassesForSupportedTypes(): void
    {
        Utils::assertImageMimeType('image/png');
        Utils::assertImageMimeType('image/jpeg');
        Utils::assertImageMimeType('image/webp');
        $this->assertTrue(true); // Should reach here without exception
    }

    public function testAssertImageMimeTypeThrowsForUnsupportedType(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsupported image mime type: "image/tiff"');
        Utils::assertImageMimeType('image/tiff');
    }

    public function testMkdirpCreatesDirectory(): void
    {
        $testDir = __DIR__ . '/../temp_test_dir/nested/deeply';
        if (is_dir($testDir)) {
            @rmdir($testDir);
        }

        Utils::mkdirp($testDir);
        $this->assertDirectoryExists($testDir);

        // Cleanup
        @rmdir(__DIR__ . '/../temp_test_dir/nested/deeply');
        @rmdir(__DIR__ . '/../temp_test_dir/nested');
        @rmdir(__DIR__ . '/../temp_test_dir');
    }

    public function testWriteToFileWritesData(): void
    {
        $path = sys_get_temp_dir() . '/tile_proxy_write_test_' . uniqid() . '/file.bin';

        Utils::writeToFile($path, 'hello');

        $this->assertSame('hello', file_get_contents($path));

        unlink($path);
        rmdir(dirname($path));
    }

    public function testMapAssetBasePathPrefersNewKeyOverAlias(): void
    {
        $this->assertSame(
            '/map-assets',
            Utils::mapAssetBasePath([
                'mapAssetBasePath' => '/map-assets',
                'publicBasePath' => '/legacy',
            ])
        );
    }

    public function testMapAssetBasePathAcceptsPublicBasePathAlias(): void
    {
        $this->assertSame('/map-assets', Utils::mapAssetBasePath(['publicBasePath' => '/map-assets/']));
    }

    public function testWriteToFileThrowsWhenWriteFails(): void
    {
        $dir = sys_get_temp_dir() . '/tile_proxy_write_dir_' . uniqid();
        mkdir($dir);

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Could not write to file');
            Utils::writeToFile($dir, 'data');
        } finally {
            rmdir($dir);
        }
    }

    public function testWriteToFileReplacesTheFileInsteadOfRewritingItInPlace(): void
    {
        $dir = sys_get_temp_dir() . '/tile_proxy_atomic_' . bin2hex(random_bytes(6));
        $path = $dir . '/0-source-0';
        Utils::writeToFile($path, 'previous tile bytes');
        // A concurrent reader that opened the previous version, e.g. a request still streaming it.
        $reader = fopen($path, 'rb');

        try {
            Utils::writeToFile($path, 'next');

            $this->assertSame('previous tile bytes', stream_get_contents($reader));
            $this->assertSame('next', file_get_contents($path));
            $this->assertSame(['0-source-0'], array_values(array_diff(scandir($dir), ['.', '..'])));
        } finally {
            fclose($reader);
            @unlink($path);
            @rmdir($dir);
        }
    }

    public function testWriteToFileKeepsTheProcessUmaskPermissions(): void
    {
        $dir = sys_get_temp_dir() . '/tile_proxy_mode_' . bin2hex(random_bytes(6));
        $path = $dir . '/0-source-0';

        try {
            Utils::writeToFile($path, 'first');
            Utils::writeToFile($path, 'second');
            clearstatcache();

            $this->assertSame(0666 & ~umask(), fileperms($path) & 0777);
        } finally {
            @unlink($path);
            @rmdir($dir);
        }
    }

    public function testWriteToFileLeavesNoTemporaryFileWhenTheReplacementFails(): void
    {
        $dir = sys_get_temp_dir() . '/tile_proxy_failed_write_' . bin2hex(random_bytes(6));
        mkdir($dir . '/0-source-0', 0777, true);

        try {
            Utils::writeToFile($dir . '/0-source-0', 'data');
            $this->fail('Replacing a directory must fail');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('Could not write to file', $error->getMessage());
            $this->assertSame(['0-source-0'], array_values(array_diff(scandir($dir), ['.', '..'])));
        } finally {
            rmdir($dir . '/0-source-0');
            rmdir($dir);
        }
    }

    public function testBytesToImageRejectsUndecodableData(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Image data could not be decoded');

        // A truncated PNG, as a torn cache read or a broken upstream response would produce.
        Utils::bytesToImage("\x89PNG\r\n\x1a\n\0\0\0\rIHDR");
    }

    public function testBytesToImageRejectsEmptyDataWithoutValueError(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Image data could not be decoded');

        Utils::bytesToImage('');
    }
}
