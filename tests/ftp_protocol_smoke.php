<?php

declare(strict_types=1);

/**
 * Self-contained smoke test for the extended FTP server capabilities:
 * MLST, MFMT, EPRT, HASH, PASV port range, login throttling and explicit FTPS
 * (AUTH TLS / PBSZ / PROT including encrypted data transfers).
 *
 * Usage: php tests/ftp_protocol_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Support\Util;

$root = dirname(__DIR__);
$passed = 0;
$failed = 0;

function xcheck(bool $cond, string $label, mixed $debug = null): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  PASS  $label\n";
    } else {
        $failed++;
        echo "  FAIL  $label\n";
        if ($debug !== null) {
            echo '        ' . (is_string($debug) ? $debug : json_encode($debug, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "\n";
        }
    }
}

function xrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        if (is_dir($p) && !is_link($p)) {
            xrmdir($p);
        } else {
            @unlink($p);
        }
    }
    @rmdir($dir);
}

/** @return resource */
function xconnect(int $port)
{
    $c = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 5);
    if ($c === false) {
        throw new RuntimeException('connect failed: ' . $errstr);
    }
    stream_set_timeout($c, 15);
    return $c;
}

function xreadReply($conn): array
{
    $lines = [];
    $code = 0;
    $multiline = false;
    while (true) {
        $line = @fgets($conn, 8192);
        if ($line === false) {
            break;
        }
        $line = rtrim($line, "\r\n");
        $lines[] = $line;
        if ($code === 0) {
            if (preg_match('/^(\d{3})([ -])(.*)$/', $line, $m)) {
                $code = (int) $m[1];
                $multiline = $m[2] === '-';
                if (!$multiline) {
                    break;
                }
            } else {
                break;
            }
        } else {
            if (preg_match('/^(\d{3}) /', $line, $m) && (int) $m[1] === $code) {
                $multiline = false;
                break;
            }
        }
    }
    return ['code' => $code, 'lines' => $lines, 'text' => implode("\n", $lines)];
}

function xcmd($conn, string $cmd): array
{
    @fwrite($conn, $cmd . "\r\n");
    return xreadReply($conn);
}

function xlogin($conn, string $user, string $pass): array
{
    $r1 = xcmd($conn, 'USER ' . $user);
    if ($r1['code'] !== 331) {
        return ['ok' => false, 'stage' => 'USER', 'reply' => $r1];
    }
    $r2 = xcmd($conn, 'PASS ' . $pass);
    return ['ok' => $r2['code'] === 230, 'stage' => 'PASS', 'reply' => $r2];
}

function xreadAll($data): string
{
    $buf = '';
    while (!feof($data)) {
        $chunk = @fread($data, 8192);
        if ($chunk === false) {
            break;
        }
        if ($chunk === '') {
            $meta = stream_get_meta_data($data);
            if (!empty($meta['timed_out']) || feof($data)) {
                break;
            }
            continue;
        }
        $buf .= $chunk;
    }
    return $buf;
}

function xpasv($conn, bool $wantTls = false): array
{
    $r = xcmd($conn, 'PASV');
    if ($r['code'] !== 227 || !preg_match('/\((\d+),(\d+),(\d+),(\d+),(\d+),(\d+)\)/', $r['text'], $m)) {
        return ['ok' => false, 'reply' => $r, 'data' => null];
    }
    $host = $m[1] . '.' . $m[2] . '.' . $m[3] . '.' . $m[4];
    $port = ((int) $m[5]) * 256 + (int) $m[6];
    $d = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, 5);
    if ($d === false) {
        return ['ok' => false, 'reply' => $r, 'data' => null];
    }
    stream_set_timeout($d, 15);
    return ['ok' => true, 'reply' => $r, 'data' => $d, 'port' => $port];
}

function xtransfer($conn, string $cmd, bool $tls = false): array
{
    $p = xpasv($conn);
    if (!$p['ok']) {
        return ['ok' => false, 'reply150' => $p['reply'], 'reply226' => null, 'data' => ''];
    }
    @fwrite($conn, $cmd . "\r\n");
    $r150 = xreadReply($conn);
    $data = '';
    if (in_array($r150['code'], [125, 150], true)) {
        if ($tls && !xtlsEnable($p['data'])) {
            @fclose($p['data']);
            return ['ok' => false, 'reply150' => $r150, 'reply226' => null, 'data' => '', 'tls' => false];
        }
        $data = xreadAll($p['data']);
    }
    @fclose($p['data']);
    $r226 = xreadReply($conn);
    return [
        'ok' => in_array($r150['code'], [125, 150], true) && $r226['code'] === 226,
        'reply150' => $r150,
        'reply226' => $r226,
        'data' => $data,
    ];
}

