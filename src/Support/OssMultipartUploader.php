<?php

declare(strict_types=1);

namespace OpenList\Support;

/**
 * Minimal, dependency-free Aliyun OSS multipart uploader (V1 signature).
 *
 * Mirrors the native Go SDK flow used by the 115 / 115 Open drivers:
 *   POST ?uploads[&sequential][&x-oss-enable-sha1] -> uploadId
 *   PUT  ?partNumber=N&uploadId=...                -> ETag per part
 *   POST ?uploadId=... (XML part list, callback)   -> completion / callback body
 *
 * Features:
 *  - optional checkpoint file (data/cache/oss_multipart/<sha256>.json) so the
 *    same object/upload can resume across calls or processes after failures
 *  - streaming part uploads (no full file in memory)
 *  - retry with SecurityTokenExpired hook
 *  - optional curl_multi part concurrency for non-sequential uploads
 */
final class OssMultipartUploader
{
    private const MAX_PARTS = 10000;
    private const MB = 1048576;
    private const GB = 1073741824;
    private const TB = 1099511627776;

    private string $endpoint;
    private string $bucket;
    private string $object;
    private string $accessKeyId;
    private string $accessKeySecret;
    private string $securityToken;
    private string $userAgent;
    private string $callback;
    private string $callbackVar;
    private bool $sequential;
    private bool $enableSha1;
    private int $concurrency;
    private int $partSize;
    private int $maxRetries;
    private int $retryDelayMs;
    private int $timeout;
    private string $stateDir;
    private string $resumeKey;
    private string $stateFile = '';
    /** @var callable|null */
    private $tokenRefresher;

    /**
     * @param array<string,mixed> $config
     */
    public function __construct(array $config)
    {
        $this->endpoint = trim((string) ($config['endpoint'] ?? ''));
        if ($this->endpoint !== '' && !str_contains($this->endpoint, '://')) {
            $this->endpoint = 'https://' . $this->endpoint;
        }
        $this->bucket = trim((string) ($config['bucket'] ?? ''));
        $this->object = ltrim(trim((string) ($config['object'] ?? '')), '/');
        $this->accessKeyId = (string) ($config['access_key_id'] ?? '');
        $this->accessKeySecret = (string) ($config['access_key_secret'] ?? '');
        $this->securityToken = (string) ($config['security_token'] ?? '');
        $this->userAgent = trim((string) ($config['user_agent'] ?? ''));
        $this->callback = (string) ($config['callback'] ?? '');
        $this->callbackVar = (string) ($config['callback_var'] ?? '');
        $this->sequential = !empty($config['sequential']);
        $this->enableSha1 = !empty($config['enable_sha1']);
        $c = (int) ($config['concurrency'] ?? 1);
        $this->concurrency = $this->sequential ? 1 : max(1, min(16, $c));
        $this->partSize = max(0, (int) ($config['part_size'] ?? 0));
        $this->maxRetries = max(1, (int) ($config['max_retries'] ?? 3));
        $this->retryDelayMs = max(0, (int) ($config['retry_delay_ms'] ?? 200));
        $this->timeout = max(0, (int) ($config['timeout'] ?? 0));
        $this->stateDir = trim((string) ($config['state_dir'] ?? ''));
        if ($this->stateDir === '') {
            $this->stateDir = Config::load()->dataDir . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'oss_multipart';
        }
        $this->resumeKey = (string) ($config['resume_key'] ?? '');
        if ($this->resumeKey !== '') {
            $this->stateFile = rtrim($this->stateDir, "/\\") . DIRECTORY_SEPARATOR . hash('sha256', $this->resumeKey) . '.json';
        }
        $refresher = $config['token_refresher'] ?? null;
        $this->tokenRefresher = is_callable($refresher) ? $refresher : null;
    }

