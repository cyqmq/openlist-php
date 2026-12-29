<?php

declare(strict_types=1);

/**
 * End-to-end test for the built-in "Simple HTTP" offline download task.
 *
 * Needs an HTTP source server serving the test fixture directory, e.g.:
 *   $env:OFFLINE_SRC_DIR="$env:TEMP\openlist-php-offline-src"
 *   php -S 127.0.0.1:5255 -t "$env:TEMP\openlist-php-offline-src"
 * Usage: php tests/offline_download_smoke.php [base] [admin_password] [source_base]
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$sourceBase = rtrim($argv[3] ?? 'http://127.0.0.1:5255', '/');
$srcDir = getenv('OFFLINE_SRC_DIR') ?: (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-offline-src');
$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-offline-fixture';

$passed = 0;
$failed = 0;
function ocheck2(bool $cond, string $label, mixed $debug = null): void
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
function oreq2(string $method, string $url, mixed $json = null, array $headers = []): array
{
    $ch = curl_init($url);
    $list = [];
    foreach ($headers as $k => $v) {
        $list[] = "$k: $v";
    }
    if ($json !== null) {
        $raw = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $list[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, $raw);
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => $list,
    ]);
    $body = curl_exec($ch);
    curl_close($ch);
    return ['body' => (string) $body, 'json' => json_decode((string) $body, true)];
}
function oapi2(string $method, string $path, mixed $json = null): array
{
    global $base, $token;
    return oreq2($method, $base . $path, $json, ['Authorization' => $token]);
}
function orm2(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? orm2($p) : @unlink($p);
    }
    @rmdir($dir);
}
function owaitTasks(string $type, int $expected, float $timeout = 30.0): array
{
    $deadline = microtime(true) + $timeout;
    do {
        $u = oapi2('GET', '/api/task/' . $type . '/undone')['json']['data'] ?? null;
        $d = oapi2('GET', '/api/task/' . $type . '/done')['json']['data'] ?? null;
        if (is_array($u) && is_array($d) && $u === [] && count($d) >= $expected) {
            return $d;
        }
        usleep(150000);
    } while (microtime(true) < $deadline);
    return oapi2('GET', '/api/task/' . $type . '/done')['json']['data'] ?? [];
}

$login = oreq2('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $adminPassword . '-https://github.com/alist-org/alist')]);
$token = (string) ($login['json']['data']['token'] ?? '');
ocheck2($token !== '', 'admin login');
if ($token === '') {
    exit(1);
}

// Fixture source + local storage
@mkdir($srcDir, 0777, true);
file_put_contents($srcDir . '/sample.txt', 'offline sample content');
file_put_contents($srcDir . '/second.bin', "binary-ish-offline-data\n");
@mkdir($srcDir . '/missing-check', 0777, true);
rmdir($srcDir . '/missing-check');

foreach (oapi2('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/local') {
        oapi2('POST', '/api/admin/storage/delete?id=' . $s['id']);
    }
}
orm2($fixture);
mkdir($fixture, 0777, true);
$r = oapi2('POST', '/api/admin/storage/create', ['mount_path' => '/local', 'order' => 0, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]), 'disabled' => false]);
ocheck2(($r['json']['code'] ?? 0) === 200, 'create Local storage /local', $r['json'] ?? $r['body']);

$r = oreq2('GET', $base . '/api/public/offline_download_tools?path=/local');
ocheck2(($r['json']['code'] ?? 0) === 200 && ($r['json']['data'] ?? null) === ['Simple HTTP'], 'public offline_download_tools lists Simple HTTP', $r['json'] ?? $r['body']);

echo "== Add offline download tasks ==\n";
$r = oapi2('POST', '/api/fs/add_offline_download', [
    'urls' => [$sourceBase . '/sample.txt', '   ', $sourceBase . '/second.bin'],
    'path' => '/local',
    'tool' => 'Simple HTTP',
    'delete_policy' => 'delete_on_upload_succeed',
]);
$tasks = $r['json']['data']['tasks'] ?? [];
ocheck2(($r['json']['code'] ?? 0) === 200 && count($tasks) === 2 && array_column($tasks, 'name') === ['sample.txt', 'second.bin'] && ($tasks[0]['state'] ?? '') === 'pending', 'add_offline_download creates tasks (skips blank URLs)', $r['json'] ?? $r['body']);

$done = owaitTasks('offline_download', 2);
$states = array_map(static fn (array $t): string => (string) $t['state'], $done);
$byName = [];
foreach ($done as $t) {
    $byName[$t['name']] = $t;
}
ocheck2(count($done) >= 2 && $states === ['succeeded', 'succeeded'], 'worker downloads URLs and marks tasks succeeded', $done);
ocheck2(@file_get_contents($fixture . '/sample.txt') === 'offline sample content' && @file_get_contents($fixture . '/second.bin') === "binary-ish-offline-data\n", 'downloaded files appear in destination storage with correct content', ['files' => scandir($fixture) ?: []]);
ocheck2((float) ($byName['sample.txt']['progress'] ?? 0) === 100.0 && (int) ($byName['sample.txt']['total_bytes'] ?? 0) === strlen('offline sample content') && ($byName['sample.txt']['creator'] ?? '') === 'admin', 'task info reports progress 100, total bytes and creator', $byName['sample.txt'] ?? null);

echo "== Failure and permission checks ==\n";
$r = oapi2('POST', '/api/fs/add_offline_download', [
    'urls' => [$sourceBase . '/missing-file-404.txt'],
    'path' => '/local',
    'tool' => '',
    'delete_policy' => 'delete_never',
]);
$missingTaskId = (string) ($r['json']['data']['tasks'][0]['id'] ?? '');
ocheck2(($r['json']['code'] ?? 0) === 200 && $missingTaskId !== '', 'add task with empty tool defaults to Simple HTTP', $r['json'] ?? $r['body']);
$done = owaitTasks('offline_download', 3);
$missing = null;
foreach ($done as $t) {
    if ($t['id'] === $missingTaskId) {
        $missing = $t;
    }
}
ocheck2($missing !== null && $missing['state'] === 'failed' && str_contains((string) $missing['error'], '404') && !file_exists($fixture . '/missing-file-404.txt'), 'HTTP 404 source fails the task without writing a file', $missing);

$r = oapi2('POST', '/api/fs/add_offline_download', ['urls' => [$sourceBase . '/sample.txt'], 'path' => '/local', 'tool' => 'aria2']);
ocheck2(($r['json']['code'] ?? 0) === 500 && str_contains((string) ($r['json']['message'] ?? ''), 'tool not found'), 'unknown tool rejected', $r['json'] ?? $r['body']);
$r = oapi2('POST', '/api/fs/add_offline_download', ['urls' => [], 'path' => '/local', 'tool' => 'Simple HTTP']);
ocheck2(($r['json']['code'] ?? 0) === 400, 'empty urls rejected', $r['json'] ?? $r['body']);
$r = oapi2('POST', '/api/fs/add_offline_download', ['urls' => [$sourceBase . '/sample.txt'], 'path' => '/local/no-such-dir', 'tool' => 'Simple HTTP']);
ocheck2(($r['json']['code'] ?? 0) === 500 && str_contains((string) ($r['json']['message'] ?? ''), 'not exist'), 'missing destination directory rejected before creating task', $r['json'] ?? $r['body']);
$r = oapi2('POST', '/api/fs/add_offline_download', ['urls' => ['ftp://example.com/a'], 'path' => '/local', 'tool' => 'Simple HTTP']);
$ftpTaskId = (string) ($r['json']['data']['tasks'][0]['id'] ?? '');
$done = owaitTasks('offline_download', 4);
$ftp = null;
foreach ($done as $t) {
    if ($t['id'] === $ftpTaskId) {
        $ftp = $t;
    }
}
ocheck2($ftp !== null && $ftp['state'] === 'failed' && str_contains((string) $ftp['error'], 'http/https'), 'non-http URL fails in worker', $ftp);

oapi2('POST', '/api/task/offline_download/clear_done');
foreach (oapi2('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/local') {
        oapi2('POST', '/api/admin/storage/delete?id=' . $s['id']);
    }
}
orm2($fixture);
@unlink($srcDir . '/sample.txt');
@unlink($srcDir . '/second.bin');
ocheck2(!is_dir($fixture), 'cleanup complete');
echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
