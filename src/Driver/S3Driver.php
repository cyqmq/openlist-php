<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/s3 (S3 compatible object storage client), implemented with
 * ext-curl and a self-contained AWS Signature Version 4 signer.
 *
 * Supports path-style and virtual-hosted-style addressing, ListObjects v1/v2,
 * presigned download links, CopyObject (rename/move/copy), placeholders for
 * empty directories, session tokens and custom download hosts.
 */
final class S3Driver extends AbstractDriver
{
    private string $bucket = '';
    private string $region = 'openlist';
    private string $accessKey = '';
    private string $secretKey = '';
    private string $sessionToken = '';
    private string $rootPath = '/';

    private string $scheme = 'https';
    private string $endpointHost = '';
    private ?int $endpointPort = null;
    private string $basePath = '';

    private string $customHost = '';
    private bool $enableCustomHostPresign = false;
    private int $signUrlExpire = 4;
    private string $placeholder = '';
    private bool $forcePathStyle = false;
    private string $listObjectVersion = 'v1';
    private bool $removeBucket = false;
    private bool $addFilenameToDisposition = false;
    private bool $enableDirectUpload = false;
    private string $directUploadHost = '';
    private string $userAgent = '';
    private int $multipartThreshold = 5242880;          // 5 MiB hidden addition
    private int $multipartPartSize = 5242880;           // 5 MiB S3 minimum
    private int $copyMultipartThreshold = 5000000000;   // 5 GB (Go maxCopyObjectSize)
    private int $copyPartSize = 104857600;              // 100 MiB (Go defaultCopyPartSize)

    public static function info(): array
    {
        return self::makeInfo('S3', [
            'local_sort' => true,
            'default_root' => '/',
            'check_status' => true,
        ], [
            ['name' => 'root_folder_path', 'type' => 'string', 'default' => '/', 'options' => '', 'required' => true, 'help' => ''],
            ['name' => 'bucket', 'type' => 'string', 'default' => '', 'options' => '', 'required' => true, 'help' => ''],
            ['name' => 'endpoint', 'type' => 'string', 'default' => '', 'options' => '', 'required' => true, 'help' => 'e.g. https://s3.us-east-1.amazonaws.com or http://127.0.0.1:9000'],
            ['name' => 'region', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => 'Defaults to "openlist" when empty'],
            ['name' => 'access_key_id', 'type' => 'string', 'default' => '', 'options' => '', 'required' => true, 'help' => ''],
            ['name' => 'secret_access_key', 'type' => 'string', 'default' => '', 'options' => '', 'required' => true, 'help' => ''],
            ['name' => 'session_token', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'custom_host', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => 'Custom download host / CDN domain'],
            ['name' => 'enable_custom_host_presign', 'type' => 'bool', 'default' => 'false', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'sign_url_expire', 'type' => 'number', 'default' => '4', 'options' => '', 'required' => false, 'help' => 'Presigned URL expiration in hours'],
            ['name' => 'placeholder', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => 'Placeholder file name for directories (default .openlist)'],
            ['name' => 'force_path_style', 'type' => 'bool', 'default' => 'false', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'list_object_version', 'type' => 'select', 'default' => 'v1', 'options' => 'v1,v2', 'required' => false, 'help' => ''],
            ['name' => 'remove_bucket', 'type' => 'bool', 'default' => 'false', 'options' => '', 'required' => false, 'help' => 'Remove bucket name from path when using custom host.'],
            ['name' => 'add_filename_to_disposition', 'type' => 'bool', 'default' => 'false', 'options' => '', 'required' => false, 'help' => 'Add filename to Content-Disposition header.'],
            ['name' => 'enable_direct_upload', 'type' => 'bool', 'default' => 'false', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'direct_upload_host', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'user_agent', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => 'Custom User-Agent for S3 requests.'],
        ]);
    }

    private static function toBool(mixed $v, bool $default = false): bool
    {
        if ($v === null || $v === '') {
            return $default;
        }
        if (is_bool($v)) {
            return $v;
        }
        return in_array(strtolower((string) $v), ['1', 'true', 'yes', 'on'], true);
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('The curl PHP extension is required for the S3 driver');
        }
        $this->bucket = trim((string) ($this->addition['bucket'] ?? ''));
        if ($this->bucket === '') {
            throw new \RuntimeException('bucket is required');
        }
        $endpoint = trim((string) ($this->addition['endpoint'] ?? ''));
        if ($endpoint === '') {
            throw new \RuntimeException('endpoint is required');
        }
        if (!preg_match('#^https?://#i', $endpoint)) {
            $endpoint = 'https://' . $endpoint;
        }
        $parts = parse_url($endpoint);
        if (!is_array($parts) || empty($parts['host'])) {
            throw new \RuntimeException('invalid endpoint: ' . $endpoint);
        }
        $this->scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $this->endpointHost = (string) $parts['host'];
        $this->endpointPort = isset($parts['port']) ? (int) $parts['port'] : null;
        $this->basePath = rtrim((string) ($parts['path'] ?? ''), '/');
        if ($this->basePath === '/') {
            $this->basePath = '';
        }

