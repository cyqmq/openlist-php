<?php

declare(strict_types=1);

/**
 * End-to-end test for S3 signed streaming trailers and optional bucket versioning.
 *
 * The server must be started with S3 enabled on the single-port mount, e.g.:
 *   OPENLIST_S3_ENABLE=true OPENLIST_S3_PORT=-1
 *   (or config.json s3.enable=true, s3.port=-1)
 *
 * Usage: php tests/s3_advanced_smoke.php [base] [admin_password]
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-s3adv-fixture';
$AK = 'S3ADVANCEDTESTAK';
$SK = 'S3AdvancedSecretKey/1234567890';
$region = 'us-east-1';
$bucket = 'vbucket';

$passed = 0;
$failed = 0;
function advcheck(bool $cond, string $label, mixed $debug = null): void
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

function advhttp(string $method, string $url, array $headers = [], ?string $body = null): array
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
        CURLOPT_FOLLOWLOCATION => false,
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

function advlogin(string $baseUrl, string $password): string
{
    $r = advhttp('POST', $baseUrl . '/api/auth/login/hash', ['Content-Type' => 'application/json'], json_encode(['username' => 'admin', 'password' => hash('sha256', $password . '-https://github.com/alist-org/alist')]));
    return (string) (json_decode($r['body'], true)['data']['token'] ?? '');
}

function advapi(string $method, string $path, mixed $json = null): array
{
    global $base, $token;
    $headers = ['Authorization' => $token];
    $body = null;
    if ($json !== null) {
        $body = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $headers['Content-Type'] = 'application/json';
    }
    $r = advhttp($method, $base . $path, $headers, $body);
    $r['json'] = json_decode($r['body'], true);
    return $r;
}

/** @param array<int,array{0:string,1:string}> $queryPairs */
function advcanonicalQuery(array $queryPairs): string
{
    $enc = [];
    foreach ($queryPairs as [$k, $v]) {
        $enc[] = [rawurlencode($k), rawurlencode($v)];
    }
    usort($enc, static fn (array $a, array $b): int => $a[0] === $b[0] ? strcmp($a[1], $b[1]) : strcmp($a[0], $b[0]));
    return implode('&', array_map(static fn (array $p): string => $p[0] . '=' . $p[1], $enc));
}

function advsigningKey(string $secret, string $date): string
{
    global $region;
    $kDate = hash_hmac('sha256', $date, 'AWS4' . $secret, true);
    $kRegion = hash_hmac('sha256', $region, $kDate, true);
    $kService = hash_hmac('sha256', 's3', $kRegion, true);
    return hash_hmac('sha256', 'aws4_request', $kService, true);
}

function advsignedRequest(string $method, string $encodedPath, array $queryPairs = [], array $headers = [], ?string $body = null): array
{
    global $base, $AK, $SK, $region;
    $host = (string) parse_url($base, PHP_URL_HOST);
    $port = parse_url($base, PHP_URL_PORT);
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
    $canonicalQuery = advcanonicalQuery($queryPairs);
    $canonicalRequest = $method . "\n" . $encodedPath . "\n" . $canonicalQuery . "\n" . $canonicalHeaders . "\n" . $signedHeaders . "\n" . $payloadHash;
    $stringToSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonicalRequest);
    $signature = hash_hmac('sha256', $stringToSign, advsigningKey($SK, $date));
    $auth = 'AWS4-HMAC-SHA256 Credential=' . $AK . '/' . $scope . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;
    $sendHeaders = ['Host' => $host, 'X-Amz-Date' => $amzDate, 'X-Amz-Content-Sha256' => $payloadHash, 'Authorization' => $auth];
    foreach ($headers as $k => $v) {
        $sendHeaders[$k] = $v;
    }
    $url = $base . $encodedPath . ($canonicalQuery !== '' ? '?' . $canonicalQuery : '');
    return advhttp($method, $url, $sendHeaders, $body);
}

/**
 * PUT an aws-chunked payload with chunk signatures and a signed trailer.
 * Trailers are intentionally sent out of canonical order to exercise sorting.
 */
