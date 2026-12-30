<?php

declare(strict_types=1);

/**
 * Self-contained smoke test for bin/sftp_server.php.
 *
 * Usage: php tests/sftp_server_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Driver\SftpClient;
use OpenList\Driver\SshClient;
use OpenList\Fs\MediaExtraService;

$passed = 0;
$failed = 0;
function scheck(bool $cond, string $label, mixed $debug = null): void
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

function sremove_tree(string $dir): void
{
    if (!is_dir($dir)) {
        if (is_file($dir) || is_link($dir)) {
            @unlink($dir);
        }
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        if (is_dir($p) && !is_link($p)) {
            sremove_tree($p);
        } else {
            @unlink($p);
        }
    }
    @rmdir($dir);
}

function sfree_port(): int
{
    $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($probe === false) {
        throw new RuntimeException('failed to allocate free port');
    }
    $name = (string) stream_socket_get_name($probe, false);
    fclose($probe);
    $pos = strrpos($name, ':');
    return (int) substr($name, $pos + 1);
}

/** @return array{0:string,1:string,2:string} private PEM, modulus n, exponent e */
function sgen_rsa_key(string $dir): array
{
    $cnf = $dir . DIRECTORY_SEPARATOR . 'openssl-smoke.cnf';
    if (!is_file($cnf)) {
        @file_put_contents($cnf, "[req]\ndistinguished_name = req_dn\n[req_dn]\n");
    }
    $opts = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $cnf];
    $key = @openssl_pkey_new($opts);
    if ($key === false) {
        throw new RuntimeException('failed to generate RSA key');
    }
    $pem = '';
    if (!@openssl_pkey_export($key, $pem, null, ['config' => $cnf])) {
        throw new RuntimeException('failed to export RSA key');
    }
    $details = openssl_pkey_get_details($key);
    return [$pem, (string) $details['rsa']['n'], (string) $details['rsa']['e']];
}

function smpint(string $bin): string
{
    $bin = ltrim($bin, "\0");
    if ($bin === '') {
        return pack('N', 0);
    }
    if ((ord($bin[0]) & 0x80) !== 0) {
        $bin = "\0" . $bin;
    }
    return pack('N', strlen($bin)) . $bin;
}

function sexpect_throw(callable $fn, ?string $contains = null): bool
{
    try {
        $fn();
        return false;
    } catch (Throwable $e) {
        if ($contains !== null && stripos($e->getMessage(), $contains) === false) {
            return false;
        }
        return true;
    }
}

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist_sftp_smoke_' . getmypid() . '_' . bin2hex(random_bytes(4));
$dataDir = $root . DIRECTORY_SEPARATOR . 'data';
$fixtureDir = $root . DIRECTORY_SEPARATOR . 'storage';
@mkdir($dataDir, 0777, true);
@mkdir($fixtureDir . DIRECTORY_SEPARATOR . 'sub', 0777, true);

$helloContent = "Hello SFTP!\nline two\n";
file_put_contents($fixtureDir . DIRECTORY_SEPARATOR . 'hello.txt', $helloContent);
$insideContent = "inside sub directory\n";
file_put_contents($fixtureDir . DIRECTORY_SEPARATOR . 'sub' . DIRECTORY_SEPARATOR . 'inside.txt', $insideContent);
$bigContent = '';
for ($i = 0; $i < 70000; $i++) {
    $bigContent .= chr(($i * 31 + 7) & 0xff);
}
file_put_contents($fixtureDir . DIRECTORY_SEPARATOR . 'big.bin', $bigContent);

$proc = null;
$pipes = [];
$port = 0;
$exitCode = 1;

