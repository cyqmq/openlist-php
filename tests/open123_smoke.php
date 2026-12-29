<?php

declare(strict_types=1);

/**
 * End-to-end test for the 123 Open driver against tests/mock_123open.php.
 *
 * Usage: php tests/open123_smoke.php [base] [admin_password] [mock_base]
 * Defaults: http://127.0.0.1:5245 admin123 http://127.0.0.1:5253
 * Mock state dir comes from MOCK_123OPEN_STATE (default sys temp/openlist-php-mock-123open).
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$mockBase = rtrim($argv[3] ?? 'http://127.0.0.1:5253', '/');
$stateDir = getenv('MOCK_123OPEN_STATE') ?: (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-mock-123open');
$stateFile = $stateDir . DIRECTORY_SEPARATOR . 'state.json';

$passed = 0;
$failed = 0;
function tcheck(bool $cond, string $label, mixed $debug = null): void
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
function treq(string $method, string $url, mixed $json = null, array $headers = [], ?string $raw = null, bool $follow = false): array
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
        CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => $list,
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
function tlogin(string $baseUrl, string $password): string
{
    $r = treq('POST', $baseUrl . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $password . '-https://github.com/alist-org/alist')]);
    return (string) ($r['json']['data']['token'] ?? '');
}
function tapi(string $method, string $path, mixed $json = null, array $headers = [], ?string $raw = null): array
{
    global $base, $token;
    $headers['Authorization'] = $token;
    return treq($method, $base . $path, $json, $headers, $raw);
}
function tstate(): array
{
    global $stateFile;
    if (!is_file($stateFile)) {
        return ['objects' => [], 'uploads' => [], 'renew_count' => 0, 'next_id' => 100];
    }
    $d = json_decode((string) @file_get_contents($stateFile), true);
    if (!is_array($d)) {
        return ['objects' => [], 'uploads' => [], 'renew_count' => 0, 'next_id' => 100];
    }
    $d['objects'] = is_array($d['objects'] ?? null) ? $d['objects'] : [];
    $d['uploads'] = is_array($d['uploads'] ?? null) ? $d['uploads'] : [];
    $d['renew_count'] = (int) ($d['renew_count'] ?? 0);
    $d['next_id'] = (int) ($d['next_id'] ?? 100);
    return $d;
}
/** @return array<string,mixed>|null */
function tfindPath(array $objects, string $path): ?array
{
    $path = '/' . trim($path, '/');
    if ($path === '/') {
        return ['fileId' => 0, 'filename' => '', 'type' => 1, 'size' => 0];
    }
    $parent = 0;
    $cur = null;
    foreach (explode('/', trim($path, '/')) as $seg) {
        $cur = null;
        foreach ($objects as $o) {
            if ((int) ($o['parentFileId'] ?? 0) === $parent && (string) ($o['filename'] ?? '') === $seg && (int) ($o['trashed'] ?? 0) === 0) {
                $cur = $o;
                break;
            }
        }
        if ($cur === null) {
            return null;
        }
        $parent = (int) $cur['fileId'];
    }
    return $cur;
}
function tfile(array $state, string $path): ?string
{
    $o = tfindPath($state['objects'], $path);
    if ($o === null || (int) ($o['type'] ?? 2) !== 2) {
        return null;
    }
    return base64_decode((string) ($o['content'] ?? ''));
}
function twait(callable $cond, float $timeout = 25.0): bool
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
function tlist(string $path): array
{
    return tapi('POST', '/api/fs/list', ['path' => $path, 'password' => '', 'refresh' => true, 'page' => 1, 'per_page' => 0]);
}
function tnames(array $resp): array
{
    $names = array_column($resp['json']['data']['content'] ?? [], 'name');
    sort($names);
    return $names;
}
function tcleanupStorages(array $mounts): void
{
    foreach (tapi('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
        if (in_array($s['mount_path'] ?? '', $mounts, true)) {
            tapi('POST', '/api/admin/storage/delete?id=' . $s['id']);
        }
    }
}

$token = tlogin($base, $adminPassword);
tcheck($token !== '', 'admin login');
if ($token === '') {
    exit(1);
}
@mkdir($stateDir, 0777, true);
@unlink($stateFile);
$mounts = ['/123open', '/123sub', '/123direct', '/123bad', '/123bad2'];
tcleanupStorages($mounts);
@unlink($stateFile);
tcheck(true, 'reset mock 123 Open state');

$r = tapi('GET', '/api/admin/driver/names');
tcheck(in_array('123 Open', $r['json']['data'] ?? [], true), 'driver/names includes "123 Open"', $r['json'] ?? $r['body']);

$addition = [
    'root_folder_id' => '0',
    'ClientID' => '',
    'ClientSecret' => '',
    'AccessToken' => '',
    'RefreshToken' => 'REFRESH-TOKEN-A',
    'use_online_api' => true,
    'api_url_address' => $mockBase . '/renewapi',
    'UploadThread' => 3,
    'DirectLink' => false,
    'DirectLinkPrivateKey' => '',
    'DirectLinkValidDuration' => 30,
    'api_base' => $mockBase,
];
$r = tapi('POST', '/api/admin/storage/create', ['mount_path' => '/123open', 'order' => 70, 'driver' => '123 Open', 'addition' => json_encode($addition), 'disabled' => false]);
$tid = (int) ($r['json']['data']['id'] ?? 0);
$st = tstate();
tcheck(($r['json']['code'] ?? 0) === 200 && $tid > 0 && $st['renew_count'] === 1, 'create 123 Open storage; init fetches token via online API', ['resp' => $r['json'] ?? $r['body'], 'renew' => $st['renew_count']]);

echo "== Read / 401 refresh retry ==\n";
$r = tlist('/123open');
$st = tstate();
tcheck(($r['json']['code'] ?? 0) === 200 && $r['json']['data']['content'] === [] && ($r['json']['data']['provider'] ?? '') === '123 Open' && $st['renew_count'] === 3, 'first API call gets code 401, force refreshes token and retries', ['resp' => $r['json'] ?? $r['body'], 'renew' => $st['renew_count']]);

$r = treq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/123open/hello.txt'), 'Overwrite' => 'true', 'Content-Type' => 'text/plain'], 'hello 123 open');
$st = tstate();
tcheck(($r['json']['code'] ?? 0) === 200 && tfile($st, '/hello.txt') === 'hello 123 open' && ($st['uploads'] ?? []) === [], 'PUT uploads via create + multipart slices (2 slices at 8 bytes) + complete', ['resp' => $r['json'] ?? $r['body'], 'path' => tfindPath($st['objects'], '/hello.txt'), 'uploads' => count($st['uploads'] ?? [])]);

$r = tlist('/123open');
$items = [];
foreach ($r['json']['data']['content'] ?? [] as $it) {
    $items[$it['name']] = $it;
}
tcheck(($r['json']['code'] ?? 0) === 200 && tnames($r) === ['hello.txt'] && ($items['hello.txt']['size'] ?? -1) === strlen('hello 123 open') && ($items['hello.txt']['is_dir'] ?? true) === false, 'list returns uploaded file metadata', $r['json'] ?? $r['body']);

$r = tapi('POST', '/api/fs/get', ['path' => '/123open/hello.txt', 'password' => '']);
$g = $r['json']['data'] ?? [];
$rawUrl = (string) ($g['raw_url'] ?? '');
$dl = $rawUrl !== '' ? treq('GET', $rawUrl, null, [], null, true) : null;
tcheck(($r['json']['code'] ?? 0) === 200 && ($g['size'] ?? -1) === strlen('hello 123 open') && ($g['provider'] ?? '') === '123 Open' && $dl !== null && $dl['body'] === 'hello 123 open', 'fs/get returns download link and content is fetchable', ['resp' => $r['json'] ?? $r['body'], 'raw_url' => $rawUrl, 'dl' => $dl]);

echo "== Directories and write operations ==\n";
$r = tapi('POST', '/api/fs/mkdir', ['path' => '/123open/docs']);
$st = tstate();
tcheck(($r['json']['code'] ?? 0) === 200 && tfindPath($st['objects'], '/docs') !== null && (int) (tfindPath($st['objects'], '/docs')['type'] ?? 0) === 1, 'fs/mkdir creates directory via /upload/v1/file/mkdir', $r['json'] ?? $r['body']);
$r = tlist('/123open');
tcheck(tnames($r) === ['docs', 'hello.txt'], 'root listing shows docs + hello.txt', $r['json'] ?? $r['body']);

$r = treq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/123open/docs/nested.txt'), 'Overwrite' => 'true', 'Content-Type' => 'text/plain'], 'nested 123 open');
$st = tstate();
tcheck(($r['json']['code'] ?? 0) === 200 && tfile($st, '/docs/nested.txt') === 'nested 123 open', 'upload inside subdirectory', $r['json'] ?? $r['body']);
$r = tlist('/123open/docs');
tcheck(tnames($r) === ['nested.txt'], 'listing subdirectory returns nested.txt', $r['json'] ?? $r['body']);

$r = tapi('POST', '/api/fs/rename', ['path' => '/123open/docs/nested.txt', 'name' => 'renamed.txt', 'overwrite' => false]);
$st = tstate();
tcheck(($r['json']['code'] ?? 0) === 200 && tfile($st, '/docs/renamed.txt') === 'nested 123 open' && tfindPath($st['objects'], '/docs/nested.txt') === null, 'fs/rename updates file name by id', ['resp' => $r['json'] ?? $r['body']]);
$r = tapi('POST', '/api/fs/get', ['path' => '/123open/docs/nested.txt', 'password' => '']);
tcheck(($r['json']['code'] ?? 0) === 500, 'old path not found after rename', $r['json'] ?? $r['body']);

$r = tapi('POST', '/api/fs/copy', ['src_dir' => '/123open/docs', 'dst_dir' => '/123open', 'names' => ['renamed.txt'], 'overwrite' => true, 'skip_existing' => false, 'merge' => false]);
tcheck(($r['json']['code'] ?? 0) === 200 && count($r['json']['data']['tasks'] ?? []) === 1, 'fs/copy creates background task for 123 file copy', $r['json'] ?? $r['body']);
$ok = twait(static fn (): bool => tfile(tstate(), '/renamed.txt') === 'nested 123 open');
tcheck($ok, 'copy task materialises /renamed.txt via rapid reuse create', tfindPath(tstate()['objects'], '/renamed.txt'));
$r = tlist('/123open');
tcheck(tnames($r) === ['docs', 'hello.txt', 'renamed.txt'], 'root listing shows copied file', $r['json'] ?? $r['body']);

$r = tapi('POST', '/api/fs/remove', ['dir' => '/123open', 'names' => ['renamed.txt']]);
tcheck(($r['json']['code'] ?? 0) === 200 && tfindPath(tstate()['objects'], '/renamed.txt') === null, 'fs/remove trashes file', $r['json'] ?? $r['body']);
$r = tapi('POST', '/api/fs/move', ['src_dir' => '/123open/docs', 'dst_dir' => '/123open', 'names' => ['renamed.txt'], 'overwrite' => true]);
tcheck(($r['json']['code'] ?? 0) === 200 && count($r['json']['data']['tasks'] ?? []) === 1, 'fs/move creates background task for 123 move', $r['json'] ?? $r['body']);
$ok = twait(static fn (): bool => tfile(tstate(), '/renamed.txt') === 'nested 123 open' && tfindPath(tstate()['objects'], '/docs/renamed.txt') === null);
tcheck($ok, 'move task moves file by id to destination folder', tfindPath(tstate()['objects'], '/renamed.txt'));

echo "== Directory rename / root_folder_id / direct link / remove ==\n";
treq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/123open/docs/keep.txt'), 'Overwrite' => 'true', 'Content-Type' => 'text/plain'], 'keep me');
$r = tapi('POST', '/api/fs/rename', ['path' => '/123open/docs', 'name' => 'documents', 'overwrite' => false]);
$st = tstate();
tcheck(($r['json']['code'] ?? 0) === 200 && tfile($st, '/documents/keep.txt') === 'keep me' && tfindPath($st['objects'], '/docs/keep.txt') === null, 'directory rename updates folder name (children follow by parent id)', $r['json'] ?? $r['body']);
$r = tlist('/123open');
tcheck(tnames($r) === ['documents', 'hello.txt', 'renamed.txt'], 'root listing reflects renamed directory', $r['json'] ?? $r['body']);

$docInfo = tfindPath(tstate()['objects'], '/documents');
$docId = (string) ($docInfo['fileId'] ?? '0');
$subAddition = array_merge($addition, ['root_folder_id' => $docId]);
$r = tapi('POST', '/api/admin/storage/create', ['mount_path' => '/123sub', 'order' => 71, 'driver' => '123 Open', 'addition' => json_encode($subAddition), 'disabled' => false]);
$tsub = (int) ($r['json']['data']['id'] ?? 0);
tcheck(($r['json']['code'] ?? 0) === 200 && $tsub > 0, 'create storage with root_folder_id pointing at documents', $r['json'] ?? $r['body']);
$r = tlist('/123sub');
tcheck(($r['json']['code'] ?? 0) === 200 && tnames($r) === ['keep.txt'], 'root_folder_id scopes listing', $r['json'] ?? $r['body']);
$r = tapi('POST', '/api/fs/get', ['path' => '/123sub/keep.txt', 'password' => '']);
$g = $r['json']['data'] ?? [];
$dl = !empty($g['raw_url']) ? treq('GET', (string) $g['raw_url'], null, [], null, true) : null;
tcheck(($r['json']['code'] ?? 0) === 200 && ($g['size'] ?? -1) === strlen('keep me') && $dl !== null && $dl['body'] === 'keep me', 'root_folder_id object download works', $r['json'] ?? $r['body']);

$directAddition = array_merge($addition, ['root_folder_id' => $docId, 'DirectLink' => true, 'DirectLinkPrivateKey' => 'secret-key-123', 'DirectLinkValidDuration' => 5]);
$r = tapi('POST', '/api/admin/storage/create', ['mount_path' => '/123direct', 'order' => 72, 'driver' => '123 Open', 'addition' => json_encode($directAddition), 'disabled' => false]);
$tdirect = (int) ($r['json']['data']['id'] ?? 0);
tcheck(($r['json']['code'] ?? 0) === 200 && $tdirect > 0, 'create storage with DirectLink + private key signing', $r['json'] ?? $r['body']);
$r = tapi('POST', '/api/fs/get', ['path' => '/123direct/keep.txt', 'password' => '']);
$g = $r['json']['data'] ?? [];
$dl = !empty($g['raw_url']) ? treq('GET', (string) $g['raw_url'], null, [], null, true) : null;
tcheck(($r['json']['code'] ?? 0) === 200 && ($g['size'] ?? -1) === strlen('keep me') && $dl !== null && $dl['body'] === 'keep me', 'DirectLink storage still downloads through proxy with auth_key', $r['json'] ?? $r['body']);
require_once __DIR__ . '/../src/autoload.php';
$directDriver = new \OpenList\Driver\Open123Driver();
$directDriver->init(['addition' => json_encode($directAddition)]);
$directObj = $directDriver->get('/keep.txt');
$directLink = $directDriver->link('/keep.txt', $directObj);
$raw = (string) ($directLink['url'] ?? '');
parse_str((string) parse_url($raw, PHP_URL_QUERY), $q);
$authKey = (string) ($q['auth_key'] ?? '');
$parts = explode('-', $authKey);
$expectedAuth = '';
if (count($parts) === 4) {
    $uid = (int) $parts[2];
    $originPath = (string) parse_url($raw, PHP_URL_PATH);
    $expectedAuth = $parts[0] . '-' . $parts[1] . '-' . $parts[2] . '-' . md5($originPath . '-' . $parts[0] . '-' . $parts[1] . '-' . $uid . '-' . 'secret-key-123');
}
tcheck($authKey !== '' && $authKey === $expectedAuth && (int) ($parts[2] ?? 0) === 12345, 'DirectLink auth_key MD5 signature matches upstream format', ['raw' => $raw, 'auth' => $authKey, 'expected' => $expectedAuth]);

$r = tapi('POST', '/api/fs/remove', ['dir' => '/123open', 'names' => ['hello.txt', 'documents']]);
$st = tstate();
tcheck(($r['json']['code'] ?? 0) === 200 && tfindPath($st['objects'], '/hello.txt') === null && tfindPath($st['objects'], '/documents/keep.txt') === null && tfindPath($st['objects'], '/renamed.txt') !== null, 'trash removes file and directory recursively, keeps sibling', ['resp' => $r['json'] ?? $r['body'], 'keys' => array_keys($st['objects'])]);

echo "== Error cases + details ==\n";
$badAddition = array_merge($addition, ['use_online_api' => false, 'ClientID' => '', 'ClientSecret' => '', 'AccessToken' => '', 'RefreshToken' => '']);
$r = tapi('POST', '/api/admin/storage/create', ['mount_path' => '/123bad', 'order' => 73, 'driver' => '123 Open', 'addition' => json_encode($badAddition), 'disabled' => false]);
tcheck(($r['json']['code'] ?? 0) === 500 && str_contains(strtolower((string) ($r['json']['message'] ?? '')), 'authentication'), 'no credentials fails init with authentication error', $r['json'] ?? $r['body']);

$badAddition2 = array_merge($addition, ['RefreshToken' => 'WRONG-REFRESH']);
$r = tapi('POST', '/api/admin/storage/create', ['mount_path' => '/123bad2', 'order' => 74, 'driver' => '123 Open', 'addition' => json_encode($badAddition2), 'disabled' => false]);
tcheck(($r['json']['code'] ?? 0) === 500 && str_contains((string) ($r['json']['message'] ?? ''), 'invalid refresh token'), 'bad refresh token rejected during init', $r['json'] ?? $r['body']);

require_once __DIR__ . '/../src/autoload.php';
$driver = new \OpenList\Driver\Open123Driver();
$driver->init(['addition' => json_encode($addition)]);
$details = $driver->details();
tcheck(is_array($details) && ($details['total_space'] ?? 0) === 10 * 1024 * 1024 * 1024 && ($details['used_space'] ?? 0) > 0, 'driver details() returns quota from user/info', $details);

tcleanupStorages($mounts);
tcheck(true, 'cleanup storages');
@unlink($stateFile);
echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
