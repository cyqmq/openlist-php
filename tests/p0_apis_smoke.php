<?php

declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';

use OpenList\Support\MessageService;

/**
 * P0 API parity tests: setting/set_* helpers, message/get|send, admin manual
 * scan start/progress/stop and archive proxy /ap.
 *
 * Usage: php tests/p0_apis_smoke.php [base] [admin_password] [data_dir]
 * (data_dir is required for the outbox message injection check; pass the
 * OPENLIST_DATA directory of the running instance.)
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$pw = $argv[2] ?? 'admin123';
$dataDir = $argv[3] ?? (getenv('OPENLIST_DATA') ?: '');
$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-p0-fixture';
$passed = 0;
$failed = 0;

function p0ck(bool $cond, string $label, mixed $debug = null): void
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

function p0http(string $method, string $url, mixed $body = null, array $headers = []): array
{
    $ch = curl_init($url);
    $rh = [];
    $list = [];
    foreach ($headers as $k => $v) {
        $list[] = is_int($k) ? (string) $v : "$k: $v";
    }
    if ($body !== null) {
        $list[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => $list,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$rh): int {
            $line = trim($line);
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $mm)) {
                $rh = ['@status' => $mm[1]];
            } elseif (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $rh[strtolower(trim($k))] = trim($v);
            }
            return strlen($line) + 2;
        },
    ]);
    $b = curl_exec($ch);
    $status = (int) ($rh['@status'] ?? 0);
    curl_close($ch);
    return ['status' => $status, 'headers' => $rh, 'body' => (string) $b, 'json' => json_decode((string) $b, true)];
}

function p0api(string $method, string $path, mixed $json = null, array $headers = []): array
{
    global $base, $token;
    return p0http($method, $base . $path, $json, array_merge(['Authorization: ' . $token], $headers));
}

function p0rmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? p0rmdir($p) : @unlink($p);
    }
    @rmdir($dir);
}

$login = p0http('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $pw . '-https://github.com/alist-org/alist')]);
$token = (string) ($login['json']['data']['token'] ?? '');
p0ck($token !== '', 'admin login');
if ($token === '') {
    exit(1);
}

echo "== setting/set_* helpers ==\n";
$setters = [
    ['set_115', '115_temp_dir'],
    ['set_115_open', '115_open_temp_dir'],
    ['set_123_pan', '123_temp_dir'],
    ['set_123_open', '123_open_temp_dir'],
    ['set_pikpak', 'pikpak_temp_dir'],
    ['set_thunder', 'thunder_temp_dir'],
    ['set_thunderx', 'thunderx_temp_dir'],
    ['set_thunder_browser', 'thunder_browser_temp_dir'],
    ['set_guangyapan', 'guangyapan_temp_dir'],
];
$allOk = true;
foreach ($setters as [$ep, $key]) {
    $r = p0api('POST', '/api/admin/setting/' . $ep, ['temp_dir' => '']);
    if (($r['json']['code'] ?? 0) !== 200 || ($r['json']['data'] ?? null) !== 'ok') {
        $allOk = false;
    }
}
p0ck($allOk, 'all nine set_* offline tool endpoints accept empty temp_dir and return ok');
$r = p0api('POST', '/api/admin/setting/set_123_open', ['temp_dir' => '', 'callback_url' => 'https://cb.example/123']);
$cb = p0api('GET', '/api/admin/setting/get?key=123_open_callback_url');
p0ck(($r['json']['data'] ?? null) === 'ok' && ($cb['json']['data']['value'] ?? '') === 'https://cb.example/123', 'set_123_open persists 123_open_callback_url', $cb['json'] ?? $cb['body']);
$empty = p0api('GET', '/api/admin/setting/get?key=115_temp_dir');
p0ck(isset($empty['json']['data']) && array_key_exists('value', $empty['json']['data']), 'new offline setting keys exist in settings store', $empty['json'] ?? $empty['body']);

echo "== message/get|send ==\n";
$r = p0api('POST', '/api/admin/message/get');
p0ck(($r['json']['code'] ?? 0) === 404 && ($r['json']['message'] ?? '') === 'no message', 'message/get on empty outbox returns 404 no message', $r['json'] ?? $r['body']);
$r = p0api('POST', '/api/admin/message/send', ['message' => 'hi']);
p0ck(($r['json']['code'] ?? 0) === 500 && ($r['json']['message'] ?? '') === 'nowhere needed', 'message/send without waiting driver returns 500 nowhere needed', $r['json'] ?? $r['body']);
if ($dataDir !== '') {
    $sent = MessageService::send(['type' => 'info', 'content' => 'driver-hi'], $dataDir);
    $r = p0api('POST', '/api/admin/message/get');
    p0ck($sent && ($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['type'] ?? '') === 'info' && ($r['json']['data']['content'] ?? '') === 'driver-hi', 'message/get pops queued driver message from outbox', $r['json'] ?? $r['body']);
    $r2 = p0api('POST', '/api/admin/message/get');
    p0ck(($r2['json']['code'] ?? 0) === 404, 'message/get returns 404 after queue drained', $r2['json'] ?? $r2['body']);
} else {
    p0ck(false, 'message/get outbox test requires data_dir argument', 'missing data_dir');
}

echo "== manual scan ==\n";
p0rmdir($fixture);
mkdir($fixture . '/sub', 0777, true);
mkdir($fixture . '/many', 0777, true);
file_put_contents($fixture . '/a.txt', 'A');
file_put_contents($fixture . '/sub/b.txt', 'B');
file_put_contents($fixture . '/sub/c.txt', 'C');
for ($i = 0; $i < 12; $i++) {
    file_put_contents($fixture . '/many/f' . $i . '.txt', 'F' . $i);
}
$zipPath = $fixture . '/test.zip';
$zip = new ZipArchive();
if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
    $zip->addFromString('hello.txt', 'archive hello');
    $zip->close();
}
foreach (p0api('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/p0data') {
        p0api('POST', '/api/admin/storage/delete?id=' . $s['id']);
    }
}
$r = p0api('POST', '/api/admin/storage/create', ['mount_path' => '/p0data', 'order' => 0, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]), 'disabled' => false]);
p0ck(($r['json']['code'] ?? 0) === 200, 'create Local storage /p0data', $r['json'] ?? $r['body']);
$r = p0api('POST', '/api/admin/setting/set_115', ['temp_dir' => '/p0data']);
p0ck(($r['json']['code'] ?? 0) === 400 && str_contains((string) ($r['json']['message'] ?? ''), 'unsupported storage driver for offline download'), 'set_115 rejects non-115 temp_dir storage', $r['json'] ?? $r['body']);
$r = p0api('POST', '/api/admin/setting/set_115', ['temp_dir' => '/no-such-mount']);
p0ck(($r['json']['code'] ?? 0) === 400 && str_contains((string) ($r['json']['message'] ?? ''), 'storage does not exists'), 'set_115 rejects missing temp_dir storage', $r['json'] ?? $r['body']);
$r = p0api('POST', '/api/admin/scan/stop');
p0ck(($r['json']['code'] ?? 0) === 400 && ($r['json']['message'] ?? '') === 'manual scan is not running', 'scan/stop when idle returns 400 manual scan is not running', $r['json'] ?? $r['body']);
$r = p0api('POST', '/api/admin/scan/start', ['path' => '/p0data', 'limit' => 0]);
p0ck(($r['json']['code'] ?? 0) === 200, 'scan/start enqueues background scan worker', $r['json'] ?? $r['body']);
$prog = null;
$deadline = microtime(true) + 15;
do {
    $p = p0api('GET', '/api/admin/scan/progress');
    $prog = $p['json']['data'] ?? null;
    if (is_array($prog) && !empty($prog['is_done'])) {
        break;
    }
    usleep(150000);
} while (microtime(true) < $deadline);
p0ck(is_array($prog) && !empty($prog['is_done']) && (int) ($prog['obj_count'] ?? -1) === 18, 'scan/progress reports is_done and recursive object count 18', $prog);

$r = p0api('POST', '/api/admin/scan/start', ['path' => '/p0data', 'limit' => 1]);
p0ck(($r['json']['code'] ?? 0) === 200, 'scan/start with limit=1 starts throttled background scan', $r['json'] ?? $r['body']);
$r2 = p0api('POST', '/api/admin/scan/start', ['path' => '/p0data', 'limit' => 0]);
p0ck(($r2['json']['code'] ?? 0) === 400 && str_contains((string) ($r2['json']['message'] ?? ''), 'manual scan is running'), 'second scan/start while running returns 400', $r2['json'] ?? $r2['body']);
$r3 = p0api('POST', '/api/admin/scan/stop');
p0ck(($r3['json']['code'] ?? 0) === 200, 'scan/stop cancels running scan', $r3['json'] ?? $r3['body']);
$p = p0api('GET', '/api/admin/scan/progress');
p0ck(($p['json']['data']['is_done'] ?? false) === true, 'scan/progress reports is_done after stop', $p['json']['data'] ?? null);

echo "== archive proxy /ap ==\n";
$metaResp = p0api('POST', '/api/fs/archive/meta', ['path' => '/p0data/test.zip']);
$arcSign = (string) ($metaResp['json']['data']['sign'] ?? '');
p0ck($arcSign !== '', 'archive/meta returns archive sign for /ap', $metaResp['json'] ?? $metaResp['body']);
$apUrl = $base . '/ap/p0data/test.zip?inner=' . rawurlencode('/hello.txt') . '&sign=' . rawurlencode($arcSign);
$r = p0http('GET', $apUrl);
p0ck($r['status'] === 200 && $r['body'] === 'archive hello' && str_contains((string) ($r['headers']['referrer-policy'] ?? ''), 'no-referrer'), '/ap streams inner archive file with no-referrer header', ['status' => $r['status'], 'body' => $r['body'], 'headers' => $r['headers']]);
$bad = p0http('GET', $base . '/ap/p0data/test.zip?inner=' . rawurlencode('/hello.txt'));
p0ck($bad['status'] === 401, '/ap rejects missing archive sign when signing is required', ['status' => $bad['status'], 'body' => substr($bad['body'], 0, 120)]);

foreach (p0api('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/p0data') {
        p0api('POST', '/api/admin/storage/delete?id=' . $s['id']);
    }
}
p0rmdir($fixture);

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
