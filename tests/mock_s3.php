<?php

declare(strict_types=1);

/**
 * Minimal S3-compatible mock server for tests. Supports path-style requests,
 * AWS SigV4 verification (Authorization header and presigned query), ListObjects
 * v1/v2, HEAD/GET/PUT/COPY/DELETE objects.
 *
 * Run with:
 *   $env:MOCK_S3_STATE="...\mock-s3"; php -S 127.0.0.1:5249 tests/mock_s3.php
 *
 * Credentials: AKTEST / SECRETKEY123, region us-east-1, bucket test-bucket
 * (overridable via MOCK_S3_ACCESS_KEY / MOCK_S3_SECRET_KEY / MOCK_S3_REGION /
 * MOCK_S3_BUCKET environment variables).
 */

const S3_ACCESS_KEY = 'AKTEST';
const S3_SECRET_KEY = 'SECRETKEY123';
const S3_REGION = 'us-east-1';
const S3_BUCKET = 'test-bucket';

$accessKey = getenv('MOCK_S3_ACCESS_KEY') ?: S3_ACCESS_KEY;
$secretKey = getenv('MOCK_S3_SECRET_KEY') ?: S3_SECRET_KEY;
$region = getenv('MOCK_S3_REGION') ?: S3_REGION;
$bucket = getenv('MOCK_S3_BUCKET') ?: S3_BUCKET;
$stateDir = getenv('MOCK_S3_STATE') ?: (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-mock-s3');
if (!is_dir($stateDir)) {
    @mkdir($stateDir, 0777, true);
}
$stateFile = $stateDir . DIRECTORY_SEPARATOR . 'objects.json';

function s3_headers(): array
{
    $out = [];
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            $out[strtolower((string) $k)] = trim((string) $v);
        }
    }
    foreach ($_SERVER as $k => $v) {
        if (str_starts_with($k, 'HTTP_')) {
            $name = strtolower(str_replace('_', '-', substr($k, 5)));
            if (!isset($out[$name])) {
                $out[$name] = trim((string) $v);
            }
        }
    }
    if (isset($_SERVER['CONTENT_TYPE']) && !isset($out['content-type'])) {
        $out['content-type'] = trim((string) $_SERVER['CONTENT_TYPE']);
    }
    return $out;
}

/** @return array<int,array{0:string,1:string}> raw (decoded) query pairs */
function s3_query_pairs(string $raw): array
{
    $pairs = [];
    if ($raw === '') {
        return $pairs;
    }
    foreach (explode('&', $raw) as $part) {
        if ($part === '') {
            continue;
        }
        $pos = strpos($part, '=');
        $k = $pos === false ? $part : substr($part, 0, $pos);
        $v = $pos === false ? '' : substr($part, $pos + 1);
        $pairs[] = [rawurldecode($k), rawurldecode($v)];
    }
    return $pairs;
}

function s3_query_map(string $raw): array
{
    $map = [];
    foreach (s3_query_pairs($raw) as [$k, $v]) {
        $map[$k] = $v;
    }
    return $map;
}

function s3_canonical_query(array $pairs): string
{
    $enc = [];
    foreach ($pairs as [$k, $v]) {
        $enc[] = [rawurlencode($k), rawurlencode($v)];
    }
    usort($enc, static fn (array $a, array $b): int => $a[0] === $b[0] ? strcmp($a[1], $b[1]) : strcmp($a[0], $b[0]));
    return implode('&', array_map(static fn (array $p): string => $p[0] . '=' . $p[1], $enc));
}

function s3_signing_key(string $secret, string $date, string $region): string
{
    $kDate = hash_hmac('sha256', $date, 'AWS4' . $secret, true);
    $kRegion = hash_hmac('sha256', $region, $kDate, true);
    $kService = hash_hmac('sha256', 's3', $kRegion, true);
    return hash_hmac('sha256', 'aws4_request', $kService, true);
}

