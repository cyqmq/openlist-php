<?php

declare(strict_types=1);

/**
 * Self-contained smoke test for extended SFTP server capabilities:
 * READLINK / SYMLINK (with permission and root-escape checks), SETSTAT /
 * FSETSTAT (chmod, truncate, utimes, unsupported uid/gid), extra error codes
 * and the posix-rename extension.
 *
 * Usage: php tests/sftp_protocol_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Driver\SshClient;

$passed = 0;
$failed = 0;

function pcheck(bool $cond, string $label, mixed $debug = null): void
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

function premoveTree(string $dir): void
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
        if (is_link($p)) {
            @unlink($p);
            if (is_link($p) || file_exists($p)) {
                @rmdir($p);
            }
            continue;
        }
        if (is_dir($p)) {
            premoveTree($p);
        } else {
            @unlink($p);
        }
    }
    @rmdir($dir);
}

function pfreePort(): int
{
    $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($probe === false) {
        throw new RuntimeException('failed to allocate free port');
    }
    $name = (string) stream_socket_get_name($probe, false);
    fclose($probe);
    return (int) substr($name, strrpos($name, ':') + 1);
}

/**
 * Minimal raw SFTP v3 client (so tests can drive new packet types without
 * extending the production SftpClient).
 */
final class RawSftp
{
    private SshClient $ssh;
    private string $buf = '';
    private int $reqId = 0;

    public const OPEN_READ = 0x1;
    public const OPEN_WRITE = 0x2;
    public const OPEN_CREAT = 0x8;
    public const OPEN_TRUNC = 0x10;

    public function __construct(SshClient $ssh)
    {
        $this->ssh = $ssh;
    }

    private static function str(string $s): string
    {
        return pack('N', strlen($s)) . $s;
    }

    private static function readStr(string $data, int &$off): string
    {
        if ($off + 4 > strlen($data)) {
            throw new RuntimeException('truncated string');
        }
        $len = unpack('N', substr($data, $off, 4))[1];
        $off += 4;
        if ($off + $len > strlen($data)) {
            throw new RuntimeException('truncated string data');
        }
        $s = substr($data, $off, $len);
        $off += $len;
        return $s;
    }

    private function readRawPacket(): string
    {
        while (strlen($this->buf) < 4) {
            $chunk = $this->ssh->channelRead();
            if ($chunk === '') {
                throw new RuntimeException('channel closed');
            }
            $this->buf .= $chunk;
        }
        $len = unpack('N', substr($this->buf, 0, 4))[1];
        while (strlen($this->buf) < 4 + $len) {
            $chunk = $this->ssh->channelRead();
            if ($chunk === '') {
                throw new RuntimeException('channel closed');
            }
            $this->buf .= $chunk;
        }
        $packet = substr($this->buf, 4, $len);
        $this->buf = substr($this->buf, 4 + $len);
        return $packet;
    }

    public function init(): int
    {
        $packet = chr(1) . pack('N', 3);
        $this->ssh->channelSend(pack('N', strlen($packet)) . $packet);
        $resp = $this->readRawPacket();
        if (ord($resp[0]) !== 2) {
            throw new RuntimeException('expected VERSION');
        }
        return (int) unpack('N', substr($resp, 1, 4))[1];
    }

    /** @return array{0:int,1:string} response type and payload after request id */
    private function request(int $type, string $data): array
    {
        $id = ++$this->reqId;
        $packet = chr($type) . pack('N', $id) . $data;
        $this->ssh->channelSend(pack('N', strlen($packet)) . $packet);
        while (true) {
            $resp = $this->readRawPacket();
            $rType = ord($resp[0]);
            $rId = unpack('N', substr($resp, 1, 4))[1];
            if ($rId === $id) {
                return [$rType, substr($resp, 5)];
            }
        }
    }

    public static function statusName(int $code): string
    {
        return [
            0 => 'OK', 1 => 'EOF', 2 => 'NO_SUCH_FILE', 3 => 'PERMISSION_DENIED', 4 => 'FAILURE',
            5 => 'BAD_MESSAGE', 6 => 'NO_CONNECTION', 7 => 'CONNECTION_LOST', 8 => 'OP_UNSUPPORTED',
        ][$code] ?? ('STATUS_' . $code);
    }

