<?php

declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';

/** Edge non-driver closeout: multipart upload, direct upload info, external offline tools, rate/link cache, WebDAV lock/proppatch/policy, Emby websocket. */
$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$pw = $argv[2] ?? 'admin123';
$mock = rtrim($argv[3] ?? 'http://127.0.0.1:5263', '/');
$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-p5-fixture';
$mockState = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-mock-clients.json';
$pass = 0;
$fail = 0;
function pck(bool $c, string $l, mixed $d = null): void
{
    global $pass, $fail;
    if ($c) { $pass++; echo "  PASS  $l\n"; }
    else { $fail++; echo "  FAIL  $l\n"; if ($d !== null) echo '        ' . (is_string($d) ? $d : json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . "\n"; }
}
function pr(string $m, string $u, mixed $body = null, array $h = [], bool $json = true): array
{
    $ch = curl_init($u);
    $rh = [];
    $list = [];
    foreach ($h as $k => $v) { $list[] = is_int($k) ? (string) $v : "$k: $v"; }
    if ($body !== null) {
        if ($json) {
            $list[] = 'Content-Type: application/json';
            $body = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 45, CURLOPT_HTTPHEADER => $list,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$rh): int {
            $line = trim($line);
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $mm)) { $rh = ['@status' => $mm[1]]; }
            elseif (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $k = strtolower(trim($k)); $rh[$k] = isset($rh[$k]) ? $rh[$k] . "\n" . trim($v) : trim($v); }
            return strlen($line) + 2;
        },
    ]);
    $b = curl_exec($ch);
    curl_close($ch);
    return ['status' => (int) ($rh['@status'] ?? 0), 'headers' => $rh, 'body' => (string) $b, 'json' => json_decode((string) $b, true)];
}
function pa(string $m, string $p, mixed $j = null, array $h = [], bool $json = true): array
{
    global $base, $token;
    return pr($m, $base . $p, $j, array_merge(['Authorization: ' . $token], $h), $json);
}
function pdel(string $dir): void
{
    if (!is_dir($dir)) return;
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') continue;
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? pdel($p) : @unlink($p);
    }
    @rmdir($dir);
}
$login = pr('POST', $base . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $pw . '-https://github.com/alist-org/alist')]);
$token = (string) ($login['json']['data']['token'] ?? '');
pck($token !== '', 'admin login');
if ($token === '') exit(1);
pdel($fixture);
mkdir($fixture, 0777, true);
file_put_contents($fixture . '/dav.txt', 'dav content');
@unlink($mockState);
foreach (pa('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/p5') pa('POST', '/api/admin/storage/delete?id=' . $s['id']);
}
pa('POST', '/api/admin/storage/create', ['mount_path' => '/p5', 'order' => 0, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]), 'disabled' => false]);
pa('POST', '/api/admin/setting/save', [['key' => 'multipart_enabled', 'value' => 'true'], ['key' => 'multipart_chunk_size', 'value' => '10']]);
pa('POST', '/api/fs/mkdir', ['path' => '/p5/up']);

