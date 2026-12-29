<?php

declare(strict_types=1);

/**
 * End-to-end test for the GoogleDrive driver against tests/mock_gdrive.php.
 *
 * Usage: php tests/google_smoke.php [base] [admin_password] [mock_base]
 * Defaults: http://127.0.0.1:5245 admin123 http://127.0.0.1:5254
 * Mock state dir comes from MOCK_GDRIVE_STATE (default sys temp/openlist-php-mock-gdrive).
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$mockBase = rtrim($argv[3] ?? 'http://127.0.0.1:5254', '/');
$stateDir = getenv('MOCK_GDRIVE_STATE') ?: (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-mock-gdrive');
$stateFile = $stateDir . DIRECTORY_SEPARATOR . 'state.json';

$passed = 0;
$failed = 0;
function gcheck(bool $cond, string $label, mixed $debug = null): void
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
function greq(string $method, string $url, mixed $json = null, array $headers = [], ?string $raw = null, bool $follow = false, int $timeout = 120): array
{
    $ch = curl_init($url);
    $rh = [];
    $list = [];
    foreach ($headers as $k => $v) {
        $list[] = is_int($k) ? (string) $v : "$k: $v";
    }
    if ($json !== null) {
        $raw = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $list[] = 'Content-Type: application/json';
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_TIMEOUT => $timeout, CURLOPT_HTTPHEADER => $list,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$rh): int {
            $p = strpos($line, ':');
            if ($p !== false) {
                $rh[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
            }
            return strlen($line);
        },
    ]);
    if ($raw !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $raw);
    }
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['status' => $status, 'headers' => $rh, 'body' => (string) $body, 'json' => json_decode((string) $body, true)];
}
function glogin(string $baseUrl, string $password): string
{
    $r = greq('POST', $baseUrl . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $password . '-https://github.com/alist-org/alist')]);
    return (string) ($r['json']['data']['token'] ?? '');
}
function gapi(string $method, string $path, mixed $json = null, array $headers = [], ?string $raw = null): array
{
    global $base, $token;
    $headers['Authorization'] = $token;
    return greq($method, $base . $path, $json, $headers, $raw);
}
function gstate(): array
{
    global $stateFile;
    if (!is_file($stateFile)) {
        return ['objects' => [], 'sessions' => [], 'renew_count' => 0, 'next_id' => 100];
    }
    $d = json_decode((string) @file_get_contents($stateFile), true);
    if (!is_array($d)) {
        return ['objects' => [], 'sessions' => [], 'renew_count' => 0, 'next_id' => 100];
    }
    $d['objects'] = is_array($d['objects'] ?? null) ? $d['objects'] : [];
    $d['sessions'] = is_array($d['sessions'] ?? null) ? $d['sessions'] : [];
    $d['renew_count'] = (int) ($d['renew_count'] ?? 0);
    $d['next_id'] = (int) ($d['next_id'] ?? 100);
    return $d;
}
/** @return array{0:string,1:array<string,mixed>}|null */
function gfindPath(array $objects, string $path): ?array
{
    $path = '/' . trim($path, '/');
    if ($path === '/') {
        return ['root', ['id' => 'root', 'name' => '', 'mimeType' => 'application/vnd.google-apps.folder', 'size' => 0, 'parents' => []]];
    }
    $parent = 'root';
    $cur = null;
    foreach (explode('/', trim($path, '/')) as $seg) {
        $cur = null;
        foreach ($objects as $id => $o) {
            if (in_array($parent, (array) ($o['parents'] ?? []), true) && (string) ($o['name'] ?? '') === $seg) {
                $cur = [(string) $id, $o];
                break;
            }
        }
        if ($cur === null) {
            return null;
        }
        $parent = $cur[0];
    }
    return $cur;
}
function gfile(array $state, string $path): ?string
{
    $found = gfindPath($state['objects'], $path);
    if ($found === null) {
        return null;
    }
    $o = $found[1];
    if (($o['mimeType'] ?? '') === 'application/vnd.google-apps.folder') {
        return null;
    }
    return base64_decode((string) ($o['content'] ?? ''));
}
function gwait(callable $cond, float $timeout = 25.0): bool
{
    $deadline = microtime(true) + $timeout;
    do {
        if ($cond()) {
            return true;
        }
        usleep(150000);
    } while (microtime(true) < $deadline);
    return false;
}
function glist(string $path): array
{
    return gapi('POST', '/api/fs/list', ['path' => $path, 'password' => '', 'refresh' => true, 'page' => 1, 'per_page' => 0]);
}
function gnames(array $resp): array
{
    $names = array_column($resp['json']['data']['content'] ?? [], 'name');
    sort($names);
    return $names;
}
function gcleanupStorages(array $mounts): void
{
    foreach (gapi('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
        if (in_array($s['mount_path'] ?? '', $mounts, true)) {
            gapi('POST', '/api/admin/storage/delete?id=' . $s['id']);
        }
    }
}

$token = glogin($base, $adminPassword);
gcheck($token !== '', 'admin login');
if ($token === '') {
    exit(1);
}
@mkdir($stateDir, 0777, true);
$mounts = ['/gdrive', '/gdrivesub', '/gdrivebad', '/gdrivebad2'];
gcleanupStorages($mounts);
@unlink($stateFile);
gcheck(true, 'reset mock Google Drive state');

$r = gapi('GET', '/api/admin/driver/names');
gcheck(in_array('GoogleDrive', $r['json']['data'] ?? [], true), 'driver/names includes GoogleDrive', $r['json'] ?? $r['body']);

$addition = [
    'root_folder_id' => 'root',
    'refresh_token' => 'REFRESH-TOKEN-A',
    'order_by' => '',
    'order_direction' => 'asc',
    'use_online_api' => true,
    'api_url_address' => $mockBase . '/renewapi',
    'client_id' => '',
    'client_secret' => '',
    'chunk_size' => 1,
    'disable_disk_usage' => false,
    'api_base' => $mockBase,
];
$r = gapi('POST', '/api/admin/storage/create', ['mount_path' => '/gdrive', 'order' => 80, 'driver' => 'GoogleDrive', 'addition' => json_encode($addition), 'disabled' => false]);
$gid = (int) ($r['json']['data']['id'] ?? 0);
$st = gstate();
gcheck(($r['json']['code'] ?? 0) === 200 && $gid > 0 && $st['renew_count'] === 1, 'create GoogleDrive storage; init fetches token via online API', ['resp' => $r['json'] ?? $r['body'], 'renew' => $st['renew_count']]);

echo "== Read / 401 refresh retry ==\n";
$r = glist('/gdrive');
$st = gstate();
gcheck(($r['json']['code'] ?? 0) === 200 && $r['json']['data']['content'] === [] && ($r['json']['data']['provider'] ?? '') === 'GoogleDrive' && $st['renew_count'] === 3, 'first API call gets 401, refreshes token and retries', ['resp' => $r['json'] ?? $r['body'], 'renew' => $st['renew_count']]);

$r = greq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/gdrive/hello.txt'), 'Overwrite' => 'true', 'Content-Type' => 'text/plain'], 'hello google drive');
$st = gstate();
gcheck(($r['json']['code'] ?? 0) === 200 && gfile($st, '/hello.txt') === 'hello google drive', 'small PUT uses resumable session + single PUT', ['resp' => $r['json'] ?? $r['body'], 'sessions' => count($st['sessions'] ?? [])]);

$r = glist('/gdrive');
$items = [];
foreach ($r['json']['data']['content'] ?? [] as $it) {
    $items[$it['name']] = $it;
}
gcheck(($r['json']['code'] ?? 0) === 200 && gnames($r) === ['hello.txt'] && ($items['hello.txt']['size'] ?? -1) === strlen('hello google drive') && ($items['hello.txt']['is_dir'] ?? true) === false, 'list returns uploaded file metadata', $r['json'] ?? $r['body']);

$r = gapi('POST', '/api/fs/get', ['path' => '/gdrive/hello.txt', 'password' => '']);
$g = $r['json']['data'] ?? [];
$rawUrl = (string) ($g['raw_url'] ?? '');
$dl = $rawUrl !== '' ? greq('GET', $rawUrl, null, [], null, true) : null;
gcheck(($r['json']['code'] ?? 0) === 200 && ($g['size'] ?? -1) === strlen('hello google drive') && ($g['provider'] ?? '') === 'GoogleDrive' && $dl !== null && $dl['body'] === 'hello google drive', 'fs/get returns proxied download and content is fetchable', ['resp' => $r['json'] ?? $r['body'], 'raw_url' => $rawUrl]);

echo "== Directories and write operations ==\n";
$r = gapi('POST', '/api/fs/mkdir', ['path' => '/gdrive/docs']);
$st = gstate();
$found = gfindPath($st['objects'], '/docs');
gcheck(($r['json']['code'] ?? 0) === 200 && $found !== null && ($found[1]['mimeType'] ?? '') === 'application/vnd.google-apps.folder', 'fs/mkdir creates folder via files.create', $r['json'] ?? $r['body']);
$r = glist('/gdrive');
gcheck(gnames($r) === ['docs', 'hello.txt'], 'root listing shows docs + hello.txt', $r['json'] ?? $r['body']);

$r = greq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/gdrive/docs/nested.txt'), 'Overwrite' => 'true', 'Content-Type' => 'text/plain'], 'nested gdrive');
$st = gstate();
gcheck(($r['json']['code'] ?? 0) === 200 && gfile($st, '/docs/nested.txt') === 'nested gdrive', 'upload inside subdirectory', $r['json'] ?? $r['body']);
$r = glist('/gdrive/docs');
gcheck(gnames($r) === ['nested.txt'], 'listing subdirectory returns nested.txt', $r['json'] ?? $r['body']);

$r = gapi('POST', '/api/fs/rename', ['path' => '/gdrive/docs/nested.txt', 'name' => 'renamed.txt', 'overwrite' => false]);
$st = gstate();
gcheck(($r['json']['code'] ?? 0) === 200 && gfile($st, '/docs/renamed.txt') === 'nested gdrive' && gfindPath($st['objects'], '/docs/nested.txt') === null, 'fs/rename patches file name', $r['json'] ?? $r['body']);
$r = gapi('POST', '/api/fs/get', ['path' => '/gdrive/docs/nested.txt', 'password' => '']);
gcheck(($r['json']['code'] ?? 0) === 500, 'old path not found after rename', $r['json'] ?? $r['body']);

$r = gapi('POST', '/api/fs/move', ['src_dir' => '/gdrive/docs', 'dst_dir' => '/gdrive', 'names' => ['renamed.txt'], 'overwrite' => true]);
gcheck(($r['json']['code'] ?? 0) === 200 && count($r['json']['data']['tasks'] ?? []) === 1, 'fs/move creates background task for Google Drive move', $r['json'] ?? $r['body']);
$ok = gwait(static fn (): bool => gfile(gstate(), '/renamed.txt') === 'nested gdrive' && gfindPath(gstate()['objects'], '/docs/renamed.txt') === null);
gcheck($ok, 'move task patches parents to move file to root', gfindPath(gstate()['objects'], '/renamed.txt'));
$r = glist('/gdrive');
gcheck(gnames($r) === ['docs', 'hello.txt', 'renamed.txt'], 'root listing shows moved file', $r['json'] ?? $r['body']);

$r = gapi('POST', '/api/fs/rename', ['path' => '/gdrive/docs', 'name' => 'documents', 'overwrite' => false]);
$st = gstate();
gcheck(($r['json']['code'] ?? 0) === 200 && gfindPath($st['objects'], '/documents') !== null && gfindPath($st['objects'], '/docs') === null, 'directory rename patches folder name (children follow by parent id)', $r['json'] ?? $r['body']);

greq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/gdrive/documents/keep.txt'), 'Overwrite' => 'true', 'Content-Type' => 'text/plain'], 'keep gdrive');
$st = gstate();
$docFound = gfindPath($st['objects'], '/documents');
$docId = $docFound !== null ? $docFound[0] : '';

echo "== root_folder_id / chunked upload / details ==\n";
$subAddition = array_merge($addition, ['root_folder_id' => $docId]);
$r = gapi('POST', '/api/admin/storage/create', ['mount_path' => '/gdrivesub', 'order' => 81, 'driver' => 'GoogleDrive', 'addition' => json_encode($subAddition), 'disabled' => false]);
$gsub = (int) ($r['json']['data']['id'] ?? 0);
gcheck(($r['json']['code'] ?? 0) === 200 && $gsub > 0, 'create storage with root_folder_id pointing at documents', $r['json'] ?? $r['body']);
$r = glist('/gdrivesub');
gcheck(($r['json']['code'] ?? 0) === 200 && gnames($r) === ['keep.txt'], 'root_folder_id scopes listing', $r['json'] ?? $r['body']);
$r = gapi('POST', '/api/fs/get', ['path' => '/gdrivesub/keep.txt', 'password' => '']);
$g = $r['json']['data'] ?? [];
$dl = !empty($g['raw_url']) ? greq('GET', (string) $g['raw_url'], null, [], null, true) : null;
gcheck(($r['json']['code'] ?? 0) === 200 && ($g['size'] ?? -1) === strlen('keep gdrive') && $dl !== null && $dl['body'] === 'keep gdrive', 'root_folder_id object download works', $r['json'] ?? $r['body']);

$big = str_repeat('B', 1024 * 1024) . 'TAILG';
$r = greq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/gdrive/big.bin'), 'Overwrite' => 'true', 'Content-Type' => 'application/octet-stream'], $big, false, 180);
$st = gstate();
$storedBig = gfile($st, '/big.bin');
gcheck(($r['json']['code'] ?? 0) === 200 && $storedBig !== null && strlen($storedBig) === strlen($big) && str_ends_with($storedBig, 'TAILG') && ($st['sessions'] ?? []) === [], 'upload >= chunk_size uses Content-Range chunks (308 then 200)', ['resp' => $r['json'] ?? $r['body'], 'len' => $storedBig !== null ? strlen($storedBig) : null, 'sessions' => count($st['sessions'] ?? [])]);
$r = gapi('POST', '/api/fs/get', ['path' => '/gdrive/big.bin', 'password' => '']);
$g = $r['json']['data'] ?? [];
$dl = !empty($g['raw_url']) ? greq('GET', (string) $g['raw_url'], null, [], null, true, 180) : null;
gcheck(($r['json']['code'] ?? 0) === 200 && ($g['size'] ?? -1) === strlen($big) && $dl !== null && md5($dl['body']) === md5($big), 'chunk-uploaded file downloads intact', ['status' => $dl['status'] ?? null, 'len' => isset($dl['body']) ? strlen($dl['body']) : null]);

$r = gapi('POST', '/api/fs/remove', ['dir' => '/gdrive', 'names' => ['hello.txt', 'documents']]);
$st = gstate();
gcheck(($r['json']['code'] ?? 0) === 200 && gfindPath($st['objects'], '/hello.txt') === null && gfindPath($st['objects'], '/documents/keep.txt') === null && gfindPath($st['objects'], '/renamed.txt') !== null && gfindPath($st['objects'], '/big.bin') !== null, 'delete removes file and folder subtree, keeps siblings', ['resp' => $r['json'] ?? $r['body'], 'keys' => array_keys($st['objects'])]);

$badAddition = array_merge($addition, ['use_online_api' => false, 'client_id' => '', 'client_secret' => '']);
$r = gapi('POST', '/api/admin/storage/create', ['mount_path' => '/gdrivebad', 'order' => 82, 'driver' => 'GoogleDrive', 'addition' => json_encode($badAddition), 'disabled' => false]);
gcheck(($r['json']['code'] ?? 0) === 500 && str_contains((string) ($r['json']['message'] ?? ''), 'ClientID'), 'local OAuth mode requires client id/secret', $r['json'] ?? $r['body']);

$badAddition2 = array_merge($addition, ['refresh_token' => 'WRONG-REFRESH']);
$r = gapi('POST', '/api/admin/storage/create', ['mount_path' => '/gdrivebad2', 'order' => 83, 'driver' => 'GoogleDrive', 'addition' => json_encode($badAddition2), 'disabled' => false]);
gcheck(($r['json']['code'] ?? 0) === 500 && str_contains((string) ($r['json']['message'] ?? ''), 'invalid refresh token'), 'bad refresh token rejected during init', $r['json'] ?? $r['body']);

require_once __DIR__ . '/../src/autoload.php';
$driver = new \OpenList\Driver\GoogleDriveDriver();
$driver->init(['addition' => json_encode($addition)]);
$details = $driver->details();
gcheck(is_array($details) && ($details['total_space'] ?? 0) === 10 * 1024 * 1024 * 1024 && ($details['used_space'] ?? 0) > 0, 'driver details() returns quota from about', $details);

gcleanupStorages($mounts);
gcheck(true, 'cleanup storages');
@unlink($stateFile);
echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