    private static function statusError(string $payload): RuntimeException
    {
        $code = strlen($payload) >= 4 ? unpack('N', substr($payload, 0, 4))[1] : 0;
        $off = 4;
        $msg = '';
        if ($off < strlen($payload)) {
            try {
                $msg = self::readStr($payload, $off);
            } catch (Throwable) {
            }
        }
        return new RuntimeException('sftp error: ' . self::statusName((int) $code) . ($msg !== '' ? ' (' . $msg . ')' : ''));
    }

    private function expectStatus(array $resp): void
    {
        if ($resp[0] === 101) {
            $code = strlen($resp[1]) >= 4 ? unpack('N', substr($resp[1], 0, 4))[1] : 0;
            if ($code === 0) {
                return;
            }
            throw self::statusError($resp[1]);
        }
        throw new RuntimeException('unexpected response type ' . $resp[0]);
    }

    /** @return array<string,int> */
    public static function parseAttrs(string $data, int &$off): array
    {
        $attrs = ['flags' => 0, 'size' => 0, 'uid' => 0, 'gid' => 0, 'permissions' => 0, 'atime' => 0, 'mtime' => 0];
        $flags = unpack('N', substr($data, $off, 4))[1];
        $off += 4;
        $attrs['flags'] = $flags;
        if ($flags & 0x1) {
            $attrs['size'] = (int) (unpack('P', substr($data, $off, 8))[1] ?? 0);
            $off += 8;
        }
        if ($flags & 0x2) {
            $attrs['uid'] = unpack('N', substr($data, $off, 4))[1];
            $attrs['gid'] = unpack('N', substr($data, $off + 4, 4))[1];
            $off += 8;
        }
        if ($flags & 0x4) {
            $attrs['permissions'] = unpack('N', substr($data, $off, 4))[1];
            $off += 4;
        }
        if ($flags & 0x8) {
            $attrs['atime'] = unpack('N', substr($data, $off, 4))[1];
            $attrs['mtime'] = unpack('N', substr($data, $off + 4, 4))[1];
            $off += 8;
        }
        return $attrs;
    }

    /** @return array<string,int> */
    public function stat(string $path, bool $lstat = false): array
    {
        [$t, $p] = $this->request($lstat ? 7 : 17, self::str($path));
        if ($t !== 105) {
            throw $t === 101 ? self::statusError($p) : new RuntimeException('unexpected stat response');
        }
        $off = 0;
        return self::parseAttrs($p, $off);
    }

    public function readlink(string $path): string
    {
        [$t, $p] = $this->request(19, self::str($path));
        if ($t !== 104) {
            throw $t === 101 ? self::statusError($p) : new RuntimeException('unexpected readlink response');
        }
        $count = unpack('N', substr($p, 0, 4))[1];
        if ($count < 1) {
            throw new RuntimeException('empty readlink name response');
        }
        $off = 4;
        return self::readStr($p, $off);
    }

    public function symlink(string $target, string $linkPath): void
    {
        $this->expectStatus($this->request(20, self::str($target) . self::str($linkPath)));
    }

    public static function attrsPayload(?int $size = null, ?int $perms = null, ?int $atime = null, ?int $mtime = null, bool $uidgid = false): string
    {
        $flags = 0;
        $out = '';
        if ($size !== null) {
            $flags |= 0x1;
            $out .= pack('P', $size);
        }
        if ($uidgid) {
            $flags |= 0x2;
            $out .= pack('N', 1000) . pack('N', 1000);
        }
        if ($perms !== null) {
            $flags |= 0x4;
            $out .= pack('N', $perms);
        }
        if ($atime !== null || $mtime !== null) {
            $flags |= 0x8;
            $out .= pack('N', $atime ?? $mtime ?? 0) . pack('N', $mtime ?? $atime ?? 0);
        }
        return pack('N', $flags) . $out;
    }

    public function setstat(string $path, string $attrsPayload): void
    {
        $this->expectStatus($this->request(9, self::str($path) . $attrsPayload));
    }

    public function fsetstat(string $handle, string $attrsPayload): void
    {
        $this->expectStatus($this->request(10, self::str($handle) . $attrsPayload));
    }