function advstreamingTrailerPut(string $encodedPath, string $payload, bool $tamper): array
{
    global $base, $AK, $SK, $region;
    $host = (string) parse_url($base, PHP_URL_HOST);
    $port = parse_url($base, PHP_URL_PORT);
    if ($port !== null) {
        $host .= ':' . $port;
    }
    $amzDate = gmdate('Ymd\THis\Z');
    $date = substr($amzDate, 0, 8);
    $scope = "$date/$region/s3/aws4_request";
    $signingKey = advsigningKey($SK, $date);
    $payloadHash = 'STREAMING-AWS4-HMAC-SHA256-PAYLOAD-TRAILER';
    $canonicalHeaders = "host:$host\nx-amz-content-sha256:$payloadHash\nx-amz-date:$amzDate\n";
    $signedHeaders = 'host;x-amz-content-sha256;x-amz-date';
    $canonicalRequest = "PUT\n" . $encodedPath . "\n\n" . $canonicalHeaders . "\n" . $signedHeaders . "\n" . $payloadHash;
    $sts = "AWS4-HMAC-SHA256\n$amzDate\n$scope\n" . hash('sha256', $canonicalRequest);
    $seedSig = hash_hmac('sha256', $sts, $signingKey);

    $chunks = [substr($payload, 0, 5), substr($payload, 5)];
    $prev = $seedSig;
    $stream = '';
    foreach ($chunks as $chunk) {
        $csts = "AWS4-HMAC-SHA256-PAYLOAD\n$amzDate\n$scope\n$prev\n" . hash('sha256', '') . "\n" . hash('sha256', $chunk);
        $csig = hash_hmac('sha256', $csts, $signingKey);
        $stream .= dechex(strlen($chunk)) . ';chunk-signature=' . $csig . "\r\n" . $chunk . "\r\n";
        $prev = $csig;
    }
    $zsts = "AWS4-HMAC-SHA256-PAYLOAD\n$amzDate\n$scope\n$prev\n" . hash('sha256', '') . "\n" . hash('sha256', '');
    $zsig = hash_hmac('sha256', $zsts, $signingKey);
    $stream .= "0;chunk-signature=$zsig\r\n";

    $trailers = [
        'x-amz-meta-b' => 'two',
        'x-amz-checksum-crc32' => 'one',
    ];
    $sorted = $trailers;
    ksort($sorted, SORT_STRING);
    $canonicalTrailer = '';
    foreach ($sorted as $name => $value) {
        $canonicalTrailer .= $name . ':' . $value . "\n";
    }
    $tsts = "AWS4-HMAC-SHA256-TRAILER\n$amzDate\n$scope\n$zsig\n" . hash('sha256', $canonicalTrailer);
    $trailerSig = hash_hmac('sha256', $tsts, $signingKey);
    if ($tamper) {
        $trailerSig = ($trailerSig[0] === 'a' ? 'b' : 'a') . substr($trailerSig, 1);
    }
    foreach ($trailers as $name => $value) {
        $stream .= $name . ': ' . $value . "\r\n";
    }
    $stream .= 'x-amz-trailer-signature:' . $trailerSig . "\r\n\r\n";
    $auth = 'AWS4-HMAC-SHA256 Credential=' . $AK . '/' . $scope . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $seedSig;
    return advhttp('PUT', $base . $encodedPath, [
        'Host' => $host,
        'X-Amz-Date' => $amzDate,
        'X-Amz-Content-Sha256' => $payloadHash,
        'Authorization' => $auth,
        'Content-Encoding' => 'aws-chunked',
        'x-amz-trailer' => 'x-amz-checksum-crc32,x-amz-meta-b',
        'Content-Length' => (string) strlen($stream),
    ], $stream);
}

function advrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? advrmdir($p) : @unlink($p);
    }
    @rmdir($dir);
}

$token = advlogin($base, $adminPassword);
advcheck($token !== '', 'admin login');
if ($token === '') {
    exit(1);
}

// Setup clean storage + S3 settings.
foreach (advapi('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/s3vdata') {
        advapi('POST', '/api/admin/storage/delete?id=' . $s['id']);
    }
}
advrmdir($fixture);
mkdir($fixture, 0777, true);
$r = advapi('POST', '/api/admin/storage/create', [
    'mount_path' => '/s3vdata',
    'order' => 31,
    'driver' => 'Local',
    'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]),
    'disabled' => false,
]);
$s3dataId = (int) ($r['json']['data']['id'] ?? 0);
advcheck(($r['json']['code'] ?? 0) === 200 && $s3dataId > 0, 'create Local storage /s3vdata for S3 bucket', $r['json'] ?? $r['body']);

$r = advapi('POST', '/api/admin/setting/save', [
    ['key' => 's3_access_key_id', 'value' => $AK],
    ['key' => 's3_secret_access_key', 'value' => $SK],
    ['key' => 's3_buckets', 'value' => json_encode([['name' => $bucket, 'path' => '/s3vdata']])],
    ['key' => 's3_versioning', 'value' => '{}'],
]);
advcheck(($r['json']['code'] ?? 0) === 200, 'save S3 credentials, bucket mapping and reset versioning', $r['json'] ?? $r['body']);

