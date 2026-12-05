<?php
declare(strict_types=1);

// Router script for `php -S`: a tile endpoint configured like a typical deployment.
require __DIR__ . '/../../vendor/autoload.php';

use OpenMapsight\TileProxy\Base;

$root = getenv('TILE_PROXY_PROBE_ROOT');
if (!is_string($root) || $root === '') {
    http_response_code(500);
    exit;
}

Base::run([
    'cacheServerPath' => $root . '/cache',
    'cacheLockTimeout' => 1,
    'prefixArgName' => 'style',
    'allowedPrefixes' => ['day'],
    'ops' => [[
        'cacheServerName' => 'source',
        'urls' => ['file://' . $root . '/upstream/{z}/{x}/{y}.png'],
        'mimeType' => 'image/png',
        'cacheBrowserTtl' => 60,
        'cacheServerTtl' => 3600,
    ]],
]);