    /**
     * Mirrors drivers/115_open/upload.go calPartSize (20 MiB, growing for very
     * large files, capped so the part count stays <= 10000).
     */
    public static function autoPartSize(int $fileSize, ?int $configured = null): int
    {
        if ($configured !== null && $configured > 0) {
            return $configured;
        }
        $size = 20 * self::MB;
        if ($fileSize > 1 * self::TB) {
            $size = 5 * self::GB;
        } elseif ($fileSize > 768 * self::GB) {
            $size = 109951163;
        } elseif ($fileSize > 512 * self::GB) {
            $size = 82463373;
        } elseif ($fileSize > 384 * self::GB) {
            $size = 54975582;
        } elseif ($fileSize > 256 * self::GB) {
            $size = 41231687;
        } elseif ($fileSize > 128 * self::GB) {
            $size = 27487791;
        }
        if ($fileSize > 0 && (int) ceil($fileSize / $size) > self::MAX_PARTS) {
            $size = (int) ceil($fileSize / self::MAX_PARTS);
            // OSS allows at most 5 GiB per part.
            $size = min($size, 5 * self::GB);
        }
        return max(1, $size);
    }

    /**
     * Build the V1 string-to-sign. $headers keys are matched case-insensitively
     * and only x-oss-* headers are canonicalized.
     *
     * @param array<string,string> $headers
     */
    public static function signatureV1(string $method, array $headers, string $resource, string $accessKeySecret): string
    {
        $lower = [];
        foreach ($headers as $k => $v) {
            $lower[strtolower((string) $k)] = trim((string) $v);
        }
        $oss = [];
        foreach ($lower as $k => $v) {
            if (str_starts_with($k, 'x-oss-')) {
                $oss[$k] = $v;
            }
        }
        ksort($oss, SORT_STRING);
        $canonicalOss = '';
        foreach ($oss as $k => $v) {
            $canonicalOss .= $k . ':' . $v . "\n";
        }
        $sts = strtoupper($method) . "\n"
            . ($lower['content-md5'] ?? '') . "\n"
            . ($lower['content-type'] ?? '') . "\n"
            . ($lower['date'] ?? '') . "\n"
            . $canonicalOss
            . $resource;
        return base64_encode(hash_hmac('sha1', $sts, $accessKeySecret, true));
    }

    /**
     * Build the public object URL from a region/proxy endpoint. Mirrors Go
     * client.Bucket(bucket).ObjectUrl: a region-only endpoint gets the bucket
     * prepended to the host; an endpoint that already carries a path prefix
     * (mock/proxy) or already begins with "<bucket>." is used as-is.
     */
    public static function objectUrl(string $endpoint, string $bucket, string $object): string
    {
        $endpoint = trim($endpoint);
        if ($endpoint !== '' && !str_contains($endpoint, '://')) {
            $endpoint = 'https://' . $endpoint;
        }
        $base = self::baseUrl($endpoint, trim($bucket));
        return rtrim($base, '/') . '/' . Path::encodePath(ltrim($object, '/'));
    }

    private static function baseUrl(string $endpoint, string $bucket): string
    {
        $parts = parse_url($endpoint);
        if (!is_array($parts)) {
            throw new \RuntimeException('invalid OSS endpoint');
        }
        $scheme = (string) ($parts['scheme'] ?? 'https');
        $host = (string) ($parts['host'] ?? '');
        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        $path = (string) ($parts['path'] ?? '');
        if ($path !== '' && $path !== '/') {
            // Mock / proxy endpoints carrying a path prefix: use it verbatim.
            return $scheme . '://' . $host . $port . rtrim($path, '/');
        }
        if ($host !== '' && $bucket !== '' && !str_starts_with($host, $bucket . '.')) {
            $host = $bucket . '.' . $host;
        }
        return $scheme . '://' . $host . $port;
    }