        $region = trim((string) ($this->addition['region'] ?? ''));
        $this->region = $region !== '' ? $region : 'openlist';
        $this->accessKey = (string) ($this->addition['access_key_id'] ?? '');
        if ($this->accessKey === '') {
            throw new \RuntimeException('access_key_id is required');
        }
        $this->secretKey = (string) ($this->addition['secret_access_key'] ?? '');
        if ($this->secretKey === '') {
            throw new \RuntimeException('secret_access_key is required');
        }
        $this->sessionToken = (string) ($this->addition['session_token'] ?? '');
        $this->rootPath = Path::fixAndClean((string) ($this->addition['root_folder_path'] ?? '/'));
        $this->customHost = trim((string) ($this->addition['custom_host'] ?? ''));
        $this->enableCustomHostPresign = self::toBool($this->addition['enable_custom_host_presign'] ?? null, false);
        $this->signUrlExpire = (int) ($this->addition['sign_url_expire'] ?? 4);
        if ($this->signUrlExpire <= 0) {
            $this->signUrlExpire = 4;
        }
        $this->placeholder = (string) ($this->addition['placeholder'] ?? '');
        $this->forcePathStyle = self::toBool($this->addition['force_path_style'] ?? null, false);
        $version = strtolower(trim((string) ($this->addition['list_object_version'] ?? 'v1')));
        $this->listObjectVersion = $version === 'v2' ? 'v2' : 'v1';
        $this->removeBucket = self::toBool($this->addition['remove_bucket'] ?? null, false);
        $this->addFilenameToDisposition = self::toBool($this->addition['add_filename_to_disposition'] ?? null, false);
        $this->enableDirectUpload = self::toBool($this->addition['enable_direct_upload'] ?? null, false);
        $this->directUploadHost = trim((string) ($this->addition['direct_upload_host'] ?? ''));
        $this->userAgent = trim((string) ($this->addition['user_agent'] ?? ''));
        // Hidden tuning fields for large-upload thresholds (useful for proxies/tests);
        // defaults mirror the Go S3/s3manager limits.
        $mt = (int) ($this->addition['multipart_threshold'] ?? 5242880);
        $this->multipartThreshold = $mt >= 0 ? $mt : 5242880;
        $mp = (int) ($this->addition['multipart_part_size'] ?? 5242880);
        $this->multipartPartSize = $mp > 0 ? $mp : 5242880;
        $ct = (int) ($this->addition['copy_multipart_threshold'] ?? 5000000000);
        $this->copyMultipartThreshold = $ct >= 0 ? $ct : 5000000000;
        $cp = (int) ($this->addition['copy_part_size'] ?? 104857600);
        $this->copyPartSize = $cp > 0 ? $cp : 104857600;
    }

    // ------------------------------------------------------------------
    // Path / key / URL helpers
    // ------------------------------------------------------------------

    private function remotePath(string $actual): string
    {
        $actual = Path::fixAndClean('/' . ltrim($actual, '/'));
        if ($this->rootPath === '/') {
            return $actual;
        }
        return $actual === '/' ? $this->rootPath : Path::join($this->rootPath, $actual);
    }

    private function getKey(string $remotePath, bool $dir): string
    {
        $key = ltrim($remotePath, '/');
        if ($key !== '' && $dir) {
            $key .= '/';
        }
        return $key;
    }

    private function placeholderName(): string
    {
        return $this->placeholder === '' ? '.openlist' : $this->placeholder;
    }

    private static function stripDefaultPort(string $scheme, ?int $port): ?int
    {
        if ($port === null) {
            return null;
        }
        if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
            return null;
        }
        return $port;
    }

    /**
     * Build the URL target for bucket-level (key "") or object-level requests.
     *
     * @return array{scheme:string,host:string,port:?int,hostHeader:string,path:string,url:string}
     */
    private function buildTarget(string $key, bool $useCustomHost = false): array
    {
        $scheme = $this->scheme;
        $host = $this->endpointHost;
        $port = $this->endpointPort;
        $base = $this->basePath;
        $encodedBucket = rawurlencode($this->bucket);
        $encodedKey = $key === '' ? '' : Path::encodePath($key);

        if ($this->forcePathStyle) {
            $path = $base . '/' . $encodedBucket . '/';
            if ($encodedKey !== '') {
                $path .= $encodedKey;
            }
        } else {
            $host = $this->bucket . '.' . $host;
            $path = ($base === '' ? '/' : $base . '/') . $encodedKey;
        }

        if ($useCustomHost && $this->customHost !== '') {
            $ch = $this->customHost;
            if (preg_match('#^https?://#i', $ch)) {
                $p = parse_url($ch);
                if (is_array($p) && !empty($p['host'])) {
                    $scheme = strtolower((string) $p['scheme']);
                    $host = (string) $p['host'];
                    $port = isset($p['port']) ? (int) $p['port'] : null;
                }
            } else {
                $p = parse_url('http://' . $ch);
                if (is_array($p) && !empty($p['host'])) {
                    $host = (string) $p['host'];
                    $port = isset($p['port']) ? (int) $p['port'] : null;
                }
            }
            if ($this->removeBucket) {
                $bucketPrefix = '/' . $encodedBucket;
                if ($path === $bucketPrefix || $path === $bucketPrefix . '/') {
                    $path = '/';
                } elseif (str_starts_with($path, $bucketPrefix . '/')) {
                    $path = substr($path, strlen($bucketPrefix));
                }
            }
        }

        $port = self::stripDefaultPort($scheme, $port);
        $hostHeader = $host . ($port !== null ? ':' . $port : '');
        return [
            'scheme' => $scheme,
            'host' => $host,
            'port' => $port,
            'hostHeader' => $hostHeader,
            'path' => $path,
            'url' => $scheme . '://' . $hostHeader . $path,
        ];
    }

    /** @param array<string,string|int> $query */
    private static function canonicalQuery(array $query): string
    {
        $pairs = [];
        foreach ($query as $k => $v) {
            $pairs[] = [rawurlencode((string) $k), rawurlencode((string) $v)];
        }
        usort($pairs, static function (array $a, array $b): int {
            return $a[0] === $b[0] ? strcmp($a[1], $b[1]) : strcmp($a[0], $b[0]);
        });
        $out = [];
        foreach ($pairs as [$k, $v]) {
            $out[] = $k . '=' . $v;
        }
        return implode('&', $out);
    }

    private function signingKey(string $date): string
    {
        $kDate = hash_hmac('sha256', $date, 'AWS4' . $this->secretKey, true);
        $kRegion = hash_hmac('sha256', $this->region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        return hash_hmac('sha256', 'aws4_request', $kService, true);
    }

    /**
     * @param array<string,string> $headers lower-case header names
     */
    private function authorization(string $method, string $encodedPath, string $canonicalQuery, array $headers, string $payloadHash, string $amzDate): array
    {
        $date = substr($amzDate, 0, 8);
        $scope = $date . '/' . $this->region . '/s3/aws4_request';
        $signed = array_keys($headers);
        sort($signed, SORT_STRING);
        $canonicalHeaders = '';
        foreach ($signed as $name) {
            $value = trim((string) $headers[$name]);
            $value = preg_replace('/\s+/', ' ', $value) ?? $value;
            $canonicalHeaders .= $name . ':' . $value . "\n";
        }
        $signedHeaders = implode(';', $signed);
        $canonicalRequest = $method . "\n" . $encodedPath . "\n" . $canonicalQuery . "\n"
            . $canonicalHeaders . "\n" . $signedHeaders . "\n" . $payloadHash;
        $stringToSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonicalRequest);
        $signature = hash_hmac('sha256', $stringToSign, $this->signingKey($date));
        return [
            'signedHeaders' => $signedHeaders,
            'authorization' => 'AWS4-HMAC-SHA256 Credential=' . $this->accessKey . '/' . $scope
                . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature,
        ];
    }

    /**
     * @param array<string,string|int> $query
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    private function request(
        string $method,
        string $key,
        array $query = [],
        array $headers = [],
        ?string $body = null,
        ?string $uploadFile = null,
        ?int $fileOffset = null,
        ?int $fileLength = null
    ): array {
        $target = $this->buildTarget($key);
        $canonicalQuery = $query === [] ? '' : self::canonicalQuery($query);
        $url = $target['url'] . ($canonicalQuery !== '' ? '?' . $canonicalQuery : '');

        if ($uploadFile !== null) {
            $payloadHash = $fileLength !== null
                ? $this->hashFileSlice($uploadFile, $fileOffset ?? 0, $fileLength)
                : (string) hash_file('sha256', $uploadFile);
        } else {
            $payloadHash = hash('sha256', $body ?? '');
        }
        $amzDate = gmdate('Ymd\THis\Z');

        $signHeaders = [];
        foreach ($headers as $name => $value) {
            $signHeaders[strtolower($name)] = trim((string) $value);
        }
        $signHeaders['host'] = $target['hostHeader'];
        $signHeaders['x-amz-content-sha256'] = $payloadHash;
        $signHeaders['x-amz-date'] = $amzDate;
        if ($this->sessionToken !== '') {
            $signHeaders['x-amz-security-token'] = $this->sessionToken;
        }
        $auth = $this->authorization($method, $target['path'], $canonicalQuery, $signHeaders, $payloadHash, $amzDate);

        $curlHeaders = [];
        ksort($signHeaders, SORT_STRING);
        foreach ($signHeaders as $name => $value) {
            $display = implode('-', array_map('ucfirst', explode('-', $name)));
            $curlHeaders[] = $display . ': ' . $value;
        }
        $curlHeaders[] = 'Authorization: ' . $auth['authorization'];

        $ch = curl_init($url);
        $respHeaders = [];
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_HTTPHEADER => $curlHeaders,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $respHeaders[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                }
                return strlen($line);
            },
        ];
        if ($this->userAgent !== '') {
            $opts[CURLOPT_USERAGENT] = $this->userAgent;
        }
        if ($uploadFile !== null) {
            $fh = @fopen($uploadFile, 'rb');
            if ($fh === false) {
                curl_close($ch);
                throw new \RuntimeException('failed to open upload file');
            }
            $offset = $fileOffset ?? 0;
            if ($offset > 0) {
                fseek($fh, $offset);
            }
            $opts[CURLOPT_UPLOAD] = true;
            $opts[CURLOPT_INFILE] = $fh;
            $opts[CURLOPT_INFILESIZE] = $fileLength ?? (int) filesize($uploadFile);
            $opts[CURLOPT_TIMEOUT] = 0;
        } elseif ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        } elseif (in_array($method, ['PUT', 'POST'], true)) {
            $opts[CURLOPT_POSTFIELDS] = '';
        }
        if ($method === 'HEAD') {
            $opts[CURLOPT_NOBODY] = true;
        }
        curl_setopt_array($ch, $opts);
        $result = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($uploadFile !== null && isset($fh)) {
            fclose($fh);
        }
        curl_close($ch);
        if ($errno !== 0 || $result === false) {
            throw new \RuntimeException('s3 request failed: ' . $error);
        }
        return ['status' => $status, 'headers' => $respHeaders, 'body' => (string) $result];
    }

    private function hashFileSlice(string $file, int $offset, int $length): string
    {
        $fh = @fopen($file, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        try {
            if ($offset > 0) {
                fseek($fh, $offset);
            }
            $ctx = hash_init('sha256');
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
                throw new \RuntimeException('unexpected end of file while hashing S3 part');
            }
            return hash_final($ctx);
        } finally {
            fclose($fh);
        }
    }

    private static function xmlValue(string $xml, string $localName): string
    {
        if (trim($xml) === '') {
            return '';
        }
        $prev = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $ok = $dom->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) {
            return '';
        }
        $xp = new \DOMXPath($dom);
        $nodes = $xp->query('//*[local-name()="' . $localName . '"]');
        if ($nodes === false || $nodes->length === 0) {
            return '';
        }
        return trim($nodes->item(0)->textContent);
    }

    private static function errorFromBody(string $body): string
    {
        if (trim($body) === '') {
            return '';
        }
        $prev = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $ok = $dom->loadXML($body, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) {
            return trim($body);
        }
        $xp = new \DOMXPath($dom);
        $code = $xp->query('//*[local-name()="Code"]');
        $msg = $xp->query('//*[local-name()="Message"]');
        $codeText = $code !== false && $code->length > 0 ? trim($code->item(0)->textContent) : '';
        $msgText = $msg !== false && $msg->length > 0 ? trim($msg->item(0)->textContent) : '';
        $out = trim($codeText . ($codeText !== '' && $msgText !== '' ? ': ' : '') . $msgText);
        return $out !== '' ? $out : trim($body);
    }

    /**
     * @param array{status:int,headers:array<string,string>,body:string} $res
     */
    private static function assertOk(array $res, string $action): void
    {
        if ($res['status'] >= 200 && $res['status'] < 300) {
            return;
        }
        $detail = self::errorFromBody($res['body']);
        throw new \RuntimeException($action . ' failed, status: ' . $res['status'] . ($detail !== '' ? ', message: ' . $detail : ''));
    }

    /**
     * @return array{contents:array<int,array{key:string,size:int,modified:int}>,prefixes:array<int,string>,truncated:bool,next_marker:string,next_token:string}
     */
    private static function parseList(string $xml): array
    {
        $out = ['contents' => [], 'prefixes' => [], 'truncated' => false, 'next_marker' => '', 'next_token' => ''];
        if (trim($xml) === '') {
            return $out;
        }
        $prev = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $ok = $dom->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) {
            throw new \RuntimeException('invalid s3 list response');
        }
        $xp = new \DOMXPath($dom);
        $text = static function (\DOMNode $node, string $name) use ($xp): string {
            $nodes = $xp->query('./*[local-name()="' . $name . '"]', $node);
            return $nodes !== false && $nodes->length > 0 ? trim($nodes->item(0)->textContent) : '';
        };
        $truncated = $xp->query('//*[local-name()="IsTruncated"]');
        $out['truncated'] = $truncated !== false && $truncated->length > 0 && strtolower(trim($truncated->item(0)->textContent)) === 'true';
        $nextMarker = $xp->query('//*[local-name()="NextMarker"]');
        $out['next_marker'] = $nextMarker !== false && $nextMarker->length > 0 ? trim($nextMarker->item(0)->textContent) : '';
        $nextToken = $xp->query('//*[local-name()="NextContinuationToken"]');
        $out['next_token'] = $nextToken !== false && $nextToken->length > 0 ? trim($nextToken->item(0)->textContent) : '';

        $contents = $xp->query('//*[local-name()="Contents"]');
        if ($contents !== false) {
            foreach ($contents as $node) {
                $key = $text($node, 'Key');
                if ($key === '') {
                    continue;
                }
                $lastModified = $text($node, 'LastModified');
                $ts = $lastModified !== '' ? strtotime($lastModified) : false;
                $out['contents'][] = [
                    'key' => $key,
                    'size' => (int) $text($node, 'Size'),
                    'modified' => $ts !== false ? $ts : 0,
                ];
            }
        }
        $common = $xp->query('//*[local-name()="CommonPrefixes"]');
        if ($common !== false) {
            foreach ($common as $node) {
                $prefix = $text($node, 'Prefix');
                if ($prefix !== '') {
                    $out['prefixes'][] = $prefix;
                }
            }
        }
        return $out;
    }

    /**
     * @param array<string,string|int> $extra
     * @return array{contents:array<int,array{key:string,size:int,modified:int}>,prefixes:array<int,string>,truncated:bool,next_marker:string,next_token:string}
     */
    private function fetchList(string $prefix, ?string $delimiter, ?int $maxKeys, array $extra = []): array
    {
        $query = ['prefix' => $prefix];
        if ($delimiter !== null) {
            $query['delimiter'] = $delimiter;
        }
        if ($maxKeys !== null) {
            $query['max-keys'] = (string) $maxKeys;
        }
        if ($this->listObjectVersion === 'v2') {
            $query['list-type'] = '2';
            if (!empty($extra['token'])) {
                $query['continuation-token'] = (string) $extra['token'];
            } elseif (!empty($extra['start_after'])) {
                $query['start-after'] = (string) $extra['start_after'];
            }
            $res = $this->request('GET', '', $query);
            self::assertOk($res, 's3 list objects v2');
        } else {
            if (!empty($extra['marker'])) {
                $query['marker'] = (string) $extra['marker'];
            }
            $res = $this->request('GET', '', $query);
            self::assertOk($res, 's3 list objects');
        }
        return self::parseList($res['body']);
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    /**
     * @return array<int,Obj>
     */
    private function listInternal(string $dirPath): array
    {
        $remote = $this->remotePath($dirPath);
        $prefix = $this->getKey($remote, true);
        $files = [];
        $placeholder = $this->placeholderName();
        $dirModified = (int) ($this->storage['modified_ts'] ?? 0);

        if ($this->listObjectVersion === 'v2') {
            $token = '';
            $startAfter = '';
            for ($guard = 0; $guard < 10000; $guard++) {
                $extra = [];
                if ($token !== '') {
                    $extra['token'] = $token;
                } elseif ($startAfter !== '') {
                    $extra['start_after'] = $startAfter;
                }
                $page = $this->fetchList($prefix, '/', null, $extra);
                foreach ($page['prefixes'] as $cp) {
                    $name = Path::base(rtrim($cp, '/'));
                    if ($name === '') {
                        continue;
                    }
                    $obj = new Obj();
                    $obj->name = $name;
                    $obj->isDir = true;
                    $obj->modified = $dirModified;
                    $obj->created = $dirModified;
                    $obj->path = Path::join($dirPath, $name);
                    $obj->id = $obj->path;
                    $obj->provider = 'S3';
                    $files[] = $obj;
                }
                foreach ($page['contents'] as $c) {
                    if (str_ends_with($c['key'], '/')) {
                        continue;
                    }
                    $name = Path::base($c['key']);
                    if ($name === $placeholder || ($this->placeholder !== '' && $name === $this->placeholder)) {
                        continue;
                    }
                    $obj = new Obj();
                    $obj->name = $name;
                    $obj->size = $c['size'];
                    $obj->modified = $c['modified'];
                    $obj->created = $c['modified'];
                    $obj->path = Path::join($dirPath, $name);
                    $obj->id = $obj->path;
                    $obj->provider = 'S3';
                    $files[] = $obj;
                }
                if (!$page['truncated']) {
                    break;
                }
                if ($page['next_token'] !== '') {
                    $token = $page['next_token'];
                    continue;
                }
                if ($page['contents'] === []) {
                    break;
                }
                $startAfter = $page['contents'][count($page['contents']) - 1]['key'];
            }
            return $files;
        }

        $marker = '';
        for ($guard = 0; $guard < 10000; $guard++) {
            $page = $this->fetchList($prefix, '/', null, ['marker' => $marker]);
            foreach ($page['prefixes'] as $cp) {
                $name = Path::base(rtrim($cp, '/'));
                if ($name === '') {
                    continue;
                }
                $obj = new Obj();
                $obj->name = $name;
                $obj->isDir = true;
                $obj->modified = $dirModified;
                $obj->created = $dirModified;
                $obj->path = Path::join($dirPath, $name);
                $obj->id = $obj->path;
                $obj->provider = 'S3';
                $files[] = $obj;
            }
            foreach ($page['contents'] as $c) {
                $name = Path::base($c['key']);
                if ($name === '' || str_ends_with($c['key'], '/')) {
                    continue;
                }
                if ($name === $placeholder || ($this->placeholder !== '' && $name === $this->placeholder)) {
                    continue;
                }
                $obj = new Obj();
                $obj->name = $name;
                $obj->size = $c['size'];
                $obj->modified = $c['modified'];
                $obj->created = $c['modified'];
                $obj->path = Path::join($dirPath, $name);
                $obj->id = $obj->path;
                $obj->provider = 'S3';
                $files[] = $obj;
            }
            if (!$page['truncated']) {
                break;
            }
            if ($page['next_marker'] !== '') {
                $marker = $page['next_marker'];
            } elseif ($page['contents'] !== []) {
                $marker = $page['contents'][count($page['contents']) - 1]['key'];
            } else {
                break;
            }
            if ($marker === '') {
                break;
            }
        }
        return $files;
    }

    public function list(string $dir): array
    {
        return $this->listInternal(Path::fixAndClean('/' . ltrim($dir, '/')));
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->provider = 'S3';
            return $obj;
        }
        $remote = $this->remotePath($path);
        $key = $this->getKey($remote, false);
        $res = $this->request('HEAD', $key);
        if ($res['status'] >= 200 && $res['status'] < 300) {
            $obj = new Obj();
            $obj->name = Path::base($path);
            $obj->size = (int) ($res['headers']['content-length'] ?? 0);
            $lm = (string) ($res['headers']['last-modified'] ?? '');
            $ts = $lm !== '' ? strtotime($lm) : false;
            $obj->modified = $ts !== false ? $ts : 0;
            $obj->created = $obj->modified;
            $obj->path = $path;
            $obj->id = $path;
            $obj->provider = 'S3';
            return $obj;
        }
        if ($res['status'] === 404) {
            // Not a file: check whether any object lives under this prefix.
            $prefix = $this->getKey($remote, true);
            $page = $this->fetchList($prefix, null, 1);
            if ($page['contents'] !== [] || $page['prefixes'] !== []) {
                $obj = new Obj();
                $obj->name = Path::base($path);
                $obj->isDir = true;
                $obj->modified = (int) ($this->storage['modified_ts'] ?? 0);
                $obj->created = $obj->modified;
                $obj->path = $path;
                $obj->id = $path;
                $obj->provider = 'S3';
                return $obj;
            }
            throw new \RuntimeException('object not found');
        }
        $detail = self::errorFromBody($res['body']);
        throw new \RuntimeException('failed to head object, status: ' . $res['status'] . ($detail !== '' ? ', message: ' . $detail : ''));
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $remote = $this->remotePath($path);
        $key = $this->getKey($remote, false);
        $fileName = Path::base($remote);
        $useCustomHost = $this->customHost !== '';

        $query = [];
        if ($this->customHost === '') {
            if ($this->addFilenameToDisposition) {
                $query['response-content-disposition'] = self::generateContentDisposition($fileName);
            } else {
                $query['response-content-disposition'] = "attachment; filename*=UTF-8''" . rawurlencode($fileName);
            }
        }

        $target = $this->buildTarget($key, $useCustomHost);
        $presign = $this->customHost === '' || $this->enableCustomHostPresign;
        if ($presign) {
            $url = $this->presignUrl($target, $query, $this->signUrlExpire * 3600);
        } else {
            $url = $target['url'];
        }
        return ['kind' => 'redirect', 'url' => $url];
    }

    private static function generateContentDisposition(string $fileName): string
    {
        $encodedName = rawurlencode($fileName);
        $rfc5987 = '';
        $bytes = $fileName;
        $len = strlen($bytes);
        for ($i = 0; $i < $len; $i++) {
            $c = $bytes[$i];
            if (($c >= 'a' && $c <= 'z') || ($c >= 'A' && $c <= 'Z') || ($c >= '0' && $c <= '9')
                || $c === '-' || $c === '.' || $c === '_' || $c === '~') {
                $rfc5987 .= $c;
            } else {
                $rfc5987 .= sprintf('%%%02X', ord($c));
            }
        }
        return 'attachment; filename="' . $encodedName . '"; filename*=utf-8\'\'' . $rfc5987;
    }

    /**
     * @param array{scheme:string,host:string,port:?int,hostHeader:string,path:string,url:string} $target
     * @param array<string,string> $query
     */
    private function presignUrl(array $target, array $query, int $expiresSeconds, string $method = 'GET'): string
    {
        $now = time();
        $amzDate = gmdate('Ymd\THis\Z', $now);
        $date = substr($amzDate, 0, 8);
        $scope = $date . '/' . $this->region . '/s3/aws4_request';
        $query['X-Amz-Algorithm'] = 'AWS4-HMAC-SHA256';
        $query['X-Amz-Credential'] = $this->accessKey . '/' . $scope;
        $query['X-Amz-Date'] = $amzDate;
        $query['X-Amz-Expires'] = (string) max(1, min(604800, $expiresSeconds));
        $query['X-Amz-SignedHeaders'] = 'host';
        if ($this->sessionToken !== '') {
            $query['X-Amz-Security-Token'] = $this->sessionToken;
        }
        $canonicalQuery = self::canonicalQuery($query);
        $canonicalHeaders = 'host:' . $target['hostHeader'] . "\n";
        $canonicalRequest = strtoupper($method) . "\n" . $target['path'] . "\n" . $canonicalQuery . "\n"
            . $canonicalHeaders . "\n" . 'host' . "\n" . 'UNSIGNED-PAYLOAD';
        $stringToSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonicalRequest);
        $signature = hash_hmac('sha256', $stringToSign, $this->signingKey($date));
        return $target['url'] . '?' . $canonicalQuery . '&X-Amz-Signature=' . $signature;
    }

    // ------------------------------------------------------------------
    // Direct upload (port of GetDirectUploadTools/GetDirectUploadInfo)
    // ------------------------------------------------------------------

    /** @return array<int,string> */
    public function directUploadTools(): array
    {
        if (!$this->enableDirectUpload) {
            return [];
        }
        return ['HttpDirect'];
    }

    /**
     * @return array{upload_url:string,chunk_size:int,headers:array<string,string>,method:string}
     */
    public function directUploadInfo(string $dstDir, string $fileName, int $fileSize, string $tool = '', string $contentType = ''): mixed
    {
        if (!$this->enableDirectUpload) {
            throw new \RuntimeException('not implement');
        }
        $remote = $this->remotePath(Path::join($dstDir, $fileName));
        $key = $this->getKey($remote, false);
        $contentType = trim($contentType);
        if ($contentType === '') {
            $contentType = 'application/octet-stream';
        }
        $target = $this->buildTarget($key);
        if ($this->directUploadHost !== '') {
            $ch = $this->directUploadHost;
            if (preg_match('#^https?://#i', $ch)) {
                $p = parse_url($ch);
                if (is_array($p) && !empty($p['host'])) {
                    $target['scheme'] = strtolower((string) ($p['scheme'] ?? 'https'));
                    $target['host'] = (string) $p['host'];
                    $target['port'] = isset($p['port']) ? (int) $p['port'] : null;
                }
            } else {
                $p = parse_url('http://' . $ch);
                if (is_array($p) && !empty($p['host'])) {
                    $target['host'] = (string) $p['host'];
                    $target['port'] = isset($p['port']) ? (int) $p['port'] : null;
                }
            }
            $port = self::stripDefaultPort($target['scheme'], $target['port']);
            $target['hostHeader'] = $target['host'] . ($port !== null ? ':' . $port : '');
            $target['url'] = $target['scheme'] . '://' . $target['hostHeader'] . $target['path'];
        }
        $url = $this->presignUrl($target, [], $this->signUrlExpire * 3600, 'PUT');
        return [
            'upload_url' => $url,
            'chunk_size' => 0,
            'headers' => ['Content-Type' => $contentType],
            'method' => 'PUT',
        ];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    private function putEmptyObject(string $key): void
    {
        $res = $this->request('PUT', $key, [], ['content-type' => 'application/octet-stream'], '');
        self::assertOk($res, 's3 put object');
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $remote = $this->remotePath(Path::join($parentDir, $name));
        $key = $this->getKey($remote, true) . $this->placeholderName();
        $this->putEmptyObject($key);
    }

    private function detectContentType(string $sourceFile): string
    {
        $contentType = 'application/octet-stream';
        if (function_exists('finfo_open')) {
            $fi = @finfo_open(FILEINFO_MIME_TYPE);
            if ($fi !== false) {
                $detected = @finfo_file($fi, $sourceFile);
                finfo_close($fi);
                if (is_string($detected) && $detected !== '') {
                    $contentType = $detected;
                }
            }
        }
        return $contentType;
    }

    private function partSizeFor(int $size, int $base): int
    {
        $base = max(1, $base);
        $parts = $size > 0 ? (int) ceil($size / $base) : 1;
        if ($parts > 10000) {
            $base = (int) ceil($size / 10000);
        }
        return max(1, $base);
    }

    /** @param array<string,string> $headers */
    private function initiateMultipart(string $key, array $headers = []): string
    {
        $res = $this->request('POST', $key, ['uploads' => ''], $headers);
        self::assertOk($res, 's3 initiate multipart upload');
        $uploadId = self::xmlValue($res['body'], 'UploadId');
        if ($uploadId === '') {
            throw new \RuntimeException('s3 initiate multipart upload returned an empty UploadId');
        }
        return $uploadId;
    }

    /** @param array<int,array{0:int,1:string}> $parts */
    private function completeMultipart(string $key, string $uploadId, array $parts): void
    {
        $xml = '<CompleteMultipartUpload>';
        foreach ($parts as [$num, $etag]) {
            $xml .= '<Part><PartNumber>' . $num . '</PartNumber><ETag>'
                . htmlspecialchars($etag, ENT_XML1 | ENT_QUOTES, 'UTF-8')
                . '</ETag></Part>';
        }
        $xml .= '</CompleteMultipartUpload>';
        $res = $this->request('POST', $key, ['uploadId' => $uploadId], ['content-type' => 'application/xml'], $xml);
        self::assertOk($res, 's3 complete multipart upload');
        if (str_contains($res['body'], '<Error') || str_contains($res['body'], ':Error')) {
            $detail = self::errorFromBody($res['body']);
            throw new \RuntimeException('s3 complete multipart upload failed' . ($detail !== '' ? ': ' . $detail : ''));
        }
    }

    private function abortMultipart(string $key, string $uploadId): void
    {
        try {
            $this->request('DELETE', $key, ['uploadId' => $uploadId]);
        } catch (\Throwable) {
            // Best-effort cleanup; preserve the original upload error.
        }
    }

    private function uploadMultipartPart(string $key, string $uploadId, int $partNumber, string $sourceFile, int $offset, int $length): string
    {
        $res = $this->request(
            'PUT',
            $key,
            ['partNumber' => (string) $partNumber, 'uploadId' => $uploadId],
            [],
            null,
            $sourceFile,
            $offset,
            $length
        );
        self::assertOk($res, 's3 upload part ' . $partNumber);
        $etag = trim((string) ($res['headers']['etag'] ?? ''));
        if ($etag === '') {
            $etag = self::xmlValue($res['body'], 'ETag');
        }
        if ($etag === '') {
            throw new \RuntimeException('s3 upload part ' . $partNumber . ' returned an empty ETag');
        }
        return $etag;
    }

    private function multipartUpload(string $key, string $sourceFile, int $size, string $contentType): void
    {
        $uploadId = $this->initiateMultipart($key, ['content-type' => $contentType]);
        $done = false;
        try {
            $partSize = $this->partSizeFor($size, $this->multipartPartSize);
            $parts = [];
            $offset = 0;
            $num = 0;
            while ($offset < $size) {
                $num++;
                $len = min($partSize, $size - $offset);
                $parts[] = [$num, $this->uploadMultipartPart($key, $uploadId, $num, $sourceFile, $offset, $len)];
                $offset += $len;
            }
            $this->completeMultipart($key, $uploadId, $parts);
            $done = true;
        } finally {
            if (!$done) {
                $this->abortMultipart($key, $uploadId);
            }
        }
    }

    private function multipartCopy(string $srcKey, string $dstKey, int $size): void
    {
        $head = $this->request('HEAD', $srcKey);
        self::assertOk($head, 's3 head copy source');
        $contentType = trim((string) ($head['headers']['content-type'] ?? ''));
        $headLen = trim((string) ($head['headers']['content-length'] ?? ''));
        if ($headLen !== '' && ctype_digit($headLen)) {
            $size = (int) $headLen;
        }
        if ($size <= 0) {
            // Empty source: single CopyObject is enough.
            $this->copyFileSingle($srcKey, $dstKey);
            return;
        }
        $initHeaders = [];
        if ($contentType !== '') {
            $initHeaders['content-type'] = $contentType;
        }
        $uploadId = $this->initiateMultipart($dstKey, $initHeaders);
        $done = false;
        try {
            $encodedSource = rawurlencode($this->bucket . '/' . $srcKey);
            $partSize = $this->partSizeFor($size, $this->copyPartSize);
            $parts = [];
            $offset = 0;
            $num = 0;
            while ($offset < $size) {
                $num++;
                $end = min($offset + $partSize, $size) - 1;
                $res = $this->request(
                    'PUT',
                    $dstKey,
                    ['partNumber' => (string) $num, 'uploadId' => $uploadId],
                    [
                        'x-amz-copy-source' => $encodedSource,
                        'x-amz-copy-source-range' => 'bytes=' . $offset . '-' . $end,
                    ]
                );
                self::assertOk($res, 's3 multipart copy part ' . $num);
                if (str_contains($res['body'], '<Error') || str_contains($res['body'], ':Error')) {
                    $detail = self::errorFromBody($res['body']);
                    throw new \RuntimeException('s3 multipart copy part ' . $num . ' failed' . ($detail !== '' ? ': ' . $detail : ''));
                }
                $etag = self::xmlValue($res['body'], 'ETag');
                if ($etag === '') {
                    $etag = trim((string) ($res['headers']['etag'] ?? ''));
                }
                if ($etag === '') {
                    throw new \RuntimeException('s3 multipart copy part ' . $num . ' returned an empty ETag');
                }
                $parts[] = [$num, $etag];
                $offset = $end + 1;
            }
            $this->completeMultipart($dstKey, $uploadId, $parts);
            $done = true;
        } finally {
            if (!$done) {
                $this->abortMultipart($dstKey, $uploadId);
            }
        }
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $remote = $this->remotePath(Path::join($dstDir, $name));
        $key = $this->getKey($remote, false);
        $contentType = $this->detectContentType($sourceFile);
        $size = (int) filesize($sourceFile);
        if ($size > 0 && $size > $this->multipartThreshold) {
            $this->multipartUpload($key, $sourceFile, $size, $contentType);
            return;
        }
        $res = $this->request('PUT', $key, [], ['content-type' => $contentType], null, $sourceFile);
        self::assertOk($res, 's3 put object');
    }

    private function deleteObject(string $key): void
    {
        $res = $this->request('DELETE', $key);
        if (!in_array($res['status'], [200, 204, 404], true)) {
            self::assertOk($res, 's3 delete object');
        }
    }

    private function removeDirInternal(string $dirPath): void
    {
        foreach ($this->listInternal($dirPath) as $child) {
            $childPath = Path::join($dirPath, $child->name);
            if ($child->isDir) {
                $this->removeDirInternal($childPath);
            } else {
                $this->deleteObject($this->getKey($this->remotePath($childPath), false));
            }
        }
        $remote = $this->remotePath($dirPath);
        $this->deleteObject($this->getKey($remote, true) . $this->placeholderName());
        if ($this->placeholder !== '') {
            // Upstream also removes the default .openlist placeholder.
            $this->deleteObject($this->getKey($remote, true) . '.openlist');
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($isDir) {
            $this->removeDirInternal($path);
            return;
        }
        $this->deleteObject($this->getKey($this->remotePath($path), false));
    }

    private function copyFile(string $srcPath, string $dstPath, ?int $size = null): void
    {
        $srcKey = $this->getKey($this->remotePath($srcPath), false);
        $dstKey = $this->getKey($this->remotePath($dstPath), false);
        if ($size !== null && $size > $this->copyMultipartThreshold) {
            $this->multipartCopy($srcKey, $dstKey, $size);
            return;
        }
        $this->copyFileSingle($srcKey, $dstKey);
    }

    private function copyFileSingle(string $srcKey, string $dstKey): void
    {
        $copySource = rawurlencode($this->bucket . '/' . $srcKey);
        $res = $this->request('PUT', $dstKey, [], ['x-amz-copy-source' => $copySource]);
        self::assertOk($res, 's3 copy object');
        if (str_contains($res['body'], '<Error') || str_contains($res['body'], ':Error')) {
            $detail = self::errorFromBody($res['body']);
            throw new \RuntimeException('s3 copy object failed' . ($detail !== '' ? ': ' . $detail : ''));
        }
    }

    private function copyDirInternal(string $srcPath, string $dstPath): void
    {
        // Ensure the destination directory exists even when the source is empty.
        $dstRemote = $this->remotePath($dstPath);
        $this->putEmptyObject($this->getKey($dstRemote, true) . $this->placeholderName());
        foreach ($this->listInternal($srcPath) as $child) {
            $cSrc = Path::join($srcPath, $child->name);
            $cDst = Path::join($dstPath, $child->name);
            if ($child->isDir) {
                $this->copyDirInternal($cSrc, $cDst);
            } else {
                $this->copyFile($cSrc, $cDst, (int) $child->size);
            }
        }
    }

    private function copyInternal(string $srcPath, string $dstPath): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $dstPath = Path::fixAndClean('/' . ltrim($dstPath, '/'));
        $obj = $this->get($srcPath);
        if ($obj->isDir) {
            $this->copyDirInternal($srcPath, $dstPath);
        } else {
            $this->copyFile($srcPath, $dstPath, (int) $obj->size);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $dst = Path::join(Path::dir($path), $newName);
        $this->copyInternal($path, $dst);
        $obj = $this->get($path);
        $this->remove($path, $obj->isDir);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $dst = Path::join($dstDir, $newName);
        if (Path::isSubPath($srcPath, $dst)) {
            throw new \RuntimeException('the destination folder is a subfolder of the source folder');
        }
        $this->copyInternal($srcPath, $dst);
        $obj = $this->get($srcPath);
        $this->remove($srcPath, $obj->isDir);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $dst = Path::join($dstDir, $newName);
        if (Path::isSubPath($srcPath, $dst)) {
            throw new \RuntimeException('the destination folder is a subfolder of the source folder');
        }
        $this->copyInternal($srcPath, $dst);
    }
}
