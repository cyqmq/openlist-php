#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Standalone FTP server for the OpenList PHP port.
 *
 * Usage:
 *   php bin/ftp_server.php [--data=DIR] [--listen=HOST:PORT] [--public-host=HOST]
 *       [--pasv-ports=MIN-MAX] [--login-max-failures=N]
 *       [--tls-cert=FILE --tls-key=FILE]
 *
 * Options:
 *   --data=DIR                 Data directory (default: OPENLIST_DATA env or <project>/data)
 *   --listen=HOST:PORT         Control listen address (default: 127.0.0.1:2121)
 *   --public-host=HOST         Host/IP reported in PASV replies (default: control local address)
 *   --pasv-ports=MIN-MAX       Restrict passive data ports to an inclusive range
 *   --login-max-failures=N     Failed logins per IP before temporary block (default 10, 0 disables)
 *   --tls-cert=FILE            PEM certificate for explicit FTPS (AUTH TLS)
 *   --tls-key=FILE             PEM private key matching --tls-cert
 *
 * Plain FTP by default; explicit FTPS (AUTH TLS / PBSZ / PROT) is enabled when a
 * certificate and key are supplied. Users authenticate with their OpenList
 * credentials; guest/anonymous login is accepted only when the guest account is
 * enabled and has the FTP access permission bit (bit 10). Write commands
 * additionally require the FTP manage bit (bit 11) and the usual OpenList
 * write/remove/rename permissions.
 */

require __DIR__ . '/../src/autoload.php';

$root = dirname(__DIR__);

$data = '';
$listen = '127.0.0.1:2121';
$publicHost = '';
$pasvPorts = '';
$loginMaxFailures = '';
$tlsCert = '';
$tlsKey = '';

$args = array_slice($argv, 1);
for ($i = 0; $i < count($args); $i++) {
    $arg = $args[$i];
    if ($arg === '--help' || $arg === '-h') {
        fwrite(STDOUT, "Usage: php bin/ftp_server.php [--data=DIR] [--listen=HOST:PORT] [--public-host=HOST] [--pasv-ports=MIN-MAX] [--login-max-failures=N] [--tls-cert=FILE] [--tls-key=FILE]\n");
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
    if (str_starts_with($arg, '--pasv-ports=')) {
        $pasvPorts = substr($arg, 13);
        continue;
    }
    if ($arg === '--pasv-ports' && isset($args[$i + 1])) {
        $pasvPorts = $args[++$i];
        continue;
    }
    if (str_starts_with($arg, '--login-max-failures=')) {
        $loginMaxFailures = substr($arg, 21);
        continue;
    }
    if ($arg === '--login-max-failures' && isset($args[$i + 1])) {
        $loginMaxFailures = $args[++$i];
        continue;
    }
    if (str_starts_with($arg, '--tls-cert=')) {
        $tlsCert = substr($arg, 11);
        continue;
    }
    if ($arg === '--tls-cert' && isset($args[$i + 1])) {
        $tlsCert = $args[++$i];
        continue;
    }
    if (str_starts_with($arg, '--tls-key=')) {
        $tlsKey = substr($arg, 10);
        continue;
    }
    if ($arg === '--tls-key' && isset($args[$i + 1])) {
        $tlsKey = $args[++$i];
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
    $options = [];
    if ($pasvPorts !== '') {
        if (!preg_match('/^\s*(\d+)\s*-\s*(\d+)\s*$/', $pasvPorts, $pm)) {
            throw new \RuntimeException('invalid --pasv-ports value, expected MIN-MAX');
        }
        $lo = (int) $pm[1];
        $hi = (int) $pm[2];
        if ($lo < 1 || $hi > 65535 || $lo > $hi) {
            throw new \RuntimeException('invalid --pasv-ports range');
        }
        $options['pasv_ports'] = $lo . '-' . $hi;
    }
    if ($loginMaxFailures !== '') {
        if (!ctype_digit($loginMaxFailures)) {
            throw new \RuntimeException('invalid --login-max-failures value');
        }
        $options['login_max_failures'] = (int) $loginMaxFailures;
    }
    if ($tlsCert !== '' || $tlsKey !== '') {
        if ($tlsCert === '' || $tlsKey === '') {
            throw new \RuntimeException('both --tls-cert and --tls-key are required for FTPS');
        }
        if (!is_file($tlsCert) || !is_readable($tlsCert)) {
            throw new \RuntimeException('TLS certificate file not readable: ' . $tlsCert);
        }
        if (!is_file($tlsKey) || !is_readable($tlsKey)) {
            throw new \RuntimeException('TLS key file not readable: ' . $tlsKey);
        }
        $certPem = (string) @file_get_contents($tlsCert);
        $keyPem = (string) @file_get_contents($tlsKey);
        if (@openssl_x509_read($certPem) === false || @openssl_pkey_get_private($keyPem) === false) {
            throw new \RuntimeException('invalid TLS certificate or private key');
        }
        $options['tls_cert'] = $tlsCert;
        $options['tls_key'] = $tlsKey;
    }
    [$host, $port] = \OpenList\Protocol\FtpServer::parseListen($listen);
    $listen = (str_contains($host, ':') && !str_starts_with($host, '[') ? '[' . $host . ']' : $host) . ':' . $port;
    fwrite(STDERR, "[openlist-ftp] OpenList FTP Endpoint listening on {$listen}\n");
    $server = new \OpenList\Protocol\FtpServer($app, $listen, $publicHost, $options);
    $server->run();
} catch (\Throwable $e) {
    fwrite(STDERR, '[openlist-ftp] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n");
    exit(1);
}
