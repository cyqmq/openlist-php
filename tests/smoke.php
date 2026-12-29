<?php

declare(strict_types=1);

/**
 * End-to-end smoke test for the OpenList PHP port.
 *
 * Usage:
 *   php tests/smoke.php [base_url] [admin_password] [fixture_dir]
 *
 * Defaults: http://127.0.0.1:5245 admin123 <temp>/openlist-php-fixture
 * The target instance must have been started from a fresh data directory.
 */

require __DIR__ . '/../src/autoload.php';

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$fixture = $argv[3] ?? (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-fixture');

$passed = 0;
$failed = 0;

function check(bool $cond, string $label, mixed $debug = null): void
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

/**
 * @return array{status:int, headers:array<string,string>, body:string, json:mixed}
 */
function req(string $method, string $url, mixed $json = null, array $headers = [], ?string $rawBody = null): array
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
        if ($method === 'POST') {
            // keep POST even with empty body
        }
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_NOBODY => $method === 'HEAD',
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
        throw new RuntimeException("curl failed for $method $url: $err");
    }
    return ['status' => $status, 'headers' => $respHeaders, 'body' => (string) $body, 'json' => json_decode((string) $body, true)];
}

function api(string $method, string $path, mixed $json = null, array $headers = [], ?string $rawBody = null): array
{
    global $base, $token;
    if ($token !== '') {
        $headers['Authorization'] = $token;
    }
    return req($method, $base . $path, $json, $headers, $rawBody);
}

function staticHash(string $password): string
{
    return hash('sha256', $password . '-https://github.com/alist-org/alist');
}

/**
 * Poll /api/task/{type}/undone|done until no undone tasks remain and at least
 * $expected done tasks exist. Returns the done list (oldest first).
 */
function waitTasks(string $type, int $expected = 1, float $timeout = 20.0): array
{
    $deadline = microtime(true) + $timeout;
    do {
        $undone = api('GET', '/api/task/' . $type . '/undone');
        $done = api('GET', '/api/task/' . $type . '/done');
        $u = $undone['json']['data'] ?? null;
        $d = $done['json']['data'] ?? null;
        if (is_array($u) && is_array($d) && $u === [] && count($d) >= $expected) {
            return $d;
        }
        usleep(150000);
    } while (microtime(true) < $deadline);
    $undone = api('GET', '/api/task/' . $type . '/undone');
    $done = api('GET', '/api/task/' . $type . '/done');
    echo '  (waitTasks timeout: undone=' . json_encode($undone['json']['data'] ?? null) . ' done=' . json_encode($done['json']['data'] ?? null) . ")\n";
    return $done['json']['data'] ?? [];
}

// ---------------------------------------------------------------------------
// Fixture
// ---------------------------------------------------------------------------
$rrmdir = static function (string $dir) use (&$rrmdir): void {
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $full = $dir . '/' . $entry;
        is_dir($full) && !is_link($full) ? $rrmdir($full) : @unlink($full);
    }
    @rmdir($dir);
};
$rrmdir($fixture);
mkdir($fixture, 0777, true);
mkdir($fixture . '/subdir', 0777, true);
file_put_contents($fixture . '/hello.txt', "hello world\nthis is a smoke test\n");
file_put_contents($fixture . '/图片 测试.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAFgwJ/lK3Q6wAAAABJRU5ErkJggg=='));
file_put_contents($fixture . '/movie.mp4', str_repeat('0', 2048));
file_put_contents($fixture . '/sound.mp3', str_repeat('1', 1024));
file_put_contents($fixture . '/subdir/child.txt', "child\n");
file_put_contents($fixture . '/subdir/nested.txt', "nested\n");

echo "== Basic public endpoints ==\n";
$r = req('GET', $base . '/ping');
check($r['status'] === 200 && $r['body'] === 'pong', 'GET /ping returns pong', $r['body']);

$r = req('GET', $base . '/api/public/init_status');
check(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['initialized'] ?? null) === true, 'GET /api/public/init_status initialized=true', $r['body']);

$r = req('GET', $base . '/api/public/settings');
$pub = $r['json']['data'] ?? [];
check(($r['json']['code'] ?? 0) === 200 && ($pub['site_title'] ?? '') !== '' && !isset($pub['token']), 'GET /api/public/settings is public and hides token', $r['body']);

$r = req('GET', $base . '/api/me');
check(($r['json']['code'] ?? 0) === 401, 'GET /api/me without token -> 401 guest disabled', $r['body']);

$r = req('POST', $base . '/api/auth/login', ['username' => 'admin', 'password' => 'wrong-password']);
check(($r['json']['code'] ?? 0) === 401, 'POST /api/auth/login wrong password -> 401', $r['body']);

echo "== Auth ==\n";
$token = '';
$r = req('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => staticHash($adminPassword)]);
check(($r['json']['code'] ?? 0) === 200 && !empty($r['json']['data']['token']), 'POST /api/auth/login/hash returns token', $r['body']);
$token = (string) ($r['json']['data']['token'] ?? '');

$r = api('GET', '/api/me', null, ['Authorization' => $token]);
$me = $r['json']['data'] ?? [];
check(($r['json']['code'] ?? 0) === 200 && ($me['username'] ?? '') === 'admin' && ($me['role'] ?? 0) === 2 && ($me['otp'] ?? null) === false && !isset($me['pwd_hash']) && !isset($me['salt']), 'GET /api/me returns UserResp (no private fields, otp=false)', $r['body']);

$r = api('GET', '/api/admin/user/list?page=1&per_page=0');
check(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['total'] ?? 0) >= 2, 'GET /api/admin/user/list lists admin + guest', $r['body']);

echo "== Drivers ==\n";
$r = api('GET', '/api/admin/driver/names');
$names = $r['json']['data'] ?? [];
check(in_array('Local', $names, true) && in_array('Alias', $names, true) && in_array('WebDav', $names, true), 'driver/names contains Local, Alias, WebDav', $r['body']);
$r = api('GET', '/api/admin/driver/list');
$localInfo = $r['json']['data']['Local'] ?? null;
check(is_array($localInfo) && !empty($localInfo['common']) && !empty($localInfo['additional']) && ($localInfo['config']['only_proxy'] ?? false) === true, 'driver/list has Local info with common/additional/config', $r['json']['data'] ?? $r['body']);
$addNames = array_column($localInfo['additional'] ?? [], 'name');
check(in_array('root_folder_path', $addNames, true) && in_array('show_hidden', $addNames, true), 'Local additional fields include root_folder_path & show_hidden', $addNames);

