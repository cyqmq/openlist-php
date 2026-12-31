<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\UploadCheckpoint;
use OpenList\Support\Util;

/**
 * Port of drivers/123: 123Pan cloud drive (web/cookie API).
 *
 * Features: username/password sign-in with 401 token re-login, signed web API
 * requests, paginated listing, download info probe/redirect resolution,
 * mkdir/rename/move/trash, MD5 rapid upload + upload_request, presigned S3
 * chunk upload (16MB parts) and S3 static-credential PUT upload, quota details.
 *
 * Notes:
 *  - HTTP 302 / JSON redirect probing for links is implemented without redirects.
 *  - Static-credential S3 uploads use a single SigV4 PutObject (max 5GB) instead
 *    of the AWS SDK s3manager multipart uploader.
 */
final class Pan123Driver extends AbstractDriver
{
    private const MAIN_API = 'https://yun.123pan.com/b/api';
    private const LOGIN_API = 'https://login.123pan.com/api';
    private const CHUNK_SIZE = 16777216; // 16MB

    private string $rootId = '0';
    private string $accessToken = '';
    private int $uploadThread = 3;
    private string $platform = 'web';

    /** @var array<string,array<string,mixed>> */
    private array $fileByPath = [];
    /** @var array<string,array<int,array<string,mixed>>> */
    private array $listCache = [];
    private float $lastFileListAt = 0.0;

    public static function info(): array
    {
        return self::metaInfo('123Pan');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $root = trim((string) ($this->addition['root_folder_id'] ?? '0'));
        $this->rootId = $root !== '' ? $root : '0';
        $thread = (int) ($this->addition['UploadThread'] ?? 3);
        $this->uploadThread = ($thread < 1 || $thread > 32) ? 3 : $thread;
        $platform = trim((string) ($this->addition['platform'] ?? 'web'));
        $this->platform = $platform !== '' ? $platform : 'web';
        $this->accessToken = trim((string) ($this->addition['AccessToken'] ?? ''));
        // Port of Init: fetch user info (platform=web override), triggering login on 401.
        $this->request(self::MAIN_API . '/user/info', 'GET', null, ['platform' => 'web']);
    }

