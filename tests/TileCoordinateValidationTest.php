<?php
declare(strict_types=1);

namespace OpenMapsight\TileProxy\Tests;

use OpenMapsight\TileProxy\Base;
use OpenMapsight\TileProxy\UserException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class TileCoordinateValidationTest extends TestCase
{
    private string $tempDir;
    private string $tile;
    private array $savedGet;

    #[DataProvider('invalidCoordinates')]
    public function testInvalidCoordinatesAreRejectedBeforeTouchingTheCache(array $get): void
    {
        $_GET = $get;
        $before = $this->files();

        try {
            $response = Base::handleTileRequest($this->config());
            $this->fail('Expected a 400 response, got ' . ($response->isNotFound() ? '404' : '200'));
        } catch (UserException $error) {
            $this->assertStringContainsString('tile coordinate', $error->getMessage());
        }

        $this->assertSame($before, $this->files());
    }

    public static function invalidCoordinates(): array
    {
        $tile = static fn (mixed $y, mixed $x = '0', mixed $z = '0'): array => ['z' => $z, 'x' => $x, 'y' => $y];

        return [
            'dot segments in y' => [$tile('../../../escape')],
            'dot segments in x' => [$tile('escape', '../../..')],
            'dot segments in z' => [$tile('escape', '..', '..')],
            'literal percent-encoded dots' => [$tile('%2e%2e/%2e%2e/%2e%2e/escape')],
            'backslashes' => [$tile('..\\..\\..\\escape')],
            'absolute path' => [$tile('/tmp/escape')],
            'NUL byte' => [$tile("0\0")],
            'NUL byte before dot segments' => [$tile("0\0/../../../escape")],
            'negative' => [$tile('-1')],
            'fraction' => [$tile('1.5')],
            'exponent' => [$tile('1e3')],
            'hexadecimal' => [$tile('0x1')],
            'plus sign' => [$tile('+1')],
            'leading space' => [$tile(' 1')],
            'trailing newline' => [$tile("1\n")],
            'non-ASCII digit' => [$tile("\u{0661}")],
            'empty' => [$tile('')],
            'more than ten digits' => [$tile('12345678901')],
            'array' => [$tile(['0'])],
            'missing' => [['z' => '0', 'x' => '0']],
        ];
    }

    public function testValidCoordinatesAreServed(): void
    {
        $_GET = ['z' => '1', 'x' => '0', 'y' => '1'];
        $this->assertSame($this->tile, Base::handleTileRequest($this->config())->body);

        $_GET = ['z' => 1, 'x' => 0, 'y' => 1];
        $this->assertSame($this->tile, Base::handleTileRequest($this->config())->body);
    }

    public function testLeadingZerosResolveToTheCanonicalTile(): void
    {
        $_GET = ['z' => '01', 'x' => '00', 'y' => '001'];

        $this->assertSame($this->tile, Base::handleTileRequest($this->config())->body);
        $this->assertFileExists($this->tempDir . '/cache/1/0/1-source-0');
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

    /** @return list<string> */
    private function files(): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tempDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $file) {
            $files[] = substr($file->getPathname(), strlen($this->tempDir));
        }
        sort($files);

        return $files;
    }

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/tile_proxy_coords_' . bin2hex(random_bytes(8));
        mkdir($this->tempDir . '/upstream/1/0', 0777, true);
        mkdir($this->tempDir . '/cache');
        $image = imagecreatetruecolor(1, 1);
        $this->assertNotFalse($image);
        ob_start();
        imagepng($image);
        $this->tile = (string)ob_get_clean();
        file_put_contents($this->tempDir . '/upstream/1/0/1.png', $this->tile);
        // Traversal probes resolve here; a vulnerable proxy would serve and cache it outside the cache root.
        file_put_contents($this->tempDir . '/escape.png', $this->tile);
        $this->savedGet = $_GET;
    }

    protected function tearDown(): void
    {
        $_GET = $this->savedGet;
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tempDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->tempDir);
    }
}