function s3_xml_escape(string $s): string
{
    return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

function s3_error(int $status, string $code, string $message): void
{
    http_response_code($status);
    header('Content-Type: application/xml');
    echo '<?xml version="1.0" encoding="UTF-8"?><Error><Code>' . s3_xml_escape($code) . '</Code><Message>'
        . s3_xml_escape($message) . '</Message></Error>';
    exit;
}

function s3_load(string $file): array
{
    if (!is_file($file)) {
        return ['objects' => []];
    }
    $data = json_decode((string) @file_get_contents($file), true);
    if (!is_array($data) || !isset($data['objects']) || !is_array($data['objects'])) {
        return ['objects' => []];
    }
    return $data;
}

function s3_save(string $file, array $state): void
{
    $tmp = $file . '.tmp' . getmypid();
    file_put_contents($tmp, json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    @rename($tmp, $file);
}

/**
 * Verify request signature. Returns null on success or error message.
 */
function s3_verify_sig(array $headers, string $method, string $rawPath, string $rawQuery, string $body, string $accessKey, string $secretKey, string $region): ?string
{
    $pairs = s3_query_pairs($rawQuery);
    $qmap = [];
    foreach ($pairs as [$k, $v]) {
        $qmap[$k] = $v;
    }
    $host = strtolower($headers['host'] ?? ($_SERVER['HTTP_HOST'] ?? ''));
    $amzDate = '';
    $payloadHash = '';
    $signature = '';
    $signedHeaders = '';
    $scopeParts = [];
    $presigned = isset($qmap['X-Amz-Signature']);

    if ($presigned) {
        foreach (['X-Amz-Algorithm', 'X-Amz-Credential', 'X-Amz-Date', 'X-Amz-Expires', 'X-Amz-SignedHeaders', 'X-Amz-Signature'] as $need) {
            if (!isset($qmap[$need]) || $qmap[$need] === '') {
                return 'missing presign parameter ' . $need;
            }
        }
        if ($qmap['X-Amz-Algorithm'] !== 'AWS4-HMAC-SHA256') {
            return 'unsupported algorithm';
        }
        $amzDate = $qmap['X-Amz-Date'];
        $signedHeaders = $qmap['X-Amz-SignedHeaders'];
        $signature = strtolower($qmap['X-Amz-Signature']);
        $scopeParts = explode('/', $qmap['X-Amz-Credential'], 2);
        $payloadHash = 'UNSIGNED-PAYLOAD';
        $filtered = [];
        foreach ($pairs as [$k, $v]) {
            if ($k === 'X-Amz-Signature') {
                continue;
            }
            $filtered[] = [$k, $v];
        }
        $canonicalQuery = s3_canonical_query($filtered);
        $expires = (int) $qmap['X-Amz-Expires'];
        $ts = strtotime($qmap['X-Amz-Date']);
        if ($ts === false) {
            return 'invalid X-Amz-Date';
        }
        if (time() > $ts + $expires + 5) {
            return 'request has expired';
        }
    } else {
        $auth = $headers['authorization'] ?? '';
        if (!preg_match('/^AWS4-HMAC-SHA256\s+Credential=([^,\s]+),\s*SignedHeaders=([^,\s]+),\s*Signature=([0-9a-fA-F]+)$/', $auth, $m)) {
            return 'missing or malformed Authorization header';
        }
        $scopeParts = explode('/', $m[1], 2);
        $signedHeaders = $m[2];
        $signature = strtolower($m[3]);
        $amzDate = $headers['x-amz-date'] ?? '';
        if ($amzDate === '') {
            return 'missing x-amz-date';
        }
        $payloadHash = $headers['x-amz-content-sha256'] ?? '';
        if ($payloadHash === '') {
            return 'missing x-amz-content-sha256';
        }
        if ($payloadHash !== 'UNSIGNED-PAYLOAD' && !hash_equals($payloadHash, hash('sha256', $body))) {
            return 'payload hash mismatch';
        }
        $canonicalQuery = s3_canonical_query($pairs);
    }

    if (count($scopeParts) !== 2) {
        return 'malformed credential';
    }
    [$ak, $scope] = $scopeParts;
    if ($ak !== $accessKey) {
        return 'unknown access key';
    }
    $scopeBits = explode('/', $scope);
    if (count($scopeBits) !== 4) {
        return 'malformed credential scope';
    }
    [$date, $scopeRegion, $service, $terminal] = $scopeBits;
    if ($scopeRegion !== $region || $service !== 's3' || $terminal !== 'aws4_request') {
        return 'invalid credential scope';
    }
    if ($date !== substr($amzDate, 0, 8)) {
        return 'credential date mismatch';
    }

    $names = array_filter(explode(';', $signedHeaders));
    sort($names, SORT_STRING);
    $canonicalHeaders = '';
    foreach ($names as $name) {
        $value = $name === 'host' ? $host : ($headers[$name] ?? '');
        $value = trim(preg_replace('/\s+/', ' ', $value) ?? $value);
        $canonicalHeaders .= $name . ':' . $value . "\n";
    }
    $canonicalRequest = $method . "\n" . $rawPath . "\n" . $canonicalQuery . "\n"
        . $canonicalHeaders . "\n" . implode(';', $names) . "\n" . $payloadHash;
    $stringToSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonicalRequest);
    $expected = hash_hmac('sha256', $stringToSign, s3_signing_key($secretKey, $date, $region));
    if (!hash_equals($expected, $signature)) {
        return 'signature mismatch';
    }
    return null;
}

// ---------------------------------------------------------------------------
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$rawPath = (string) (parse_url($requestUri, PHP_URL_PATH) ?? '/');
$rawQuery = (string) (parse_url($requestUri, PHP_URL_QUERY) ?? '');
$headers = s3_headers();
$body = file_get_contents('php://input');
if ($body === false) {
    $body = '';
}
$qmap = s3_query_map($rawQuery);
$isPresigned = isset($qmap['X-Amz-Signature']);

$sigErr = s3_verify_sig($headers, $method, $rawPath, $rawQuery, $body, $accessKey, $secretKey, $region);
@file_put_contents(
    $stateDir . DIRECTORY_SEPARATOR . 'requests.log',
    json_encode(['method' => $method, 'uri' => $requestUri, 'presigned' => $isPresigned, 'ok' => $sigErr === null, 'error' => $sigErr]) . "\n",
    FILE_APPEND
);
if ($sigErr !== null) {
    s3_error(403, 'SignatureDoesNotMatch', 'The request signature we calculated does not match the signature you provided: ' . $sigErr);
}

// Resolve bucket and key from path-style /<bucket>/<key...>
$segments = explode('/', ltrim($rawPath, '/'));
$reqBucket = rawurldecode((string) array_shift($segments));
$keySegments = array_map('rawurldecode', $segments);
$key = implode('/', $keySegments);
if ($reqBucket !== $bucket) {
    s3_error(404, 'NoSuchBucket', 'The specified bucket does not exist');
}

$state = s3_load($stateFile);
$objects = &$state['objects'];

if ($method === 'GET' && $key === '') {
    $prefix = (string) ($qmap['prefix'] ?? ($qmap['Prefix'] ?? ''));
    $delimiter = (string) ($qmap['delimiter'] ?? '');
    $maxKeys = isset($qmap['max-keys']) ? max(0, (int) $qmap['max-keys']) : 1000;
    $v2 = ($qmap['list-type'] ?? '') === '2';
    $after = '';
    if ($v2) {
        if (isset($qmap['continuation-token']) && str_starts_with($qmap['continuation-token'], 'next:')) {
            $after = substr($qmap['continuation-token'], 5);
        } elseif (isset($qmap['start-after'])) {
            $after = $qmap['start-after'];
        }
    } elseif (isset($qmap['marker'])) {
        $after = $qmap['marker'];
    }

    $keys = array_keys($objects);
    sort($keys, SORT_STRING);
    $items = []; // [sortName, 'content'|'prefix', payload]
    $seenPrefixes = [];
    foreach ($keys as $k) {
        if ($prefix !== '' && !str_starts_with($k, $prefix)) {
            continue;
        }
        $rest = $prefix === '' ? $k : substr($k, strlen($prefix));
        if ($delimiter !== '') {
            $pos = strpos($rest, $delimiter);
            if ($pos !== false) {
                $cp = $prefix . substr($rest, 0, $pos + strlen($delimiter));
                if (!isset($seenPrefixes[$cp])) {
                    $seenPrefixes[$cp] = true;
                    $items[] = [$cp, 'prefix', $cp];
                }
                continue;
            }
        }
        $items[] = [$k, 'content', $k];
    }
    usort($items, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));
    if ($after !== '') {
        $items = array_values(array_filter($items, static fn (array $it): bool => strcmp($it[0], $after) > 0));
    }
    $truncated = false;
    if ($maxKeys >= 0 && count($items) > $maxKeys) {
        $truncated = true;
        $items = array_slice($items, 0, $maxKeys);
    }
    $lastName = $items !== [] ? $items[count($items) - 1][0] : '';
    $contentsXml = '';
    $prefixesXml = '';
    $contentCount = 0;
    $prefixCount = 0;
    foreach ($items as [$sortName, $type, $payload]) {
        if ($type === 'prefix') {
            $prefixCount++;
            $prefixesXml .= '<CommonPrefixes><Prefix>' . s3_xml_escape($payload) . '</Prefix></CommonPrefixes>';
            continue;
        }
        $contentCount++;
        $obj = $objects[$payload];
        $contentsXml .= '<Contents><Key>' . s3_xml_escape($payload) . '</Key>'
            . '<LastModified>' . gmdate('Y-m-d\TH:i:s\Z', (int) $obj['modified']) . '</LastModified>'
            . '<ETag>&quot;' . s3_xml_escape((string) $obj['etag']) . '&quot;</ETag>'
            . '<Size>' . (int) $obj['size'] . '</Size><StorageClass>STANDARD</StorageClass></Contents>';
    }
    header('Content-Type: application/xml');
    $xml = '<?xml version="1.0" encoding="UTF-8"?><ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
        . '<Name>' . s3_xml_escape($bucket) . '</Name><Prefix>' . s3_xml_escape($prefix) . '</Prefix>'
        . '<MaxKeys>' . $maxKeys . '</MaxKeys><IsTruncated>' . ($truncated ? 'true' : 'false') . '</IsTruncated>';
    if ($v2) {
        $xml .= '<KeyCount>' . ($contentCount + $prefixCount) . '</KeyCount>'
            . (isset($qmap['continuation-token']) ? '<ContinuationToken>' . s3_xml_escape($qmap['continuation-token']) . '</ContinuationToken>' : '')
            . ($truncated && $lastName !== '' ? '<NextContinuationToken>next:' . s3_xml_escape($lastName) . '</NextContinuationToken>' : '')
            . (isset($qmap['start-after']) ? '<StartAfter>' . s3_xml_escape($qmap['start-after']) . '</StartAfter>' : '');
    } else {
        $xml .= '<Marker>' . s3_xml_escape($qmap['marker'] ?? '') . '</Marker>'
            . ($truncated && $lastName !== '' ? '<NextMarker>' . s3_xml_escape($lastName) . '</NextMarker>' : '');
    }
    $xml .= $contentsXml . $prefixesXml . '</ListBucketResult>';
    echo $xml;
    exit;
}

