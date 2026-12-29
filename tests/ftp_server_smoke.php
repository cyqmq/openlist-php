<?php

declare(strict_types=1);

/**
 * Self-contained smoke test for the standalone FTP server (bin/ftp_server.php).
 *
 * Creates a temporary data directory, seeds the admin account, a Local storage
 * backed by a fixture folder, an FTP read-only user (bit 10 only) and a user
 * without FTP permission, then spawns the server on a free loopback port and
 * drives it with a tiny raw-socket FTP client.
 *
 * Usage: php tests/ftp_server_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\App;
use OpenList\Auth\Users;
use OpenList\Support\Util;

$root = dirname(__DIR__);
$passed = 0;
$failed = 0;

function fcheck(bool $cond, string $label, mixed $debug = null): void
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

function frrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? frrmdir($p) : @unlink($p);
    }
    @rmdir($dir);
}

// ---------------------------------------------------------------------
// Tiny raw-socket FTP client helpers
// ---------------------------------------------------------------------

/** @return resource */
function fconnect(int $port)
{
    $c = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 5);
    if ($c === false) {
        throw new RuntimeException('connect failed: ' . $errstr);
    }
    stream_set_timeout($c, 15);
    return $c;
}

function freadReply($conn): array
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
            // Inside a multiline reply: wait for "<code><space>...".
            if (preg_match('/^(\d{3}) /', $line, $m) && (int) $m[1] === $code) {
                $multiline = false;
                break;
            }
        }
    }
    return ['code' => $code, 'lines' => $lines, 'text' => implode("\n", $lines)];
}

function fcmd($conn, string $cmd): array
{
    @fwrite($conn, $cmd . "\r\n");
    return freadReply($conn);
}

function fmsg(array $reply): string
{
    return trim(substr((string) ($reply['lines'][0] ?? ''), 4));
}

function flogin($conn, string $user, string $pass): array
{
    $r1 = fcmd($conn, 'USER ' . $user);
    if ($r1['code'] !== 331) {
        return ['ok' => false, 'stage' => 'USER', 'reply' => $r1];
    }
    $r2 = fcmd($conn, 'PASS ' . $pass);
    return ['ok' => $r2['code'] === 230, 'stage' => 'PASS', 'reply' => $r2];
}

/** Open a passive data connection using PASV. */
function fpasv($conn): array
{
    $r = fcmd($conn, 'PASV');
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
    return ['ok' => true, 'reply' => $r, 'data' => $d, 'host' => $host, 'port' => $port];
}

/** Open an extended passive data connection using EPSV. */
function fepsv($conn): array
{
    $r = fcmd($conn, 'EPSV');
    if ($r['code'] !== 229 || !preg_match('/\|\|\|(\d+)\|/', $r['text'], $m)) {
        return ['ok' => false, 'reply' => $r, 'data' => null];
    }
    $port = (int) $m[1];
    $d = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 5);
    if ($d === false) {
        return ['ok' => false, 'reply' => $r, 'data' => null];
    }
    stream_set_timeout($d, 15);
    return ['ok' => true, 'reply' => $r, 'data' => $d, 'port' => $port];
}

function freadAllData($data): string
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

/** Run a data-producing command (LIST/NLST/MLSD/RETR) over PASV or EPSV. */
function ftransfer($conn, string $cmd, string $mode = 'pasv'): array
{
    $p = $mode === 'epsv' ? fepsv($conn) : fpasv($conn);
    if (!$p['ok']) {
        return ['ok' => false, 'reply150' => $p['reply'], 'reply226' => null, 'data' => '', 'pasv' => $p['reply']];
    }
    @fwrite($conn, $cmd . "\r\n");
    $r150 = freadReply($conn);
    $data = '';
    if ($r150['code'] === 150 || $r150['code'] === 125) {
        $data = freadAllData($p['data']);
    }
    @fclose($p['data']);
    $r226 = freadReply($conn);
    return [
        'ok' => in_array($r150['code'], [125, 150], true) && $r226['code'] === 226,
        'reply150' => $r150,
        'reply226' => $r226,
        'data' => $data,
        'pasv' => $p['reply'],
    ];
}

