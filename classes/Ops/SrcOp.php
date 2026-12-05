<?php
declare(strict_types=1);

namespace OpenMapsight\TileProxy\Ops;

use OpenMapsight\TileProxy\Log;
use OpenMapsight\TileProxy\Result;
use OpenMapsight\TileProxy\UpstreamFetcher;
use OpenMapsight\TileProxy\Utils;
use OpenMapsight\TileProxy\WmsUrl;
use RuntimeException;

class SrcOp implements OpHandler
{
    /** Client errors that are retried like server errors: timeout, too early, rate limited. */
    private const TEMPORARY_CLIENT_ERRORS = [408, 425, 429];

    public function __invoke(callable $next, array $cfg, Result $res): Result
    {
        $res->mimeType = $cfg['mimeType'];
        $res->cacheBrowserTtl = $cfg['cacheBrowserTtl'];

        $invalidateCache = (static function () use ($res, $cfg) {
            if (
                $res->getMetadata()->getLast4xx() !== null
                && time() - ($cfg['cacheServer4xxTtl'] ?? 3600) < $res->getMetadata()->getLast4xx()
            ) {
                // last request failed & we're in the retry cooldown window
                return false;
            }

            if (
                $res->getMetadata()->getLast5xx() !== null
                && time() - ($cfg['cacheServer5xxTtl'] ?? 300) < $res->getMetadata()->getLast5xx()
            ) {
                // last request failed temporarily & we're in the retry cooldown window
                $res->cacheBrowserTtl = min($res->cacheBrowserTtl, $cfg['cacheBrowserTtlFail'] ?? 300);
                return false;
            }

            $mTime = $res->getCacheMTime();

            if ($mTime === null) {
                return true;
            }

            if ($cfg['cacheServerTtl'] < time() - $mTime) {
                return true;
            }

            return false;
        })();

        if ($invalidateCache) {
            if ($res->getMetadata()->isReadOnly()) {
                // A request under the shared lock must not fetch; Base repeats it under the exclusive lock.
                $res->getMetadata()->requireWrite();
                return $res;
            }

            $url = $this->getSrcUrl($cfg, $res);
            $mimeType = $cfg['mimeType'] ?? null;
            $fetchResult = UpstreamFetcher::fetch(
                $url,
                $cfg['upstreamHttp'] ?? [],
                $mimeType,
                $mimeType
            );

            $body = $fetchResult->isSuccess() ? $fetchResult->body : null;
            if ($body !== null && Utils::isImageMimeType($mimeType) && !Utils::isDecodableImage($body)) {
                Log::warning('Upstream image could not be decoded', ['url' => $url, 'mimeType' => $mimeType]);
                $body = null;
            }

            $httpResCode = $fetchResult->statusCode;
            if ($body !== null) {
                $res->setData($body);
            } else if (
                $httpResCode !== null && 400 <= $httpResCode && $httpResCode <= 499
                && !in_array($httpResCode, self::TEMPORARY_CLIENT_ERRORS, true)
            ) {
                $res->getMetadata()->setLast4xx(time());
            } else {
                // Temporary failure: 5xx, 408/425/429, transport error or timeout, unexpected
                // content type, empty or undecodable body. A stale cached copy is still served;
                // the source is retried after `cacheServer5xxTtl`.
                $res->getMetadata()->setLast5xx(time());
                $res->cacheBrowserTtl = min($res->cacheBrowserTtl, $cfg['cacheBrowserTtlFail'] ?? 300);
            }
        }

        return $next($res);
    }

    protected function getSrcUrl(array $cfg, Result $res): string
    {
        $reqArgs = $res->getReqArgs();

        if (!empty($cfg['wms']) && is_array($cfg['wms'])) {
            $wms = $cfg['wms'];
            if (!isset($wms['format']) && isset($cfg['mimeType']) && is_string($cfg['mimeType'])) {
                $wms['format'] = $cfg['mimeType'];
            }

            return WmsUrl::fromConfig($wms, $reqArgs);
        }

        if (empty($cfg['urls'])) {
            throw new RuntimeException('No urls configured');
        }

        $url = $cfg['urls'][array_rand($cfg['urls'])];

        return WmsUrl::expandPlaceholders($url, $reqArgs);
    }
}
