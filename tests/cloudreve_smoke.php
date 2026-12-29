<?php

declare(strict_types=1);

/**
 * End-to-end test for the Cloudreve (V3 API) driver against tests/mock_cloudreve.php.
 *
 * Usage: php tests/cloudreve_smoke.php [base] [admin_password] [mock_base]
 * Defaults: http://127.0.0.1:5245 admin123 http://127.0.0.1:5252
 * Mock state dir comes from MOCK_CLOUDREVE_STATE (default sys temp/openlist-php-mock-cloudreve).
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$mockBase = rtrim($argv[3] ?? 'http://127.0.0.1:5252', '/');
$stateDir = getenv('MOCK_CLOUDREVE_STATE') ?: (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-mock-cloudreve');
$stateFile = $stateDir . DIRECTORY_SEPARATOR . 'state.json';

$passed = 0;
$failed = 0;
function ccheck(bool $cond, string $label, mixed $debug = null): void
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
function creq(string $method, string $url, mixed $json = null, array $headers = [], ?string $raw = null, bool $follow = false): array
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
function clogin(string $baseUrl, string $password): string
{
    $r = creq('POST', $baseUrl . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $password . '-https://github.com/alist-org/alist')]);
    return (string) ($r['json']['data']['token'] ?? '');
}
function capi(string $method, string $path, mixed $json = null, array $headers = [], ?string $raw = null): array
{
    global $base, $token;
    $headers['Authorization'] = $token;
    return creq($method, $base . $path, $json, $headers, $raw);
}
function cstate(): array
{
    global $stateFile;
    if (!is_file($stateFile)) {
        return ['objects' => [], 'sessions' => [], 'login_count' => 0];
    }
    $d = json_decode((string) @file_get_contents($stateFile), true);
    if (!is_array($d)) {
        return ['objects' => [], 'sessions' => [], 'login_count' => 0];
    }
    $d['objects'] = is_array($d['objects'] ?? null) ? $d['objects'] : [];
    $d['sessions'] = is_array($d['sessions'] ?? null) ? $d['sessions'] : [];
    $d['login_count'] = (int) ($d['login_count'] ?? 0);
    return $d;
}
function cwait(callable $cond, float $timeout = 25.0): bool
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
function clist(string $path): array
{
    return capi('POST', '/api/fs/list', ['path' => $path, 'password' => '', 'refresh' => true, 'page' => 1, 'per_page' => 0]);
}
function cnames(array $resp): array
{
    $names = array_column($resp['json']['data']['content'] ?? [], 'name');
    sort($names);
    return $names;
}
function cfile(array $objects, string $path): ?string
{
    if (!isset($objects[$path]) || ($objects[$path]['type'] ?? '') !== 'file') {
        return null;
    }
    return base64_decode((string) ($objects[$path]['content'] ?? ''));
}
function ccleanupStorages(array $mounts): void
{
    foreach (capi('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
        if (in_array($s['mount_path'] ?? '', $mounts, true)) {
            capi('POST', '/api/admin/storage/delete?id=' . $s['id']);
        }
    }
}

$token = clogin($base, $adminPassword);
ccheck($token !== '', 'admin login');
if ($token === '') {
    exit(1);
}
@mkdir($stateDir, 0777, true);
@unlink($stateFile);
$mounts = ['/cloudreve', '/cloudrevethumb', '/cloudrevsub', '/cloudrevebad'];
ccleanupStorages($mounts);
ccheck(true, 'reset mock Cloudreve state');

$r = capi('GET', '/api/admin/driver/names');
ccheck(in_array('Cloudreve', $r['json']['data'] ?? [], true), 'driver/names includes Cloudreve', $r['json'] ?? $r['body']);

$addition = [
    'root_folder_path' => '/',
    'address' => $mockBase,
    'username' => 'clouduser',
    'password' => 'cloudpass',
    'cookie' => 'EXPIRED-COOKIE',
    'custom_ua' => '',
    'enable_thumb_and_folder_size' => false,
];
$r = capi('POST', '/api/admin/storage/create', ['mount_path' => '/cloudreve', 'order' => 60, 'driver' => 'Cloudreve', 'addition' => json_encode($addition), 'disabled' => false]);
$cid = (int) ($r['json']['data']['id'] ?? 0);
$st = cstate();
ccheck(($r['json']['code'] ?? 0) === 200 && $cid > 0 && $st['login_count'] === 0, 'create Cloudreve storage with pre-set cookie (skips login during init)', ['resp' => $r['json'] ?? $r['body'], 'state' => $st]);

echo "== Read / 401 re-login ==\n";
$r = clist('/cloudreve');
$st = cstate();
ccheck(($r['json']['code'] ?? 0) === 200 && $r['json']['data']['content'] === [] && ($r['json']['data']['provider'] ?? '') === 'Cloudreve' && $st['login_count'] === 1, 'first API call gets code 401, logs in, updates cookie and retries', ['resp' => $r['json'] ?? $r['body'], 'logins' => $st['login_count']]);

$r = creq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/cloudreve/hello.txt'), 'Overwrite' => 'true', 'Content-Type' => 'text/plain'], 'hello cloudreve');
$st = cstate();
ccheck(($r['json']['code'] ?? 0) === 200 && cfile($st['objects'], '/hello.txt') === 'hello cloudreve' && ($st['sessions'] ?? []) === [], 'PUT uploads via local policy (2 chunks at 8-byte mock chunk size)', ['resp' => $r['json'] ?? $r['body'], 'keys' => array_keys($st['objects']), 'sessions' => count($st['sessions'] ?? [])]);

$r = clist('/cloudreve');
$items = [];
foreach ($r['json']['data']['content'] ?? [] as $it) {
    $items[$it['name']] = $it;
}
ccheck(($r['json']['code'] ?? 0) === 200 && cnames($r) === ['hello.txt'] && ($items['hello.txt']['size'] ?? -1) === 15 && ($items['hello.txt']['is_dir'] ?? true) === false, 'list returns uploaded file metadata', $r['json'] ?? $r['body']);

$r = capi('POST', '/api/fs/get', ['path' => '/cloudreve/hello.txt', 'password' => '']);
$g = $r['json']['data'] ?? [];
$rawUrl = (string) ($g['raw_url'] ?? '');
$dl = $rawUrl !== '' ? creq('GET', $rawUrl, null, [], null, true) : null;
ccheck(($r['json']['code'] ?? 0) === 200 && ($g['size'] ?? -1) === 15 && ($g['provider'] ?? '') === 'Cloudreve' && $dl !== null && $dl['body'] === 'hello cloudreve', 'fs/get returns download link and content is fetchable', ['resp' => $r['json'] ?? $r['body'], 'raw_url' => $rawUrl, 'dl' => $dl]);

echo "== Directories and write operations ==\n";
$r = capi('POST', '/api/fs/mkdir', ['path' => '/cloudreve/docs']);
$st = cstate();
ccheck(($r['json']['code'] ?? 0) === 200 && isset($st['objects']['/docs']) && ($st['objects']['/docs']['type'] ?? '') === 'dir', 'fs/mkdir creates directory via PUT /directory', $r['json'] ?? $r['body']);
$r = clist('/cloudreve');
ccheck(cnames($r) === ['docs', 'hello.txt'], 'root listing shows docs + hello.txt', $r['json'] ?? $r['body']);

$r = creq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/cloudreve/docs/nested.txt'), 'Overwrite' => 'true', 'Content-Type' => 'text/plain'], 'nested cloudreve');
$st = cstate();
ccheck(($r['json']['code'] ?? 0) === 200 && cfile($st['objects'], '/docs/nested.txt') === 'nested cloudreve', 'upload inside subdirectory', $r['json'] ?? $r['body']);
$r = clist('/cloudreve/docs');
ccheck(cnames($r) === ['nested.txt'], 'listing subdirectory returns nested.txt', $r['json'] ?? $r['body']);

$r = capi('POST', '/api/fs/rename', ['path' => '/cloudreve/docs/nested.txt', 'name' => 'renamed.txt', 'overwrite' => false]);
$st = cstate();
ccheck(($r['json']['code'] ?? 0) === 200 && cfile($st['objects'], '/docs/renamed.txt') === 'nested cloudreve' && !isset($st['objects']['/docs/nested.txt']), 'fs/rename sends PATCH /object/rename', ['resp' => $r['json'] ?? $r['body'], 'keys' => array_keys($st['objects'])]);
$r = capi('POST', '/api/fs/get', ['path' => '/cloudreve/docs/nested.txt', 'password' => '']);
ccheck(($r['json']['code'] ?? 0) === 500, 'old path not found after rename', $r['json'] ?? $r['body']);

$r = capi('POST', '/api/fs/copy', ['src_dir' => '/cloudreve/docs', 'dst_dir' => '/cloudreve', 'names' => ['renamed.txt'], 'overwrite' => true, 'skip_existing' => false, 'merge' => false]);
ccheck(($r['json']['code'] ?? 0) === 200 && count($r['json']['data']['tasks'] ?? []) === 1, 'fs/copy creates background task for Cloudreve copy', $r['json'] ?? $r['body']);
$ok = cwait(static fn (): bool => cfile(cstate()['objects'], '/renamed.txt') === 'nested cloudreve');
ccheck($ok, 'copy task materialises /renamed.txt via POST /object/copy', cstate());
$r = clist('/cloudreve');
ccheck(cnames($r) === ['docs', 'hello.txt', 'renamed.txt'], 'root listing shows copied file', $r['json'] ?? $r['body']);

$r = capi('POST', '/api/fs/remove', ['dir' => '/cloudreve', 'names' => ['renamed.txt']]);
ccheck(($r['json']['code'] ?? 0) === 200 && !isset(cstate()['objects']['/renamed.txt']), 'fs/remove deletes file via DELETE /object', $r['json'] ?? $r['body']);
$r = capi('POST', '/api/fs/move', ['src_dir' => '/cloudreve/docs', 'dst_dir' => '/cloudreve', 'names' => ['renamed.txt'], 'overwrite' => true]);
ccheck(($r['json']['code'] ?? 0) === 200 && count($r['json']['data']['tasks'] ?? []) === 1, 'fs/move creates background task for Cloudreve move', $r['json'] ?? $r['body']);
$ok = cwait(static fn (): bool => cfile(cstate()['objects'], '/renamed.txt') === 'nested cloudreve' && !isset(cstate()['objects']['/docs/renamed.txt']));
ccheck($ok, 'move task moves file via PATCH /object action=move', cstate());

echo "== Directory copy / rename / remove + empty file ==\n";
creq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/cloudreve/docs/keep.txt'), 'Overwrite' => 'true', 'Content-Type' => 'text/plain'], 'keep me');
capi('POST', '/api/fs/mkdir', ['path' => '/cloudreve/backup']);
$r = capi('POST', '/api/fs/copy', ['src_dir' => '/cloudreve', 'dst_dir' => '/cloudreve/backup', 'names' => ['docs'], 'overwrite' => true, 'skip_existing' => false, 'merge' => false]);
ccheck(($r['json']['code'] ?? 0) === 200 && count($r['json']['data']['tasks'] ?? []) === 1, 'fs/copy creates task for directory copy', $r['json'] ?? $r['body']);
$ok = cwait(static fn (): bool => cfile(cstate()['objects'], '/backup/docs/keep.txt') === 'keep me');
ccheck($ok, 'directory copy duplicates subtree', cstate());
$r = clist('/cloudreve/backup/docs');
ccheck(cnames($r) === ['keep.txt'], 'copied directory lists keep.txt', $r['json'] ?? $r['body']);

$r = capi('POST', '/api/fs/rename', ['path' => '/cloudreve/docs', 'name' => 'documents', 'overwrite' => false]);
$st = cstate();
ccheck(($r['json']['code'] ?? 0) === 200 && cfile($st['objects'], '/documents/keep.txt') === 'keep me' && !isset($st['objects']['/docs']), 'directory rename moves subtree', ['resp' => $r['json'] ?? $r['body'], 'keys' => array_keys($st['objects'])]);

$r = creq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/cloudreve/empty.txt'), 'Overwrite' => 'true', 'Content-Type' => 'text/plain'], '');
$st = cstate();
ccheck(($r['json']['code'] ?? 0) === 200 && isset($st['objects']['/empty.txt']) && ($st['objects']['/empty.txt']['size'] ?? -1) === 0, 'zero-byte upload uses POST /file/create', ['resp' => $r['json'] ?? $r['body'], 'keys' => array_keys($st['objects'])]);

$r = capi('POST', '/api/fs/remove', ['dir' => '/cloudreve', 'names' => ['hello.txt', 'backup']]);
$st = cstate();
$backupKeys = array_values(array_filter(array_keys($st['objects']), static fn (string $k): bool => str_starts_with($k, '/backup')));
ccheck(($r['json']['code'] ?? 0) === 200 && !isset($st['objects']['/hello.txt']) && $backupKeys === [] && isset($st['objects']['/documents/keep.txt']), 'remove deletes file and recursively deletes directory, keeps sibling', ['resp' => $r['json'] ?? $r['body'], 'keys' => array_keys($st['objects'])]);

echo "== thumbnails + folder size / root_folder_path / errors ==\n";
$thumbAddition = array_merge($addition, ['cookie' => '', 'enable_thumb_and_folder_size' => true]);
$r = capi('POST', '/api/admin/storage/create', ['mount_path' => '/cloudrevethumb', 'order' => 61, 'driver' => 'Cloudreve', 'addition' => json_encode($thumbAddition), 'disabled' => false]);
$cthumb = (int) ($r['json']['data']['id'] ?? 0);
ccheck(($r['json']['code'] ?? 0) === 200 && $cthumb > 0, 'create storage with enable_thumb_and_folder_size and cookie login', $r['json'] ?? $r['body']);
$r = clist('/cloudrevethumb');
$items = [];
foreach ($r['json']['data']['content'] ?? [] as $it) {
    $items[$it['name']] = $it;
}
ccheck(($r['json']['code'] ?? 0) === 200 && ($items['documents']['size'] ?? -1) === strlen('keep me') && str_contains((string) ($items['documents']['thumb'] ?? ''), '/thumb-target?id='), 'folder size property and thumbnail Location are fetched', $r['json'] ?? $r['body']);

$subAddition = array_merge($addition, ['cookie' => '', 'root_folder_path' => '/documents']);
$r = capi('POST', '/api/admin/storage/create', ['mount_path' => '/cloudrevsub', 'order' => 62, 'driver' => 'Cloudreve', 'addition' => json_encode($subAddition), 'disabled' => false]);
$csub = (int) ($r['json']['data']['id'] ?? 0);
ccheck(($r['json']['code'] ?? 0) === 200 && $csub > 0, 'create storage with root_folder_path=/documents', $r['json'] ?? $r['body']);
$r = clist('/cloudrevsub');
ccheck(($r['json']['code'] ?? 0) === 200 && cnames($r) === ['keep.txt'], 'root_folder_path prefixes API paths', $r['json'] ?? $r['body']);
$r = capi('POST', '/api/fs/get', ['path' => '/cloudrevsub/keep.txt', 'password' => '']);
$g = $r['json']['data'] ?? [];
$dl = !empty($g['raw_url']) ? creq('GET', (string) $g['raw_url'], null, [], null, true) : null;
ccheck(($r['json']['code'] ?? 0) === 200 && ($g['size'] ?? -1) === strlen('keep me') && $dl !== null && $dl['body'] === 'keep me', 'root_folder_path object download works', $r['json'] ?? $r['body']);

$badAddition = array_merge($addition, ['cookie' => '', 'password' => 'wrong-password']);
$r = capi('POST', '/api/admin/storage/create', ['mount_path' => '/cloudrevebad', 'order' => 63, 'driver' => 'Cloudreve', 'addition' => json_encode($badAddition), 'disabled' => false]);
ccheck(($r['json']['code'] ?? 0) === 500 && str_contains((string) ($r['json']['message'] ?? ''), 'invalid credentials'), 'wrong Cloudreve credentials rejected during init', $r['json'] ?? $r['body']);

require_once __DIR__ . '/../src/autoload.php';
$driver = new \OpenList\Driver\CloudreveDriver();
$driver->init(['addition' => json_encode(array_merge($addition, ['cookie' => '']))]);
$details = $driver->details();
ccheck(is_array($details) && ($details['total_space'] ?? 0) === 10 * 1024 * 1024 * 1024 && ($details['used_space'] ?? 0) > 0, 'driver details() returns storage usage', $details);

ccleanupStorages($mounts);
ccheck(true, 'cleanup storages');
@unlink($stateFile);
echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
