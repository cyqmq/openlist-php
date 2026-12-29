#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Background task worker for the OpenList PHP port.
 *
 * Normally spawned automatically by TaskService::ensureWorker() whenever a
 * task is created. It can also be run manually (or via cron/systemd timer):
 *
 *   php bin/worker.php --data=/path/to/data
 *
 * It processes pending tasks from the x_php_tasks table, then exits after a
 * short idle period. Multiple invocations are serialised with worker.lock.
 */

require __DIR__ . '/../src/autoload.php';

foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--data=')) {
        $data = substr($arg, 7);
        putenv('OPENLIST_DATA=' . $data);
        $_ENV['OPENLIST_DATA'] = $data;
        $_SERVER['OPENLIST_DATA'] = $data;
    }
}

ignore_user_abort(true);
@set_time_limit(0);

try {
    $app = \OpenList\App::boot(dirname(__DIR__));
    $app->tasks()->runWorkerLoop();
} catch (\Throwable $e) {
    fwrite(STDERR, '[openlist-php worker] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