echo "== Bucket versioning configuration ==\n";
$r = advsignedRequest('GET', '/s3/' . $bucket, [['versioning', '']]);
advcheck($r['status'] === 200 && str_contains($r['body'], '<VersioningConfiguration') && !str_contains($r['body'], '<Status>'), 'GET ?versioning unset returns empty configuration', $r['body']);

$r = advsignedRequest('PUT', '/s3/' . $bucket, [['versioning', '']], ['Content-Type' => 'application/xml'], '<?xml version="1.0" encoding="UTF-8"?><VersioningConfiguration xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><Status>Enabled</Status></VersioningConfiguration>');
advcheck($r['status'] === 200, 'PUT ?versioning Enabled returns 200', $r);
$r = advsignedRequest('GET', '/s3/' . $bucket, [['versioning', '']]);
advcheck($r['status'] === 200 && str_contains($r['body'], '<Status>Enabled</Status>'), 'GET ?versioning reports Enabled', $r['body']);

$r = advsignedRequest('PUT', '/s3/' . $bucket, [['versioning', '']], ['Content-Type' => 'application/xml'], '<VersioningConfiguration><Status>Bogus</Status></VersioningConfiguration>');
advcheck($r['status'] === 400 && (str_contains($r['body'], 'InvalidArgument') || str_contains($r['body'], 'MalformedXML')), 'PUT ?versioning rejects invalid status with 400', $r['body']);
$r = advsignedRequest('PUT', '/s3/' . $bucket, [['versioning', '']], ['Content-Type' => 'application/xml'], '<not-xml');
advcheck($r['status'] === 400 && str_contains($r['body'], 'MalformedXML'), 'PUT ?versioning rejects malformed XML with 400 MalformedXML', $r['body']);

echo "== Signed streaming trailer ==\n";
$r = advstreamingTrailerPut('/s3/' . $bucket . '/stream-trailer.txt', 'hello trailer stream', false);
advcheck($r['status'] === 200 && @file_get_contents($fixture . '/stream-trailer.txt') === 'hello trailer stream', 'signed aws-chunked trailer PUT verifies chunk + trailer signatures and stores decoded object', $r);
$r = advsignedRequest('HEAD', '/s3/' . $bucket . '/stream-trailer.txt');
advcheck($r['status'] === 200 && ($r['headers']['x-amz-meta-b'] ?? '') === 'two', 'signed aws-chunked x-amz-meta-* trailer metadata is persisted and returned on HEAD', $r['headers']);

$r = advstreamingTrailerPut('/s3/' . $bucket . '/stream-bad.txt', 'should not be stored', true);
advcheck($r['status'] === 403 && str_contains($r['body'], 'SignatureDoesNotMatch') && !file_exists($fixture . '/stream-bad.txt'), 'tampered trailer signature rejected with 403 SignatureDoesNotMatch', $r);

echo "== Versioned PUT / GET / HEAD / list ==\n";
$v1body = 'version one';
$r = advsignedRequest('PUT', '/s3/' . $bucket . '/doc.txt', [], ['Content-Type' => 'text/plain'], $v1body);
$v1 = (string) ($r['headers']['x-amz-version-id'] ?? '');
advcheck($r['status'] === 200 && $v1 !== '' && $v1 !== 'null' && ($r['headers']['etag'] ?? '') === '"' . md5($v1body) . '"', 'PUT object with versioning Enabled returns x-amz-version-id', $r);

$v2body = 'version two!';
$r = advsignedRequest('PUT', '/s3/' . $bucket . '/doc.txt', [], ['Content-Type' => 'text/plain'], $v2body);
$v2 = (string) ($r['headers']['x-amz-version-id'] ?? '');
advcheck($r['status'] === 200 && $v2 !== '' && $v2 !== $v1 && $v2 !== 'null' && @file_get_contents($fixture . '/doc.txt') === $v2body, 'second PUT creates a different version and updates current object', $r);

$r = advsignedRequest('GET', '/s3/' . $bucket . '/doc.txt');
advcheck($r['status'] === 200 && $r['body'] === $v2body && ($r['headers']['x-amz-version-id'] ?? '') === $v2, 'GET current returns latest content and version header', ['headers' => $r['headers'], 'body' => $r['body']]);

$r = advsignedRequest('GET', '/s3/' . $bucket . '/doc.txt', [['versionId', $v1]]);
advcheck($r['status'] === 200 && $r['body'] === $v1body && ($r['headers']['x-amz-version-id'] ?? '') === $v1 && ($r['headers']['etag'] ?? '') === '"' . md5($v1body) . '"', 'GET ?versionId returns old version content, ETag and version header', ['headers' => $r['headers'], 'body' => $r['body']]);

