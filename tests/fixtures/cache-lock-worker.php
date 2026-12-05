<?php
declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';

use OpenMapsight\TileProxy\FileLock;

[$script, $mode, $path, $timeout, $holdMicroseconds] = $argv;
if ($mode === 'hold-shared') {
    // A concurrent warm reader: hold a shared lock on the metadata file, as another request would.
    $handle = fopen($path, 'r+b');
    if ($handle === false || !flock($handle, LOCK_SH)) {
        echo "FAILED\n";
        exit(1);
    }
    echo "LOCKED\n";
    fflush(STDOUT);
    usleep((int)$holdMicroseconds);
    fclose($handle);
    exit(0);
}

if ($mode === 'relay') {
    // Repeatedly hold the lock until the parent says GO, then release it holdMicroseconds later.
    for ($round = 0; $round < (int)$timeout; ++$round) {
        $lock = FileLock::acquire($path, 5);
        if ($lock === null) {
            echo "TIMEOUT\n";
            exit(1);
        }
        echo "LOCKED\n";
        fflush(STDOUT);
        fgets(STDIN);
        usleep((int)$holdMicroseconds);
        $lock->release();
        // CLOCK_MONOTONIC is shared by all processes, so the parent can measure its wake-up delay.
        echo 'RELEASED ' . hrtime(true) . "\n";
        fflush(STDOUT);
        fgets(STDIN);
    }
    exit(0);
}

if ($mode === 'wait') {
    echo "READY\n";
    fflush(STDOUT);
    fgets(STDIN);
}

$lock = FileLock::acquire($path, (float)$timeout);
echo $lock === null ? "TIMEOUT\n" : "LOCKED\n";
fflush(STDOUT);
if ($lock !== null) {
    if ($mode === 'hold') {
        usleep((int)$holdMicroseconds);
    } else {
        fgets(STDIN);
    }
    $lock->release();
}