    public function mkdir(string $path): void
    {
        $this->expectStatus($this->request(14, self::str($path) . pack('N', 0)));
    }

    public function rmdir(string $path): void
    {
        $this->expectStatus($this->request(15, self::str($path)));
    }

    public function remove(string $path): void
    {
        $this->expectStatus($this->request(13, self::str($path)));
    }

    public function rename(string $old, string $new): void
    {
        $this->expectStatus($this->request(18, self::str($old) . self::str($new)));
    }

    public function open(string $path, int $pflags): string
    {
        [$t, $p] = $this->request(3, self::str($path) . pack('V', $pflags) . pack('V', 0));
        if ($t !== 102) {
            throw $t === 101 ? self::statusError($p) : new RuntimeException('unexpected open response');
        }
        $off = 0;
        return self::readStr($p, $off);
    }

    public function write(string $handle, int $offset, string $data): void
    {
        $this->expectStatus($this->request(6, self::str($handle) . pack('P', $offset) . self::str($data)));
    }

    public function close(string $handle): void
    {
        $this->expectStatus($this->request(4, self::str($handle)));
    }

    /** @return array{0:int,1:string} */
    public function extended(string $name, string $extra = ''): array
    {
        return $this->request(200, self::str($name) . $extra);
    }
}

$root = dirname(__DIR__);
$baseTmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist_sftp_proto_' . getmypid() . '_' . bin2hex(random_bytes(4));
$dataDir = $baseTmp . DIRECTORY_SEPARATOR . 'data';
$fixture = $baseTmp . DIRECTORY_SEPARATOR . 'storage';
@mkdir($dataDir, 0777, true);
@mkdir($fixture . DIRECTORY_SEPARATOR . 'sub', 0777, true);

$helloContent = "Hello SFTP protocol!\nsecond line\n";
file_put_contents($fixture . DIRECTORY_SEPARATOR . 'hello.txt', $helloContent);
file_put_contents($fixture . DIRECTORY_SEPARATOR . 'sub' . DIRECTORY_SEPARATOR . 'inside.txt', "inside\n");
file_put_contents($fixture . DIRECTORY_SEPARATOR . 'trunc.txt', 'abcdefghij');
file_put_contents($fixture . DIRECTORY_SEPARATOR . 'other.txt', 'other');

$proc = null;
$outFile = $baseTmp . DIRECTORY_SEPARATOR . 'server.out';
$errFile = $baseTmp . DIRECTORY_SEPARATOR . 'server.err';
$cleaned = false;

function pcleanup(): void
{
    global $proc, $baseTmp, $cleaned;
    if ($cleaned) {
        return;
    }
    $cleaned = true;
    if (is_resource($proc)) {
        @proc_terminate($proc);
        usleep(200000);
        @proc_close($proc);
        $proc = null;
    }
    unset($GLOBALS['app'], $GLOBALS['ssh']);
    if (function_exists('gc_collect_cycles')) {
        gc_collect_cycles();
    }
    usleep(100000);
    for ($i = 0; $i < 30; $i++) {
        premoveTree($baseTmp);
        if (!file_exists($baseTmp)) {
            break;
        }
        usleep(100000);
    }
}
register_shutdown_function('pcleanup');

function pconnect(int $port, string $user, string $pass): array
{
    $ssh = new SshClient('127.0.0.1', $port, $user, $pass, '', '');
    $ssh->connect();
    $sftp = new RawSftp($ssh);
    $sftp->init();
    return [$ssh, $sftp];
}

function perrorCode(callable $fn): string
{
    try {
        $fn();
        return '';
    } catch (Throwable $e) {
        return $e->getMessage();
    }
}

