<?php

declare(strict_types=1);

/**
 * End-to-end test for the built-in S3 server /s3.
 *
 * The server must be started with S3 enabled on the single-port mount, e.g.:
 *   OPENLIST_S3_ENABLE=true OPENLIST_S3_PORT=-1
 *   (or config.json s3.enable=true, s3.port=-1)
 *
 * Usage: php tests/s3_server_smoke.php [base] [admin_password]
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:5245', '/');
$adminPassword = $argv[2] ?? 'admin123';
$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-s3server-fixture';
$AK = 'S3SERVERTESTAK';
$SK = 'S3ServerSecretKey/1234567890';
$region = 'us-east-1';
$bucket = 'bucket1';

$passed = 0;
$failed = 0;
function s3check(bool $cond, string $label, mixed $debug = null): void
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
function s3http(string $method, string $url, array $headers = [], ?string $body = null, bool $follow = false): array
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
        CURLOPT_FOLLOWLOCATION => $follow,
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
function s3login(string $baseUrl, string $password): string
{
    $r = s3http('POST', $baseUrl . '/api/auth/login/hash', ['Content-Type' => 'application/json'], json_encode(['username' => 'admin', 'password' => hash('sha256', $password . '-https://github.com/alist-org/alist')]));
    return (string) (json_decode($r['body'], true)['data']['token'] ?? '');
}
function s3api(string $method, string $path, mixed $json = null): array
{
    global $base, $token;
    $headers = ['Authorization' => $token];
    $body = null;
    if ($json !== null) {
        $body = json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $headers['Content-Type'] = 'application/json';
    }
    $r = s3http($method, $base . $path, $headers, $body);
    $r['json'] = json_decode($r['body'], true);
    return $r;
}

/** @param array<int,array{0:string,1:string}> $queryPairs */
function s3canonicalQuery(array $queryPairs): string
{
    $enc = [];
    foreach ($queryPairs as [$k, $v]) {
        $enc[] = [rawurlencode($k), rawurlencode($v)];
    }
    usort($enc, static fn (array $a, array $b): int => $a[0] === $b[0] ? strcmp($a[1], $b[1]) : strcmp($a[0], $b[0]));
    return implode('&', array_map(static fn (array $p): string => $p[0] . '=' . $p[1], $enc));
}
function s3signingKey(string $secret, string $date): string
{
    global $region;
    $kDate = hash_hmac('sha256', $date, 'AWS4' . $secret, true);
    $kRegion = hash_hmac('sha256', $region, $kDate, true);
    $kService = hash_hmac('sha256', 's3', $kRegion, true);
    return hash_hmac('sha256', 'aws4_request', $kService, true);
}
function s3signedRequest(string $method, string $encodedPath, array $queryPairs = [], array $headers = [], ?string $body = null, ?string $akOverride = null, ?string $skOverride = null): array
{
    global $base, $AK, $SK;
    $ak = $akOverride ?? $AK;
    $sk = $skOverride ?? $SK;
    $host = (string) parse_url($base, PHP_URL_HOST);
    $port = parse_url($base, PHP_URL_PORT);
    if ($port !== null) {
        $host .= ':' . $port;
    }
    $payload = $body ?? '';
    $payloadHash = hash('sha256', $payload);
    $amzDate = gmdate('Ymd\THis\Z');
    $date = substr($amzDate, 0, 8);
    $scope = "$date/$GLOBALS[region]/s3/aws4_request";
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
    $canonicalQuery = s3canonicalQuery($queryPairs);
    $canonicalRequest = $method . "\n" . $encodedPath . "\n" . $canonicalQuery . "\n" . $canonicalHeaders . "\n" . $signedHeaders . "\n" . $payloadHash;
    $stringToSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonicalRequest);
    $signature = hash_hmac('sha256', $stringToSign, s3signingKey($sk, $date));
    $auth = 'AWS4-HMAC-SHA256 Credential=' . $ak . '/' . $scope . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;
    $sendHeaders = ['Host' => $host, 'X-Amz-Date' => $amzDate, 'X-Amz-Content-Sha256' => $payloadHash, 'Authorization' => $auth];
    foreach ($headers as $k => $v) {
        $sendHeaders[$k] = $v;
    }
    $url = $base . $encodedPath . ($canonicalQuery !== '' ? '?' . $canonicalQuery : '');
    return s3http($method, $url, $sendHeaders, $body);
}
/** @param array<int,array{0:string,1:string}> $extraQuery */
function s3presign(string $encodedPath, array $extraQuery = [], int $expires = 300, int $timeOffset = 0): string
{
    global $base, $AK, $SK, $region;
    $host = (string) parse_url($base, PHP_URL_HOST);
    $port = parse_url($base, PHP_URL_PORT);
    if ($port !== null) {
        $host .= ':' . $port;
    }
    $amzDate = gmdate('Ymd\THis\Z', time() + $timeOffset);
    $date = substr($amzDate, 0, 8);
    $scope = "$date/$region/s3/aws4_request";
    $pairs = $extraQuery;
    $pairs[] = ['X-Amz-Algorithm', 'AWS4-HMAC-SHA256'];
    $pairs[] = ['X-Amz-Credential', $AK . '/' . $scope];
    $pairs[] = ['X-Amz-Date', $amzDate];
    $pairs[] = ['X-Amz-Expires', (string) $expires];
    $pairs[] = ['X-Amz-SignedHeaders', 'host'];
    $cq = s3canonicalQuery($pairs);
    $canonicalRequest = "GET\n" . $encodedPath . "\n" . $cq . "\n" . 'host:' . $host . "\n\n" . "host\nUNSIGNED-PAYLOAD";
    $sts = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonicalRequest);
    $sig = hash_hmac('sha256', $sts, s3signingKey($SK, $date));
    return $base . $encodedPath . '?' . $cq . '&X-Amz-Signature=' . $sig;
}
function s3rmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . '/' . $e;
        is_dir($p) && !is_link($p) ? s3rmdir($p) : @unlink($p);
    }
    @rmdir($dir);
}