$r = advsignedRequest('HEAD', '/s3/' . $bucket . '/doc.txt', [['versionId', $v1]]);
advcheck($r['status'] === 200 && ($r['headers']['content-length'] ?? '') === (string) strlen($v1body) && ($r['headers']['x-amz-version-id'] ?? '') === $v1 && ($r['headers']['etag'] ?? '') === '"' . md5($v1body) . '"', 'HEAD ?versionId returns size, ETag and version header', $r['headers']);

$r = advsignedRequest('GET', '/s3/' . $bucket, [['versions', '']]);
$xmlOk = $r['status'] === 200
    && str_contains($r['body'], '<ListVersionsResult')
    && str_contains($r['body'], '<VersionId>' . $v1 . '</VersionId>')
    && str_contains($r['body'], '<VersionId>' . $v2 . '</VersionId>')
    && preg_match('#<Version><Key>doc\.txt</Key><VersionId>' . preg_quote($v2, '#') . '</VersionId><IsLatest>true</IsLatest>#', $r['body']) === 1
    && preg_match('#<Version><Key>doc\.txt</Key><VersionId>' . preg_quote($v1, '#') . '</VersionId><IsLatest>false</IsLatest>#', $r['body']) === 1;
advcheck($xmlOk, 'GET ?versions lists both versions with latest flag', $r['body']);

$r = advsignedRequest('GET', '/s3/' . $bucket . '/doc.txt', [['versionId', 'no-such-version']]);
advcheck($r['status'] === 404, 'GET unknown versionId returns 404', $r['body']);

// Multipart complete under versioning.
$r = advsignedRequest('POST', '/s3/' . $bucket . '/multi.txt', [['uploads', '']]);
preg_match('#<UploadId>([^<]+)</UploadId>#', $r['body'], $m);
$uploadId = $m[1] ?? '';
$r = advsignedRequest('PUT', '/s3/' . $bucket . '/multi.txt', [['partNumber', '1'], ['uploadId', $uploadId]], [], 'multipart versioned');
$partEtag = (string) ($r['headers']['etag'] ?? '');
$complete = '<?xml version="1.0" encoding="UTF-8"?><CompleteMultipartUpload><Part><PartNumber>1</PartNumber><ETag>' . htmlspecialchars($partEtag, ENT_XML1) . '</ETag></Part></CompleteMultipartUpload>';
$r = advsignedRequest('POST', '/s3/' . $bucket . '/multi.txt', [['uploadId', $uploadId]], ['Content-Type' => 'application/xml'], $complete);
$mv = (string) ($r['headers']['x-amz-version-id'] ?? '');
advcheck($r['status'] === 200 && $mv !== '' && $mv !== 'null' && @file_get_contents($fixture . '/multi.txt') === 'multipart versioned', 'CompleteMultipartUpload under versioning returns x-amz-version-id', $r);

echo "== Delete marker / version deletion ==\n";
$r = advsignedRequest('DELETE', '/s3/' . $bucket . '/doc.txt');
$markerId = (string) ($r['headers']['x-amz-version-id'] ?? '');
advcheck($r['status'] === 204 && ($r['headers']['x-amz-delete-marker'] ?? '') === 'true' && $markerId !== '' && !file_exists($fixture . '/doc.txt'), 'DELETE without versionId creates delete marker and removes current object', $r);

$r = advsignedRequest('GET', '/s3/' . $bucket . '/doc.txt');
advcheck($r['status'] === 404 && str_contains($r['body'], 'NoSuchKey') && ($r['headers']['x-amz-delete-marker'] ?? '') === 'true', 'GET current after delete marker returns 404 NoSuchKey with delete-marker header', ['status' => $r['status'], 'headers' => $r['headers'], 'body' => $r['body']]);

$r = advsignedRequest('HEAD', '/s3/' . $bucket . '/doc.txt');
advcheck($r['status'] === 404, 'HEAD current after delete marker returns 404', $r['status']);

$r = advsignedRequest('GET', '/s3/' . $bucket, [['versions', '']]);
$listOk = $r['status'] === 200
    && preg_match('#<DeleteMarker><Key>doc\.txt</Key><VersionId>' . preg_quote($markerId, '#') . '</VersionId><IsLatest>true</IsLatest>#', $r['body']) === 1
    && str_contains($r['body'], '<VersionId>' . $v1 . '</VersionId>')
    && str_contains($r['body'], '<VersionId>' . $v2 . '</VersionId>');
