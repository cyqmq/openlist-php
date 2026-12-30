#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Detached worker for /api/admin/scan/start (manual recursive refresh scan).
 *
 * Usage: php bin/manual_scan.php --data=DIR --path=/mount [--limit=objectsPerSecond]
 */

require __DIR__ . '/../src/autoload.php';

$opts = ['data' => '', 'path' => '/', 'limit' => '0'];
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--data=')) {
        $opts['data'] = substr($arg, 7);
    } elseif (str_starts_with($arg, '--path=')) {
        $opts['path'] = substr($arg, 7);
    } elseif (str_starts_with($arg, '--limit=')) {
        $opts['limit'] = substr($arg, 8);
    }
}
if ($opts['data'] !== '') {
    putenv('OPENLIST_DATA=' . $opts['data']);
    $_ENV['OPENLIST_DATA'] = $opts['data'];
    $_SERVER['OPENLIST_DATA'] = $opts['data'];
}
@set_time_limit(0);
@ini_set('display_errors', 'stderr');
try {
    $app = \OpenList\App::boot(dirname(__DIR__));
    $svc = new \OpenList\Fs\ManualScanService($app);
    $svc->runWorker((string) $opts['path'], (float) $opts['limit']);
} catch (\Throwable $e) {
    fwrite(STDERR, '[manual_scan] ' . $e->getMessage() . "\n");
    exit(1);
}