    /**
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
     */
    public function upload(string $sourceFile): array
    {
        $this->validate();
        clearstatcache(true, $sourceFile);
        $size = @filesize($sourceFile);
        if ($size === false || $size <= 0) {
            throw new \RuntimeException('OSS multipart source file is missing or empty');
        }
        $partSize = self::autoPartSize($size, $this->partSize > 0 ? $this->partSize : null);
        $partCount = (int) ceil($size / $partSize);
        if ($partCount > self::MAX_PARTS) {
            throw new \RuntimeException('OSS multipart part count exceeds 10000');
        }

        $freshTried = false;
        while (true) {
            $state = $this->loadState($size, $partSize);
            try {
                if (($state['upload_id'] ?? '') === '') {
                    $state['upload_id'] = $this->initiate();
                    $state['parts'] = [];
                    $this->saveState($state);
                }
                $this->uploadMissingParts($sourceFile, $size, $partSize, $partCount, $state);
                $res = $this->complete($state, $partCount);
                $this->deleteState();
                return $res;
            } catch (\RuntimeException $e) {
                if (!$freshTried
                    && ($e->getCode() === 404 || str_contains($e->getMessage(), 'NoSuchUpload'))
                    && ($state['upload_id'] ?? '') !== '') {
                    // Stale checkpoint: discard and start a fresh multipart upload once.
                    $freshTried = true;
                    $this->deleteState();
                    continue;
                }
                throw $e;
            }
        }
    }

    public function stateFile(): string
    {
        return $this->stateFile;
    }

    private function validate(): void
    {
        if ($this->endpoint === '' || parse_url($this->endpoint, PHP_URL_HOST) === null) {
            throw new \RuntimeException('OSS endpoint is required');
        }
        if ($this->bucket === '' || $this->object === '') {
            throw new \RuntimeException('OSS bucket and object are required');
        }
        if ($this->accessKeyId === '' || $this->accessKeySecret === '') {
            throw new \RuntimeException('OSS credentials are required');
        }
    }