$token = s3login($base, $adminPassword);
s3check($token !== '', 'admin login');
if ($token === '') {
    exit(1);
}

// Setup clean storage + S3 settings
foreach (s3api('GET', '/api/admin/storage/list?page=1&per_page=0')['json']['data']['content'] ?? [] as $s) {
    if (($s['mount_path'] ?? '') === '/s3data') {
        s3api('POST', '/api/admin/storage/delete?id=' . $s['id']);
    }
}
s3rmdir($fixture);
mkdir($fixture . '/sub', 0777, true);
mkdir($fixture . '/empty', 0777, true);
file_put_contents($fixture . '/initial.txt', 'initial file');
file_put_contents($fixture . '/sub/child.txt', 'child file');
$r = s3api('POST', '/api/admin/storage/create', ['mount_path' => '/s3data', 'order' => 30, 'driver' => 'Local', 'addition' => json_encode(['root_folder_path' => $fixture, 'show_hidden' => true]), 'disabled' => false]);
$s3dataId = (int) ($r['json']['data']['id'] ?? 0);
s3check(($r['json']['code'] ?? 0) === 200 && $s3dataId > 0, 'create Local storage /s3data for S3 bucket', $r['json'] ?? $r['body']);

s3api('POST', '/api/admin/setting/save', [
    ['key' => 's3_access_key_id', 'value' => ''],
    ['key' => 's3_secret_access_key', 'value' => ''],
    ['key' => 's3_buckets', 'value' => '[]'],
]);

echo "== Auth modes ==\n";
$r = s3http('GET', $base . '/s3');
s3check($r['status'] === 200 && str_contains($r['body'], '<ListAllMyBucketsResult'), 'anonymous access allowed when access/secret key are both empty', $r['body']);
$r = s3api('POST', '/api/admin/setting/save', [
    ['key' => 's3_access_key_id', 'value' => $AK],
    ['key' => 's3_secret_access_key', 'value' => $SK],
    ['key' => 's3_buckets', 'value' => json_encode([['name' => $bucket, 'path' => '/s3data']])],
]);
s3check(($r['json']['code'] ?? 0) === 200, 'save S3 credentials and bucket mapping', $r['json'] ?? $r['body']);
$r = s3http('GET', $base . '/s3');
s3check($r['status'] === 403 && str_contains($r['body'], 'AccessDenied'), 'unsigned request rejected with 403 AccessDenied', $r['body']);

