<?php

declare(strict_types=1);

/**
 * Smoke test for the standalone S3 port entry (public/s3.php).
 *
 * Main application must be started with S3 enabled on a dedicated port, e.g.:
 *   OPENLIST_S3_ENABLE=true OPENLIST_S3_PORT=5248 OPENLIST_DATA=... php -S 127.0.0.1:5245 -t public public/index.php
 * Standalone S3 server (same data dir):
 *   OPENLIST_DATA=... php -S 127.0.0.1:5248 -t public public/s3.php
 *
 * Usage: php tests/s3_standalone_smoke.php [main_base] [admin_password] [s3_base]
 */

$mainBase = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$s3Base = rtrim($argv[3] ?? 'http://127.0.0.1:5248', '/');
$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-s3-standalone-fixture';
$AK = 'S3STANDALONEAK';
$SK = 'S3StandaloneSecret/1234567890';
$region = 'us-east-1';
$bucket = 'sbucket';
$passed = 0;
$failed = 0;

function stcheck(bool $cond, string $label, mixed $debug = null): void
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

function sthttp(string $method, string $url, array $headers = [], ?string $body = null): array
{
    $ch = curl_init($url);
    $rh = [];
    $list = [];
    foreach ($headers as $k => $v) {
        $list[] = is_int($k) ? (string) $v : "$k: $v";
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => $list,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$rh): int {
            $p = strpos($line, ':');
            if ($p !== false) {
                $rh[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
            }
            return strlen($line);
        },
    ]);
    if ($method === 'HEAD') {
        curl_setopt($ch, CURLOPT_NOBODY, true);
    }
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $out = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['status' => $status, 'headers' => $rh, 'body' => (string) $out];
}

$login = sthttp('POST', $mainBase . '/api/auth/login/hash', ['Content-Type' => 'application/json'], json_encode(['username' => 'admin', 'password' => hash('sha256', $adminPassword . '-https://github.com/alist-org/alist')]));
$token = (string) (json_decode($login['body'], true)['data']['token'] ?? '');
stcheck($token !== '', 'admin login on main port');
if ($token === '') {
    exit(1);
}

function stapi(string $method, string $path, mixed $json = null): array
{
    global $mainBase, $token;
    $headers = ['Authorization' => $token];
    $body = null;
    if ($json !== null) {
        $body = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $headers['Content-Type'] = 'application/json';
    }
    $r = sthttp($method, $mainBase . $path, $headers, $body);
    $r['json'] = json_decode($r['body'], true);
    return $r;
}

function stcanonicalQuery(array $pairs): string
{
    $enc = [];
    foreach ($pairs as [$k, $v]) {
        $enc[] = [rawurlencode($k), rawurlencode($v)];
    }
    usort($enc, static fn (array $a, array $b): int => $a[0] === $b[0] ? strcmp($a[1], $b[1]) : strcmp($a[0], $b[0]));
    return implode('&', array_map(static fn (array $p): string => $p[0] . '=' . $p[1], $enc));
}

function stsignedRequest(string $method, string $encodedPath, array $queryPairs = [], array $headers = [], ?string $body = null, ?string $skOverride = null): array
{
    global $s3Base, $AK, $SK, $region;
    $sk = $skOverride ?? $SK;
    $host = (string) parse_url($s3Base, PHP_URL_HOST);
    $port = parse_url($s3Base, PHP_URL_PORT);
    if ($port !== null) {
        $host .= ':' . $port;
    }
    $payload = $body ?? '';
    $payloadHash = hash('sha256', $payload);
    $amzDate = gmdate('Ymd\THis\Z');
    $date = substr($amzDate, 0, 8);
    $scope = "$date/$region/s3/aws4_request";
    $signHeaders = ['host' => $host, 'x-amz-content-sha256' => $payloadHash, 'x-amz-date' => $amzDate];
    foreach ($headers as $k => $v) {
        $lk = strtolower((string) $k);
        if (!in_array($lk, ['host', 'x-amz-content-sha256', 'x-amz-date', 'authorization'], true)) {
            $signHeaders[$lk] = trim((string) $v);
        }
    }
    ksort($signHeaders, SORT_STRING);
    $canonicalHeaders = '';
    foreach ($signHeaders as $k => $v) {
        $canonicalHeaders .= $k . ':' . trim($v) . "\n";
    }
    $signedHeaders = implode(';', array_keys($signHeaders));
    $canonicalQuery = stcanonicalQuery($queryPairs);
    $canonicalRequest = $method . "\n" . $encodedPath . "\n" . $canonicalQuery . "\n" . $canonicalHeaders . "\n" . $signedHeaders . "\n" . $payloadHash;
    $stringToSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonicalRequest);
    $kDate = hash_hmac('sha256', $date, 'AWS4' . $sk, true);
    $kRegion = hash_hmac('sha256', $region, $kDate, true);
    $kService = hash_hmac('sha256', 's3', $kRegion, true);
    $signingKey = hash_hmac('sha256', 'aws4_request', $kService, true);
    $signature = hash_hmac('sha256', $stringToSign, $signingKey);
    $auth = 'AWS4-HMAC-SHA256 Credential=' . $AK . '/' . $scope . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;
    $sendHeaders = ['Host' => $host, 'X-Amz-Date' => $amzDate, 'X-Amz-Content-Sha256' => $payloadHash, 'Authorization' => $auth];
    foreach ($headers as $k => $v) {
        $sendHeaders[$k] = $v;
    }
    $url = $s3Base . $encodedPath . ($canonicalQuery !== '' ? '?' . $canonicalQuery : '');
    return sthttp($method, $url, $sendHeaders, $body);
}

function strmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? strmdir($p) : @unlink($p);
    }
    @rmdir($dir);
}

foreach (stapi('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/s3sdata') {
        stapi('POST', '/api/admin/storage/delete?id=' . $s['id']);
    }
}
strmdir($fixture);
mkdir($fixture . '/sub', 0777, true);
file_put_contents($fixture . '/initial.txt', 'initial file');
$r = stapi('POST', '/api/admin/storage/create', ['mount_path' => '/s3sdata', 'order' => 0, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]), 'disabled' => false]);
stcheck(($r['json']['code'] ?? 0) === 200, 'create Local storage /s3sdata on main port', $r['json'] ?? $r['body']);
$r = stapi('POST', '/api/admin/setting/save', [
    ['key' => 's3_access_key_id', 'value' => $AK],
    ['key' => 's3_secret_access_key', 'value' => $SK],
    ['key' => 's3_buckets', 'value' => json_encode([['name' => $bucket, 'path' => '/s3sdata']])],
]);
stcheck(($r['json']['code'] ?? 0) === 200, 'save S3 credentials and bucket mapping', $r['json'] ?? $r['body']);

echo "== Main port vs standalone entry ==\n";
$r = sthttp('GET', $mainBase . '/s3');
$mainJson = json_decode($r['body'], true);
stcheck(($mainJson['code'] ?? 0) === 403 && str_contains((string) ($mainJson['message'] ?? ''), 'bound to single port'), 'main /s3 rejects non -1 s3.port (use standalone entry instead)', $r['body']);
$r = sthttp('GET', $s3Base . '/');
stcheck($r['status'] === 403 && str_contains($r['body'], 'AccessDenied'), 'standalone unsigned request returns 403 AccessDenied XML', $r['body']);

echo "== Standalone operations ==\n";
$r = stsignedRequest('GET', '/');
stcheck($r['status'] === 200 && str_contains($r['body'], '<Name>' . $bucket . '</Name>') && str_contains($r['body'], '<ListAllMyBucketsResult'), 'standalone signed ListBuckets returns mapped bucket', $r['body']);
$r = stsignedRequest('GET', '/', [], [], null, 'WRONG-SECRET');
stcheck($r['status'] === 403 && str_contains($r['body'], 'SignatureDoesNotMatch'), 'standalone wrong secret returns 403 SignatureDoesNotMatch', $r['body']);

$hello = 'hello standalone s3';
$r = stsignedRequest('PUT', '/' . $bucket . '/hello.txt', [], ['Content-Type' => 'text/plain'], $hello);
stcheck($r['status'] === 200 && ($r['headers']['etag'] ?? '') === '"' . md5($hello) . '"' && @file_get_contents($fixture . '/hello.txt') === $hello, 'standalone PUT writes object to mapped storage', $r);
$r = stsignedRequest('HEAD', '/' . $bucket . '/hello.txt');
stcheck($r['status'] === 200 && ($r['headers']['content-length'] ?? '') === (string) strlen($hello), 'standalone HEAD returns content-length', $r['headers']);
$r = stsignedRequest('GET', '/' . $bucket . '/hello.txt');
stcheck($r['status'] === 200 && $r['body'] === $hello && str_contains((string) ($r['headers']['content-type'] ?? ''), 'text/plain'), 'standalone GET returns object body/content-type', $r['headers']);
$r = stsignedRequest('GET', '/' . $bucket . '/hello.txt', [], ['Range' => 'bytes=6-15']);
stcheck($r['status'] === 206 && $r['body'] === substr($hello, 6, 10) && str_contains((string) ($r['headers']['content-range'] ?? ''), 'bytes 6-15/' . strlen($hello)), 'standalone Range GET returns 206 slice', ['status' => $r['status'], 'body' => $r['body'], 'range' => $r['headers']['content-range'] ?? '']);

$r = stsignedRequest('PUT', '/' . $bucket . '/sub/child.txt', [], [], 'child');
stcheck($r['status'] === 200 && @file_get_contents($fixture . '/sub/child.txt') === 'child', 'standalone PUT nested key writes file', $r);
$r = stsignedRequest('GET', '/' . $bucket, [['list-type', '2'], ['delimiter', '/']]);
stcheck($r['status'] === 200 && str_contains($r['body'], '<Key>hello.txt</Key>') && str_contains($r['body'], '<Prefix>sub/</Prefix>') && str_contains($r['body'], '<KeyCount>'), 'standalone ListObjects v2 lists keys and common prefixes', $r['body']);
$r = stsignedRequest('DELETE', '/' . $bucket . '/hello.txt');
stcheck($r['status'] === 204 && !file_exists($fixture . '/hello.txt'), 'standalone DELETE removes object with 204', $r);

foreach (stapi('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/s3sdata') {
        stapi('POST', '/api/admin/storage/delete?id=' . $s['id']);
    }
}
strmdir($fixture);

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