/** Run a data-consuming command (STOR/APPE) over PASV. */
function fsend($conn, string $cmd, string $bytes): array
{
    $p = fpasv($conn);
    if (!$p['ok']) {
        return ['ok' => false, 'reply150' => $p['reply'], 'reply226' => null];
    }
    @fwrite($conn, $cmd . "\r\n");
    $r150 = freadReply($conn);
    if (!in_array($r150['code'], [125, 150], true)) {
        @fclose($p['data']);
        return ['ok' => false, 'reply150' => $r150, 'reply226' => null];
    }
    $d = $p['data'];
    $len = strlen($bytes);
    $off = 0;
    while ($off < $len) {
        $w = @fwrite($d, substr($bytes, $off, 4096));
        if ($w === false || $w === 0) {
            break;
        }
        $off += $w;
    }
    @fclose($d);
    $r226 = freadReply($conn);
    return ['ok' => $r226['code'] === 226, 'reply150' => $r150, 'reply226' => $r226];
}

// ---------------------------------------------------------------------
// Fixture / App boot / process management
// ---------------------------------------------------------------------

$baseTmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-ftp-smoke-' . bin2hex(random_bytes(4));
$dataDir = $baseTmp . DIRECTORY_SEPARATOR . 'data';
$fixture = $baseTmp . DIRECTORY_SEPARATOR . 'fixture';
$logFile = $baseTmp . DIRECTORY_SEPARATOR . 'ftp-server.log';
$proc = null;
$port = 0;
$cleaned = false;

function fcleanup(): void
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
    // Release this process's own PDO/App handles so SQLite's data.db file is
    // not locked while cleaning up (required on Windows).
    unset(
        $GLOBALS['app'],
        $GLOBALS['makeUser'],
        $GLOBALS['admin'],
        $GLOBALS['adminCheck'],
        $GLOBALS['storageId']
    );
    if (function_exists('gc_collect_cycles')) {
        gc_collect_cycles();
    }
    // On Windows the terminated child can take a moment to release its
    // SQLite database handle, so retry removal briefly before giving up.
    for ($i = 0; $i < 30; $i++) {
        frrmdir($baseTmp);
        if (!file_exists($baseTmp)) {
            break;
        }
        usleep(100000);
    }
}
register_shutdown_function('fcleanup');

@mkdir($dataDir, 0777, true);
@mkdir($fixture . '/sub', 0777, true);
$helloContent = "Hello from OpenList FTP!\r\nbinary:\x00\x01\x02\xff\xfe end\r\n";
file_put_contents($fixture . '/hello.txt', $helloContent);
file_put_contents($fixture . '/sub/nested.txt', "nested content\n");

putenv('OPENLIST_DATA=' . $dataDir);
$_ENV['OPENLIST_DATA'] = $dataDir;
$_SERVER['OPENLIST_DATA'] = $dataDir;
putenv('OPENLIST_ADMIN_PASSWORD=admin-ftp-pass');
$_ENV['OPENLIST_ADMIN_PASSWORD'] = 'admin-ftp-pass';

echo "== Boot App and seed users/storage ==\n";
$app = App::boot($root);

$admin = $app->store->userByRole(Users::ROLE_ADMIN);
fcheck($admin !== null, 'admin user seeded');
if ($admin === null) {
    fcleanup();
    exit(1);
}
$admin['permission'] = ((int) $admin['permission']) | (1 << 10) | (1 << 11);
$admin['base_path'] = '/ftpdata';
$app->store->updateUser($admin);
$adminCheck = $app->store->userByName('admin');
fcheck($adminCheck !== null && Users::can($adminCheck, 10) && Users::can($adminCheck, 11), 'admin granted permission bits 10|11');

$storageId = $app->store->createStorage([
    'mount_path' => '/ftpdata',
    'order' => 0,
    'driver' => 'Local',
    'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]),
    'modified' => Util::dbTime(time()),
    'disabled' => false,
]);
fcheck($storageId > 0, 'Local storage /ftpdata created');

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
$makeUser('noftp', 'noftp-pass', Users::ADMIN_DEFAULT_PERMISSION);
fcheck($app->store->userByName('reader') !== null && $app->store->userByName('noftp') !== null, 'reader and noftp users created');

