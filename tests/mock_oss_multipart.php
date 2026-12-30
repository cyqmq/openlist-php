<?php

declare(strict_types=1);

/**
 * Mock Aliyun OSS multipart endpoint for tests.
 *
 * Run:
 *   MOCK_OSS_STATE=<dir> php -S 127.0.0.1:5264 tests/mock_oss_multipart.php
 *
 * Point uploader endpoint at http://127.0.0.1:5264/oss (path-prefix mode).
 * Endpoints:
 *   POST  /oss/<object>?uploads[&sequential][&x-oss-enable-sha1]
 *   PUT   /oss/<object>?partNumber=N&uploadId=ID
 *   POST  /oss/<object>?uploadId=ID         (CompleteMultipartUpload XML)
 *   DELETE /oss/<object>?uploadId=ID        (AbortMultipartUpload)
 *   GET   /__state                           inspect mock state
 *   POST  /__control                         reset / set expected_token / faults
 */

$stateDir = getenv('MOCK_OSS_STATE') ?: (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'openlist-php-mock-oss');
if (!is_dir($stateDir)) {
    @mkdir($stateDir, 0777, true);
}
$stateFile = $stateDir . '/state.json';
$bucket = 'test-bucket';
$ak = 'AKOSS';
$sk = 'OSS-SECRET';

function ossLoad(string $file): array
{
    $d = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
    if (!is_array($d)) {
        $d = [];
    }
    return array_merge([
        'objects' => [],
        'uploads' => [],
        'part_requests' => [],
        'next_id' => 1,
        'expected_token' => '',
        'faults' => [],
    ], $d);
}