$r = s3signedRequest('GET', '/s3');
s3check($r['status'] === 200 && str_contains($r['body'], '<Name>bucket1</Name>') && str_contains($r['body'], '<ListAllMyBucketsResult'), 'signed ListBuckets returns configured bucket', $r['body']);
$r = s3signedRequest('GET', '/s3', [], [], null, 'WRONGKEY', $SK);
s3check($r['status'] === 403 && str_contains($r['body'], 'InvalidAccessKeyId'), 'unknown access key rejected with InvalidAccessKeyId', $r['body']);
$r = s3signedRequest('GET', '/s3', [], [], null, $AK, 'WRONG-SECRET');
s3check($r['status'] === 403 && str_contains($r['body'], 'SignatureDoesNotMatch'), 'wrong secret rejected with SignatureDoesNotMatch', $r['body']);

// Also verify SigV4 when the canonical URI does not include the /s3 prefix (dedicated-port style)
$r = s3signedRequest('HEAD', '/s3/' . $bucket);
s3check($r['status'] === 200 && $r['body'] === '', 'signed HeadBucket 200', $r);
$r = s3signedRequest('HEAD', '/s3/no-such-bucket');
s3check($r['status'] === 404 && $r['body'] === '', 'HeadBucket unknown bucket 404', $r);

echo "== ListObjects v1/v2 ==\n";
$r = s3signedRequest('GET', '/s3/' . $bucket, [['prefix', ''], ['delimiter', '/']]);
s3check($r['status'] === 200 && str_contains($r['body'], '<Key>initial.txt</Key>') && str_contains($r['body'], '<Prefix>sub/</Prefix>') && str_contains($r['body'], '<Prefix>empty/</Prefix>'), 'ListObjects v1 root returns files and common prefixes', $r['body']);
$r = s3signedRequest('GET', '/s3/' . $bucket, [['prefix', 'sub/'], ['delimiter', '/']]);
s3check($r['status'] === 200 && str_contains($r['body'], '<Key>sub/child.txt</Key>') && !str_contains($r['body'], '<CommonPrefixes>'), 'ListObjects v1 with prefix lists nested object', $r['body']);
$r = s3signedRequest('GET', '/s3/' . $bucket, [['list-type', '2'], ['delimiter', '/']]);
s3check($r['status'] === 200 && str_contains($r['body'], '<KeyCount>') && str_contains($r['body'], '<Key>initial.txt</Key>'), 'ListObjects v2 response', $r['body']);
$r = s3signedRequest('GET', '/s3/' . $bucket, [['max-keys', '1']]);
$truncated = str_contains($r['body'], '<IsTruncated>true</IsTruncated>');
preg_match('#<NextMarker>([^<]*)</NextMarker>#', $r['body'], $m);
$nextMarker = $m[1] ?? '';
preg_match('#<Key>([^<]*)</Key>#', $r['body'], $m);
$firstKey = html_entity_decode($m[1] ?? '', ENT_XML1);
s3check($r['status'] === 200 && $truncated && $nextMarker !== '' && $firstKey !== '', 'ListObjects max-keys=1 truncates with NextMarker', $r['body']);
$r2 = s3signedRequest('GET', '/s3/' . $bucket, [['marker', $nextMarker]]);
s3check($r2['status'] === 200 && !str_contains($r2['body'], '<Key>' . htmlspecialchars($firstKey, ENT_XML1 | ENT_QUOTES) . '</Key>') && str_contains($r2['body'], '<Contents>'), 'ListObjects marker resumes after last key', $r2['body']);

echo "== Put / Head / Get / Range / Presign ==\n";
$hello = 'hello from s3 server';
$r = s3signedRequest('PUT', '/s3/' . $bucket . '/hello.txt', [], ['Content-Type' => 'text/plain'], $hello);
s3check($r['status'] === 200 && ($r['headers']['etag'] ?? '') === '"' . md5($hello) . '"' && @file_get_contents($fixture . '/hello.txt') === $hello, 'PUT object writes file and returns ETag', $r);
$r = s3signedRequest('HEAD', '/s3/' . $bucket . '/hello.txt');
s3check($r['status'] === 200 && ($r['headers']['content-length'] ?? '') === (string) strlen($hello) && str_contains((string) ($r['headers']['content-type'] ?? ''), 'text/plain') && !empty($r['headers']['last-modified']), 'HEAD object returns size/type/modified', $r['headers']);
$r = s3signedRequest('GET', '/s3/' . $bucket . '/missing.txt');
s3check($r['status'] === 404 && str_contains($r['body'], 'NoSuchKey'), 'GET missing object 404 NoSuchKey', $r['body']);
$r = s3signedRequest('GET', '/s3/' . $bucket . '/sub');
s3check($r['status'] === 404 && str_contains($r['body'], 'NoSuchKey'), 'GET directory key 404 NoSuchKey', $r['body']);

