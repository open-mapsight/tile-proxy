<?php
declare(strict_types=1);

namespace OpenMapsight\TileProxy;

class UpstreamFetchResult
{
    public function __construct(
        public readonly ?string $body,
        public readonly ?int    $statusCode,
        public readonly bool    $transportFailed,
        public readonly bool    $contentTypeMismatch = false,
        public readonly ?string $error = null,
    )
    {
    }

    public function isSuccess(): bool
    {
        return !$this->transportFailed
            && !$this->contentTypeMismatch
            && $this->body !== null
            && $this->body !== '';
    }

    /** The upstream answered properly but has nothing at this location, as tile servers do for empty tiles. */
    public function isNoContent(): bool
    {
        return $this->statusCode === 204;
    }

    public function isPermanentClientError(): bool
    {
        return $this->statusCode !== null
            && $this->statusCode >= 400
            && $this->statusCode <= 499
            && !in_array($this->statusCode, [408, 425, 429], true);
    }
}