echo "== Storage management ==\n";
// Clean up storages from previous runs (fresh DB is recommended, but be forgiving).
$r = api('GET', '/api/admin/storage/list?page=1&per_page=0');
foreach ($r['json']['data']['content'] ?? [] as $s) {
    if (in_array($s['mount_path'], ['/local', '/alias', '/aliasone'], true)) {
        api('POST', '/api/admin/storage/delete?id=' . $s['id']);
    }
}
$localAddition = json_encode(['root_folder_path' => $fixture, 'show_hidden' => true, 'mkdir_perm' => '777']);
$r = api('POST', '/api/admin/storage/create', [
    'mount_path' => '/local', 'order' => 0, 'driver' => 'Local', 'cache_expiration' => 30,
    'status' => '', 'addition' => $localAddition, 'remark' => 'smoke', 'disabled' => false,
    'disable_index' => false, 'enable_sign' => false, 'webdav_policy' => 'native_proxy',
    'web_proxy' => false, 'down_proxy_url' => '', 'disable_proxy_sign' => false,
]);
$localId = (int) ($r['json']['data']['id'] ?? 0);
check(($r['json']['code'] ?? 0) === 200 && $localId > 0, 'POST /api/admin/storage/create creates Local storage', $r['json'] ?? $r['body']);

// Duplicate mount path must fail
$rDup = api('POST', '/api/admin/storage/create', ['mount_path' => '/local', 'driver' => 'Local', 'addition' => $localAddition]);
check(($rDup['json']['code'] ?? 0) === 500, 'duplicate mount_path rejected', $rDup['json'] ?? $rDup['body']);

$r = api('GET', '/api/admin/storage/get?id=' . $localId);
$st = $r['json']['data'] ?? [];
check(($r['json']['code'] ?? 0) === 200 && ($st['mount_path'] ?? '') === '/local' && ($st['driver'] ?? '') === 'Local' && isset($st['modified']), 'GET /api/admin/storage/get returns storage', $r['json'] ?? $r['body']);

// Bad driver must fail but still create with error id (upstream behaviour)
$rBad = api('POST', '/api/admin/storage/create', ['mount_path' => '/bad', 'driver' => 'NoSuchDriver', 'addition' => '{}']);
check(($rBad['json']['code'] ?? 0) === 500, 'create with unknown driver -> 500', $rBad['json'] ?? $rBad['body']);

echo "== Listing & metadata ==\n";
$list = static function (string $path, array $extra = []): array {
    return api('POST', '/api/fs/list', array_merge(['path' => $path, 'password' => '', 'refresh' => false, 'page' => 1, 'per_page' => 0], $extra));
};
$r = $list('/');
$rootItems = $r['json']['data']['content'] ?? [];
$byName = [];
foreach ($rootItems as $it) {
    $byName[$it['name']] = $it;
}
check(($r['json']['code'] ?? 0) === 200 && isset($byName['local']) && $byName['local']['is_dir'] === true && $byName['local']['type'] === 1, 'fs/list / contains virtual mount directory "local"', $r['json'] ?? $r['body']);

$r = $list('/local');
$data = $r['json']['data'] ?? [];
$items = [];
foreach ($data['content'] ?? [] as $it) {
    $items[$it['name']] = $it;
}
check(($r['json']['code'] ?? 0) === 200 && $data['total'] === 5 && isset($items['hello.txt'], $items['subdir'], $items['图片 测试.png'], $items['movie.mp4'], $items['sound.mp3']), 'fs/list /local lists fixture entries', $r['json'] ?? $r['body']);
check(($items['hello.txt']['type'] ?? -1) === 4 && ($items['图片 测试.png']['type'] ?? -1) === 5 && ($items['movie.mp4']['type'] ?? -1) === 2 && ($items['sound.mp3']['type'] ?? -1) === 3 && ($items['subdir']['type'] ?? -1) === 1, 'file type classification (txt/mp4/mp3/png/dir)', $items);
check(($items['hello.txt']['sign'] ?? '') !== '' && ($items['subdir']['sign'] ?? 'x') === '', 'files carry sign, directories have empty sign', $items['hello.txt'] ?? null);
check(($data['provider'] ?? '') === 'Local' && ($data['write'] ?? null) === true && ($data['readme'] ?? 'x') === '' && ($data['header'] ?? 'x') === '', 'fs/list response fields (provider=Local, write=true, readme/header)', $data);

$xss = '';
$r = $list('/local', ['page' => 1, 'per_page' => 2]);
check(($r['json']['data']['total'] ?? 0) === 5 && count($r['json']['data']['content'] ?? []) === 2, 'fs/list pagination page=1 per_page=2', $r['json']['data'] ?? $r['body']);
$r = $list('/local', ['page' => 3, 'per_page' => 2]);
check(count($r['json']['data']['content'] ?? []) === 1, 'fs/list pagination page=3 per_page=2 returns 1 item', $r['json']['data'] ?? $r['body']);
$r = $list('/../etc');
check(($r['json']['code'] ?? 0) === 403, 'fs/list rejects relative path with ".."', $r['json'] ?? $r['body']);
$r = $list('/does-not-exist');
check(($r['json']['code'] ?? 0) === 500, 'fs/list unknown path -> 500', $r['json'] ?? $r['body']);

$r = api('POST', '/api/fs/get', ['path' => '/local/hello.txt', 'password' => '']);
$g = $r['json']['data'] ?? [];
check(($r['json']['code'] ?? 0) === 200 && ($g['name'] ?? '') === 'hello.txt' && ($g['size'] ?? 0) === filesize($fixture . '/hello.txt') && ($g['is_dir'] ?? null) === false && ($g['type'] ?? 0) === 4, 'fs/get returns file object', $r['json'] ?? $r['body']);
$rawUrl = (string) ($g['raw_url'] ?? '');
check(str_contains($rawUrl, '/p/local/hello.txt?sign=') && ($g['provider'] ?? '') === 'Local' && ($g['related'] ?? null) === [], 'fs/get raw_url points to signed /p URL', $g);
check(($g['hash_info'] ?? null) === [] && ($g['hashinfo'] ?? 'x') === '', 'fs/get hash_info encodes as JSON object, hashinfo empty string', $r['body']);