function xtransferActive($conn, string $cmd): array
{
    $srv = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($srv === false) {
        return ['ok' => false, 'error' => 'listen failed'];
    }
    $name = (string) stream_socket_get_name($srv, false);
    $port = (int) substr($name, strrpos($name, ':') + 1);
    $eprt = xcmd($conn, 'EPRT |1|127.0.0.1|' . $port . '|');
    if ($eprt['code'] !== 200) {
        fclose($srv);
        return ['ok' => false, 'eprt' => $eprt];
    }
    @fwrite($conn, $cmd . "\r\n");
    $r150 = xreadReply($conn);
    $data = '';
    if (in_array($r150['code'], [125, 150], true)) {
        stream_set_timeout($srv, 10);
        $d = @stream_socket_accept($srv, 10);
        if ($d !== false) {
            $data = xreadAll($d);
            @fclose($d);
        }
    }
    @fclose($srv);
    $r226 = xreadReply($conn);
    return [
        'ok' => $eprt['code'] === 200 && in_array($r150['code'], [125, 150], true) && $r226['code'] === 226,
        'eprt' => $eprt,
        'reply150' => $r150,
        'reply226' => $r226,
        'data' => $data,
    ];
}

function xtlsMethod(bool $server): int
{
    if ($server) {
        $m = STREAM_CRYPTO_METHOD_TLS_SERVER;
        if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_SERVER') && defined('STREAM_CRYPTO_METHOD_TLSv1_3_SERVER')) {
            $m = STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER;
        }
        return $m;
    }
    $m = STREAM_CRYPTO_METHOD_TLS_CLIENT;
    if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT') && defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')) {
        $m = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
    }
    return $m;
}

/** @param resource $stream */
function xtlsEnable($stream): bool
{
    $ctx = stream_context_create(['ssl' => [
        'verify_peer' => false,
        'verify_peer_name' => false,
        'allow_self_signed' => true,
    ]]);
    $ok = @stream_socket_enable_crypto($stream, true, xtlsMethod(false));
    return $ok === true;
}

function xtlsConnect(int $port)
{
    $c = xconnect($port);
    $banner = xreadReply($c);
    if ($banner['code'] !== 220) {
        return ['ok' => false, 'stage' => 'banner', 'reply' => $banner, 'conn' => $c];
    }
    $auth = xcmd($c, 'AUTH TLS');
    if ($auth['code'] !== 234) {
        return ['ok' => false, 'stage' => 'AUTH', 'reply' => $auth, 'conn' => $c];
    }
    stream_context_set_option($c, 'ssl', 'verify_peer', false);
    stream_context_set_option($c, 'ssl', 'verify_peer_name', false);
    stream_context_set_option($c, 'ssl', 'allow_self_signed', true);
    $ok = @stream_socket_enable_crypto($c, true, xtlsMethod(false));
    if ($ok !== true) {
        return ['ok' => false, 'stage' => 'TLS', 'conn' => $c];
    }
    stream_set_timeout($c, 15);
    return ['ok' => true, 'conn' => $c];
}

function xmakeCert(string $dir): array
{
    $cnf = $dir . DIRECTORY_SEPARATOR . 'openssl-ftp.cnf';
    if (!is_file($cnf)) {
        file_put_contents($cnf, "[req]\ndistinguished_name = req_dn\n[req_dn]\n");
    }
    $opts = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $cnf];
    $key = @openssl_pkey_new($opts);
    if ($key === false) {
        throw new RuntimeException('failed to generate TLS key');
    }
    $csr = @openssl_csr_new(['commonName' => 'localhost'], $key, ['config' => $cnf, 'digest_alg' => 'sha256']);
    if ($csr === false) {
        throw new RuntimeException('failed to create TLS CSR');
    }
    $cert = @openssl_csr_sign($csr, null, $key, 365, ['config' => $cnf, 'digest_alg' => 'sha256'], random_int(1, PHP_INT_MAX));
    if ($cert === false) {
        throw new RuntimeException('failed to sign TLS cert');
    }
    $certPem = '';
    $keyPem = '';
    if (!openssl_x509_export($cert, $certPem) || !openssl_pkey_export($key, $keyPem, null, ['config' => $cnf])) {
        throw new RuntimeException('failed to export TLS material');
    }
    $certFile = $dir . DIRECTORY_SEPARATOR . 'ftp-cert.pem';
    $keyFile = $dir . DIRECTORY_SEPARATOR . 'ftp-key.pem';
    file_put_contents($certFile, $certPem);
    file_put_contents($keyFile, $keyPem);
    return [$certFile, $keyFile];
}

