<?php

declare(strict_types=1);

/**
 * OpenList-Worker compatibility endpoints tests: /health, /healthz,
 * /api/public/env_check, /api/admin/kv/status, /api/admin/storage/refresh*,
 * /api/admin/audit/logs|stats|cleanup and audit middleware recording.
 *
 * Usage: php tests/worker_compat_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

$passed = 0;
$failed = 0;
function wck(bool $cond, string $label, mixed $debug = null): void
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

function wrm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        is_dir($p) && !is_link($p) ? wrm($p) : @unlink($p);
    }
    @rmdir($dir);
}

function wPort(): int
{
    $s = @stream_socket_server('tcp://127.0.0.1:0', $en, $es);
    if ($s === false) {
        throw new RuntimeException('port allocation failed: ' . $es);
    }
    $name = (string) stream_socket_get_name($s, false);
    fclose($s);
    return (int) substr($name, strrpos($name, ':') + 1);
}

function wReq(string $method, string $url, mixed $json = null, array $headers = []): array
{
    $ch = curl_init($url);
    $h = [];
    foreach ($headers as $k => $v) {
        $h[] = $k . ': ' . $v;
    }
    if ($json !== null) {
        $h[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => $h]);
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['status' => $status, 'json' => json_decode($body, true), 'body' => $body];
}

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-workercompat-' . bin2hex(random_bytes(4));
$data = $tmp . '/data';
mkdir($data, 0777, true);
$port = wPort();
$base = 'http://127.0.0.1:' . $port;
$env = getenv();
if (!is_array($env)) {
    $env = [];
}
$env['OPENLIST_DATA'] = $data;
$env['OPENLIST_ADMIN_PASSWORD'] = 'admin123';
$env['ENVIRONMENT'] = 'production';
$log = $tmp . '/server.log';
$cmd = [PHP_BINARY];
$ini = php_ini_loaded_file();
if (is_string($ini) && $ini !== '') {
    $cmd[] = '-c';
    $cmd[] = $ini;
}
$cmd[] = '-S';
$cmd[] = '127.0.0.1:' . $port;
$cmd[] = $root . '/public/index.php';
$proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $root, $env, ['bypass_shell' => true]);
$ready = false;
if (is_resource($proc)) {
    if (isset($pipes[0]) && is_resource($pipes[0])) {
        fclose($pipes[0]);
    }
    for ($i = 0; $i < 100; $i++) {
        $c = @fsockopen('127.0.0.1', $port, $en, $es, 0.2);
        if (is_resource($c)) {
            fclose($c);
            $ready = true;
            break;
        }
        usleep(50000);
    }
}

try {
    if (!$ready) {
        wck(false, 'temporary app server started');
        throw new RuntimeException('server not ready');
    }

    $r = wReq('GET', $base . '/health');
    $h = $r['json'] ?? [];
    wck($r['status'] === 200 && ($h['ok'] ?? false) === true && ($h['name'] ?? '') === 'OpenList'
        && ($h['version'] ?? '') === 'v4.2.10' && ($h['environment'] ?? '') === 'production',
        'GET /health returns Worker-compatible liveness JSON', $r);

    $r = wReq('GET', $base . '/healthz');
    $hz = $r['json'] ?? [];
    wck($r['status'] === 200 && ($hz['ok'] ?? false) === true
        && ($hz['checks']['config']['ok'] ?? false) === true
        && is_int($hz['checks']['config']['storages'] ?? null) && is_int($hz['checks']['config']['users'] ?? null)
        && ($hz['checks']['config']['users'] ?? 0) >= 1
        && ($hz['checks']['persistence']['configured'] ?? false) === true
        && ($hz['checks']['persistence']['connected'] ?? false) === true
        && ($hz['checks']['persistence']['platform'] ?? '') === 'sqlite',
        'GET /healthz probes SQLite and returns config/persistence checks', $hz);

    $r = wReq('GET', $base . '/api/public/env_check');
    $ec = $r['json']['data'] ?? [];
    wck(($r['json']['code'] ?? 0) === 200 && ($ec['ready'] ?? false) === true
        && ($ec['runtime']['serverless'] ?? true) === false
        && ($ec['storage']['available'] ?? false) === true && ($ec['storage']['driver'] ?? '') === 'sqlite'
        && ($ec['jwt']['ready'] ?? false) === true && ($ec['issues'] ?? null) === [],
        'GET /api/public/env_check returns ready/storage/jwt/runtime shape without issues', $ec);

    $login = wReq('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', 'admin123-https://github.com/alist-org/alist')]);
    $token = (string) ($login['json']['data']['token'] ?? '');
    $auth = ['Authorization' => $token, 'User-Agent' => 'WorkerCompatTest/1.0'];
    wck($token !== '', 'admin login');

    $r = wReq('GET', $base . '/api/admin/kv/status', null, $auth);
    $kv = $r['json']['data'] ?? [];
    wck(($r['json']['code'] ?? 0) === 200 && ($kv['configured'] ?? false) === true && ($kv['connected'] ?? false) === true
        && ($kv['platform'] ?? '') === 'sqlite' && ($kv['store']['driver'] ?? '') === 'sqlite'
        && ($kv['store']['persistent'] ?? false) === true && ($kv['available'] ?? false) === true,
        'GET /api/admin/kv/status reports SQLite persistence status', $kv);
    $r = wReq('GET', $base . '/api/admin/kv/status');
    wck(($r['json']['code'] ?? 0) !== 200, 'kv/status requires admin auth');

    $r = wReq('POST', $base . '/api/admin/storage/refresh', null, $auth);
    wck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['removed'] ?? -1) === 0 && array_key_exists('storage_id', $r['json']['data'] ?? []) && $r['json']['data']['storage_id'] === null,
        'POST /storage/refresh without id returns removed=0/storage_id=null', $r['json'] ?? $r['body']);
    $r = wReq('POST', $base . '/api/admin/storage/refresh', ['id' => 5], $auth);
    wck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['removed'] ?? -1) === 0 && ($r['json']['data']['storage_id'] ?? null) === 5,
        'POST /storage/refresh echoes JSON body id', $r['json'] ?? $r['body']);
    $r = wReq('POST', $base . '/api/admin/storage/refresh?id=6', null, $auth);
    wck(($r['json']['code'] ?? 0) === 200 && (string) ($r['json']['data']['storage_id'] ?? '') === '6',
        'POST /storage/refresh accepts query id', $r['json'] ?? $r['body']);
    $r = wReq('POST', $base . '/api/admin/storage/refresh_one', ['id' => 9], $auth);
    wck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['removed'] ?? -1) === 0 && ($r['json']['data']['storage_id'] ?? null) === 9,
        'POST /storage/refresh_one with body id succeeds', $r['json'] ?? $r['body']);
    $r = wReq('POST', $base . '/api/admin/storage/refresh_one?id=7', ['id' => 8], $auth);
    wck(($r['json']['code'] ?? 0) === 200 && (string) ($r['json']['data']['storage_id'] ?? '') === '7',
        'POST /storage/refresh_one prefers query id over body id', $r['json'] ?? $r['body']);
    $r = wReq('POST', $base . '/api/admin/storage/refresh_one', [], $auth);
    wck(($r['json']['code'] ?? 0) === 400 && ($r['json']['message'] ?? '') === 'id is required', 'POST /storage/refresh_one missing id returns 400', $r['json'] ?? $r['body']);

    // Trigger a successful admin state change with a known user agent for audit.
    $r = wReq('POST', $base . '/api/admin/setting/save', [['key' => 'site_title', 'value' => 'Worker Compat Test', 'type' => 'string', 'group' => 1, 'flag' => 0, 'options' => '']], $auth);
    wck(($r['json']['code'] ?? 0) === 200, 'admin setting save succeeds for audit trigger', $r['json'] ?? $r['body']);

    $r = wReq('GET', $base . '/api/admin/audit/logs?username=admin&action=setting/save&method=post&status=success&limit=10', null, $auth);
    $logs = $r['json']['data']['content'] ?? [];
    $entry = null;
    foreach ($logs as $l) {
        if (($l['action'] ?? '') === 'POST /api/admin/setting/save') {
            $entry = $l;
            break;
        }
    }
    wck(($r['json']['code'] ?? 0) === 200 && $entry !== null && ($r['json']['data']['total'] ?? -1) === count($logs)
        && ($entry['username'] ?? '') === 'admin' && ($entry['user_id'] ?? 0) > 0 && ($entry['ip'] ?? '') === '127.0.0.1'
        && ($entry['method'] ?? '') === 'POST' && ($entry['resource'] ?? '') === '/api/admin/setting/save'
        && ($entry['status'] ?? '') === 'success' && ($entry['status_code'] ?? 0) === 200
        && str_contains((string) ($entry['details'] ?? ''), 'duration_ms')
        && ($entry['user_agent'] ?? '') === 'WorkerCompatTest/1.0' && is_int($entry['duration_ms'] ?? null)
        && isset($entry['id'], $entry['timestamp']) && $entry['id'] !== '' && $entry['timestamp'] !== '',
        'audit logs record state-changing request with user/ip/action/status/details/ua', $entry);
    wck($logs !== [] && ($logs[0]['id'] ?? '') !== '' && ($entry !== null) && (($logs[0]['action'] ?? '') === 'POST /api/admin/setting/save' || strtotime((string) ($logs[0]['timestamp'] ?? '')) >= strtotime((string) $entry['timestamp'])),
        'audit query returns newest-first logs', array_column($logs, 'action'));

    $r = wReq('GET', $base . '/api/admin/audit/logs?action=no-such-action', null, $auth);
    wck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['total'] ?? -1) === 0 && ($r['json']['data']['content'] ?? null) === [],
        'audit logs action filter returns empty for non-matching action', $r['json']['data'] ?? null);
    $r = wReq('GET', $base . '/api/admin/audit/logs?start_date=2099-01-01T00:00:00.000Z', null, $auth);
    wck(($r['json']['data']['total'] ?? -1) === 0, 'audit logs start_date filter excludes older entries');
    $r = wReq('GET', $base . '/api/admin/audit/logs?limit=1', null, $auth);
    wck(($r['json']['data']['total'] ?? -1) === 1 && count($r['json']['data']['content'] ?? []) === 1, 'audit logs limit caps returned entries');
    $r = wReq('GET', $base . '/api/admin/audit/logs');
    wck(($r['json']['code'] ?? 0) !== 200, 'audit logs require admin auth');

    // HTTP 405 failure path is recorded as failure.
    $r = wReq('POST', $base . '/not-an-api-route', [], $auth);
    wck(($r['status'] ?? 0) === 405, 'unknown non-api POST returns HTTP 405 for audit failure test', $r['status']);
    $r = wReq('GET', $base . '/api/admin/audit/logs?action=not-an-api-route&status=failure', null, $auth);
    $fail = $r['json']['data']['content'][0] ?? [];
    wck(($r['json']['data']['total'] ?? 0) === 1 && ($fail['action'] ?? '') === 'POST /not-an-api-route'
        && ($fail['status'] ?? '') === 'failure' && ($fail['status_code'] ?? 0) === 405 && ($fail['username'] ?? '') === 'admin',
        'failed state-changing request recorded with failure status and HTTP code', $fail);

    // Stats reflect audit entries.
    $r = wReq('GET', $base . '/api/admin/audit/stats', null, $auth);
    $st = $r['json']['data'] ?? [];
    $recentHas = false;
    foreach ($st['recentActions'] ?? [] as $a) {
        if (($a['action'] ?? '') === 'POST /api/admin/setting/save') {
            $recentHas = true;
        }
    }
    wck(($r['json']['code'] ?? 0) === 200 && ($st['total'] ?? 0) >= 5 && ($st['success'] ?? 0) >= 4 && ($st['failure'] ?? 0) >= 1
        && ($st['uniqueUsers'] ?? 0) >= 1 && $recentHas && count($st['recentActions'] ?? []) <= 10,
        'audit stats aggregate total/success/failure/users/recentActions', $st);

    // Cleanup: append an old log directly, then cleanup retention_days=30 removes it while keeping recent logs.
    $auditFile = $data . DIRECTORY_SEPARATOR . 'audit_logs.ndjson';
    wck(is_file($auditFile), 'audit log file persists under data directory');
    file_put_contents($auditFile, json_encode(['id' => 'old-1', 'timestamp' => '2020-01-01T00:00:00.000Z', 'username' => 'old', 'ip' => '127.0.0.1', 'action' => 'OLD ACTION', 'resource' => '/old', 'method' => 'POST', 'status' => 'success', 'status_code' => 200, 'details' => '', 'user_agent' => '', 'duration_ms' => 1]) . "\n", FILE_APPEND | LOCK_EX);
    $before = wReq('GET', $base . '/api/admin/audit/logs?action=OLD%20ACTION', null, $auth);
    $r = wReq('POST', $base . '/api/admin/audit/cleanup', ['retention_days' => 30], $auth);
    $after = wReq('GET', $base . '/api/admin/audit/logs?action=OLD%20ACTION', null, $auth);
    wck(($before['json']['data']['total'] ?? 0) === 1 && ($r['json']['code'] ?? 0) === 200
        && ($r['json']['message'] ?? '') === 'Cleaned up logs older than 30 days' && array_key_exists('data', $r['json'] ?? []) && $r['json']['data'] === null
        && ($after['json']['data']['total'] ?? -1) === 0,
        'audit cleanup removes entries older than retention_days and reports Worker message', [$before['json'] ?? null, $r['json'] ?? null, $after['json'] ?? null]);
    $r = wReq('GET', $base . '/api/admin/audit/stats', null, $auth);
    wck(($r['json']['data']['total'] ?? 0) >= 5, 'recent audit entries survive cleanup', $r['json']['data'] ?? null);
} catch (\Throwable $e) {
    wck(false, 'test exception: ' . $e->getMessage());
} finally {
    if (is_resource($proc)) {
        @proc_terminate($proc);
        @proc_close($proc);
    }
    wrm($tmp);
}

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