$rDir = api('POST', '/api/fs/get', ['path' => '/local/subdir', 'password' => '']);
check(($rDir['json']['code'] ?? 0) === 200 && ($rDir['json']['data']['is_dir'] ?? null) === true && ($rDir['json']['data']['raw_url'] ?? 'x') === '', 'fs/get on directory works, no raw_url', $rDir['json'] ?? $rDir['body']);

echo "== Download, signature & Range ==\n";
$r = req('GET', $rawUrl);
check($r['status'] === 200 && $r['body'] === file_get_contents($fixture . '/hello.txt') && str_contains($r['headers']['accept-ranges'] ?? '', 'bytes'), 'signed /p download streams file content', ['status' => $r['status'], 'body' => $r['body']]);
check(str_contains($r['headers']['content-type'] ?? '', 'text/plain'), 'download Content-Type text/plain', $r['headers']);

$r = req('GET', $rawUrl, null, ['Range: bytes=0-4']);
check($r['status'] === 206 && $r['body'] === 'hello' && ($r['headers']['content-range'] ?? '') === 'bytes 0-4/' . filesize($fixture . '/hello.txt'), 'Range request returns 206 partial content', ['status' => $r['status'], 'headers' => $r['headers'], 'body' => $r['body']]);

$r = req('GET', $rawUrl, null, ['Range: bytes=-6']);
check($r['status'] === 206 && $r['body'] === "st\n" || $r['status'] === 206 && strlen($r['body']) === 6, 'suffix Range request returns last 6 bytes', ['status' => $r['status'], 'body' => $r['body']]);

$r = req('HEAD', $rawUrl);
check($r['status'] === 200 && $r['body'] === '' && (int) ($r['headers']['content-length'] ?? 0) === filesize($fixture . '/hello.txt'), 'HEAD request returns headers only', ['status' => $r['status'], 'headers' => $r['headers']]);

$pUrl = $base . '/p/local/hello.txt';
$r = req('GET', $pUrl);
check($r['status'] === 401 && str_contains($r['body'], 'expire missing'), 'unsigned /p download -> 401 html page', ['status' => $r['status'], 'body' => substr($r['body'], 0, 200)]);

$r = req('GET', $pUrl . '?sign=bad:0');
check($r['status'] === 401 && str_contains($r['body'], 'sign invalid'), 'bad signature -> 401 sign invalid', ['status' => $r['status'], 'body' => substr($r['body'], 0, 200)]);

// /d on Local (must proxy) should behave like /p
$dUrl = str_replace('/p/local/hello.txt', '/d/local/hello.txt', $rawUrl);
$r = req('GET', $dUrl);
check($r['status'] === 200 && $r['body'] === file_get_contents($fixture . '/hello.txt'), '/d signed download proxies Local storage', ['status' => $r['status'], 'body' => $r['body']]);

echo "== Upload (PUT raw + multipart) ==\n";
$putUrl = $base . '/api/fs/put';
$r = req('PUT', $putUrl, null, [
    'Authorization' => $token, 'File-Path' => rawurlencode('/local/upload.txt'), 'Overwrite' => 'true',
    'Last-Modified' => (string) (time() * 1000), 'Content-Type' => 'text/plain',
], 'uploaded content 123');
check(($r['json']['code'] ?? 0) === 200 && @file_get_contents($fixture . '/upload.txt') === 'uploaded content 123', 'PUT /api/fs/put writes raw upload', $r['json'] ?? $r['body']);

$r = req('PUT', $putUrl, null, ['Authorization' => $token, 'File-Path' => rawurlencode('/local/upload.txt'), 'Overwrite' => 'false'], 'x');
check(($r['json']['code'] ?? 0) === 403 && ($r['json']['message'] ?? '') === 'file exists', 'PUT overwrite=false rejects existing file', $r['json'] ?? $r['body']);

// multipart via PUT (Frontend uses axios.put('/fs/form', FormData))
$boundary = '----OpenListPhpTest' . bin2hex(random_bytes(4));
$fileContent = "multipart upload \x00\x01 binary \xe4\xb8\xad\xe6\x96\x87\n" . str_repeat('A', 70000);
$mp = "--$boundary\r\nContent-Disposition: form-data; name=\"file\"; filename=\"whatever.bin\"\r\nContent-Type: application/octet-stream\r\n\r\n" . $fileContent . "\r\n--$boundary--\r\n";
$r = req('PUT', $base . '/api/fs/form', null, [
    'Authorization' => $token, 'File-Path' => rawurlencode('/local/新文件.txt'), 'Overwrite' => 'true',
    'Last-Modified' => (string) (time() * 1000), 'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
], $mp);
$onDisk = $fixture . '/新文件.txt';
check(($r['json']['code'] ?? 0) === 200 && is_file($onDisk) && file_get_contents($onDisk) === $fileContent, 'PUT /api/fs/form parses multipart and stores file byte-exact', $r['json'] ?? $r['body']);

$r = api('POST', '/api/fs/mkdir', ['path' => '/local/newdir']);
check(($r['json']['code'] ?? 0) === 200 && is_dir($fixture . '/newdir'), 'POST /api/fs/mkdir creates directory', $r['json'] ?? $r['body']);
$r = api('POST', '/api/fs/mkdir', ['path' => '/local/../escape']);
check(($r['json']['code'] ?? 0) === 403, 'fs/mkdir rejects relative path', $r['json'] ?? $r['body']);

echo "== Rename, copy, move, remove ==\n";
$r = api('POST', '/api/fs/rename', ['path' => '/local/upload.txt', 'name' => 'renamed.txt', 'overwrite' => false]);
check(($r['json']['code'] ?? 0) === 200 && !file_exists($fixture . '/upload.txt') && file_get_contents($fixture . '/renamed.txt') === 'uploaded content 123', 'fs/rename renames file', $r['json'] ?? $r['body']);
$r = api('POST', '/api/fs/rename', ['path' => '/local/rename-to-existing', 'name' => 'x', 'overwrite' => false]);
check(($r['json']['code'] ?? 0) === 500, 'fs/rename missing source -> 500', $r['json'] ?? $r['body']);

