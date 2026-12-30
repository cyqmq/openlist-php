<?php

declare(strict_types=1);

/**
 * Standalone pure-PHP SFTP server for OpenList PHP.
 *
 * Usage:
 *   php bin/sftp_server.php [--data=DIR] [--listen=HOST:PORT] [--host-key=FILE]
 *
 * Defaults: --data from OPENLIST_DATA env (or ./data), --listen 127.0.0.1:2222,
 * host key stored at <data>/sftp_host_key.pem (generated as RSA 2048 if absent).
 */

use OpenList\App;
use OpenList\Protocol\SftpServer;

error_reporting(E_ALL);
ini_set('display_errors', 'stderr');

require __DIR__ . '/../src/autoload.php';

$dataDir = null;
$listen = '127.0.0.1:2222';
$hostKeyFile = null;

$args = array_slice($argv, 1);
for ($i = 0; $i < count($args); $i++) {
    $arg = $args[$i];
    if ($arg === '--') {
        break;
    }
    if ($arg === '--help' || $arg === '-h') {
        fwrite(STDOUT, "Usage: php bin/sftp_server.php [--data=DIR] [--listen=HOST:PORT] [--host-key=FILE]\n");
        exit(0);
    }
    if (str_starts_with($arg, '--data=')) {
        $dataDir = substr($arg, 7);
    } elseif ($arg === '--data' && isset($args[$i + 1])) {
        $dataDir = $args[++$i];
    } elseif (str_starts_with($arg, '--listen=')) {
        $listen = substr($arg, 9);
    } elseif ($arg === '--listen' && isset($args[$i + 1])) {
        $listen = $args[++$i];
    } elseif (str_starts_with($arg, '--host-key=')) {
        $hostKeyFile = substr($arg, 11);
    } elseif ($arg === '--host-key' && isset($args[$i + 1])) {
        $hostKeyFile = $args[++$i];
    } else {
        fwrite(STDERR, "sftp_server: unknown option: $arg\n");
        exit(2);
    }
}

if ($dataDir !== null && $dataDir !== '') {
    putenv('OPENLIST_DATA=' . $dataDir);
    $_ENV['OPENLIST_DATA'] = $dataDir;
    $_SERVER['OPENLIST_DATA'] = $dataDir;
}

/** @return array{0:string,1:int} */
function sftp_parse_listen(string $addr): array
{
    $addr = trim($addr);
    if (preg_match('/^\[([^\]]+)\](?::(\d+))?$/', $addr, $m)) {
        $host = $m[1];
        $port = isset($m[2]) ? (int) $m[2] : 2222;
    } elseif (substr_count($addr, ':') === 1) {
        [$host, $p] = explode(':', $addr, 2);
        $port = (int) $p;
    } elseif (ctype_digit($addr)) {
        $host = '127.0.0.1';
        $port = (int) $addr;
    } else {
        $host = $addr;
        $port = 2222;
    }
    if ($host === '') {
        $host = '127.0.0.1';
    }
    if ($port < 1 || $port > 65535) {
        throw new RuntimeException('invalid listen port: ' . $addr);
    }
    return [$host, $port];
}

