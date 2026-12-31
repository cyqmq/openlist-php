<?php

declare(strict_types=1);

/**
 * Self-contained smoke test for MCP persistent SSE (GET /mcp), notification
 * queue draining, keep-alive comments and cleanup.
 *
 * Spawns its own PHP built-in server on a free port with an isolated data dir
 * and short SSE timeout/heartbeat, so it never touches port 5245 and cannot
 * hang forever.
 *
 * Usage: php tests/mcp_stream_smoke.php
 */

$root = dirname(__DIR__);
$passed = 0;
$failed = 0;

function sck(bool $cond, string $label, mixed $debug = null): void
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

function shttp(string $method, string $url, mixed $body = null, array $headers = [], int $timeout = 15): array
{
    $ch = curl_init($url);
    $rh = [];
    $list = [];
    foreach ($headers as $k => $v) {
        $list[] = is_int($k) ? (string) $v : "$k: $v";
    }
    if ($body !== null) {
        $body = is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $list[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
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
    $out = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    return ['status' => (int) ($rh['@status'] ?? 0), 'headers' => $rh, 'body' => (string) $out, 'json' => json_decode((string) $out, true), 'error' => $err];
}

function srmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? srmdir($p) : @unlink($p);
    }
    @rmdir($dir);
}

function sfree_port(): int
{
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($sock === false) {
        throw new RuntimeException('failed to allocate free port: ' . $errstr);
    }
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    $parts = explode(':', (string) $name);
    return (int) array_pop($parts);
}

$port = sfree_port();
$base = 'http://127.0.0.1:' . $port;
$suffix = bin2hex(random_bytes(4));
$dataDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-mcp-stream-' . $suffix;
$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-mcp-stream-fixture-' . $suffix;
$serverLog = $dataDir . '-server.log';
mkdir($dataDir, 0777, true);
mkdir($fixture, 0777, true);
file_put_contents($fixture . '/hello.txt', 'hello stream');
mkdir($fixture . '/sub', 0777, true);

$env = getenv();
if (!is_array($env)) {
    $env = [];
}
$env['OPENLIST_DATA'] = $dataDir;
$env['OPENLIST_ADMIN_PASSWORD'] = 'admin123';
$env['OPENLIST_MCP_ENABLE'] = 'true';
$env['OPENLIST_MCP_SSE_TIMEOUT'] = '2';
$env['OPENLIST_MCP_SSE_HEARTBEAT'] = '1';

$cmd = [PHP_BINARY];
$ini = php_ini_loaded_file();
if (is_string($ini) && $ini !== '') {
    $cmd[] = '-c';
    $cmd[] = $ini;
}
foreach (['-S', '127.0.0.1:' . $port, '-t', $root . DIRECTORY_SEPARATOR . 'public', $root . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'index.php'] as $part) {
    $cmd[] = $part;
}
$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['file', $serverLog, 'a'],
    2 => ['file', $serverLog, 'a'],
];
$proc = proc_open($cmd, $descriptors, $pipes, $root, $env);
if (!is_resource($proc)) {
    fwrite(STDERR, "failed to start PHP built-in server\n");
    exit(1);
}
@fclose($pipes[0]);
register_shutdown_function(static function () use (&$proc, $dataDir, $fixture, $serverLog): void {
    if (is_resource($proc)) {
        @proc_terminate($proc);
        for ($i = 0; $i < 20; $i++) {
            $st = @proc_get_status($proc);
            if (!is_array($st) || empty($st['running'])) {
                break;
            }
            usleep(100000);
        }
        @proc_close($proc);
    }
    srmdir($dataDir);
    srmdir($fixture);
    @unlink($serverLog);
});

$ready = false;
for ($i = 0; $i < 100; $i++) {
    $ping = @shttp('GET', $base . '/ping', null, [], 2);
    if ($ping['status'] === 200 && trim($ping['body']) === 'pong') {
        $ready = true;
        break;
    }
    usleep(100000);
}
sck($ready, 'spawned PHP built-in server on free port with isolated data dir', $ready ? null : @file_get_contents($serverLog));
if (!$ready) {
    exit(1);
}

$login = shttp('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', 'admin123-https://github.com/alist-org/alist')]);
$adminTok = (string) ($login['json']['data']['token'] ?? '');
sck($adminTok !== '', 'admin login');
if ($adminTok === '') {
    exit(1);
}
$authH = ['Authorization' => $adminTok, 'Accept' => 'application/json, text/event-stream'];
$r = shttp('POST', $base . '/api/admin/storage/create', ['mount_path' => '/streamdata', 'order' => 0, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]), 'disabled' => false], ['Authorization' => $adminTok]);
sck(($r['json']['code'] ?? 0) === 200, 'create Local storage /streamdata', $r['body']);

$initBody = [
    'jsonrpc' => '2.0',
    'id' => 1,
    'method' => 'initialize',
    'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 'mcp-stream-smoke', 'version' => '1.0']],
];
$r = shttp('POST', $base . '/mcp', $initBody, $authH);
$sid = (string) ($r['headers']['mcp-session-id'] ?? '');
sck($r['status'] === 200 && $sid !== '', 'initialize creates session', $r['body']);
if ($sid === '') {
    exit(1);
}
$sessH = array_merge($authH, ['mcp-session-id' => $sid, 'mcp-protocol-version' => '2025-06-18']);
$r = shttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $sessH);
sck($r['status'] === 202, 'notifications/initialized completes handshake');