$r = api('POST', '/api/fs/copy', ['src_dir' => '/local', 'dst_dir' => '/local/newdir', 'names' => ['renamed.txt', 'subdir'], 'overwrite' => false, 'skip_existing' => false, 'merge' => false]);
$copyTasks = $r['json']['data']['tasks'] ?? [];
check(($r['json']['code'] ?? 0) === 200 && count($copyTasks) === 2 && str_contains((string) ($r['json']['data']['message'] ?? ''), 'Successfully created 2 copy task(s)'), 'fs/copy creates background copy tasks', $r['json'] ?? $r['body']);
$copyDone = waitTasks('copy', 2);
$lastTwo = array_slice($copyDone, -2);
check(count($lastTwo) === 2 && array_column($lastTwo, 'state') === ['succeeded', 'succeeded'] && file_get_contents($fixture . '/newdir/renamed.txt') === 'uploaded content 123' && is_file($fixture . '/newdir/subdir/child.txt'), 'copy task worker completes and copies file + directory', $copyDone);
$tidCopy = (string) ($copyTasks[0]['id'] ?? '');
$r = api('POST', '/api/task/copy/info?tid=' . rawurlencode($tidCopy));
$info = $r['json']['data'] ?? [];
check(($r['json']['code'] ?? 0) === 200 && ($info['id'] ?? '') === $tidCopy && ($info['state'] ?? '') === 'succeeded' && ($info['creator'] ?? '') === 'admin' && ($info['creator_role'] ?? -1) === 2 && $info['start_time'] !== null && $info['end_time'] !== null && ($info['progress'] ?? 0) == 100, 'GET/POST /api/task/copy/info returns TaskInfo', $r['json'] ?? $r['body']);
$r = api('GET', '/api/task/nope/undone');
check(($r['json']['code'] ?? 0) === 404, 'unknown task type -> 404', $r['json'] ?? $r['body']);

$r = api('POST', '/api/fs/copy', ['src_dir' => '/local', 'dst_dir' => '/local/newdir', 'names' => ['renamed.txt'], 'overwrite' => false, 'skip_existing' => false, 'merge' => false]);
check(($r['json']['code'] ?? 0) === 403 && str_contains((string) ($r['json']['message'] ?? ''), 'exists'), 'fs/copy without overwrite refuses existing destination', $r['json'] ?? $r['body']);

$r = api('POST', '/api/fs/copy', ['src_dir' => '/local', 'dst_dir' => '/local/newdir', 'names' => ['renamed.txt'], 'overwrite' => false, 'skip_existing' => true]);
check(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['tasks'] ?? null) === null, 'fs/copy skip_existing skips silently (no task created)', $r['json'] ?? $r['body']);

$r = api('POST', '/api/fs/move', ['src_dir' => '/local', 'dst_dir' => '/local/newdir', 'names' => ['renamed.txt'], 'overwrite' => true]);
$moveTasks = $r['json']['data']['tasks'] ?? [];
check(($r['json']['code'] ?? 0) === 200 && count($moveTasks) === 1 && str_contains((string) ($r['json']['data']['message'] ?? ''), 'Successfully created 1 move task(s)'), 'fs/move creates background move task', $r['json'] ?? $r['body']);
$moveDone = waitTasks('move', 1);
$lastMove = $moveDone[count($moveDone) - 1] ?? [];
check(($lastMove['state'] ?? '') === 'succeeded' && !file_exists($fixture . '/renamed.txt') && file_get_contents($fixture . '/newdir/renamed.txt') === 'uploaded content 123', 'move task worker completes and moves file with overwrite', $moveDone);

// Task delete + clear_done
$r = api('POST', '/api/task/copy/delete?tid=' . rawurlencode($tidCopy));
check(($r['json']['code'] ?? 0) === 200, 'POST /api/task/copy/delete removes a done task', $r['json'] ?? $r['body']);
$r = api('GET', '/api/task/copy/done');
$remainingIds = array_column($r['json']['data'] ?? [], 'id');
check(!in_array($tidCopy, $remainingIds, true), 'deleted task is gone from done list', $remainingIds);
$r = api('POST', '/api/task/copy/clear_succeeded');
check(($r['json']['code'] ?? 0) === 200, 'POST /api/task/copy/clear_succeeded', $r['json'] ?? $r['body']);
$r = api('GET', '/api/task/copy/done');
check(($r['json']['data'] ?? null) === [], 'done list empty after clear_succeeded', $r['json'] ?? $r['body']);
$r = api('POST', '/api/task/move/cancel_some', null, [], json_encode([$moveDone[0]['id'] ?? 'missing', 'nonexistent-id']));
check(($r['json']['code'] ?? 0) === 200 && is_array($r['json']['data'] ?? null), 'POST cancel_some handles batch and reports per-id errors', $r['json'] ?? $r['body']);

// As-Task upload goes through the task worker
$r = req('PUT', $base . '/api/fs/put', null, [
    'Authorization' => $token, 'File-Path' => rawurlencode('/local/task_upload.txt'), 'Overwrite' => 'true', 'As-Task' => 'true',
], 'uploaded through task worker');
$taskUpload = $r['json']['data']['task'] ?? [];
check(($r['json']['code'] ?? 0) === 200 && ($taskUpload['id'] ?? '') !== '' && in_array($taskUpload['state'] ?? '', ['pending', 'running', 'succeeded'], true), 'PUT with As-Task=true returns a task object', $r['json'] ?? $r['body']);
$uploadDone = waitTasks('upload', 1);
$lastUpload = $uploadDone[count($uploadDone) - 1] ?? [];
check(($lastUpload['state'] ?? '') === 'succeeded' && @file_get_contents($fixture . '/task_upload.txt') === 'uploaded through task worker', 'upload task worker writes file', $uploadDone);
$r = api('POST', '/api/fs/remove', ['dir' => '/local', 'names' => ['task_upload.txt']]);
check(($r['json']['code'] ?? 0) === 200, 'cleanup task upload file', $r['json'] ?? $r['body']);

$r = api('POST', '/api/fs/move', ['src_dir' => '/local', 'dst_dir' => '/local/newdir', 'names' => ['../escape'], 'overwrite' => true]);
check(($r['json']['code'] ?? 0) === 403, 'fs/move rejects relative paths in names', $r['json'] ?? $r['body']);

$r = api('POST', '/api/fs/remove', ['dir' => '/local', 'names' => ['newdir']]);
check(($r['json']['code'] ?? 0) === 200 && !file_exists($fixture . '/newdir'), 'fs/remove removes directory recursively', $r['json'] ?? $r['body']);