// ---------------------------------------------------------------------
// Fixture / app / server process
// ---------------------------------------------------------------------

$baseTmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-ftp-proto-' . bin2hex(random_bytes(4));
$dataDir = $baseTmp . DIRECTORY_SEPARATOR . 'data';
$fixture = $baseTmp . DIRECTORY_SEPARATOR . 'fixture';
$logFile = $baseTmp . DIRECTORY_SEPARATOR . 'ftp-server.log';
@mkdir($dataDir, 0777, true);
@mkdir($fixture . '/sub', 0777, true);
$helloContent = "Hello extended FTP!\r\nbinary:\x00\x01\xff end\r\n";
file_put_contents($fixture . '/hello.txt', $helloContent);
file_put_contents($fixture . '/sub/nested.txt', "nested\n");

$proc = null;
$port = 0;
$passivePort = 0;
$cleaned = false;

function xfreePort(): int
{
    $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($probe === false) {
        throw new RuntimeException('failed to allocate free port');
    }
    $name = (string) stream_socket_get_name($probe, false);
    fclose($probe);
    return (int) substr($name, strrpos($name, ':') + 1);
}

function xcleanup(): void
{
    global $proc, $baseTmp, $cleaned;
    if ($cleaned) {
        return;
    }
    $cleaned = true;
    if (is_resource($proc)) {
        $status = @proc_get_status($proc);
        if (is_array($status) && !empty($status['running'])) {
            @proc_terminate($proc);
            for ($i = 0; $i < 30; $i++) {
                usleep(100000);
                $status = @proc_get_status($proc);
                if (!is_array($status) || empty($status['running'])) {
                    break;
                }
            }
            $status = @proc_get_status($proc);
            if (is_array($status) && !empty($status['running'])) {
                @proc_terminate($proc, 9);
            }
        }
        @proc_close($proc);
        $proc = null;
    }
    unset($GLOBALS['app'], $GLOBALS['admin'], $GLOBALS['storageId'], $GLOBALS['makeUser']);
    if (function_exists('gc_collect_cycles')) {
        gc_collect_cycles();
    }
    for ($i = 0; $i < 30; $i++) {
        xrmdir($baseTmp);
        if (!file_exists($baseTmp)) {
            break;
        }
        usleep(100000);
    }
}
register_shutdown_function('xcleanup');

putenv('OPENLIST_DATA=' . $dataDir);
$_ENV['OPENLIST_DATA'] = $dataDir;
$_SERVER['OPENLIST_DATA'] = $dataDir;
putenv('OPENLIST_ADMIN_PASSWORD=admin-ftp-pass');
$_ENV['OPENLIST_ADMIN_PASSWORD'] = 'admin-ftp-pass';

