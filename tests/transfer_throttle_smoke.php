<?php

declare(strict_types=1);

/**
 * Verify stream_max_client_upload_speed throttles /api/fs/put and /api/fs/form.
 *
 * Usage: php tests/transfer_throttle_smoke.php [base] [admin_password]
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$pw = $argv[2] ?? 'admin123';
$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-throttle-fixture';
$passed = 0;
$failed = 0;

function tck(bool $cond, string $label, mixed $debug = null): void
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

function thttp(string $method, string $url, mixed $body = null, array $headers = [], bool $raw = false): array
{
    $ch = curl_init($url);
    $list = [];
    foreach ($headers as $k => $v) {
        $list[] = is_int($k) ? (string) $v : "$k: $v";
    }
    if ($body !== null) {
        if (!$raw) {
            $list[] = 'Content-Type: application/json';
            $body = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 120,
        CURLOPT_HTTPHEADER => $list,
    ]);
    $out = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['status' => $status, 'body' => (string) $out, 'json' => json_decode((string) $out, true)];
}

function trmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? trmdir($p) : @unlink($p);
    }
    @rmdir($dir);
}

$login = thttp('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $pw . '-https://github.com/alist-org/alist')]);
$token = (string) ($login['json']['data']['token'] ?? '');
tck($token !== '', 'admin login');
if ($token === '') {
    exit(1);
}
$auth = ['Authorization' => $token];

foreach (thttp('GET', $base . '/api/admin/storage/list?page=1&per_page=0', null, $auth)['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/thrdata') {
        thttp('POST', $base . '/api/admin/storage/delete?id=' . $s['id'], null, $auth);
    }
}
trmdir($fixture);
mkdir($fixture, 0777, true);
$r = thttp('POST', $base . '/api/admin/storage/create', ['mount_path' => '/thrdata', 'order' => 0, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]), 'disabled' => false], $auth);
tck(($r['json']['code'] ?? 0) === 200, 'create Local storage /thrdata', $r['json'] ?? $r['body']);
$r = thttp('POST', $base . '/api/admin/setting/save', [
    ['key' => 'stream_max_client_upload_speed', 'value' => '200000'],
], $auth);
tck(($r['json']['code'] ?? 0) === 200, 'set stream_max_client_upload_speed=200000', $r['json'] ?? $r['body']);

$size = 262144;
$payload = str_repeat('T', $size);

echo "== fs/put throttle ==\n";
$t0 = microtime(true);
$r = thttp('PUT', $base . '/api/fs/put', $payload, array_merge($auth, ['File-Path: /thrdata/put.bin', 'Content-Type: application/octet-stream', 'Overwrite: true']), true);
$dtPut = microtime(true) - $t0;
tck(($r['json']['code'] ?? 0) === 200 && @filesize($fixture . '/put.bin') === $size, 'fs/put uploads full 256KB file', $r['json'] ?? $r['body']);
tck($dtPut >= 1.0, 'fs/put throttled to ~200KB/s (took ' . round($dtPut, 2) . 's >= 1.0s)', ['elapsed' => $dtPut]);

echo "== fs/form throttle ==\n";
$boundary = '----olphp' . bin2hex(random_bytes(6));
$multipart = '--' . $boundary . "\r\n"
    . 'Content-Disposition: form-data; name="file"; filename="form.bin"' . "\r\n"
    . "Content-Type: application/octet-stream\r\n\r\n"
    . $payload . "\r\n"
    . '--' . $boundary . "--\r\n";
$t0 = microtime(true);
$r = thttp('PUT', $base . '/api/fs/form', $multipart, array_merge($auth, [
    'File-Path: /thrdata/form.bin',
    'Content-Type: multipart/form-data; boundary=' . $boundary,
    'Overwrite: true',
]), true);
$dtForm = microtime(true) - $t0;
tck(($r['json']['code'] ?? 0) === 200 && @filesize($fixture . '/form.bin') === $size && @file_get_contents($fixture . '/form.bin') === $payload, 'fs/form uploads full 256KB multipart file', $r['json'] ?? $r['body']);
tck($dtForm >= 1.0, 'fs/form throttled to ~200KB/s (took ' . round($dtForm, 2) . 's >= 1.0s)', ['elapsed' => $dtForm]);

thttp('POST', $base . '/api/admin/setting/save', [['key' => 'stream_max_client_upload_speed', 'value' => '-1']], $auth);
foreach (thttp('GET', $base . '/api/admin/storage/list?page=1&per_page=0', null, $auth)['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/thrdata') {
        thttp('POST', $base . '/api/admin/storage/delete?id=' . $s['id'], null, $auth);
    }
}
trmdir($fixture);

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