echo "== Batch rename, regex rename, recursive move, remove empty dir ==\n";
$batchDir = $fixture . '/batch';
@mkdir($batchDir, 0777, true);
file_put_contents($batchDir . '/a.txt', 'a');
file_put_contents($batchDir . '/b.txt', 'b');
file_put_contents($batchDir . '/img1.png', '1');
file_put_contents($batchDir . '/img2.png', '2');
file_put_contents($batchDir . '/note.md', 'n');
$r = api('POST', '/api/fs/batch_rename', ['src_dir' => '/local/batch', 'rename_objects' => [['src_name' => 'a.txt', 'new_name' => 'a2.txt'], ['src_name' => 'b.txt', 'new_name' => 'b2.txt']]]);
check(($r['json']['code'] ?? 0) === 200 && is_file($batchDir . '/a2.txt') && is_file($batchDir . '/b2.txt') && !file_exists($batchDir . '/a.txt'), 'fs/batch_rename renames multiple entries', $r['json'] ?? $r['body']);
$r = api('POST', '/api/fs/batch_rename', ['src_dir' => '/local/batch', 'rename_objects' => [['src_name' => '../x', 'new_name' => 'y']]]);
check(($r['json']['code'] ?? 0) === 403, 'fs/batch_rename rejects relative names', $r['json'] ?? $r['body']);
$r = api('POST', '/api/fs/regex_rename', ['src_dir' => '/local/batch', 'src_name_regex' => '^img(\\d+)\\.png$', 'new_name_regex' => 'pic$1.jpg']);
check(($r['json']['code'] ?? 0) === 200 && is_file($batchDir . '/pic1.jpg') && is_file($batchDir . '/pic2.jpg') && !file_exists($batchDir . '/img1.png') && is_file($batchDir . '/note.md'), 'fs/regex_rename renames matching files with capture groups', $r['json'] ?? $r['body']);
$r = api('POST', '/api/fs/regex_rename', ['src_dir' => '/local/batch', 'src_name_regex' => '([invalid', 'new_name_regex' => 'x']);
check(($r['json']['code'] ?? 0) === 500, 'fs/regex_rename invalid pattern -> 500', $r['json'] ?? $r['body']);

@mkdir($fixture . '/rm_src/sub', 0777, true);
@mkdir($fixture . '/rm_dst', 0777, true);
file_put_contents($fixture . '/rm_src/f1.txt', 'new1');
file_put_contents($fixture . '/rm_src/sub/f2.txt', 'new2');
file_put_contents($fixture . '/rm_dst/f1.txt', 'old');
$r = api('POST', '/api/fs/recursive_move', ['src_dir' => '/local/rm_src', 'dst_dir' => '/local/rm_dst', 'conflict_policy' => 'cancel']);
check(($r['json']['code'] ?? 0) === 403 && str_contains((string) ($r['json']['message'] ?? ''), 'file [f1.txt] exists') && file_exists($fixture . '/rm_src/f1.txt') && file_exists($fixture . '/rm_src/sub/f2.txt'), 'fs/recursive_move cancel policy aborts on conflict', $r['json'] ?? $r['body']);
$r = api('POST', '/api/fs/recursive_move', ['src_dir' => '/local/rm_src', 'dst_dir' => '/local/rm_dst', 'conflict_policy' => 'skip']);
check(($r['json']['code'] ?? 0) === 200 && ($r['json']['message'] ?? '') === 'Successfully moved 1 file' && file_get_contents($fixture . '/rm_dst/f1.txt') === 'old' && file_get_contents($fixture . '/rm_dst/f2.txt') === 'new2' && file_exists($fixture . '/rm_src/f1.txt') && !file_exists($fixture . '/rm_src/sub/f2.txt'), 'fs/recursive_move skip policy skips existing flattened name and moves the rest', $r['json'] ?? $r['body']);
file_put_contents($fixture . '/rm_src/f1.txt', 'newer');
$r = api('POST', '/api/fs/recursive_move', ['src_dir' => '/local/rm_src', 'dst_dir' => '/local/rm_dst', 'conflict_policy' => 'overwrite']);
check(($r['json']['code'] ?? 0) === 200 && file_get_contents($fixture . '/rm_dst/f1.txt') === 'newer' && !file_exists($fixture . '/rm_src/f1.txt'), 'fs/recursive_move overwrite policy replaces existing file', $r['json'] ?? $r['body']);

@mkdir($fixture . '/empties/e1/e2', 0777, true);
@mkdir($fixture . '/empties/e3', 0777, true);
@mkdir($fixture . '/empties/keep', 0777, true);
file_put_contents($fixture . '/empties/keep/f.txt', 'keep');
$r = api('POST', '/api/fs/remove_empty_directory', ['src_dir' => '/local/empties']);
check(($r['json']['code'] ?? 0) === 200 && !file_exists($fixture . '/empties/e1') && !file_exists($fixture . '/empties/e2') && !file_exists($fixture . '/empties/e3') && is_file($fixture . '/empties/keep/f.txt'), 'fs/remove_empty_directory removes nested empty dirs, keeps non-empty ones', $r['json'] ?? $r['body']);
// Removing a storage mount point must never delete the underlying storage root.
$r = api('POST', '/api/fs/remove', ['dir' => '/', 'names' => ['local']]);
check(($r['json']['code'] ?? 0) === 500 && is_dir($fixture) && is_file($fixture . '/hello.txt'), 'fs/remove refuses to delete a storage mount point', $r['json'] ?? $r['body']);

echo "== dirs, search, link ==\n";
$r = api('POST', '/api/fs/dirs', ['path' => '/local', 'password' => '', 'force_root' => false]);
$dirNames = array_column($r['json']['data'] ?? [], 'name');
check(($r['json']['code'] ?? 0) === 200 && in_array('subdir', $dirNames, true) && !in_array('hello.txt', $dirNames, true) && isset($r['json']['data'][0]['modified']), 'fs/dirs lists only directories with modified time', $r['json'] ?? $r['body']);

$r = api('POST', '/api/fs/search', ['parent' => '/local', 'keywords' => 'hello', 'scope' => 0, 'page' => 1, 'per_page' => 10, 'password' => '']);
$found = $r['json']['data']['content'] ?? [];
check(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['total'] ?? 0) === 1 && ($found[0]['name'] ?? '') === 'hello.txt' && ($found[0]['parent'] ?? '') === '/local' && ($found[0]['type'] ?? 0) === 4, 'fs/search finds hello.txt', $r['json'] ?? $r['body']);
$r = api('POST', '/api/fs/search', ['parent' => '/local', 'keywords' => 'txt', 'scope' => 1, 'page' => 1, 'per_page' => 10, 'password' => '']);
check(($r['json']['data']['total'] ?? -1) === 0, 'fs/search scope=1 (dirs) excludes files', $r['json']['data'] ?? $r['body']);
$r = api('POST', '/api/fs/search', ['parent' => '/local', 'keywords' => 'nested', 'scope' => 2, 'page' => 1, 'per_page' => 10, 'password' => '']);
check(($r['json']['data']['content'][0]['name'] ?? '') === 'nested.txt' && ($r['json']['data']['content'][0]['parent'] ?? '') === '/local/subdir', 'fs/search descends into subdirectories', $r['json']['data'] ?? $r['body']);