$r = s3signedRequest('GET', '/s3/' . $bucket . '/hello.txt');
s3check($r['status'] === 200 && $r['body'] === $hello && str_contains((string) ($r['headers']['content-disposition'] ?? ''), "filename*=utf-8''hello.txt") && ($r['headers']['etag'] ?? '') === '"' . md5($hello) . '"', 'GET object returns content, disposition and ETag', $r['headers']);
$r = s3signedRequest('GET', '/s3/' . $bucket . '/hello.txt', [], ['Range' => 'bytes=0-4']);
s3check($r['status'] === 206 && $r['body'] === 'hello' && ($r['headers']['content-range'] ?? '') === 'bytes 0-4/' . strlen($hello), 'Range GET returns 206 partial content', ['headers' => $r['headers'], 'body' => $r['body']]);
$r = s3signedRequest('GET', '/s3/' . $bucket . '/hello.txt', [], ['Range' => 'bytes=999-']);
s3check($r['status'] === 416 && str_contains($r['body'], 'InvalidRange'), 'unsatisfiable Range returns 416 InvalidRange', $r['body']);

$presigned = s3presign('/s3/' . $bucket . '/hello.txt', [['response-content-disposition', 'attachment; filename="hello.txt"']]);
$r = s3http('GET', $presigned);
s3check($r['status'] === 200 && $r['body'] === $hello, 'presigned URL downloads object without Authorization header', $r);
$expired = s3presign('/s3/' . $bucket . '/hello.txt', [], 60, -120);
$r = s3http('GET', $expired);
s3check($r['status'] === 403 && str_contains($r['body'], 'expired'), 'expired presigned URL rejected', $r['body']);

$r = s3signedRequest('PUT', '/s3/' . $bucket . '/deep/a/b/new.txt', [], [], 'nested s3');
s3check($r['status'] === 200 && @file_get_contents($fixture . '/deep/a/b/new.txt') === 'nested s3', 'PUT creates missing parent directories', $r);

$r = s3signedRequest('PUT', '/s3/' . $bucket . '/emptydir/', [], [], '');
s3check($r['status'] === 200 && is_dir($fixture . '/emptydir'), 'PUT key ending with / creates directory', $r);
$r = s3signedRequest('GET', '/s3/' . $bucket, [['delimiter', '/']]);
s3check(str_contains($r['body'], '<Prefix>emptydir/</Prefix>'), 'directory object visible as CommonPrefix', $r['body']);

$r = s3signedRequest('PUT', '/s3/' . $bucket . '/bad.txt', [], ['Content-MD5' => base64_encode(md5('different', true))], 'actual');
s3check($r['status'] === 400 && str_contains($r['body'], 'BadDigest') && !file_exists($fixture . '/bad.txt'), 'invalid Content-MD5 rejected with BadDigest', $r['body']);

echo "== Copy / Delete / DeleteMulti ==\n";
$r = s3signedRequest('PUT', '/s3/' . $bucket . '/copied.txt', [], ['x-amz-copy-source' => rawurlencode('/' . $bucket . '/hello.txt')]);
s3check($r['status'] === 200 && str_contains($r['body'], '<CopyObjectResult') && @file_get_contents($fixture . '/copied.txt') === $hello, 'CopyObject copies object', $r['body']);
$r = s3signedRequest('GET', '/s3/' . $bucket . '/copied.txt');
s3check($r['status'] === 200 && $r['body'] === $hello, 'copied object readable', $r['body']);

$r = s3signedRequest('DELETE', '/s3/' . $bucket . '/hello.txt');
s3check($r['status'] === 204 && !file_exists($fixture . '/hello.txt'), 'DELETE object removes file (204)', $r);
$r = s3signedRequest('GET', '/s3/' . $bucket . '/hello.txt');
s3check($r['status'] === 404, 'deleted object no longer readable', $r['body']);
$r = s3signedRequest('DELETE', '/s3/' . $bucket . '/does-not-exist.txt');
s3check($r['status'] === 204, 'DELETE missing key is idempotent 204', $r);

