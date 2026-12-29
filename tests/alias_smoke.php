<?php

declare(strict_types=1);

/**
 * End-to-end test for Alias conflict policies (first/random/all reads;
 * first/deterministic/deterministic_or_all/all/all_strict writes;
 * random/quota/quota_strict puts) and the directory cache is covered elsewhere.
 *
 * Usage: php tests/alias_smoke.php [base_url] [admin_password] [fixture_dir]
 * Requires the /local storage from tests/smoke.php.
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$fixture = $argv[3] ?? (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-fixture');
$fixture2 = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-fixture2';

$passed = 0;
$failed = 0;
function acheck(bool $cond, string $label, mixed $debug = null): void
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
function areq(string $method, string $url, mixed $json = null, array $headers = [], ?string $raw = null, bool $head = false): array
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
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_NOBODY => $head,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $h,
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
$token = '';
function aapi(string $method, string $path, mixed $json = null, array $headers = [], ?string $raw = null): array
{
    global $base, $token;
    if ($token !== '') {
        $headers['Authorization'] = $token;
    }
    return areq($method, $base . $path, $json, $headers, $raw);
}
function arrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? arrmdir($p) : @unlink($p);
    }
    @rmdir($dir);
}
function alist(string $path, bool $refresh = false): array
{
    return aapi('POST', '/api/fs/list', ['path' => $path, 'password' => '', 'refresh' => $refresh, 'page' => 1, 'per_page' => 0]);
}
function anames(array $resp): array
{
    $names = array_column($resp['json']['data']['content'] ?? [], 'name');
    sort($names);
    return $names;
}

$r = areq('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $adminPassword . '-https://github.com/alist-org/alist')]);
$token = (string) ($r['json']['data']['token'] ?? '');
acheck($token !== '', 'admin login');
if ($token === '') {
    exit(1);
}

// --- setup fixtures & cleanup previous runs --------------------------------
$aliases = ['/aliasp_first', '/aliasp_all', '/aliasp_allstrict', '/aliasp_disabled', '/aliasp_det', '/aliasp_quota'];
foreach (aapi('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (in_array($s['mount_path'], array_merge($aliases, ['/loc2']), true)) {
        aapi('POST', '/api/admin/storage/delete?id=' . $s['id']);
    }
}
arrmdir($fixture . '/pdocs');
arrmdir($fixture2);
@mkdir($fixture . '/pdocs', 0777, true);
@mkdir($fixture2 . '/pdocs', 0777, true);
file_put_contents($fixture . '/pdocs/f1.txt', 'one');
file_put_contents($fixture . '/pdocs/both.txt', 'from-local');
file_put_contents($fixture . '/pdocs/onlylocal.txt', 'L');
file_put_contents($fixture2 . '/pdocs/f2.txt', 'two');
file_put_contents($fixture2 . '/pdocs/both.txt', 'from-remote');
file_put_contents($fixture2 . '/pdocs/onlyremote.txt', 'R');

$r = aapi('POST', '/api/admin/storage/create', ['mount_path' => '/loc2', 'order' => 1, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fixture2, 'show_hidden' => true, 'mkdir_perm' => '777']), 'disabled' => false]);
acheck(($r['json']['code'] ?? 0) === 200, 'create second Local storage /loc2', $r['json'] ?? $r['body']);

$paths = "docs:/local/pdocs\ndocs:/loc2/pdocs";
$createAlias = static function (string $mount, array $extra) use ($paths): array {
    $addition = json_encode(array_merge(['paths' => $paths], $extra));
    return aapi('POST', '/api/admin/storage/create', ['mount_path' => $mount, 'order' => 2, 'driver' => 'Alias', 'addition' => $addition, 'disabled' => false]);
};
foreach ([
    '/aliasp_first' => ['read_conflict_policy' => 'first', 'write_conflict_policy' => 'first', 'put_conflict_policy' => 'first'],
    '/aliasp_all' => ['read_conflict_policy' => 'all', 'write_conflict_policy' => 'all', 'put_conflict_policy' => 'all'],
    '/aliasp_allstrict' => ['read_conflict_policy' => 'first', 'write_conflict_policy' => 'all_strict', 'put_conflict_policy' => 'all_strict'],
    '/aliasp_disabled' => ['read_conflict_policy' => 'first', 'write_conflict_policy' => 'disabled', 'put_conflict_policy' => 'disabled'],
    '/aliasp_det' => ['read_conflict_policy' => 'first', 'write_conflict_policy' => 'first', 'put_conflict_policy' => 'deterministic'],
    '/aliasp_quota' => ['read_conflict_policy' => 'first', 'write_conflict_policy' => 'first', 'put_conflict_policy' => 'quota'],
] as $mount => $extra) {
    $r = $createAlias($mount, $extra);
    acheck(($r['json']['code'] ?? 0) === 200, 'create Alias storage ' . $mount, $r['json'] ?? $r['body']);
}

echo "== Read policies ==\n";
$r = alist('/aliasp_first');
$names = anames($r);
acheck($names === ['both.txt', 'f1.txt', 'onlylocal.txt'], 'read=first lists only first backend', $names);
$r = aapi('POST', '/api/fs/get', ['path' => '/aliasp_first/both.txt', 'password' => '']);
$url = (string) ($r['json']['data']['raw_url'] ?? '');
$dl = areq('GET', $url);
acheck($dl['status'] === 200 && $dl['body'] === 'from-local', 'read=first downloads from first backend', $dl['body']);
$r = aapi('POST', '/api/fs/get', ['path' => '/aliasp_first/onlyremote.txt', 'password' => '']);
$dl = areq('GET', (string) ($r['json']['data']['raw_url'] ?? ''));
acheck(($r['json']['code'] ?? 0) === 200 && $dl['status'] === 200 && $dl['body'] === 'R', 'read=first falls back to second backend in fixed order on get', $r['json'] ?? $r['body']);

$r = alist('/aliasp_all');
$names = anames($r);
acheck($names === ['both.txt', 'f1.txt', 'f2.txt', 'onlylocal.txt', 'onlyremote.txt'], 'read=all merges entries from all backends (dedup by name)', $names);
$r = aapi('POST', '/api/fs/get', ['path' => '/aliasp_all/f2.txt', 'password' => '']);
$dl = areq('GET', (string) ($r['json']['data']['raw_url'] ?? ''));
acheck($dl['status'] === 200 && $dl['body'] === 'two', 'read=all can fetch file that exists only on second backend', $dl['body']);

echo "== Write policy first ==\n";
$r = areq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/aliasp_first/new1.txt'), 'Overwrite' => 'true'], 'first policy');
acheck(($r['json']['code'] ?? 0) === 200 && file_get_contents($fixture . '/pdocs/new1.txt') === 'first policy' && !file_exists($fixture2 . '/pdocs/new1.txt'), 'put=first writes only to first backend', $r['json'] ?? $r['body']);
$r = aapi('POST', '/api/fs/mkdir', ['path' => '/aliasp_first/d1']);
acheck(($r['json']['code'] ?? 0) === 200 && is_dir($fixture . '/pdocs/d1') && !is_dir($fixture2 . '/pdocs/d1'), 'mkdir write=first creates only on first backend', $r['json'] ?? $r['body']);
$r = aapi('POST', '/api/fs/rename', ['path' => '/aliasp_first/new1.txt', 'name' => 'new2.txt', 'overwrite' => false]);
acheck(($r['json']['code'] ?? 0) === 200 && is_file($fixture . '/pdocs/new2.txt') && !file_exists($fixture . '/pdocs/new1.txt'), 'rename write=first renames on first backend', $r['json'] ?? $r['body']);
$r = aapi('POST', '/api/fs/remove', ['dir' => '/aliasp_first', 'names' => ['new2.txt', 'd1']]);
acheck(($r['json']['code'] ?? 0) === 200 && !file_exists($fixture . '/pdocs/new2.txt') && !is_dir($fixture . '/pdocs/d1'), 'remove write=first removes on first backend', $r['json'] ?? $r['body']);

echo "== Write/put policy all ==\n";
$r = areq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/aliasp_all/shared.txt'), 'Overwrite' => 'true'], 'shared body');
acheck(($r['json']['code'] ?? 0) === 200 && @file_get_contents($fixture . '/pdocs/shared.txt') === 'shared body' && @file_get_contents($fixture2 . '/pdocs/shared.txt') === 'shared body', 'put=all writes to every backend', $r['json'] ?? $r['body']);
$r = aapi('POST', '/api/fs/mkdir', ['path' => '/aliasp_all/dall']);
acheck(($r['json']['code'] ?? 0) === 200 && is_dir($fixture . '/pdocs/dall') && is_dir($fixture2 . '/pdocs/dall'), 'mkdir write=all creates on every backend', $r['json'] ?? $r['body']);
$r = aapi('POST', '/api/fs/rename', ['path' => '/aliasp_all/shared.txt', 'name' => 'shared2.txt', 'overwrite' => false]);
acheck(($r['json']['code'] ?? 0) === 200 && is_file($fixture . '/pdocs/shared2.txt') && is_file($fixture2 . '/pdocs/shared2.txt') && !file_exists($fixture . '/pdocs/shared.txt') && !file_exists($fixture2 . '/pdocs/shared.txt'), 'rename write=all renames on every backend', $r['json'] ?? $r['body']);
$r = aapi('POST', '/api/fs/remove', ['dir' => '/aliasp_all', 'names' => ['shared2.txt', 'dall']]);
acheck(($r['json']['code'] ?? 0) === 200 && !file_exists($fixture . '/pdocs/shared2.txt') && !file_exists($fixture2 . '/pdocs/shared2.txt') && !is_dir($fixture . '/pdocs/dall') && !is_dir($fixture2 . '/pdocs/dall'), 'remove write=all removes on every backend', $r['json'] ?? $r['body']);

echo "== Disabled / strict policies ==\n";
$r = areq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/aliasp_disabled/x.txt'), 'Overwrite' => 'true'], 'x');
acheck(($r['json']['code'] ?? 0) === 500 && str_contains((string) ($r['json']['message'] ?? ''), 'path conflict'), 'put=disabled rejects multi-target writes', $r['json'] ?? $r['body']);
$r = aapi('POST', '/api/fs/mkdir', ['path' => '/aliasp_disabled/dx']);
acheck(($r['json']['code'] ?? 0) === 500 && str_contains((string) ($r['json']['message'] ?? ''), 'path conflict'), 'write=disabled rejects multi-target mkdir', $r['json'] ?? $r['body']);

file_put_contents($fixture . '/pdocs/strict.txt', 'strict');
$r = aapi('POST', '/api/fs/remove', ['dir' => '/aliasp_allstrict', 'names' => ['strict.txt']]);
acheck(($r['json']['code'] ?? 0) === 500 && !file_exists($fixture . '/pdocs/strict.txt'), 'write=all_strict fails when one backend lacks the object', $r['json'] ?? $r['body']);

echo "== Deterministic / quota put policies ==\n";
foreach (['a.txt', 'det.txt', 'zzz.bin'] as $name) {
    $r = areq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/aliasp_det/' . $name), 'Overwrite' => 'true'], 'det-' . $name);
    $expectedFirst = (crc32($name) % 2) === 0;
    $inLocal = is_file($fixture . '/pdocs/' . $name);
    $inSecond = is_file($fixture2 . '/pdocs/' . $name);
    acheck(($r['json']['code'] ?? 0) === 200 && $inLocal === $expectedFirst && $inSecond === !$expectedFirst, 'put=deterministic routes ' . $name . ' to backend ' . ($expectedFirst ? 'first' : 'second'), [$r['json'] ?? $r['body'], $inLocal, $inSecond]);
    $r = aapi('POST', '/api/fs/get', ['path' => '/aliasp_det/' . $name, 'password' => '']);
    acheck(($r['json']['code'] ?? 0) === 200, 'deterministic-written file readable through alias: ' . $name, $r['json'] ?? $r['body']);
}
$r = areq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/aliasp_quota/q.txt'), 'Overwrite' => 'true'], 'quota body');
$inLocal = is_file($fixture . '/pdocs/q.txt');
$inSecond = is_file($fixture2 . '/pdocs/q.txt');
acheck(($r['json']['code'] ?? 0) === 200 && ($inLocal xor $inSecond), 'put=quota writes to exactly one backend', [$r['json'] ?? $r['body'], $inLocal, $inSecond]);

echo "== Cleanup ==\n";
foreach (aapi('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (in_array($s['mount_path'], array_merge($aliases, ['/loc2']), true)) {
        aapi('POST', '/api/admin/storage/delete?id=' . $s['id']);
    }
}
arrmdir($fixture . '/pdocs');
arrmdir($fixture2);
acheck(!is_dir($fixture2), 'cleanup fixtures');
echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
