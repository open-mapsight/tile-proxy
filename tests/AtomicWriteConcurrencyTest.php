<?php
declare(strict_types=1);

namespace OpenMapsight\TileProxy\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Lock-free readers (yoloOnLockTimeout, sidecars reading the same cache) must only ever see a
 * complete previous or next version of a cache file while another process rewrites it.
 */
class AtomicWriteConcurrencyTest extends TestCase
{
    private string $tempDir;

    #[DataProvider('cacheFiles')]
    public function testConcurrentReadersNeverSeeAPartialWrite(string $mode, string $filename): void
    {
        $path = $this->tempDir . '/' . $filename;
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/atomic-write-worker.php', $mode, $path, '0.9'],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($process);
        stream_set_timeout($pipes[1], 10);

        try {
            $this->assertSame("READY\n", fgets($pipes[1]));

            $reads = 0;
            $torn = 0;
            $deadline = hrtime(true) + 750_000_000;
            while (hrtime(true) < $deadline) {
                $data = @file_get_contents($path);
                ++$reads;
                if ($data === false || !self::isComplete($mode, $data)) {
                    ++$torn;
                }
            }

            $this->assertGreaterThan(100, $reads);
            $this->assertSame(0, $torn, $torn . ' of ' . $reads . ' reads saw a partially written file');
        } finally {
            fclose($pipes[0]);
            stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), $errors);
        }
    }

    public static function cacheFiles(): array
    {
        return [
            'tile checkpoint' => ['tile', '0-source-0'],
            'metadata' => ['metadata', '0-.metadata'],
        ];
    }

    private static function isComplete(string $mode, string $data): bool
    {
        if ($mode === 'metadata') {
            $decoded = json_decode($data, true);
            return is_array($decoded)
                && in_array(strlen((string)($decoded['source|blob'] ?? '')), [200000, 20000], true);
        }

        return $data === str_repeat('A', 262144) || $data === str_repeat('B', 65536);
    }

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/tile_proxy_atomic_' . bin2hex(random_bytes(8));
        mkdir($this->tempDir);
    }

    protected function tearDown(): void
    {
        foreach (scandir($this->tempDir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                unlink($this->tempDir . '/' . $entry);
            }
        }
        rmdir($this->tempDir);
    }
}
