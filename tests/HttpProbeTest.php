<?php
declare(strict_types=1);

namespace OpenMapsight\TileProxy\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Sends crafted tile requests through PHP's built-in web server on the loopback interface, so query
 * decoding, status codes and headers are those of a real SAPI.
 */
class HttpProbeTest extends TestCase
{
    public const PROBES = [
        'dot segments' => 'z=0&x=0&y=../../../escape',
        'encoded slashes' => 'z=0&x=0&y=..%2F..%2F..%2Fescape',
        'encoded dots' => 'z=0&x=0&y=%2e%2e%2f%2e%2e%2f%2e%2e%2fescape',
        'double-encoded dots' => 'z=0&x=0&y=%252e%252e%252f%252e%252e%252fescape',
        'backslashes' => 'z=0&x=0&y=..%5C..%5C..%5Cescape',
        'NUL byte' => 'z=0&x=0&y=0%00',
        'NUL byte then dot segments' => 'z=0&x=0&y=0%00%2F..%2F..%2F..%2Fescape',
        'dot segments in x' => 'z=0&x=..%2F..&y=0',
        'dot segments in z' => 'z=..&x=..&y=escape',
        'negative' => 'z=0&x=0&y=-1',
        'array' => 'z=0&x=0&y[]=0',
        'missing y' => 'z=0&x=0',
        'prefix dot segments' => 'z=0&x=0&y=0&style=..%2F..%2Fescape',
        'prefix NUL byte' => 'z=0&x=0&y=0&style=day%00',
    ];

    private string $tempDir;
    private string $tile;
    /** @var resource|null */
    private $server = null;
    private int $port;

    public function testCraftedTileRequestsAreRejectedWithoutCreatingFiles(): void
    {
        $before = $this->files();
        $statuses = [];
        foreach (self::PROBES as $name => $query) {
            $statuses[$name] = $this->get('/tile?' . $query)['status'];
        }

        $this->assertSame(array_fill_keys(array_keys(self::PROBES), 400), $statuses);
        $this->assertSame($before, $this->files(), 'Probes must not create files anywhere');
    }

    public function testBadRequestMessagesAreServedAsPlainText(): void
    {
        $response = $this->get('/tile?z=0&x=0&y=0&style=%3Cscript%3Ealert(1)%3C%2Fscript%3E');

        $this->assertSame(400, $response['status']);
        $this->assertStringStartsWith('text/plain', $response['headers']['content-type'] ?? '');
        $this->assertSame('nosniff', $response['headers']['x-content-type-options'] ?? null);
    }

    public function testValidTileIsServed(): void
    {
        $response = $this->get('/tile?z=0&x=0&y=0');

        $this->assertSame(200, $response['status']);
        $this->assertSame('image/png', $response['headers']['content-type'] ?? null);
        $this->assertSame($this->tile, $response['body']);
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function get(string $path): array
    {
        $socket = stream_socket_client('tcp://127.0.0.1:' . $this->port, $errno, $error, 5);
        $this->assertIsResource($socket, $error);
        stream_set_timeout($socket, 10);
        fwrite($socket, "GET $path HTTP/1.0\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n");
        $raw = (string)stream_get_contents($socket);
        fclose($socket);

        [$head, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        $lines = explode("\r\n", $head);
        $this->assertMatchesRegularExpression('#^HTTP/1\.[01] \d{3}#', $lines[0]);
        $headers = [];
        foreach (array_slice($lines, 1) as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $headers[strtolower(trim($name))] = trim($value);
        }

        return ['status' => (int)substr($lines[0], 9, 3), 'headers' => $headers, 'body' => $body];
    }

    /** @return list<string> */
    private function files(): array
    {
        // Scan the parent of the probe root too: `z=..&x=..` resolves above it.
        $base = dirname($this->tempDir);
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($base, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $file) {
            $files[] = substr($file->getPathname(), strlen($base));
        }
        sort($files);

        return $files;
    }

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/tile_proxy_http_' . bin2hex(random_bytes(8));
        $this->tempDir = $base . '/root';
        mkdir($this->tempDir . '/upstream/0/0', 0777, true);
        mkdir($this->tempDir . '/cache');
        mkdir($base . '/docroot');
        $image = imagecreatetruecolor(1, 1);
        $this->assertNotFalse($image);
        ob_start();
        imagepng($image);
        $this->tile = (string)ob_get_clean();
        file_put_contents($this->tempDir . '/upstream/0/0/0.png', $this->tile);
        file_put_contents($this->tempDir . '/escape.png', $this->tile);

        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        $this->assertIsResource($server, $error);
        $this->port = (int)substr(strrchr((string)stream_socket_get_name($server, false), ':'), 1);
        fclose($server);

        $this->server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $this->port, '-t', $base . '/docroot', __DIR__ . '/fixtures/http-front.php'],
            [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['TILE_PROXY_PROBE_ROOT' => $this->tempDir] + getenv()
        );
        $this->assertIsResource($this->server);

        $deadline = hrtime(true) + 5_000_000_000;
        while (($probe = @stream_socket_client('tcp://127.0.0.1:' . $this->port, $errno, $error, 0.2)) === false) {
            $this->assertLessThan($deadline, hrtime(true), 'PHP built-in server did not start: ' . $error);
            usleep(20000);
        }
        fclose($probe);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }

        $base = dirname($this->tempDir);
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($base, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($base);
    }
}
