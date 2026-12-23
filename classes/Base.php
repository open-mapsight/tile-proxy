<?php
declare(strict_types=1);

namespace OpenMapsight\TileProxy;

use RuntimeException;
use Throwable;

class Base
{
    public static function runFromJsonConfigFile(
        string $cfgPath,
        string $processorClass = Processor::class
    ): void
    {
        $cfg = file_get_contents($cfgPath);
        if ($cfg === false) {
            throw new RuntimeException('Could not read config file "' . $cfgPath . '"');
        }

        $cfg = Utils::parseJsoncString($cfg);
        static::run($cfg, $processorClass);
    }

    public static function run(
        array  $cfg,
        string $processorClass = Processor::class
    ): void
    {
        HttpResponse::sendRequest(
            $cfg,
            static fn () => static::handleTileRequest($cfg, $processorClass)
        );
    }

    /**
     * @throws Throwable
     */
    public static function handleTileRequest(
        array  $cfg,
        string $processorClass = Processor::class
    ): HttpResponse
    {
        $reqArgs = static::getReqArgs($cfg);
        $cachePath = static::getCachePath($cfg, $reqArgs);

        $metadataPath = $cachePath . '-.metadata';
        $timeout = (float)($cfg['cacheLockTimeout'] ?? 2.85);

        $sharedReads = ($cfg['cacheSharedReads'] ?? true) !== false;
        if ($sharedReads) {
            $start = hrtime(true);
            $response = static::handleCachedTileRequest($cfg, $processorClass, $reqArgs, $cachePath, $metadataPath, $timeout);
            if ($response !== null) {
                return $response;
            }

            // Fetching, writing and 404s take the exclusive lock, within what is left of the lock budget.
            $timeout = max(0.0, $timeout - (hrtime(true) - $start) / 1e9);
        }

        $lock = FileLock::acquire($metadataPath, $timeout);
        if ($lock === null) {
            // Another request is probably still waiting for a hanging upstream. Sources with a circuit
            // breaker fall back to their expired copy, which is safe to read without the lock.
            if ($sharedReads && self::usesCircuitBreaker($cfg['ops'])) {
                $response = self::readTileResponse($cfg, $processorClass, $reqArgs, $cachePath, new Metadata(
                    $metadataPath, true, $cfg['cacheServerPath'] ?? null, true
                ));
                if ($response !== null) {
                    return $response;
                }
            }

            if (isset($cfg['yoloOnLockTimeout']) && $cfg['yoloOnLockTimeout'] === true) {
                @error_log('Yoloed lock for "' . $metadataPath . '"' . "\n");
            } else {
                throw new RuntimeException('Can not lock "' . $metadataPath . '"');
            }
        }

        $meta = null;
        $metaSaved = false;
        try {
            $meta = new Metadata($metadataPath, false, $cfg['cacheServerPath'] ?? null);

            /** @var Result $res */
            $res = call_user_func(
                [$processorClass, 'run'],
                $cfg['ops'],
                $reqArgs,
                $cachePath,
                new MetadataScope($meta, ''),
                $cfg['upstreamHttp'] ?? []
            );

            if ($res->failure !== null) {
                throw $res->failure;
            }

            $res->checkpointCache();
            $response = static::buildTileResponse($res);

            // A 404 that recorded nothing (no cooldown marker, no cache files) leaves nothing to keep:
            // remove its lock file instead of leaving one behind for every missing tile requested.
            if (
                $lock !== null
                && $response->isNotFound()
                && Metadata::isEmpty($meta)
                && !CachePruner::hasTiles($metadataPath)
            ) {
                static::removeLockFile($cfg, $metadataPath);
                $metaSaved = true;
                return $response;
            }

            Metadata::save($meta);
            $metaSaved = true;
            if (!touch($metadataPath)) {
                throw new RuntimeException('Could not update cache access time "' . $metadataPath . '"');
            }

            return $response;
        } finally {
            if ($meta !== null && !$metaSaved) {
                // Keep failure cooldowns recorded before the request failed.
                try {
                    Metadata::save($meta);
                } catch (\Throwable) {
                }
            }
            $lock?->release();
        }
    }

    /**
     * Remove a tile's lock file while holding its lock, then the directories this leaves empty below
     * the cache root. Waiters notice the unlinked inode in FileLock::acquire() and start over, and
     * directories are recreated on demand, as after CachePruner::prune().
     */
    protected static function removeLockFile(array $cfg, string $metadataPath): void
    {
        if (!@unlink($metadataPath)) {
            return;
        }

        $root = rtrim((string)$cfg['cacheServerPath'], '/');
        $dir = dirname($metadataPath);
        while (str_starts_with($dir, $root . '/') && @rmdir($dir)) {
            $dir = dirname($dir);
        }
    }