function ossSave(string $file, array $state): void
{
    $tmp = $file . '.tmp' . getmypid();
    file_put_contents($tmp, json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    @rename($tmp, $file);
    if (is_file($tmp)) {
        @unlink($tmp);
        file_put_contents($file, json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}

function ossJson(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function ossXmlError(string $code, string $message, int $status): void
{
    http_response_code($status);
    header('Content-Type: application/xml');
    echo '<?xml version="1.0" encoding="UTF-8"?><Error><Code>' . htmlspecialchars($code, ENT_XML1)
        . '</Code><Message>' . htmlspecialchars($message, ENT_XML1) . '</Message></Error>';
    exit;
}

function ossHeader(string $name): string
{
    $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (isset($_SERVER[$key])) {
        return trim((string) $_SERVER[$key]);
    }
    if (strtolower($name) === 'content-type' && isset($_SERVER['CONTENT_TYPE'])) {
        return trim((string) $_SERVER['CONTENT_TYPE']);
    }
    if (function_exists('getallheaders')) {
        foreach (getallheaders() as $k => $v) {
            if (strcasecmp((string) $k, $name) === 0) {
                return trim((string) $v);
            }
        }
    }
    return '';
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$state = ossLoad($stateFile);

if ($path === '/__state' && $method === 'GET') {
    foreach ($state['objects'] as $k => $o) {
        // Keep response compact: omit base64 bodies unless explicitly requested.
        if (empty($_GET['with_content'])) {
            unset($state['objects'][$k]['content']);
        }
    }
    foreach ($state['uploads'] as $k => $u) {
        if (empty($_GET['with_content'])) {
            foreach ($u['parts'] as $n => $p) {
                unset($state['uploads'][$k]['parts'][$n]['content']);
            }
        }
    }
    ossJson($state);
}

if ($path === '/__control' && $method === 'POST') {
    $in = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($in)) {
        $in = [];
    }
    if (!empty($in['reset'])) {
        $nextId = (int) ($state['next_id'] ?? 1);
        $state = [
            'objects' => [],
            'uploads' => [],
            'part_requests' => [],
            'next_id' => max(1, $nextId),
            'expected_token' => '',
            'faults' => [],
        ];
    }
    if (array_key_exists('expected_token', $in)) {
        $state['expected_token'] = (string) $in['expected_token'];
    }
    if (isset($in['faults']) && is_array($in['faults'])) {
        $state['faults'] = $in['faults'];
    }
    if (!empty($in['clear_faults'])) {
        $state['faults'] = [];
    }
    ossSave($stateFile, $state);
    ossJson(['ok' => true, 'state' => $state]);
}

if (!str_starts_with($path, '/oss/')) {
    ossJson(['error' => 'not found', 'path' => $path], 404);
}

$object = rawurldecode(substr($path, 5));
$query = [];
foreach (explode('&', (string) ($_SERVER['QUERY_STRING'] ?? '')) as $pair) {
    if ($pair === '') {
        continue;
    }
    $eq = strpos($pair, '=');
    if ($eq === false) {
        $query[rawurldecode($pair)] = '';
    } else {
        $query[rawurldecode(substr($pair, 0, $eq))] = rawurldecode(substr($pair, $eq + 1));
    }
}

// Verify V1 signature on every OSS request.
$headersForSign = [
    'content-md5' => ossHeader('Content-MD5'),
    'content-type' => ossHeader('Content-Type'),
    'date' => ossHeader('Date'),
];
if (ossHeader('x-oss-security-token') !== '') {
    $headersForSign['x-oss-security-token'] = ossHeader('x-oss-security-token');
}
if (ossHeader('x-oss-callback') !== '') {
    $headersForSign['x-oss-callback'] = ossHeader('x-oss-callback');
}
if (ossHeader('x-oss-callback-var') !== '') {
    $headersForSign['x-oss-callback-var'] = ossHeader('x-oss-callback-var');
}
$oss = [];
foreach ($headersForSign as $k => $v) {
    if (str_starts_with($k, 'x-oss-')) {
        $oss[$k] = $v;
    }
}
ksort($oss, SORT_STRING);
$canonOss = '';
foreach ($oss as $k => $v) {
    $canonOss .= $k . ':' . $v . "\n";
}
$qKeys = array_keys($query);
sort($qKeys, SORT_STRING);
$canonQ = [];
foreach ($qKeys as $k) {
    $canonQ[] = rawurlencode((string) $k) . ($query[$k] === '' ? '' : '=' . rawurlencode((string) $query[$k]));
}
$resource = '/' . $bucket . '/' . $object . ($canonQ !== [] ? '?' . implode('&', $canonQ) : '');
$sts = $method . "\n"
    . ($headersForSign['content-md5'] ?? '') . "\n"
    . ($headersForSign['content-type'] ?? '') . "\n"
    . ($headersForSign['date'] ?? '') . "\n"
    . $canonOss
    . $resource;
$expectedSig = base64_encode(hash_hmac('sha1', $sts, $sk, true));
$expectedAuth = 'OSS ' . $ak . ':' . $expectedSig;
if (ossHeader('Authorization') !== $expectedAuth) {
    ossXmlError('SignatureDoesNotMatch', 'signature mismatch; sts=' . str_replace("\n", '|', $sts), 403);
}

// Token expiry simulation: when expected_token is set, stale tokens are rejected once per value.
$expectedToken = (string) ($state['expected_token'] ?? '');
if ($expectedToken !== '' && ossHeader('x-oss-security-token') !== $expectedToken) {
    ossXmlError('SecurityTokenExpired', 'token expired', 403);
}

if ($method === 'POST' && array_key_exists('uploads', $query)) {
    $id = 'UPLOAD-' . ($state['next_id']++);
    $state['uploads'][$id] = [
        'id' => $id,
        'object' => $object,
        'bucket' => $bucket,
        'parts' => [],
        'sequential' => array_key_exists('sequential', $query),
        'enable_sha1' => array_key_exists('x-oss-enable-sha1', $query),
    ];
    ossSave($stateFile, $state);
    http_response_code(200);
    header('Content-Type: application/xml');
    echo '<?xml version="1.0" encoding="UTF-8"?>'
        . '<InitiateMultipartUploadResult><Bucket>' . htmlspecialchars($bucket, ENT_XML1)
        . '</Bucket><Key>' . htmlspecialchars($object, ENT_XML1)
        . '</Key><UploadId>' . htmlspecialchars($id, ENT_XML1) . '</UploadId></InitiateMultipartUploadResult>';
    exit;
}

if ($method === 'PUT' && isset($query['partNumber'], $query['uploadId'])) {
    $id = (string) $query['uploadId'];
    $n = (int) $query['partNumber'];
    if (!isset($state['uploads'][$id])) {
        ossXmlError('NoSuchUpload', 'upload not found: ' . $id, 404);
    }
    if (($state['uploads'][$id]['object'] ?? '') !== $object) {
        ossXmlError('InvalidArgument', 'object mismatch', 400);
    }
    $state['part_requests'][] = ['uploadId' => $id, 'part' => $n, 'method' => $method];
    $faults = $state['faults'] ?? [];
    $failPart = (int) ($faults['fail_part'] ?? 0);
    $remaining = (int) ($faults['fail_remaining'] ?? 0);
    if ($failPart > 0 && $failPart === $n && $remaining > 0) {
        $state['faults']['fail_remaining'] = $remaining - 1;
        ossSave($stateFile, $state);
        ossXmlError('InternalError', 'injected part failure', 500);
    }
    $body = (string) file_get_contents('php://input');
    if (strlen($body) === 0) {
        ossSave($stateFile, $state);
        ossXmlError('InvalidArgument', 'empty part', 400);
    }
    $md5b64 = base64_encode(md5($body, true));
    if (ossHeader('Content-MD5') !== $md5b64) {
        ossSave($stateFile, $state);
        ossXmlError('InvalidDigest', 'content md5 mismatch', 400);
    }
    $etag = '"' . md5($body) . '"';
    $state['uploads'][$id]['parts'][(string) $n] = [
        'etag' => $etag,
        'size' => strlen($body),
        'content' => base64_encode($body),
    ];
    ossSave($stateFile, $state);
    http_response_code(200);
    header('ETag: ' . $etag);
    exit;
}

if ($method === 'POST' && isset($query['uploadId'])) {
    $id = (string) $query['uploadId'];
    if (!isset($state['uploads'][$id])) {
        ossXmlError('NoSuchUpload', 'upload not found: ' . $id, 404);
    }
    $upload =& $state['uploads'][$id];
    $body = (string) file_get_contents('php://input');
    if (!preg_match_all('#<Part>\s*<PartNumber>(\d+)</PartNumber>\s*<ETag>([^<]+)</ETag>\s*</Part>#i', $body, $matches, PREG_SET_ORDER)) {
        ossXmlError('MalformedXML', 'no parts in complete body', 400);
    }
    $parts = [];
    foreach ($matches as $m) {
        $n = (string) (int) $m[1];
        $etag = html_entity_decode(trim($m[2]), ENT_QUOTES | ENT_XML1, 'UTF-8');
        if (!isset($upload['parts'][$n])) {
            ossXmlError('InvalidPart', 'missing part ' . $n, 400);
        }
        if (trim((string) $upload['parts'][$n]['etag']) !== trim($etag)) {
            ossXmlError('InvalidPart', 'etag mismatch for part ' . $n, 400);
        }
        $parts[$n] = $upload['parts'][$n];
    }
    ksort($parts, SORT_NUMERIC);
    $content = '';
    $partNumbers = [];
    foreach ($parts as $n => $p) {
        $content .= base64_decode((string) $p['content']);
        $partNumbers[] = (int) $n;
    }
    $state['objects'][$object] = [
        'object' => $object,
        'size' => strlen($content),
        'content' => base64_encode($content),
        'parts' => $partNumbers,
        'sequential' => (bool) ($upload['sequential'] ?? false),
        'enable_sha1' => (bool) ($upload['enable_sha1'] ?? false),
        'callback' => ossHeader('x-oss-callback'),
        'callback_var' => ossHeader('x-oss-callback-var'),
    ];
    unset($upload);
    unset($state['uploads'][$id]);
    ossSave($stateFile, $state);
    http_response_code(200);
    if (ossHeader('x-oss-callback') !== '') {
        header('Content-Type: application/json');
        echo json_encode([
            'state' => true,
            'code' => 0,
            'message' => '',
            'data' => ['pick_code' => 'pc-' . md5($object), 'file_id' => 'f-' . md5($object), 'size' => strlen($content)],
        ], JSON_UNESCAPED_SLASHES);
    } else {
        header('Content-Type: application/xml');
        echo '<?xml version="1.0" encoding="UTF-8"?><CompleteMultipartUploadResult><Bucket>'
            . htmlspecialchars($bucket, ENT_XML1) . '</Bucket><Key>' . htmlspecialchars($object, ENT_XML1)
            . '</Key><ETag>"' . md5($content) . '"</ETag></CompleteMultipartUploadResult>';
    }
    exit;
}

if ($method === 'DELETE' && isset($query['uploadId'])) {
    $id = (string) $query['uploadId'];
    unset($state['uploads'][$id]);
    ossSave($stateFile, $state);
    http_response_code(204);
    exit;
}

ossXmlError('InvalidRequest', 'unsupported method/query for ' . $object, 400);