$r = api('POST', '/api/fs/link', ['path' => '/local/hello.txt']);
check(($r['json']['code'] ?? 0) === 200 && str_contains((string) ($r['json']['data']['url'] ?? ''), '/p/local/hello.txt?d&sign='), 'fs/link (admin) returns signed proxy URL', $r['json'] ?? $r['body']);
$linkUrl = (string) ($r['json']['data']['url'] ?? '');
$r = req('GET', $linkUrl);
check($r['status'] === 200 && $r['body'] === file_get_contents($fixture . '/hello.txt'), 'fs/link URL downloads file', ['status' => $r['status'], 'body' => $r['body']]);

echo "== Alias driver ==\n";
$aliasAddition = json_encode(['paths' => "docs:/local/subdir\nroot:/local"]);
$r = api('POST', '/api/admin/storage/create', ['mount_path' => '/alias', 'order' => 1, 'driver' => 'Alias', 'addition' => $aliasAddition, 'disabled' => false]);
$aliasId = (int) ($r['json']['data']['id'] ?? 0);
check(($r['json']['code'] ?? 0) === 200 && $aliasId > 0, 'create Alias storage pointing at Local', $r['json'] ?? $r['body']);
$r = $list('/alias');
$aliasItems = array_column($r['json']['data']['content'] ?? [], 'name');
check(($r['json']['code'] ?? 0) === 200 && in_array('docs', $aliasItems, true) && in_array('root', $aliasItems, true), 'Alias multi-key root lists virtual keys (docs, root)', $r['json'] ?? $r['body']);
$r = $list('/alias/docs');
$docItems = array_column($r['json']['data']['content'] ?? [], 'name');
check(($r['json']['code'] ?? 0) === 200 && in_array('child.txt', $docItems, true) && in_array('nested.txt', $docItems, true), 'Alias /alias/docs lists underlying /local/subdir', $r['json'] ?? $r['body']);
$r = api('POST', '/api/fs/get', ['path' => '/alias/docs/child.txt', 'password' => '']);
$aliasRaw = (string) ($r['json']['data']['raw_url'] ?? '');
check(($r['json']['code'] ?? 0) === 200 && str_contains($aliasRaw, '/p/alias/docs/child.txt?sign='), 'Alias file raw_url is signed proxy URL', $r['json'] ?? $r['body']);
$r = req('GET', $aliasRaw);
check($r['status'] === 200 && $r['body'] === "child\n", 'Alias file downloads through /p', ['status' => $r['status'], 'body' => $r['body']]);

// Single-key alias maps root directly to the target
$singleAddition = json_encode(['paths' => '/local/subdir']);
$r = api('POST', '/api/admin/storage/create', ['mount_path' => '/aliasone', 'order' => 2, 'driver' => 'Alias', 'addition' => $singleAddition, 'disabled' => false]);
$singleId = (int) ($r['json']['data']['id'] ?? 0);
check(($r['json']['code'] ?? 0) === 200 && $singleId > 0, 'create single-key Alias storage', $r['json'] ?? $r['body']);
$r = $list('/aliasone');
$singleItems = array_column($r['json']['data']['content'] ?? [], 'name');
check(in_array('child.txt', $singleItems, true), 'single-key Alias root maps to target directory', $r['json'] ?? $r['body']);

echo "== Locking down write paths for guests ==\n";
// Re-enable guest? default disabled; ensure unauthenticated write fails
$r = req('POST', $base . '/api/fs/mkdir', ['path' => '/local/x']);
check(($r['json']['code'] ?? 0) === 401, 'unauthenticated mkdir -> 401', $r['json'] ?? $r['body']);

echo "== Shares ==\n";
$r = api('POST', '/api/share/create', ['files' => ['/local/hello.txt'], 'pwd' => '', 'expires' => null, 'remark' => 'smoke share']);
$share = $r['json']['data'] ?? [];
$sid = (string) ($share['id'] ?? '');
check(($r['json']['code'] ?? 0) === 200 && $sid !== '' && ($share['files'][0] ?? '') === '/local/hello.txt' && ($share['creator'] ?? '') === 'admin' && ($share['creator_role'] ?? 0) === 2, 'POST /api/share/create creates share', $r['json'] ?? $r['body']);
$r = req('POST', $base . '/api/fs/list', ['path' => '/@s/' . $sid, 'password' => '', 'page' => 1, 'per_page' => 0], ['Authorization' => $token]);
check(($r['json']['code'] ?? 0) === 500 && str_contains((string) ($r['json']['message'] ?? ''), 'failed list sharing'), 'fs/list on a single-file share root matches upstream (not a folder)', $r['json'] ?? $r['body']);
$r = api('POST', '/api/fs/get', ['path' => '/@s/' . $sid, 'password' => '']);
$sg = $r['json']['data'] ?? [];
check(($r['json']['code'] ?? 0) === 200 && ($sg['name'] ?? '') === 'hello.txt' && str_contains((string) ($sg['raw_url'] ?? ''), '/sd/' . $sid), 'fs/get /@s/{sid} returns shared file with /sd raw_url', $r['json'] ?? $r['body']);
$r = req('GET', (string) ($sg['raw_url'] ?? ''));
check($r['status'] === 200 && $r['body'] === file_get_contents($fixture . '/hello.txt'), 'shared file downloads via /sd URL', ['status' => $r['status'], 'headers' => $r['headers'], 'body' => $r['body']]);
$r = api('POST', '/api/share/disable?id=' . $sid);
check(($r['json']['code'] ?? 0) === 200, 'POST /api/share/disable works', $r['json'] ?? $r['body']);
$r = api('POST', '/api/fs/list', ['path' => '/@s/' . $sid, 'password' => '', 'page' => 1, 'per_page' => 0]);
check(($r['json']['code'] ?? 0) === 500 && str_contains((string) ($r['json']['message'] ?? ''), 'no longer valid'), 'disabled share is no longer valid', $r['json'] ?? $r['body']);
$r = api('POST', '/api/share/enable?id=' . $sid);
check(($r['json']['code'] ?? 0) === 200, 'POST /api/share/enable works', $r['json'] ?? $r['body']);
$r = api('GET', '/api/share/list?page=1&per_page=0');
check(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['total'] ?? 0) >= 1, 'GET /api/share/list lists shares', $r['json'] ?? $r['body']);
$r = api('GET', '/api/share/get?id=' . $sid);
check(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['id'] ?? '') === $sid && ($r['json']['data']['files'][0] ?? '') === '/local/hello.txt', 'GET /api/share/get returns share', $r['json'] ?? $r['body']);