echo "== Multipart upload ==\n";
$data = str_repeat('A', 1048576) . str_repeat('B', 524288);
$size = strlen($data);
$bigName = 'big-' . bin2hex(random_bytes(3)) . '.bin';
$bigPath = '/p5/up/' . $bigName;
$initHeaders = ['File-Path: ' . $bigPath, 'X-File-Size: ' . $size, 'X-Chunk-Size: 1048576'];
$r = pa('POST', '/api/fs/multipart/init', null, $initHeaders);
$d = $r['json']['data'] ?? [];
$uid = (string) ($d['upload_id'] ?? '');
pck(($r['json']['code'] ?? 0) === 200 && $uid !== '' && ($d['state'] ?? '') === 'uploading' && (int) ($d['chunk_size'] ?? 0) === 1048576 && (int) ($d['total_chunks'] ?? 0) === 2 && ($d['resumed'] ?? true) === false, 'multipart init creates session with chunk/total metadata', $d);
$r = pa('POST', '/api/fs/multipart/init', null, $initHeaders);
pck(($r['json']['data']['upload_id'] ?? '') === $uid && ($r['json']['data']['resumed'] ?? false) === true, 'multipart init resumes matching uploading session', $r['json'] ?? $r['body']);
$r = pa('GET', '/api/fs/multipart/status?upload_id=' . rawurlencode($uid));
pck(($r['json']['data']['state'] ?? '') === 'uploading' && (int) ($r['json']['data']['frontier'] ?? -1) === 0, 'multipart status by upload_id', $r['json'] ?? $r['body']);
$r = pa('GET', '/api/fs/multipart/status?path=' . rawurlencode($bigPath) . '&size=' . $size);
pck(($r['json']['data']['upload_id'] ?? '') === $uid, 'multipart status finds session by path+size', $r['json'] ?? $r['body']);
$r = pa('PUT', '/api/fs/multipart/chunk', 'short', ['X-Upload-Id: ' . $uid, 'X-Chunk-Index: 0', 'Content-Type: application/octet-stream'], false);
pck(($r['json']['code'] ?? 0) === 400 && str_contains((string) ($r['json']['message'] ?? ''), 'mismatch'), 'multipart chunk rejects wrong size', $r['json'] ?? $r['body']);
$r = pa('PUT', '/api/fs/multipart/chunk', str_repeat('X', 1048576), ['X-Upload-Id: ' . $uid, 'X-Chunk-Index: 5', 'Content-Type: application/octet-stream'], false);
pck(($r['json']['code'] ?? 0) === 400 && str_contains((string) ($r['json']['message'] ?? ''), 'range'), 'multipart chunk rejects out-of-range index', $r['json'] ?? $r['body']);
$r = pa('PUT', '/api/fs/multipart/chunk', substr($data, 0, 1048576), ['X-Upload-Id: ' . $uid, 'X-Chunk-Index: 0', 'Content-Type: application/octet-stream'], false);
pck(($r['json']['code'] ?? 0) === 200 && (int) ($r['json']['data']['frontier'] ?? -1) === 1 && (int) ($r['json']['data']['received_bytes'] ?? 0) === 1048576, 'multipart chunk 0 accepted and updates frontier', $r['json']['data'] ?? $r['json']);
$r = pa('PUT', '/api/fs/multipart/chunk', substr($data, 1048576), ['X-Upload-Id: ' . $uid, 'X-Chunk-Index: 1', 'Content-Type: application/octet-stream'], false);
pck(($r['json']['code'] ?? 0) === 200 && (int) ($r['json']['data']['frontier'] ?? -1) === 2 && count($r['json']['data']['received'] ?? []) === 2, 'multipart chunk 1 accepted', $r['json']['data'] ?? $r['json']);
$r = pa('POST', '/api/fs/multipart/complete', null, ['X-Upload-Id: ' . $uid]);
pck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['state'] ?? '') === 'completed' && (float) ($r['json']['data']['storage_progress'] ?? 0) === 1.0, 'multipart complete assembles and stores file', $r['json']['data'] ?? $r['json']);
$r = pa('POST', '/api/fs/get', ['path' => $bigPath, 'password' => '']);
$g = $r['json']['data'] ?? [];
pck((int) ($g['size'] ?? 0) === $size && ($g['name'] ?? '') === $bigName, 'multipart uploaded file exists with expected size', $g);
$dl = pr('GET', $base . '/p' . $bigPath . '?sign=' . rawurlencode((string) ($g['sign'] ?? '')));
pck($dl['status'] === 200 && md5($dl['body']) === md5($data), 'multipart uploaded content matches source bytes', ['status' => $dl['status'], 'len' => strlen($dl['body']), 'md5' => md5($dl['body']), 'want' => md5($data), 'sign' => $g['sign'] ?? '', 'body0' => substr($dl['body'], 0, 80)]);
$r = pa('POST', '/api/fs/multipart/init', null, ['File-Path: ' . $bigPath, 'X-File-Size: ' . $size, 'X-Chunk-Size: 1048576', 'Overwrite: false']);
pck(($r['json']['code'] ?? 0) === 403 && str_contains((string) ($r['json']['message'] ?? ''), 'file exists'), 'multipart init overwrite=false rejects existing file', $r['json'] ?? $r['body']);
$r = pa('POST', '/api/fs/multipart/init', null, ['File-Path: /p5/up/abort.bin', 'X-File-Size: 1048576', 'X-Chunk-Size: 1048576']);
$aid = (string) ($r['json']['data']['upload_id'] ?? '');
$r = pa('PUT', '/api/fs/multipart/chunk', str_repeat('Z', 1048576), ['X-Upload-Id: ' . $aid, 'X-Chunk-Index: 0', 'Content-Type: application/octet-stream'], false);
$r = pa('POST', '/api/fs/multipart/abort', null, ['X-Upload-Id: ' . $aid]);
$r2 = pa('GET', '/api/fs/multipart/status?upload_id=' . rawurlencode($aid));
$r3 = pa('POST', '/api/fs/multipart/init', null, ['File-Path: /p5/up/abort.bin', 'X-File-Size: 1048576', 'X-Chunk-Size: 1048576']);
pck(($r['json']['code'] ?? 0) === 200 && ($r2['json']['code'] ?? 0) === 400 && ($r3['json']['data']['resumed'] ?? true) === false && ($r3['json']['data']['upload_id'] ?? '') !== $aid, 'multipart abort removes session', $r3['json']['data'] ?? $r3['json']);

