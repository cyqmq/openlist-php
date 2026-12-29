<?php

declare(strict_types=1);

/**
 * End-to-end test for the "AList V3" storage driver: server A mounts server B
 * (both are this PHP port) through B's /api HTTP interface.
 *
 * Usage: php tests/alist_v3_smoke.php [base_a] [base_b] [admin_password]
 * Defaults: http://127.0.0.1:5245 http://127.0.0.1:5246 admin123
 * Requires two instances with fresh/independent data dirs.
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$baseB = rtrim($argv[2] ?? 'http://127.0.0.1:5246', '/');
$adminPassword = $argv[3] ?? 'admin123';
$fixtureB = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-fixture-b';

$passed = 0;
$failed = 0;
function vcheck(bool $cond, string $label, mixed $debug = null): void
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
function vreq(string $method, string $url, mixed $json = null, array $headers = [], ?string $raw = null, bool $follow = false): array
{
    $ch = curl_init($url);
    $rh = [];
    $h = $headers;
    foreach ($h as $k => $v) {
        $h[$k] = is_int($k) ? (string) $v : "$k: $v";
    }
    if ($json !== null) {
        $raw = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $h[] = 'Content-Type: application/json';
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $h,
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
function vlogin(string $baseUrl, string $password): string
{
    $r = vreq('POST', $baseUrl . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $password . '-https://github.com/alist-org/alist')]);
    return (string) ($r['json']['data']['token'] ?? '');
}
$tokenA = vlogin($base, $adminPassword);
$tokenB = vlogin($baseB, $adminPassword);
vcheck($tokenA !== '' && $tokenB !== '', 'admin login on both instances A and B');
if ($tokenA === '' || $tokenB === '') {
    exit(1);
}
function aapi(string $method, string $path, mixed $json = null, array $headers = [], ?string $raw = null): array
{
    global $base, $tokenA;
    $headers['Authorization'] = $tokenA;
    return vreq($method, $base . $path, $json, $headers, $raw);
}
function bapi(string $method, string $path, mixed $json = null, array $headers = [], ?string $raw = null): array
{
    global $baseB, $tokenB;
    $headers['Authorization'] = $tokenB;
    return vreq($method, $baseB . $path, $json, $headers, $raw);
}
function vrm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? vrm($p) : @unlink($p);
    }
    @rmdir($dir);
}
function vwait(callable $cond, float $timeout = 20.0): bool
{
    $deadline = microtime(true) + $timeout;
    do {
        if ($cond()) {
            return true;
        }
        usleep(200000);
    } while (microtime(true) < $deadline);
    return false;
}

// --- setup B: Local storage /local pointing at fixtureB ---------------------
vrm($fixtureB);
@mkdir($fixtureB . '/sub', 0777, true);
file_put_contents($fixtureB . '/hello.txt', 'hello from upstream B');
file_put_contents($fixtureB . '/sub/child.txt', 'child from B');
foreach (bapi('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/local') {
        bapi('POST', '/api/admin/storage/delete?id=' . $s['id']);
    }
}
$r = bapi('POST', '/api/admin/storage/create', ['mount_path' => '/local', 'order' => 0, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fixtureB, 'show_hidden' => true]), 'disabled' => false]);
vcheck(($r['json']['code'] ?? 0) === 200, 'B: create Local storage /local', $r['json'] ?? $r['body']);

// --- A: create "AList V3" storage pointing at B -----------------------------
foreach (aapi('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (in_array($s['mount_path'] ?? '', ['/alistv3', '/alistv3bad'], true)) {
        aapi('POST', '/api/admin/storage/delete?id=' . $s['id']);
    }
}
$addition = json_encode([
    'url' => $baseB, 'username' => 'admin', 'password' => $adminPassword, 'token' => '',
    'root_folder_path' => '/local', 'meta_password' => '',
    'pass_ip_to_upsteam' => true, 'pass_ua_to_upsteam' => true, 'forward_archive_requests' => true,
]);
$r = aapi('POST', '/api/admin/storage/create', ['mount_path' => '/alistv3', 'order' => 5, 'driver' => 'AList V3', 'addition' => $addition, 'disabled' => false]);
$aid = (int) ($r['json']['data']['id'] ?? 0);
vcheck(($r['json']['code'] ?? 0) === 200 && $aid > 0, 'A: create AList V3 storage (auto login to B during init)', $r['json'] ?? $r['body']);

$r = aapi('GET', '/api/admin/driver/names');
vcheck(in_array('AList V3', $r['json']['data'] ?? [], true), 'driver/names includes "AList V3"', $r['json'] ?? $r['body']);

// --- read ----------------------------------------------------------------
$r = aapi('POST', '/api/fs/list', ['path' => '/alistv3', 'password' => '', 'refresh' => false, 'page' => 1, 'per_page' => 0]);
$entries = [];
foreach ($r['json']['data']['content'] ?? [] as $it) {
    $entries[$it['name']] = $it;
}
vcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['provider'] ?? '') === 'AList V3' && isset($entries['hello.txt'], $entries['sub']) && $entries['hello.txt']['size'] === strlen('hello from upstream B') && $entries['sub']['is_dir'] === true, 'A lists B through the AList V3 driver', $r['json'] ?? $r['body']);

$r = aapi('POST', '/api/fs/get', ['path' => '/alistv3/hello.txt', 'password' => '']);
$g = $r['json']['data'] ?? [];
$raw = (string) ($g['raw_url'] ?? '');
vcheck(($r['json']['code'] ?? 0) === 200 && str_contains($raw, $baseB . '/p/local/hello.txt?sign=') && ($g['provider'] ?? '') === 'AList V3' && ($g['size'] ?? 0) === strlen('hello from upstream B'), 'A fs/get resolves raw_url from B /fs/get', $r['json'] ?? $r['body']);
$dl = vreq('GET', $raw);
vcheck($dl['status'] === 200 && $dl['body'] === 'hello from upstream B', 'raw_url from B downloads the real file', $dl['body']);

$r = aapi('POST', '/api/fs/list', ['path' => '/alistv3/sub', 'password' => '', 'refresh' => false, 'page' => 1, 'per_page' => 0]);
vcheck(array_column($r['json']['data']['content'] ?? [], 'name') === ['child.txt'], 'A lists nested directory on B', $r['json'] ?? $r['body']);

echo "== Write operations through AList V3 ==\n";
$r = vreq('PUT', $base . '/api/fs/put', null, ['Authorization' => $tokenA, 'File-Path' => rawurlencode('/alistv3/up.txt'), 'Overwrite' => 'true'], 'uploaded through alist_v3 driver');
vcheck(($r['json']['code'] ?? 0) === 200 && @file_get_contents($fixtureB . '/up.txt') === 'uploaded through alist_v3 driver', 'PUT uploads through AList V3 driver to B', $r['json'] ?? $r['body']);

$r = aapi('POST', '/api/fs/mkdir', ['path' => '/alistv3/newdir']);
vcheck(($r['json']['code'] ?? 0) === 200 && is_dir($fixtureB . '/newdir'), 'fs/mkdir creates directory on B', $r['json'] ?? $r['body']);

$r = aapi('POST', '/api/fs/rename', ['path' => '/alistv3/up.txt', 'name' => 'renamed.txt', 'overwrite' => false]);
vcheck(($r['json']['code'] ?? 0) === 200 && is_file($fixtureB . '/renamed.txt') && !file_exists($fixtureB . '/up.txt'), 'fs/rename renames file on B', $r['json'] ?? $r['body']);

// copy is async on A (A worker -> B /api/fs/copy -> B task -> B worker)
$r = aapi('POST', '/api/fs/copy', ['src_dir' => '/alistv3', 'dst_dir' => '/alistv3/newdir', 'names' => ['renamed.txt'], 'overwrite' => true]);
vcheck(($r['json']['code'] ?? 0) === 200 && count($r['json']['data']['tasks'] ?? []) === 1, 'A fs/copy creates a task for the remote copy', $r['json'] ?? $r['body']);
$ok = vwait(static fn () => is_file($fixtureB . '/newdir/renamed.txt'));
vcheck($ok && file_get_contents($fixtureB . '/newdir/renamed.txt') === 'uploaded through alist_v3 driver', 'copy task eventually materialises the file on B (B executes its own copy task)', ['exists' => $ok]);

$r = aapi('POST', '/api/fs/get', ['path' => '/alistv3/newdir/renamed.txt', 'password' => '']);
$g = $r['json']['data'] ?? [];
vcheck(($r['json']['code'] ?? 0) === 200 && ($g['name'] ?? '') === 'renamed.txt' && ($g['size'] ?? 0) === strlen('uploaded through alist_v3 driver'), 'copied file is readable through A', $r['json'] ?? $r['body']);

// remove the root renamed.txt first so the move below has no conflict (upstream move rejects existing destinations)
$r = aapi('POST', '/api/fs/remove', ['dir' => '/alistv3', 'names' => ['renamed.txt']]);
vcheck(($r['json']['code'] ?? 0) === 200 && !file_exists($fixtureB . '/renamed.txt'), 'fs/remove deletes root file on B before move', $r['json'] ?? $r['body']);

// move (A worker -> B /api/fs/move -> B task)
$r = aapi('POST', '/api/fs/move', ['src_dir' => '/alistv3/newdir', 'dst_dir' => '/alistv3', 'names' => ['renamed.txt'], 'overwrite' => true]);
vcheck(($r['json']['code'] ?? 0) === 200 && count($r['json']['data']['tasks'] ?? []) === 1, 'A fs/move creates a task for the remote move', $r['json'] ?? $r['body']);
$ok = vwait(static fn () => is_file($fixtureB . '/renamed.txt') && !file_exists($fixtureB . '/newdir/renamed.txt'));
vcheck($ok, 'move task eventually moves the file on B', ['exists' => $ok]);

$r = aapi('POST', '/api/fs/rename', ['path' => '/alistv3/renamed.txt', 'name' => 'final.txt', 'overwrite' => false]);
vcheck(($r['json']['code'] ?? 0) === 200 && is_file($fixtureB . '/final.txt') && !file_exists($fixtureB . '/renamed.txt'), 'rename after move works', $r['json'] ?? $r['body']);

// copy with different destination name (driver calls rename after copy)
$r = aapi('POST', '/api/fs/copy', ['src_dir' => '/alistv3', 'dst_dir' => '/alistv3/newdir', 'names' => ['final.txt'], 'overwrite' => true]);
$ok = vwait(static fn () => is_file($fixtureB . '/newdir/final.txt'));
vcheck($ok, 'second copy task queues on B', ['exists' => $ok]);

$r = aapi('POST', '/api/fs/remove', ['dir' => '/alistv3', 'names' => ['final.txt', 'newdir', 'hello.txt']]);
vcheck(($r['json']['code'] ?? 0) === 200 && !file_exists($fixtureB . '/final.txt') && !file_exists($fixtureB . '/newdir') && !file_exists($fixtureB . '/hello.txt') && is_file($fixtureB . '/sub/child.txt'), 'fs/remove deletes files/directories on B (recursive dir)', $r['json'] ?? $r['body']);

// wrong credentials -> storage creation / listing should fail
$badAddition = json_encode(['url' => $baseB, 'username' => 'admin', 'password' => 'definitely-wrong', 'root_folder_path' => '/']);
$r = aapi('POST', '/api/admin/storage/create', ['mount_path' => '/alistv3bad', 'order' => 6, 'driver' => 'AList V3', 'addition' => $badAddition, 'disabled' => false]);
$badId = (int) ($r['json']['data']['id'] ?? 0);
vcheck(($r['json']['code'] ?? 0) === 500, 'wrong upstream credentials rejected during storage init', $r['json'] ?? $r['body']);
if ($badId > 0) {
    aapi('POST', '/api/admin/storage/delete?id=' . $badId);
}

echo "== OpenList driver (same remote instance) ==\n";
$r = aapi('POST', '/api/admin/storage/create', ['mount_path' => '/openlist', 'order' => 7, 'driver' => 'OpenList', 'addition' => json_encode(['url' => $baseB, 'username' => 'admin', 'password' => $adminPassword, 'token' => '', 'root_folder_path' => '/local', 'meta_password' => '', 'pass_ip_to_upsteam' => true, 'pass_ua_to_upsteam' => true, 'forward_archive_requests' => true, 'pass_refresh_flag_to_upsteam' => false]), 'disabled' => false]);
$openId = (int) ($r['json']['data']['id'] ?? 0);
vcheck(($r['json']['code'] ?? 0) === 200 && $openId > 0, 'create OpenList storage pointing at B', $r['json'] ?? $r['body']);
$r = aapi('POST', '/api/fs/list', ['path' => '/openlist', 'password' => '', 'refresh' => true, 'page' => 1, 'per_page' => 0]);
vcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['provider'] ?? '') === 'OpenList' && in_array('sub', array_column($r['json']['data']['content'] ?? [], 'name'), true), 'OpenList driver lists upstream files with provider OpenList', $r['json'] ?? $r['body']);
$r = aapi('POST', '/api/fs/get', ['path' => '/openlist/sub/child.txt', 'password' => '']);
$g = $r['json']['data'] ?? [];
vcheck(($r['json']['code'] ?? 0) === 200 && ($g['provider'] ?? '') === 'OpenList' && str_contains((string) ($g['raw_url'] ?? ''), '/p/local/sub/child.txt'), 'OpenList driver fs/get resolves raw_url', $r['json'] ?? $r['body']);
aapi('POST', '/api/admin/storage/delete?id=' . $openId);

echo "== Cleanup ==\n";
aapi('POST', '/api/admin/storage/delete?id=' . $aid);
foreach (bapi('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/local') {
        bapi('POST', '/api/admin/storage/delete?id=' . $s['id']);
    }
}
vrm($fixtureB);
vcheck(!is_dir($fixtureB), 'cleanup complete');
echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