// A directory share with a password lists its content through fs/list /@s/{sid}
$r = api('POST', '/api/share/create', ['files' => ['/local/subdir'], 'pwd' => 'code1', 'expires' => null, 'remark' => 'dir share']);
$sid2 = (string) ($r['json']['data']['id'] ?? '');
check(($r['json']['code'] ?? 0) === 200 && $sid2 !== '', 'create password-protected directory share', $r['json'] ?? $r['body']);
$r = api('POST', '/api/fs/list', ['path' => '/@s/' . $sid2, 'password' => '', 'page' => 1, 'per_page' => 0]);
check(($r['json']['code'] ?? 0) === 403 && str_contains((string) ($r['json']['message'] ?? ''), 'wrong share code'), 'share list without password -> 403 wrong share code', $r['json'] ?? $r['body']);
$r = api('POST', '/api/fs/list', ['path' => '/@s/' . $sid2, 'password' => 'code1', 'page' => 1, 'per_page' => 0]);
$shareItems = array_column($r['json']['data']['content'] ?? [], 'name');
check(($r['json']['code'] ?? 0) === 200 && in_array('child.txt', $shareItems, true) && in_array('nested.txt', $shareItems, true) && ($r['json']['data']['write'] ?? null) === false && ($r['json']['data']['provider'] ?? '') === 'unknown', 'fs/list /@s/{sid} lists directory share with password', $r['json'] ?? $r['body']);
$r = api('POST', '/api/fs/get', ['path' => '/@s/' . $sid2 . '/child.txt', 'password' => 'code1']);
check(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['name'] ?? '') === 'child.txt' && str_contains((string) ($r['json']['data']['raw_url'] ?? ''), '/sd/' . $sid2 . '/child.txt?pwd=code1'), 'fs/get /@s/{sid}/file returns file with /sd URL and pwd', $r['json'] ?? $r['body']);
$sdUrl = (string) ($r['json']['data']['raw_url'] ?? '');
$r = req('GET', $sdUrl);
check($r['status'] === 200 && $r['body'] === "child\n", 'directory share file downloads via /sd with pwd', ['status' => $r['status'], 'body' => $r['body']]);
$r = req('GET', str_replace('?pwd=code1', '', $sdUrl));
check($r['status'] === 403, 'share download with wrong/missing code -> 403', ['status' => $r['status'], 'body' => substr($r['body'], 0, 120)]);

// A regular user without "access without password" / "see hides" permissions
$usersResp = api('GET', '/api/admin/user/list?page=1&per_page=0');
foreach ($usersResp['json']['data']['content'] ?? [] as $u) {
    if (($u['username'] ?? '') === 'alice') {
        api('POST', '/api/admin/user/delete?id=' . $u['id']);
    }
}
$r = api('POST', '/api/admin/user/create', ['username' => 'alice', 'password' => 'alice123', 'role' => 0, 'base_path' => '/', 'permission' => 0x40F8, 'disabled' => false]);
check(($r['json']['code'] ?? 0) === 200, 'admin/user/create creates regular user alice', $r['json'] ?? $r['body']);
$r = req('POST', $base . '/api/auth/login/hash', ['username' => 'alice', 'password' => staticHash('alice123')]);
$aliceToken = (string) ($r['json']['data']['token'] ?? '');
check($aliceToken !== '', 'alice can log in', $r['json'] ?? $r['body']);
$adminToken = $token;