echo "== Direct upload info ==\n";
$r = pa('POST', '/api/fs/get_direct_upload_info', ['path' => '/p5/up', 'file_name' => 'direct.bin', 'file_size' => 5, 'content_type' => 'text/plain']);
pck(($r['json']['code'] ?? 0) === 200 && array_key_exists('data', $r['json']) && $r['json']['data'] === null, 'direct upload info returns null for unsupported Local driver', $r['json'] ?? $r['body']);
$r = pa('POST', '/api/fs/get_direct_upload_info', ['path' => '/p5/up', 'file_name' => $bigName, 'file_size' => 5], ['Overwrite: false']);
pck(($r['json']['code'] ?? 0) === 403, 'direct upload info overwrite=false rejects existing file', $r['json'] ?? $r['body']);
$r = pa('POST', '/api/fs/get_direct_upload_info', ['path' => '/p5/up', 'file_name' => '../evil', 'file_size' => 5]);
pck(($r['json']['code'] ?? 0) === 403, 'direct upload info rejects traversal filename', $r['json'] ?? $r['body']);

echo "== External offline download tools ==\n";
$r = pa('POST', '/api/admin/setting/set_aria2', ['uri' => $mock . '/aria2/jsonrpc', 'secret' => 's3']);
$r2 = pa('POST', '/api/admin/setting/set_qbit', ['url' => 'http://user:pass@127.0.0.1:5263/qbit', 'seedtime' => '60']);
$r3 = pa('POST', '/api/admin/setting/set_transmission', ['uri' => $mock . '/trans/rpc', 'seedtime' => '0']);
pck(($r['json']['code'] ?? 0) === 200 && ($r2['json']['code'] ?? 0) === 200 && ($r3['json']['code'] ?? 0) === 200, 'save external downloader settings', [$r['json'] ?? null, $r2['json'] ?? null, $r3['json'] ?? null]);
$r = pr('GET', $base . '/api/public/offline_download_tools');
$tools = $r['json']['data'] ?? [];
pck(in_array('Simple HTTP', $tools, true) && in_array('aria2', $tools, true) && in_array('qBittorrent', $tools, true) && in_array('Transmission', $tools, true), 'offline_download_tools lists configured external tools', $tools);
foreach (['aria2' => 'http://example.com/a1.torrent', 'qBittorrent' => 'http://example.com/q1.torrent', 'Transmission' => 'http://example.com/t1.torrent'] as $tool => $url) {
    $r = pa('POST', '/api/fs/add_offline_download', ['urls' => [$url], 'path' => '/p5/up', 'tool' => $tool, 'delete_policy' => 'delete_on_upload_succeed']);
    $tid = (string) ($r['json']['data']['tasks'][0]['id'] ?? '');
    $state = '';
    for ($i = 0; $i < 80; $i++) {
        usleep(150000);
        $tr = pa('POST', '/api/task/offline_download/info', ['tid' => $tid]);
        $state = (string) ($tr['json']['data']['state'] ?? '');
        if (in_array($state, ['succeeded', 'failed', 'canceled'], true)) {
            break;
        }
    }
    pck($state === 'succeeded', 'offline task dispatched to ' . $tool, $tr['json'] ?? ($r['json'] ?? $r['body']));
}
$records = is_file($mockState) ? json_decode((string) file_get_contents($mockState), true) : [];
$clients = array_column(is_array($records) ? $records : [], 'client');
pck(in_array('aria2', $clients, true) && in_array('qbit', $clients, true) && in_array('transmission', $clients, true), 'mock external clients received requests', $records);
$transArgs = [];
foreach ((array) $records as $rec) {
    if (($rec['client'] ?? '') === 'transmission') $transArgs = $rec['args'] ?? [];
}
pck(($transArgs['filename'] ?? '') === 'http://example.com/t1.torrent' && str_contains((string) ($transArgs['download-dir'] ?? ''), 'p5-fixture'), 'Transmission received torrent-add with local destination path', $transArgs);

