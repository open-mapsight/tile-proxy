<?php
declare(strict_types=1);

namespace OpenMapsight\TileProxy;

use Throwable;

class HttpResponse
{
    private const LAST_HTTP_DATE_TIMESTAMP = 253402300799; // 9999-12-31 23:59:59 UTC

    public function __construct(
        public readonly ?string $body,
        public readonly ?string $mimeType,
        public readonly ?int    $cacheBrowserTtl,
        public readonly ?int    $cacheMTime,
        public readonly bool    $notModified = false,
        public readonly ?int    $statusCode = null,
        public readonly ?int    $retryAfter = null,
    )
    {
    }

    public static function missing(?int $browserTtl): self
    {
        return new self(null, null, $browserTtl, null, statusCode: 404);
    }

    public function isNotFound(): bool
    {
        return $this->mimeType === null;
    }

    /**
     * @param array<string, mixed> $cfg
     */
    public static function sendRequest(array $cfg, callable $buildResponse): void
    {
        Log::configureFromConfig($cfg);

        try {
            self::send($buildResponse());
        } catch (UserException $e) {
            header('HTTP/1.0 400 Bad Request', true, 400);
            // The message can echo request input; never let a browser render it as HTML.
            header('Content-Type: text/plain; charset=UTF-8');
            header('X-Content-Type-Options: nosniff');
            echo $e->getMessage();
        } catch (Throwable $e) {
            header('HTTP/1.0 500 Internal Server Error', true, 500);
            Log::error('Request handler failed', [
                'exception' => $e::class,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public static function send(self $response): void
    {
        if ($response->isNotFound()) {
            header('HTTP/1.0 404 Not Found', true, 404);
            if ($response->statusCode === 404) {
                self::sendCacheHeaders($response->cacheBrowserTtl, true);
            }
            echo 'tile not found';
            return;
        }

        assert($response->mimeType !== null);

        if ($response->statusCode !== null) {
            http_response_code($response->statusCode);
        }

        header('Content-Type: ' . $response->mimeType);

        self::sendCacheHeaders($response->cacheBrowserTtl, $response->statusCode === 503);
        if ($response->retryAfter !== null) {
            header('Retry-After: ' . $response->retryAfter);
        }

        if ($response->cacheMTime !== null) {
            header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $response->cacheMTime) . ' GMT');
        }

        if ($response->notModified) {
            header('HTTP/1.1 304 Not Modified');
            return;
        }

        assert($response->body !== null);
        header('Content-Length: ' . strlen($response->body));
        echo $response->body;
    }

    private static function sendCacheHeaders(?int $ttl, bool $noStoreAtZero): void
    {
        if ($ttl === 0 && $noStoreAtZero) {
            header('Cache-Control: no-store');
        } elseif ($ttl !== null) {
            $now = time();
            $latest = min(PHP_INT_MAX, self::LAST_HTTP_DATE_TIMESTAMP);
            $ttl = min($ttl, $latest - $now);
            header('Expires: ' . gmdate('D, d M Y H:i:s', $now + $ttl) . ' GMT');
            header('Cache-Control: public, max-age=' . $ttl);
        }
    }
}
