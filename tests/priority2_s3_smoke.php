<?php

declare(strict_types=1);

/**
 * End-to-end test for the S3 storage driver against tests/mock_s3.php.
 *
 * Usage:
 *   php tests/priority2_s3_smoke.php [base] [admin_password]
 * Defaults: http://127.0.0.1:5245 admin123
 * The mock S3 server is expected at http://127.0.0.1:5249 and shares the state
 * directory from MOCK_S3_STATE (default sys_get_temp_dir()/openlist-php-mock-s3).
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$mockBase = 'http://127.0.0.1:5249';
$stateDir = getenv('MOCK_S3_STATE') ?: (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-mock-s3');
$stateFile = $stateDir . DIRECTORY_SEPARATOR . 'objects.json';
$logFile = $stateDir . DIRECTORY_SEPARATOR . 'requests.log';

$passed = 0;
$failed = 0;
function scheck(bool $cond, string $label, mixed $debug = null): void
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
function sreq(string $method, string $url, mixed $json = null, array $headers = [], ?string $raw = null, bool $follow = false): array
{
    $ch = curl_init($url);
    $rh = [];
    $h = $headers;
    foreach ($h as $k => $v) {
        $h[$k] = is_int($k) ? (string) $v : "$k: $v";
    }
    if ($json !== null) {
        $raw = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $h[] = 'Content-Type: application/json';
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $h,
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
function slogin(string $baseUrl, string $password): string
{
    $r = sreq('POST', $baseUrl . '/api/auth/login/hash', ['username' => 'admin', 'password' => hash('sha256', $password . '-https://github.com/alist-org/alist')]);
    return (string) ($r['json']['data']['token'] ?? '');
}
$token = slogin($base, $adminPassword);
scheck($token !== '', 'admin login');
if ($token === '') {
    exit(1);
}
function sapi(string $method, string $path, mixed $json = null, array $headers = [], ?string $raw = null): array
{
    global $base, $token;
    $headers['Authorization'] = $token;
    return sreq($method, $base . $path, $json, $headers, $raw);
}
function sstate(): array
{
    global $stateFile;
    if (!is_file($stateFile)) {
        return [];
    }
    $d = json_decode((string) @file_get_contents($stateFile), true);
    return is_array($d['objects'] ?? null) ? $d['objects'] : [];
}
function sfullstate(): array
{
    global $stateFile;
    if (!is_file($stateFile)) {
        return [];
    }
    $d = json_decode((string) @file_get_contents($stateFile), true);
    return is_array($d) ? $d : [];
}
function swait(callable $cond, float $timeout = 25.0): bool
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
function slist(string $path): array
{
    $r = sapi('POST', '/api/fs/list', ['path' => $path, 'password' => '', 'refresh' => false, 'page' => 1, 'per_page' => 0]);
    return $r;
}
function snames(array $listResp): array
{
    $names = [];
    foreach ($listResp['json']['data']['content'] ?? [] as $it) {
        $names[] = $it['name'];
    }
    sort($names);
    return $names;
}
function sdeleteStorages(array $mounts): void
{
    foreach (sapi('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
        if (in_array($s['mount_path'] ?? '', $mounts, true)) {
            sapi('POST', '/api/admin/storage/delete?id=' . $s['id']);
        }
    }
}

// Reset mock state before tests.
@mkdir($stateDir, 0777, true);
@unlink($stateFile);
@unlink($logFile);

$mounts = ['/s3', '/s3v2', '/s3sub', '/s3custom', '/s3disp', '/s3bad', '/s3mp'];
sdeleteStorages($mounts);
scheck(true, 'reset mock S3 state');

$r = sapi('GET', '/api/admin/driver/names');
scheck(in_array('S3', $r['json']['data'] ?? [], true), 'driver/names includes S3', $r['json'] ?? $r['body']);

$baseAddition = [
    'root_folder_path' => '/',
    'bucket' => 'test-bucket',
    'endpoint' => $mockBase,
    'region' => 'us-east-1',
    'access_key_id' => 'AKTEST',
    'secret_access_key' => 'SECRETKEY123',
    'session_token' => '',
    'custom_host' => '',
    'enable_custom_host_presign' => false,
    'sign_url_expire' => 1,
    'placeholder' => '',
    'force_path_style' => true,
    'list_object_version' => 'v1',
    'remove_bucket' => false,
    'add_filename_to_disposition' => false,
    'enable_direct_upload' => false,
    'direct_upload_host' => '',
    'user_agent' => 'OpenList-PHP-Test',
];
$r = sapi('POST', '/api/admin/storage/create', ['mount_path' => '/s3', 'order' => 20, 'driver' => 'S3', 'addition' => json_encode($baseAddition), 'disabled' => false]);
$s3id = (int) ($r['json']['data']['id'] ?? 0);
scheck(($r['json']['code'] ?? 0) === 200 && $s3id > 0, 'create S3 storage /s3 (v1, path-style)', $r['json'] ?? $r['body']);

echo "== Basic bucket operations (v1) ==\n";
$r = slist('/s3');
scheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['content'] ?? null) === [] && ($r['json']['data']['provider'] ?? '') === 'S3', 'empty S3 listing identifies provider S3', $r['json'] ?? $r['body']);

$hello = 'hello from s3 driver';
$r = sreq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/s3/hello.txt'), 'Overwrite' => 'true', 'Content-Type' => 'text/plain'], $hello);
$st = sstate();
scheck(($r['json']['code'] ?? 0) === 200 && isset($st['hello.txt']) && base64_decode((string) $st['hello.txt']['data']) === $hello && $st['hello.txt']['size'] === strlen($hello), 'PUT upload stores hello.txt in mock S3 bucket', $r['json'] ?? $r['body']);

$r = sapi('POST', '/api/fs/get', ['path' => '/s3/hello.txt', 'password' => '']);
$g = $r['json']['data'] ?? [];
scheck(($r['json']['code'] ?? 0) === 200 && ($g['size'] ?? -1) === strlen($hello) && ($g['provider'] ?? '') === 'S3' && !empty($g['raw_url']), 'fs/get returns S3 object with presigned raw_url', $r['json'] ?? $r['body']);
$rawUrl = (string) ($g['raw_url'] ?? '');
scheck(str_contains($rawUrl, 'X-Amz-Signature=') && str_contains($rawUrl, 'X-Amz-Credential=AKTEST%2F') && str_contains($rawUrl, 'response-content-disposition='), 'presigned URL carries SigV4 + disposition parameters', $rawUrl);
$dl = sreq('GET', $rawUrl);
scheck($dl['status'] === 200 && $dl['body'] === $hello && str_contains(strtolower((string) ($dl['headers']['content-disposition'] ?? '')), "filename*=utf-8''hello.txt"), 'presigned URL downloads content with Content-Disposition', $dl);

$r = slist('/s3');
$items = [];
foreach ($r['json']['data']['content'] ?? [] as $it) {
    $items[$it['name']] = $it;
}
scheck(snames($r) === ['hello.txt'] && ($items['hello.txt']['is_dir'] ?? true) === false && ($items['hello.txt']['size'] ?? -1) === strlen($hello), 'fs/list shows hello.txt with size and type', $r['json'] ?? $r['body']);

echo "== Directories and nested files ==\n";
$r = sapi('POST', '/api/fs/mkdir', ['path' => '/s3/docs']);
$st = sstate();
scheck(($r['json']['code'] ?? 0) === 200 && isset($st['docs/.openlist']) && $st['docs/.openlist']['size'] === 0, 'fs/mkdir creates placeholder object docs/.openlist', $r['json'] ?? $r['body']);

$r = slist('/s3');
$items = [];
foreach ($r['json']['data']['content'] ?? [] as $it) {
    $items[$it['name']] = $it;
}
scheck(snames($r) === ['docs', 'hello.txt'] && ($items['docs']['is_dir'] ?? false) === true, 'root listing shows docs directory and hides placeholder', $r['json'] ?? $r['body']);

$nested = 'nested content in docs';
$r = sreq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/s3/docs/nested.txt'), 'Overwrite' => 'true', 'Content-Type' => 'text/plain'], $nested);
scheck(($r['json']['code'] ?? 0) === 200 && (sstate()['docs/nested.txt']['size'] ?? -1) === strlen($nested), 'upload into nested directory', $r['json'] ?? $r['body']);

$r = slist('/s3/docs');
scheck(($r['json']['code'] ?? 0) === 200 && snames($r) === ['nested.txt'] && (($r['json']['data']['content'][0]['size'] ?? -1) === strlen($nested)), 'nested listing shows only nested.txt (placeholder hidden)', $r['json'] ?? $r['body']);

$r = sapi('POST', '/api/fs/get', ['path' => '/s3/docs', 'password' => '']);
scheck(($r['json']['code'] ?? 0) === 200 && ($r['json']['data']['is_dir'] ?? false) === true, 'fs/get detects directory via prefix listing', $r['json'] ?? $r['body']);

echo "== ListObjects v2 + root_folder_path ==\n";
$v2Addition = array_merge($baseAddition, ['list_object_version' => 'v2']);
$r = sapi('POST', '/api/admin/storage/create', ['mount_path' => '/s3v2', 'order' => 21, 'driver' => 'S3', 'addition' => json_encode($v2Addition), 'disabled' => false]);
$s3v2id = (int) ($r['json']['data']['id'] ?? 0);
scheck(($r['json']['code'] ?? 0) === 200 && $s3v2id > 0, 'create S3 storage /s3v2 with list_object_version=v2', $r['json'] ?? $r['body']);
$r = slist('/s3v2');
scheck(($r['json']['code'] ?? 0) === 200 && snames($r) === ['docs', 'hello.txt'], 'v2 listing returns docs + hello.txt', $r['json'] ?? $r['body']);
$r = slist('/s3v2/docs');
scheck(($r['json']['code'] ?? 0) === 200 && snames($r) === ['nested.txt'], 'v2 nested listing works', $r['json'] ?? $r['body']);
$r = sapi('POST', '/api/fs/get', ['path' => '/s3v2/hello.txt', 'password' => '']);
$g = $r['json']['data'] ?? [];
scheck(($r['json']['code'] ?? 0) === 200 && ($g['size'] ?? -1) === strlen($hello), 'v2 fs/get returns object', $r['json'] ?? $r['body']);
$log = is_file($logFile) ? (string) file_get_contents($logFile) : '';
scheck(str_contains($log, 'list-type=2'), 'mock log recorded ListObjects v2 requests', $log);

$subAddition = array_merge($baseAddition, ['root_folder_path' => '/docs']);
$r = sapi('POST', '/api/admin/storage/create', ['mount_path' => '/s3sub', 'order' => 22, 'driver' => 'S3', 'addition' => json_encode($subAddition), 'disabled' => false]);
$s3subid = (int) ($r['json']['data']['id'] ?? 0);
scheck(($r['json']['code'] ?? 0) === 200 && $s3subid > 0, 'create S3 storage /s3sub with root_folder_path=/docs', $r['json'] ?? $r['body']);
$r = slist('/s3sub');
scheck(($r['json']['code'] ?? 0) === 200 && snames($r) === ['nested.txt'], 'root_folder_path prefixes all keys', $r['json'] ?? $r['body']);
$r = sapi('POST', '/api/fs/get', ['path' => '/s3sub/nested.txt', 'password' => '']);
$g = $r['json']['data'] ?? [];
$d = !empty($g['raw_url']) ? sreq('GET', (string) $g['raw_url']) : null;
scheck(($r['json']['code'] ?? 0) === 200 && ($g['size'] ?? -1) === strlen($nested) && $d !== null && $d['body'] === $nested && !isset(sstate()['nested.txt']), 'root_folder_path object read/download uses docs/nested.txt', $r['json'] ?? $r['body']);

echo "== Rename, copy, move, remove ==\n";
$r = sapi('POST', '/api/fs/rename', ['path' => '/s3/docs/nested.txt', 'name' => 'renamed.txt', 'overwrite' => false]);
$st = sstate();
scheck(($r['json']['code'] ?? 0) === 200 && isset($st['docs/renamed.txt']) && !isset($st['docs/nested.txt']) && base64_decode((string) $st['docs/renamed.txt']['data']) === $nested, 'fs/rename copies object then deletes old key', $r['json'] ?? $r['body']);
$r = sapi('POST', '/api/fs/get', ['path' => '/s3/docs/nested.txt', 'password' => '']);
scheck(($r['json']['code'] ?? 0) === 500, 'old key returns 500/object not found after rename', $r['json'] ?? $r['body']);

// file copy via async task
$r = sapi('POST', '/api/fs/copy', ['src_dir' => '/s3/docs', 'dst_dir' => '/s3', 'names' => ['renamed.txt'], 'overwrite' => true, 'skip_existing' => false, 'merge' => false]);
scheck(($r['json']['code'] ?? 0) === 200 && count($r['json']['data']['tasks'] ?? []) === 1, 'fs/copy creates a background task for S3 file copy', $r['json'] ?? $r['body']);
$ok = swait(static fn (): bool => isset(sstate()['renamed.txt']) && base64_decode((string) (sstate()['renamed.txt']['data'] ?? '')) === $nested);
scheck($ok, 'copy task materialises /s3/renamed.txt', sstate());
$r = sapi('POST', '/api/fs/get', ['path' => '/s3/renamed.txt', 'password' => '']);
$g = $r['json']['data'] ?? [];
$d = !empty($g['raw_url']) ? sreq('GET', (string) $g['raw_url']) : null;
scheck(($r['json']['code'] ?? 0) === 200 && $d !== null && $d['body'] === $nested, 'copied file is downloadable via presigned URL', $r['json'] ?? $r['body']);

// directory copy
$r = sapi('POST', '/api/fs/mkdir', ['path' => '/s3/backup']);
scheck(($r['json']['code'] ?? 0) === 200 && isset(sstate()['backup/.openlist']), 'mkdir /s3/backup', $r['json'] ?? $r['body']);
$r = sapi('POST', '/api/fs/copy', ['src_dir' => '/s3', 'dst_dir' => '/s3/backup', 'names' => ['docs'], 'overwrite' => true, 'skip_existing' => false, 'merge' => false]);
scheck(($r['json']['code'] ?? 0) === 200 && count($r['json']['data']['tasks'] ?? []) === 1, 'fs/copy creates task for directory copy', $r['json'] ?? $r['body']);
$ok = swait(static fn (): bool => isset(sstate()['backup/docs/renamed.txt'], sstate()['backup/docs/.openlist']));
scheck($ok, 'directory copy task creates backup/docs/renamed.txt and placeholder', sstate());
$r = slist('/s3/backup/docs');
scheck(($r['json']['code'] ?? 0) === 200 && snames($r) === ['renamed.txt'], 'copied directory lists contents', $r['json'] ?? $r['body']);

// directory rename (copyDir + removeDir)
$r = sapi('POST', '/api/fs/rename', ['path' => '/s3/docs', 'name' => 'documents', 'overwrite' => false]);
$st = sstate();
$docsKeys = array_values(array_filter(array_keys($st), static fn (string $k): bool => str_starts_with($k, 'docs/')));
scheck(($r['json']['code'] ?? 0) === 200 && isset($st['documents/renamed.txt'], $st['documents/.openlist']) && $docsKeys === [], 'directory rename copies subtree and removes old keys', ['keys' => array_keys($st), 'resp' => $r['json'] ?? $r['body']]);
$r = slist('/s3');
scheck(($r['json']['code'] ?? 0) === 200 && snames($r) === ['backup', 'documents', 'hello.txt', 'renamed.txt'], 'root listing reflects renamed directory', $r['json'] ?? $r['body']);

// move file
$r = sapi('POST', '/api/fs/remove', ['dir' => '/s3', 'names' => ['renamed.txt']]);
scheck(($r['json']['code'] ?? 0) === 200 && !isset(sstate()['renamed.txt']), 'fs/remove deletes S3 file', $r['json'] ?? $r['body']);
$r = sapi('POST', '/api/fs/move', ['src_dir' => '/s3/documents', 'dst_dir' => '/s3', 'names' => ['renamed.txt'], 'overwrite' => true]);
scheck(($r['json']['code'] ?? 0) === 200 && count($r['json']['data']['tasks'] ?? []) === 1, 'fs/move creates task for S3 move', $r['json'] ?? $r['body']);
$ok = swait(static fn (): bool => isset(sstate()['renamed.txt']) && !isset(sstate()['documents/renamed.txt']));
scheck($ok && base64_decode((string) sstate()['renamed.txt']['data']) === $nested && isset(sstate()['documents/.openlist']), 'move task copies file to root and deletes source', sstate());

// recursive dir remove
$r = sapi('POST', '/api/fs/remove', ['dir' => '/s3', 'names' => ['backup']]);
$st = sstate();
$backupKeys = array_values(array_filter(array_keys($st), static fn (string $k): bool => str_starts_with($k, 'backup/')));
scheck(($r['json']['code'] ?? 0) === 200 && $backupKeys === [] && isset($st['documents/.openlist']), 'recursive remove deletes subtree and placeholders, keeps siblings', ['keys' => array_keys($st), 'resp' => $r['json'] ?? $r['body']]);
$r = slist('/s3');
scheck(($r['json']['code'] ?? 0) === 200 && snames($r) === ['documents', 'hello.txt', 'renamed.txt'], 'root listing after recursive remove', $r['json'] ?? $r['body']);

echo "== Custom host / disposition ==\n";
$customAddition = array_merge($baseAddition, ['custom_host' => 'https://cdn.example.test', 'remove_bucket' => true, 'enable_custom_host_presign' => false]);
$r = sapi('POST', '/api/admin/storage/create', ['mount_path' => '/s3custom', 'order' => 23, 'driver' => 'S3', 'addition' => json_encode($customAddition), 'disabled' => false]);
$s3customid = (int) ($r['json']['data']['id'] ?? 0);
scheck(($r['json']['code'] ?? 0) === 200 && $s3customid > 0, 'create S3 storage with custom_host', $r['json'] ?? $r['body']);
$r = sapi('POST', '/api/fs/get', ['path' => '/s3custom/renamed.txt', 'password' => '']);
$raw = (string) ($r['json']['data']['raw_url'] ?? '');
scheck(($r['json']['code'] ?? 0) === 200 && $raw === 'https://cdn.example.test/renamed.txt', 'custom_host replaces host and remove_bucket strips bucket path (no presign)', $raw);

$dispAddition = array_merge($baseAddition, ['add_filename_to_disposition' => true]);
$r = sapi('POST', '/api/admin/storage/create', ['mount_path' => '/s3disp', 'order' => 24, 'driver' => 'S3', 'addition' => json_encode($dispAddition), 'disabled' => false]);
$s3dispid = (int) ($r['json']['data']['id'] ?? 0);
$r = sapi('POST', '/api/fs/get', ['path' => '/s3disp/hello.txt', 'password' => '']);
$raw = (string) ($r['json']['data']['raw_url'] ?? '');
$q = [];
parse_str((string) parse_url($raw, PHP_URL_QUERY), $q);
scheck(($r['json']['code'] ?? 0) === 200 && ($q['response-content-disposition'] ?? '') === 'attachment; filename="hello.txt"; filename*=utf-8\'\'hello.txt', 'add_filename_to_disposition produces RFC5987 + quoted filename', $q);

echo "== Multipart upload / multipart copy ==\n";
$mpAddition = array_merge($baseAddition, [
    'root_folder_path' => '/s3mp',
    'multipart_threshold' => 10,
    'multipart_part_size' => 8,
    'copy_multipart_threshold' => 10,
    'copy_part_size' => 8,
]);
$r = sapi('POST', '/api/admin/storage/create', ['mount_path' => '/s3mp', 'order' => 26, 'driver' => 'S3', 'addition' => json_encode($mpAddition), 'disabled' => false]);
$s3mpid = (int) ($r['json']['data']['id'] ?? 0);
scheck(($r['json']['code'] ?? 0) === 200 && $s3mpid > 0, 'create S3 storage with low multipart upload/copy thresholds', $r['json'] ?? $r['body']);

$mpPayload = 'S3 multipart payload ' . str_repeat('0123456789', 5);
$mpParts = (int) ceil(strlen($mpPayload) / 8);
$r = sreq('PUT', $base . '/api/fs/put', null, ['Authorization' => $token, 'File-Path' => rawurlencode('/s3mp/big.bin'), 'Overwrite' => 'true', 'Content-Type' => 'application/octet-stream'], $mpPayload);
$st = sstate();
$full = sfullstate();
$logs = array_values(array_filter($full['multipart_log'] ?? [], static fn (array $e): bool => ($e['key'] ?? '') === 's3mp/big.bin'));
$actions = array_column($logs, 'action');
$uploadIds = array_values(array_unique(array_column($logs, 'uploadId')));
$partLogs = array_values(array_filter($logs, static fn (array $e): bool => ($e['action'] ?? '') === 'part'));
scheck(($r['json']['code'] ?? 0) === 200 && isset($st['s3mp/big.bin']) && base64_decode((string) $st['s3mp/big.bin']['data']) === $mpPayload && $st['s3mp/big.bin']['size'] === strlen($mpPayload), 'large PUT uses multipart upload and reassembles content', $r['json'] ?? $r['body']);
scheck(($actions[0] ?? '') === 'init' && ($actions[count($actions) - 1] ?? '') === 'complete' && count($partLogs) === $mpParts && count($uploadIds) === 1 && !in_array('abort', $actions, true), 'multipart upload initiated one upload, sent all parts and completed', ['parts' => $mpParts, 'logs' => $logs]);
scheck(($full['multipart'] ?? []) === [], 'completed multipart upload removes server-side upload state');

$r = sapi('POST', '/api/fs/rename', ['path' => '/s3mp/big.bin', 'name' => 'big-renamed.bin', 'overwrite' => false]);
$st = sstate();
$full = sfullstate();
$clogs = array_values(array_filter($full['multipart_log'] ?? [], static fn (array $e): bool => ($e['key'] ?? '') === 's3mp/big-renamed.bin'));
$cactions = array_column($clogs, 'action');
$copyParts = array_values(array_filter($clogs, static fn (array $e): bool => ($e['action'] ?? '') === 'copy-part'));
$cranges = array_column($copyParts, 'range');
$sameUpload = count(array_unique(array_column($clogs, 'uploadId'))) === 1;
scheck(($r['json']['code'] ?? 0) === 200 && !isset($st['s3mp/big.bin']) && isset($st['s3mp/big-renamed.bin']) && base64_decode((string) $st['s3mp/big-renamed.bin']['data']) === $mpPayload, 'rename above copy threshold uses multipart copy then deletes source', $r['json'] ?? $r['body']);
scheck(($cactions[0] ?? '') === 'init' && ($cactions[count($cactions) - 1] ?? '') === 'complete' && count($copyParts) === $mpParts && $sameUpload && !in_array('abort', $cactions, true), 'multipart copy sends ranged copy parts and completes one upload', ['parts' => $mpParts, 'ranges' => $cranges, 'logs' => $clogs]);
scheck(($cranges[0] ?? '') === 'bytes=0-7' && ($cranges[count($cranges) - 1] ?? '') === 'bytes=' . (($mpParts - 1) * 8) . '-' . (strlen($mpPayload) - 1), 'multipart copy ranges cover the full object in part-size slices', $cranges);

echo "== Auth failure ==\n";
$logBeforeBad = is_file($logFile) ? count(file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : 0;
$badAddition = array_merge($baseAddition, ['secret_access_key' => 'WRONG-SECRET']);
$r = sapi('POST', '/api/admin/storage/create', ['mount_path' => '/s3bad', 'order' => 25, 'driver' => 'S3', 'addition' => json_encode($badAddition), 'disabled' => false]);
$s3badid = (int) ($r['json']['data']['id'] ?? 0);
scheck(($r['json']['code'] ?? 0) === 200 && $s3badid > 0, 'storage with wrong secret can be created (init is offline)', $r['json'] ?? $r['body']);
$r = slist('/s3bad');
scheck(($r['json']['code'] ?? 0) === 500 && str_contains((string) ($r['json']['message'] ?? ''), '403'), 'listing with wrong secret fails with upstream 403', $r['json'] ?? $r['body']);

echo "== Cleanup ==\n";
// final sanity: every mock request before the intentionally-bad-secret test passed SigV4
$log = is_file($logFile) ? (string) file_get_contents($logFile) : '';
$lines = $log === '' ? [] : explode("\n", trim($log));
$badReq = [];
foreach ($lines as $i => $line) {
    if ($i >= $logBeforeBad) {
        break;
    }
    $rec = json_decode($line, true);
    if (!is_array($rec) || empty($rec['ok'])) {
        $badReq[] = $rec;
    }
}
scheck($logBeforeBad > 0 && $badReq === [], 'all mock S3 requests before auth-failure test passed SigV4 verification', $badReq);
$badRecords = [];
foreach (array_slice($lines, $logBeforeBad) as $line) {
    $rec = json_decode($line, true);
    if (is_array($rec) && empty($rec['ok'])) {
        $badRecords[] = $rec;
    }
}
scheck(count($badRecords) >= 1, 'mock rejected the wrong-secret request with a signature mismatch', $badRecords);
scheck(str_contains($log, '"presigned":true'), 'mock observed presigned GET requests', $log);

sdeleteStorages($mounts);
scheck(true, 'cleanup storages');
@unlink($stateFile);
@unlink($logFile);
echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
