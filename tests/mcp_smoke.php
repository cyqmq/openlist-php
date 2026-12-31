<?php

declare(strict_types=1);

/**
 * End-to-end test for the Streamable HTTP MCP server at /mcp.
 *
 * Requires an instance started with MCP enabled, e.g.:
 *   OPENLIST_MCP_ENABLE=true OPENLIST_DATA=... php -S 127.0.0.1:5245 -t public public/index.php
 *
 * Usage: php tests/mcp_smoke.php [base] [admin_password]
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$pw = $argv[2] ?? 'admin123';
$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-mcp-fixture';
$passed = 0;
$failed = 0;

function mck(bool $cond, string $label, mixed $debug = null): void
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

function mhttp(string $method, string $url, mixed $body = null, array $headers = [], bool $rawBody = false): array
{
    $ch = curl_init($url);
    $rh = [];
    $list = [];
    foreach ($headers as $k => $v) {
        $list[] = is_int($k) ? (string) $v : "$k: $v";
    }
    if ($body !== null) {
        if (!$rawBody) {
            $list[] = 'Content-Type: application/json';
            $body = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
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
    curl_close($ch);
    return ['status' => (int) ($rh['@status'] ?? 0), 'headers' => $rh, 'body' => (string) $b, 'json' => json_decode((string) $b, true)];
}

function mcleanup_mount(string $mount): void
{
    global $base, $adminTok;
    $list = mhttp('GET', $base . '/api/admin/storage/list?page=1&per_page=0', null, ['Authorization' => $adminTok]);
    foreach ($list['json']['data']['content'] ?? [] as $s) {
        if (($s['mount_path'] ?? '') === $mount) {
            mhttp('POST', $base . '/api/admin/storage/delete?id=' . $s['id'], null, ['Authorization' => $adminTok]);
        }
    }
}

function mrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? mrmdir($p) : @unlink($p);
    }
    @rmdir($dir);
}

$login = mhttp('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $pw . '-https://github.com/alist-org/alist')]);
$adminTok = (string) ($login['json']['data']['token'] ?? '');
mck($adminTok !== '', 'admin login');
if ($adminTok === '') {
    exit(1);
}

echo "== Auth / Origin / Accept / protocol errors ==\n";
$r = mhttp('GET', $base . '/mcp', null, []);
mck(($r['json']['code'] ?? 0) === 401 && str_contains((string) ($r['json']['message'] ?? ''), 'Guest user is disabled'), 'no auth returns OpenList 401 guest disabled error', $r['body']);

$uname = 'mcpuser' . bin2hex(random_bytes(2));
mhttp('POST', $base . '/api/admin/user/create', ['username' => $uname, 'password' => 'mcpuser123', 'role' => 0, 'base_path' => '/', 'permission' => 0x40F8, 'disabled' => false], ['Authorization' => $adminTok]);
$ulogin = mhttp('POST', $base . '/api/auth/login/hash', ['username' => $uname, 'password' => hash('sha256', 'mcpuser123-https://github.com/alist-org/alist')]);
$userTok = (string) ($ulogin['json']['data']['token'] ?? '');
$r = mhttp('GET', $base . '/mcp', null, ['Authorization' => $userTok]);
mck(($r['json']['code'] ?? 0) === 403 && ($r['json']['message'] ?? '') === 'You are not an admin', 'non-admin user rejected with 403 You are not an admin', $r['body']);

$authH = ['Authorization' => $adminTok, 'Accept' => 'application/json, text/event-stream'];
$r = mhttp('GET', $base . '/mcp', null, $authH);
mck($r['status'] === 405 && str_contains((string) ($r['headers']['allow'] ?? ''), 'POST') && str_contains((string) ($r['headers']['allow'] ?? ''), 'DELETE') && $r['body'] === '', 'GET /mcp returns 405 with Allow POST, DELETE', $r);
$r = mhttp('GET', $base . '/mcp', null, array_merge($authH, ['Origin' => 'http://evil.example']));
mck($r['status'] === 403, 'GET /mcp rejects mismatched Origin with 403', $r);
$r = mhttp('GET', $base . '/mcp', null, array_merge($authH, ['Origin' => $base]));
mck($r['status'] === 405, 'GET /mcp accepts same-origin Origin', $r);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Authorization' => $adminTok, 'Accept' => '', 'Content-Type' => 'application/json']);
mck($r['status'] === 406 && ($r['json']['error']['code'] ?? 0) === -32000 && str_contains((string) ($r['json']['error']['message'] ?? ''), 'Not Acceptable'), 'POST without Accept returns 406 JSON-RPC -32000', $r['body']);
$r = mhttp('POST', $base . '/mcp', '{bad json', $authH, true);
mck($r['status'] === 400 && ($r['json']['error']['code'] ?? 0) === -32700 && $r['json']['id'] === null, 'invalid JSON returns 400 -32700 parse error', $r['body']);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '1.0', 'id' => 7, 'method' => 'ping'], $authH);
mck($r['status'] === 400 && ($r['json']['error']['code'] ?? 0) === -32600 && ($r['json']['id'] ?? null) === 7, 'wrong jsonrpc version returns 400 -32600 invalid request', $r['body']);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []], array_merge($authH, ['Origin' => 'http://evil.example']));
mck($r['status'] === 403 && $r['body'] === '', 'POST rejects mismatched Origin with empty 403', $r);

echo "== initialize / session lifecycle ==\n";
$initBody = [
    'jsonrpc' => '2.0',
    'id' => 1,
    'method' => 'initialize',
    'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 'mcp-smoke', 'version' => '1.0']],
];
$r = mhttp('POST', $base . '/mcp', $initBody, $authH);
$sid = (string) ($r['headers']['mcp-session-id'] ?? '');
$res = $r['json']['result'] ?? [];
mck($r['status'] === 200 && $sid !== '' && ($res['protocolVersion'] ?? '') === '2025-06-18' && ($res['capabilities']['tools']['listChanged'] ?? null) === false && ($res['serverInfo']['name'] ?? '') === 'OpenList MCP' && str_contains((string) ($res['instructions'] ?? ''), 'openlist.fs.list'), 'initialize negotiates protocol version, returns session header and server info', $r);

$sessH = array_merge($authH, ['mcp-session-id' => $sid, 'mcp-protocol-version' => '2025-06-18']);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping'], $sessH);
mck($r['status'] === 200 && ($r['json']['id'] ?? null) === 2 && str_contains($r['body'], '"result":{}'), 'ping returns empty object result', $r['body']);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list'], $sessH);
mck($r['status'] === 400 && ($r['json']['error']['code'] ?? 0) === -32002 && ($r['json']['error']['message'] ?? '') === 'MCP session not initialized', 'tools/list before notifications/initialized returns -32002', $r['body']);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $sessH);
mck($r['status'] === 202 && $r['body'] === '', 'notifications/initialized returns 202 with empty body', $r);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/list'], $sessH);
$tn = array_column($r['json']['result']['tools'] ?? [], 'name');
mck($r['status'] === 200 && $tn === ['openlist.fs.list', 'openlist.fs.get', 'openlist.fs.link'], 'tools/list returns the three OpenList tools', $tn);
$firstTool = $r['json']['result']['tools'][0] ?? [];
mck(($firstTool['inputSchema']['required'] ?? []) === ['path'] && isset($firstTool['inputSchema']['properties']['refresh'], $firstTool['inputSchema']['properties']['per_page']), 'fs.list schema exposes path/refresh/password/page/per_page', $firstTool);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/list', 'params' => 'bad'], $sessH);
mck($r['status'] === 200 && ($r['json']['error']['code'] ?? 0) === -32602 && ($r['json']['error']['message'] ?? '') === 'invalid tools/list params', 'tools/list invalid params returns -32602', $r['body']);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 6, 'method' => 'ping'], array_merge($authH, ['mcp-session-id' => $sid, 'mcp-protocol-version' => '1999-01-01']));
mck($r['status'] === 400 && ($r['json']['error']['code'] ?? 0) === -32000, 'unsupported MCP-Protocol-Version returns 400 -32000', $r['body']);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 7, 'method' => 'ping'], array_merge($authH, ['mcp-session-id' => $sid]));
mck($r['status'] === 200 && isset($r['json']['result']), 'missing MCP-Protocol-Version accepted for negotiated supported version', $r['body']);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 8, 'method' => 'foo/bar'], $sessH);
mck($r['status'] === 200 && ($r['json']['error']['code'] ?? 0) === -32601 && ($r['json']['error']['message'] ?? '') === 'method "foo/bar" not implemented yet', 'unknown method returns -32601 with message', $r['body']);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 9, 'method' => 'ping'], array_merge($authH, ['mcp-session-id' => 'openlist-does-not-exist', 'mcp-protocol-version' => '2025-11-25']));
mck($r['status'] === 404 && ($r['json']['error']['code'] ?? 0) === -32001, 'unknown session returns 404 -32001', $r['body']);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 10, 'method' => 'ping'], $authH);
mck($r['status'] === 400 && ($r['json']['error']['code'] ?? 0) === -32000 && ($r['json']['error']['message'] ?? '') === 'missing MCP session', 'missing session header returns 400 -32000', $r['body']);

echo "== FS tools ==\n";
mrmdir($fixture);
mkdir($fixture . '/sub', 0777, true);
file_put_contents($fixture . '/hello.txt', 'hello mcp');
file_put_contents($fixture . '/movie.mp4', 'fake-video');
file_put_contents($fixture . '/movie.srt', "1\n00:00:00,000 --> 00:00:01,000\nhi\n");
file_put_contents($fixture . '/sub/child.txt', 'child');
mcleanup_mount('/mcpdata');
$r = mhttp('POST', $base . '/api/admin/storage/create', ['mount_path' => '/mcpdata', 'order' => 0, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]), 'disabled' => false], ['Authorization' => $adminTok]);
mck(($r['json']['code'] ?? 0) === 200, 'create Local storage /mcpdata', $r['body']);

$toolId = 100;
$callTool = function (string $name, mixed $arguments, ?int $expectHttp = 200) use ($base, $sessH, &$toolId): array {
    $body = ['jsonrpc' => '2.0', 'id' => ++$toolId, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]];
    return mhttp('POST', $base . '/mcp', $body, $sessH);
};

$r = $callTool('openlist.fs.list', ['path' => '/mcpdata']);
$res = $r['json']['result'] ?? [];
$items = $res['structuredContent']['content'] ?? [];
$names = array_column($items, 'name');
sort($names);
mck($r['status'] === 200 && empty($res['isError']) && ($res['structuredContent']['total'] ?? 0) === 4 && $names === ['hello.txt', 'movie.mp4', 'movie.srt', 'sub'], 'fs.list returns storage entries with total and structuredContent', $res);
mck(($res['structuredContent']['provider'] ?? '') === 'unknown' && ($res['structuredContent']['write'] ?? false) === true && ($res['structuredContent']['write_content_bypass'] ?? false) === false, 'fs.list response includes provider=unknown and write flags', $res['structuredContent'] ?? null);
$textPayload = json_decode((string) ($res['content'][0]['text'] ?? ''), true);
mck(is_array($textPayload) && $textPayload === ($res['structuredContent'] ?? null), 'fs.list text content mirrors structuredContent JSON', $res['content'] ?? null);
$hello = null;
foreach ($items as $it) {
    if (($it['name'] ?? '') === 'hello.txt') {
        $hello = $it;
    }
}
mck(($hello['size'] ?? 0) === 9 && ($hello['is_dir'] ?? true) === false && ($hello['type'] ?? 0) === 4, 'fs.list item reports size/is_dir/type (TEXT=4)', $hello);

$r = $callTool('openlist.fs.list', ['path' => '/mcpdata', 'page' => 2, 'per_page' => 2]);
mck(count($r['json']['result']['structuredContent']['content'] ?? []) === 2 && ($r['json']['result']['structuredContent']['total'] ?? 0) === 4, 'fs.list pagination page=2 per_page=2 returns 2 of 4', $r['json']['result']['structuredContent'] ?? null);
$r = $callTool('openlist.fs.list', ['path' => '/mcpdata', 'page' => 9, 'per_page' => 2]);
mck(($r['json']['result']['structuredContent']['content'] ?? null) === [] && ($r['json']['result']['structuredContent']['total'] ?? 0) === 4, 'fs.list out-of-range page returns empty content + total', $r['json']['result']['structuredContent'] ?? null);
$r = $callTool('openlist.fs.list', ['path' => '/mcpdata', 'refresh' => true]);
mck(empty($r['json']['result']['isError']) && count($r['json']['result']['structuredContent']['content'] ?? []) === 4, 'admin fs.list refresh=true succeeds', $r['json']['result'] ?? null);
$r = $callTool('openlist.fs.list', new stdClass());
mck(($r['json']['result']['isError'] ?? false) === true && ($r['json']['result']['content'][0]['text'] ?? '') === 'path is required', 'fs.list missing path returns tool error', $r['json']['result'] ?? null);
$r = $callTool('openlist.fs.list', 'oops');
mck(($r['json']['result']['isError'] ?? false) === true && ($r['json']['result']['content'][0]['text'] ?? '') === 'invalid openlist.fs.list arguments', 'fs.list invalid arguments returns tool error', $r['json']['result'] ?? null);
$r = $callTool('openlist.fs.list', null);
mck(($r['json']['result']['isError'] ?? false) === true && ($r['json']['result']['content'][0]['text'] ?? '') === 'invalid openlist.fs.list arguments', 'fs.list null arguments returns invalid arguments error', $r['json']['result'] ?? null);

$r = $callTool('openlist.fs.get', ['path' => '/mcpdata/hello.txt']);
$g = $r['json']['result']['structuredContent'] ?? [];
mck(empty($r['json']['result']['isError']) && ($g['name'] ?? '') === 'hello.txt' && ($g['size'] ?? 0) === 9 && ($g['provider'] ?? '') === 'Local' && ($g['is_dir'] ?? true) === false && str_contains((string) ($g['raw_url'] ?? ''), '/p/mcpdata/hello.txt'), 'fs.get returns object details + proxied raw_url for Local', $g);
$rawUrl = (string) ($g['raw_url'] ?? '');
if ($rawUrl !== '') {
    if (str_starts_with($rawUrl, '/')) {
        $rawUrl = $base . $rawUrl;
    }
    $dl = mhttp('GET', $rawUrl);
    mck($dl['status'] === 200 && $dl['body'] === 'hello mcp', 'fs.get raw_url downloads the file content', ['status' => $dl['status'], 'body' => $dl['body']]);
} else {
    mck(false, 'fs.get raw_url downloads the file content', 'empty raw_url');
}
$r = $callTool('openlist.fs.get', ['path' => '/mcpdata/sub']);
$g = $r['json']['result']['structuredContent'] ?? [];
mck(($g['is_dir'] ?? false) === true && ($g['raw_url'] ?? null) === '' && empty($r['json']['result']['isError']), 'fs.get directory returns is_dir=true and empty raw_url', $g);
$r = $callTool('openlist.fs.get', ['path' => '/mcpdata/movie.mp4']);
$g = $r['json']['result']['structuredContent'] ?? [];
$relNames = array_column($g['related'] ?? [], 'name');
mck(in_array('movie.srt', $relNames, true) && !in_array('movie.mp4', $relNames, true), 'fs.get video includes related sidecar files', $g['related'] ?? null);
$r = $callTool('openlist.fs.get', ['path' => '/mcpdata/nope.txt']);
mck(($r['json']['result']['isError'] ?? false) === true && (string) ($r['json']['result']['content'][0]['text'] ?? '') !== '', 'fs.get missing path returns tool error', $r['json']['result'] ?? null);

$r = $callTool('openlist.fs.link', ['path' => '/mcpdata/hello.txt']);
$l = $r['json']['result']['structuredContent'] ?? [];
mck(empty($r['json']['result']['isError']) && ($l['name'] ?? '') === 'hello.txt' && ($l['provider'] ?? '') === 'Local' && ($l['url_type'] ?? '') === 'proxy' && str_contains((string) ($l['url'] ?? ''), '/p/mcpdata/hello.txt') && ($l['url'] ?? '') === ($l['proxy_url'] ?? '') && str_contains((string) ($l['download_url'] ?? ''), '/d/mcpdata/hello.txt'), 'fs.link on must-proxy Local returns proxy url + download_url', $l);
if (!empty($l['download_url'])) {
    $du = (string) $l['download_url'];
    if (str_starts_with($du, '/')) {
        $du = $base . $du;
    }
    $dl = mhttp('GET', $du);
    mck($dl['status'] === 200 && $dl['body'] === 'hello mcp', 'fs.link download_url downloads the file', ['status' => $dl['status'], 'body' => $dl['body']]);
} else {
    mck(false, 'fs.link download_url downloads the file', 'empty download_url');
}
$r = $callTool('openlist.fs.link', ['path' => '/mcpdata/hello.txt', 'type' => 'video']);
$l2 = $r['json']['result']['structuredContent'] ?? [];
mck(str_contains((string) ($l2['download_url'] ?? ''), 'type=video') && str_contains((string) ($l2['proxy_url'] ?? ''), 'type=video'), 'fs.link forwards type query param to urls', $l2);
$r = $callTool('openlist.fs.link', ['path' => '/mcpdata/sub']);
mck(($r['json']['result']['isError'] ?? false) === true && ($r['json']['result']['content'][0]['text'] ?? '') === 'path is a directory', 'fs.link on directory returns tool error', $r['json']['result'] ?? null);
$r = $callTool('openlist.fs.link', new stdClass());
mck(($r['json']['result']['isError'] ?? false) === true && ($r['json']['result']['content'][0]['text'] ?? '') === 'path is required', 'fs.link missing path returns tool error', $r['json']['result'] ?? null);

echo "== tools/call errors / session reuse / delete ==\n";
$r = $callTool('openlist.fs.remove', ['path' => '/mcpdata/hello.txt']);
mck($r['status'] === 200 && ($r['json']['error']['code'] ?? 0) === -32601 && ($r['json']['error']['message'] ?? '') === 'unknown tool', 'unknown tool returns JSON-RPC -32601 error', $r['body']);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 900, 'method' => 'tools/call', 'params' => ['arguments' => []]], $sessH);
mck($r['status'] === 400 && ($r['json']['error']['code'] ?? 0) === -32602 && ($r['json']['error']['message'] ?? '') === 'invalid tools/call params', 'tools/call missing name returns 400 -32602', $r['body']);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 901, 'method' => 'tools/call', 'params' => []], $sessH);
mck($r['status'] === 400 && ($r['json']['error']['code'] ?? 0) === -32602, 'tools/call empty params returns 400 -32602', $r['body']);

$r = mhttp('POST', $base . '/mcp', $initBody, array_merge($authH, ['mcp-session-id' => $sid]));
$sid2 = (string) ($r['headers']['mcp-session-id'] ?? '');
mck($r['status'] === 200 && $sid2 === $sid, 'initialize with existing session header reuses session id', ['sid' => $sid, 'sid2' => $sid2]);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 902, 'method' => 'tools/list'], $sessH);
mck($r['status'] === 400 && ($r['json']['error']['code'] ?? 0) === -32002, 're-initialized session requires notifications/initialized again', $r['body']);
mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $sessH);

echo "== SSE / resources / prompts ==\n";
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 904, 'method' => 'ping'], array_merge($authH, ['mcp-session-id' => $sid, 'mcp-protocol-version' => '2025-06-18', 'Accept' => 'text/event-stream']));
$sseData = null;
if (preg_match('/^data: (.+)$/m', $r['body'], $mm)) {
    $sseData = json_decode($mm[1], true);
}
mck($r['status'] === 200 && str_contains((string) ($r['headers']['content-type'] ?? ''), 'text/event-stream') && str_starts_with($r['body'], "event: message\ndata: ") && ($sseData['id'] ?? null) === 904 && isset($sseData['result']), 'Accept text/event-stream only returns a single SSE message event', ['headers' => $r['headers'], 'body' => $r['body']]);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 905, 'method' => 'resources/list'], $sessH);
$resList = $r['json']['result']['resources'] ?? [];
$resUris = array_column($resList, 'uri');
$mcpdataResourceUri = '';
foreach ($resList as $resource) {
    if (str_starts_with((string) ($resource['uri'] ?? ''), 'openlist://storage/') && str_contains((string) ($resource['name'] ?? ''), '/mcpdata')) {
        $mcpdataResourceUri = (string) $resource['uri'];
    }
}
mck($r['status'] === 200 && in_array('openlist://server/info', $resUris, true) && in_array('openlist://storages', $resUris, true) && in_array('openlist://media/scan-paths', $resUris, true) && $mcpdataResourceUri !== '', 'resources/list returns server, storage, media and per-storage resources', $r['body']);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 921, 'method' => 'resources/subscribe', 'params' => ['uri' => 'openlist://server/info']], $sessH);
mck($r['status'] === 200 && array_key_exists('result', $r['json'] ?? []) && !isset($r['json']['error']), 'resources/subscribe accepts a concrete resource URI', $r['body']);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 922, 'method' => 'resources/subscribe', 'params' => ['uri' => 'openlist://nope']], $sessH);
mck($r['status'] === 200 && ($r['json']['error']['code'] ?? 0) === -32002 && ($r['json']['error']['message'] ?? '') === 'resource not found', 'resources/subscribe unknown URI returns -32002 resource not found', $r['body']);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 923, 'method' => 'resources/subscribe', 'params' => []], $sessH);
mck($r['status'] === 400 && ($r['json']['error']['code'] ?? 0) === -32602 && ($r['json']['error']['message'] ?? '') === 'invalid resources/subscribe params', 'resources/subscribe invalid params returns 400 -32602', $r['body']);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 924, 'method' => 'resources/unsubscribe', 'params' => ['uri' => 'openlist://server/info']], $sessH);
mck($r['status'] === 200 && array_key_exists('result', $r['json'] ?? []) && !isset($r['json']['error']), 'resources/unsubscribe accepts a subscribed URI', $r['body']);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 906, 'method' => 'resources/templates/list'], $sessH);
$tplUris = array_column($r['json']['result']['resourceTemplates'] ?? [], 'uriTemplate');
mck($r['status'] === 200 && in_array('openlist://fs/{path}', $tplUris, true) && in_array('openlist://storage/{id}', $tplUris, true), 'resources/templates/list returns fs and storage templates', $r['body']);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 907, 'method' => 'prompts/list'], $sessH);
$promptNames = array_column($r['json']['result']['prompts'] ?? [], 'name');
mck($r['status'] === 200 && in_array('openlist_explore', $promptNames, true) && in_array('openlist_file_info', $promptNames, true) && in_array('openlist_share_link', $promptNames, true) && in_array('openlist_storage_overview', $promptNames, true), 'prompts/list returns OpenList prompt templates', $r['body']);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 908, 'method' => 'resources/read', 'params' => ['uri' => 'openlist://x']], $sessH);
mck($r['status'] === 200 && ($r['json']['error']['code'] ?? 0) === -32002 && ($r['json']['error']['message'] ?? '') === 'resource not found', 'resources/read returns -32002 resource not found', $r['body']);

echo "== resources/read / prompts/get payloads ==\n";
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 909, 'method' => 'resources/read', 'params' => ['uri' => 'openlist://storages']], $sessH);
$text = (string) ($r['json']['result']['contents'][0]['text'] ?? '');
$storagesData = json_decode($text, true);
$hasMcpdata = false;
foreach ($storagesData['storages'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/mcpdata') {
        $hasMcpdata = true;
    }
}
mck($r['status'] === 200 && ($r['json']['result']['contents'][0]['mimeType'] ?? '') === 'application/json' && $hasMcpdata && !str_contains($text, 'addition') && !str_contains($text, $fixture), 'resources/read openlist://storages lists mounts without addition/credentials', ['text' => $text]);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 910, 'method' => 'resources/read', 'params' => ['uri' => $mcpdataResourceUri]], $sessH);
$storageData = json_decode((string) ($r['json']['result']['contents'][0]['text'] ?? ''), true);
mck($r['status'] === 200 && ($storageData['mount_path'] ?? '') === '/mcpdata' && ($storageData['driver'] ?? '') === 'Local' && !str_contains((string) ($r['json']['result']['contents'][0]['text'] ?? ''), 'addition'), 'resources/read storage/<id> returns safe metadata', $storageData);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 911, 'method' => 'resources/read', 'params' => ['uri' => 'openlist://fs/mcpdata']], $sessH);
$fsData = json_decode((string) ($r['json']['result']['contents'][0]['text'] ?? ''), true);
$fsNames = array_column($fsData['content'] ?? [], 'name');
sort($fsNames);
mck($r['status'] === 200 && ($fsData['is_dir'] ?? false) === true && ($fsData['total'] ?? 0) === 4 && $fsNames === ['hello.txt', 'movie.mp4', 'movie.srt', 'sub'], 'resources/read openlist://fs/<path> returns directory listing', $fsData);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 912, 'method' => 'resources/read', 'params' => ['uri' => 'openlist://fs/mcpdata/hello.txt']], $sessH);
$fileData = json_decode((string) ($r['json']['result']['contents'][0]['text'] ?? ''), true);
mck($r['status'] === 200 && ($fileData['is_dir'] ?? true) === false && ($fileData['name'] ?? '') === 'hello.txt' && ($fileData['size'] ?? 0) === 9, 'resources/read openlist://fs/<file> returns file metadata', $fileData);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 913, 'method' => 'resources/read', 'params' => ['uri' => 'openlist://media/scan-paths']], $sessH);
$mediaData = json_decode((string) ($r['json']['result']['contents'][0]['text'] ?? ''), true);
mck($r['status'] === 200 && ($mediaData['total'] ?? -1) === 0 && ($mediaData['scan_paths'] ?? null) === [], 'resources/read openlist://media/scan-paths returns scan path list', $mediaData);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 914, 'method' => 'resources/read', 'params' => []], $sessH);
mck($r['status'] === 400 && ($r['json']['error']['code'] ?? 0) === -32602 && ($r['json']['error']['message'] ?? '') === 'invalid resources/read params', 'resources/read invalid params returns 400 -32602', $r['body']);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 915, 'method' => 'prompts/get', 'params' => ['name' => 'openlist_explore', 'arguments' => ['path' => '/mcpdata', 'goal' => 'inventory']]], $sessH);
$prompt = $r['json']['result'] ?? [];
$promptText = (string) ($prompt['messages'][0]['content']['text'] ?? '');
mck($r['status'] === 200 && ($prompt['messages'][0]['role'] ?? '') === 'user' && ($prompt['messages'][0]['content']['type'] ?? '') === 'text' && str_contains($promptText, 'openlist.fs.list') && str_contains($promptText, '/mcpdata') && str_contains($promptText, 'inventory'), 'prompts/get returns user text messages for openlist_explore', $prompt);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 916, 'method' => 'prompts/get', 'params' => ['name' => 'openlist_file_info', 'arguments' => ['path' => '/mcpdata/hello.txt']]], $sessH);
$promptText = (string) ($r['json']['result']['messages'][0]['content']['text'] ?? '');
mck($r['status'] === 200 && str_contains($promptText, 'openlist.fs.get') && str_contains($promptText, '/mcpdata/hello.txt'), 'prompts/get returns template for openlist_file_info', $promptText);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 917, 'method' => 'prompts/get', 'params' => ['name' => 'unknown_prompt']], $sessH);
mck($r['status'] === 200 && ($r['json']['error']['code'] ?? 0) === -32602 && ($r['json']['error']['message'] ?? '') === 'unknown prompt', 'prompts/get unknown prompt returns -32602', $r['body']);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 918, 'method' => 'prompts/get', 'params' => ['name' => 'openlist_explore', 'arguments' => []]], $sessH);
mck($r['status'] === 200 && ($r['json']['error']['code'] ?? 0) === -32602 && str_contains((string) ($r['json']['error']['message'] ?? ''), 'missing required prompt argument'), 'prompts/get missing required argument returns -32602', $r['body']);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 919, 'method' => 'prompts/get', 'params' => ['name' => 'openlist_explore', 'arguments' => ['path' => 123]]], $sessH);
mck($r['status'] === 400 && ($r['json']['error']['code'] ?? 0) === -32602 && ($r['json']['error']['message'] ?? '') === 'invalid prompts/get params', 'prompts/get non-string argument returns 400 -32602', $r['body']);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 920, 'method' => 'prompts/list', 'params' => 'bad'], $sessH);
mck($r['status'] === 200 && ($r['json']['error']['code'] ?? 0) === -32602 && ($r['json']['error']['message'] ?? '') === 'invalid prompts/list params', 'prompts/list invalid params returns -32602', $r['body']);
$r = mhttp('GET', $base . '/mcp', null, array_merge($authH, ['mcp-session-id' => 'openlist-does-not-exist', 'mcp-protocol-version' => '2025-06-18', 'Accept' => 'text/event-stream']));
mck($r['status'] === 404, 'GET /mcp with unknown session returns 404', $r);
$r = mhttp('POST', $base . '/mcp', str_repeat('x', (1 << 20) + 1), $authH, true);
mck($r['status'] === 413 && ($r['json']['error']['code'] ?? 0) === -32600 && ($r['json']['error']['message'] ?? '') === 'request body too large', 'POST body over 1 MiB returns 413 -32600', $r['body']);
$r = mhttp('POST', $base . '/mcp', $initBody, $authH);
$caps = $r['json']['result']['capabilities'] ?? [];
mck(isset($caps['resources']['listChanged'], $caps['prompts']['listChanged'], $caps['tools']['listChanged']) && $caps['tools']['listChanged'] === false && ($caps['resources']['subscribe'] ?? false) === true, 'initialize advertises tools/resources(subscribe)/prompts capabilities', $caps);

$r = mhttp('DELETE', $base . '/mcp', null, $sessH);
mck($r['status'] === 204 && $r['body'] === '', 'DELETE /mcp deletes session with 204', $r);
$r = mhttp('POST', $base . '/mcp', ['jsonrpc' => '2.0', 'id' => 903, 'method' => 'ping'], $sessH);
mck($r['status'] === 404 && ($r['json']['error']['code'] ?? 0) === -32001 && ($r['json']['error']['message'] ?? '') === 'session not found', 'deleted session returns 404 session not found', $r['body']);

echo "== Cleanup ==\n";
mcleanup_mount('/mcpdata');
mrmdir($fixture);

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