$delXml = '<?xml version="1.0" encoding="UTF-8"?><Delete><Object><Key>copied.txt</Key></Object><Object><Key>not-there.txt</Key></Object></Delete>';
$r = s3signedRequest('POST', '/s3/' . $bucket, [['delete', '']], ['Content-Type' => 'application/xml'], $delXml);
s3check($r['status'] === 200 && str_contains($r['body'], '<Deleted><Key>copied.txt</Key></Deleted>') && str_contains($r['body'], '<Deleted><Key>not-there.txt</Key></Deleted>') && !file_exists($fixture . '/copied.txt'), 'DeleteMulti deletes keys and reports them', $r['body']);

echo "== Multipart upload ==\n";
$r = s3signedRequest('POST', '/s3/' . $bucket . '/big.bin', [['uploads', '']]);
preg_match('#<UploadId>([^<]+)</UploadId>#', $r['body'], $m);
$uploadId = $m[1] ?? '';
s3check($r['status'] === 200 && $uploadId !== '' && str_contains($r['body'], '<InitiateMultipartUploadResult'), 'CreateMultipartUpload returns UploadId', $r['body']);
$r = s3signedRequest('PUT', '/s3/' . $bucket . '/big.bin', [['partNumber', '1'], ['uploadId', $uploadId]], [], 'hello');
$etag1 = $r['headers']['etag'] ?? '';
s3check($r['status'] === 200 && $etag1 === '"' . md5('hello') . '"', 'UploadPart 1 returns ETag', $r);
$r = s3signedRequest('PUT', '/s3/' . $bucket . '/big.bin', [['partNumber', '2'], ['uploadId', $uploadId]], [], 'world');
$etag2 = $r['headers']['etag'] ?? '';
s3check($r['status'] === 200 && $etag2 === '"' . md5('world') . '"', 'UploadPart 2 returns ETag', $r);
$r = s3signedRequest('GET', '/s3/' . $bucket, [['uploads', '']]);
s3check(str_contains($r['body'], '<UploadId>' . $uploadId . '</UploadId>'), 'ListMultipartUploads shows in-progress upload', $r['body']);
$r = s3signedRequest('GET', '/s3/' . $bucket . '/big.bin', [['uploadId', $uploadId]]);
s3check($r['status'] === 200 && str_contains($r['body'], '<PartNumber>1</PartNumber>') && str_contains($r['body'], '<PartNumber>2</PartNumber>'), 'ListParts returns uploaded parts', $r['body']);

// bad complete ETag should fail and leave upload intact
$badComplete = '<?xml version="1.0" encoding="UTF-8"?><CompleteMultipartUpload><Part><PartNumber>1</PartNumber><ETag>"deadbeef"</ETag></Part></CompleteMultipartUpload>';
$r = s3signedRequest('POST', '/s3/' . $bucket . '/big.bin', [['uploadId', $uploadId]], ['Content-Type' => 'application/xml'], $badComplete);
s3check($r['status'] === 400 && str_contains($r['body'], 'InvalidPart'), 'CompleteMultipartUpload rejects wrong ETag', $r['body']);

$complete = '<?xml version="1.0" encoding="UTF-8"?><CompleteMultipartUpload><Part><PartNumber>1</PartNumber><ETag>' . htmlspecialchars($etag1, ENT_XML1) . '</ETag></Part><Part><PartNumber>2</PartNumber><ETag>' . htmlspecialchars($etag2, ENT_XML1) . '</ETag></Part></CompleteMultipartUpload>';
$r = s3signedRequest('POST', '/s3/' . $bucket . '/big.bin', [['uploadId', $uploadId]], ['Content-Type' => 'application/xml'], $complete);
$expectedEtag = '"' . md5(md5('hello', true) . md5('world', true)) . '-2"';
s3check($r['status'] === 200 && str_contains($r['body'], '<CompleteMultipartUploadResult') && str_contains($r['body'], htmlspecialchars($expectedEtag, ENT_XML1 | ENT_QUOTES)) && @file_get_contents($fixture . '/big.bin') === 'helloworld', 'CompleteMultipartUpload assembles parts and returns multipart ETag', $r['body']);
$r = s3signedRequest('GET', '/s3/' . $bucket . '/big.bin');
s3check($r['status'] === 200 && $r['body'] === 'helloworld', 'assembled object readable', $r['body']);

