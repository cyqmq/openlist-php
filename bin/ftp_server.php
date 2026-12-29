#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Standalone FTP server for the OpenList PHP port.
 *
 * Usage:
 *   php bin/ftp_server.php [--data=DIR] [--listen=HOST:PORT] [--public-host=HOST]
 *
 * Options:
 *   --data=DIR          Data directory (default: OPENLIST_DATA env or <project>/data)
 *   --listen=HOST:PORT  Control listen address (default: 127.0.0.1:2121)
 *   --public-host=HOST  Host/IP reported in PASV replies (default: control local address)
 *
 * Plain FTP only (no FTPS). Users authenticate with their OpenList credentials;
 * guest/anonymous login is accepted only when the guest account is enabled and
 * has the FTP access permission bit (bit 10). Write commands additionally
 * require the FTP manage bit (bit 11) and the usual OpenList write/remove/rename
 * permissions.
 */

require __DIR__ . '/../src/autoload.php';

$root = dirname(__DIR__);

$data = '';
$listen = '127.0.0.1:2121';
$publicHost = '';

$args = array_slice($argv, 1);
for ($i = 0; $i < count($args); $i++) {
    $arg = $args[$i];
    if ($arg === '--help' || $arg === '-h') {
        fwrite(STDOUT, "Usage: php bin/ftp_server.php [--data=DIR] [--listen=HOST:PORT] [--public-host=HOST]\n");
        exit(0);
    }
    if (str_starts_with($arg, '--data=')) {
        $data = substr($arg, 7);
        continue;
    }
    if ($arg === '--data' && isset($args[$i + 1])) {
        $data = $args[++$i];
        continue;
    }
    if (str_starts_with($arg, '--listen=')) {
        $listen = substr($arg, 9);
        continue;
    }
    if ($arg === '--listen' && isset($args[$i + 1])) {
        $listen = $args[++$i];
        continue;
    }
    if (str_starts_with($arg, '--public-host=')) {
        $publicHost = substr($arg, 14);
        continue;
    }
    if ($arg === '--public-host' && isset($args[$i + 1])) {
        $publicHost = $args[++$i];
        continue;
    }
    fwrite(STDERR, "[openlist-ftp] unknown argument: {$arg}\n");
    exit(2);
}

if ($data !== '') {
    putenv('OPENLIST_DATA=' . $data);
    $_ENV['OPENLIST_DATA'] = $data;
    $_SERVER['OPENLIST_DATA'] = $data;
}

@set_time_limit(0);
@ini_set('display_errors', 'stderr');

try {
    $app = \OpenList\App::boot($root);
    [$host, $port] = \OpenList\Protocol\FtpServer::parseListen($listen);
    $listen = (str_contains($host, ':') && !str_starts_with($host, '[') ? '[' . $host . ']' : $host) . ':' . $port;
    fwrite(STDERR, "[openlist-ftp] OpenList FTP Endpoint listening on {$listen}\n");
    $server = new \OpenList\Protocol\FtpServer($app, $listen, $publicHost);
    $server->run();
} catch (\Throwable $e) {
    fwrite(STDERR, '[openlist-ftp] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