// Pick a free loopback port for the FTP server.
$probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($probe === false) {
    echo "failed to allocate free port: $errstr\n";
    fcleanup();
    exit(1);
}
$pn = (string) stream_socket_get_name($probe, false);
$port = (int) substr($pn, strrpos($pn, ':') + 1);
fclose($probe);

$cmd = [PHP_BINARY, $root . '/bin/ftp_server.php', '--data=' . $dataDir, '--listen=127.0.0.1:' . $port];
$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['file', $logFile, 'a'],
    2 => ['file', $logFile, 'a'],
];
$proc = proc_open($cmd, $descriptors, $pipes, $root, null, ['bypass_shell' => true]);
if (!is_resource($proc)) {
    echo "failed to spawn FTP server\n";
    fcleanup();
    exit(1);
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
    echo "FTP server did not become ready on port $port\n";
    echo @file_get_contents($logFile) . "\n";
    fcleanup();
    exit(1);
}
fcheck($ready, 'FTP server spawned and accepts connections');

// ---------------------------------------------------------------------
// Protocol tests
// ---------------------------------------------------------------------

try {
    echo "== Banner / pre-login ==\n";
    $c = fconnect($port);
    $banner = freadReply($c);
    fcheck($banner['code'] === 220 && str_contains($banner['text'], 'OpenList FTP Endpoint'), '220 banner mentions OpenList FTP Endpoint', $banner);
    $feat = fcmd($c, 'FEAT');
    fcheck($feat['code'] === 211 && str_contains($feat['text'], 'UTF8') && str_contains($feat['text'], 'EPSV') && str_contains($feat['text'], 'MLSD') && str_contains($feat['text'], 'SIZE'), 'FEAT lists UTF8/EPSV/MLSD/SIZE', $feat);
    $syst = fcmd($c, 'SYST');
    fcheck($syst['code'] === 215 && str_contains($syst['text'], 'UNIX'), 'SYST returns 215 UNIX Type: L8', $syst);
    $prePwd = fcmd($c, 'PWD');
    fcheck($prePwd['code'] === 530, 'PWD before login rejected with 530', $prePwd);
    $preList = fcmd($c, 'LIST');
    fcheck($preList['code'] === 530, 'LIST before login rejected with 530', $preList);

    echo "== Authentication ==\n";
    $wrong = flogin($c, 'admin', 'definitely-wrong');
    fcheck(!$wrong['ok'] && $wrong['reply']['code'] === 530, 'wrong admin password rejected with 530', $wrong);
    $noftp = flogin($c, 'noftp', 'noftp-pass');
    fcheck(!$noftp['ok'] && $noftp['reply']['code'] === 530, 'user without FTP permission bit rejected with 530', $noftp);
    $anon = flogin($c, 'anonymous', 'anon@example.com');
    fcheck(!$anon['ok'] && $anon['reply']['code'] === 530, 'anonymous rejected while guest is disabled/no-FTP-perm', $anon);
    $missing = flogin($c, 'does-not-exist', 'whatever');
    fcheck(!$missing['ok'] && $missing['reply']['code'] === 530, 'unknown user rejected with 530', $missing);
    $login = flogin($c, 'admin', 'admin-ftp-pass');
    fcheck($login['ok'], 'admin login succeeds with 230', $login);
    if (!$login['ok']) {
        throw new RuntimeException('admin login failed; aborting remaining tests');
    }
    $opts = fcmd($c, 'OPTS UTF8 ON');
    fcheck($opts['code'] === 200, 'OPTS UTF8 ON returns 200', $opts);
    $typeI = fcmd($c, 'TYPE I');
    $typeA = fcmd($c, 'TYPE A');
    $typeI2 = fcmd($c, 'TYPE I');
    fcheck($typeI['code'] === 200 && $typeA['code'] === 200 && $typeI2['code'] === 200, 'TYPE accepts binary and ascii', [$typeI, $typeA, $typeI2]);

    echo "== Navigation ==\n";
    $pwd = fcmd($c, 'PWD');
    fcheck($pwd['code'] === 257 && str_contains($pwd['text'], '"/"'), 'PWD returns quoted "/" at login', $pwd);
    $cwdSub = fcmd($c, 'CWD sub');
    fcheck($cwdSub['code'] === 250, 'CWD sub returns 250', $cwdSub);
    $pwdSub = fcmd($c, 'PWD');
    fcheck($pwdSub['code'] === 257 && str_contains($pwdSub['text'], '"/sub"'), 'PWD shows /sub', $pwdSub);
    $cdup = fcmd($c, 'CDUP');
    $pwdRoot = fcmd($c, 'PWD');
    fcheck($cdup['code'] === 250 && str_contains($pwdRoot['text'], '"/"'), 'CDUP returns to root', [$cdup, $pwdRoot]);
    $cwdMissing = fcmd($c, 'CWD no-such-dir');
    fcheck($cwdMissing['code'] === 550, 'CWD to missing dir returns 550', $cwdMissing);
    $cwdFile = fcmd($c, 'CWD hello.txt');
    fcheck($cwdFile['code'] === 550, 'CWD to a file returns 550', $cwdFile);

    echo "== Listing ==\n";
    $list = ftransfer($c, 'LIST');
    fcheck(
        $list['ok'] && str_contains($list['data'], 'hello.txt') && str_contains($list['data'], 'sub') && str_contains($list['data'], "\r\n") && preg_match('/^[d-][rwx-]{9}\s/m', $list['data']) === 1,
        'PASV LIST shows fixture entries in Unix ls format with CRLF',
        $list
    );
    fcheck(($list['pasv']['code'] ?? 0) === 227 && str_starts_with((string) ($list['pasv']['text'] ?? ''), '227 ') && str_contains((string) ($list['pasv']['text'] ?? ''), '(127,0,0,1,'), 'PASV reply is 227 with control local address', $list['pasv'] ?? null);
    $eps = ftransfer($c, 'LIST', 'epsv');
    fcheck($eps['ok'] && str_contains($eps['data'], 'hello.txt') && ($eps['pasv']['code'] ?? 0) === 229 && str_contains((string) ($eps['pasv']['text'] ?? ''), '229 Entering Extended Passive Mode (|||'), 'EPSV LIST works and returns 229 extended passive reply', $eps);
    $mlsd = ftransfer($c, 'MLSD');
    fcheck($mlsd['ok'] && str_contains($mlsd['data'], 'type=file;') && str_contains($mlsd['data'], 'type=dir;') && preg_match('/type=file;size=\d+;modify=\d{14};[^ ]* hello\.txt\r\n/', $mlsd['data']) === 1 && str_contains($mlsd['data'], ' sub'), 'MLSD emits type/size/modify/perm facts', $mlsd);
    $nlst = ftransfer($c, 'NLST');
    $nlstNames = array_values(array_filter(array_map('trim', explode("\n", $nlst['data'])), static fn ($s) => $s !== ''));
    fcheck($nlst['ok'] && in_array('hello.txt', $nlstNames, true) && in_array('sub', $nlstNames, true), 'NLST lists entry names', $nlst);
    $listSub = ftransfer($c, 'LIST sub');
    fcheck($listSub['ok'] && str_contains($listSub['data'], 'nested.txt'), 'LIST with relative path argument lists subdir', $listSub);

    echo "== SIZE / MDTM ==\n";
    $size = fcmd($c, 'SIZE hello.txt');
    fcheck($size['code'] === 213 && fmsg($size) === (string) strlen($helloContent), 'SIZE returns exact byte length', $size);
    $mdtm = fcmd($c, 'MDTM hello.txt');
    fcheck($mdtm['code'] === 213 && preg_match('/^\d{14}$/', fmsg($mdtm)) === 1, 'MDTM returns 213 YYYYMMDDHHMMSS', $mdtm);
    $sizeMissing = fcmd($c, 'SIZE nope.bin');
    fcheck($sizeMissing['code'] === 550, 'SIZE missing file returns 550', $sizeMissing);
    $sizeDir = fcmd($c, 'SIZE sub');
    fcheck($sizeDir['code'] === 550, 'SIZE directory returns 550', $sizeDir);
    $mdtmMissing = fcmd($c, 'MDTM nope.bin');
    fcheck($mdtmMissing['code'] === 550, 'MDTM missing file returns 550', $mdtmMissing);

    echo "== RETR / REST ==\n";
    $retr = ftransfer($c, 'RETR hello.txt');
    fcheck($retr['ok'] && $retr['data'] === $helloContent, 'RETR returns exact binary content', ['ok' => $retr['ok'], 'len' => strlen($retr['data']), 'expected' => strlen($helloContent)]);
    $rest = fcmd($c, 'REST 7');
    fcheck($rest['code'] === 350, 'REST 7 returns 350', $rest);
    $retrRange = ftransfer($c, 'RETR hello.txt');
    fcheck($retrRange['ok'] && $retrRange['data'] === substr($helloContent, 7), 'REST 7 + RETR returns bytes from offset 7', ['data' => bin2hex($retrRange['data']), 'expected' => bin2hex(substr($helloContent, 7))]);
    $retrFull = ftransfer($c, 'RETR hello.txt');
    fcheck($retrFull['ok'] && $retrFull['data'] === $helloContent, 'REST offset is cleared after one transfer', ['len' => strlen($retrFull['data'])]);
    $retrDir = fcmd($c, 'RETR sub');
    fcheck($retrDir['code'] === 550, 'RETR on directory returns 550', $retrDir);

    echo "== STOR / APPE ==\n";
    $up1 = "binary upload \x00\x01\x02\xfe\xff" . random_bytes(4096) . "\r\nend";
    $stor1 = fsend($c, 'STOR upload.bin', $up1);
    fcheck($stor1['ok'] && @file_get_contents($fixture . '/upload.bin') === $up1, 'STOR upload.bin writes exact bytes to host file', $stor1);
    $sizeUp = fcmd($c, 'SIZE upload.bin');
    fcheck($sizeUp['code'] === 213 && fmsg($sizeUp) === (string) strlen($up1), 'SIZE reflects uploaded file size', $sizeUp);
    $up2 = "overwritten-content-1234567890";
    $stor2 = fsend($c, 'STOR upload.bin', $up2);
    fcheck($stor2['ok'] && @file_get_contents($fixture . '/upload.bin') === $up2, 'STOR overwrite replaces existing file', $stor2);
    $app1 = fsend($c, 'APPE upload.bin', '-appended');
    $expectedAfterAppe = $up2 . '-appended';
    fcheck($app1['ok'] && @file_get_contents($fixture . '/upload.bin') === $expectedAfterAppe, 'APPE appends to existing file', $app1);
    $restStor = fcmd($c, 'REST 12');
    $resume = fsend($c, 'STOR upload.bin', 'RESUMED');
    $expected = substr($up2, 0, 12) . 'RESUMED';
    fcheck($restStor['code'] === 350 && $resume['ok'] && @file_get_contents($fixture . '/upload.bin') === $expected, 'REST offset + STOR overwrites from offset', ['rest' => $restStor, 'stor' => $resume, 'host' => @file_get_contents($fixture . '/upload.bin')]);

    echo "== MKD / nested upload / RMD ==\n";
    $mkd = fcmd($c, 'MKD newdir');
    fcheck($mkd['code'] === 257 && str_contains($mkd['text'], '"/newdir"') && is_dir($fixture . '/newdir'), 'MKD newdir creates directory and returns 257', $mkd);
    $cwdNested = fcmd($c, 'CWD newdir');
    $pwdNested = fcmd($c, 'PWD');
    fcheck($cwdNested['code'] === 250 && str_contains($pwdNested['text'], '"/newdir"'), 'CWD into newly created directory', [$cwdNested, $pwdNested]);
    $nestedBytes = "nested file \x00\xff payload";
    $storNested = fsend($c, 'STOR nested.bin', $nestedBytes);
    fcheck($storNested['ok'] && @file_get_contents($fixture . '/newdir/nested.bin') === $nestedBytes, 'STOR with relative path creates nested host file', $storNested);
    $cwdRoot = fcmd($c, 'CWD /');
    fcheck($cwdRoot['code'] === 250, 'CWD / returns root', $cwdRoot);

    echo "== RNFR / RNTO / DELE / RMD ==\n";
    $rntoNoRnfr = fcmd($c, 'RNTO nothing.bin');
    fcheck($rntoNoRnfr['code'] === 503, 'RNTO without RNFR returns 503', $rntoNoRnfr);
    $rnfr = fcmd($c, 'RNFR upload.bin');
    fcheck($rnfr['code'] === 350, 'RNFR existing file returns 350', $rnfr);
    $rnto = fcmd($c, 'RNTO renamed.bin');
    fcheck(
        $rnto['code'] === 250 && !file_exists($fixture . '/upload.bin') && @file_get_contents($fixture . '/renamed.bin') === $expected,
        'RNTO renames file within same directory',
        $rnto
    );
    $mkd2 = fcmd($c, 'MKD movedir');
    $rnfr2 = fcmd($c, 'RNFR renamed.bin');
    $rnto2 = fcmd($c, 'RNTO movedir/inside.bin');
    fcheck(
        $mkd2['code'] === 257 && $rnfr2['code'] === 350 && $rnto2['code'] === 250
            && !file_exists($fixture . '/renamed.bin') && @file_get_contents($fixture . '/movedir/inside.bin') === $expected,
        'RNFR/RNTO moves file to another directory (cross-dir)',
        [$mkd2, $rnfr2, $rnto2]
    );
    $dele = fcmd($c, 'DELE movedir/inside.bin');
    fcheck($dele['code'] === 250 && !file_exists($fixture . '/movedir/inside.bin'), 'DELE removes file', $dele);
    $rmd = fcmd($c, 'RMD movedir');
    fcheck($rmd['code'] === 250 && !is_dir($fixture . '/movedir'), 'RMD removes empty directory', $rmd);
    $deleMissing = fcmd($c, 'DELE no-such-file');
    fcheck($deleMissing['code'] === 550, 'DELE missing file returns 550', $deleMissing);
    $rmdNested = fcmd($c, 'RMD newdir');
    fcheck($rmdNested['code'] === 250 && !is_dir($fixture . '/newdir'), 'RMD removes non-empty directory recursively via Fs', $rmdNested);

    echo "== Traversal / misc commands ==\n";
    $travCwd = fcmd($c, 'CWD ../');
    fcheck($travCwd['code'] === 550, 'CWD ../ traversal rejected with 550', $travCwd);
    $travList = fcmd($c, 'LIST ../');
    fcheck($travList['code'] === 550, 'LIST ../ traversal rejected with 550', $travList);
    $travRetr = fcmd($c, 'RETR ../hello.txt');
    fcheck($travRetr['code'] === 550, 'RETR ../ traversal rejected with 550', $travRetr);
    $travStor = fcmd($c, 'STOR ../evil.txt');
    fcheck(in_array($travStor['code'], [550, 553], true) && !file_exists(dirname($fixture) . '/evil.txt'), 'STOR ../ traversal rejected and no file created', $travStor);
    $unknown = fcmd($c, 'FOOBAR');
    fcheck($unknown['code'] === 502, 'unknown command returns 502', $unknown);
    $noop = fcmd($c, 'NOOP');
    $abor = fcmd($c, 'ABOR');
    fcheck($noop['code'] === 200 && $abor['code'] === 226, 'NOOP returns 200 and ABOR returns 226', [$noop, $abor]);
    $stat = fcmd($c, 'STAT');
    fcheck($stat['code'] === 211 && str_contains($stat['text'], 'Logged in as admin') && str_contains($stat['text'], 'End of status'), 'STAT returns 211 multiline status', $stat);
    $help = fcmd($c, 'HELP');
    fcheck($help['code'] === 214 && str_contains($help['text'], 'RETR'), 'HELP returns 214 command list', $help);
    $site = fcmd($c, 'SITE HELP');
    fcheck($site['code'] === 214, 'SITE HELP returns 214', $site);
    $siteSize = fcmd($c, 'SITE SIZE hello.txt');
    fcheck($siteSize['code'] === 213 && fmsg($siteSize) === (string) strlen($helloContent), 'SITE SIZE delegates to SIZE', $siteSize);
    $sizeNoData = fcmd($c, 'LIST');
    fcheck($sizeNoData['code'] === 425 || $sizeNoData['code'] === 550, 'LIST without data endpoint fails cleanly', $sizeNoData);
    $quit = fcmd($c, 'QUIT');
    fcheck($quit['code'] === 221, 'QUIT returns 221', $quit);
    @fclose($c);

    echo "== Read-only user (bit 10 only) ==\n";
    $r = fconnect($port);
    $rb = freadReply($r);
    fcheck($rb['code'] === 220, 'second sequential connection gets 220 banner', $rb);
    $rlogin = flogin($r, 'reader', 'reader-pass');
    fcheck($rlogin['ok'], 'read-only user login succeeds', $rlogin);
    if ($rlogin['ok']) {
        $rpwd = fcmd($r, 'PWD');
        fcheck($rpwd['code'] === 257 && str_contains($rpwd['text'], '"/"'), 'read-only user PWD is "/"', $rpwd);
        $rlist = ftransfer($r, 'LIST');
        fcheck($rlist['ok'] && str_contains($rlist['data'], 'hello.txt') && str_contains($rlist['data'], 'sub'), 'read-only user can LIST', $rlist);
        $rsize = fcmd($r, 'SIZE hello.txt');
        fcheck($rsize['code'] === 213 && fmsg($rsize) === (string) strlen($helloContent), 'read-only user can SIZE', $rsize);
        $rretr = ftransfer($r, 'RETR hello.txt');
        fcheck($rretr['ok'] && $rretr['data'] === $helloContent, 'read-only user can RETR', ['ok' => $rretr['ok'], 'len' => strlen($rretr['data'])]);
        $rstor = fcmd($r, 'STOR forbidden.bin');
        fcheck(in_array($rstor['code'], [550, 553], true) && !file_exists($fixture . '/forbidden.bin'), 'read-only user STOR denied (550/553) and no file created', $rstor);
        $rdele = fcmd($r, 'DELE hello.txt');
        fcheck(in_array($rdele['code'], [550, 553], true) && file_exists($fixture . '/hello.txt'), 'read-only user DELE denied and fixture intact', $rdele);
        $rmkd = fcmd($r, 'MKD hackdir');
        fcheck(in_array($rmkd['code'], [550, 553], true) && !is_dir($fixture . '/hackdir'), 'read-only user MKD denied', $rmkd);
        $rrmd = fcmd($r, 'RMD sub');
        fcheck(in_array($rrmd['code'], [550, 553], true) && is_dir($fixture . '/sub'), 'read-only user RMD denied', $rrmd);
        $rrnfr = fcmd($r, 'RNFR hello.txt');
        $rrnto = $rrnfr['code'] === 350 ? fcmd($r, 'RNTO hacked.txt') : $rrnfr;
        fcheck($rrnfr['code'] === 350 && in_array($rrnto['code'], [550, 553], true) && file_exists($fixture . '/hello.txt') && !file_exists($fixture . '/hacked.txt'), 'read-only user RNFR/RNTO denied', [$rrnfr, $rrnto]);
        $rquit = fcmd($r, 'QUIT');
        fcheck($rquit['code'] === 221, 'read-only user QUIT returns 221', $rquit);
    }
    @fclose($r);

    echo "== Second admin session / multi-connection reuse ==\n";
    $c2 = fconnect($port);
    freadReply($c2);
    $login2 = flogin($c2, 'admin', 'admin-ftp-pass');
    $list2 = $login2['ok'] ? ftransfer($c2, 'LIST') : ['ok' => false];
    fcheck($login2['ok'] && !empty($list2['ok']) && str_contains((string) ($list2['data'] ?? ''), 'hello.txt'), 'server accepts another client after previous sessions closed', [$login2, $list2['ok'] ?? null]);
    fcmd($c2, 'QUIT');
    @fclose($c2);
} catch (Throwable $e) {
    fcheck(false, 'unexpected exception: ' . $e->getMessage(), $e->getFile() . ':' . $e->getLine());
} finally {
    fcleanup();
}

echo "\nResult: $passed passed, $failed failed\n";
if ($failed > 0 || $passed < 15) {
    exit(1);
}
exit(0);