if ($key === '') {
    s3_error(400, 'InvalidRequest', 'object key is required for ' . $method);
}

if ($method === 'HEAD' || $method === 'GET') {
    if (!isset($objects[$key])) {
        if ($method === 'HEAD') {
            http_response_code(404);
            header('Content-Type: application/xml');
            exit;
        }
        s3_error(404, 'NoSuchKey', 'The specified key does not exist.');
    }
    $obj = $objects[$key];
    $data = base64_decode((string) $obj['data']);
    $len = strlen($data);
    header('Content-Type: ' . ($obj['content_type'] ?? 'application/octet-stream'));
    header('ETag: "' . $obj['etag'] . '"');
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', (int) $obj['modified']) . ' GMT');
    header('Accept-Ranges: bytes');
    if ($method === 'HEAD') {
        header('Content-Length: ' . $len);
        exit;
    }
    if (!empty($qmap['response-content-disposition'])) {
        header('Content-Disposition: ' . str_replace(["\r", "\n"], '', $qmap['response-content-disposition']));
    }
    $range = $headers['range'] ?? '';
    if ($range !== '' && preg_match('/^bytes=(\d*)-(\d*)$/', $range, $m)) {
        $start = $m[1] === '' ? 0 : (int) $m[1];
        $end = $m[2] === '' ? $len - 1 : (int) $m[2];
        if ($m[1] === '' && $m[2] !== '') {
            $start = max(0, $len - (int) $m[2]);
            $end = $len - 1;
        }
        $end = min($end, max(0, $len - 1));
        if ($start > $end || $start >= $len) {
            http_response_code(416);
            exit;
        }
        http_response_code(206);
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $len);
        $slice = substr($data, $start, $end - $start + 1);
        header('Content-Length: ' . strlen($slice));
        echo $slice;
        exit;
    }
    header('Content-Length: ' . $len);
    echo $data;
    exit;
}