try {
    echo "== Setup ==\n";
    $app = App::boot($root);
    $admin = $app->store->userByRole(Users::ROLE_ADMIN);
    if ($admin === null) {
        throw new RuntimeException('admin not seeded');
    }
    $admin['permission'] = ((int) $admin['permission']) | (1 << 10) | (1 << 11);
    $admin['base_path'] = '/ftpdata';
    $app->store->updateUser($admin);
    $storageId = $app->store->createStorage([
        'mount_path' => '/ftpdata',
        'order' => 0,
        'driver' => 'Local',
        'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]),
        'modified' => Util::dbTime(time()),
        'disabled' => false,
    ]);
    xcheck($storageId > 0, 'Local storage /ftpdata created');

    $makeUser = static function (string $name, string $pass, int $perm) use ($app): void {
        $u = [
            'username' => $name,
            'base_path' => '/ftpdata',
            'role' => Users::ROLE_GENERAL,
            'disabled' => false,
            'permission' => $perm,
            'otp_secret' => '',
            'sso_id' => '',
            'authn' => '[]',
            'allow_ldap' => true,
        ];
        Users::setPassword($u, $pass);
        $app->store->createUser($u);
    };
    $makeUser('reader', 'reader-pass', 1 << 10);

    [$certFile, $keyFile] = xmakeCert($baseTmp);
    xcheck(is_file($certFile) && is_file($keyFile), 'self-signed TLS cert/key generated');

    $port = xfreePort();
    $passivePort = xfreePort();
    $cmd = [
        PHP_BINARY,
        $root . '/bin/ftp_server.php',
        '--data=' . $dataDir,
        '--listen=127.0.0.1:' . $port,
        '--pasv-ports=' . $passivePort . '-' . $passivePort,
        '--login-max-failures=3',
        '--tls-cert=' . $certFile,
        '--tls-key=' . $keyFile,
    ];
    $env = getenv();
    if (!is_array($env)) {
        $env = [];
    }
    $env['OPENLIST_DATA'] = $dataDir;
    $env['OPENLIST_FTP_LOGIN_LOCKOUT'] = '2';
    $env['OPENLIST_FTP_LOGIN_WINDOW'] = '60';
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['file', $logFile, 'a'],
        2 => ['file', $logFile, 'a'],
    ];
    $proc = proc_open($cmd, $descriptors, $pipes, $root, $env, ['bypass_shell' => true]);
    if (!is_resource($proc)) {
        throw new RuntimeException('failed to spawn FTP server');
    }
    if (isset($pipes[0]) && is_resource($pipes[0])) {
        fclose($pipes[0]);
    }
    $ready = false;
    for ($i = 0; $i < 150; $i++) {
        $c = @stream_socket_client('tcp://127.0.0.1:' . $port, $en, $es, 0.25);
        if ($c !== false) {
            fclose($c);
            $ready = true;
            break;
        }
        $status = @proc_get_status($proc);
        if (is_array($status) && empty($status['running'])) {
            break;
        }
        usleep(100000);
    }
    if (!$ready) {
        throw new RuntimeException('FTP server did not become ready: ' . @file_get_contents($logFile));
    }
    xcheck($ready, 'FTP server spawned with extended options');

    $c = xconnect($port);
    $banner = xreadReply($c);
    xcheck($banner['code'] === 220, 'plaintext banner received', $banner);
    $feat = xcmd($c, 'FEAT');
    xcheck(
        $feat['code'] === 211
            && str_contains($feat['text'], 'MLST')
            && str_contains($feat['text'], 'MFMT')
            && str_contains($feat['text'], 'EPRT')
            && str_contains($feat['text'], 'HASH')
            && str_contains($feat['text'], 'SHA-256')
            && str_contains($feat['text'], 'AUTH TLS')
            && str_contains($feat['text'], 'PBSZ')
            && str_contains($feat['text'], 'PROT'),
        'FEAT advertises MLST/MFMT/EPRT/HASH/AUTH TLS/PBSZ/PROT',
        $feat
    );
    $preMlst = xcmd($c, 'MLST hello.txt');
    xcheck($preMlst['code'] === 530, 'MLST before login returns 530', $preMlst);
    $preEprt = xcmd($c, 'EPRT |1|127.0.0.1|12345|');
    xcheck($preEprt['code'] === 530, 'EPRT before login returns 530', $preEprt);
    $prePbsz = xcmd($c, 'PBSZ 0');
    $preProt = xcmd($c, 'PROT P');
    xcheck($prePbsz['code'] === 503 && $preProt['code'] === 503, 'PBSZ/PROT before AUTH TLS return 503', [$prePbsz, $preProt]);

    $login = xlogin($c, 'admin', 'admin-ftp-pass');
    xcheck($login['ok'], 'admin login succeeds', $login);

    echo "== PASV port range ==\n";
    $p = xpasv($c);
    xcheck($p['ok'] && $p['port'] === $passivePort, 'PASV uses configured passive port', ['expected' => $passivePort, 'actual' => $p['port'] ?? null, 'reply' => $p['reply'] ?? null]);
    if ($p['ok']) {
        fclose($p['data']);
    }
    // Close the waiting passive listener with another PASV/EPSV command cycle.
    $eps = xcmd($c, 'EPSV');
    xcheck($eps['code'] === 229 && (int) preg_match('/\|\|\|(\d+)\|/', $eps['text']) === 1, 'EPSV still works alongside PASV range', $eps);
    $p2 = xpasv($c);
    if ($p2['ok']) {
        fclose($p2['data']);
    }

    echo "== MLST ==\n";
    $mlstFile = xcmd($c, 'MLST hello.txt');
    xcheck(
        $mlstFile['code'] === 250
            && str_contains($mlstFile['text'], 'type=file;')
            && str_contains($mlstFile['text'], 'size=' . strlen($helloContent) . ';')
            && str_contains($mlstFile['text'], 'modify=')
            && str_contains($mlstFile['text'], 'perm=adfrw;')
            && str_contains($mlstFile['text'], ' hello.txt')
            && str_contains($mlstFile['text'], '250 End'),
        'MLST file returns 250 with type/size/modify/perm facts',
        $mlstFile
    );
    $mlstDir = xcmd($c, 'MLST sub');
    xcheck(
        $mlstDir['code'] === 250 && str_contains($mlstDir['text'], 'type=dir;') && str_contains($mlstDir['text'], 'perm=elcmp;') && str_contains($mlstDir['text'], ' sub'),
        'MLST directory returns 250 dir facts',
        $mlstDir
    );
    $mlstMissing = xcmd($c, 'MLST no-such-file');
    xcheck($mlstMissing['code'] === 550, 'MLST missing path returns 550', $mlstMissing);
    $optsMlst = xcmd($c, 'OPTS MLST type;size;modify;perm;');
    xcheck($optsMlst['code'] === 200 && str_contains($optsMlst['text'], 'MLST OPTS'), 'OPTS MLST accepted', $optsMlst);

    echo "== MFMT ==\n";
    $stamp = '20200102030405';
    $epoch = gmmktime(3, 4, 5, 1, 2, 2020);
    $mfmt = xcmd($c, 'MFMT ' . $stamp . ' hello.txt');
    clearstatcache();
    xcheck(
        $mfmt['code'] === 213 && str_contains($mfmt['text'], 'Modify=' . $stamp . ';') && @filemtime($fixture . '/hello.txt') === $epoch,
        'MFMT sets local file mtime and returns 213 Modify=',
        ['reply' => $mfmt, 'mtime' => @filemtime($fixture . '/hello.txt'), 'expected' => $epoch]
    );
    $mdtm = xcmd($c, 'MDTM hello.txt');
    xcheck($mdtm['code'] === 213 && trim(substr($mdtm['text'], 4)) === $stamp, 'MDTM reflects MFMT timestamp', $mdtm);
    $mfmtBad = xcmd($c, 'MFMT not-a-time hello.txt');
    xcheck($mfmtBad['code'] === 501, 'MFMT invalid timestamp returns 501', $mfmtBad);
    $mfmtMissing = xcmd($c, 'MFMT ' . $stamp . ' nope.bin');
    xcheck($mfmtMissing['code'] === 550, 'MFMT missing file returns 550', $mfmtMissing);
    $mfmtDot = xcmd($c, 'MFMT ' . $stamp . '.123 hello.txt');
    xcheck($mfmtDot['code'] === 213, 'MFMT accepts optional fractional seconds', $mfmtDot);

    echo "== HASH ==\n";
    $optsHash = xcmd($c, 'OPTS HASH');
    xcheck($optsHash['code'] === 200 && trim(substr($optsHash['text'], 4)) === 'SHA-256', 'OPTS HASH reports default SHA-256', $optsHash);
    $hash256 = xcmd($c, 'HASH hello.txt');
    xcheck(
        $hash256['code'] === 213
            && preg_match('/^213 SHA-256 ([0-9a-f]{64}) 0-(\d+)$/', $hash256['text'], $hm) === 1
            && $hm[1] === hash('sha256', $helloContent)
            && (int) $hm[2] === strlen($helloContent),
        'HASH defaults to SHA-256 with full range',
        $hash256
    );
    $optsSha1 = xcmd($c, 'OPTS HASH sha-1');
    $hash1 = xcmd($c, 'HASH hello.txt');
    xcheck(
        $optsSha1['code'] === 200 && trim(substr($optsSha1['text'], 4)) === 'SHA-1'
            && $hash1['code'] === 213 && preg_match('/^213 SHA-1 ([0-9a-f]{40}) 0-\d+$/', $hash1['text'], $hm1) === 1
            && $hm1[1] === sha1($helloContent),
        'OPTS HASH sha-1 + HASH returns SHA-1',
        [$optsSha1, $hash1]
    );
    $optsMd5 = xcmd($c, 'OPTS HASH MD5');
    $hashMd5 = xcmd($c, 'HASH hello.txt');
    xcheck(
        $optsMd5['code'] === 200 && $hashMd5['code'] === 213
            && preg_match('/^213 MD5 ([0-9a-f]{32}) 0-\d+$/', $hashMd5['text'], $hm5) === 1
            && $hm5[1] === md5($helloContent),
        'OPTS HASH MD5 + HASH returns MD5',
        [$optsMd5, $hashMd5]
    );
    $optsSha512 = xcmd($c, 'OPTS HASH SHA-512');
    $hash512 = xcmd($c, 'HASH hello.txt');
    xcheck(
        $optsSha512['code'] === 200 && $hash512['code'] === 213
            && preg_match('/^213 SHA-512 ([0-9a-f]{128}) 0-\d+$/', $hash512['text'], $hm512) === 1
            && $hm512[1] === hash('sha512', $helloContent),
        'OPTS HASH SHA-512 + HASH returns SHA-512',
        [$optsSha512, $hash512]
    );
    $optsBadHash = xcmd($c, 'OPTS HASH CRC32');
    xcheck($optsBadHash['code'] === 501, 'OPTS HASH unsupported algorithm returns 501', $optsBadHash);
    $hashDir = xcmd($c, 'HASH sub');
    $hashMissing = xcmd($c, 'HASH nope.bin');
    xcheck($hashDir['code'] === 550 && $hashMissing['code'] === 550, 'HASH directory/missing file returns 550', [$hashDir, $hashMissing]);
    // Restore default algorithm for later connections.
    xcmd($c, 'OPTS HASH SHA-256');

    echo "== EPRT / active mode ==\n";
    $active = xtransferActive($c, 'RETR hello.txt');
    xcheck($active['ok'] && $active['data'] === $helloContent, 'EPRT active mode RETR transfers exact content', $active);
    $eprtBad = xcmd($c, 'EPRT |1|not-an-ip|12345|');
    $eprtAf = xcmd($c, 'EPRT |3|127.0.0.1|12345|');
    $eprtMismatch = xcmd($c, 'EPRT |1|192.0.2.1|12345|');
    xcheck($eprtBad['code'] === 501 && $eprtAf['code'] === 522 && $eprtMismatch['code'] === 500, 'EPRT rejects bad syntax/family/third-party host', [$eprtBad, $eprtAf, $eprtMismatch]);
    $eprtSyntax = xcmd($c, 'EPRT nonsense');
    xcheck($eprtSyntax['code'] === 501, 'EPRT malformed command returns 501', $eprtSyntax);

    // Close admin plaintext session.
    xcmd($c, 'OPTS HASH SHA-256');
    $quit = xcmd($c, 'QUIT');
    xcheck($quit['code'] === 221, 'admin session QUIT returns 221', $quit);
    @fclose($c);

    echo "== Read-only user permissions ==\n";
    $r = xconnect($port);
    xreadReply($r);
    $rlogin = xlogin($r, 'reader', 'reader-pass');
    xcheck($rlogin['ok'], 'reader login succeeds', $rlogin);
    $rMlst = xcmd($r, 'MLST hello.txt');
    $rHash = xcmd($r, 'HASH hello.txt');
    xcheck($rMlst['code'] === 250 && $rHash['code'] === 213 && str_contains($rHash['text'], hash('sha256', $helloContent)), 'read-only user can MLST and HASH', [$rMlst, $rHash]);
    $rMfmt = xcmd($r, 'MFMT 20210101000000 hello.txt');
    clearstatcache();
    xcheck($rMfmt['code'] === 550 && @filemtime($fixture . '/hello.txt') === $epoch, 'read-only user MFMT denied and mtime unchanged', $rMfmt);
    $rEprt = xcmd($r, 'EPRT |1|127.0.0.1|12345|');
    xcheck($rEprt['code'] === 200, 'read-only user EPRT accepted', $rEprt);
    xcmd($r, 'QUIT');
    @fclose($r);

    echo "== Explicit FTPS ==\n";
    $badAuth = xconnect($port);
    xreadReply($badAuth);
    $authSsl = xcmd($badAuth, 'AUTH SSL');
    xcheck($authSsl['code'] === 504, 'AUTH SSL unsupported mechanism returns 504', $authSsl);
    @fclose($badAuth);

    $tls = xtlsConnect($port);
    xcheck($tls['ok'], 'AUTH TLS upgrades control connection', $tls['reply'] ?? $tls['stage'] ?? null);
    if ($tls['ok']) {
        $tc = $tls['conn'];
        $tlogin = xlogin($tc, 'admin', 'admin-ftp-pass');
        xcheck($tlogin['ok'], 'login over TLS succeeds', $tlogin);
        $pbsz = xcmd($tc, 'PBSZ 0');
        $protBefore = null;
        $prot = xcmd($tc, 'PROT P');
        $protC = xcmd($tc, 'PROT C');
        $protP2 = xcmd($tc, 'PROT P');
        xcheck(
            $pbsz['code'] === 200 && $prot['code'] === 200 && $protC['code'] === 200 && $protP2['code'] === 200,
            'PBSZ 0 and PROT P/C accepted after TLS',
            [$pbsz, $prot, $protC, $protP2]
        );
        $tlist = xtransfer($tc, 'LIST', true);
        xcheck($tlist['ok'] && str_contains($tlist['data'], 'hello.txt'), 'encrypted PASV LIST succeeds', $tlist);
        $tretr = xtransfer($tc, 'RETR hello.txt', true);
        xcheck($tretr['ok'] && $tretr['data'] === $helloContent, 'encrypted RETR returns exact bytes', $tretr);
        // Encrypted STOR.
        $p = xpasv($tc);
        $tlsUpload = "tls upload \x00\xff data";
        $storOk = false;
        $storDebug = null;
        if ($p['ok']) {
            @fwrite($tc, "STOR tls-upload.bin\r\n");
            $r150 = xreadReply($tc);
            if (in_array($r150['code'], [125, 150], true) && xtlsEnable($p['data'])) {
                @fwrite($p['data'], $tlsUpload);
                @fflush($p['data']);
                @fclose($p['data']);
                $r226 = xreadReply($tc);
                $storOk = $r226['code'] === 226;
                $storDebug = ['r150' => $r150, 'r226' => $r226];
            } else {
                @fclose($p['data']);
                $storDebug = ['r150' => $r150];
            }
        }
        xcheck($storOk && @file_get_contents($fixture . '/tls-upload.bin') === $tlsUpload, 'encrypted STOR writes exact bytes', ['ok' => $storOk, 'host' => @file_get_contents($fixture . '/tls-upload.bin'), 'debug' => $storDebug]);
        $tquit = xcmd($tc, 'QUIT');
        xcheck($tquit['code'] === 221, 'TLS session QUIT returns 221', $tquit);
        @fclose($tc);
    }

    echo "== Login throttling ==\n";
    $t = xconnect($port);
    xreadReply($t);
    $fail1 = xlogin($t, 'admin', 'wrong-1');
    $fail2 = xlogin($t, 'admin', 'wrong-2');
    $fail3 = xlogin($t, 'admin', 'wrong-3');
    xcheck($fail1['reply']['code'] === 530 && $fail2['reply']['code'] === 530 && $fail3['reply']['code'] === 530, 'three failed logins return 530', [$fail1, $fail2, $fail3]);
    $blocked = xlogin($t, 'admin', 'admin-ftp-pass');
    xcheck($blocked['reply']['code'] === 421 && str_contains(strtolower($blocked['reply']['text']), 'too many'), 'subsequent login blocked with 421 after threshold', $blocked);
    @fclose($t);
    usleep(2300000);
    $t2 = xconnect($port);
    xreadReply($t2);
    $after = xlogin($t2, 'admin', 'admin-ftp-pass');
    xcheck($after['ok'], 'login succeeds again after lockout expires', $after);
    xcmd($t2, 'QUIT');
    @fclose($t2);
} catch (Throwable $e) {
    xcheck(false, 'unexpected exception: ' . $e->getMessage(), $e->getFile() . ':' . $e->getLine());
} finally {
    xcleanup();
}

echo "\nResult: $passed passed, $failed failed\n";
if ($failed > 0) {
    exit(1);
}
exit(0);
