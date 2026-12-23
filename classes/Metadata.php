<?php
declare(strict_types=1);

namespace OpenMapsight\TileProxy;

class Metadata
{
    private mixed $data = null;
    private bool $isDirty = false;
    private bool $writeRequired = false;

    /**
     * @param bool $readOnly Record writes instead of performing them, see isWriteRequired().
     * @param string|null $cacheRoot Base directory for state shared across tiles.
     * @param bool $acceptStale Read-only requests may use expired copies of sources with a circuit breaker.
     */
    public function __construct(
        private readonly ?string $filepath,
        private readonly bool $readOnly = false,
        private readonly ?string $cacheRoot = null,
        private readonly bool $acceptStale = false,
    ) {
    }

    /** @internal */
    public function getCacheRoot(): ?string
    {
        return $this->cacheRoot;
    }

    /** @internal */
    public function acceptsStale(): bool
    {
        return $this->acceptStale;
    }

    public static function save(self $self): void
    {
        if ($self->data !== null && $self->isDirty) {
            if ($self->readOnly) {
                $self->writeRequired = true;
                return;
            }

            // The metadata file doubles as the tile's lock file. Replacing it gives it a new inode,
            // which FileLock::acquire() detects, so callers must save last in their critical section.
            Utils::writeToFile($self->filepath, json_encode($self->data, JSON_THROW_ON_ERROR));
            $self->isDirty = false;
        }
    }

    /** @internal */
    public static function isReadOnly(self $self): bool
    {
        return $self->readOnly;
    }

    /** @internal Record that the request needs to fetch or write, which read-only metadata forbids. */
    public static function requireWrite(self $self): void
    {
        $self->writeRequired = true;
    }

    /**
     * @internal Whether a request using read-only metadata tried to fetch, write a cache file or
     * change metadata, and therefore has to be repeated under the exclusive lock.
     */
    public static function isWriteRequired(self $self): bool
    {
        return $self->writeRequired || ($self->readOnly && $self->isDirty);
    }

    /** @internal Whether nothing is recorded, loading the file first if needed. */
    public static function isEmpty(self $self): bool
    {
        if ($self->data === null) {
            self::forceLoadData($self);
        }

        return $self->data === [];
    }

    public function __get($key)
    {
        if ($this->data === null) {
            self::forceLoadData($this);
        }

        return $this->data[$key] ?? null;
    }

    public function __set($key, $value)
    {
        if ($this->data === null) {
            self::forceLoadData($this);
        }

        $this->data[$key] = $value;
        $this->isDirty = true;
    }

    public static function forceLoadData(self $self): void
    {
        $str = @file_get_contents($self->filepath);
        if ($str === false) {
            $self->data = [];
        } else {
            $data = json_decode($str, true);
            if (is_array($data)) {
                $self->data = $data;
            } else {
                $self->data = [];
            }
        }
    }

    public function __isset($key): bool
    {
        if ($this->data === null) {
            self::forceLoadData($this);
        }

        return isset($this->data[$key]);
    }

    public function __unset($key)
    {
        if ($this->data === null) {
            self::forceLoadData($this);
        }

        unset($this->data[$key]);
        $this->isDirty = true;
    }
}
