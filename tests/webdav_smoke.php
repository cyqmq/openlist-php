<?php

declare(strict_types=1);

/**
 * End-to-end test for the WebDav driver against tests/mock_webdav.php.
 *
 * Usage:
 *   php tests/webdav_smoke.php [php_base_url] [admin_password] [webdav_url] [user] [pass] [local_fixture_dir]
 * Defaults: http://127.0.0.1:5245 admin123 http://127.0.0.1:5248/dav davuser davpass
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$davUrl = $argv[3] ?? 'http://127.0.0.1:5248/dav';
$davUser = $argv[4] ?? 'davuser';
$davPass = $argv[5] ?? 'davpass';
$fixture = $argv[6] ?? (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-fixture');

$passed = 0;
$failed = 0;
function wcheck(bool $cond, string $label, mixed $debug = null): void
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
function wreq(string $method, string $url, mixed $json = null, array $headers = [], ?string $rawBody = null, bool $head = false): array
{
    $ch = curl_init($url);
    $respHeaders = [];
    $h = [];
    foreach ($headers as $k => $v) {
        $h[] = is_int($k) ? (string) $v : "$k: $v";
    }
    if ($json !== null) {
        $rawBody = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $h[] = 'Content-Type: application/json';
    }
    if ($rawBody !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $rawBody);
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_NOBODY => $head,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => $h,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
            $pos = strpos($line, ':');
            if ($pos !== false) {
                $respHeaders[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
            }
            return strlen($line);
        },
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($body === false) {
        throw new RuntimeException("curl failed: $method $url: $err");
    }
    return ['status' => $status, 'headers' => $respHeaders, 'body' => (string) $body, 'json' => json_decode((string) $body, true)];
}
$token = '';
function wapi(string $method, string $path, mixed $json = null, array $headers = [], ?string $rawBody = null): array
{
    global $base, $token;
    if ($token !== '') {
        $headers['Authorization'] = $token;
    }
    return wreq($method, $base . $path, $json, $headers, $rawBody);
}
function wtasks(string $type, int $atLeastDone, float $timeout = 25.0): array
{
    $deadline = microtime(true) + $timeout;
    do {
        $undone = wapi('GET', '/api/task/' . $type . '/undone');
        $done = wapi('GET', '/api/task/' . $type . '/done');
        $u = $undone['json']['data'] ?? null;
        $d = $done['json']['data'] ?? null;
        if (is_array($u) && is_array($d) && $u === [] && count($d) >= $atLeastDone) {
            return $d;
        }
        usleep(150000);
    } while (microtime(true) < $deadline);
    $undone = wapi('GET', '/api/task/' . $type . '/undone');
    $done = wapi('GET', '/api/task/' . $type . '/done');
    echo '  (wtasks timeout: undone=' . json_encode($undone['json']['data'] ?? null) . ' done=' . json_encode($done['json']['data'] ?? null) . ")\n";
    return $done['json']['data'] ?? [];
}
function wdoneCount(string $type): int
{
    return count(wapi('GET', '/api/task/' . $type . '/done')['json']['data'] ?? []);
}

// --- login ---
$r = wreq('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $adminPassword . '-https://github.com/alist-org/alist')]);
$token = (string) ($r['json']['data']['token'] ?? '');
wcheck($token !== '', 'admin login');
if ($token === '') {
    exit(1);
}

// --- cleanup previous test storage ---
$r = wapi('GET', '/api/admin/storage/list?page=1&per_page=0');
foreach ($r['json']['data']['content'] ?? [] as $s) {
    if (in_array($s['mount_path'], ['/dav', '/davbad'], true)) {
        wapi('POST', '/api/admin/storage/delete?id=' . $s['id']);
    }
}

// --- create WebDav storage ---
$addition = json_encode([
    'vendor' => 'other', 'address' => $davUrl, 'username' => $davUser, 'password' => $davPass,
    'root_folder_path' => '/', 'tls_insecure_skip_verify' => false,
]);
$r = wapi('POST', '/api/admin/storage/create', [
    'mount_path' => '/dav', 'order' => 0, 'driver' => 'WebDav', 'cache_expiration' => 30, 'status' => '',
    'addition' => $addition, 'remark' => 'webdav smoke', 'disabled' => false, 'web_proxy' => true,
]);
$davId = (int) ($r['json']['data']['id'] ?? 0);
wcheck(($r['json']['code'] ?? 0) === 200 && $davId > 0, 'create WebDav storage', $r['json'] ?? $r['body']);

$r = wapi('POST', '/api/fs/list', ['path' => '/dav', 'password' => '', 'refresh' => false, 'page' => 1, 'per_page' => 0]);
wcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['provider'] ?? '') === 'WebDav' && ($r['json']['data']['total'] ?? -1) === 0, 'list empty WebDav root (PROPFIND depth 1, self filtered)', $r['json'] ?? $r['body']);

$r = wapi('POST', '/api/fs/mkdir', ['path' => '/dav/docs']);
wcheck(($r['json']['code'] ?? 0) === 200, 'mkdir on WebDav (MKCOL)', $r['json'] ?? $r['body']);
$r = wapi('POST', '/api/fs/mkdir', ['path' => '/dav/docs/nested']);
wcheck(($r['json']['code'] ?? 0) === 200, 'mkdir second WebDav collection', $r['json'] ?? $r['body']);
$r = wapi('POST', '/api/fs/list', ['path' => '/dav', 'password' => '', 'refresh' => false, 'page' => 1, 'per_page' => 0]);
$items = [];
foreach ($r['json']['data']['content'] ?? [] as $it) {
    $items[$it['name']] = $it;
}
wcheck(isset($items['docs']) && $items['docs']['is_dir'] === true && $items['docs']['type'] === 1, 'fs/list shows WebDav collection', $r['json'] ?? $r['body']);

// --- upload raw + multipart ---
$payload = "webdav hello " . str_repeat('Z', 500);
$r = wreq('PUT', $base . '/api/fs/put', null, [
    'Authorization' => $token, 'File-Path' => rawurlencode('/dav/docs/hello.txt'), 'Overwrite' => 'true',
    'Last-Modified' => (string) (time() * 1000),
], $payload);
wcheck(($r['json']['code'] ?? 0) === 200, 'PUT /api/fs/put uploads to WebDav', $r['json'] ?? $r['body']);

$boundary = '----DavTest' . bin2hex(random_bytes(4));
$binary = "dav multipart \x00\xff data\n" . str_repeat('B', 3000);
$mp = "--$boundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"ignored.bin\"\r\nContent-Type: application/octet-stream\r\n\r\n" . $binary . "\r\n--$boundary--\r\n";
$r = wreq('PUT', $base . '/api/fs/form', null, [
    'Authorization' => $token, 'File-Path' => rawurlencode('/dav/docs/form.txt'), 'Overwrite' => 'true',
    'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
], $mp);
wcheck(($r['json']['code'] ?? 0) === 200, 'PUT /api/fs/form uploads multipart to WebDav', $r['json'] ?? $r['body']);

$r = wapi('POST', '/api/fs/list', ['path' => '/dav/docs', 'password' => '', 'refresh' => false, 'page' => 1, 'per_page' => 0]);
$names = array_column($r['json']['data']['content'] ?? [], 'name');
sort($names);
wcheck($names === ['form.txt', 'hello.txt', 'nested'], 'WebDav listing shows uploaded files and nested dir', $r['json'] ?? $r['body']);
$fileEntry = null;
foreach ($r['json']['data']['content'] ?? [] as $it) {
    if ($it['name'] === 'hello.txt') {
        $fileEntry = $it;
    }
}
wcheck(($fileEntry['size'] ?? 0) === strlen($payload) && ($fileEntry['type'] ?? 0) === 4 && ($fileEntry['sign'] ?? '') !== '', 'WebDav PROPFIND size/mtime mapped to ObjResp', $fileEntry);

// Directory cache: a file added directly on the WebDAV server is not visible until refresh=true
$rDirect = wreq('PUT', rtrim($davUrl, '/') . '/docs/external.txt', 'added directly on webdav', ['Authorization: Basic ' . base64_encode($davUser . ':' . $davPass)]);
wcheck($rDirect['status'] === 201, 'setup: direct PUT to mock WebDAV outside OpenList', $rDirect['status']);
$r = wapi('POST', '/api/fs/list', ['path' => '/dav/docs', 'password' => '', 'refresh' => false, 'page' => 1, 'per_page' => 0]);
$cachedNames = array_column($r['json']['data']['content'] ?? [], 'name');
wcheck(($r['json']['code'] ?? 0) === 200 && !in_array('external.txt', $cachedNames, true) && in_array('hello.txt', $cachedNames, true), 'fs/list uses WebDav directory cache when refresh=false', $cachedNames);
$r = wapi('POST', '/api/fs/list', ['path' => '/dav/docs', 'password' => '', 'refresh' => true, 'page' => 1, 'per_page' => 0]);
$freshNames = array_column($r['json']['data']['content'] ?? [], 'name');
wcheck(in_array('external.txt', $freshNames, true), 'fs/list refresh=true bypasses cache and sees direct change', $freshNames);
$rDirect = wreq('DELETE', rtrim($davUrl, '/') . '/docs/external.txt', null, ['Authorization: Basic ' . base64_encode($davUser . ':' . $davPass)]);
wcheck($rDirect['status'] === 204, 'cleanup: direct DELETE of external.txt on mock WebDAV', $rDirect['status']);

// --- fs/get + proxy download + Range ---
$r = wapi('POST', '/api/fs/get', ['path' => '/dav/docs/hello.txt', 'password' => '']);
$g = $r['json']['data'] ?? [];
$rawUrl = (string) ($g['raw_url'] ?? '');
wcheck(($r['json']['code'] ?? 0) === 200 && str_contains($rawUrl, '/p/dav/docs/hello.txt?sign=') && ($g['provider'] ?? '') === 'WebDav' && ($g['size'] ?? 0) === strlen($payload), 'fs/get WebDav file returns proxy raw_url', $r['json'] ?? $r['body']);
$r = wreq('GET', $rawUrl);
wcheck($r['status'] === 200 && $r['body'] === $payload, 'signed /p proxies WebDav content with Basic auth', ['status' => $r['status'], 'len' => strlen($r['body'])]);
$r = wreq('GET', $rawUrl, null, ['Range: bytes=0-11']);
wcheck($r['status'] === 206 && $r['body'] === 'webdav hello' && str_contains($r['headers']['content-range'] ?? '', 'bytes 0-11/'), 'proxy forwards Range to WebDav and relays 206', ['status' => $r['status'], 'headers' => $r['headers'], 'body' => $r['body']]);

$r = wapi('POST', '/api/fs/get', ['path' => '/dav/docs/form.txt', 'password' => '']);
$formUrl = (string) ($r['json']['data']['raw_url'] ?? '');
$r = wreq('GET', $formUrl);
wcheck($r['status'] === 200 && $r['body'] === $binary, 'multipart-uploaded binary round-trips through WebDav unmangled', ['status' => $r['status'], 'len' => strlen($r['body'])]);

// --- /d endpoint: WebDav has web_proxy=true, so it proxies too ---
$dUrl = str_replace('/p/dav/docs/hello.txt', '/d/dav/docs/hello.txt', $rawUrl);
$r = wreq('GET', $dUrl);
wcheck($r['status'] === 200 && $r['body'] === $payload, '/d proxies WebDav when web_proxy=true', ['status' => $r['status'], 'body' => substr($r['body'], 0, 100)]);

// --- rename ---
$r = wapi('POST', '/api/fs/rename', ['path' => '/dav/docs/form.txt', 'name' => 'renamed.txt', 'overwrite' => false]);
wcheck(($r['json']['code'] ?? 0) === 200, 'rename on WebDav (MOVE)', $r['json'] ?? $r['body']);
$r = wapi('POST', '/api/fs/list', ['path' => '/dav/docs', 'password' => '', 'refresh' => false, 'page' => 1, 'per_page' => 0]);
$names = array_column($r['json']['data']['content'] ?? [], 'name');
sort($names);
wcheck($names === ['hello.txt', 'nested', 'renamed.txt'], 'renamed file visible in WebDav listing', $names);

// --- copy directory to a new location (COPY depth infinity) ---
$r = wapi('POST', '/api/fs/mkdir', ['path' => '/dav/backup']);
wcheck(($r['json']['code'] ?? 0) === 200, 'mkdir /dav/backup', $r['json'] ?? $r['body']);
$copyBefore = wdoneCount('copy');
$r = wapi('POST', '/api/fs/copy', ['src_dir' => '/dav', 'dst_dir' => '/dav/backup', 'names' => ['docs'], 'overwrite' => false]);
wcheck(($r['json']['code'] ?? 0) === 200 && count($r['json']['data']['tasks'] ?? []) === 1, 'copy directory on WebDav creates a copy task', $r['json'] ?? $r['body']);
$copyDone = wtasks('copy', $copyBefore + 1);
wcheck(($copyDone[count($copyDone) - 1]['state'] ?? '') === 'succeeded', 'WebDav copy task succeeded', $copyDone);
$r = wapi('POST', '/api/fs/list', ['path' => '/dav/backup/docs', 'password' => '', 'refresh' => false, 'page' => 1, 'per_page' => 0]);
$names = array_column($r['json']['data']['content'] ?? [], 'name');
sort($names);
wcheck($names === ['hello.txt', 'nested', 'renamed.txt'], 'copied WebDav directory has same children', $r['json'] ?? $r['body']);

// --- move directory ---
$moveBefore = wdoneCount('move');
$r = wapi('POST', '/api/fs/move', ['src_dir' => '/dav/backup', 'dst_dir' => '/dav', 'names' => ['docs'], 'overwrite' => true]);
wcheck(($r['json']['code'] ?? 0) === 200 && count($r['json']['data']['tasks'] ?? []) === 1, 'move directory on WebDav creates a move task', $r['json'] ?? $r['body']);
$moveDone = wtasks('move', $moveBefore + 1);
wcheck(($moveDone[count($moveDone) - 1]['state'] ?? '') === 'succeeded', 'WebDav move task succeeded', $moveDone);
$r = wapi('POST', '/api/fs/list', ['path' => '/dav/backup', 'password' => '', 'refresh' => false, 'page' => 1, 'per_page' => 0]);
wcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['total'] ?? -1) === 0, 'source directory removed after MOVE', $r['json'] ?? $r['body']);
$r = wapi('POST', '/api/fs/list', ['path' => '/dav/docs', 'password' => '', 'refresh' => false, 'page' => 1, 'per_page' => 0]);
$names = array_column($r['json']['data']['content'] ?? [], 'name');
sort($names);
wcheck($names === ['hello.txt', 'nested', 'renamed.txt'], 'destination /dav/docs exists after MOVE', $names);

// --- cross-driver copy: WebDav -> Local (download with auth headers, upload to local driver) ---
$localOk = false;
$r = wapi('POST', '/api/fs/list', ['path' => '/local', 'password' => '', 'refresh' => false, 'page' => 1, 'per_page' => 0]);
if (($r['json']['code'] ?? 0) === 200) {
    $localOk = true;
}
if ($localOk) {
    // Write a uniquely named WebDav file, then copy it to the Local storage and check it on disk.
    wreq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/dav/docs/cross.txt'), 'Overwrite' => 'true'], 'cross driver payload');
    $r = wapi('POST', '/api/fs/copy', ['src_dir' => '/dav/docs', 'dst_dir' => '/local', 'names' => ['cross.txt'], 'overwrite' => true]);
    $copyDone2 = wtasks('copy', $copyBefore + 2);
    wcheck(($r['json']['code'] ?? 0) === 200 && ($copyDone2[count($copyDone2) - 1]['state'] ?? '') === 'succeeded' && @file_get_contents($fixture . '/cross.txt') === 'cross driver payload', 'cross-driver copy WebDav -> Local materialises via temp file', ['resp' => $r['json'] ?? $r['body'], 'done' => $copyDone2]);
    @unlink($fixture . '/cross.txt');
} else {
    echo "  SKIP  cross-driver copy (no /local storage on target server)\n";
}

// --- remove ---
$r = wapi('POST', '/api/fs/remove', ['dir' => '/dav', 'names' => ['docs', 'backup']]);
wcheck(($r['json']['code'] ?? 0) === 200, 'remove WebDav directories (DELETE)', $r['json'] ?? $r['body']);
$r = wapi('POST', '/api/fs/list', ['path' => '/dav', 'password' => '', 'refresh' => false, 'page' => 1, 'per_page' => 0]);
wcheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['total'] ?? -1) === 0, 'WebDav root empty after delete', $r['json'] ?? $r['body']);
$r = wapi('POST', '/api/fs/get', ['path' => '/dav/docs', 'password' => '']);
wcheck(($r['json']['code'] ?? 0) === 500, 'fs/get deleted WebDav dir -> 500 object not found', $r['json'] ?? $r['body']);

// --- wrong credentials -> storage is created (init doesn't call server) but listing fails ---
$badAddition = json_encode(['vendor' => 'other', 'address' => $davUrl, 'username' => 'davuser', 'password' => 'WRONG', 'root_folder_path' => '/']);
$r = wapi('POST', '/api/admin/storage/create', ['mount_path' => '/davbad', 'order' => 1, 'driver' => 'WebDav', 'addition' => $badAddition, 'disabled' => false]);
$badId = (int) ($r['json']['data']['id'] ?? 0);
wcheck(($r['json']['code'] ?? 0) === 200 && $badId > 0, 'create WebDav storage with wrong credentials (init is lazy)', $r['json'] ?? $r['body']);
$r = wapi('POST', '/api/fs/list', ['path' => '/davbad', 'password' => '', 'refresh' => false, 'page' => 1, 'per_page' => 0]);
wcheck(($r['json']['code'] ?? 0) === 500 && str_contains((string) ($r['json']['message'] ?? ''), '401'), 'listing with wrong WebDav credentials fails with 401 message', $r['json'] ?? $r['body']);

// --- cleanup storage entries ---
wapi('POST', '/api/admin/storage/delete?id=' . $davId);
if ($badId > 0) {
    wapi('POST', '/api/admin/storage/delete?id=' . $badId);
}
echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