function sftp_load_or_create_host_key(string $path): string
{
    if (is_file($path)) {
        $pem = @file_get_contents($path);
        if ($pem !== false && $pem !== '' && @openssl_pkey_get_private($pem) !== false) {
            return $pem;
        }
    }
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
        throw new RuntimeException('failed to create host key directory: ' . $dir);
    }
    $options = [
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ];
    $key = @openssl_pkey_new($options);
    $exportOptions = [];
    if ($key === false) {
        // Some stripped Windows PHP builds ship without an openssl.cnf; point
        // OpenSSL at a minimal config we create next to the key file.
        $cnf = $dir . DIRECTORY_SEPARATOR . 'openssl-min.cnf';
        if (!is_file($cnf)) {
            @file_put_contents($cnf, "[req]\ndistinguished_name = req_dn\n[req_dn]\n");
        }
        $options['config'] = $cnf;
        $exportOptions['config'] = $cnf;
        while ($e = openssl_error_string()) {
            // clear stale errors
        }
        $key = @openssl_pkey_new($options);
    }
    if ($key === false) {
        $err = '';
        while ($e = openssl_error_string()) {
            $err .= $e . '; ';
        }
        throw new RuntimeException('failed to generate RSA host key: ' . $err);
    }
    $pem = '';
    if (!@openssl_pkey_export($key, $pem, null, $exportOptions)) {
        throw new RuntimeException('failed to export RSA host key');
    }
    if (@file_put_contents($path, $pem, LOCK_EX) === false) {
        throw new RuntimeException('failed to write host key: ' . $path);
    }
    @chmod($path, 0600);
    return $pem;
}

try {
    $app = App::boot();
    $hostKeyPath = ($hostKeyFile !== null && $hostKeyFile !== '')
        ? $hostKeyFile
        : $app->config->dataDir . DIRECTORY_SEPARATOR . 'sftp_host_key.pem';
    $hostKeyPem = sftp_load_or_create_host_key($hostKeyPath);
} catch (Throwable $e) {
    fwrite(STDERR, 'sftp_server: startup failed: ' . $e->getMessage() . "\n");
    exit(1);
}

try {
    [$host, $port] = sftp_parse_listen($listen);
} catch (Throwable $e) {
    fwrite(STDERR, 'sftp_server: ' . $e->getMessage() . "\n");
    exit(2);
}

$bindHost = str_contains($host, ':') ? '[' . $host . ']' : $host;
$address = 'tcp://' . $bindHost . ':' . $port;
$context = stream_context_create(['socket' => ['so_reuseaddr' => true]]);
$errno = 0;
$errstr = '';
$server = @stream_socket_server($address, $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if ($server === false) {
    fwrite(STDERR, "sftp_server: failed to listen on $host:$port: $errstr ($errno)\n");
    exit(1);
}
stream_set_blocking($server, false);
fwrite(STDOUT, "OpenList SFTP server listening on $host:$port\n");
fflush(STDOUT);

while (true) {
    $read = [$server];
    $write = null;
    $except = null;
    $ready = @stream_select($read, $write, $except, 1);
    if ($ready === false) {
        usleep(100000);
        continue;
    }
    if ($ready === 0) {
        continue;
    }
    $conn = @stream_socket_accept($server, 0);
    if ($conn === false) {
        continue;
    }
    stream_set_blocking($conn, true);
    stream_set_timeout($conn, 120);
    // On Linux/Unix with pcntl each connection is handled in a forked child;
    // Windows (no pcntl) falls back to sequential handling.
    if (function_exists('pcntl_fork')) {
        $pid = @pcntl_fork();
        if ($pid === 0) {
            @fclose($server);
            $childApp = $app;
            if (getenv('OPENLIST_DATA')) {
                try {
                    $childApp = App::boot();
                } catch (Throwable) {
                }
            }
            try {
                $sftp = new SftpServer($childApp);
                $sftp->serve($conn, $hostKeyPem);
            } catch (Throwable $e) {
                fwrite(STDERR, '[sftp] connection closed: ' . $e->getMessage() . "\n");
            } finally {
                @fclose($conn);
            }
            exit(0);
        }
        if ($pid > 0) {
            @fclose($conn);
            while (function_exists('pcntl_waitpid') && @pcntl_waitpid(-1, $status, WNOHANG) > 0) {
            }
            continue;
        }
    }
    try {
        $sftp = new SftpServer($app);
        $sftp->serve($conn, $hostKeyPem);
    } catch (Throwable $e) {
        fwrite(STDERR, '[sftp] connection closed: ' . $e->getMessage() . "\n");
    } finally {
        @fclose($conn);
    }
}