    /** @return array<string,mixed> */
    private function login(): array
    {
        $username = (string) ($this->addition['username'] ?? '');
        $password = (string) ($this->addition['password'] ?? '');
        if (preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $username)) {
            $body = ['mail' => $username, 'password' => $password, 'type' => 2];
        } else {
            $body = ['passport' => $username, 'password' => $password, 'remember' => true];
        }
        $res = Http::request('POST', self::LOGIN_API . '/user/sign_in', $body, [
            'origin' => 'https://yun.123pan.com',
            'referer' => 'https://yun.123pan.com/',
            'user-agent' => 'Dart/2.19(dart:io)-openlist',
            'platform' => 'web',
            'app-version' => '3',
        ], ['timeout' => 30]);
        $json = $res['json'];
        if (!is_array($json)) {
            throw new \RuntimeException('login failed: invalid response');
        }
        if ((int) ($json['code'] ?? 0) !== 200) {
            throw new \RuntimeException((string) ($json['message'] ?? 'login failed'));
        }
        $this->accessToken = (string) ($json['data']['token'] ?? '');
        if ($this->accessToken === '') {
            throw new \RuntimeException('login failed: empty token');
        }
        $this->persistAddition(['AccessToken' => $this->accessToken]);
        return $json;
    }

    /**
     * @param array<string,mixed>|null $body
     * @param array<string,string> $extraHeaders
     * @return array<string,mixed>
     */
    private function request(string $url, string $method, ?array $body = null, array $extraHeaders = []): array
    {
        $isRetry = false;
        while (true) {
            $target = Pan123Support::signedApiUrl($url);
            $headers = array_merge([
                'origin' => 'https://yun.123pan.com',
                'referer' => 'https://yun.123pan.com/',
                'authorization' => 'Bearer ' . $this->accessToken,
                'user-agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) openlist-client',
                'platform' => $this->platform,
                'app-version' => '3',
            ], $extraHeaders);
            $res = Http::request($method, $target, $body, $headers, ['timeout' => 60]);
            $raw = $res['body'];
            $json = $res['json'];
            if (!is_array($json)) {
                // Fallback to tolerant extraction of code/message.
                $json = [];
            }
            $code = (int) ($json['code'] ?? 0);
            if ($code !== 0) {
                if (!$isRetry && $code === 401) {
                    $this->login();
                    $isRetry = true;
                    continue;
                }
                throw new \RuntimeException((string) ($json['message'] ?? ('request failed, code: ' . $code)));
            }
            if (!is_array($res['json'])) {
                if ($res['status'] >= 400 || trim($raw) === '') {
                    throw new \RuntimeException('request failed, status: ' . $res['status']);
                }
                $decoded = json_decode($raw, true);
                if (!is_array($decoded)) {
                    throw new \RuntimeException('invalid response: ' . mb_substr($raw, 0, 300));
                }
                return $decoded;
            }
            return $json;
        }
    }

    /** @return array<int,array<string,mixed>> */
    private function getFiles(string $parentId): array
    {
        if ($parentId === '') {
            $parentId = '0';
        }
        if (isset($this->listCache[$parentId])) {
            return $this->listCache[$parentId];
        }
        $page = 1;
        $out = [];
        while (true) {
            $now = microtime(true);
            $wait = 0.7 - ($now - $this->lastFileListAt);
            if ($wait > 0) {
                usleep((int) ($wait * 1000000));
            }
            $this->lastFileListAt = microtime(true);
            $query = [
                'driveId' => '0',
                'limit' => '100',
                'next' => '0',
                'orderBy' => 'file_id',
                'orderDirection' => 'desc',
                'parentFileId' => $parentId,
                'trashed' => 'false',
                'SearchData' => '',
                'Page' => (string) $page,
                'OnlyLookAbnormalFile' => '0',
                'event' => 'homeListFile',
                'operateType' => '4',
                'inDirectSpace' => 'false',
            ];
            $url = self::MAIN_API . '/file/list/new?' . Pan123Support::buildQuery($query);
            $resp = $this->request($url, 'GET');
            $rows = $resp['data']['InfoList'] ?? [];
            if (!is_array($rows)) {
                $rows = [];
            }
            foreach ($rows as $row) {
                if (is_array($row)) {
                    $out[] = $row;
                }
            }
            $page++;
            $next = (string) ($resp['data']['Next'] ?? '');
            if ($rows === [] || $next === '-1') {
                break;
            }
            if ($page > 100000) {
                break;
            }
        }
        $this->listCache[$parentId] = $out;
        return $out;
    }

    /** @return array<string,mixed> */
    private function resolveRaw(string $path): array
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return ['__root' => true, 'id' => $this->rootId, 'name' => '', 'isDir' => true];
        }
        if (isset($this->fileByPath[$path])) {
            return $this->fileByPath[$path];
        }
        $segments = explode('/', trim($path, '/'));
        $parentId = $this->rootId;
        $cur = '';
        $found = null;
        foreach ($segments as $seg) {
            $cur .= '/' . $seg;
            if (isset($this->fileByPath[$cur])) {
                $found = $this->fileByPath[$cur];
                $parentId = (string) ($found['FileId'] ?? '');
                continue;
            }
            $matched = null;
            foreach ($this->getFiles($parentId) as $row) {
                if ((string) ($row['FileName'] ?? '') === $seg) {
                    $matched = $row;
                    break;
                }
            }
            if ($matched === null) {
                throw new \RuntimeException('object not found');
            }
            $matched['__path'] = $cur;
            $this->fileByPath[$cur] = $matched;
            $found = $matched;
            $parentId = (string) ($matched['FileId'] ?? '');
        }
        return $found ?? ['__root' => true, 'id' => $this->rootId, 'name' => '', 'isDir' => true];
    }

    private function resolveId(string $path): string
    {
        $raw = $this->resolveRaw($path);
        return (string) ($raw['FileId'] ?? $raw['id'] ?? '');
    }

    private function clearCache(): void
    {
        $this->fileByPath = [];
        $this->listCache = [];
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        if ($dir === '/') {
            $id = $this->rootId;
        } else {
            $raw = $this->resolveRaw($dir);
            $id = (string) ($raw['FileId'] ?? $raw['id'] ?? '');
        }
        $out = [];
        foreach ($this->getFiles($id) as $row) {
            $name = (string) ($row['FileName'] ?? '');
            if ($name === '') {
                continue;
            }
            $childPath = Path::join($dir, $name);
            $row['__path'] = $childPath;
            $this->fileByPath[$childPath] = $row;
            $out[] = Pan123Support::fileToObj($row, $childPath);
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = $this->rootId;
            $obj->provider = '123Pan';
            return $obj;
        }
        $raw = $this->resolveRaw($path);
        return Pan123Support::fileToObj($raw, $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $raw = $this->resolveRaw($path);
        if (!empty($raw['__root'])) {
            throw new \RuntimeException("can't convert obj");
        }
        $body = [
            'driveId' => 0,
            'etag' => (string) ($raw['Etag'] ?? ''),
            'fileId' => $raw['FileId'] ?? 0,
            'fileName' => (string) ($raw['FileName'] ?? $file->name),
            's3keyFlag' => (string) ($raw['S3KeyFlag'] ?? ''),
            'size' => $raw['Size'] ?? $file->size,
            'type' => $raw['Type'] ?? 0,
        ];
        $resp = $this->request(self::MAIN_API . '/file/download_info', 'POST', $body);
        $downloadUrl = (string) ($resp['data']['DownloadUrl'] ?? $resp['data']['DownloadURL'] ?? '');
        if ($downloadUrl === '') {
            throw new \RuntimeException('empty download url');
        }
        return Pan123Support::resolveDownloadLink($downloadUrl, (int) ($raw['Size'] ?? $file->size));
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $parentId = $this->resolveId($parentDir);
        $this->request(self::MAIN_API . '/file/upload_request', 'POST', [
            'driveId' => 0,
            'etag' => '',
            'fileName' => $name,
            'parentFileId' => $parentId,
            'size' => 0,
            'type' => 1,
        ]);
        $this->clearCache();
    }

    private function renameById(mixed $fileId, string $newName): void
    {
        $this->request(self::MAIN_API . '/file/rename', 'POST', [
            'driveId' => 0,
            'fileId' => (string) $fileId,
            'fileName' => $newName,
        ]);
    }

    public function rename(string $path, string $newName): void
    {
        $raw = $this->resolveRaw($path);
        if (!empty($raw['__root'])) {
            throw new \RuntimeException("can't convert obj");
        }
        $this->renameById($raw['FileId'] ?? 0, $newName);
        $this->clearCache();
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $raw = $this->resolveRaw($srcPath);
        if (!empty($raw['__root'])) {
            throw new \RuntimeException("can't convert obj");
        }
        $dstId = $this->resolveId($dstDir);
        $this->request(self::MAIN_API . '/file/mod_pid', 'POST', [
            'fileIdList' => [['FileId' => (string) ($raw['FileId'] ?? '')]],
            'parentFileId' => $dstId,
        ]);
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->renameById($raw['FileId'] ?? 0, $newName);
        }
        $this->clearCache();
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        throw new \RuntimeException('not support');
    }

    public function remove(string $path, bool $isDir): void
    {
        $raw = $this->resolveRaw($path);
        if (!empty($raw['__root'])) {
            throw new \RuntimeException("can't convert obj");
        }
        $file = [
            'FileName' => (string) ($raw['FileName'] ?? ''),
            'Size' => (int) ($raw['Size'] ?? 0),
            'UpdateAt' => $raw['UpdateAt'] ?? '0001-01-01T00:00:00Z',
            'FileId' => $raw['FileId'] ?? 0,
            'Type' => (int) ($raw['Type'] ?? 0),
            'Etag' => (string) ($raw['Etag'] ?? ''),
            'S3KeyFlag' => (string) ($raw['S3KeyFlag'] ?? ''),
            'DownloadUrl' => (string) ($raw['DownloadUrl'] ?? ''),
        ];
        $this->request(self::MAIN_API . '/file/trash', 'POST', [
            'driveId' => 0,
            'operation' => true,
            'fileTrashInfoList' => [$file],
        ]);
        $this->clearCache();
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $dstId = $this->resolveId($dstDir);
        $size = (int) filesize($sourceFile);
        $etag = strtolower((string) md5_file($sourceFile));
        $checkpoint = UploadCheckpoint::forUpload(
            '123pan',
            $this->storage,
            Path::join($dstDir, $name),
            $size,
            $etag
        );
        $saved = $checkpoint->load();
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $resumed = false;
            $state = null;
            $data = null;
            if ($attempt === 1 && is_array($saved)) {
                $upReq = $saved['upload'] ?? null;
                if (is_array($upReq)
                    && (int) ($saved['file_size'] ?? -1) === $size
                    && (string) ($upReq['Key'] ?? '') !== ''
                    && (string) ($upReq['UploadId'] ?? '') !== ''
                    && (string) ($upReq['Bucket'] ?? '') !== ''
                    && ((string) ($upReq['AccessKeyId'] ?? '') === ''
                        || (string) ($upReq['SecretAccessKey'] ?? '') === ''
                        || (string) ($upReq['SessionToken'] ?? '') === '')) {
                    $resumed = true;
                    $data = $upReq;
                    $state = $saved;
                } else {
                    $checkpoint->delete();
                }
            }
            try {
                if (!$resumed) {
                    $resp = $this->request(self::MAIN_API . '/file/upload_request', 'POST', [
                        'driveId' => 0,
                        'duplicate' => 2,
                        'etag' => $etag,
                        'fileName' => $name,
                        'parentFileId' => $dstId,
                        'size' => $size,
                        'type' => 0,
                    ]);
                    $data = is_array($resp['data'] ?? null) ? $resp['data'] : [];
                    $reuse = !empty($data['Reuse']);
                    $key = (string) ($data['Key'] ?? '');
                    if ($reuse || $key === '') {
                        $checkpoint->delete();
                        $this->clearCache();
                        return;
                    }
                    $ak = (string) ($data['AccessKeyId'] ?? '');
                    $sk = (string) ($data['SecretAccessKey'] ?? '');
                    $token = (string) ($data['SessionToken'] ?? '');
                    if ($ak !== '' && $sk !== '' && $token !== '') {
                        // Single SigV4 PutObject has no resumable upload session.
                        $checkpoint->delete();
                        $this->uploadS3Static($data, $sourceFile, $size);
                        $this->request(self::MAIN_API . '/file/upload_complete', 'POST', [
                            'fileId' => $data['FileId'] ?? 0,
                        ]);
                        $this->clearCache();
                        return;
                    }
                    $state = [
                        'file_size' => $size,
                        'upload' => $data,
                        'done_parts' => [],
                    ];
                }
                $multi = $size > self::CHUNK_SIZE;
                $this->uploadPresigned(
                    $data,
                    $sourceFile,
                    $size,
                    $multi ? $checkpoint : null,
                    $state
                );
                $checkpoint->delete();
                $this->clearCache();
                return;
            } catch (\Throwable $e) {
                if ($resumed && $attempt < 2) {
                    $checkpoint->delete();
                    continue;
                }
                throw $e;
            }
        }
        throw new \RuntimeException('upload failed');
    }

    /**
     * @param array<string,mixed> $upReq
     * @param array<string,mixed>|null $state
     */
    private function uploadPresigned(array $upReq, string $sourceFile, int $size, ?UploadCheckpoint $checkpoint = null, ?array &$state = null): void
    {
        $chunkSize = self::CHUNK_SIZE;
        $chunkCount = 1;
        if ($size > $chunkSize) {
            $chunkCount = (int) ceil($size / $chunkSize);
        }
        $lastChunkSize = $size % $chunkSize;
        if ($lastChunkSize === 0) {
            $lastChunkSize = $chunkSize;
        }
        $multi = $chunkCount > 1;
        if ($multi && $checkpoint !== null && is_array($state)) {
            $state['file_size'] = $size;
            $state['upload'] = $upReq;
            if (!is_array($state['done_parts'] ?? null)) {
                $state['done_parts'] = [];
            }
            $checkpoint->save($state);
        }
        $done = [];
        if ($checkpoint !== null && is_array($state)) {
            $done = array_flip(UploadCheckpoint::partsFromState($state));
        }
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        try {
            $cur = 1;
            while ($cur <= $chunkCount) {
                if (isset($done[$cur])) {
                    $cur++;
                    continue;
                }
                $start = $cur;
                $end = $cur;
                while ($end <= $chunkCount && !isset($done[$end]) && ($end - $start) < 10) {
                    $end++;
                }
                $urls = $multi
                    ? $this->getS3Urls('/file/s3_repare_upload_parts_batch', $upReq, $start, $end)
                    : $this->getS3Urls('/file/s3_upload_object/auth', $upReq, $start, $end);
                for ($part = $start; $part < $end; $part++) {
                    $offset = ($part - 1) * $chunkSize;
                    $curSize = $part === $chunkCount ? $lastChunkSize : $chunkSize;
                    if ($offset + $curSize > $size) {
                        $curSize = max(0, $size - $offset);
                    }
                    $data = '';
                    if ($curSize > 0) {
                        fseek($fh, $offset);
                        $data = (string) fread($fh, $curSize);
                    }
                    $attempt = 0;
                    while (true) {
                        $attempt++;
                        $uploadUrl = (string) ($urls[(string) $part] ?? '');
                        if ($uploadUrl === '') {
                            throw new \RuntimeException('upload url is empty');
                        }
                        $res = Http::request('PUT', $uploadUrl, $data, [
                            'Content-Length' => (string) strlen($data),
                        ], ['timeout' => 600]);
                        if ($res['status'] === 200) {
                            break;
                        }
                        if ($res['status'] === 403 && $attempt < 3) {
                            $urls = $multi
                                ? $this->getS3Urls('/file/s3_repare_upload_parts_batch', $upReq, $part, $end)
                                : $this->getS3Urls('/file/s3_upload_object/auth', $upReq, $part, $end);
                            continue;
                        }
                        throw new \RuntimeException('upload s3 chunk ' . $part . ' failed, status code: ' . $res['status'] . ', body: ' . mb_substr($res['body'], 0, 300));
                    }
                    if ($checkpoint !== null && is_array($state)) {
                        $state = UploadCheckpoint::markPartDone($state, $part);
                        $checkpoint->save($state);
                    }
                }
                $cur = $end;
            }
        } finally {
            fclose($fh);
        }
        $this->completeS3($upReq, $size, $multi);
    }

    /**
     * @param array<string,mixed> $upReq
     * @return array<string,string>
     */
    private function getS3Urls(string $endpoint, array $upReq, int $start, int $end): array
    {
        $body = [
            'bucket' => (string) ($upReq['Bucket'] ?? ''),
            'key' => (string) ($upReq['Key'] ?? ''),
            'partNumberEnd' => $end,
            'partNumberStart' => $start,
            'uploadId' => (string) ($upReq['UploadId'] ?? ''),
            'StorageNode' => (string) ($upReq['StorageNode'] ?? ''),
        ];
        $resp = $this->request(self::MAIN_API . $endpoint, 'POST', $body);
        $urls = $resp['data']['presignedUrls'] ?? [];
        if (!is_array($urls)) {
            return [];
        }
        $out = [];
        foreach ($urls as $k => $v) {
            $out[(string) $k] = (string) $v;
        }
        return $out;
    }

    /** @param array<string,mixed> $upReq */
    private function completeS3(array $upReq, int $fileSize, bool $isMultipart): void
    {
        $this->request(self::MAIN_API . '/file/upload_complete/v2', 'POST', [
            'StorageNode' => (string) ($upReq['StorageNode'] ?? ''),
            'bucket' => (string) ($upReq['Bucket'] ?? ''),
            'fileId' => $upReq['FileId'] ?? 0,
            'fileSize' => $fileSize,
            'isMultipart' => $isMultipart,
            'key' => (string) ($upReq['Key'] ?? ''),
            'uploadId' => (string) ($upReq['UploadId'] ?? ''),
        ]);
    }

    /** @param array<string,mixed> $upReq */
    private function uploadS3Static(array $upReq, string $sourceFile, int $size): void
    {
        if ($size > 5368709120) {
            throw new \RuntimeException('file too large for single S3 PUT upload (>5GB)');
        }
        $endpoint = rtrim((string) ($upReq['EndPoint'] ?? ''), '/');
        if ($endpoint === '') {
            throw new \RuntimeException('empty S3 endpoint');
        }
        if (!str_contains($endpoint, '://')) {
            $endpoint = 'https://' . $endpoint;
        }
        $parts = parse_url($endpoint);
        $host = ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $bucket = (string) ($upReq['Bucket'] ?? '');
        $key = ltrim((string) ($upReq['Key'] ?? ''), '/');
        $canonicalUri = '/' . rawurlencode($bucket) . '/' . implode('/', array_map('rawurlencode', explode('/', $key)));
        $url = $endpoint . $canonicalUri;

        $region = '123pan';
        $service = 's3';
        $ak = (string) ($upReq['AccessKeyId'] ?? '');
        $sk = (string) ($upReq['SecretAccessKey'] ?? '');
        $token = (string) ($upReq['SessionToken'] ?? '');
        $now = time();
        $amzDate = gmdate('Ymd\THis\Z', $now);
        $dateStamp = gmdate('Ymd', $now);
        $payloadHash = (string) hash_file('sha256', $sourceFile);

        $headersToSign = [
            'host' => $host,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
            'x-amz-security-token' => $token,
        ];
        ksort($headersToSign, SORT_STRING);
        $canonicalHeaders = '';
        $signedHeadersList = [];
        foreach ($headersToSign as $k => $v) {
            $canonicalHeaders .= $k . ':' . trim($v) . "\n";
            $signedHeadersList[] = $k;
        }
        $signedHeaders = implode(';', $signedHeadersList);
        $canonicalRequest = "PUT\n" . $canonicalUri . "\n\n" . $canonicalHeaders . "\n" . $signedHeaders . "\n" . $payloadHash;
        $scope = $dateStamp . '/' . $region . '/' . $service . '/aws4_request';
        $stringToSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonicalRequest);
        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4' . $sk, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', $service, $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);
        $authorization = 'AWS4-HMAC-SHA256 Credential=' . $ak . '/' . $scope
            . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;

        $headers = [
            'Host' => $host,
            'Authorization' => $authorization,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
            'x-amz-security-token' => $token,
            'Content-Length' => (string) $size,
        ];
        $res = Http::request('PUT', $url, null, $headers, [
            'upload_file' => $sourceFile,
            'in_filesize' => $size,
            'timeout' => 0,
        ]);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new \RuntimeException('s3 upload failed, status: ' . $res['status'] . ', body: ' . mb_substr($res['body'], 0, 300));
        }
    }

    public function details(): ?array
    {
        try {
            $resp = $this->request(self::MAIN_API . '/user/info', 'GET');
        } catch (\Throwable) {
            return null;
        }
        $data = is_array($resp['data'] ?? null) ? $resp['data'] : [];
        $total = (int) ($data['SpacePermanent'] ?? 0) + (int) ($data['SpaceTemp'] ?? 0);
        $used = (int) ($data['SpaceUsed'] ?? 0);
        return [
            'total_space' => $total,
            'used_space' => $used,
            'free_space' => max(0, $total - $used),
        ];
    }

    // ------------------------------------------------------------------
    // Seed rapid upload (port of drivers/123/seed_rapid.go)
    // ------------------------------------------------------------------

    /** @return array<int,string> */
    public function rapidHashAlgos(): array
    {
        return ['md5'];
    }

    public function rapidHashNeedsPieces(): bool
    {
        return false;
    }

    /**
     * @param array<string,mixed> $req
     */
    public function rapidUploadByHashes(string $dstDir, array $req, bool $overwrite = false): ?Obj
    {
        $whole = is_array($req['whole'] ?? null) ? $req['whole'] : [];
        $etag = strtolower(trim((string) ($whole['md5'] ?? '')));
        if (strlen($etag) < 32) {
            throw new \RuntimeException('unavailable hash: md5 is required');
        }
        $name = (string) ($req['name'] ?? '');
        $size = (int) ($req['size'] ?? 0);
        if ($size < 0) {
            $size = 0;
        }
        $dstId = $this->resolveId($dstDir);
        $resp = $this->request(self::MAIN_API . '/file/upload_request', 'POST', [
            'driveId' => 0,
            'duplicate' => $overwrite ? 2 : 0,
            'etag' => $etag,
            'fileName' => $name,
            'parentFileId' => $dstId,
            'size' => $size,
            'type' => 0,
        ]);
        $data = is_array($resp['data'] ?? null) ? $resp['data'] : [];
        $reuse = !empty($data['Reuse']);
        $key = (string) ($data['Key'] ?? '');
        if (!$reuse && $key !== '') {
            throw new \RuntimeException('rapid upload failed: file hash mismatch');
        }
        $this->clearCache();
        $obj = Obj::file($name, $size, time(), time());
        $obj->id = (string) ($data['FileId'] ?? '');
        $obj->path = Path::join($dstDir, $name);
        $obj->provider = '123Pan';
        $obj->hashInfo['md5'] = $etag;
        return $obj;
    }

    // ------------------------------------------------------------------
    // Offline download (123Pan)
    // ------------------------------------------------------------------

    /** @return array<int,string> */
    public function offlineTools(): array
    {
        return ['123Pan'];
    }

    /**
     * @param array<string,mixed> $options
     * @return array{task_id:string,status:string,raw:mixed}
     */
    public function offlineDownload(string $dstDir, string $uri, array $options = []): array
    {
        $uri = trim($uri);
        if ($uri === '') {
            $uri = trim((string) ($options['url'] ?? ''));
        }
        if ($uri === '') {
            throw new \RuntimeException('offline url is empty');
        }
        $resolve = $this->request(self::MAIN_API . '/v2/offline_download/task/resolve', 'POST', [
            'urls' => $uri,
        ]);
        $list = is_array($resolve['data']['list'] ?? null) ? $resolve['data']['list'] : [];
        if ($list === []) {
            throw new \RuntimeException('offline resolve failed: empty response');
        }
        $first = is_array($list[0] ?? null) ? $list[0] : [];
        if ((int) ($first['result'] ?? 0) !== 0) {
            $msg = trim((string) ($first['err_msg'] ?? ''));
            throw new \RuntimeException($msg !== '' ? $msg : 'offline resolve failed');
        }
        $resourceId = (int) ($first['id'] ?? 0);
        if ($resourceId === 0) {
            throw new \RuntimeException('offline resolve failed: empty resource id');
        }
        $selectFileIds = [];
        foreach ((array) ($first['files'] ?? []) as $f) {
            if (is_array($f) && (int) ($f['id'] ?? 0) > 0) {
                $selectFileIds[] = (int) $f['id'];
            }
        }
        if ($selectFileIds === []) {
            throw new \RuntimeException('offline resolve failed: empty file list');
        }
        $dstId = $this->resolveId($dstDir);
        if (!is_numeric($dstId)) {
            throw new \RuntimeException('invalid destination dir id: ' . $dstId);
        }
        $uploadDir = (int) $dstId;
        $submit = $this->request(self::MAIN_API . '/v2/offline_download/task/submit', 'POST', [
            'resource_list' => [
                [
                    'resource_id' => $resourceId,
                    'select_file_id' => $selectFileIds,
                ],
            ],
            'upload_dir' => $uploadDir,
        ]);
        $taskList = is_array($submit['data']['task_list'] ?? null) ? $submit['data']['task_list'] : [];
        if ($taskList === []) {
            throw new \RuntimeException('offline submit failed: empty task list');
        }
        $task = is_array($taskList[0] ?? null) ? $taskList[0] : [];
        if ((int) ($task['result'] ?? 0) !== 0) {
            throw new \RuntimeException('offline submit failed');
        }
        $taskId = (int) ($task['task_id'] ?? 0);
        if ($taskId === 0) {
            throw new \RuntimeException('offline submit failed: empty task id');
        }
        return ['task_id' => (string) $taskId, 'status' => 'queued', 'raw' => $task];
    }

    /**
     * @return array{percent:float,status:int|string,done:bool,failed:bool,message:string,raw:mixed}
     */
    public function offlineDownloadStatus(string $taskId): array
    {
        if (!is_numeric($taskId) || (int) $taskId <= 0) {
            throw new \RuntimeException('failed to parse task ID: ' . $taskId);
        }
        $id = (int) $taskId;
        $page = 1;
        $pageSize = 100;
        for ($guard = 0; $guard < 100000; $guard++) {
            $resp = $this->request(self::MAIN_API . '/offline_download/task/list', 'POST', [
                'current_page' => $page,
                'page_size' => $pageSize,
                'status_arr' => [0, 1, 2, 3],
            ]);
            $list = is_array($resp['data']['list'] ?? null) ? $resp['data']['list'] : [];
            foreach ($list as $t) {
                if (!is_array($t) || (int) ($t['task_id'] ?? 0) !== $id) {
                    continue;
                }
                $status = (int) ($t['status'] ?? 0);
                $done = $status === 2;
                $failed = $status === 1;
                $message = match ($status) {
                    0 => 'downloading',
                    1 => 'failed',
                    2 => 'succeed',
                    3 => 'retrying',
                    default => 'status_' . $status,
                };
                return [
                    'percent' => (float) ($t['progress'] ?? 0),
                    'status' => $status,
                    'done' => $done,
                    'failed' => $failed,
                    'message' => $message,
                    'raw' => $t,
                ];
            }
            $total = (int) ($resp['data']['total'] ?? 0);
            if ($list === [] || $page * $pageSize >= $total) {
                break;
            }
            $page++;
        }
        throw new \RuntimeException('offline task not found');
    }

    public function offlineDownloadRemove(string $taskId): void
    {
        if (!is_numeric($taskId) || (int) $taskId <= 0) {
            throw new \RuntimeException('failed to parse task ID: ' . $taskId);
        }
        $this->request(self::MAIN_API . '/offline_download/task/delete', 'POST', [
            'task_ids' => [(int) $taskId],
        ]);
    }
}