    /**
     * Serve a cache hit under a shared lock, so concurrent requests for a hot tile do not queue behind
     * one another. Returns null when the request has to fetch, write or answer 404; the caller then
     * repeats it under the exclusive lock, which keeps one upstream fetch per tile.
     *
     * @param array<string, string|null> $reqArgs
     * @throws Throwable
     */
    protected static function handleCachedTileRequest(
        array  $cfg,
        string $processorClass,
        array  $reqArgs,
        string $cachePath,
        string $metadataPath,
        float  $timeout
    ): ?HttpResponse
    {
        // Without a metadata file nothing is cached yet: leave creating it to the exclusive path.
        $lock = FileLock::acquire($metadataPath, $timeout, false, true);
        if ($lock === null) {
            return null;
        }

        try {
            $response = self::readTileResponse($cfg, $processorClass, $reqArgs, $cachePath, new Metadata(
                $metadataPath, true, $cfg['cacheServerPath'] ?? null
            ));
            if ($response === null) {
                return null;
            }

            if (!touch($metadataPath)) {
                throw new RuntimeException('Could not update cache access time "' . $metadataPath . '"');
            }

            return $response;
        } finally {
            $lock->release();
        }
    }

    /** Whether any source, including those of merged layers, has a circuit breaker. */
    private static function usesCircuitBreaker(array $ops): bool
    {
        foreach ($ops as $op) {
            if (($op['upstreamCircuitBreaker'] ?? false) !== false
                || (is_array($op['ops'] ?? null) && self::usesCircuitBreaker($op['ops']))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Build the response from cache files and read-only metadata. Returns null when the request has to
     * fetch, write or answer 404.
     *
     * @param array<string, string|null> $reqArgs
     */
    private static function readTileResponse(
        array    $cfg,
        string   $processorClass,
        array    $reqArgs,
        string   $cachePath,
        Metadata $meta
    ): ?HttpResponse
    {
        /** @var Result $res */
        $res = call_user_func(
            [$processorClass, 'run'],
            $cfg['ops'],
            $reqArgs,
            $cachePath,
            new MetadataScope($meta, ''),
            $cfg['upstreamHttp'] ?? []
        );

        if ($res->failure !== null) {
            return null;
        }

        $res->checkpointCache();
        if (Metadata::isWriteRequired($meta)) {
            return null;
        }

        $response = static::buildTileResponse($res);
        return $response->isNotFound() ? null : $response;
    }

    public static function buildTileResponse(Result $res): HttpResponse
    {
        $data = $res->getData();
        if ($data === null) {
            return HttpResponse::missing($res->cacheBrowserTtlNotFound);
        }

        assert($res->mimeType !== null);

        $mTime = $res->getCacheMTime();
        $notModified = !empty($_SERVER['HTTP_IF_MODIFIED_SINCE'])
            && $mTime !== null
            && $mTime <= @strtotime($_SERVER['HTTP_IF_MODIFIED_SINCE']);

        return new HttpResponse(
            $notModified ? null : $data,
            $res->mimeType,
            $res->cacheBrowserTtl,
            $mTime,
            $notModified
        );
    }

    /** @deprecated Use HttpResponse::send() */
    public static function sendTileResponse(HttpResponse $response): void
    {
        HttpResponse::send($response);
    }

    /** @return array<string, string|null> */
    protected static function getReqArgs(array $cfg): array
    {
        $prefix = (static function () use ($cfg) {
            if (!empty($cfg['prefixArgName']) && !empty($_GET[$cfg['prefixArgName']])) {
                if (!is_array($cfg['allowedPrefixes'])) {
                    throw new RuntimeException('prefixArgName is defined, but allowedPrefixes is not');
                }
                $prefix = (string)$_GET[$cfg['prefixArgName']];
                if (in_array($prefix, $cfg['allowedPrefixes'], true)) {
                    return $prefix;
                }

                throw new UserException('Prefix "' . $prefix . '" not allowed');
            }

            return $cfg['defaultPrefix'] ?? null;
        })();

        return [
            'x' => static::getTileCoordinate('x'),
            'y' => static::getTileCoordinate('y'),
            'z' => static::getTileCoordinate('z'),
            'prefix' => $prefix !== null ? (string)$prefix : null,
        ];
    }

    /**
     * Coordinates become cache path segments and upstream URL parts, so only plain decimal integers
     * are accepted. They are returned in canonical form so "007" and "7" share one cache entry.
     */
    protected static function getTileCoordinate(string $name): string
    {
        $value = $_GET[$name] ?? null;
        if (is_int($value) && $value >= 0) {
            return (string)$value;
        }

        if (!is_string($value) || preg_match('/^[0-9]{1,10}$/D', $value) !== 1) {
            throw new UserException('Invalid tile coordinate "' . $name . '"');
        }

        return (string)(int)$value;
    }

    protected static function getCachePath(array $cfg, array $reqArgs): string
    {
        $path = $cfg['cacheServerPath'];

        if ($reqArgs['prefix'] !== null) {
            $path .= '/' . $reqArgs['prefix'];
        }

        $path .= '/' . $reqArgs['z'] . '/' . $reqArgs['x'] . '/' . $reqArgs['y'];

        return $path;
    }
}