echo "== Rate limiter / link cache units ==\n";
$tmpData = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-p5-cache';
pdel($tmpData);
\OpenList\Support\LinkCache::set($tmpData, 'k1', ['storage_id' => 7, 'link' => ['url' => 'http://x']], 60);
pck((\OpenList\Support\LinkCache::get($tmpData, 'k1')['link']['url'] ?? '') === 'http://x', 'LinkCache stores and returns cached link', null);
\OpenList\Support\LinkCache::invalidateStorage($tmpData, 7);
pck(\OpenList\Support\LinkCache::get($tmpData, 'k1') === null, 'LinkCache invalidates all entries for storage id', null);
$t0 = microtime(true);
\OpenList\Support\RateLimiter::throttle(1000, 20000);
$elapsed = microtime(true) - $t0;
pck($elapsed >= 0.035, 'RateLimiter throttle delays proportional to bytes/rate', $elapsed);
$s1 = \OpenList\Support\RateLimiter::acquire(1, $tmpData);
$s2 = \OpenList\Support\RateLimiter::acquire(1, $tmpData);
pck(is_resource($s1) && $s2 === false, 'RateLimiter rejects connection beyond max_connections', null);
\OpenList\Support\RateLimiter::release($s1);
$s3 = \OpenList\Support\RateLimiter::acquire(1, $tmpData);
pck(is_resource($s3), 'RateLimiter slot reusable after release', null);
\OpenList\Support\RateLimiter::release($s3);
pdel($tmpData);

echo "== WebDAV PROPPATCH / LOCK / policy ==\n";
$adminRow = null;
foreach (pa('GET', '/api/admin/user/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $u) {
    if (($u['username'] ?? '') === 'admin') $adminRow = $u;
}
$origPerm = (int) ($adminRow['permission'] ?? 0x71FF);
pa('POST', '/api/admin/user/update', ['id' => (int) $adminRow['id'], 'username' => 'admin', 'base_path' => '/', 'disabled' => false, 'permission' => $origPerm | 0x200, 'allow_ldap' => true]);
$basic = 'Authorization: Basic ' . base64_encode('admin:' . $pw);
$r = pr('PROPFIND', $base . '/dav/p5/dav.txt', null, [$basic, 'Depth: 0']);
pck(($r['status'] ?? 0) === 207 && str_contains($r['body'], 'dav.txt'), 'WebDAV PROPFIND returns item', $r['status']);
$patch = '<?xml version="1.0"?><D:propertyupdate xmlns:D="DAV:"><D:set><D:prop><D:author>Alice</D:author><D:rating>5</D:rating></D:prop></D:set></D:propertyupdate>';
$r = pr('PROPPATCH', $base . '/dav/p5/dav.txt', $patch, [$basic, 'Content-Type: application/xml'], false);
pck(($r['status'] ?? 0) === 207 && str_contains($r['body'], 'author'), 'WebDAV PROPPATCH stores properties', $r['status']);
$r = pr('PROPFIND', $base . '/dav/p5/dav.txt', null, [$basic, 'Depth: 0']);
pck(str_contains($r['body'], '<D:author>Alice</D:author>') && str_contains($r['body'], '<D:rating>5</D:rating>'), 'WebDAV PROPFIND returns persisted dead properties', $r['body']);
$patch2 = '<?xml version="1.0"?><D:propertyupdate xmlns:D="DAV:"><D:remove><D:prop><D:rating/></D:prop></D:remove></D:propertyupdate>';
$r = pr('PROPPATCH', $base . '/dav/p5/dav.txt', $patch2, [$basic, 'Content-Type: application/xml'], false);
$r2 = pr('PROPFIND', $base . '/dav/p5/dav.txt', null, [$basic, 'Depth: 0']);
pck(($r['status'] ?? 0) === 207 && str_contains($r2['body'], '<D:author>Alice</D:author>') && !str_contains($r2['body'], '<D:rating>'), 'WebDAV PROPPATCH remove deletes a property', $r2['body']);
$lockBody = '<?xml version="1.0"?><D:lockinfo xmlns:D="DAV:"><D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:write/></D:locktype><D:owner>alice</D:owner></D:lockinfo>';
$r = pr('LOCK', $base . '/dav/p5/dav.txt', $lockBody, [$basic, 'Content-Type: application/xml', 'Depth: 0', 'Timeout: Second-600'], false);
$lockToken = trim((string) ($r['headers']['lock-token'] ?? ''));
pck(($r['status'] ?? 0) === 200 && str_starts_with($lockToken, '<opaquelocktoken:') && str_contains($r['body'], '<D:depth>0</D:depth>'), 'WebDAV LOCK creates exclusive lock with token', $r['headers'] ?? $r['body']);
$r = pr('PUT', $base . '/dav/p5/dav.txt', 'blocked', [$basic, 'Content-Type: text/plain'], false);
pck(($r['status'] ?? 0) === 423, 'WebDAV PUT on locked file without token returns 423', $r['status']);
$r = pr('PUT', $base . '/dav/p5/dav.txt', 'changed-with-lock', [$basic, 'Content-Type: text/plain', 'If: (' . $lockToken . ')'], false);
pck(($r['status'] ?? 0) === 204, 'WebDAV PUT with lock token succeeds', $r['status']);
$r = pr('LOCK', $base . '/dav/p5/dav.txt', $lockBody, [$basic, 'Content-Type: application/xml'], false);
pck(($r['status'] ?? 0) === 423, 'WebDAV second LOCK conflicts (423)', $r['status']);
$r = pr('UNLOCK', $base . '/dav/p5/dav.txt', null, [$basic, 'Lock-Token: ' . $lockToken]);
pck(($r['status'] ?? 0) === 204, 'WebDAV UNLOCK releases lock', $r['status']);
$r = pr('PUT', $base . '/dav/p5/dav.txt', 'after-unlock', [$basic, 'Content-Type: text/plain'], false);
pck(($r['status'] ?? 0) === 204, 'WebDAV PUT succeeds after unlock', $r['status']);
$st = null;
foreach (pa('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/p5') $st = $s;
}
if ($st !== null) {
    $r = pa('POST', '/api/admin/storage/update', ['id' => $st['id'], 'mount_path' => '/p5', 'order' => 0, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]), 'disabled' => false, 'webdav_policy' => 'use_proxy_url']);
    pck(($r['json']['code'] ?? 0) === 200, 'update storage webdav_policy=use_proxy_url', $r['json'] ?? $r['body']);
    $r = pr('GET', $base . '/dav/p5/dav.txt', null, [$basic]);
    pck(($r['status'] ?? 0) === 302 && str_contains((string) ($r['headers']['location'] ?? ''), '/p/p5/dav.txt') && str_contains((string) ($r['headers']['location'] ?? ''), 'sign='), 'WebDAV use_proxy_url redirects to signed /p URL', $r['status'] . ' ' . ($r['headers']['location'] ?? ''));
    pa('POST', '/api/admin/storage/update', ['id' => $st['id'], 'mount_path' => '/p5', 'order' => 0, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]), 'disabled' => false, 'webdav_policy' => 'native_proxy']);
} else {
    pck(false, 'p5 storage lookup for policy test');
}