try {
    putenv('OPENLIST_DATA=' . $dataDir);
    $_ENV['OPENLIST_DATA'] = $dataDir;
    $_SERVER['OPENLIST_DATA'] = $dataDir;
    putenv('OPENLIST_ADMIN_PASSWORD=admin123');
    $_ENV['OPENLIST_ADMIN_PASSWORD'] = 'admin123';

    $app = App::boot();

    // Seed users with explicit FTP/SFTP permission bits.
    $admin = $app->store->userByName('admin');
    if ($admin === null) {
        throw new RuntimeException('admin user was not seeded');
    }
    $admin['permission'] = (1 << 10) | (1 << 11);
    $app->store->updateUser($admin);

    $reader = [
        'username' => 'reader',
        'base_path' => '/sub',
        'role' => Users::ROLE_GENERAL,
        'disabled' => false,
        'permission' => 1 << 10,
        'otp_secret' => '',
        'sso_id' => '',
        'authn' => '[]',
        'allow_ldap' => true,
    ];
    Users::setPassword($reader, 'readerpass');
    $readerId = $app->store->createUser($reader);
    $reader['id'] = $readerId;

    $noftp = [
        'username' => 'noftp',
        'base_path' => '/',
        'role' => Users::ROLE_GENERAL,
        'disabled' => false,
        'permission' => 0,
        'otp_secret' => '',
        'sso_id' => '',
        'authn' => '[]',
        'allow_ldap' => true,
    ];
    Users::setPassword($noftp, 'noftppass');
    $app->store->createUser($noftp);

    $keyUser = [
        'username' => 'keyuser',
        'base_path' => '/',
        'role' => Users::ROLE_GENERAL,
        'disabled' => false,
        'permission' => (1 << 10) | (1 << 11),
        'otp_secret' => '',
        'sso_id' => '',
        'authn' => '[]',
        'allow_ldap' => true,
    ];
    Users::setPassword($keyUser, 'keypass');
    $keyUserId = $app->store->createUser($keyUser);
    $keyUser['id'] = $keyUserId;

    // Enable guest with read access.
    $guest = $app->store->userByRole(Users::ROLE_GUEST);
    if ($guest !== null) {
        $guest['disabled'] = false;
        $guest['permission'] = 1 << 10;
        $app->store->updateUser($guest);
    }

    $app->store->createStorage([
        'mount_path' => '/',
        'order' => 0,
        'driver' => 'Local',
        'status' => 'work',
        'addition' => json_encode([
            'root_folder_path' => str_replace('\\', '/', $fixtureDir),
            'show_hidden' => true,
            'mkdir_perm' => '777',
            'recycle_bin_path' => 'delete permanently',
        ]),
        'modified' => date('c'),
        'disabled' => false,
    ]);

    // Stored RSA public key for keyuser.
    [$clientPem, $modN, $modE] = sgen_rsa_key($root);
    $pubBlob = pack('N', 7) . 'ssh-rsa' . smpint($modE) . smpint($modN);
    $authorizedLine = 'ssh-rsa ' . base64_encode($pubBlob) . ' smoke@test';
    $extra = new MediaExtraService($app);
    $extra->addSshKey($keyUserId, 'smoke-key', $authorizedLine);
    $otherKey = sgen_rsa_key($root)[0];

    $port = sfree_port();
    $cmd = [PHP_BINARY];
    $ini = php_ini_loaded_file();
    if ($ini !== false && $ini !== '') {
        $cmd[] = '-c';
        $cmd[] = $ini;
    }
    $cmd[] = __DIR__ . '/../bin/sftp_server.php';
    $cmd[] = '--data=' . $dataDir;
    $cmd[] = '--listen=127.0.0.1:' . $port;
    $outFile = $root . DIRECTORY_SEPARATOR . 'server.out';
    $errFile = $root . DIRECTORY_SEPARATOR . 'server.err';
    $proc = proc_open($cmd, [
        0 => ['pipe', 'r'],
        1 => ['file', $outFile, 'a'],
        2 => ['file', $errFile, 'a'],
    ], $pipes, dirname(__DIR__));
    if (!is_resource($proc)) {
        throw new RuntimeException('failed to spawn sftp server');
    }
    fclose($pipes[0]);
    unset($pipes[0]);

    // Wait for the listener.
    $ready = false;
    for ($i = 0; $i < 100; $i++) {
        $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if (is_resource($probe)) {
            fclose($probe);
            $ready = true;
            break;
        }
        usleep(100000);
    }
    if (!$ready) {
        $err = is_file($errFile) ? (string) file_get_contents($errFile) : '';
        throw new RuntimeException('sftp server did not start listening: ' . $err);
    }
    usleep(150000);
    scheck(is_file($dataDir . DIRECTORY_SEPARATOR . 'sftp_host_key.pem'), 'RSA host key persisted under data dir');

    $connect = static function (string $user, string $pass, string $key = '') use ($port): SshClient {
        $ssh = new SshClient('127.0.0.1', $port, $user, $pass, $key, '');
        $ssh->connect();
        return $ssh;
    };

    // --- Authentication ---------------------------------------------------
    $badPassRejected = false;
    $badSsh = null;
    try {
        $badSsh = $connect('admin', 'wrong-password');
    } catch (Throwable) {
        $badPassRejected = true;
    } finally {
        if ($badSsh !== null) {
            $badSsh->close();
        }
    }
    scheck($badPassRejected, 'password auth rejects wrong password');

    $noFtpRejected = false;
    $noFtpSsh = null;
    try {
        $noFtpSsh = $connect('noftp', 'noftppass');
    } catch (Throwable) {
        $noFtpRejected = true;
    } finally {
        if ($noFtpSsh !== null) {
            $noFtpSsh->close();
        }
    }
    scheck($noFtpRejected, 'user without bit 10 is rejected');

    $ssh = null;
    try {
        $ssh = $connect('admin', 'admin123');
        $sftp = new SftpClient($ssh);
        $sftp->init();
        scheck(true, 'admin password auth + SFTP INIT/VERSION');

        // --- Paths / metadata --------------------------------------------
        scheck($sftp->realpath('/') === '/', 'realpath("/") = "/"');
        scheck($sftp->realpath('.') === '/', 'realpath(".") = "/"');
        scheck($sftp->realpath('/sub/../x') === '/x', 'realpath normalises ".."');

        $entries = $sftp->readDir('/');
        $names = array_column($entries, 'name');
        sort($names);
        scheck($names === ['big.bin', 'hello.txt', 'sub'], 'readDir("/") lists fixture entries', $names);
        $helloEntry = null;
        foreach ($entries as $e) {
            if ($e['name'] === 'hello.txt') {
                $helloEntry = $e;
            }
        }
        scheck($helloEntry !== null && str_starts_with($helloEntry['longname'], '-rw') && str_contains($helloEntry['longname'], 'hello.txt'), 'readDir longname uses ls -l format', $helloEntry['longname'] ?? null);

        $st = $sftp->stat('/hello.txt');
        scheck($st['size'] === strlen($helloContent) && ($st['permissions'] & 0170000) === 0100000, 'stat file size and permissions', $st);
        $dst = $sftp->stat('/sub');
        scheck(($dst['permissions'] & 0170000) === 0040000, 'stat directory permissions');
        scheck(sexpect_throw(fn () => $sftp->stat('/missing.txt'), 'NO_SUCH_FILE'), 'stat missing file returns NO_SUCH_FILE');

        // --- Read ---------------------------------------------------------
        $rh = $sftp->open('/hello.txt', SftpClient::OPEN_READ);
        $part = $sftp->read($rh, 0, 5);
        scheck($part === 'Hello', 'read file prefix', bin2hex($part));
        $tail = $sftp->read($rh, 6, 1000);
        scheck($tail === substr($helloContent, 6), 'read file from offset');
        $eof = $sftp->read($rh, strlen($helloContent) + 10, 10);
        scheck($eof === '', 'read past EOF returns empty');
        $sftp->close($rh);

        $bigH = $sftp->open('/big.bin', SftpClient::OPEN_READ);
        $bigRead = $sftp->read($bigH, 0, strlen($bigContent));
        $sftp->close($bigH);
        scheck(strlen($bigRead) === strlen($bigContent) && hash('sha256', $bigRead) === hash('sha256', $bigContent), 'read 70KB file across channel chunks', strlen($bigRead));

        $svfs = $sftp->statvfs('/');
        scheck(is_array($svfs) && $svfs['bsize'] === 4096 && $svfs['blocks'] > 0, 'statvfs@openssh.com extended request', $svfs);

        // --- Upload / write ------------------------------------------------
        $uploadData = "uploaded\x00binary\xffdata\n";
        $wh = $sftp->open('/uploaded.txt', SftpClient::OPEN_WRITE | SftpClient::OPEN_CREAT | SftpClient::OPEN_TRUNC);
        $sftp->write($wh, 0, $uploadData);
        $sftp->close($wh);
        scheck(is_file($fixtureDir . DIRECTORY_SEPARATOR . 'uploaded.txt') && file_get_contents($fixtureDir . DIRECTORY_SEPARATOR . 'uploaded.txt') === $uploadData, 'upload writes exact bytes to host file');

        // Overwrite existing with TRUNC.
        $wh = $sftp->open('/uploaded.txt', SftpClient::OPEN_WRITE | SftpClient::OPEN_CREAT | SftpClient::OPEN_TRUNC);
        $sftp->write($wh, 0, 'short');
        $sftp->close($wh);
        scheck(file_get_contents($fixtureDir . DIRECTORY_SEPARATOR . 'uploaded.txt') === 'short', 'TRUNC overwrite replaces content');

        // Append to existing file.
        $wh = $sftp->open('/uploaded.txt', SftpClient::OPEN_WRITE | SftpClient::OPEN_APPEND);
        $sftp->write($wh, 0, '+tail');
        $sftp->close($wh);
        scheck(file_get_contents($fixtureDir . DIRECTORY_SEPARATOR . 'uploaded.txt') === 'short+tail', 'APPEND preserves existing content and appends');

        // Sparse write at a large offset.
        $wh = $sftp->open('/sparse.bin', SftpClient::OPEN_WRITE | SftpClient::OPEN_CREAT | SftpClient::OPEN_TRUNC);
        $sftp->write($wh, 10000, 'TAIL');
        $sftp->close($wh);
        $sparseHost = $fixtureDir . DIRECTORY_SEPARATOR . 'sparse.bin';
        scheck(is_file($sparseHost) && filesize($sparseHost) === 10004 && substr((string) file_get_contents($sparseHost), 10000) === 'TAIL', 'WRITE at large offset creates sparse file');
        $sh = $sftp->open('/sparse.bin', SftpClient::OPEN_READ);
        $sparseRead = $sftp->read($sh, 10000, 4);
        $sftp->close($sh);
        scheck($sparseRead === 'TAIL', 'read back sparse region');

        // EXCL refuses existing file.
        scheck(sexpect_throw(fn () => $sftp->open('/uploaded.txt', SftpClient::OPEN_WRITE | SftpClient::OPEN_CREAT | SftpClient::OPEN_EXCL), 'sftp error'), 'OPEN with EXCL on existing file fails');

        // --- mkdir / rename / remove / rmdir ------------------------------
        $sftp->mkdir('/newdir');
        scheck(is_dir($fixtureDir . DIRECTORY_SEPARATOR . 'newdir') && $sftp->stat('/newdir')['permissions'] === (0040755 & 0xFFFFFFFF), 'mkdir creates directory and stat shows dir mode');

        $sftp->rename('/uploaded.txt', '/uploaded2.txt');
        scheck(!file_exists($fixtureDir . DIRECTORY_SEPARATOR . 'uploaded.txt') && is_file($fixtureDir . DIRECTORY_SEPARATOR . 'uploaded2.txt'), 'rename within same directory');

        $sftp->rename('/uploaded2.txt', '/newdir/moved.txt');
        scheck(!file_exists($fixtureDir . DIRECTORY_SEPARATOR . 'uploaded2.txt') && file_get_contents($fixtureDir . DIRECTORY_SEPARATOR . 'newdir' . DIRECTORY_SEPARATOR . 'moved.txt') === 'short+tail', 'rename across directories moves file');
        $dirNames = array_column($sftp->readDir('/newdir'), 'name');
        scheck($dirNames === ['moved.txt'], 'readDir reflects moved entry', $dirNames);

        $wh = $sftp->open('/newdir/keep.txt', SftpClient::OPEN_WRITE | SftpClient::OPEN_CREAT | SftpClient::OPEN_TRUNC);
        $sftp->write($wh, 0, 'keep');
        $sftp->close($wh);
        $sftp->remove('/newdir/moved.txt');
        scheck(!file_exists($fixtureDir . DIRECTORY_SEPARATOR . 'newdir' . DIRECTORY_SEPARATOR . 'moved.txt'), 'remove deletes file');
        scheck(sexpect_throw(fn () => $sftp->rmdir('/newdir'), 'sftp error'), 'rmdir on non-empty directory fails');
        $sftp->remove('/newdir/keep.txt');
        $sftp->rmdir('/newdir');
        scheck(!is_dir($fixtureDir . DIRECTORY_SEPARATOR . 'newdir'), 'rmdir removes empty directory');

        // --- Unsupported operations ----------------------------------------
        scheck(sexpect_throw(fn () => $sftp->readlink('/hello.txt'), 'FAILURE'), 'READLINK on a non-symlink returns FAILURE');
    } finally {
        if ($ssh !== null) {
            $ssh->close();
        }
    }

    // --- Read-only user with base_path "/sub" ------------------------------
    $ssh = null;
    try {
        $ssh = $connect('reader', 'readerpass');
        $rsftp = new SftpClient($ssh);
        $rsftp->init();
        scheck($rsftp->realpath('/') === '/', 'reader realpath("/") = "/"');
        $rnames = array_column($rsftp->readDir('/'), 'name');
        sort($rnames);
        scheck($rnames === ['inside.txt'], 'reader base_path maps "/" to /sub', $rnames);
        $rh = $rsftp->open('/inside.txt', SftpClient::OPEN_READ);
        $rcontent = $rsftp->read($rh, 0, 4096);
        $rsftp->close($rh);
        scheck($rcontent === $insideContent, 'reader can read file under base_path');
        scheck(sexpect_throw(fn () => $rsftp->open('/denied.txt', SftpClient::OPEN_WRITE | SftpClient::OPEN_CREAT | SftpClient::OPEN_TRUNC), 'PERMISSION_DENIED'), 'reader write open denied');
        scheck(!file_exists($fixtureDir . DIRECTORY_SEPARATOR . 'sub' . DIRECTORY_SEPARATOR . 'denied.txt'), 'reader denied write did not create host file');
        scheck(sexpect_throw(fn () => $rsftp->mkdir('/denied_dir'), 'PERMISSION_DENIED'), 'reader mkdir denied');
        scheck(sexpect_throw(fn () => $rsftp->remove('/inside.txt'), 'PERMISSION_DENIED'), 'reader remove denied');
        scheck(sexpect_throw(fn () => $rsftp->stat('/../hello.txt'), 'PERMISSION_DENIED'), 'reader cannot escape base_path with ".."');
    } finally {
        if ($ssh !== null) {
            $ssh->close();
        }
    }

    // --- Guest (enabled, password "guest") ---------------------------------
    $ssh = null;
    try {
        $ssh = $connect('guest', 'guest');
        $gsftp = new SftpClient($ssh);
        $gsftp->init();
        $gnames = array_column($gsftp->readDir('/'), 'name');
        scheck(in_array('hello.txt', $gnames, true), 'guest password auth can read root', $gnames);
    } finally {
        if ($ssh !== null) {
            $ssh->close();
        }
    }

    // --- Public key authentication ------------------------------------------
    $ssh = null;
    try {
        $ssh = $connect('keyuser', '', $clientPem);
        $ksftp = new SftpClient($ssh);
        $ksftp->init();
        scheck($ksftp->stat('/hello.txt')['size'] === strlen($helloContent), 'publickey auth (stored ssh-rsa key) + stat');
    } finally {
        if ($ssh !== null) {
            $ssh->close();
        }
    }
    $badKeyRejected = false;
    $badKeySsh = null;
    try {
        $badKeySsh = $connect('keyuser', '', $otherKey);
    } catch (Throwable) {
        $badKeyRejected = true;
    } finally {
        if ($badKeySsh !== null) {
            $badKeySsh->close();
        }
    }
    scheck($badKeyRejected, 'publickey auth rejects unknown key');
} catch (Throwable $e) {
    scheck(false, 'unexpected exception: ' . $e->getMessage(), $e->getTraceAsString());
} finally {
    if (is_resource($proc)) {
        @proc_terminate($proc);
        usleep(200000);
        @proc_close($proc);
    }
    // Give the child a moment to release files on Windows before cleanup.
    usleep(100000);
    $errText = '';
    if (isset($errFile) && is_file($errFile)) {
        $lines = file($errFile, FILE_IGNORE_NEW_LINES) ?: [];
        $errText = implode("\n", array_slice($lines, -10));
    }
    sremove_tree($root);
}

echo "\nResult: $passed passed, $failed failed\n";
if ($failed > 0 && $errText !== '') {
    echo "--- server stderr (tail) ---\n$errText\n";
}
$exitCode = $failed > 0 ? 1 : 0;
exit($exitCode);