try {
    putenv('OPENLIST_DATA=' . $dataDir);
    $_ENV['OPENLIST_DATA'] = $dataDir;
    $_SERVER['OPENLIST_DATA'] = $dataDir;
    putenv('OPENLIST_ADMIN_PASSWORD=admin123');
    $_ENV['OPENLIST_ADMIN_PASSWORD'] = 'admin123';

    $app = App::boot($root);
    $admin = $app->store->userByName('admin');
    if ($admin === null) {
        throw new RuntimeException('admin not seeded');
    }
    $admin['permission'] = (1 << 10) | (1 << 11);
    $app->store->updateUser($admin);

    $reader = [
        'username' => 'reader',
        'base_path' => '/',
        'role' => Users::ROLE_GENERAL,
        'disabled' => false,
        'permission' => 1 << 10,
        'otp_secret' => '',
        'sso_id' => '',
        'authn' => '[]',
        'allow_ldap' => true,
    ];
    Users::setPassword($reader, 'readerpass');
    $app->store->createUser($reader);

    $app->store->createStorage([
        'mount_path' => '/',
        'order' => 0,
        'driver' => 'Local',
        'status' => 'work',
        'addition' => json_encode([
            'root_folder_path' => str_replace('\\', '/', $fixture),
            'show_hidden' => true,
            'mkdir_perm' => '777',
            'recycle_bin_path' => 'delete permanently',
        ]),
        'modified' => date('c'),
        'disabled' => false,
    ]);

    $port = pfreePort();
    $cmd = [PHP_BINARY];
    $ini = php_ini_loaded_file();
    if ($ini !== false && $ini !== '') {
        $cmd[] = '-c';
        $cmd[] = $ini;
    }
    $cmd[] = $root . '/bin/sftp_server.php';
    $cmd[] = '--data=' . $dataDir;
    $cmd[] = '--listen=127.0.0.1:' . $port;
    $proc = proc_open($cmd, [
        0 => ['pipe', 'r'],
        1 => ['file', $outFile, 'a'],
        2 => ['file', $errFile, 'a'],
    ], $pipes, $root);
    if (!is_resource($proc)) {
        throw new RuntimeException('failed to spawn sftp server');
    }
    fclose($pipes[0]);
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
        throw new RuntimeException('sftp server did not start: ' . @file_get_contents($errFile));
    }
    usleep(150000);
    pcheck($ready, 'SFTP server spawned');

    echo "== Admin: symlink / readlink ==\n";
    [$ssh, $sftp] = pconnect($port, 'admin', 'admin123');
    try {
        $sftp->symlink('/hello.txt', '/link.txt');
        pcheck(is_link($fixture . DIRECTORY_SEPARATOR . 'link.txt'), 'SYMLINK creates host symlink within storage');
        $rl = $sftp->readlink('/link.txt');
        pcheck($rl === '/hello.txt', 'READLINK returns canonical virtual target', $rl);
        $lstat = $sftp->stat('/link.txt', true);
        pcheck(($lstat['permissions'] & 0170000) === 0120000, 'LSTAT reports symlink mode', sprintf('%o', $lstat['permissions']));
        $stat = $sftp->stat('/link.txt');
        pcheck(($stat['permissions'] & 0170000) === 0100000 && $stat['size'] === strlen($helloContent), 'STAT follows symlink to target file', $stat);

        $sftp->symlink('../hello.txt', '/sub/rel-link.txt');
        $rel = $sftp->readlink('/sub/rel-link.txt');
        pcheck($rel === '/hello.txt', 'READLINK resolves relative symlink target within root', $rel);

        $sftp->symlink('sub', '/dirlink');
        $dirLink = $sftp->stat('/dirlink', true);
        pcheck(($dirLink['permissions'] & 0170000) === 0120000, 'LSTAT reports directory symlink', sprintf('%o', $dirLink['permissions']));
        pcheck($sftp->readlink('/dirlink') === '/sub', 'READLINK on directory symlink returns target', $sftp->readlink('/dirlink'));

        $errNonLink = perrorCode(fn () => $sftp->readlink('/hello.txt'));
        pcheck(str_contains($errNonLink, 'FAILURE'), 'READLINK on non-symlink returns FAILURE', $errNonLink);
        $errMissing = perrorCode(fn () => $sftp->readlink('/missing-link'));
        pcheck(str_contains($errMissing, 'NO_SUCH_FILE'), 'READLINK missing path returns NO_SUCH_FILE', $errMissing);

        $errExists = perrorCode(fn () => $sftp->symlink('/hello.txt', '/hello.txt'));
        pcheck(str_contains($errExists, 'FAILURE'), 'SYMLINK over existing file returns FAILURE', $errExists);

        $errEsc1 = perrorCode(fn () => $sftp->symlink('../outside', '/escape1'));
        $errEsc2 = perrorCode(fn () => $sftp->symlink('../../outside', '/sub/escape2'));
        $errEsc3 = perrorCode(fn () => $sftp->symlink('/../outside', '/escape3'));
        pcheck(
            str_contains($errEsc1, 'PERMISSION_DENIED') && str_contains($errEsc2, 'PERMISSION_DENIED') && str_contains($errEsc3, 'PERMISSION_DENIED'),
            'SYMLINK rejects targets escaping the virtual root',
            [$errEsc1, $errEsc2, $errEsc3]
        );
        pcheck(!file_exists($fixture . '/escape1') && !is_link($fixture . '/escape1') && !file_exists($fixture . '/sub/escape2'), 'no escaping link created on host');

        echo "== Admin: SETSTAT chmod / truncate / utimes ==\n";
        $sftp->setstat('/hello.txt', RawSftp::attrsPayload(null, 0600));
        $stMode = $sftp->stat('/hello.txt');
        pcheck(($stMode['permissions'] & 07777) === 0600, 'SETSTAT chmod updates reported permissions', sprintf('%o', $stMode['permissions']));
        $sftp->setstat('/hello.txt', RawSftp::attrsPayload(null, 0644));

        $sftp->setstat('/sub', RawSftp::attrsPayload(null, 0700));
        $dirMode = $sftp->stat('/sub');
        pcheck(($dirMode['permissions'] & 07777) === 0700, 'SETSTAT chmod works on a directory', sprintf('%o', $dirMode['permissions']));
        $sftp->setstat('/sub', RawSftp::attrsPayload(null, 0755));

        $sftp->setstat('/trunc.txt', RawSftp::attrsPayload(4));
        clearstatcache();
        pcheck(
            $sftp->stat('/trunc.txt')['size'] === 4 && @file_get_contents($fixture . '/trunc.txt') === 'abcd',
            'SETSTAT size truncates file content',
            ['host' => @file_get_contents($fixture . '/trunc.txt'), 'stat' => $sftp->stat('/trunc.txt')]
        );
        $sftp->setstat('/trunc.txt', RawSftp::attrsPayload(8));
        clearstatcache();
        pcheck(filesize($fixture . '/trunc.txt') === 8 && $sftp->stat('/trunc.txt')['size'] === 8, 'SETSTAT size can extend a file', filesize($fixture . '/trunc.txt'));

        $sftp->setstat('/trunc.txt', RawSftp::attrsPayload(null, null, 1600000000, 1600000100));
        $stTime = $sftp->stat('/trunc.txt');
        clearstatcache();
        pcheck(
            $stTime['mtime'] === 1600000100 && @filemtime($fixture . '/trunc.txt') === 1600000100,
            'SETSTAT utimes sets mtime',
            ['stat' => $stTime['mtime'], 'host' => @filemtime($fixture . '/trunc.txt')]
        );

        $errUid = perrorCode(fn () => $sftp->setstat('/other.txt', RawSftp::attrsPayload(null, null, null, null, true)));
        pcheck(str_contains($errUid, 'OP_UNSUPPORTED'), 'SETSTAT uid/gid returns OP_UNSUPPORTED', $errUid);
        $errSetMissing = perrorCode(fn () => $sftp->setstat('/no-such-file', RawSftp::attrsPayload(null, 0600)));
        pcheck(str_contains($errSetMissing, 'NO_SUCH_FILE'), 'SETSTAT missing path returns NO_SUCH_FILE', $errSetMissing);
        $errSetDirSize = perrorCode(fn () => $sftp->setstat('/sub', RawSftp::attrsPayload(0)));
        pcheck(str_contains($errSetDirSize, 'FAILURE'), 'SETSTAT size on directory returns FAILURE', $errSetDirSize);

        echo "== Admin: FSETSTAT on write handle ==\n";
        $fh = $sftp->open('/fset.bin', RawSftp::OPEN_WRITE | RawSftp::OPEN_CREAT | RawSftp::OPEN_TRUNC);
        $sftp->write($fh, 0, 'abcdef');
        $sftp->fsetstat($fh, RawSftp::attrsPayload(null, 0640, null, 1600000200));
        // FSETSTAT with SIZE truncates the pending upload.
        $sftp->fsetstat($fh, RawSftp::attrsPayload(3));
        $sftp->close($fh);
        clearstatcache();
        $fsetStat = $sftp->stat('/fset.bin');
        pcheck(
            @file_get_contents($fixture . '/fset.bin') === 'abc'
                && (int) @filemtime($fixture . '/fset.bin') === 1600000200
                && $fsetStat['size'] === 3
                && ($fsetStat['permissions'] & 07777) === 0640,
            'FSETSTAT truncates pending upload, applies mtime/permissions on close',
            ['host' => @file_get_contents($fixture . '/fset.bin'), 'mtime' => @filemtime($fixture . '/fset.bin'), 'stat' => $fsetStat]
        );

        echo "== Admin: extended posix-rename / unknown extension ==\n";
        $sftp->rename('/other.txt', '/other-renamed.txt');
        pcheck(is_file($fixture . '/other-renamed.txt') && !file_exists($fixture . '/other.txt'), 'regular RENAME still works');
        $extra = pack('N', strlen('/other-renamed.txt')) . '/other-renamed.txt'
            . pack('N', strlen('/other-posix.txt')) . '/other-posix.txt';
        [$et, $ep] = $sftp->extended('posix-rename@openssh.com', $extra);
        $extOk = $et === 101 && unpack('N', substr($ep, 0, 4))[1] === 0;
        pcheck($extOk && is_file($fixture . '/other-posix.txt') && !file_exists($fixture . '/other-renamed.txt'), 'posix-rename@openssh.com extended request works', ['type' => $et, 'payload' => bin2hex(substr($ep, 0, 12))]);
        [$ut, $up] = $sftp->extended('no-such-ext@example.com');
        $unknownCode = $ut === 101 ? unpack('N', substr($up, 0, 4))[1] : -1;
        pcheck($unknownCode === 8, 'unknown SFTP extension returns OP_UNSUPPORTED', ['type' => $ut, 'code' => $unknownCode]);
    } finally {
        $ssh->close();
    }

    echo "== Read-only user restrictions ==\n";
    [$ssh, $rsftp] = pconnect($port, 'reader', 'readerpass');
    try {
        $errLink = perrorCode(fn () => $rsftp->symlink('/hello.txt', '/rlink.txt'));
        pcheck(str_contains($errLink, 'PERMISSION_DENIED'), 'read-only user SYMLINK denied', $errLink);
        pcheck(!file_exists($fixture . '/rlink.txt') && !is_link($fixture . '/rlink.txt'), 'read-only user symlink not created');
        $errSet = perrorCode(fn () => $rsftp->setstat('/hello.txt', RawSftp::attrsPayload(null, 0600)));
        pcheck(str_contains($errSet, 'PERMISSION_DENIED'), 'read-only user SETSTAT denied', $errSet);
        $errFset = perrorCode(function () use ($rsftp): void {
            $h = $rsftp->open('/hello.txt', RawSftp::OPEN_READ);
            try {
                $rsftp->fsetstat($h, RawSftp::attrsPayload(null, 0600));
            } finally {
                try {
                    $rsftp->close($h);
                } catch (Throwable) {
                }
            }
        });
        pcheck(str_contains($errFset, 'PERMISSION_DENIED'), 'read-only user FSETSTAT denied', $errFset);
        $errTraverse = perrorCode(fn () => $rsftp->stat('/../hello.txt'));
        pcheck(str_contains($errTraverse, 'PERMISSION_DENIED'), 'path traversal still rejected with PERMISSION_DENIED', $errTraverse);
        $sftpReaderLink = $rsftp->readlink('/link.txt');
        pcheck($sftpReaderLink === '/hello.txt', 'read-only user can READLINK', $sftpReaderLink);
    } finally {
        $ssh->close();
    }
} catch (Throwable $e) {
    pcheck(false, 'unexpected exception: ' . $e->getMessage(), $e->getFile() . ':' . $e->getLine());
} finally {
    pcleanup();
}

echo "\nResult: $passed passed, $failed failed\n";
if ($failed > 0) {
    if (is_file($errFile)) {
        $lines = file($errFile, FILE_IGNORE_NEW_LINES) ?: [];
        echo "--- server stderr (tail) ---\n" . implode("\n", array_slice($lines, -10)) . "\n";
    }
    exit(1);
}
exit(0);