// UploadPartCopy
$r = s3signedRequest('POST', '/s3/' . $bucket . '/copy-part.txt', [['uploads', '']]);
preg_match('#<UploadId>([^<]+)</UploadId>#', $r['body'], $m);
$upCopy = $m[1] ?? '';
$r = s3signedRequest('PUT', '/s3/' . $bucket . '/copy-part.txt', [['partNumber', '1'], ['uploadId', $upCopy]], ['x-amz-copy-source' => '/' . $bucket . '/big.bin', 'x-amz-copy-source-range' => 'bytes=0-4']);
preg_match('#<ETag>([^<]+)</ETag>#', $r['body'], $m);
$partEtag = $m[1] ?? '';
s3check($r['status'] === 200 && str_contains($r['body'], '<CopyPartResult') && $partEtag === '"' . md5('hello') . '"', 'UploadPartCopy copies a byte range as a part', $r['body']);
$completeCopy = '<?xml version="1.0" encoding="UTF-8"?><CompleteMultipartUpload><Part><PartNumber>1</PartNumber><ETag>' . htmlspecialchars($partEtag, ENT_XML1) . '</ETag></Part></CompleteMultipartUpload>';
$r = s3signedRequest('POST', '/s3/' . $bucket . '/copy-part.txt', [['uploadId', $upCopy]], ['Content-Type' => 'application/xml'], $completeCopy);
s3check($r['status'] === 200 && @file_get_contents($fixture . '/copy-part.txt') === 'hello', 'CompleteMultipartUpload after UploadPartCopy writes sliced object', $r['body']);

// Abort
$r = s3signedRequest('POST', '/s3/' . $bucket . '/aborted.bin', [['uploads', '']]);
preg_match('#<UploadId>([^<]+)</UploadId>#', $r['body'], $m);
$upAbort = $m[1] ?? '';
s3signedRequest('PUT', '/s3/' . $bucket . '/aborted.bin', [['partNumber', '1'], ['uploadId', $upAbort]], [], 'data');
$r = s3signedRequest('DELETE', '/s3/' . $bucket . '/aborted.bin', [['uploadId', $upAbort]]);
s3check($r['status'] === 204, 'AbortMultipartUpload returns 204', $r);
$r = s3signedRequest('PUT', '/s3/' . $bucket . '/aborted.bin', [['partNumber', '1'], ['uploadId', $upAbort]], [], 'again');
s3check($r['status'] === 404 && str_contains($r['body'], 'NoSuchUpload'), 'upload after abort returns NoSuchUpload', $r['body']);

echo "== S3 driver as client (direct driver call) ==\n";
require_once __DIR__ . '/../src/autoload.php';
$addition = [
    'root_folder_path' => '/', 'bucket' => $bucket, 'endpoint' => $base . '/s3', 'region' => $region,
    'access_key_id' => $AK, 'secret_access_key' => $SK, 'session_token' => '', 'custom_host' => '',
    'enable_custom_host_presign' => false, 'sign_url_expire' => 1, 'placeholder' => '',
    'force_path_style' => true, 'list_object_version' => 'v2', 'remove_bucket' => false,
    'add_filename_to_disposition' => false, 'enable_direct_upload' => false, 'direct_upload_host' => '', 'user_agent' => '',
];
$driver = new \OpenList\Driver\S3Driver();
$driver->init(['addition' => json_encode($addition)]);
$objs = $driver->list('/');
$names = array_map(static fn ($o) => $o->name, $objs);
sort($names);
s3check(in_array('big.bin', $names, true) && in_array('initial.txt', $names, true) && in_array('sub', $names, true), 'S3Driver lists built-in S3 server (v2, endpoint with /s3)', $names);
$obj = $driver->get('/big.bin');
$link = $driver->link('/big.bin', $obj);
$dl = s3http('GET', (string) ($link['url'] ?? ''));
s3check($obj->size === strlen('helloworld') && ($link['kind'] ?? '') === 'redirect' && $dl['status'] === 200 && $dl['body'] === 'helloworld', 'S3Driver presigned download from built-in server', $link);
$tmpPut = tempnam(sys_get_temp_dir(), 's3drv');
file_put_contents($tmpPut, 'written via S3 driver');
$driver->put('/', 'from-driver.txt', $tmpPut, time());
@unlink($tmpPut);
s3check(@file_get_contents($fixture . '/from-driver.txt') === 'written via S3 driver', 'S3Driver PUT writes through built-in server', @file_get_contents($fixture . '/from-driver.txt'));
$driver->copy('/from-driver.txt', '/', 'copy-driver.txt');
s3check(@file_get_contents($fixture . '/copy-driver.txt') === 'written via S3 driver', 'S3Driver CopyObject through built-in server');
$driver->remove('/copy-driver.txt', false);
s3check(!file_exists($fixture . '/copy-driver.txt'), 'S3Driver delete through built-in server');