if ($method === 'PUT') {
    $copySource = $headers['x-amz-copy-source'] ?? '';
    if ($copySource !== '') {
        $decoded = rawurldecode($copySource);
        $decoded = ltrim($decoded, '/');
        $slash = strpos($decoded, '/');
        $srcKey = $slash === false ? $decoded : substr($decoded, $slash + 1);
        if (!isset($objects[$srcKey])) {
            s3_error(404, 'NoSuchKey', 'The specified copy source does not exist.');
        }
        $src = $objects[$srcKey];
        $objects[$key] = [
            'size' => $src['size'],
            'modified' => time(),
            'content_type' => $src['content_type'] ?? 'application/octet-stream',
            'etag' => $src['etag'] ?? md5((string) base64_decode((string) $src['data'])),
            'data' => $src['data'],
        ];
        s3_save($stateFile, $state);
        header('Content-Type: application/xml');
        echo '<?xml version="1.0" encoding="UTF-8"?><CopyObjectResult><LastModified>'
            . gmdate('Y-m-d\TH:i:s\Z') . '</LastModified><ETag>&quot;' . $objects[$key]['etag'] . '&quot;</ETag></CopyObjectResult>';
        exit;
    }
    $etag = md5($body);
    $objects[$key] = [
        'size' => strlen($body),
        'modified' => time(),
        'content_type' => $headers['content-type'] ?? 'application/octet-stream',
        'etag' => $etag,
        'data' => base64_encode($body),
    ];
    s3_save($stateFile, $state);
    header('ETag: "' . $etag . '"');
    http_response_code(200);
    header('Content-Length: 0');
    exit;
}

if ($method === 'DELETE') {
    unset($objects[$key]);
    s3_save($stateFile, $state);
    http_response_code(204);
    exit;
}

s3_error(405, 'MethodNotAllowed', 'method not allowed: ' . $method);
