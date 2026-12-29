<?php

declare(strict_types=1);

/**
 * End-to-end test for the /dav WebDAV *server* (tests against a running PHP port).
 *
 * Usage: php tests/webdav_server_test.php [base_url] [admin_password] [fixture_dir]
 * Defaults: http://127.0.0.1:5245 admin123 <sys_temp>/openlist-php-fixture
 * Requires the /local storage from tests/smoke.php (or an equivalent Local mount at /local).
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$fixture = $argv[3] ?? (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-fixture');

$passed = 0;
$failed = 0;
function dcheck(bool $cond, string $label, mixed $debug = null): void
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
function sreq(string $method, string $url, ?string $body = null, array $headers = [], bool $head = false, bool $basic = false, bool $adminApi = false): array
{
    global $basicAuth, $token;
    $ch = curl_init($url);
    $respHeaders = [];
    $h = $headers;
    if ($basic) {
        $h[] = 'Authorization: Basic ' . $basicAuth;
    }
    if ($adminApi && $token !== '') {
        $h[] = 'Authorization: ' . $token;
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_NOBODY => $head,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PATH_AS_IS => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => $h,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
            $pos = strpos($line, ':');
            if ($pos !== false) {
                $respHeaders[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
            }
            return strlen($line);
        },
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $out = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($out === false) {
        throw new RuntimeException("curl failed: $method $url: $err");
    }
    return ['status' => $status, 'headers' => $respHeaders, 'body' => (string) $out, 'json' => json_decode((string) $out, true)];
}
function sapi(string $method, string $path, mixed $json = null, string $tok = '', array $extraHeaders = []): array
{
    global $base, $token;
    $h = $extraHeaders;
    $useToken = $tok !== '' ? $tok : $token;
    if ($useToken !== '') {
        $h[] = 'Authorization: ' . $useToken;
    }
    if ($json !== null) {
        $h[] = 'Content-Type: application/json';
        return sreq($method, $base . $path, json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $h);
    }
    return sreq($method, $base . $path, null, $h);
}

// --- admin API login ---
$token = '';
$r = sapi('POST', '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $adminPassword . '-https://github.com/alist-org/alist')]);
$token = (string) ($r['json']['data']['token'] ?? '');
dcheck($token !== '', 'admin API login for test setup');
if ($token === '') {
    exit(1);
}
$basicAuth = base64_encode('admin:' . $adminPassword);
$dav = $base . '/dav';
// Default admin permission 0x71FF has "webdav read" (bit 8) but not "webdav manage" (bit 9);
// grant bit 9 like a real admin would in the user editor.
foreach (sapi('GET', '/api/admin/user/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $u) {
    if (($u['username'] ?? '') === 'admin') {
        $u['permission'] = ((int) $u['permission']) | (1 << 9);
        sapi('POST', '/api/admin/user/update', $u);
    }
}

// Ensure fixture /local exists (smoke.php normally leaves it in place)
$r = sapi('POST', '/api/fs/list', ['path' => '/local', 'password' => '', 'page' => 1, 'per_page' => 0]);
dcheck(($r['json']['code'] ?? 0) === 200, 'target instance has a /local storage (run tests/smoke.php first)', $r['body']);
if (!is_file($fixture . '/hello.txt')) {
    @mkdir($fixture, 0777, true);
    file_put_contents($fixture . '/hello.txt', "hello world\nthis is a smoke test\n");
}
// cleanup from previous interrupted runs
if (is_dir($fixture . '/davtest')) {
    sreq('DELETE', $dav . '/local/davtest', null, [], false, true);
}
if (is_dir($fixture . '/davtest2')) {
    sreq('DELETE', $dav . '/local/davtest2', null, [], false, true);
}

echo "== OPTIONS / auth ==\n";
$r = sreq('OPTIONS', $dav . '/');
dcheck($r['status'] === 200 && str_contains($r['headers']['dav'] ?? '', '1') && str_contains($r['headers']['allow'] ?? '', 'PROPFIND'), 'OPTIONS without auth returns 200 + DAV/Allow headers', ['status' => $r['status'], 'headers' => $r['headers']]);

$r = sreq('PROPFIND', $dav . '/');
dcheck($r['status'] === 401 && stripos($r['headers']['www-authenticate'] ?? '', 'Basic') !== false, 'PROPFIND without auth -> 401 + WWW-Authenticate Basic', ['status' => $r['status'], 'headers' => $r['headers']]);

$r = sreq('PROPFIND', $dav . '/', null, ['Depth: 1'], false, true);
dcheck($r['status'] === 207 && str_contains($r['headers']['content-type'] ?? '', 'xml') && str_contains($r['body'], '<D:multistatus') && str_contains($r['body'], '<D:collection/>'), 'PROPFIND /dav/ returns 207 multistatus for root', ['status' => $r['status'], 'body' => substr($r['body'], 0, 400)]);

echo "== Admin login for API ==\n";
$r = sreq('GET', $base . '/api/public/settings');
dcheck(($r['json']['code'] ?? 0) === 200, 'sanity: public settings reachable');

echo "== PROPFIND listing ==\n";
$r = sreq('PROPFIND', $dav . '/', null, ['Depth: 1'], false, true);
dcheck(str_contains($r['body'], '<D:href>/dav/local/</D:href>') && str_contains($r['body'], '<D:displayname>local</D:displayname>'), 'depth 1 listing includes /dav/local/ mount', $r['body']);

$r = sreq('PROPFIND', $dav . '/local/', null, ['Depth: 0'], false, true);
dcheck($r['status'] === 207 && str_contains($r['body'], '<D:href>/dav/local/</D:href>') && !str_contains($r['body'], 'hello.txt'), 'depth 0 returns only the directory itself', $r['body']);

$r = sreq('PROPFIND', $dav . '/local/', null, ['Depth: 1'], false, true);
dcheck($r['status'] === 207 && str_contains($r['body'], '<D:href>/dav/local/hello.txt</D:href>') && str_contains($r['body'], '<D:getcontentlength>33</D:getcontentlength>') && str_contains($r['body'], '<D:getcontenttype>text/plain') && str_contains($r['body'], '<D:resourcetype></D:resourcetype>') && str_contains($r['body'], '<D:href>/dav/local/subdir/</D:href>'), 'depth 1 lists files with size/type and collections with trailing-slash href', $r['body']);

$r = sreq('PROPFIND', $dav . '/local/', null, ['Depth: infinity'], false, true);
dcheck($r['status'] === 207 && str_contains($r['body'], '<D:href>/dav/local/subdir/child.txt</D:href>') && str_contains($r['body'], '<D:getetag>'), 'depth infinity walks nested directories', substr($r['body'], 0, 600));

$r = sreq('PROPFIND', $dav . '/local/hello.txt', null, ['Depth: 0'], false, true);
dcheck($r['status'] === 207 && str_contains($r['body'], '<D:getcontentlength>33</D:getcontentlength>') && !str_contains($r['body'], '<D:collection/>'), 'PROPFIND on a file returns its properties', $r['body']);

$r = sreq('PROPFIND', $dav . '/local/', null, ['Depth: 2'], false, true);
dcheck($r['status'] === 400, 'invalid Depth -> 400', $r['status']);

$r = sreq('PROPFIND', $dav . '/local/does-not-exist', null, ['Depth: 1'], false, true);
dcheck($r['status'] === 404, 'PROPFIND missing path -> 404', $r['status']);

$r = sreq('PROPFIND', $dav . '/%2e%2e/', null, ['Depth: 1'], false, true);
dcheck($r['status'] === 403, 'PROPFIND encoded ".." path -> 403', $r['status']);

echo "== GET / HEAD / Range ==\n";
$hello = file_get_contents($fixture . '/hello.txt');
$r = sreq('GET', $dav . '/local/hello.txt', null, [], false, true);
dcheck($r['status'] === 200 && $r['body'] === $hello && str_contains($r['headers']['content-type'] ?? '', 'text/plain') && isset($r['headers']['last-modified']), 'GET file streams content with content-type/last-modified', ['status' => $r['status'], 'headers' => $r['headers']]);

$r = sreq('HEAD', $dav . '/local/hello.txt', null, [], true, true);
dcheck($r['status'] === 200 && $r['body'] === '' && (int) ($r['headers']['content-length'] ?? 0) === strlen($hello), 'HEAD file returns headers only', ['status' => $r['status'], 'headers' => $r['headers']]);

$r = sreq('GET', $dav . '/local/hello.txt', null, ['Range: bytes=0-4'], false, true);
dcheck($r['status'] === 206 && $r['body'] === 'hello' && str_contains($r['headers']['content-range'] ?? '', 'bytes 0-4/'), 'GET with Range returns 206 partial content', ['status' => $r['status'], 'headers' => $r['headers'], 'body' => $r['body']]);

$r = sreq('GET', $dav . '/local/', null, [], false, true);
dcheck($r['status'] === 405, 'GET on a collection -> 405', $r['status']);

$r = sreq('GET', $dav . '/local/hello.txt', null, [], false, false);
dcheck($r['status'] === 401, 'GET without auth -> 401', $r['status']);

echo "== MKCOL / PUT ==\n";
$r = sreq('MKCOL', $dav . '/local/davtest', '', [], false, true);
dcheck($r['status'] === 201 && is_dir($fixture . '/davtest'), 'MKCOL creates collection (201)', $r['status']);

$r = sreq('MKCOL', $dav . '/local/davtest', '', [], false, true);
dcheck($r['status'] === 405, 'MKCOL on existing collection -> 405', $r['status']);

$r = sreq('MKCOL', $dav . '/local/missing-parent/child', '', [], false, true);
dcheck($r['status'] === 409, 'MKCOL with missing parent -> 409', $r['status']);

$r = sreq('PUT', $dav . '/local/davtest/file1.txt', 'dav server file 1', [], false, true);
dcheck($r['status'] === 201 && @file_get_contents($fixture . '/davtest/file1.txt') === 'dav server file 1', 'PUT creates file (201)', $r['status']);

$r = sreq('PUT', $dav . '/local/davtest/file1.txt', 'dav server file 1 v2', [], false, true);
dcheck($r['status'] === 204 && @file_get_contents($fixture . '/davtest/file1.txt') === 'dav server file 1 v2', 'PUT overwrites existing file (204)', $r['status']);

$r = sreq('PUT', $dav . '/local/missing-parent/x.txt', 'x', [], false, true);
dcheck($r['status'] === 409, 'PUT with missing parent -> 409', $r['status']);

$r = sreq('PUT', $dav . '/local/davtest', 'x', [], false, true);
dcheck($r['status'] === 405, 'PUT onto an existing collection -> 405', $r['status']);

$r = sreq('GET', $dav . '/local/davtest/file1.txt', null, [], false, true);
dcheck($r['status'] === 200 && $r['body'] === 'dav server file 1 v2', 'GET returns file uploaded via PUT', $r['body']);

echo "== MOVE / COPY / DELETE ==\n";
$r = sreq('PUT', $dav . '/local/davtest/file2.txt', 'file two', [], false, true);
dcheck($r['status'] === 201, 'setup: PUT file2.txt', $r['status']);
$r = sreq('PUT', $dav . '/local/davtest/file2.txt', 'file two', [], false, true);
// second PUT returns 204, ensure content
@file_put_contents($fixture . '/davtest/file2.txt', 'file two');

$r = sreq('MOVE', $dav . '/local/davtest/file1.txt', null, ['Destination: ' . $dav . '/local/davtest/moved.txt', 'Overwrite: T'], false, true);
dcheck($r['status'] === 201 && !file_exists($fixture . '/davtest/file1.txt') && @file_get_contents($fixture . '/davtest/moved.txt') === 'dav server file 1 v2', 'MOVE renames/moves a file (201)', $r['status']);

$r = sreq('MOVE', $dav . '/local/davtest/moved.txt', null, ['Destination: ' . $dav . '/local/davtest/file2.txt', 'Overwrite: F'], false, true);
dcheck($r['status'] === 412 && file_exists($fixture . '/davtest/moved.txt') && @file_get_contents($fixture . '/davtest/file2.txt') === 'file two', 'MOVE with Overwrite: F onto existing target -> 412', $r['status']);

$r = sreq('MOVE', $dav . '/local/davtest/moved.txt', null, ['Destination: ' . $dav . '/local/davtest/file2.txt', 'Overwrite: T'], false, true);
dcheck($r['status'] === 204 && !file_exists($fixture . '/davtest/moved.txt') && @file_get_contents($fixture . '/davtest/file2.txt') === 'dav server file 1 v2', 'MOVE with Overwrite: T replaces existing target (204)', $r['status']);

$r = sreq('COPY', $dav . '/local/davtest/file2.txt', null, ['Destination: ' . $dav . '/local/davtest/copied.txt'], false, true);
dcheck($r['status'] === 201 && @file_get_contents($fixture . '/davtest/copied.txt') === 'dav server file 1 v2', 'COPY copies a file to a new path (201)', $r['status']);

$r = sreq('COPY', $dav . '/local/davtest', null, ['Destination: ' . $dav . '/local/davtest2', 'Depth: infinity'], false, true);
dcheck($r['status'] === 201 && is_dir($fixture . '/davtest2') && is_file($fixture . '/davtest2/file2.txt') && is_file($fixture . '/davtest2/copied.txt'), 'COPY recursively copies a collection', ['status' => $r['status'], 'dir' => is_dir($fixture . '/davtest2')]);

$r = sreq('PROPFIND', $dav . '/local/davtest2/', null, ['Depth: 1'], false, true);
dcheck($r['status'] === 207 && str_contains($r['body'], 'file2.txt') && str_contains($r['body'], 'copied.txt'), 'copied collection visible via PROPFIND', $r['body']);

$r = sreq('DELETE', $dav . '/local/davtest2', null, [], false, true);
dcheck($r['status'] === 204 && !file_exists($fixture . '/davtest2'), 'DELETE removes a collection (204)', $r['status']);

$r = sreq('DELETE', $dav . '/local/davtest2', null, [], false, true);
dcheck($r['status'] === 404, 'DELETE missing path -> 404', $r['status']);

$r = sreq('DELETE', $dav . '/local', null, [], false, true);
dcheck($r['status'] === 403 && is_dir($fixture), 'DELETE on a storage mount point -> 403 and storage root intact', $r['status']);

$r = sreq('DELETE', $dav . '/', null, [], false, true);
dcheck($r['status'] === 403, 'DELETE on /dav/ root -> 403', $r['status']);

echo "== LOCK / UNLOCK / PROPPATCH ==\n";
$r = sreq('LOCK', $dav . '/local/davtest/file2.txt', '<?xml version="1.0" encoding="utf-8"?><D:lockinfo xmlns:D="DAV:"><D:lockscope><D:exclusive/></D:lockscope><D:locktype><D:write/></D:locktype><D:owner><D:href>test</D:href></D:owner></D:lockinfo>', ['Timeout: Second-600'], false, true);
$lockToken = $r['headers']['lock-token'] ?? '';
dcheck($r['status'] === 200 && str_contains($lockToken, 'opaquelocktoken:') && str_contains($r['body'], 'lockdiscovery') && str_contains($r['body'], '<D:locktoken>'), 'LOCK returns lock-discovery XML + Lock-Token header', ['status' => $r['status'], 'headers' => $r['headers'], 'body' => $r['body']]);

$r2 = sreq('UNLOCK', $dav . '/local/davtest/file2.txt', null, ['Lock-Token: ' . $lockToken], false, true);
dcheck($r2['status'] === 204, 'UNLOCK returns 204', $r2['status']);

$r2 = sreq('PROPPATCH', $dav . '/local/davtest/file2.txt', '<?xml version="1.0" encoding="utf-8"?><D:propertyupdate xmlns:D="DAV:"><D:set><D:prop><D:Win32LastModifiedTime>0</D:Win32LastModifiedTime></D:prop></D:set></D:propertyupdate>', [], false, true);
dcheck($r2['status'] === 207 && str_contains($r2['body'], 'HTTP/1.1 200 OK'), 'PROPPATCH returns 207 multistatus', ['status' => $r2['status'], 'body' => substr($r2['body'], 0, 300)]);

echo "== Permissions / users / bearer ==\n";
$users = sapi('GET', '/api/admin/user/list?page=1&per_page=0');
foreach ($users['json']['data']['content'] ?? [] as $u) {
    if (in_array($u['username'], ['davbob', 'davcarol'], true)) {
        sapi('POST', '/api/admin/user/delete?id=' . $u['id']);
    }
}
$r = sapi('POST', '/api/admin/user/create', ['username' => 'davbob', 'password' => 'bob12345', 'role' => 0, 'base_path' => '/', 'permission' => 1 << 8, 'disabled' => false]);
dcheck(($r['json']['code'] ?? 0) === 200, 'create read-only WebDAV user davbob (permission bit 8)', $r['body']);
$r = sapi('POST', '/api/admin/user/create', ['username' => 'davcarol', 'password' => 'carol12345', 'role' => 0, 'base_path' => '/', 'permission' => (1 << 8) | (1 << 9) | (1 << 3), 'disabled' => false]);
dcheck(($r['json']['code'] ?? 0) === 200, 'create read/write WebDAV user davcarol (bits 8, 9, 3)', $r['body']);

$bobAuth = base64_encode('davbob:bob12345');
$r = sreq('PROPFIND', $dav . '/local/', null, ['Depth: 1', 'Authorization: Basic ' . $bobAuth]);
dcheck($r['status'] === 207 && str_contains($r['body'], 'hello.txt'), 'read-only user can PROPFIND', $r['status']);
$r = sreq('PUT', $dav . '/local/davtest/bob.txt', 'x', ['Authorization: Basic ' . $bobAuth]);
dcheck($r['status'] === 403, 'read-only user cannot PUT (403)', $r['status']);
$r = sreq('MKCOL', $dav . '/local/davtest/bobdir', '', ['Authorization: Basic ' . $bobAuth]);
dcheck($r['status'] === 403, 'read-only user cannot MKCOL (403)', $r['status']);
$r = sreq('PROPFIND', $dav . '/local/', null, ['Depth: 1', 'Authorization: Basic ' . base64_encode('davbob:wrongpass')]);
dcheck($r['status'] === 401, 'wrong Basic password -> 401', $r['status']);

$carolAuth = base64_encode('davcarol:carol12345');
$r = sreq('PUT', $dav . '/local/davtest/carol.txt', 'carol content', ['Authorization: Basic ' . $carolAuth]);
dcheck($r['status'] === 201 && @file_get_contents($fixture . '/davtest/carol.txt') === 'carol content', 'read/write user can PUT', $r['status']);

$r = sapi('GET', '/api/admin/setting/get?key=token');
$adminToken = (string) ($r['json']['data']['value'] ?? '');
$r = sreq('PROPFIND', $dav . '/local/', null, ['Depth: 0', 'Authorization: Bearer ' . $adminToken]);
dcheck($adminToken !== '' && $r['status'] === 207, 'Bearer admin token accepted by /dav', ['status' => $r['status'], 'body' => substr($r['body'], 0, 200)]);

echo "== Cleanup ==\n";
$r = sreq('DELETE', $dav . '/local/davtest', null, [], false, true);
dcheck($r['status'] === 204 && !file_exists($fixture . '/davtest'), 'cleanup: DELETE /dav/local/davtest', $r['status']);
foreach (['davbob', 'davcarol'] as $name) {
    $u = sapi('GET', '/api/admin/user/list?page=1&per_page=0');
    foreach ($u['json']['data']['content'] ?? [] as $row) {
        if (($row['username'] ?? '') === $name) {
            sapi('POST', '/api/admin/user/delete?id=' . $row['id']);
        }
    }
}

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