echo "== Emby WebSocket handshake ==\n";
pa('POST', '/api/admin/setting/save', [['key' => 'media_enabled', 'value' => 'true'], ['key' => 'media_emby_enabled', 'value' => 'true']]);
$r = pr('GET', $base . '/@emby/embywebsocket', null, ['Upgrade: websocket', 'Connection: Upgrade', 'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==', 'Sec-WebSocket-Version: 13']);
pck(($r['status'] ?? 0) === 101 && ($r['headers']['sec-websocket-accept'] ?? '') === 's3pPLMBiTxaQ9kYGzzhZRbK+xOo=' && str_contains((string) ($r['headers']['upgrade'] ?? ''), 'websocket'), 'Emby websocket handshake returns 101 with RFC6455 accept', $r['status'] . ' ' . ($r['headers']['sec-websocket-accept'] ?? ''));
$r = pr('GET', $base . '/@emby/embywebsocket');
pck(($r['status'] ?? 0) === 426, 'Emby websocket without upgrade headers returns 426', $r['status']);

// cleanup
pa('POST', '/api/admin/user/update', ['id' => (int) $adminRow['id'], 'username' => 'admin', 'base_path' => '/', 'disabled' => false, 'permission' => $origPerm, 'allow_ldap' => true]);
pa('POST', '/api/admin/setting/set_aria2', ['uri' => '', 'secret' => '']);
pa('POST', '/api/admin/setting/set_qbit', ['url' => '', 'seedtime' => '0']);
pa('POST', '/api/admin/setting/set_transmission', ['uri' => '', 'seedtime' => '0']);
pa('POST', '/api/admin/setting/save', [['key' => 'media_enabled', 'value' => 'false'], ['key' => 'media_emby_enabled', 'value' => 'false']]);
foreach (pa('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/p5') pa('POST', '/api/admin/storage/delete?id=' . $s['id']);
}
pdel($fixture);
@unlink($mockState);
pck(!is_dir($fixture), 'cleanup complete');
echo "\nResult: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
