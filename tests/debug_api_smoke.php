<?php

declare(strict_types=1);

/**
 * Self-contained test for PHP-specific debug / diagnostic APIs:
 * GET /api/debug/info, /api/debug/diagnostics, /api/debug/routes, /api/debug/logs.
 *
 * Usage: php tests/debug_api_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

$passed = 0;
$failed = 0;
function dck(bool $cond, string $label, mixed $debug = null): void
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

function drm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        is_dir($p) && !is_link($p) ? drm($p) : @unlink($p);
    }
    @rmdir($dir);
}

function dport(): int
{
    $s = @stream_socket_server('tcp://127.0.0.1:0', $en, $es);
    if ($s === false) {
        throw new RuntimeException('port allocation failed: ' . $es);
    }
    $name = (string) stream_socket_get_name($s, false);
    fclose($s);
    return (int) substr($name, strrpos($name, ':') + 1);
}

function dreq(string $method, string $url, mixed $json = null, array $headers = []): array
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
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-debugapi-' . bin2hex(random_bytes(4));
$data = $tmp . '/data';
mkdir($data, 0777, true);
$port = dport();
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
        dck(false, 'temporary app server started');
        throw new RuntimeException('server not ready');
    }

    $r = dreq('GET', $base . '/api/debug/info');
    $d = $r['json']['data'] ?? [];
    dck($r['status'] === 200 && ($r['json']['code'] ?? 0) === 200 && ($r['json']['message'] ?? '') === 'OpenList debug profile generated',
        'GET /api/debug/info returns Worker-style code/message/data envelope', $r['json'] ?? $r['body']);
    dck(($d['runtime_type'] ?? '') === 'php' && str_starts_with((string) ($d['runtime'] ?? ''), 'PHP ') && ($d['php']['version'] ?? '') === PHP_VERSION
        && ($d['store']['driver'] ?? '') === 'sqlite' && ($d['store']['connected'] ?? false) === true && ($d['store']['persistent'] ?? false) === true,
        'debug/info exposes runtime/store/PHP summary', $d);
    dck(!isset($d['db_state']) && !isset($d['authenticated_as']) && !str_contains($r['body'], $data)
        && !str_contains($r['body'], 'jwt_secret') && !str_contains($r['body'], 'admin123'),
        'anonymous debug/info omits db_state and secrets/paths', $r['body']);

    $login = dreq('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', 'admin123-https://github.com/alist-org/alist')]);
    $token = (string) ($login['json']['data']['token'] ?? '');
    $auth = ['Authorization' => $token];
    dck($token !== '', 'admin login');

    $r = dreq('GET', $base . '/api/debug/info', null, $auth);
    $d = $r['json']['data'] ?? [];
    dck($r['status'] === 200 && isset($d['db_state']) && ($d['db_state']['users_count'] ?? 0) >= 1
        && ($d['db_state']['settings_count'] ?? 0) > 0 && array_key_exists('storages_count', $d['db_state'] ?? [])
        && array_key_exists('metas_count', $d['db_state'] ?? []) && is_array($d['issues'] ?? null)
        && ($d['authenticated_as']['username'] ?? '') === 'admin' && ($d['authenticated_as']['admin'] ?? false) === true,
        'admin debug/info adds db_state/issues/last_token_refresh/identity', $d);
    dck(!str_contains($r['body'], 'jwt_secret') && !str_contains($r['body'], 'olmp_') && !str_contains($r['body'], 's3_secret_access_key'),
        'admin debug/info response does not contain secret keys', $r['body']);

    // Token refresh routes wired to TokenRefreshController.
    $cfg = json_decode((string) @file_get_contents($data . DIRECTORY_SEPARATOR . 'config.json'), true);
    $jwt = is_array($cfg) ? (string) ($cfg['jwt_secret'] ?? '') : '';
    $r = dreq('POST', $base . '/api/task/refresh');
    dck(($r['json']['code'] ?? 0) === 401, '/api/task/refresh without admin/cron auth is rejected', $r['json'] ?? $r['body']);
    $r = dreq('POST', $base . '/api/task/refresh', null, $auth);
    dck($r['status'] === 200 && ($r['json']['code'] ?? 0) === 200 && ($r['json']['message'] ?? '') === 'token refresh executed'
        && ($r['json']['data']['total'] ?? -1) === 0 && ($r['json']['data']['failed'] ?? -1) === 0 && is_array($r['json']['data']['results'] ?? null),
        '/api/task/refresh with admin token executes and returns summary', $r['json'] ?? $r['body']);
    $r = dreq('POST', $base . '/api/task/refresh?cron_secret=' . rawurlencode($jwt));
    dck($r['status'] === 200 && ($r['json']['code'] ?? 0) === 200 && ($r['json']['message'] ?? '') === 'token refresh executed',
        '/api/task/refresh accepts cron secret via query', $r['json'] ?? $r['body']);
    $r = dreq('POST', $base . '/api/admin/token/refresh', null, $auth);
    dck($r['status'] === 200 && ($r['json']['code'] ?? 0) === 200 && ($r['json']['message'] ?? '') === 'token refresh executed',
        '/api/admin/token/refresh with admin token executes', $r['json'] ?? $r['body']);
    $r = dreq('GET', $base . '/api/debug/info', null, $auth);
    $last = $r['json']['data']['last_token_refresh'] ?? null;
    dck(is_array($last) && ($last['total'] ?? -1) === 0 && ($last['refreshed'] ?? -1) === 0 && ($last['failed'] ?? -1) === 0
        && is_string($last['timestamp'] ?? null) && is_array($last['results'] ?? null),
        'debug/info admin exposes last token refresh summary', $last);

    // Non-admin token must not see admin-only db_state.
    $uname = 'debuguser' . bin2hex(random_bytes(2));
    dreq('POST', $base . '/api/admin/user/create', ['username' => $uname, 'password' => 'debugpass123', 'role' => 0, 'base_path' => '/', 'permission' => 0x40F8, 'disabled' => false], $auth);
    $ulogin = dreq('POST', $base . '/api/auth/login/hash', ['username' => $uname, 'password' => hash('sha256', 'debugpass123-https://github.com/alist-org/alist')]);
    $utoken = (string) ($ulogin['json']['data']['token'] ?? '');
    $r = dreq('GET', $base . '/api/debug/info', null, ['Authorization' => $utoken]);
    $d = $r['json']['data'] ?? [];
    dck($r['status'] === 200 && !isset($d['db_state']) && !isset($d['authenticated_as']) && ($d['store']['driver'] ?? '') === 'sqlite',
        'non-admin debug/info stays public and hides db_state', $d);

    $anonDiag = dreq('GET', $base . '/api/debug/diagnostics');
    dck(($anonDiag['json']['code'] ?? 0) === 401, 'diagnostics requires authentication', $anonDiag);
    $userDiag = dreq('GET', $base . '/api/debug/diagnostics', null, ['Authorization' => $utoken]);
    dck(($userDiag['json']['code'] ?? 0) === 403 && ($userDiag['json']['message'] ?? '') === 'You are not an admin', 'diagnostics rejects non-admin user', $userDiag);

    $r = dreq('GET', $base . '/api/debug/diagnostics', null, $auth);
    $diag = $r['json']['data'] ?? [];
    dck($r['status'] === 200 && ($r['json']['message'] ?? '') === 'OpenList PHP diagnostics generated'
        && ($diag['php']['version'] ?? '') === PHP_VERSION && is_array($diag['php']['extensions']['loaded'] ?? null)
        && ($diag['php']['extensions']['required']['pdo'] ?? false) === true && ($diag['php']['extensions']['required']['pdo_sqlite'] ?? false) === true
        && ($diag['php']['opcache']['loaded'] ?? null) !== null,
        'diagnostics includes PHP version, loaded/required extensions and OPcache state', $diag['php'] ?? $diag);
    dck(($diag['capabilities']['sqlite'] ?? false) === true && array_key_exists('curl', $diag['capabilities'] ?? [])
        && array_key_exists('proc_open', $diag['capabilities'] ?? []) && array_key_exists('pdo_mysql', $diag['capabilities'] ?? [])
        && array_key_exists('pdo_pgsql', $diag['capabilities'] ?? []),
        'diagnostics reports PHP/PDO/process capabilities', $diag['capabilities'] ?? null);
    dck(($diag['paths']['data_dir']['path'] ?? '') === realpath($data) && ($diag['paths']['data_dir']['writable'] ?? false) === true
        && ($diag['paths']['config_file']['exists'] ?? false) === true && is_int($diag['paths']['disk_free_bytes'] ?? null),
        'diagnostics reports writable paths and disk free space', $diag['paths'] ?? null);
    dck(isset($diag['tools']['ffmpeg']['available'], $diag['tools']['ffprobe']['available'], $diag['tools']['7z']['available'], $diag['tools']['unrar']['available']),
        'diagnostics reports ffmpeg/ffprobe/7z/unrar availability', $diag['tools'] ?? null);
    dck(($diag['store']['driver'] ?? '') === 'sqlite' && ($diag['store']['connected'] ?? false) === true && is_string($diag['store']['sqlite_version'] ?? null)
        && ($diag['store']['sqlite_version'] ?? '') !== ''
        && ($diag['db_state']['users_count'] ?? 0) >= 2 && ($diag['db_state']['plugins_count'] ?? -1) >= 0
        && ($diag['db_state']['tasks_count'] ?? -1) >= 0 && is_array($diag['tasks']['by_state'] ?? null) && is_array($diag['plugins'] ?? null),
        'diagnostics includes store/db_state/task/plugin summaries', ['store' => $diag['store'] ?? null, 'db_state' => $diag['db_state'] ?? null, 'tasks' => $diag['tasks'] ?? null]);
    dck(($diag['config']['table_prefix'] ?? '') === 'x_' && ($diag['config']['jwt_secret_configured'] ?? false) === true
        && array_key_exists('mcp_enabled', $diag['config'] ?? []) && array_key_exists('s3_enabled', $diag['config'] ?? [])
        && is_array($diag['audit'] ?? null) && is_array($diag['mcp'] ?? null) && is_array($diag['media'] ?? null)
        && array_key_exists('last_token_refresh', $diag) && is_array($diag['issues'] ?? null),
        'diagnostics includes safe config summary, audit/MCP/media and issues', $diag['config'] ?? null);
    dck(!str_contains($r['body'], '"jwt_secret":') && !str_contains($r['body'], '"token":') && !str_contains($r['body'], $token),
        'diagnostics response contains no JWT/secret values', $r['body']);

    $r = dreq('GET', $base . '/api/debug/routes', null, $auth);
    $routes = $r['json']['data']['routes'] ?? [];
    $byPath = [];
    foreach ($routes as $rt) {
        $byPath[(string) ($rt['path'] ?? '')] = $rt;
    }
    dck($r['status'] === 200 && ($r['json']['message'] ?? '') === 'OpenList route table generated'
        && ($r['json']['data']['total'] ?? 0) > 50 && ($r['json']['data']['total'] ?? -1) === count($routes)
        && ($byPath['/api/debug/info']['auth'] ?? '') === 'none' && ($byPath['/api/debug/diagnostics']['auth'] ?? '') === 'admin'
        && in_array('GET', $byPath['/api/debug/info']['methods'] ?? [], true) && is_array($r['json']['data']['by_auth'] ?? null),
        'debug/routes lists static routes, methods and auth level', $r['json']['data']['by_auth'] ?? null);
    $r = dreq('GET', $base . '/api/debug/routes', null, ['Authorization' => $utoken]);
    dck(($r['json']['code'] ?? 0) === 403, 'debug/routes rejects non-admin user', $r);

    // Write a known log line with credential-looking values, then verify redaction.
    $logFile = $data . DIRECTORY_SEPARATOR . 'log' . DIRECTORY_SEPARATOR . 'log.log';
    if (!is_dir(dirname($logFile))) {
        mkdir(dirname($logFile), 0777, true);
    }
    file_put_contents($logFile, "2026-12-31 00:00:00 [INFO] debug-redaction-probe token=supersecret123 password=hunter2 Authorization: Bearer abc.def.ghi ?api_key=mykey99 key=olmp_ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789abcd\n", FILE_APPEND | LOCK_EX);
    $r = dreq('GET', $base . '/api/debug/logs?lines=20', null, $auth);
    $lt = $r['json']['data'] ?? [];
    $probe = '';
    foreach ($lt['lines'] ?? [] as $line) {
        if (str_contains((string) $line, 'debug-redaction-probe')) {
            $probe = (string) $line;
            break;
        }
    }
    dck($r['status'] === 200 && ($r['json']['message'] ?? '') === 'OpenList log tail generated'
        && ($lt['exists'] ?? false) === true && is_string($lt['path'] ?? null) && is_int($lt['size_bytes'] ?? null)
        && $probe !== '' && str_contains($probe, 'debug-redaction-probe'),
        'debug/logs tails the configured log file', $lt);
    dck($probe !== '' && !str_contains($probe, 'supersecret123') && !str_contains($probe, 'hunter2')
        && !str_contains($probe, 'abc.def.ghi') && !str_contains($probe, 'mykey99') && !str_contains($probe, 'olmp_ABCDEFGHIJKLMNOPQRSTUVWXYZ')
        && str_contains($probe, '***'),
        'debug/logs redacts token/password/bearer/api_key/app-key values', $probe);
    $r = dreq('GET', $base . '/api/debug/logs?lines=9999', null, $auth);
    dck($r['status'] === 200 && count($r['json']['data']['lines'] ?? []) <= 200, 'debug/logs caps lines at 200', count($r['json']['data']['lines'] ?? []));
    $r = dreq('GET', $base . '/api/debug/logs', null, ['Authorization' => $utoken]);
    dck(($r['json']['code'] ?? 0) === 403, 'debug/logs rejects non-admin user', $r);
} catch (\Throwable $e) {
    dck(false, 'test exception: ' . $e->getMessage());
} finally {
    if (is_resource($proc)) {
        @proc_terminate($proc);
        @proc_close($proc);
    }
    drm($tmp);
}

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