advcheck($listOk, 'GET ?versions lists delete marker as latest and keeps older versions', $r['body']);

$r = advsignedRequest('GET', '/s3/' . $bucket . '/doc.txt', [['versionId', $v1]]);
advcheck($r['status'] === 200 && $r['body'] === $v1body, 'older version remains readable while delete marker is latest', $r['body']);

$r = advsignedRequest('DELETE', '/s3/' . $bucket . '/doc.txt', [['versionId', $markerId]]);
$r2 = advsignedRequest('GET', '/s3/' . $bucket . '/doc.txt');
advcheck($r['status'] === 204 && ($r['headers']['x-amz-delete-marker'] ?? '') === 'true' && $r2['status'] === 200 && $r2['body'] === $v2body && ($r2['headers']['x-amz-version-id'] ?? '') === $v2, 'DELETE marker version restores previous version as current', ['delete' => $r, 'get' => $r2]);

$r = advsignedRequest('DELETE', '/s3/' . $bucket . '/doc.txt', [['versionId', $v1]]);
$r2 = advsignedRequest('GET', '/s3/' . $bucket . '/doc.txt', [['versionId', $v1]]);
$r3 = advsignedRequest('GET', '/s3/' . $bucket, [['versions', '']]);
advcheck($r['status'] === 204 && $r2['status'] === 404 && !str_contains($r3['body'], '<VersionId>' . $v1 . '</VersionId>') && str_contains($r3['body'], '<VersionId>' . $v2 . '</VersionId>'), 'DELETE ?versionId permanently removes that version', ['delete' => $r, 'get' => $r2['status'], 'versions' => $r3['body']]);

echo "== Suspended versioning ==\n";
$r = advsignedRequest('PUT', '/s3/' . $bucket, [['versioning', '']], ['Content-Type' => 'application/xml'], '<?xml version="1.0" encoding="UTF-8"?><VersioningConfiguration><Status>Suspended</Status></VersioningConfiguration>');
$r2 = advsignedRequest('GET', '/s3/' . $bucket, [['versioning', '']]);
advcheck($r['status'] === 200 && $r2['status'] === 200 && str_contains($r2['body'], '<Status>Suspended</Status>'), 'PUT ?versioning Suspended persists and GET reports Suspended', ['put' => $r, 'get' => $r2['body']]);

$r = advsignedRequest('PUT', '/s3/' . $bucket . '/doc.txt', [], ['Content-Type' => 'text/plain'], 'suspended content');
$r2 = advsignedRequest('GET', '/s3/' . $bucket . '/doc.txt');
advcheck($r['status'] === 200 && ($r['headers']['x-amz-version-id'] ?? '') === 'null' && $r2['status'] === 200 && $r2['body'] === 'suspended content' && ($r2['headers']['x-amz-version-id'] ?? '') === 'null', 'suspended PUT overwrites current with versionId null', ['put' => $r, 'get' => $r2]);

$r = advsignedRequest('GET', '/s3/' . $bucket . '/doc.txt', [['versionId', $v2]]);
$r2 = advsignedRequest('GET', '/s3/' . $bucket, [['versions', '']]);
$suspListOk = $r['status'] === 200 && $r['body'] === $v2body
    && $r2['status'] === 200
    && preg_match('#<Version><Key>doc\.txt</Key><VersionId>null</VersionId><IsLatest>true</IsLatest>#', $r2['body']) === 1
    && preg_match('#<Version><Key>doc\.txt</Key><VersionId>' . preg_quote($v2, '#') . '</VersionId><IsLatest>false</IsLatest>#', $r2['body']) === 1;
advcheck($suspListOk, 'suspended versioning keeps old versions accessible and lists null as latest', ['old' => $r['body'], 'versions' => $r2['body']]);

$r = advsignedRequest('GET', '/s3/' . $bucket . '/doc.txt', [['versionId', 'null']]);
advcheck($r['status'] === 200 && $r['body'] === 'suspended content' && ($r['headers']['x-amz-version-id'] ?? '') === 'null', 'GET ?versionId=null serves the null current version', ['headers' => $r['headers'], 'body' => $r['body']]);

echo "== Cleanup ==\n";
advapi('POST', '/api/admin/storage/delete?id=' . $s3dataId);
advapi('POST', '/api/admin/setting/save', [
    ['key' => 's3_access_key_id', 'value' => ''],
    ['key' => 's3_secret_access_key', 'value' => ''],
    ['key' => 's3_buckets', 'value' => '[]'],
    ['key' => 's3_versioning', 'value' => '{}'],
]);
advrmdir($fixture);
advcheck(!is_dir($fixture), 'cleanup complete');

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
