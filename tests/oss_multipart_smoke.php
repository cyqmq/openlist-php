<?php

declare(strict_types=1);

/**
 * Self-contained multipart OSS uploader test (starts mock_oss_multipart.php on
 * a free localhost port). Covers V1 signing, initiate/part/complete callback,
 * sequential + multi-part concurrency, transient retry, SecurityTokenExpired
 * refresh, cross-call checkpoint resume and stale-upload recovery.
 *
 * Usage: php tests/oss_multipart_smoke.php
 */

require __DIR__ . '/../src/autoload.php';

use OpenList\Support\OssMultipartUploader;

$passed = 0;
$failed = 0;
function omck(bool $cond, string $label, mixed $debug = null): void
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

function omrm(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $e) {
        if ($e === '.' || $e === '..') {
            continue;
        }
        $p = $dir . DIRECTORY_SEPARATOR . $e;
        is_dir($p) && !is_link($p) ? omrm($p) : @unlink($p);
    }
    @rmdir($dir);
}

function omHttp(string $method, string $url, ?array $json = null): array
{
    $ch = curl_init($url);
    $headers = [];
    if ($json !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    $body = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['status' => $status, 'json' => json_decode($body, true), 'body' => $body];
}

// Allocate a free localhost port for the mock OSS server.
$probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($probe === false) {
    echo "failed to allocate port: $errstr\n";
    exit(1);
}
$name = (string) stream_socket_get_name($probe, false);
$port = (int) substr($name, strrpos($name, ':') + 1);
fclose($probe);

$root = dirname(__DIR__);
$stateDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-oss-mock-' . bin2hex(random_bytes(4));
$workDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'olphp-oss-work-' . bin2hex(random_bytes(4));
mkdir($stateDir, 0777, true);
mkdir($workDir, 0777, true);
$log = $workDir . '/mock.log';
$cmd = [PHP_BINARY];
$ini = php_ini_loaded_file();
if (is_string($ini) && $ini !== '') {
    $cmd[] = '-c';
    $cmd[] = $ini;
}
$cmd[] = '-S';
$cmd[] = '127.0.0.1:' . $port;
$cmd[] = __DIR__ . DIRECTORY_SEPARATOR . 'mock_oss_multipart.php';
$env = getenv();
if (!is_array($env)) {
    $env = [];
}
$env['MOCK_OSS_STATE'] = $stateDir;
$descriptors = [
    0 => ['pipe', 'r'],
    1 => ['file', $log, 'a'],
    2 => ['file', $log, 'a'],
];
$proc = @proc_open($cmd, $descriptors, $pipes, $root, $env, ['bypass_shell' => true]);
$base = 'http://127.0.0.1:' . $port;
$ready = false;
if (is_resource($proc)) {
    if (isset($pipes[0]) && is_resource($pipes[0])) {
        fclose($pipes[0]);
    }
    for ($i = 0; $i < 100; $i++) {
        $c = @fsockopen('127.0.0.1', $port, $en, $es, 0.2);
        if (is_resource($c)) {
            fclose($c);
            $ready = true;
            break;
        }
        $st = @proc_get_status($proc);
        if (is_array($st) && empty($st['running'])) {
            break;
        }
        usleep(50000);
    }
}
if (!$ready) {
    echo "mock OSS server failed to start\n";
    if (is_file($log)) {
        echo (string) file_get_contents($log) . "\n";
    }
    if (is_resource($proc)) {
        @proc_terminate($proc);
    }
    omrm($stateDir);
    omrm($workDir);
    exit(1);
}

$endpoint = $base . '/oss';
$statePath = $workDir . '/uploader-state';
$ctl = static function (array $body) use ($base): array {
    return omHttp('POST', $base . '/__control', $body);
};
$mockState = static function () use ($base): array {
    return omHttp('GET', $base . '/__state?with_content=1')['json'] ?? [];
};

try {
    $content = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $src = $workDir . '/source.bin';
    file_put_contents($src, $content);
    $callback = '{"callbackUrl":"http://mock/cb","callbackBody":"${size}"}';
    $callbackVar = '{"x:var":"1"}';

    // 1. Signature helper mirrors Aliyun V1 canonicalization.
    $headers = [
        'Content-MD5' => 'abc',
        'Content-Type' => 'text/plain',
        'Date' => 'D',
        'x-oss-security-token' => 'T',
        'X-OSS-Callback' => 'C',
    ];
    $resource = '/bucket/object?partNumber=1&uploadId=u';
    $sts = "PUT\nabc\ntext/plain\nD\nx-oss-callback:C\nx-oss-security-token:T\n/bucket/object?partNumber=1&uploadId=u";
    $want = base64_encode(hash_hmac('sha1', $sts, 'secret', true));
    omck(OssMultipartUploader::signatureV1('put', $headers, $resource, 'secret') === $want, 'V1 signature sorts x-oss headers and uses method/md5/type/date/resource');
    $noOss = OssMultipartUploader::signatureV1('POST', ['Content-Type' => 'application/octet-stream', 'Date' => 'D'], '/bucket/object?uploads', 'secret');
    $want2 = base64_encode(hash_hmac('sha1', "POST\n\napplication/octet-stream\nD\n/bucket/object?uploads", 'secret', true));
    omck($noOss === $want2, 'V1 signature without x-oss headers keeps blank canonical header block');

    // 2. Part size heuristic mirrors 115 Open table.
    omck(OssMultipartUploader::autoPartSize(10 * 1024 * 1024) === 20 * 1024 * 1024, 'auto part size defaults to 20 MiB');
    omck(OssMultipartUploader::autoPartSize(200 * 1024 * 1024 * 1024) === 27487791, 'auto part size scales for >128 GiB');
    omck(OssMultipartUploader::autoPartSize(900 * 1024 * 1024 * 1024) === 109951163, 'auto part size scales for >768 GiB');
    omck(OssMultipartUploader::autoPartSize(999999999, 16) === 16, 'explicit part size override is honored');

    // 2b. Object URL builder handles region endpoints, bucket-prefixed hosts, proxies and schemeless endpoints.
    omck(
        OssMultipartUploader::objectUrl('https://oss-cn-shenzhen.aliyuncs.com', 'my-bucket', 'a/b c.bin') === 'https://my-bucket.oss-cn-shenzhen.aliyuncs.com/a/b%20c.bin',
        'objectUrl prepends bucket to a region endpoint and encodes object segments'
    );
    omck(
        OssMultipartUploader::objectUrl('https://my-bucket.oss-cn-shenzhen.aliyuncs.com', 'my-bucket', 'x.txt') === 'https://my-bucket.oss-cn-shenzhen.aliyuncs.com/x.txt',
        'objectUrl does not duplicate an existing bucket host prefix'
    );
    omck(
        OssMultipartUploader::objectUrl('http://127.0.0.1:5264/oss', 'my-bucket', 'x y.txt') === 'http://127.0.0.1:5264/oss/x%20y.txt',
        'objectUrl preserves path-prefix proxy endpoints without adding a bucket host'
    );
    omck(
        OssMultipartUploader::objectUrl('oss-cn-shenzhen.aliyuncs.com', 'b', 'k') === 'https://b.oss-cn-shenzhen.aliyuncs.com/k',
        'objectUrl defaults schemeless endpoints to https and prepends bucket'
    );

    // 3. Full multipart upload with special characters, sequential + SHA1 params, callbacks.
    $ctl(['reset' => true]);
    $uploader = new OssMultipartUploader([
        'endpoint' => $endpoint,
        'bucket' => 'test-bucket',
        'object' => 'dir/测试 文件.bin',
        'access_key_id' => 'AKOSS',
        'access_key_secret' => 'OSS-SECRET',
        'security_token' => 'SEC-1',
        'user_agent' => 'olphp-oss-test/1.0',
        'callback' => $callback,
        'callback_var' => $callbackVar,
        'sequential' => true,
        'enable_sha1' => true,
        'concurrency' => 4, // forced to 1 because sequential=true
        'part_size' => 16,
        'resume_key' => 'basic-test',
        'state_dir' => $statePath,
        'max_retries' => 2,
        'retry_delay_ms' => 0,
    ]);
    $res = $uploader->upload($src);
    $object = $mockState()['objects']['dir/测试 文件.bin'] ?? null;
    omck(($res['json']['state'] ?? false) === true && ($res['json']['data']['pick_code'] ?? '') !== '', 'complete callback JSON is returned to caller', $res['json'] ?? $res['body']);
    omck($object !== null && base64_decode((string) $object['content']) === $content && $object['size'] === strlen($content), 'uploaded object content is reassembled from all parts', $object);
    omck(($object['parts'] ?? []) === [1, 2, 3, 4], '4 parts uploaded in order', $object['parts'] ?? null);
    omck(($object['sequential'] ?? false) === true && ($object['enable_sha1'] ?? false) === true, 'initiate carries sequential and x-oss-enable-sha1 subresources');
    omck(($object['callback'] ?? '') === base64_encode($callback) && ($object['callback_var'] ?? '') === base64_encode($callbackVar), 'complete carries base64 callback and callback-var headers');
    $ms = $mockState();
    omck(count($ms['part_requests'] ?? []) === 4 && array_column($ms['part_requests'], 'part') === [1, 2, 3, 4], 'sequential mode uploads parts one by one in order', $ms['part_requests'] ?? null);
    omck(!is_file($statePath . '/' . hash('sha256', 'basic-test') . '.json'), 'checkpoint file removed after successful completion');

    // 4. SecurityTokenExpired triggers refresher and retries same upload.
    $ctl(['reset' => true, 'expected_token' => 'SEC-2']);
    $refreshed = 0;
    $refresher = static function () use (&$refreshed): array {
        $refreshed++;
        return ['access_key_id' => 'AKOSS', 'access_key_secret' => 'OSS-SECRET', 'security_token' => 'SEC-2'];
    };
    $u2 = new OssMultipartUploader([
        'endpoint' => $endpoint,
        'bucket' => 'test-bucket',
        'object' => 'refresh.bin',
        'access_key_id' => 'AKOSS',
        'access_key_secret' => 'OSS-SECRET',
        'security_token' => 'SEC-1',
        'part_size' => 8,
        'sequential' => true,
        'state_dir' => $statePath,
        'max_retries' => 1,
        'retry_delay_ms' => 0,
        'token_refresher' => $refresher,
    ]);
    $res2 = $u2->upload($src);
    $obj2 = $mockState()['objects']['refresh.bin'] ?? null;
    omck(($res2['status'] ?? 0) === 200 && $refreshed === 1 && $obj2 !== null && base64_decode((string) $obj2['content']) === $content, 'SecurityTokenExpired refresher updates credentials and completes upload', ['refreshed' => $refreshed, 'status' => $res2['status'] ?? null]);

    // 5. Transient part failure is retried up to max_retries.
    $ctl(['reset' => true, 'faults' => ['fail_part' => 2, 'fail_remaining' => 2]]);
    $u3 = new OssMultipartUploader([
        'endpoint' => $endpoint,
        'bucket' => 'test-bucket',
        'object' => 'retry.bin',
        'access_key_id' => 'AKOSS',
        'access_key_secret' => 'OSS-SECRET',
        'security_token' => 'SEC-1',
        'part_size' => 20,
        'sequential' => true,
        'state_dir' => $statePath,
        'max_retries' => 3,
        'retry_delay_ms' => 0,
    ]);
    $res3 = $u3->upload($src);
    $ms3 = $mockState();
    $obj3 = $ms3['objects']['retry.bin'] ?? null;
    $p2 = 0;
    foreach ($ms3['part_requests'] ?? [] as $r) {
        if ((int) ($r['part'] ?? 0) === 2) {
            $p2++;
        }
    }
    omck(($res3['status'] ?? 0) === 200 && $obj3 !== null && base64_decode((string) $obj3['content']) === $content, 'transient HTTP 500 part failure ends in a complete object');
    omck($p2 === 3, 'failed part 2 was attempted 3 times before succeeding', $p2);

    // 6. Cross-call checkpoint resume: first uploader fails on last part, second resumes.
    $ctl(['reset' => true, 'faults' => ['fail_part' => 4, 'fail_remaining' => 100]]);
    $resumeKey = 'resume-key-1';
    $stateFile = $statePath . '/' . hash('sha256', $resumeKey) . '.json';
    $cfgResume = [
        'endpoint' => $endpoint,
        'bucket' => 'test-bucket',
        'object' => 'resume.bin',
        'access_key_id' => 'AKOSS',
        'access_key_secret' => 'OSS-SECRET',
        'security_token' => 'SEC-1',
        'part_size' => 10,
        'sequential' => false,
        'concurrency' => 2,
        'resume_key' => $resumeKey,
        'state_dir' => $statePath,
        'max_retries' => 1,
        'retry_delay_ms' => 0,
    ];
    $threw = false;
    try {
        (new OssMultipartUploader($cfgResume))->upload($src);
    } catch (\RuntimeException $e) {
        $threw = true;
    }
    $saved = is_file($stateFile) ? json_decode((string) file_get_contents($stateFile), true) : null;
    $firstUploadId = is_array($saved) ? (string) ($saved['upload_id'] ?? '') : '';
    omck($threw && is_array($saved) && $firstUploadId !== '' && count($saved['parts'] ?? []) === 3, 'failed upload leaves checkpoint with uploadId and completed parts', $saved);
    $ctl(['clear_faults' => true]);
    $res4 = (new OssMultipartUploader($cfgResume))->upload($src);
    $ms4 = $mockState();
    $obj4 = $ms4['objects']['resume.bin'] ?? null;
    $part1Reqs = 0;
    $part4Reqs = 0;
    foreach ($ms4['part_requests'] ?? [] as $r) {
        if ((string) ($r['uploadId'] ?? '') !== $firstUploadId) {
            continue;
        }
        if ((int) ($r['part'] ?? 0) === 1) {
            $part1Reqs++;
        }
        if ((int) ($r['part'] ?? 0) === 4) {
            $part4Reqs++;
        }
    }
    omck(($res4['status'] ?? 0) === 200 && $obj4 !== null && base64_decode((string) $obj4['content']) === $content, 'second call resumes and completes the same object');
    omck($part1Reqs === 1 && $part4Reqs >= 2, 'resume reused uploadId and did not re-upload already completed part 1', ['part1' => $part1Reqs, 'part4' => $part4Reqs, 'upload' => $firstUploadId]);
    omck(!is_file($stateFile), 'checkpoint removed after resumed completion');

    // 7. Stale checkpoint (uploadId gone server-side) restarts automatically.
    $ctl(['reset' => true, 'faults' => ['fail_part' => 2, 'fail_remaining' => 100]]);
    $resumeKey2 = 'resume-key-stale';
    $stateFile2 = $statePath . '/' . hash('sha256', $resumeKey2) . '.json';
    $cfgStale = $cfgResume;
    $cfgStale['object'] = 'stale.bin';
    $cfgStale['resume_key'] = $resumeKey2;
    $cfgStale['sequential'] = true;
    $cfgStale['concurrency'] = 1;
    try {
        (new OssMultipartUploader($cfgStale))->upload($src);
    } catch (\RuntimeException) {
    }
    $saved2 = is_file($stateFile2) ? json_decode((string) file_get_contents($stateFile2), true) : null;
    $staleId = is_array($saved2) ? (string) ($saved2['upload_id'] ?? '') : '';
    $ctl(['reset' => true]); // drops uploads on server, checkpoint file remains
    $res5 = (new OssMultipartUploader($cfgStale))->upload($src);
    $ms5 = $mockState();
    $obj5 = $ms5['objects']['stale.bin'] ?? null;
    $newIds = [];
    foreach ($ms5['part_requests'] ?? [] as $r) {
        $newIds[(string) ($r['uploadId'] ?? '')] = true;
    }
    omck($staleId !== '' && ($res5['status'] ?? 0) === 200 && $obj5 !== null && base64_decode((string) $obj5['content']) === $content, 'NoSuchUpload checkpoint is discarded and upload restarts', ['old' => $staleId, 'new' => array_keys($newIds)]);
    omck(!isset($newIds[$staleId]) && count($newIds) === 1 && !is_file($stateFile2), 'restart uses a fresh uploadId and clears the stale checkpoint', array_keys($newIds));

    // 8. Non-sequential parallel path via curl_multi.
    $ctl(['reset' => true]);
    $u6 = new OssMultipartUploader([
        'endpoint' => $endpoint,
        'bucket' => 'test-bucket',
        'object' => 'parallel.bin',
        'access_key_id' => 'AKOSS',
        'access_key_secret' => 'OSS-SECRET',
        'security_token' => 'SEC-1',
        'part_size' => 10,
        'sequential' => false,
        'concurrency' => 4,
        'state_dir' => $statePath,
        'max_retries' => 2,
        'retry_delay_ms' => 0,
    ]);
    $res6 = $u6->upload($src);
    $ms6 = $mockState();
    $obj6 = $ms6['objects']['parallel.bin'] ?? null;
    $parts6 = array_column($ms6['part_requests'] ?? [], 'part');
    sort($parts6);
    omck(($res6['status'] ?? 0) === 200 && $obj6 !== null && base64_decode((string) $obj6['content']) === $content, 'parallel curl_multi path reassembles content');
    omck($parts6 === [1, 2, 3, 4, 5, 6, 7] && ($obj6['sequential'] ?? true) === false, 'parallel path uploads every part exactly once without sequential flag', $parts6);

    // 9. Input validation.
    $empty = $workDir . '/empty.bin';
    file_put_contents($empty, '');
    $emptyThrew = false;
    try {
        (new OssMultipartUploader([
            'endpoint' => $endpoint,
            'bucket' => 'test-bucket',
            'object' => 'empty.bin',
            'access_key_id' => 'AKOSS',
            'access_key_secret' => 'OSS-SECRET',
            'part_size' => 10,
            'state_dir' => $statePath,
        ]))->upload($empty);
    } catch (\RuntimeException) {
        $emptyThrew = true;
    }
    omck($emptyThrew, 'empty source file is rejected');
} finally {
    if (is_resource($proc)) {
        @proc_terminate($proc);
        @proc_close($proc);
    }
    omrm($stateDir);
    omrm($workDir);
}

echo "\nResult: $passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