// Subscribe to resource updates, unsubscribe one, then mutate media scan
// paths via the admin API; the server should queue notifications/resources/updated.
$r = shttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'resources/subscribe', 'params' => ['uri' => 'openlist://storages']], $sessH);
sck($r['status'] === 200 && array_key_exists('result', $r['json'] ?? []) && !isset($r['json']['error']), 'resources/subscribe openlist://storages succeeds', $r['body']);
$r = shttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'resources/subscribe', 'params' => ['uri' => 'openlist://server/info']], $sessH);
sck($r['status'] === 200 && !isset($r['json']['error']), 'resources/subscribe openlist://server/info succeeds', $r['body']);
$r = shttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'resources/subscribe', 'params' => ['uri' => 'openlist://media/scan-paths']], $sessH);
sck($r['status'] === 200 && !isset($r['json']['error']), 'resources/subscribe openlist://media/scan-paths succeeds', $r['body']);
$r = shttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 5, 'method' => 'resources/unsubscribe', 'params' => ['uri' => 'openlist://storages']], $sessH);
sck($r['status'] === 200 && !isset($r['json']['error']), 'resources/unsubscribe openlist://storages succeeds', $r['body']);
$r = shttp('POST', $base . '/api/admin/media/scan_paths/clear', [], ['Authorization' => $adminTok]);
sck(($r['json']['code'] ?? 0) === 200, 'admin media scan path clear triggers resource notifications', $r['body']);

// Queue an extra notification using the real store API in this test process (same data dir).
require_once $root . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'autoload.php';
putenv('OPENLIST_DATA=' . $dataDir);
$cfg = \OpenList\Support\Config::load($root);
$events = new \OpenList\Support\McpEventStore($cfg);
$queued = $events->enqueue($sid, ['jsonrpc' => '2.0', 'method' => 'notifications/resources/list_changed']);
sck($queued, 'enqueue notification into session event queue');

echo "== persistent GET /mcp SSE ==\n";
$started = microtime(true);
$r = shttp('GET', $base . '/mcp?stream=1', null, array_merge($sessH, ['Accept' => 'text/event-stream']), 12);
$elapsed = microtime(true) - $started;
$ct = (string) ($r['headers']['content-type'] ?? '');
$cc = (string) ($r['headers']['cache-control'] ?? '');
$conn = (string) ($r['headers']['connection'] ?? '');
sck($r['status'] === 200 && str_contains($ct, 'text/event-stream') && str_contains($cc, 'no-cache') && str_contains(strtolower($conn), 'keep-alive'), 'GET /mcp returns SSE headers (Content-Type/Cache-Control/Connection)', ['headers' => $r['headers'], 'status' => $r['status']]);
sck(str_contains($r['body'], "retry: 3000\n\n") && str_contains($r['body'], ": connected\n\n"), 'SSE stream sends initial retry field and connected comment', $r['body']);
sck(str_contains($r['body'], ': keep-alive'), 'SSE stream emits keep-alive comments while idle', $r['body']);
sck(str_contains($r['body'], "event: message\ndata: ") && str_contains($r['body'], '"method":"notifications/resources/list_changed"'), 'SSE stream drains queued JSON-RPC notification as message event', $r['body']);
sck(str_contains($r['body'], '"method":"notifications/resources/updated"') && str_contains($r['body'], '"uri":"openlist://server/info"') && str_contains($r['body'], '"uri":"openlist://media/scan-paths"'), 'SSE stream delivers notifications/resources/updated for subscribed resources', $r['body']);
sck(!str_contains($r['body'], '"uri":"openlist://storages"'), 'unsubscribed resource does not receive update notifications', $r['body']);
sck($elapsed >= 1.5 && $elapsed < 8.0 && !str_contains($r['error'], 'timed out'), 'SSE stream honors configurable timeout and terminates without hanging', ['elapsed' => round($elapsed, 2), 'error' => $r['error']]);
sck($events->drain($sid) === [] && !$events->hasStream($sid), 'queue is drained and stream marker cleaned after stream ends');

$r = shttp('GET', $base . '/mcp', null, array_merge($sessH, ['Accept' => 'application/json']));
sck($r['status'] === 406, 'GET /mcp with valid session but non-SSE Accept returns 406', $r);
$r = shttp('GET', $base . '/mcp', null, array_merge($authH, ['Accept' => 'text/event-stream']));
sck($r['status'] === 405, 'GET /mcp without session header remains 405 Allow POST, DELETE', $r);

echo "== session deletion cleanup ==\n";
$events->markStream($sid);
sck($events->hasStream($sid), 'stream marker exists before session delete');
$r = shttp('DELETE', $base . '/mcp', null, $sessH);
sck($r['status'] === 204, 'DELETE /mcp removes active session');
sck(!$events->hasStream($sid) && $events->drain($sid) === [], 'DELETE /mcp clears stream marker and queued notifications', ['hasStream' => $events->hasStream($sid), 'drain' => $events->drain($sid), 'dataDir' => $dataDir, 'files' => is_dir($dataDir . '/mcp_events') ? scandir($dataDir . '/mcp_events') : null]);
$r = shttp('GET', $base . '/mcp', null, array_merge($sessH, ['Accept' => 'text/event-stream']));
sck($r['status'] === 404, 'GET /mcp after session deletion returns 404');

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
