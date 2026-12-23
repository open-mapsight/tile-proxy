<?php
declare(strict_types=1);

namespace OpenMapsight\TileProxy;

use InvalidArgumentException;
use RuntimeException;

/** @internal */
final class UpstreamCircuitBreaker
{
    public const DIRECTORY = '.upstream-circuits';

    /** Seconds by which clocks of hosts sharing the state may differ. */
    private const CLOCK_TOLERANCE = 60;
    private const MAX_SECONDS = 2147483647;

    private readonly int $threshold;
    private readonly int $window;
    private readonly int $openTtl;

    public function __construct(private readonly string $cacheRoot, mixed $config)
    {
        if (!is_array($config)) {
            throw new InvalidArgumentException('upstreamCircuitBreaker must be an object or false');
        }

        $this->threshold = self::positiveInt($config, 'failureThreshold', 5);
        $this->window = self::positiveInt($config, 'failureWindow', 60);
        $this->openTtl = self::positiveInt($config, 'openTtl', 30);
    }

    public static function withHttpTimeout(string $url, array $httpConfig): array
    {
        if (in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            $timeout = array_key_exists('timeout', $httpConfig) ? $httpConfig['timeout'] : 30;
            // cURL represents the transport timeout in whole milliseconds.
            if (!is_numeric($timeout) || !is_finite((float)$timeout) || (float)$timeout < 0.001) {
                throw new InvalidArgumentException(
                    'upstreamHttp.timeout must be finite and at least 0.001 seconds with the circuit breaker'
                );
            }
            $httpConfig['timeout'] = (float)$timeout;
        }

        return $httpConfig;
    }

    /** Whether requests to this upstream are currently skipped. Reads the shared state without locking. */
    public function isOpen(string $scope, string $url): bool
    {
        $path = $this->statePath($scope, $url);
        try {
            return $path !== null && $this->isOpenState($this->readState($path));
        } catch (RuntimeException) {
            return false;
        }
    }

    /**
     * @param callable(): UpstreamFetchResult $fetch
     * @return UpstreamFetchResult|null Null means the circuit skipped this fetch.
     */
    public function fetch(string $scope, string $url, callable $fetch): ?UpstreamFetchResult
    {
        $path = $this->statePath($scope, $url);
        if ($path === null) {
            return $fetch();
        }

        $context = ['source' => $scope, 'origin' => implode(':', self::origin($url) ?? [])];
        $probe = null;
        try {
            // State files are replaced atomically, so reading them needs no lock.
            $state = $this->readState($path);
            if ($this->isOpenState($state)) {
                return null;
            }
            if ($state['openUntil'] > 0) {
                $probe = FileLock::acquire($path . '.probe.lock', 0);
                if ($probe === null) {
                    return null;
                }

                // The previous probe may have finished between reading the state and taking its lock.
                $state = $this->readState($path);
                if ($this->isOpenState($state)) {
                    $probe->release();
                    return null;
                }
                if ($state['openUntil'] === 0) {
                    $probe->release();
                    $probe = null;
                }
            }
        } catch (RuntimeException) {
            $probe?->release();
            Log::warning('Upstream circuit state unavailable', $context);
            return $fetch();
        }

        try {
            $result = $fetch();
            $this->recordResult($path, $context, $state['generation'], $probe !== null, $result);
            return $result;
        } finally {
            $probe?->release();
        }
    }

    /** @param array<string, string> $context */
    private function recordResult(
        string $path, array $context, string $generation, bool $probe, UpstreamFetchResult $result
    ): void {
        $temporary = !$result->isSuccess() && !$result->isPermanentClientError() && !$result->isNoContent();
        if (!$probe && !$temporary) {
            return;
        }

        $event = null;
        try {
            $lock = FileLock::acquireStable($path . '.lock');
            try {
                $state = $this->readState($path);
                if ($state['generation'] !== $generation) {
                    return;
                }

                $now = time();
                if ($probe) {
                    $state['openUntil'] = $temporary ? $now + $this->openTtl : 0;
                    $state['count'] = $state['windowStart'] = 0;
                    $event = $temporary ? 'Upstream circuit reopened' : 'Upstream circuit recovered';
                } else {
                    if ($state['count'] === 0 || abs($now - $state['windowStart']) >= $this->window) {
                        $state['count'] = 0;
                        $state['windowStart'] = $now;
                    }
                    if (++$state['count'] >= $this->threshold) {
                        $state['openUntil'] = $now + $this->openTtl;
                        $event = 'Upstream circuit opened';
                    }
                }
                if ($event !== null) {
                    $state['generation'] = bin2hex(random_bytes(16));
                }

                DiskCache::write($path . '.json', json_encode($state, JSON_THROW_ON_ERROR));
            } finally {
                $lock->release();
            }
        } catch (RuntimeException) {
            Log::warning('Upstream circuit state unavailable', $context);
            return;
        }

        if ($event !== null) {
            Log::warning($event, $context);
        }
    }

    /** @param array{generation: string, count: int, windowStart: int, openUntil: int} $state */
    private function isOpenState(array $state): bool
    {
        // An end further ahead than this breaker would set comes from a clock that was wrong or a longer
        // former openTtl. Allow for clock differences between hosts, but do not stay open until then.
        $remaining = $state['openUntil'] - time();
        return $remaining > 0 && $remaining <= $this->openTtl + self::CLOCK_TOLERANCE;
    }

    /** @return array{string, string, int}|null Scheme, host and port, or null without an HTTP(S) origin. */
    private static function origin(string $url): ?array
    {
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        if (!isset($parts['host']) || !in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        return [$scheme, strtolower($parts['host']), $parts['port'] ?? ($scheme === 'https' ? 443 : 80)];
    }

    private function statePath(string $scope, string $url): ?string
    {
        $origin = self::origin($url);
        return $origin === null ? null : rtrim($this->cacheRoot, '/') . '/' . self::DIRECTORY . '/'
            . hash('sha256', serialize([$scope, $origin]));
    }

    /**
     * Missing and malformed files count as a closed circuit; the next recorded failure replaces them.
     *
     * @return array{generation: string, count: int, windowStart: int, openUntil: int}
     */
    private function readState(string $path): array
    {
        $statePath = $path . '.json';
        $raw = DiskCache::read($statePath);
        if ($raw === null) {
            clearstatcache(true, $statePath);
            if (@lstat($statePath) !== false) {
                throw new RuntimeException('Could not read upstream circuit state');
            }
        }

        $state = json_decode($raw ?? '', true);
        if (!is_string($state['generation'] ?? null)
            || !is_int($state['count'] ?? null) || $state['count'] < 0
            || !is_int($state['windowStart'] ?? null) || $state['windowStart'] < 0
            || !is_int($state['openUntil'] ?? null) || $state['openUntil'] < 0
        ) {
            return ['generation' => '', 'count' => 0, 'windowStart' => 0, 'openUntil' => 0];
        }

        return $state;
    }

    private static function positiveInt(array $config, string $key, int $default): int
    {
        $value = $config[$key] ?? $default;
        if (!is_int($value) || $value <= 0) {
            throw new InvalidArgumentException("upstreamCircuitBreaker.$key must be a positive integer");
        }

        return min($value, self::MAX_SECONDS);
    }
}
