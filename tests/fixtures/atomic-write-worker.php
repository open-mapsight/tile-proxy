<?php
declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use OpenMapsight\TileProxy\Metadata;
use OpenMapsight\TileProxy\Utils;

// Rewrites one cache file in a loop, alternating between two payloads of different sizes.
[$script, $mode, $path, $seconds] = $argv;

$payloads = $mode === 'metadata'
    ? [str_repeat('a', 200000), str_repeat('b', 20000)]
    : [str_repeat('A', 262144), str_repeat('B', 65536)];

$write = static function (int $i) use ($mode, $path, $payloads): void {
    $payload = $payloads[$i % 2];
    if ($mode === 'metadata') {
        $meta = new Metadata($path);
        $meta->{'source|blob'} = $payload;
        Metadata::save($meta);
    } else {
        Utils::writeToFile($path, $payload);
    }
};

$write(0);
echo "READY\n";
fflush(STDOUT);

$deadline = hrtime(true) + (int)((float)$seconds * 1e9);
for ($i = 1; hrtime(true) < $deadline; ++$i) {
    $write($i);
}