echo "== 2FA (TOTP) ==\n";
$token = $aliceToken;
$r = api('GET', '/api/auth/2fa/generate');
$gen = $r['json']['data'] ?? [];
$secret = (string) ($gen['secret'] ?? '');
check(($r['json']['code'] ?? 0) === 200 && strlen($secret) === 32 && str_starts_with((string) ($gen['qr'] ?? ''), 'data:image/svg+xml;base64,'), 'GET /api/auth/2fa/generate returns QR data URL + base32 secret', $r['json'] ?? $r['body']);
$r = api('POST', '/api/auth/2fa/verify', ['code' => '000000', 'secret' => $secret]);
check(($r['json']['code'] ?? 0) === 400 && ($r['json']['message'] ?? '') === 'Invalid 2FA code', 'POST /api/auth/2fa/verify rejects wrong code', $r['json'] ?? $r['body']);
$code = \OpenList\Auth\Totp::code($secret);
$r = api('POST', '/api/auth/2fa/verify', ['code' => $code, 'secret' => $secret]);
check(($r['json']['code'] ?? 0) === 200, 'POST /api/auth/2fa/verify accepts current TOTP and saves secret', $r['json'] ?? $r['body']);
$r = req('POST', $base . '/api/auth/login/hash', ['username' => 'alice', 'password' => staticHash('alice123')]);
check(($r['json']['code'] ?? 0) === 402 && ($r['json']['message'] ?? '') === 'Invalid 2FA code', 'login of 2FA-enabled user without otp_code -> 402', $r['json'] ?? $r['body']);
$r = req('POST', $base . '/api/auth/login/hash', ['username' => 'alice', 'password' => staticHash('alice123'), 'otp_code' => '000000']);
check(($r['json']['code'] ?? 0) === 402, 'login with wrong otp_code -> 402', $r['json'] ?? $r['body']);
$r = req('POST', $base . '/api/auth/login/hash', ['username' => 'alice', 'password' => staticHash('alice123'), 'otp_code' => \OpenList\Auth\Totp::code($secret)]);
$aliceOtpToken = (string) ($r['json']['data']['token'] ?? '');
check(($r['json']['code'] ?? 0) === 200 && $aliceOtpToken !== '', 'login with valid otp_code succeeds', $r['json'] ?? $r['body']);
$token = $adminToken;
$aliceId = 0;
foreach (api('GET', '/api/admin/user/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $u) {
    if (($u['username'] ?? '') === 'alice') {
        $aliceId = (int) $u['id'];
    }
}
$r = api('POST', '/api/admin/user/cancel_2fa?id=' . $aliceId);
check(($r['json']['code'] ?? 0) === 200, 'POST /api/admin/user/cancel_2fa clears alice otp_secret', $r['json'] ?? $r['body']);
$r = req('POST', $base . '/api/auth/login/hash', ['username' => 'alice', 'password' => staticHash('alice123')]);
check(($r['json']['code'] ?? 0) === 200, 'login without otp_code works again after cancel_2fa', $r['json'] ?? $r['body']);
$token = $adminToken;

echo "== Meta & permissions ==\n";
$r = api('POST', '/api/admin/meta/create', ['path' => '/local', 'password' => '', 'p_sub' => false, 'write' => true, 'w_sub' => true, 'hide' => '', 'h_sub' => false, 'readme' => '# Readme', 'r_sub' => true, 'header' => 'header', 'header_sub' => false, 'read_users' => [], 'write_users' => [], 'read_users_sub' => false, 'write_users_sub' => false]);
check(($r['json']['code'] ?? 0) === 200, 'POST /api/admin/meta/create', $r['json'] ?? $r['body']);
$r = api('GET', '/api/admin/meta/list?page=1&per_page=0');
$metaId = 0;
foreach ($r['json']['data']['content'] ?? [] as $m) {
    if (($m['path'] ?? '') === '/local') {
        $metaId = (int) $m['id'];
    }
}
check($metaId > 0 && ($r['json']['data']['total'] ?? 0) === 1, 'GET /api/admin/meta/list returns created meta', $r['json'] ?? $r['body']);
$r = $list('/local');
check(($r['json']['data']['readme'] ?? '') === '# Readme' && ($r['json']['data']['write_content_bypass'] ?? null) === true && ($r['json']['data']['header'] ?? '') === 'header', 'meta readme/header apply to exact path, write_content_bypass=true (admin)', $r['json']['data'] ?? $r['body']);
$r = $list('/local/subdir');
check(($r['json']['data']['readme'] ?? '') === '# Readme' && ($r['json']['data']['header'] ?? 'x') === '', 'meta readme applies to subfolders (r_sub=true), header does not (header_sub=false)', $r['json']['data'] ?? $r['body']);
$r = api('POST', '/api/admin/meta/update', ['id' => $metaId, 'path' => '/local', 'password' => 'secret', 'p_sub' => true, 'write' => false, 'w_sub' => false, 'readme' => '# Readme', 'r_sub' => true, 'header' => 'header', 'header_sub' => true, 'hide' => "secret.*\n.*\\.hid", 'h_sub' => true]);
check(($r['json']['code'] ?? 0) === 200, 'POST /api/admin/meta/update sets password & hide', $r['json'] ?? $r['body']);
file_put_contents($fixture . '/secret.txt', 'x');
file_put_contents($fixture . '/foo.hid', 'x');
$token = $aliceToken;
$r = $list('/local');
check(($r['json']['code'] ?? 0) === 403, 'meta password required for list (alice)', $r['json'] ?? $r['body']);
$r = $list('/local', ['password' => 'wrong']);
check(($r['json']['code'] ?? 0) === 403, 'wrong meta password -> 403 (alice)', $r['json'] ?? $r['body']);
$r = $list('/local', ['password' => 'secret']);
$namesHidden = array_column($r['json']['data']['content'] ?? [], 'name');
check(($r['json']['code'] ?? 0) === 200 && !in_array('secret.txt', $namesHidden, true) && !in_array('foo.hid', $namesHidden, true) && ($r['json']['data']['header'] ?? '') === 'header', 'correct password lists, hide regex hides matching files, header applies with header_sub (alice)', $r['json']['data'] ?? $r['body']);
$r = api('GET', '/api/admin/meta/list?page=1&per_page=0');
check(($r['json']['code'] ?? 0) === 403, 'regular user cannot access admin APIs', $r['json'] ?? $r['body']);
$token = $adminToken;
$r = api('POST', '/api/admin/meta/delete?id=' . $metaId);
check(($r['json']['code'] ?? 0) === 200, 'POST /api/admin/meta/delete', $r['json'] ?? $r['body']);
@unlink($fixture . '/secret.txt');
@unlink($fixture . '/foo.hid');

echo "== Settings admin & logout ==\n";
$r = api('POST', '/api/admin/setting/save', [['key' => 'site_title', 'value' => 'SmokeList', 'type' => 'string', 'group' => 1, 'flag' => 0, 'index' => 1]]);
check(($r['json']['code'] ?? 0) === 200, 'POST /api/admin/setting/save', $r['json'] ?? $r['body']);
$r = req('GET', $base . '/api/public/settings');
check(($r['json']['data']['site_title'] ?? '') === 'SmokeList', 'public settings reflects saved site_title', $r['json']['data']['site_title'] ?? $r['body']);
$r = req('GET', $base . '/');
check($r['status'] === 200 && str_contains($r['body'], 'SmokeList') && str_contains($r['body'], "base_path: '/'"), 'index.html is patched with site title and base_path', substr($r['body'], 0, 300));
$r = req('GET', $base . '/assets/nonexistent.js');
check($r['status'] === 404, 'missing static asset -> 404', $r['status']);
$asset = glob(__DIR__ . '/../public/dist/assets/*.js')[0] ?? null;
if ($asset !== null) {
    $r = req('GET', $base . '/assets/' . basename($asset));
    check($r['status'] === 200 && strlen($r['body']) === filesize($asset) && str_contains($r['headers']['content-type'] ?? '', 'javascript'), 'static asset served from dist', ['status' => $r['status'], 'len' => strlen($r['body'])]);
} else {
    check(false, 'static asset fixture present', 'no dist assets');
}
$r = api('POST', '/api/admin/setting/reset_token');
$newToken = (string) ($r['json']['data'] ?? '');
check(($r['json']['code'] ?? 0) === 200 && str_starts_with($newToken, 'openlist-'), 'admin/setting/reset_token returns new token', $r['json'] ?? $r['body']);
$r = api('GET', '/api/auth/logout');
check(($r['json']['code'] ?? 0) === 200, 'GET /api/auth/logout', $r['json'] ?? $r['body']);
$r = req('GET', $base . '/api/me', null, ['Authorization' => $token]);
check(($r['json']['code'] ?? 0) === 401, 'token invalidated after logout', $r['json'] ?? $r['body']);

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
