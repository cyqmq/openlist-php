#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Manual/cron token refresh for the OpenList PHP port.
 *
 * Iterates enabled storages, runs driver init() (cloud drivers refresh and
 * persist rotated tokens) and updates each storage status. Analogous to
 * OpenList-Worker POST /api/task/refresh.
 *
 * Usage:
 *   php bin/refresh_tokens.php [--data=DIR] [--json] [--quiet] [--storage-id=ID]
 *
 * Exit code: 0 when no storage failed, 1 when any storage failed or on boot error.
 */

require __DIR__ . '/../src/autoload.php';

$opts = [
    'data' => '',
    'json' => false,
    'quiet' => false,
    'storage-id' => 0,
];

foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--data=')) {
        $opts['data'] = substr($arg, 7);
    } elseif ($arg === '--json') {
        $opts['json'] = true;
    } elseif ($arg === '--quiet' || $arg === '-q') {
        $opts['quiet'] = true;
    } elseif (str_starts_with($arg, '--storage-id=')) {
        $opts['storage-id'] = max(0, (int) substr($arg, 13));
    } elseif ($arg === '--help' || $arg === '-h') {
        fwrite(STDOUT, "Usage: php bin/refresh_tokens.php [--data=DIR] [--json] [--quiet] [--storage-id=ID]\n");
        exit(0);
    }
}

if ($opts['data'] !== '') {
    putenv('OPENLIST_DATA=' . $opts['data']);
    $_ENV['OPENLIST_DATA'] = $opts['data'];
    $_SERVER['OPENLIST_DATA'] = $opts['data'];
}

ignore_user_abort(true);
@set_time_limit(0);

try {
    $app = \OpenList\App::boot(dirname(__DIR__));
    $service = new \OpenList\Support\TokenRefreshService($app);
    $summary = $service->run($opts['storage-id'] > 0 ? $opts['storage-id'] : null);
} catch (\Throwable $e) {
    fwrite(STDERR, '[openlist-php refresh_tokens] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}

if (!$opts['quiet']) {
    if ($opts['json']) {
        echo json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    } else {
        echo '[refresh_tokens] ' . $summary['timestamp']
            . ' total=' . $summary['total']
            . ' refreshed=' . $summary['refreshed']
            . ' failed=' . $summary['failed'] . "\n";
        foreach ($summary['results'] as $result) {
            $line = '  ' . strtoupper((string) $result['status'])
                . ' #' . $result['id']
                . ' ' . $result['mount_path']
                . ' (' . $result['driver'] . ')';
            if (isset($result['error'])) {
                $line .= ' - ' . $result['error'];
            }
            echo $line . "\n";
        }
    }
}

exit($summary['failed'] > 0 ? 1 : 0);
