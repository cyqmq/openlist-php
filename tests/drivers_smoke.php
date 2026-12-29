<?php

declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';

use OpenList\Driver\CryptCipher;
use OpenList\Driver\DriverMeta;

/**
 * Smoke test for the complete driver set:
 *  - admin driver registry/metadata endpoints expose all 88 drivers
 *  - Virtual driver list + generated stream download
 *  - Chunk driver split/concatenate/range download over a Local mount
 *  - Strm driver listing + .strm content
 *  - Crypt cipher roundtrips (filename/dirname/data)
 *
 * Usage: php tests/drivers_smoke.php [base] [admin_password]
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$pw = $argv[2] ?? 'admin123';
$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-drivers-fixture';
$pass = 0;
$fail = 0;

function dck(bool $c, string $l, mixed $d = null): void
{
    global $pass, $fail;
    if ($c) {
        $pass++;
        echo "  PASS  $l\n";
    } else {
        $fail++;
        echo "  FAIL  $l\n";
        if ($d !== null) {
            echo '        ' . (is_string($d) ? $d : json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "\n";
        }
    }
}

function dreq(string $m, string $u, mixed $body = null, array $h = [], bool $json = true): array
{
    $ch = curl_init($u);
    $rh = [];
    $list = [];
    foreach ($h as $k => $v) {
        $list[] = is_int($k) ? (string) $v : "$k: $v";
    }
    if ($body !== null) {
        if ($json) {
            $list[] = 'Content-Type: application/json';
            $body = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $m,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => $list,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$rh): int {
            $line = trim($line);
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $mm)) {
                $rh = ['@status' => $mm[1]];
            } elseif (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $k = strtolower(trim($k));
                $rh[$k] = isset($rh[$k]) ? $rh[$k] . "\n" . trim($v) : trim($v);
            }
            return strlen($line) + 2;
        },
    ]);
    $b = curl_exec($ch);
    curl_close($ch);
    return ['status' => (int) ($rh['@status'] ?? 0), 'headers' => $rh, 'body' => (string) $b, 'json' => json_decode((string) $b, true)];
}

function da(string $m, string $p, mixed $j = null, array $h = [], bool $json = true): array
{
    global $base, $token;
    return dreq($m, $base . $p, $j, array_merge(['Authorization: ' . $token], $h), $json);
}

function ddel(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? ddel($p) : @unlink($p);
    }
    @rmdir($dir);
}

function dcleanup_mount(string $mount): void
{
    foreach (da('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
        if (($s['mount_path'] ?? '') === $mount) {
            da('POST', '/api/admin/storage/delete?id=' . $s['id']);
        }
    }
}

$login = dreq('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $pw . '-https://github.com/alist-org/alist')]);
$token = (string) ($login['json']['data']['token'] ?? '');
dck($token !== '', 'admin login');
if ($token === '') {
    exit(1);
}

echo "== Driver registry / metadata ==\n";
$namesResp = da('GET', '/api/admin/driver/names');
$apiNames = $namesResp['json']['data'] ?? [];
$metaNames = array_keys(DriverMeta::MAP);
dck(is_array($apiNames) && count($apiNames) === count($metaNames) && count($apiNames) === 88, 'driver/names returns all 88 drivers', ['count' => is_array($apiNames) ? count($apiNames) : null]);
$missing = array_values(array_diff($metaNames, is_array($apiNames) ? $apiNames : []));
dck($missing === [], 'every DriverMeta registry name is registered', $missing);
$mustHave = ['Local', 'Alias', 'WebDav', 'AList V3', 'S3', 'YandexDisk', 'Onedrive', 'Cloudreve', '123 Open', 'GoogleDrive', '115 Open', 'UrlTree', 'OpenList', 'Virtual', 'Template', 'Crypt', 'Chunk', 'Strm', 'FTP', 'SFTP', 'SMB', '139Yun', '189CloudPC', '189CloudTV', '189Cloud', '115 Cloud', '115 Share', '123Pan', '123PanLink', '123PanShare', 'AliyundriveOpen', 'Aliyundrive', 'AliyundriveShare', 'AliDoc', 'BaiduNetdisk', 'BaiduPhoto', 'CtFile', 'Quark', 'QuarkOpen', 'QuarkTV', 'ChaoXingGroupDrive', 'GuangYaPan', 'Lanzou', 'ILanZou', 'Thunder', 'ThunderBrowser', 'ThunderX', 'Doubao', 'DoubaoNew', 'DoubaoShare', 'WoPan', 'WeiYun', 'WPS', 'MoPan', 'NeteaseMusic', 'LenovoNasShare', 'PikPak', 'PikPakShare', 'GitHub API', 'GitHub Releases', 'CNB Releases', 'MediaFire', 'Onedrive Sharelink', 'OnedriveAPP', 'ProtonDrive', 'Dropbox', 'Mega_nz', 'GooglePhoto', 'Teldrive', 'Teambition', 'Degoo', 'Cloudreve V4', 'HalalCloud', 'HalalCloudOpen', 'cloudflare_imgbed', 'Bunny Storage', 'Azure Blob Storage', 'FebBox', 'Terabox', 'OpenListShare', 'IPFS API', 'USS', 'AutoIndex', 'Emby', 'KodBox', 'MediaTrack', 'Misskey', 'Seafile'];
$miss2 = array_values(array_diff($mustHave, is_array($apiNames) ? $apiNames : []));
dck($miss2 === [], 'expected key drivers are present in driver/names', $miss2);

$listResp = da('GET', '/api/admin/driver/list');
$drivers = $listResp['json']['data'] ?? [];
dck(is_array($drivers) && count($drivers) === 88, 'driver/list returns metadata for all 88 drivers', ['count' => is_array($drivers) ? count($drivers) : null]);
$metaOk = true;
$metaBad = [];
foreach (DriverMeta::MAP as $name => $m) {
    $entry = $drivers[$name] ?? null;
    if (!is_array($entry) || !isset($entry['config']['name']) || ($entry['config']['name'] ?? '') !== $name || !is_array($entry['additional'] ?? null)) {
        $metaOk = false;
        $metaBad[] = $name;
        continue;
    }
    $apiFields = array_column($entry['additional'], 'name');
    $wantFields = array_column($m['additional'], 'name');
    if ($apiFields !== $wantFields && !in_array($name, ['YandexDisk', '123 Open'], true)) {
        $metaOk = false;
        $metaBad[] = $name . ':fields';
    }
}
dck($metaOk, 'driver metadata fields match extracted Go reference for all new drivers', array_slice($metaBad, 0, 10));
dck(count($drivers['Crypt']['additional'] ?? []) === 9 && count($drivers['139Yun']['additional'] ?? []) === 15 && count($drivers['SMB']['additional'] ?? []) === 5, 'driver/list exposes Crypt/139Yun/SMB addition counts');

echo "== Local / Virtual / Chunk / Strm ==\n";
ddel($fixture);
mkdir($fixture, 0777, true);
file_put_contents($fixture . '/movie.mp4', 'fake-mp4-content');
file_put_contents($fixture . '/note.txt', 'plain note');
foreach (['/drvlocal', '/drvvirtual', '/drvchunk', '/drvstrm'] as $m) {
    dcleanup_mount($m);
}
$r = da('POST', '/api/admin/storage/create', ['mount_path' => '/drvlocal', 'order' => 0, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]), 'disabled' => false]);
dck(($r['json']['code'] ?? 0) === 200, 'create Local storage /drvlocal', $r['json'] ?? $r['body']);

$r = da('POST', '/api/admin/storage/create', ['mount_path' => '/drvvirtual', 'order' => 1, 'driver' => 'Virtual', 'addition' => json_encode(['num_file' => 3, 'num_folder' => 2, 'min_file_size' => 100, 'max_file_size' => 200, 'root_folder_path' => '/']), 'disabled' => false]);
dck(($r['json']['code'] ?? 0) === 200, 'create Virtual storage /drvvirtual', $r['json'] ?? $r['body']);
$lst = da('POST', '/api/fs/list', ['path' => '/drvvirtual', 'password' => '', 'page' => 1, 'per_page' => 0, 'refresh' => true]);
$items = $lst['json']['data']['content'] ?? [];
$vFiles = array_values(array_filter($items, static fn ($i) => empty($i['is_dir'])));
$vDirs = array_values(array_filter($items, static fn ($i) => !empty($i['is_dir'])));
dck(count($vFiles) === 3 && count($vDirs) === 2, 'Virtual lists configured 3 files + 2 folders', ['total' => count($items)]);
$vSizesOk = ($lst['json']['data']['provider'] ?? '') === 'Virtual';
foreach ($vFiles as $f) {
    if ((int) $f['size'] < 100 || (int) $f['size'] > 200) {
        $vSizesOk = false;
    }
}
dck($vSizesOk, 'Virtual files have in-range sizes and provider Virtual');
$vf = $vFiles[0] ?? null;
if ($vf !== null) {
    $g = da('POST', '/api/fs/get', ['path' => '/drvvirtual/' . $vf['name'], 'password' => '']);
    $gd = $g['json']['data'] ?? [];
    $dl = dreq('GET', $base . '/p/drvvirtual/' . rawurlencode($vf['name']) . '?sign=' . rawurlencode((string) ($gd['sign'] ?? '')));
    dck($dl['status'] === 200 && strlen($dl['body']) === (int) $vf['size'], 'Virtual generated stream download returns requested size', ['status' => $dl['status'], 'len' => strlen($dl['body']), 'size' => $vf['size']]);
} else {
    dck(false, 'Virtual generated stream download returns requested size', 'no files');
}

$chunkData = '';
for ($i = 0; $i < 3500; $i++) {
    $chunkData .= chr(65 + ($i % 26));
}
$r = da('POST', '/api/admin/storage/create', ['mount_path' => '/drvchunk', 'order' => 2, 'driver' => 'Chunk', 'addition' => json_encode(['remote_path' => '/drvlocal', 'part_size' => 1024, 'chunk_large_file_only' => false, 'chunk_prefix' => '[openlist_chunk]', 'custom_ext' => '', 'store_hash' => true, 'num_list_workers' => 2, 'thumbnail' => false, 'show_hidden' => true]), 'disabled' => false]);
dck(($r['json']['code'] ?? 0) === 200, 'create Chunk storage /drvchunk over /drvlocal', $r['json'] ?? $r['body']);
$put = da('PUT', '/api/fs/put', $chunkData, ['File-Path: /drvchunk/big.dat', 'Content-Type: application/octet-stream', 'Overwrite: true'], false);
dck(($put['json']['code'] ?? 0) === 200, 'PUT through Chunk driver succeeds', $put['json'] ?? $put['body']);
$parts = glob($fixture . '/[[]openlist_chunk]big.dat/*') ?: [];
$partMap = [];
foreach ($parts as $p) {
    $partMap[basename($p)] = is_file($p) ? filesize($p) : -1;
}
$hasParts = ($partMap['0'] ?? null) === 1024 && ($partMap['1'] ?? null) === 1024 && ($partMap['2'] ?? null) === 1024 && ($partMap['3'] ?? null) === 428;
dck($hasParts, 'Chunk splits uploaded file into 1024-byte parts + remainder', $partMap);
$cg = da('POST', '/api/fs/get', ['path' => '/drvchunk/big.dat', 'password' => '']);
$cgd = $cg['json']['data'] ?? [];
dck(($cgd['name'] ?? '') === 'big.dat' && (int) ($cgd['size'] ?? 0) === 3500 && ($cgd['provider'] ?? '') === 'Chunk', 'Chunk presents concatenated virtual file', $cgd);
$cdl = dreq('GET', $base . '/p/drvchunk/big.dat?sign=' . rawurlencode((string) ($cgd['sign'] ?? '')));
dck($cdl['status'] === 200 && $cdl['body'] === $chunkData, 'Chunk stream download reassembles exact bytes', ['status' => $cdl['status'], 'len' => strlen($cdl['body']), 'md5' => md5($cdl['body'])]);
$crg = dreq('GET', $base . '/p/drvchunk/big.dat?sign=' . rawurlencode((string) ($cgd['sign'] ?? '')), null, ['Range: bytes=1000-2099']);
dck($crg['status'] === 206 && $crg['body'] === substr($chunkData, 1000, 1100) && str_contains((string) ($crg['headers']['content-range'] ?? ''), 'bytes 1000-2099/3500'), 'Chunk range download spans chunk boundary', ['status' => $crg['status'], 'len' => strlen($crg['body']), 'range' => $crg['headers']['content-range'] ?? '']);

$r = da('POST', '/api/admin/storage/create', ['mount_path' => '/drvstrm', 'order' => 3, 'driver' => 'Strm', 'addition' => json_encode(['paths' => '/drvlocal', 'siteUrl' => 'http://example.test', 'PathPrefix' => '/d', 'downloadFileTypes' => 'ass,srt,vtt,sub,strm', 'filterFileTypes' => 'mp4,mkv,flv,avi,wmv,ts,rmvb,webm,mp3,flac,aac,wav,ogg,m4a,wma,alac', 'minFileSize' => 0, 'encodePath' => true, 'withoutUrl' => false, 'withSign' => false, 'SaveStrmToLocal' => false, 'SaveStrmLocalPath' => '', 'SaveLocalMode' => 'insert']), 'disabled' => false]);
dck(($r['json']['code'] ?? 0) === 200, 'create Strm storage /drvstrm over /drvlocal', $r['json'] ?? $r['body']);
$sg = da('POST', '/api/fs/list', ['path' => '/drvstrm', 'password' => '', 'page' => 1, 'per_page' => 0, 'refresh' => true]);
$sitems = $sg['json']['data']['content'] ?? [];
$snames = array_column($sitems, 'name');
dck(in_array('movie.strm', $snames, true) && !in_array('movie.mp4', $snames, true) && !in_array('note.txt', $snames, true), 'Strm maps video to movie.strm and filters non-media', $snames);
$sget = da('POST', '/api/fs/get', ['path' => '/drvstrm/movie.strm', 'password' => '']);
$sdata = $sget['json']['data'] ?? [];
$sdl = dreq('GET', $base . '/p/drvstrm/movie.strm?sign=' . rawurlencode((string) ($sdata['sign'] ?? '')));
$wantUrl = 'http://example.test/d/drvlocal/movie.mp4';
dck($sdl['status'] === 200 && trim($sdl['body']) === $wantUrl, 'Strm .strm download exposes mapped media URL', ['status' => $sdl['status'], 'body' => $sdl['body']]);

echo "== Crypt cipher ==\n";
$cipher = new CryptCipher('test-password', 'test-salt', 'standard', true, 'base64', '.bin');
$encName = $cipher->encryptFileName('hello-world.txt');
$decName = $cipher->decryptFileName($encName);
dck($encName !== 'hello-world.txt' && str_ends_with($encName, '.bin') && $decName === 'hello-world.txt', 'Crypt standard filename encrypt/decrypt roundtrip (with .bin suffix)', ['enc' => $encName, 'dec' => $decName]);
$encDir = $cipher->encryptDirName('/photos/2026');
$decDir = $cipher->decryptDirName($encDir);
dck($encDir !== '/photos/2026' && $decDir === '/photos/2026', 'Crypt directory name encrypt/decrypt roundtrip', ['enc' => $encDir, 'dec' => $decDir]);
$plain = str_repeat('secret-data-', 500);
$enc = $cipher->encryptBytes($plain);
$dec = $cipher->decryptWhole($enc);
dck($enc !== $plain && $dec === $plain, 'Crypt secretbox data encrypt/decrypt roundtrip', ['encLen' => strlen($enc), 'decLen' => strlen($dec)]);

echo "== Cleanup ==\n";
foreach (['/drvstrm', '/drvchunk', '/drvvirtual', '/drvlocal'] as $m) {
    dcleanup_mount($m);
}
ddel($fixture);

echo "\nResult: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
