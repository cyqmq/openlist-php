<?php

declare(strict_types=1);

/**
 * End-to-end test for the YandexDisk driver against tests/mock_yandex.php.
 *
 * Usage: php tests/yandex_smoke.php [base] [admin_password] [mock_base]
 * Defaults: http://127.0.0.1:5245 admin123 http://127.0.0.1:5250
 * Mock state dir comes from MOCK_YANDEX_STATE (default sys temp/openlist-php-mock-yandex).
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$mockBase = rtrim($argv[3] ?? 'http://127.0.0.1:5250', '/');
$stateDir = getenv('MOCK_YANDEX_STATE') ?: (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-mock-yandex');
$stateFile = $stateDir . DIRECTORY_SEPARATOR . 'state.json';

$passed = 0;
$failed = 0;
function ycheck(bool $cond, string $label, mixed $debug = null): void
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
function yreq(string $method, string $url, mixed $json = null, array $headers = [], ?string $raw = null, bool $follow = false): array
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
        CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $list,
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
function ylogin(string $baseUrl, string $password): string
{
    $r = yreq('POST', $baseUrl . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $password . '-https://github.com/alist-org/alist')]);
    return (string) ($r['json']['data']['token'] ?? '');
}
function yapi(string $method, string $path, mixed $json = null, array $headers = [], ?string $raw = null): array
{
    global $base, $token;
    $headers['Authorization'] = $token;
    return yreq($method, $base . $path, $json, $headers, $raw);
}
function ystate(): array
{
    global $stateFile;
    if (!is_file($stateFile)) {
        return ['objects' => [], 'renew_count' => 0];
    }
    $d = json_decode((string) @file_get_contents($stateFile), true);
    if (!is_array($d)) {
        return ['objects' => [], 'renew_count' => 0];
    }
    $d['objects'] = is_array($d['objects'] ?? null) ? $d['objects'] : [];
    $d['renew_count'] = (int) ($d['renew_count'] ?? 0);
    return $d;
}
function ywait(callable $cond, float $timeout = 25.0): bool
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
function ylist(string $path): array
{
    return yapi('POST', '/api/fs/list', ['path' => $path, 'password' => '', 'refresh' => true, 'page' => 1, 'per_page' => 0]);
}
function ynames(array $resp): array
{
    $names = array_column($resp['json']['data']['content'] ?? [], 'name');
    sort($names);
    return $names;
}
function yfile(array $objects, string $path): ?string
{
    if (!isset($objects[$path]) || ($objects[$path]['type'] ?? '') !== 'file') {
        return null;
    }
    return base64_decode((string) ($objects[$path]['content'] ?? ''));
}
function ycleanupStorages(array $mounts): void
{
    foreach (yapi('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
        if (in_array($s['mount_path'] ?? '', $mounts, true)) {
            yapi('POST', '/api/admin/storage/delete?id=' . $s['id']);
        }
    }
}

$token = ylogin($base, $adminPassword);
ycheck($token !== '', 'admin login');
if ($token === '') {
    exit(1);
}
@mkdir($stateDir, 0777, true);
@unlink($stateFile);
$mounts = ['/yandex', '/yandexsub', '/yandexbad', '/yandexbad2'];
ycleanupStorages($mounts);
ycheck(true, 'reset mock Yandex state');

$r = yapi('GET', '/api/admin/driver/names');
ycheck(in_array('YandexDisk', $r['json']['data'] ?? [], true), 'driver/names includes YandexDisk', $r['json'] ?? $r['body']);

$addition = [
    'root_folder_path' => '/',
    'refresh_token' => 'REFRESH-TOKEN-A',
    'order_by' => 'name',
    'order_direction' => 'asc',
    'use_online_api' => true,
    'api_url_address' => $mockBase . '/renewapi',
    'client_id' => '',
    'client_secret' => '',
    'api_base' => $mockBase . '/v1/disk/resources',
];
$r = yapi('POST', '/api/admin/storage/create', ['mount_path' => '/yandex', 'order' => 40, 'driver' => 'YandexDisk', 'addition' => json_encode($addition), 'disabled' => false]);
$yid = (int) ($r['json']['data']['id'] ?? 0);
$st = ystate();
ycheck(($r['json']['code'] ?? 0) === 200 && $yid > 0 && $st['renew_count'] === 1, 'create YandexDisk storage; init refreshes token via online API', ['resp' => $r['json'] ?? $r['body'], 'renew' => $st['renew_count']]);

echo "== Read / token retry ==\n";
$r = ylist('/yandex');
$st = ystate();
ycheck(($r['json']['code'] ?? 0) === 200 && $r['json']['data']['content'] === [] && ($r['json']['data']['provider'] ?? '') === 'YandexDisk' && $st['renew_count'] === 2, 'first API call gets UnauthorizedError, refreshes token and retries', ['resp' => $r['json'] ?? $r['body'], 'renew' => $st['renew_count']]);

$r = yreq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/yandex/hello.txt'), 'Overwrite' => 'true', 'Content-Type' => 'text/plain'], 'hello yandex');
$st = ystate();
ycheck(($r['json']['code'] ?? 0) === 200 && yfile($st['objects'], '/hello.txt') === 'hello yandex', 'PUT uploads via /upload link to target URL', ['resp' => $r['json'] ?? $r['body'], 'keys' => array_keys($st['objects'])]);

$r = ylist('/yandex');
$items = [];
foreach ($r['json']['data']['content'] ?? [] as $it) {
    $items[$it['name']] = $it;
}
ycheck(($r['json']['code'] ?? 0) === 200 && ynames($r) === ['hello.txt'] && ($items['hello.txt']['size'] ?? -1) === 12 && ($items['hello.txt']['is_dir'] ?? true) === false, 'list returns uploaded file metadata', $r['json'] ?? $r['body']);

$r = yapi('POST', '/api/fs/get', ['path' => '/yandex/hello.txt', 'password' => '']);
$g = $r['json']['data'] ?? [];
$rawUrl = (string) ($g['raw_url'] ?? '');
$dl = $rawUrl !== '' ? yreq('GET', $rawUrl, null, [], null, true) : null;
ycheck(($r['json']['code'] ?? 0) === 200 && ($g['size'] ?? -1) === 12 && ($g['provider'] ?? '') === 'YandexDisk' && $dl !== null && $dl['body'] === 'hello yandex', 'fs/get resolves download link and content is fetchable', ['resp' => $r['json'] ?? $r['body'], 'raw_url' => $rawUrl, 'dl' => $dl]);

echo "== Directories and write operations ==\n";
$r = yapi('POST', '/api/fs/mkdir', ['path' => '/yandex/docs']);
$st = ystate();
ycheck(($r['json']['code'] ?? 0) === 200 && isset($st['objects']['/docs']) && ($st['objects']['/docs']['type'] ?? '') === 'dir', 'fs/mkdir creates directory via PUT resource', $r['json'] ?? $r['body']);
$r = ylist('/yandex');
ycheck(ynames($r) === ['docs', 'hello.txt'], 'root listing shows docs + hello.txt', $r['json'] ?? $r['body']);

$r = yreq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/yandex/docs/nested.txt'), 'Overwrite' => 'true', 'Content-Type' => 'text/plain'], 'nested yandex');
$st = ystate();
ycheck(($r['json']['code'] ?? 0) === 200 && yfile($st['objects'], '/docs/nested.txt') === 'nested yandex', 'upload inside subdirectory', $r['json'] ?? $r['body']);
$r = ylist('/yandex/docs');
ycheck(ynames($r) === ['nested.txt'], 'listing subdirectory returns nested.txt', $r['json'] ?? $r['body']);

$r = yapi('POST', '/api/fs/rename', ['path' => '/yandex/docs/nested.txt', 'name' => 'renamed.txt', 'overwrite' => false]);
$st = ystate();
ycheck(($r['json']['code'] ?? 0) === 200 && yfile($st['objects'], '/docs/renamed.txt') === 'nested yandex' && !isset($st['objects']['/docs/nested.txt']), 'fs/rename calls Yandex /move with new path', ['resp' => $r['json'] ?? $r['body'], 'keys' => array_keys($st['objects'])]);
$r = yapi('POST', '/api/fs/get', ['path' => '/yandex/docs/nested.txt', 'password' => '']);
ycheck(($r['json']['code'] ?? 0) === 500, 'old path not found after rename', $r['json'] ?? $r['body']);

// copy file via async task
$r = yapi('POST', '/api/fs/copy', ['src_dir' => '/yandex/docs', 'dst_dir' => '/yandex', 'names' => ['renamed.txt'], 'overwrite' => true, 'skip_existing' => false, 'merge' => false]);
ycheck(($r['json']['code'] ?? 0) === 200 && count($r['json']['data']['tasks'] ?? []) === 1, 'fs/copy creates background task for Yandex copy', $r['json'] ?? $r['body']);
$ok = ywait(static fn (): bool => yfile(ystate()['objects'], '/renamed.txt') === 'nested yandex');
ycheck($ok, 'copy task materialises /renamed.txt via /copy API', ystate());
$r = ylist('/yandex');
ycheck(ynames($r) === ['docs', 'hello.txt', 'renamed.txt'], 'root listing shows copied file', $r['json'] ?? $r['body']);

// move file via async task
$r = yapi('POST', '/api/fs/remove', ['dir' => '/yandex', 'names' => ['renamed.txt']]);
ycheck(($r['json']['code'] ?? 0) === 200 && !isset(ystate()['objects']['/renamed.txt']), 'fs/remove deletes file via DELETE resource', $r['json'] ?? $r['body']);
$r = yapi('POST', '/api/fs/move', ['src_dir' => '/yandex/docs', 'dst_dir' => '/yandex', 'names' => ['renamed.txt'], 'overwrite' => true]);
ycheck(($r['json']['code'] ?? 0) === 200 && count($r['json']['data']['tasks'] ?? []) === 1, 'fs/move creates background task for Yandex move', $r['json'] ?? $r['body']);
$ok = ywait(static fn (): bool => yfile(ystate()['objects'], '/renamed.txt') === 'nested yandex' && !isset(ystate()['objects']['/docs/renamed.txt']));
ycheck($ok, 'move task moves file back to root', ystate());

echo "== Directory copy / rename / remove ==\n";
yreq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/yandex/docs/keep.txt'), 'Overwrite' => 'true', 'Content-Type' => 'text/plain'], 'keep me');
yapi('POST', '/api/fs/mkdir', ['path' => '/yandex/backup']);
$r = yapi('POST', '/api/fs/copy', ['src_dir' => '/yandex', 'dst_dir' => '/yandex/backup', 'names' => ['docs'], 'overwrite' => true, 'skip_existing' => false, 'merge' => false]);
ycheck(($r['json']['code'] ?? 0) === 200 && count($r['json']['data']['tasks'] ?? []) === 1, 'fs/copy creates task for directory copy', $r['json'] ?? $r['body']);
$ok = ywait(static fn (): bool => yfile(ystate()['objects'], '/backup/docs/keep.txt') === 'keep me');
ycheck($ok, 'directory copy duplicates subtree via /copy API', ystate());
$r = ylist('/yandex/backup/docs');
ycheck(ynames($r) === ['keep.txt'], 'copied directory lists keep.txt', $r['json'] ?? $r['body']);

$r = yapi('POST', '/api/fs/rename', ['path' => '/yandex/docs', 'name' => 'documents', 'overwrite' => false]);
$st = ystate();
ycheck(($r['json']['code'] ?? 0) === 200 && yfile($st['objects'], '/documents/keep.txt') === 'keep me' && !isset($st['objects']['/docs']), 'directory rename moves subtree', ['resp' => $r['json'] ?? $r['body'], 'keys' => array_keys($st['objects'])]);
$r = ylist('/yandex');
ycheck(ynames($r) === ['backup', 'documents', 'hello.txt', 'renamed.txt'], 'root listing reflects renamed directory', $r['json'] ?? $r['body']);

$r = yapi('POST', '/api/fs/remove', ['dir' => '/yandex', 'names' => ['hello.txt', 'backup']]);
$st = ystate();
$backupKeys = array_values(array_filter(array_keys($st['objects']), static fn (string $k): bool => str_starts_with($k, '/backup')));
ycheck(($r['json']['code'] ?? 0) === 200 && !isset($st['objects']['/hello.txt']) && $backupKeys === [] && isset($st['objects']['/documents/keep.txt']), 'remove deletes file and recursively deletes directory, keeps sibling', ['resp' => $r['json'] ?? $r['body'], 'keys' => array_keys($st['objects'])]);

echo "== root_folder_path + error cases ==\n";
$subAddition = array_merge($addition, ['root_folder_path' => '/documents']);
$r = yapi('POST', '/api/admin/storage/create', ['mount_path' => '/yandexsub', 'order' => 41, 'driver' => 'YandexDisk', 'addition' => json_encode($subAddition), 'disabled' => false]);
$ysub = (int) ($r['json']['data']['id'] ?? 0);
ycheck(($r['json']['code'] ?? 0) === 200 && $ysub > 0, 'create storage with root_folder_path=/documents', $r['json'] ?? $r['body']);
$r = ylist('/yandexsub');
ycheck(($r['json']['code'] ?? 0) === 200 && ynames($r) === ['keep.txt'], 'root_folder_path prefixes API paths', $r['json'] ?? $r['body']);
$r = yapi('POST', '/api/fs/get', ['path' => '/yandexsub/keep.txt', 'password' => '']);
$g = $r['json']['data'] ?? [];
$dl = !empty($g['raw_url']) ? yreq('GET', (string) $g['raw_url'], null, [], null, true) : null;
ycheck(($r['json']['code'] ?? 0) === 200 && ($g['size'] ?? -1) === strlen('keep me') && $dl !== null && $dl['body'] === 'keep me', 'root_folder_path object download works', $r['json'] ?? $r['body']);

$badAddition = array_merge($addition, ['use_online_api' => false, 'client_id' => '', 'client_secret' => '']);
$r = yapi('POST', '/api/admin/storage/create', ['mount_path' => '/yandexbad', 'order' => 42, 'driver' => 'YandexDisk', 'addition' => json_encode($badAddition), 'disabled' => false]);
ycheck(($r['json']['code'] ?? 0) === 500 && str_contains((string) ($r['json']['message'] ?? ''), 'ClientID'), 'local OAuth mode requires client id/secret', $r['json'] ?? $r['body']);

$badAddition2 = array_merge($addition, ['refresh_token' => 'WRONG-REFRESH']);
$r = yapi('POST', '/api/admin/storage/create', ['mount_path' => '/yandexbad2', 'order' => 43, 'driver' => 'YandexDisk', 'addition' => json_encode($badAddition2), 'disabled' => false]);
ycheck(($r['json']['code'] ?? 0) === 500 && str_contains((string) ($r['json']['message'] ?? ''), 'invalid refresh token'), 'bad refresh token rejected during init', $r['json'] ?? $r['body']);

ycleanupStorages($mounts);
ycheck(true, 'cleanup storages');
@unlink($stateFile);
echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
