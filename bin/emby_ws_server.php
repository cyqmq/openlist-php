#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Standalone Emby WebSocket gateway for the OpenList PHP port.
 *
 * The PHP built-in server is single threaded, so the persistent Emby
 * WebSocket loop (KeepAlive every 30s, 4096 byte frame limit, 90s read
 * deadline) runs here as a long-running CLI process instead. It shares the
 * same data directory / data.db as the main application (and can be put
 * behind a reverse proxy that routes /@emby/embywebsocket and
 * /@mediabrowser/embywebsocket to this port).
 *
 * It also polls <data>/emby_events.json for session events emitted by the
 * HTTP Emby API (PlaybackStart/PlaybackProgress/PlaybackStopped/Sessions/
 * UserDataChanged) and pushes them to authenticated WebSocket clients.
 *
 * Usage:
 *   php bin/emby_ws_server.php [--data=DIR] [--listen=HOST:PORT]
 *                              [--keepalive=SECONDS] [--read-timeout=SECONDS]
 *
 * --data falls back to the OPENLIST_DATA environment variable, then to the
 * default data directory (projectRoot/data) used by App::boot().
 * Defaults: --listen=127.0.0.1:8097 --keepalive=30 --read-timeout=90.
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\App;
use OpenList\Protocol\EmbyWsServer;

const EMBY_WS_USAGE =
    "Usage: php bin/emby_ws_server.php [options]\n"
    . "  --data=DIR               data directory (default: \$OPENLIST_DATA or <project>/data)\n"
    . "  --listen=HOST:PORT       listen address (default: 127.0.0.1:8097)\n"
    . "  --keepalive=SECONDS      KeepAlive interval (default: 30)\n"
    . "  --read-timeout=SECONDS   idle client timeout (default: 90)\n"
    . "  -h, --help               show this help\n";

$data = null;
$listen = EmbyWsServer::DEFAULT_LISTEN;
$keepalive = EmbyWsServer::DEFAULT_KEEPALIVE;
$readTimeout = EmbyWsServer::DEFAULT_READ_TIMEOUT;

$args = array_slice($argv, 1);
$count = count($args);
for ($i = 0; $i < $count; $i++) {
    $arg = (string) $args[$i];
    if ($arg === '--help' || $arg === '-h') {
        fwrite(STDOUT, EMBY_WS_USAGE);
        exit(0);
    }
    if (!str_starts_with($arg, '--')) {
        fwrite(STDERR, 'Unknown argument: ' . $arg . "\n" . EMBY_WS_USAGE);
        exit(2);
    }
    $eq = strpos($arg, '=');
    if ($eq !== false) {
        $name = substr($arg, 2, $eq - 2);
        $value = substr($arg, $eq + 1);
    } else {
        $name = substr($arg, 2);
        if ($i + 1 >= $count) {
            fwrite(STDERR, 'Missing value for --' . $name . "\n" . EMBY_WS_USAGE);
            exit(2);
        }
        $value = (string) $args[++$i];
    }
    switch ($name) {
        case 'data':
            $data = $value;
            break;
        case 'listen':
            $listen = $value;
            break;
        case 'keepalive':
            if (!is_numeric($value) || (float) $value <= 0) {
                fwrite(STDERR, '--keepalive must be a positive number of seconds' . "\n");
                exit(2);
            }
            $keepalive = (float) $value;
            break;
        case 'read-timeout':
            if (!is_numeric($value) || (float) $value <= 0) {
                fwrite(STDERR, '--read-timeout must be a positive number of seconds' . "\n");
                exit(2);
            }
            $readTimeout = (float) $value;
            break;
        default:
            fwrite(STDERR, 'Unknown option: --' . $name . "\n" . EMBY_WS_USAGE);
            exit(2);
    }
}

if ($data !== null && $data !== '') {
    // App::boot() -> Config::load() reads OPENLIST_DATA from the environment,
    // so set it before booting to point at the same data dir as the main app.
    putenv('OPENLIST_DATA=' . $data);
    $_ENV['OPENLIST_DATA'] = $data;
    $_SERVER['OPENLIST_DATA'] = $data;
}

ignore_user_abort(true);
@set_time_limit(0);

try {
    $app = App::boot(dirname(__DIR__));
    $server = new EmbyWsServer($app, $listen, $keepalive, $readTimeout);
    $server->listen();
    fwrite(STDOUT, sprintf(
        "[emby-ws] listening on ws://%s (keepalive=%ss, read-timeout=%ss, data=%s)\n",
        $server->address(),
        rtrim(rtrim(number_format($keepalive, 3, '.', ''), '0'), '.'),
        rtrim(rtrim(number_format($readTimeout, 3, '.', ''), '0'), '.'),
        $app->config->dataDir
    ));
    @fflush(STDOUT);
    $server->run();
} catch (\Throwable $e) {
    fwrite(STDERR, '[emby-ws] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