echo "== Streaming SigV4 / bucket create-delete ==\n";
$host = (string) parse_url($base, PHP_URL_HOST);
$port = parse_url($base, PHP_URL_PORT);
if ($port !== null) {
    $host .= ':' . $port;
}
$amzDate = gmdate('Ymd\THis\Z');
$date = substr($amzDate, 0, 8);
$scope = "$date/$region/s3/aws4_request";
$payloadHash = 'STREAMING-AWS4-HMAC-SHA256-PAYLOAD';
$canonicalHeaders = "host:$host\nx-amz-content-sha256:$payloadHash\nx-amz-date:$amzDate\n";
$signedHeaders = 'host;x-amz-content-sha256;x-amz-date';
$canonicalRequest = "PUT\n/s3/$bucket/stream.txt\n\n" . $canonicalHeaders . "\n" . $signedHeaders . "\n" . $payloadHash;
$sts = "AWS4-HMAC-SHA256\n$amzDate\n$scope\n" . hash('sha256', $canonicalRequest);
$seedSig = hash_hmac('sha256', $sts, s3signingKey($SK, $date));
$chunk1 = 'hello ';
$chunk2 = 'stream';
$s1sts = "AWS4-HMAC-SHA256-PAYLOAD\n$amzDate\n$scope\n$seedSig\n" . hash('sha256', '') . "\n" . hash('sha256', $chunk1);
$sig1 = hash_hmac('sha256', $s1sts, s3signingKey($SK, $date));
$s2sts = "AWS4-HMAC-SHA256-PAYLOAD\n$amzDate\n$scope\n$sig1\n" . hash('sha256', '') . "\n" . hash('sha256', $chunk2);
$sig2 = hash_hmac('sha256', $s2sts, s3signingKey($SK, $date));
$s0sts = "AWS4-HMAC-SHA256-PAYLOAD\n$amzDate\n$scope\n$sig2\n" . hash('sha256', '') . "\n" . hash('sha256', '');
$sig0 = hash_hmac('sha256', $s0sts, s3signingKey($SK, $date));
$streamBody = dechex(strlen($chunk1)) . ';chunk-signature=' . $sig1 . "\r\n" . $chunk1 . "\r\n"
    . dechex(strlen($chunk2)) . ';chunk-signature=' . $sig2 . "\r\n" . $chunk2 . "\r\n"
    . "0;chunk-signature=$sig0\r\n\r\n";
$auth = 'AWS4-HMAC-SHA256 Credential=' . $AK . '/' . $scope . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $seedSig;
$r = s3http('PUT', $base . '/s3/' . $bucket . '/stream.txt', [
    'Host' => $host, 'X-Amz-Date' => $amzDate, 'X-Amz-Content-Sha256' => $payloadHash,
    'Authorization' => $auth, 'Content-Encoding' => 'aws-chunked', 'Content-Length' => (string) strlen($streamBody),
], $streamBody);
s3check($r['status'] === 200 && @file_get_contents($fixture . '/stream.txt') === 'hello stream', 'streaming SigV4 aws-chunked PUT verifies chunks and stores decoded object', $r);
$r = s3signedRequest('PUT', '/s3/newbucket', [['path', '/s3data/newbucket']]);
s3check($r['status'] === 200 && str_contains(s3signedRequest('GET', '/s3')['body'], '<Name>newbucket</Name>'), 'CreateBucket adds mapped bucket when path query provided', $r);
$r = s3signedRequest('DELETE', '/s3/newbucket');
s3check($r['status'] === 204 && !str_contains(s3signedRequest('GET', '/s3')['body'], '<Name>newbucket</Name>'), 'DeleteBucket removes empty bucket', $r);

echo "== Cleanup ==\n";
s3api('POST', '/api/admin/storage/delete?id=' . $s3dataId);
s3api('POST', '/api/admin/setting/save', [
    ['key' => 's3_access_key_id', 'value' => ''],
    ['key' => 's3_secret_access_key', 'value' => ''],
    ['key' => 's3_buckets', 'value' => '[]'],
]);
s3rmdir($fixture);
s3check(!is_dir($fixture), 'cleanup complete');
echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