    /** @return array<string,mixed> */
    private function loadState(int $size, int $partSize): array
    {
        $base = [
            'version' => 1,
            'upload_id' => '',
            'bucket' => $this->bucket,
            'object' => $this->object,
            'size' => $size,
            'part_size' => $partSize,
            'parts' => [],
        ];
        if ($this->stateFile === '' || !is_file($this->stateFile)) {
            return $base;
        }
        $raw = @file_get_contents($this->stateFile);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return $base;
        }
        if (($decoded['bucket'] ?? '') !== $this->bucket
            || ($decoded['object'] ?? '') !== $this->object
            || (int) ($decoded['size'] ?? -1) !== $size
            || (int) ($decoded['part_size'] ?? -1) !== $partSize) {
            return $base;
        }
        $decoded['parts'] = is_array($decoded['parts'] ?? null) ? $decoded['parts'] : [];
        return array_merge($base, $decoded);
    }

    /** @param array<string,mixed> $state */
    private function saveState(array $state): void
    {
        if ($this->stateFile === '') {
            return;
        }
        $dir = dirname($this->stateFile);
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException('failed to create OSS multipart state dir: ' . $dir);
        }
        $json = (string) json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $tmp = $this->stateFile . '.tmp' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $json, LOCK_EX) !== false) {
            @rename($tmp, $this->stateFile);
            if (is_file($tmp)) {
                @unlink($tmp);
                @file_put_contents($this->stateFile, $json, LOCK_EX);
            }
        } else {
            @file_put_contents($this->stateFile, $json, LOCK_EX);
        }
    }

    private function deleteState(): void
    {
        if ($this->stateFile !== '' && is_file($this->stateFile)) {
            @unlink($this->stateFile);
        }
    }

    private function initiate(): string
    {
        $query = ['uploads' => ''];
        if ($this->sequential) {
            $query['sequential'] = '';
        }
        if ($this->enableSha1) {
            $query['x-oss-enable-sha1'] = '';
        }
        $res = $this->send('POST', $query, ['Content-Type' => 'application/octet-stream'], null, null, 0, 0, false);
        $res = $this->ensureHttpOk('initiate', $res);
        $uploadId = '';
        if (preg_match('#<UploadId>([^<]+)</UploadId>#i', $res['body'], $m)) {
            $uploadId = html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
        }
        if ($uploadId === '') {
            throw new \RuntimeException('OSS initiate multipart upload returned no UploadId: ' . substr($res['body'], 0, 300));
        }
        return $uploadId;
    }

    /**
     * @param array<string,mixed> $state
     */
    private function uploadMissingParts(string $sourceFile, int $size, int $partSize, int $partCount, array &$state): void
    {
        $missing = [];
        for ($n = 1; $n <= $partCount; $n++) {
            $offset = ($n - 1) * $partSize;
            $len = min($partSize, $size - $offset);
            $saved = $state['parts'][$n] ?? ($state['parts'][(string) $n] ?? null);
            if (is_array($saved) && (int) ($saved['size'] ?? -1) === $len && trim((string) ($saved['etag'] ?? '')) !== '') {
                continue;
            }
            $missing[] = $n;
        }
        if ($missing === []) {
            return;
        }
        if ($this->concurrency <= 1 || count($missing) === 1) {
            foreach ($missing as $n) {
                $this->uploadPartWithRetry($sourceFile, $size, $partSize, $state, $n);
            }
            return;
        }
        // Parallel batches, then retry failed parts individually (which also handles token refresh).
        foreach (array_chunk($missing, $this->concurrency) as $batch) {
            $failed = $this->uploadPartBatch($sourceFile, $size, $partSize, $state, $batch);
            foreach ($failed as $n) {
                $this->uploadPartWithRetry($sourceFile, $size, $partSize, $state, $n);
            }
        }
    }

    /** @param array<string,mixed> $state */
    private function uploadPartWithRetry(string $sourceFile, int $size, int $partSize, array &$state, int $n): void
    {
        $offset = ($n - 1) * $partSize;
        $len = min($partSize, $size - $offset);
        $md5 = $this->sliceMd5($sourceFile, $offset, $len);
        $query = ['partNumber' => (string) $n, 'uploadId' => (string) $state['upload_id']];
        $extra = ['Content-MD5' => $md5, 'Content-Length' => (string) $len];
        $res = $this->send('PUT', $query, $extra, null, $sourceFile, $offset, $len, false);
        $res = $this->ensureHttpOk('upload part ' . $n, $res);
        $etag = $this->extractEtag($res);
        if ($etag === '') {
            throw new \RuntimeException('OSS upload part ' . $n . ' returned no ETag');
        }
        $state['parts'][$n] = ['etag' => $etag, 'size' => $len];
        $this->saveState($state);
    }

    /**
     * @param array<string,mixed> $state
     * @param array<int,int> $numbers
     * @return array<int,int> failed part numbers
     */
    private function uploadPartBatch(string $sourceFile, int $size, int $partSize, array &$state, array $numbers): array
    {
        $mh = curl_multi_init();
        $items = [];
        foreach ($numbers as $n) {
            $offset = ($n - 1) * $partSize;
            $len = min($partSize, $size - $offset);
            $md5 = $this->sliceMd5($sourceFile, $offset, $len);
            $query = ['partNumber' => (string) $n, 'uploadId' => (string) $state['upload_id']];
            $extra = ['Content-MD5' => $md5, 'Content-Length' => (string) $len];
            $headers = [];
            [$ch, $fh] = $this->createHandle('PUT', $query, $extra, null, $sourceFile, $offset, $len, false, $headers);
            curl_multi_add_handle($mh, $ch);
            $items[] = ['n' => $n, 'ch' => $ch, 'fh' => $fh, 'headers' => &$headers, 'offset' => $offset, 'len' => $len];
            unset($headers);
        }
        // Rebind header arrays by reference-safe indexes: PHP references above are
        // preserved through the $items array; run the multi loop.
        do {
            $mrc = curl_multi_exec($mh, $running);
            if ($running > 0) {
                curl_multi_select($mh, 1.0);
            }
        } while ($running > 0 && $mrc === CURLM_OK);

        $failed = [];
        foreach ($items as $it) {
            $ch = $it['ch'];
            $body = (string) curl_multi_getcontent($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $errno = curl_errno($ch);
            $headers = $it['headers'];
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            if (is_resource($it['fh'])) {
                fclose($it['fh']);
            }
            if ($errno !== 0 || $status < 200 || $status >= 300) {
                $failed[] = $it['n'];
                continue;
            }
            $etag = trim((string) ($headers['etag'] ?? ''));
            if ($etag === '' && preg_match('#<ETag>([^<]+)</ETag>#i', $body, $m)) {
                $etag = html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
            }
            if ($etag === '') {
                $failed[] = $it['n'];
                continue;
            }
            $state['parts'][$it['n']] = ['etag' => $etag, 'size' => $it['len']];
        }
        curl_multi_close($mh);
        if ($state['parts'] !== []) {
            $this->saveState($state);
        }
        return $failed;
    }

    /** @param array<string,mixed> $state */
    private function complete(array $state, int $partCount): array
    {
        $xml = '<CompleteMultipartUpload>';
        for ($n = 1; $n <= $partCount; $n++) {
            $etag = (string) ($state['parts'][$n]['etag'] ?? '');
            if ($etag === '') {
                throw new \RuntimeException('OSS multipart missing ETag for part ' . $n);
            }
            $xml .= '<Part><PartNumber>' . $n . '</PartNumber><ETag>'
                . htmlspecialchars($etag, ENT_QUOTES | ENT_XML1, 'UTF-8')
                . '</ETag></Part>';
        }
        $xml .= '</CompleteMultipartUpload>';
        $query = ['uploadId' => (string) $state['upload_id']];
        $res = $this->send('POST', $query, ['Content-Type' => 'application/xml'], $xml, null, 0, 0, true);
        $res = $this->ensureHttpOk('complete', $res);
        return $res;
    }

    /**
     * @param array{status:int,headers:array<string,string>,body:string,json:mixed} $res
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
     */
    private function ensureHttpOk(string $stage, array $res): array
    {
        if ($res['status'] >= 200 && $res['status'] < 300) {
            return $res;
        }
        $err = $this->parseError($res);
        throw new \RuntimeException(
            'OSS ' . $stage . ' failed: HTTP ' . $res['status']
            . ($err['code'] !== '' ? ' ' . $err['code'] : '')
            . ($err['message'] !== '' ? ': ' . $err['message'] : ''),
            $res['status']
        );
    }

    /**
     * @param array{status:int,headers:array<string,string>,body:string,json:mixed} $res
     * @return array{code:string,message:string}
     */
    private function parseError(array $res): array
    {
        $code = '';
        $message = '';
        if (preg_match('#<Code>([^<]+)</Code>#i', $res['body'], $m)) {
            $code = html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
        }
        if (preg_match('#<Message>([^<]*)</Message>#i', $res['body'], $m)) {
            $message = html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
        }
        if ($code === '' && is_array($res['json'])) {
            $code = (string) ($res['json']['Code'] ?? ($res['json']['code'] ?? ''));
            $message = (string) ($res['json']['Message'] ?? ($res['json']['message'] ?? ($res['json']['error'] ?? '')));
        }
        return ['code' => $code, 'message' => $message];
    }

    /**
     * @param array{status:int,headers:array<string,string>,body:string,json:mixed} $res
     */
    private function extractEtag(array $res): string
    {
        $etag = trim((string) ($res['headers']['etag'] ?? ''));
        if ($etag === '' && preg_match('#<ETag>([^<]+)</ETag>#i', $res['body'], $m)) {
            $etag = html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
        }
        return trim($etag);
    }

    /**
     * Execute a signed request with retries and optional token refresh.
     *
     * @param array<string,string> $query
     * @param array<string,string> $extra
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
     */
    private function send(string $method, array $query, array $extra, ?string $body, ?string $file, int $offset, int $length, bool $withCallback): array
    {
        $attempt = 0;
        $refreshed = false;
        while (true) {
            $headers = [];
            [$ch, $fh] = $this->createHandle($method, $query, $extra, $body, $file, $offset, $length, $withCallback, $headers);
            $out = curl_exec($ch);
            $errno = curl_errno($ch);
            $error = curl_error($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            if (is_resource($fh)) {
                fclose($fh);
            }
            if ($out === false || $errno !== 0) {
                $res = ['status' => 0, 'headers' => $headers, 'body' => '', 'json' => null];
                $attempt++;
                if ($attempt >= $this->maxRetries) {
                    throw new \RuntimeException('OSS ' . $method . ' request failed: ' . ($error !== '' ? $error : 'curl error ' . $errno));
                }
                $this->sleepBeforeRetry($attempt);
                continue;
            }
            $text = (string) $out;
            $trim = ltrim($text);
            $json = null;
            if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
                $decoded = json_decode($text, true);
                if (is_array($decoded)) {
                    $json = $decoded;
                }
            }
            $res = ['status' => $status, 'headers' => $headers, 'body' => $text, 'json' => $json];
            if ($status >= 200 && $status < 300) {
                return $res;
            }
            $err = $this->parseError($res);
            if ($err['code'] === 'SecurityTokenExpired' && !$refreshed && $this->tokenRefresher !== null) {
                $refreshed = true;
                $this->refreshToken();
                continue;
            }
            $attempt++;
            if ($attempt >= $this->maxRetries) {
                throw new \RuntimeException(
                    'OSS ' . $method . ' request failed: HTTP ' . $status
                    . ($err['code'] !== '' ? ' ' . $err['code'] : '')
                    . ($err['message'] !== '' ? ': ' . $err['message'] : ''),
                    $status
                );
            }
            $this->sleepBeforeRetry($attempt);
        }
    }

    private function sleepBeforeRetry(int $attempt): void
    {
        if ($this->retryDelayMs > 0) {
            usleep($this->retryDelayMs * $attempt * 1000);
        }
    }

    private function refreshToken(): void
    {
        if ($this->tokenRefresher === null) {
            return;
        }
        $new = ($this->tokenRefresher)();
        if (!is_array($new)) {
            throw new \RuntimeException('OSS token refresher returned invalid data');
        }
        if (isset($new['access_key_id'])) {
            $this->accessKeyId = (string) $new['access_key_id'];
        }
        if (isset($new['access_key_secret'])) {
            $this->accessKeySecret = (string) $new['access_key_secret'];
        }
        if (isset($new['security_token'])) {
            $this->securityToken = (string) $new['security_token'];
        }
        if (isset($new['endpoint']) && trim((string) $new['endpoint']) !== '') {
            $ep = trim((string) $new['endpoint']);
            if (!str_contains($ep, '://')) {
                $ep = 'https://' . $ep;
            }
            $this->endpoint = $ep;
        }
    }

    /**
     * Create a curl handle for one signed request using the current token.
     *
     * @param array<string,string> $query
     * @param array<string,string> $extra
     * @param array<string,string> $respHeaders
     * @return array{0:\CurlHandle,1:resource|null}
     */
    private function createHandle(string $method, array $query, array $extra, ?string $body, ?string $file, int $offset, int $length, bool $withCallback, array &$respHeaders): array
    {
        $respHeaders = [];
        $now = gmdate('D, d M Y H:i:s \G\M\T');
        $headers = ['date' => $now];
        foreach ($extra as $k => $v) {
            $headers[strtolower((string) $k)] = trim((string) $v);
        }
        $headers['x-oss-security-token'] = $this->securityToken;
        if ($withCallback && $this->callback !== '') {
            $headers['x-oss-callback'] = base64_encode($this->callback);
            if ($this->callbackVar !== '') {
                $headers['x-oss-callback-var'] = base64_encode($this->callbackVar);
            }
        }
        if ($body !== null) {
            if (!isset($headers['content-type'])) {
                // PHP curl adds application/x-www-form-urlencoded for string bodies;
                // always sign an explicit content type to keep V1 signatures valid.
                $headers['content-type'] = 'application/octet-stream';
            }
            if (!isset($headers['content-length'])) {
                $headers['content-length'] = (string) strlen($body);
            }
        }
        [$url, $canonicalQuery] = $this->buildUrl($query);
        $resource = '/' . $this->bucket . '/' . $this->object . ($canonicalQuery !== '' ? '?' . $canonicalQuery : '');
        $signature = self::signatureV1($method, $headers, $resource, $this->accessKeySecret);
        $headers['authorization'] = 'OSS ' . $this->accessKeyId . ':' . $signature;

        $names = [
            'authorization' => 'Authorization',
            'content-length' => 'Content-Length',
            'content-md5' => 'Content-MD5',
            'content-type' => 'Content-Type',
            'date' => 'Date',
            'x-oss-security-token' => 'x-oss-security-token',
            'x-oss-callback' => 'x-oss-callback',
            'x-oss-callback-var' => 'x-oss-callback-var',
        ];
        $lines = [];
        foreach ($headers as $k => $v) {
            if ($k === 'authorization' || isset($names[$k])) {
                $lines[] = ($names[$k] ?? $k) . ': ' . $v;
            }
        }
        if ($this->userAgent !== '') {
            $lines[] = 'User-Agent: ' . $this->userAgent;
        }
        $lines[] = 'Expect:';

        $ch = curl_init($url);
        $opts = [
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                if (preg_match('#^HTTP/\S+\s+\d{3}#', $line)) {
                    $respHeaders = [];
                    return strlen($line);
                }
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $respHeaders[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                }
                return strlen($line);
            },
        ];
        $fh = null;
        if ($file !== null) {
            $fh = @fopen($file, 'rb');
            if ($fh === false) {
                curl_close($ch);
                throw new \RuntimeException('failed to open OSS upload source file');
            }
            if ($offset > 0) {
                fseek($fh, $offset);
            }
            $opts[CURLOPT_UPLOAD] = true;
            $opts[CURLOPT_INFILE] = $fh;
            $opts[CURLOPT_INFILESIZE] = $length;
        } elseif ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        } elseif (in_array(strtoupper($method), ['POST', 'PUT', 'PATCH'], true)) {
            $opts[CURLOPT_POSTFIELDS] = '';
        }
        curl_setopt_array($ch, $opts);
        return [$ch, $fh];
    }

    /**
     * @param array<string,string> $query
     * @return array{0:string,1:string} full URL and canonicalized query
     */
    private function buildUrl(array $query): array
    {
        $url = self::objectUrl($this->endpoint, $this->bucket, $this->object);
        if ($query === []) {
            return [$url, ''];
        }
        $keys = array_keys($query);
        $keys = array_map('strval', $keys);
        sort($keys, SORT_STRING);
        $urlParts = [];
        $canonParts = [];
        foreach ($keys as $k) {
            $v = (string) $query[$k];
            $encK = rawurlencode($k);
            if ($v === '') {
                $urlParts[] = $encK;
                $canonParts[] = $encK;
            } else {
                $encV = rawurlencode($v);
                $urlParts[] = $encK . '=' . $encV;
                $canonParts[] = $encK . '=' . $encV;
            }
        }
        return [$url . '?' . implode('&', $urlParts), implode('&', $canonParts)];
    }

    private function sliceMd5(string $file, int $offset, int $length): string
    {
        $fh = @fopen($file, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open OSS upload source file');
        }
        try {
            if ($offset > 0) {
                fseek($fh, $offset);
            }
            $ctx = hash_init('md5');
            $remain = $length;
            while ($remain > 0 && !feof($fh)) {
                $chunk = fread($fh, min(1048576, $remain));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                hash_update($ctx, $chunk);
                $remain -= strlen($chunk);
            }
            if ($remain > 0) {
                throw new \RuntimeException('unexpected end of file while hashing OSS part');
            }
            return base64_encode(hash_final($ctx, true));
        } finally {
            fclose($fh);
        }
    }
}
