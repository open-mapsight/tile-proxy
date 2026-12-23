<?php
declare(strict_types=1);

namespace OpenMapsight\TileProxy;

use Exception;

class Result
{
    public ?int $cacheBrowserTtl = null;

    /** @internal Browser TTL for a 404 response; null keeps the 404 without cache headers. */
    public ?int $cacheBrowserTtlNotFound = null;

    /**
     * @internal Report the mtime of the cached file that is served instead of the first source's. A layer
     * that was missing during an upstream failure changes the merged tile but not that source, so clients
     * would otherwise keep revalidating the incomplete tile with 304.
     */
    public bool $useServedMTime = false;

    public ?string $mimeType = null;
    public ?int $cacheMTime = null;
    public ?Exception $failure = null;
    private ?string $data = null;
    private int $cacheStep = 0;

    public function __construct(
        private readonly array         $reqArgs,
        private readonly string        $cachePath,
        private readonly string        $cacheName,
        private readonly MetadataScope $meta
    )
    {
    }

    public function getCacheMTime(): ?int
    {
        if ($this->cacheMTime !== null) {
            return $this->cacheMTime;
        }

        $path = $this->cachePath . '-' . $this->cacheName . '-' . $this->cacheStep;
        $mTime = @filemtime($path);
        if ($mTime === false) {
            $mTime = null;
        }
        $this->cacheMTime = $mTime;
        return $mTime;
    }

    public function getData(): ?string
    {
        if ($this->data !== null) {
            return $this->data;
        }

        return $this->forceLoadFromCache();
    }

    // call `getData` *after* `checkpointCache`

    public function setData($data): void
    {
        $this->data = $data;
    }

    // call `forceLoadFromCache` *after* `checkpointCache`

    public function forceLoadFromCache(): ?string
    {
        $path = $this->cachePath . '-' . $this->cacheName . '-' . ($this->cacheStep - 1);
        $d = @file_get_contents($path);
        if ($d === false) {
            $d = null;
        }
        if ($d !== null && $this->useServedMTime) {
            $mTime = @filemtime($path);
            $this->cacheMTime = $mTime === false ? null : $mTime;
        }
        $this->data = $d;
        return $d;
    }

    // call `getData` *after* `checkpointCache`
    public function checkpointCache(): void
    {
        if ($this->data !== null && $this->meta->isReadOnly()) {
            // Base repeats requests under the shared lock that produce new data under the exclusive lock.
            $this->meta->requireWrite();
        } elseif ($this->data !== null) {
            $path = $this->cachePath . '-' . $this->cacheName . '-' . $this->cacheStep;

            Utils::writeToFile($path, $this->data);

            $mtime = @filemtime($path);
            $this->cacheMTime = $mtime === false ? time() : $mtime;
        }

        ++$this->cacheStep;
    }

    public function isFromCache(): bool
    {
        return $this->data === null;
    }

    public function getReqArgs(): array
    {
        return $this->reqArgs;
    }

    public function getCachePath(): string
    {
        return $this->cachePath;
    }

    public function getMetadata(): MetadataScope
    {
        return $this->meta;
    }
}
