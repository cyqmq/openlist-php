<?php

declare(strict_types=1);

/**
 * End-to-end test for the Onedrive driver against tests/mock_onedrive.php.
 *
 * Usage: php tests/onedrive_smoke.php [base] [admin_password] [mock_base]
 * Defaults: http://127.0.0.1:5245 admin123 http://127.0.0.1:5251
 * Mock state dir comes from MOCK_ONEDRIVE_STATE (default sys temp/openlist-php-mock-onedrive).
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$mockBase = rtrim($argv[3] ?? 'http://127.0.0.1:5251', '/');
$stateDir = getenv('MOCK_ONEDRIVE_STATE') ?: (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-mock-onedrive');
$stateFile = $stateDir . DIRECTORY_SEPARATOR . 'state.json';

$passed = 0;
$failed = 0;
function ocheck(bool $cond, string $label, mixed $debug = null): void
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
function oreq(string $method, string $url, mixed $json = null, array $headers = [], ?string $raw = null, bool $follow = false): array
{
    $ch = curl_init($url);
    $rh = [];
    $list = [];
    foreach ($headers as $k => $v) {
        $list[] = is_int($k) ? (string) $v : "$k: $v";
    }
    if ($json !== null) {
        $raw = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $list[] = 'Content-Type: application/json';
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => $list,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$rh): int {
            $p = strpos($line, ':');
            if ($p !== false) {
                $rh[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
            }
            return strlen($line);
        },
    ]);
    if ($raw !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $raw);
    }
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['status' => $status, 'headers' => $rh, 'body' => (string) $body, 'json' => json_decode((string) $body, true)];
}
function ologin(string $baseUrl, string $password): string
{
    $r = oreq('POST', $baseUrl . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $password . '-https://github.com/alist-org/alist')]);
    return (string) ($r['json']['data']['token'] ?? '');
}
function oapi(string $method, string $path, mixed $json = null, array $headers = [], ?string $raw = null): array
{
    global $base, $token;
    $headers['Authorization'] = $token;
    return oreq($method, $base . $path, $json, $headers, $raw);
}
function ostate(): array
{
    global $stateFile;
    if (!is_file($stateFile)) {
        return ['objects' => [], 'sessions' => [], 'renew_count' => 0];
    }
    $d = json_decode((string) @file_get_contents($stateFile), true);
    if (!is_array($d)) {
        return ['objects' => [], 'sessions' => [], 'renew_count' => 0];
    }
    $d['objects'] = is_array($d['objects'] ?? null) ? $d['objects'] : [];
    $d['sessions'] = is_array($d['sessions'] ?? null) ? $d['sessions'] : [];
    $d['renew_count'] = (int) ($d['renew_count'] ?? 0);
    return $d;
}
function owait(callable $cond, float $timeout = 25.0): bool
{
    $deadline = microtime(true) + $timeout;
    do {
        if ($cond()) {
            return true;
        }
        usleep(150000);
    } while (microtime(true) < $deadline);
    return false;
}
function olist(string $path): array
{
    return oapi('POST', '/api/fs/list', ['path' => $path, 'password' => '', 'refresh' => true, 'page' => 1, 'per_page' => 0]);
}
function onames(array $resp): array
{
    $names = array_column($resp['json']['data']['content'] ?? [], 'name');
    sort($names);
    return $names;
}
function ofile(array $objects, string $path): ?string
{
    if (!isset($objects[$path]) || ($objects[$path]['type'] ?? '') !== 'file') {
        return null;
    }
    return base64_decode((string) ($objects[$path]['content'] ?? ''));
}
function ocleanupStorages(array $mounts): void
{
    foreach (oapi('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
        if (in_array($s['mount_path'] ?? '', $mounts, true)) {
            oapi('POST', '/api/admin/storage/delete?id=' . $s['id']);
        }
    }
}

$token = ologin($base, $adminPassword);
ocheck($token !== '', 'admin login');
if ($token === '') {
    exit(1);
}
@mkdir($stateDir, 0777, true);
@unlink($stateFile);
$mounts = ['/onedrive', '/onedrivecustom', '/onedrivesub', '/onedrivebad', '/onedrivebad2'];
ocleanupStorages($mounts);
ocheck(true, 'reset mock OneDrive state');

$r = oapi('GET', '/api/admin/driver/names');
ocheck(in_array('Onedrive', $r['json']['data'] ?? [], true), 'driver/names includes Onedrive', $r['json'] ?? $r['body']);

$addition = [
    'root_folder_path' => '/',
    'region' => 'global',
    'is_sharepoint' => false,
    'use_online_api' => true,
    'api_url_address' => $mockBase . '/renewapi',
    'client_id' => '',
    'client_secret' => '',
    'redirect_uri' => 'https://api.oplist.org/onedrive/callback',
    'refresh_token' => 'REFRESH-TOKEN-A',
    'site_id' => '',
    'chunk_size' => 1,
    'custom_host' => '',
    'disable_disk_usage' => false,
    'enable_direct_upload' => false,
    'api_base' => $mockBase,
];
$r = oapi('POST', '/api/admin/storage/create', ['mount_path' => '/onedrive', 'order' => 50, 'driver' => 'Onedrive', 'addition' => json_encode($addition), 'disabled' => false]);
$oid = (int) ($r['json']['data']['id'] ?? 0);
$st = ostate();
ocheck(($r['json']['code'] ?? 0) === 200 && $oid > 0 && $st['renew_count'] === 1, 'create Onedrive storage; init refreshes token via online API', ['resp' => $r['json'] ?? $r['body'], 'renew' => $st['renew_count']]);

echo "== Read / token retry / details ==\n";
$r = olist('/onedrive');
$st = ostate();
ocheck(($r['json']['code'] ?? 0) === 200 && $r['json']['data']['content'] === [] && ($r['json']['data']['provider'] ?? '') === 'Onedrive' && $st['renew_count'] === 2, 'first Graph call gets InvalidAuthenticationToken, refreshes and retries', ['resp' => $r['json'] ?? $r['body'], 'renew' => $st['renew_count']]);

$r = oreq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/onedrive/hello.txt'), 'Overwrite' => 'true', 'Content-Type' => 'text/plain'], 'hello onedrive');
$st = ostate();
ocheck(($r['json']['code'] ?? 0) === 200 && ofile($st['objects'], '/hello.txt') === 'hello onedrive', 'small PUT uploads via /content and patches metadata', ['resp' => $r['json'] ?? $r['body'], 'keys' => array_keys($st['objects'])]);

$r = olist('/onedrive');
$items = [];
foreach ($r['json']['data']['content'] ?? [] as $it) {
    $items[$it['name']] = $it;
}
ocheck(($r['json']['code'] ?? 0) === 200 && onames($r) === ['hello.txt'] && ($items['hello.txt']['size'] ?? -1) === 14 && ($items['hello.txt']['is_dir'] ?? true) === false, 'list returns uploaded file metadata', $r['json'] ?? $r['body']);

$r = oapi('POST', '/api/fs/get', ['path' => '/onedrive/hello.txt', 'password' => '']);
$g = $r['json']['data'] ?? [];
$rawUrl = (string) ($g['raw_url'] ?? '');
$dl = $rawUrl !== '' ? oreq('GET', $rawUrl, null, [], null, true) : null;
ocheck(($r['json']['code'] ?? 0) === 200 && ($g['size'] ?? -1) === 14 && ($g['provider'] ?? '') === 'Onedrive' && $dl !== null && $dl['body'] === 'hello onedrive', 'fs/get resolves downloadUrl and content is fetchable', ['resp' => $r['json'] ?? $r['body'], 'raw_url' => $rawUrl, 'dl' => $dl]);

echo "== Directories and write operations ==\n";
$r = oapi('POST', '/api/fs/mkdir', ['path' => '/onedrive/docs']);
$st = ostate();
ocheck(($r['json']['code'] ?? 0) === 200 && isset($st['objects']['/docs']) && ($st['objects']['/docs']['type'] ?? '') === 'dir', 'fs/mkdir creates folder via /children', $r['json'] ?? $r['body']);
$r = olist('/onedrive');
ocheck(onames($r) === ['docs', 'hello.txt'], 'root listing shows docs + hello.txt', $r['json'] ?? $r['body']);

$r = oreq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/onedrive/docs/nested.txt'), 'Overwrite' => 'true', 'Content-Type' => 'text/plain'], 'nested onedrive');
$st = ostate();
ocheck(($r['json']['code'] ?? 0) === 200 && ofile($st['objects'], '/docs/nested.txt') === 'nested onedrive', 'upload inside subdirectory', $r['json'] ?? $r['body']);
$r = olist('/onedrive/docs');
ocheck(onames($r) === ['nested.txt'], 'listing subdirectory returns nested.txt', $r['json'] ?? $r['body']);

$r = oapi('POST', '/api/fs/rename', ['path' => '/onedrive/docs/nested.txt', 'name' => 'renamed.txt', 'overwrite' => false]);
$st = ostate();
ocheck(($r['json']['code'] ?? 0) === 200 && ofile($st['objects'], '/docs/renamed.txt') === 'nested onedrive' && !isset($st['objects']['/docs/nested.txt']), 'fs/rename patches item name', ['resp' => $r['json'] ?? $r['body'], 'keys' => array_keys($st['objects'])]);
$r = oapi('POST', '/api/fs/get', ['path' => '/onedrive/docs/nested.txt', 'password' => '']);
ocheck(($r['json']['code'] ?? 0) === 500, 'old path not found after rename', $r['json'] ?? $r['body']);

$r = oapi('POST', '/api/fs/copy', ['src_dir' => '/onedrive/docs', 'dst_dir' => '/onedrive', 'names' => ['renamed.txt'], 'overwrite' => true, 'skip_existing' => false, 'merge' => false]);
ocheck(($r['json']['code'] ?? 0) === 200 && count($r['json']['data']['tasks'] ?? []) === 1, 'fs/copy creates background task for OneDrive copy', $r['json'] ?? $r['body']);
$ok = owait(static fn (): bool => ofile(ostate()['objects'], '/renamed.txt') === 'nested onedrive');
ocheck($ok, 'copy task materialises /renamed.txt via /copy', ostate());
$r = olist('/onedrive');
ocheck(onames($r) === ['docs', 'hello.txt', 'renamed.txt'], 'root listing shows copied file', $r['json'] ?? $r['body']);

$r = oapi('POST', '/api/fs/remove', ['dir' => '/onedrive', 'names' => ['renamed.txt']]);
ocheck(($r['json']['code'] ?? 0) === 200 && !isset(ostate()['objects']['/renamed.txt']), 'fs/remove deletes item via DELETE', $r['json'] ?? $r['body']);
$r = oapi('POST', '/api/fs/move', ['src_dir' => '/onedrive/docs', 'dst_dir' => '/onedrive', 'names' => ['renamed.txt'], 'overwrite' => true]);
ocheck(($r['json']['code'] ?? 0) === 200 && count($r['json']['data']['tasks'] ?? []) === 1, 'fs/move creates background task for OneDrive move', $r['json'] ?? $r['body']);
$ok = owait(static fn (): bool => ofile(ostate()['objects'], '/renamed.txt') === 'nested onedrive' && !isset(ostate()['objects']['/docs/renamed.txt']));
ocheck($ok, 'move task moves file via PATCH parentReference', ostate());

echo "== Directory copy / rename / remove ==\n";
oreq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/onedrive/docs/keep.txt'), 'Overwrite' => 'true', 'Content-Type' => 'text/plain'], 'keep me');
oapi('POST', '/api/fs/mkdir', ['path' => '/onedrive/backup']);
$r = oapi('POST', '/api/fs/copy', ['src_dir' => '/onedrive', 'dst_dir' => '/onedrive/backup', 'names' => ['docs'], 'overwrite' => true, 'skip_existing' => false, 'merge' => false]);
ocheck(($r['json']['code'] ?? 0) === 200 && count($r['json']['data']['tasks'] ?? []) === 1, 'fs/copy creates task for directory copy', $r['json'] ?? $r['body']);
$ok = owait(static fn (): bool => ofile(ostate()['objects'], '/backup/docs/keep.txt') === 'keep me');
ocheck($ok, 'directory copy duplicates subtree', ostate());
$r = olist('/onedrive/backup/docs');
ocheck(onames($r) === ['keep.txt'], 'copied directory lists keep.txt', $r['json'] ?? $r['body']);

$r = oapi('POST', '/api/fs/rename', ['path' => '/onedrive/docs', 'name' => 'documents', 'overwrite' => false]);
$st = ostate();
ocheck(($r['json']['code'] ?? 0) === 200 && ofile($st['objects'], '/documents/keep.txt') === 'keep me' && !isset($st['objects']['/docs']), 'directory rename moves subtree', ['resp' => $r['json'] ?? $r['body'], 'keys' => array_keys($st['objects'])]);
$r = olist('/onedrive');
ocheck(onames($r) === ['backup', 'documents', 'hello.txt', 'renamed.txt'], 'root listing reflects renamed directory', $r['json'] ?? $r['body']);

$r = oapi('POST', '/api/fs/remove', ['dir' => '/onedrive', 'names' => ['hello.txt', 'backup']]);
$st = ostate();
$backupKeys = array_values(array_filter(array_keys($st['objects']), static fn (string $k): bool => str_starts_with($k, '/backup')));
ocheck(($r['json']['code'] ?? 0) === 200 && !isset($st['objects']['/hello.txt']) && $backupKeys === [] && isset($st['objects']['/documents/keep.txt']), 'remove deletes file and recursively deletes directory, keeps sibling', ['resp' => $r['json'] ?? $r['body'], 'keys' => array_keys($st['objects'])]);

echo "== Large upload session (chunked) ==\n";
$big = str_repeat('A', 4 * 1024 * 1024) . 'TAILMARK';
$r = oreq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/onedrive/big.bin'), 'Overwrite' => 'true', 'Content-Type' => 'application/octet-stream'], $big);
$st = ostate();
$stored = ofile($st['objects'], '/big.bin');
ocheck(($r['json']['code'] ?? 0) === 200 && $stored !== null && strlen($stored) === strlen($big) && str_ends_with($stored, 'TAILMARK') && ($st['sessions'] ?? []) === [], 'upload >4MB uses createUploadSession chunks and assembles file', ['resp' => $r['json'] ?? $r['body'], 'size' => $stored !== null ? strlen($stored) : null, 'sessions' => count($st['sessions'] ?? [])]);
$r = oapi('POST', '/api/fs/get', ['path' => '/onedrive/big.bin', 'password' => '']);
$g = $r['json']['data'] ?? [];
$dl = !empty($g['raw_url']) ? oreq('GET', (string) $g['raw_url'], null, [], null, true) : null;
ocheck(($r['json']['code'] ?? 0) === 200 && ($g['size'] ?? -1) === strlen($big) && $dl !== null && md5($dl['body']) === md5($big), 'chunk-uploaded file downloads intact', ['status' => $dl['status'] ?? null, 'len' => isset($dl['body']) ? strlen($dl['body']) : null]);

echo "== custom_host / root_folder_path / errors ==\n";
$customAddition = array_merge($addition, ['custom_host' => 'cdn.example.test']);
$r = oapi('POST', '/api/admin/storage/create', ['mount_path' => '/onedrivecustom', 'order' => 51, 'driver' => 'Onedrive', 'addition' => json_encode($customAddition), 'disabled' => false]);
$ocustom = (int) ($r['json']['data']['id'] ?? 0);
ocheck(($r['json']['code'] ?? 0) === 200 && $ocustom > 0, 'create storage with custom_host', $r['json'] ?? $r['body']);
$r = oapi('POST', '/api/fs/get', ['path' => '/onedrivecustom/big.bin', 'password' => '']);
$g = $r['json']['data'] ?? [];
$raw = (string) ($g['raw_url'] ?? '');
ocheck(($r['json']['code'] ?? 0) === 200 && str_starts_with($raw, 'http://cdn.example.test/download-target?path='), 'custom_host rewrites downloadUrl host', $raw);

$subAddition = array_merge($addition, ['root_folder_path' => '/documents']);
$r = oapi('POST', '/api/admin/storage/create', ['mount_path' => '/onedrivesub', 'order' => 52, 'driver' => 'Onedrive', 'addition' => json_encode($subAddition), 'disabled' => false]);
$osub = (int) ($r['json']['data']['id'] ?? 0);
ocheck(($r['json']['code'] ?? 0) === 200 && $osub > 0, 'create storage with root_folder_path=/documents', $r['json'] ?? $r['body']);
$r = olist('/onedrivesub');
ocheck(($r['json']['code'] ?? 0) === 200 && onames($r) === ['keep.txt'], 'root_folder_path prefixes Graph paths', $r['json'] ?? $r['body']);
$r = oapi('POST', '/api/fs/get', ['path' => '/onedrivesub/keep.txt', 'password' => '']);
$g = $r['json']['data'] ?? [];
$dl = !empty($g['raw_url']) ? oreq('GET', (string) $g['raw_url'], null, [], null, true) : null;
ocheck(($r['json']['code'] ?? 0) === 200 && ($g['size'] ?? -1) === strlen('keep me') && $dl !== null && $dl['body'] === 'keep me', 'root_folder_path object download works', $r['json'] ?? $r['body']);

$badAddition = array_merge($addition, ['use_online_api' => false, 'client_id' => '', 'client_secret' => '']);
$r = oapi('POST', '/api/admin/storage/create', ['mount_path' => '/onedrivebad', 'order' => 53, 'driver' => 'Onedrive', 'addition' => json_encode($badAddition), 'disabled' => false]);
ocheck(($r['json']['code'] ?? 0) === 500 && str_contains((string) ($r['json']['message'] ?? ''), 'ClientID'), 'local OAuth mode requires client id/secret', $r['json'] ?? $r['body']);

$badAddition2 = array_merge($addition, ['refresh_token' => 'WRONG-REFRESH']);
$r = oapi('POST', '/api/admin/storage/create', ['mount_path' => '/onedrivebad2', 'order' => 54, 'driver' => 'Onedrive', 'addition' => json_encode($badAddition2), 'disabled' => false]);
ocheck(($r['json']['code'] ?? 0) === 500 && str_contains((string) ($r['json']['message'] ?? ''), 'invalid refresh token'), 'bad refresh token rejected during init', $r['json'] ?? $r['body']);

// details via direct driver call
require_once __DIR__ . '/../src/autoload.php';
$driver = new \OpenList\Driver\OneDriveDriver();
$driver->init(['addition' => json_encode($addition)]);
$details = $driver->details();
ocheck(is_array($details) && ($details['total_space'] ?? 0) === 10 * 1024 * 1024 * 1024 && ($details['used_space'] ?? 0) > 0, 'driver details() returns drive quota', $details);

ocleanupStorages($mounts);
ocheck(true, 'cleanup storages');
@unlink($stateFile);
echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
