#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Search indexer worker for the OpenList PHP port.
 * Spawned automatically by IndexService::startBuild()/startUpdate(); can also
 * be run manually:  php bin/indexer.php --data=/path/to/data --mode=build
 */

require __DIR__ . '/../src/autoload.php';

$data = '';
$mode = 'build';
$pathsB64 = '';
$maxDepth = 20;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--data=')) {
        $data = substr($arg, 7);
    } elseif (str_starts_with($arg, '--mode=')) {
        $mode = substr($arg, 7);
    } elseif (str_starts_with($arg, '--paths=')) {
        $pathsB64 = substr($arg, 8);
    } elseif (str_starts_with($arg, '--max-depth=')) {
        $maxDepth = max(1, (int) substr($arg, 12));
    }
}
if ($data !== '') {
    putenv('OPENLIST_DATA=' . $data);
    $_ENV['OPENLIST_DATA'] = $data;
    $_SERVER['OPENLIST_DATA'] = $data;
}
$paths = ['/'];
if ($pathsB64 !== '') {
    $decoded = json_decode((string) base64_decode($pathsB64, true), true);
    if (is_array($decoded) && $decoded !== []) {
        $paths = array_values(array_map('strval', $decoded));
    }
}
ignore_user_abort(true);
@set_time_limit(0);
try {
    $app = \OpenList\App::boot(dirname(__DIR__));
    (new \OpenList\Fs\IndexService($app))->runWorker($mode, $paths, $maxDepth);
} catch (\Throwable $e) {
    fwrite(STDERR, '[openlist-php indexer] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
