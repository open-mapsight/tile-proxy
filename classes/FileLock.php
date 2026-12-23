<?php
declare(strict_types=1);

namespace OpenMapsight\TileProxy;

use InvalidArgumentException;
use RuntimeException;

/** @internal */
final class FileLock
{
    /** First retry delay in seconds; it doubles up to MAX_RETRY_DELAY. */
    private const INITIAL_RETRY_DELAY = 0.0005;

    /** Longest retry delay in seconds, which bounds how long a waiter oversleeps a release. */
    private const MAX_RETRY_DELAY = 0.01;

    /** @param resource|null $handle */
    private function __construct(private mixed $handle)
    {
    }

    /**
     * @param bool $shared Take a shared lock: other shared holders are allowed, exclusive ones are not.
     */
    public static function acquire(string $path, float $timeout, bool $create = true, bool $shared = false): ?self
    {
        if (!is_finite($timeout) || $timeout < 0) {
            throw new InvalidArgumentException('Lock timeout must be finite and non-negative');
        }

        $operation = ($shared ? LOCK_SH : LOCK_EX) | LOCK_NB;
        $delay = self::INITIAL_RETRY_DELAY;
        $deadline = hrtime(true) / 1e9 + $timeout;
        do {
            if ($create) {
                try {
                    Utils::mkdirp(dirname($path));
                } catch (RuntimeException $error) {
                    // A pruner can remove the directory between mkdirp()'s mkdir() and is_dir().
                    // Let the open attempt below handle recovery within the same lock budget.
                    if (hrtime(true) / 1e9 >= $deadline) {
                        throw $error;
                    }
                }
            }

            $handle = @fopen($path, $create ? 'c+b' : 'r+b');
            if ($handle === false) {
                if (!$create) {
                    return null;
                }

                // The parent may have been removed before fopen() and recreated before this check.
                clearstatcache(true, dirname($path));
                if (hrtime(true) / 1e9 >= $deadline) {
                    throw new RuntimeException('Could not open lock file "' . $path . '"');
                }
            } else {
                if (flock($handle, $operation) && self::isCurrentFile($handle, $path)) {
                    return new self($handle);
                }

                fclose($handle);
            }

            $remaining = $deadline - hrtime(true) / 1e9;
            if ($remaining <= 0) {
                return null;
            }

            // Back off exponentially: short holds (warm hits) are picked up within a millisecond or two,
            // while long holds (upstream fetches) are polled at most every 10 ms.
            usleep((int)ceil(min($delay, $remaining) * 1e6));
            $delay = min($delay * 2, self::MAX_RETRY_DELAY);
        } while (true);
    }

    /** Wait for a lock file that is never replaced or removed while workers use it. */
    public static function acquireStable(string $path): self
    {
        Utils::mkdirp(dirname($path));
        $handle = @fopen($path, 'c+b');
        if ($handle === false) {
            throw new RuntimeException('Could not open lock file "' . $path . '"');
        }

        if (!@flock($handle, LOCK_EX)) {
            fclose($handle);
            throw new RuntimeException('Could not lock file "' . $path . '"');
        }

        return new self($handle);
    }

    /** @param resource $handle */
    private static function isCurrentFile($handle, string $path): bool
    {
        clearstatcache(true, $path);
        $current = @stat($path);
        $opened = fstat($handle);

        // A cleaner may unlink metadata while another request has its old inode open.
        return $current !== false && $opened !== false
            && $current['dev'] === $opened['dev'] && $current['ino'] === $opened['ino'];
    }

    public function release(): void
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
            $this->handle = null;
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}
