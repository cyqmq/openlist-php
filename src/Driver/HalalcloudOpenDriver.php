<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/halalcloud_open (HalalCloud Open API, JSON + HL6 signing).
 *
 * Implements the SDK's HL6-HMAC-SHA256 request signing, refresh-token flow on
 * HTTP 401, paginated listing, redirect/direct or sliced-range download links
 * (XOR + CID checks), mkdir/move/rename/copy/delete, block upload tasks with
 * CIDv1 slice names and storage quota details.
 *
 * Notes:
 *  - Slice upload retry delays are shortened compared to upstream (120s).
 *  - Rotated tokens are kept in memory only.
 */
final class HalalcloudOpenDriver extends AbstractDriver
{
    private string $host = 'openapi.2dland.cn';
    private int $timeout = 60;
    private string $clientId = '';
    private string $clientSecret = '';
    private string $refreshToken = '';
    private string $accessToken = '';
    private int $uploadThread = 3;
    private string $rootFolder = '/';
    private const SIGN_PREFIX = 'HL6';
    private const SIGN_ALGORITHM = 'HL6-HMAC-SHA256';
    private const REQUEST_SUFFIX = 'hl6_request';

    public static function info(): array
    {
        return self::metaInfo('HalalCloudOpen');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $thread = (int) ($this->addition['upload_thread'] ?? 3);
        if ($thread < 1 || $thread > 32) {
            $thread = 3;
        }
        $this->uploadThread = $thread;
        $this->refreshToken = trim((string) ($this->addition['refresh_token'] ?? ''));
        $this->clientId = (string) ($this->addition['client_id'] ?? '');
        $this->clientSecret = (string) ($this->addition['client_secret'] ?? '');
        $timeout = (int) ($this->addition['timeout'] ?? 60);
        if ($timeout <= 0) {
            $timeout = 60;
        }
        $this->timeout = $timeout;
        $host = trim((string) ($this->addition['host'] ?? ''));
        if ($host === '') {
            $host = 'openapi.2dland.cn';
        }
        if (preg_match('#^https?://#i', $host)) {
            $host = (string) (parse_url($host, PHP_URL_HOST) ?? $host);
        }
        $this->host = rtrim($host, '/');
        $this->rootFolder = Path::fixAndClean((string) ($this->addition['root_folder_path'] ?? '/'));

        // Verify credentials/token by fetching the current user.
        $this->request('POST', '/v6/user/get', null, new \stdClass());
    }

    private function apiPath(string $internal): string
    {
        $internal = Path::fixAndClean('/' . ltrim($internal, '/'));
        if ($this->rootFolder === '/') {
            return $internal;
        }
        return $internal === '/' ? $this->rootFolder : Path::join($this->rootFolder, $internal);
    }

    private static function msToSec(int $value): int
    {
        if ($value <= 0) {
            return 0;
        }
        if ($value > 100000000000) {
            return intdiv($value, 1000);
        }
        return $value;
    }

    private static function toInt(mixed $v): int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v)) {
            return (int) $v;
        }
        if (is_string($v) && $v !== '') {
            return (int) $v;
        }
        return 0;
    }

    private static function base36(int $value): string
    {
        $digits = '0123456789abcdefghijklmnopqrstuvwxyz';
        if ($value === 0) {
            return '0';
        }
        $out = '';
        for ($i = 0; $i < 13 && $value > 0; $i++) {
            $rem = $value % 36;
            $out = $digits[$rem] . $out;
            $value = intdiv($value, 36);
        }
        return $out;
    }

    private static function rfc3986(string $s): string
    {
        return rawurlencode($s);
    }

    /**
     * Signed API call. Returns decoded JSON object/array.
     *
     * @param array<string,string>|null $params
     * @param mixed $body JSON-serialisable body or null
     * @return array<mixed>
     */
    private function request(string $method, string $path, ?array $params, mixed $body, bool $isRefresh = false, bool $allowRetry = true): array
    {
        $bodyRaw = '';
        if ($body !== null) {
            $encoded = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded === false) {
                throw new \RuntimeException('Failed to marshal request body');
            }
            $bodyRaw = $encoded;
        }
        $now = time();
        $timestamp = gmdate('Y-m-d\TH:i:s\Z', $now);
        $headers = [
            'host' => $this->host,
            'x-hl-nonce' => self::base36((int) (microtime(true) * 1000000000)),
            'x-hl-timestamp' => $timestamp,
            'other-header' => 'other-value',
        ];
        $signedSet = [
            'host' => true,
            'x-hl-nonce' => true,
            'x-hl-timestamp' => true,
            'other-header' => true,
        ];
        if ($body !== null) {
            $headers['content-type'] = 'application/json; charset=utf-8';
            $signedSet['content-type'] = true;
        }
        $signedHeadersList = array_keys($signedSet);
        sort($signedHeadersList, SORT_STRING);
        $canonicalHeaders = '';
        foreach ($signedHeadersList as $h) {
            $canonicalHeaders .= $h . ':' . ($headers[$h] ?? '') . "\n";
        }
        $signedHeaders = implode(';', $signedHeadersList);
        $canonicalQuery = '';
        if ($params !== null && $params !== []) {
            $keys = array_map(static fn (string $k): string => self::rfc3986($k), array_keys($params));
            sort($keys, SORT_STRING);
            $orig = [];
            foreach ($params as $k => $v) {
                $orig[self::rfc3986((string) $k)] = (string) $v;
            }
            $parts = [];
            foreach ($keys as $k) {
                $parts[] = $k . '=' . self::rfc3986($orig[$k] ?? '');
            }
            $canonicalQuery = implode('&', $parts);
        }
        $hashedPayload = hash('sha256', $bodyRaw);
        $canonicalRequest = $method . "\n" . $path . "\n" . $canonicalQuery . "\n" . $canonicalHeaders . "\n" . $signedHeaders . "\n" . $hashedPayload;
        $dateString = gmdate('Y-m-d', $now);
        $scope = $dateString . '/' . $this->accessToken . '/' . self::REQUEST_SUFFIX;
        $stringToSign = self::SIGN_ALGORITHM . "\n" . $timestamp . "\n" . $scope . "\n" . hash('sha256', $canonicalRequest);
        $secretKey = self::SIGN_PREFIX . $this->clientSecret;
        $dateKey = hash_hmac('sha256', $dateString, $secretKey, true);
        $tokenKey = hash_hmac('sha256', $this->accessToken, $dateKey, true);
        $signingKey = hash_hmac('sha256', self::REQUEST_SUFFIX, $tokenKey, true);
        $signature = hash_hmac('sha256', $stringToSign, $signingKey);
        $authorization = self::SIGN_ALGORITHM . ' Credential=' . $this->clientId . '/' . $scope
            . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;
        $headers['authorization'] = $authorization;

        $url = 'https://' . $this->host . $path;
        if ($canonicalQuery !== '') {
            $url .= '?' . $canonicalQuery;
        }
        $sendHeaders = [];
        foreach ($headers as $k => $v) {
            $sendHeaders[$k] = $v;
        }
        $res = Http::request($method, $url, $body !== null ? $bodyRaw : null, $sendHeaders, ['timeout' => $this->timeout]);

        $status = $res['status'];
        if ($status === 401 && $allowRetry && !$isRefresh && !$this->isAuthEndpoint($path)) {
            try {
                $this->refreshToken();
            } catch (\Throwable $e) {
                $apiErr = is_array($res['json']) ? $res['json'] : [];
                if ($apiErr !== []) {
                    $this->throwApiError($apiErr, $status);
                }
                throw new \RuntimeException('Authentication failed and token refresh failed: ' . $e->getMessage());
            }
            return $this->request($method, $path, $params, $body, $isRefresh, false);
        }
        if ($status < 200 || $status >= 300) {
            if (is_array($res['json'])) {
                $this->throwApiError($res['json'], $status);
            }
            throw new \RuntimeException('HTTP ' . $status . ': ' . substr($res['body'], 0, 500));
        }
        if ($res['json'] === null) {
            if (trim($res['body']) === '') {
                return [];
            }
            $decoded = json_decode($res['body'], true);
            if (!is_array($decoded)) {
                throw new \RuntimeException('unmarshal_error: invalid json response');
            }
            return $decoded;
        }
        if (!is_array($res['json'])) {
            throw new \RuntimeException('unmarshal_error: response is not an object');
        }
        return $res['json'];
    }

    /** @param array<string,mixed> $apiErr */
    private function throwApiError(array $apiErr, int $status): never
    {
        $code = (string) ($apiErr['code'] ?? '');
        $message = (string) ($apiErr['message'] ?? '');
        if ($status > 0) {
            throw new \RuntimeException('API Error [' . $code . '] (HTTP ' . $status . '): ' . $message);
        }
        throw new \RuntimeException('API Error [' . $code . ']: ' . $message);
    }

    private function isAuthEndpoint(string $path): bool
    {
        foreach (['/auth', '/login', '/token', '/oauth'] as $needle) {
            if (str_contains($path, $needle)) {
                return true;
            }
        }
        return false;
    }

    private function refreshToken(): void
    {
        if ($this->refreshToken === '') {
            throw new \RuntimeException('refresh token is empty');
        }
        $res = $this->request('POST', '/v6/oauth/refresh_token', null, [
            'refresh_token' => $this->refreshToken,
            'grant_type' => 'refresh_token',
            'client_id' => $this->clientId,
        ], true, false);
        $access = (string) ($res['access_token'] ?? '');
        $refresh = (string) ($res['refresh_token'] ?? '');
        $this->accessToken = $access;
        $this->refreshToken = $refresh;
        $this->persistAddition(['refresh_token' => $refresh, 'access_token' => $access]);
    }

    /** @param array<string,mixed> $f */
    private static function fileToObj(array $f, string $internalPath): Obj
    {
        $obj = new Obj();
        $obj->id = (string) ($f['identity'] ?? '');
        $name = (string) ($f['name'] ?? '');
        $obj->name = $name !== '' ? $name : Path::base($internalPath);
        $obj->size = self::toInt($f['size'] ?? 0);
        $obj->isDir = !empty($f['dir']);
        $obj->modified = self::msToSec(self::toInt($f['update_ts'] ?? 0));
        $obj->created = self::msToSec(self::toInt($f['create_ts'] ?? 0));
        if ($obj->created === 0) {
            $obj->created = $obj->modified;
        }
        $obj->path = $internalPath;
        $obj->provider = 'HalalCloudOpen';
        $contentIdentity = (string) ($f['content_identity'] ?? '');
        if ($contentIdentity !== '') {
            $obj->hashInfo['content_identity'] = $contentIdentity;
        }
        return $obj;
    }

    /** @return array<int,array<string,mixed>> */
    private function listRaw(string $internalDir): array
    {
        $apiDir = $this->apiPath($internalDir);
        $token = '';
        $files = [];
        $safety = 0;
        while (true) {
            $listInfo = ['limit' => '100'];
            if ($token !== '') {
                $listInfo['token'] = $token;
            }
            $body = [
                'parent' => ['path' => $apiDir],
                'list_info' => $listInfo,
            ];
            $res = $this->request('POST', '/v6/userfile/list', null, $body);
            foreach ((array) ($res['files'] ?? []) as $f) {
                if (is_array($f)) {
                    $files[] = $f;
                }
            }
            $next = (string) ($res['list_info']['token'] ?? '');
            if ($next === '' || ++$safety > 10000) {
                break;
            }
            $token = $next;
        }
        return $files;
    }

    /** @return array<string,mixed>|null */
    private function resolveFileRaw(string $internalPath): ?array
    {
        $internalPath = Path::fixAndClean('/' . ltrim($internalPath, '/'));
        if ($internalPath === '/') {
            return ['identity' => '', 'name' => '', 'path' => $this->apiPath('/'), 'dir' => true, 'size' => 0];
        }
        $parent = Path::dir($internalPath);
        $name = Path::base($internalPath);
        try {
            $files = $this->listRaw($parent);
        } catch (\Throwable) {
            return null;
        }
        foreach ($files as $f) {
            if ((string) ($f['name'] ?? '') === $name) {
                return $f;
            }
        }
        return null;
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $files = $this->listRaw($dir);
        $out = [];
        foreach ($files as $f) {
            $name = (string) ($f['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $out[] = self::fileToObj($f, Path::join($dir, $name));
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->provider = 'HalalCloudOpen';
            $obj->path = '/';
            return $obj;
        }
        $raw = $this->resolveFileRaw($path);
        if ($raw === null) {
            throw new \RuntimeException('object not found');
        }
        return self::fileToObj($raw, $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $fid = $file->id;
        $fpath = $file->path;
        if ($fid === '') {
            $raw = $this->resolveFileRaw($path);
            $fid = (string) ($raw['identity'] ?? '');
            $fpath = $this->apiPath($path);
        }
        if (!empty($args['redirect'])) {
            $body = [];
            if ($fid !== '') {
                $body['identity'] = $fid;
            } else {
                $body['path'] = $this->apiPath($path);
            }
            $fi = $this->request('POST', '/v6/userfile/get_direct_download_address', null, $body);
            $url = (string) ($fi['download_address'] ?? '');
            if ($url === '') {
                throw new \RuntimeException('server returns no download address');
            }
            return [
                'kind' => 'remote',
                'url' => $url,
                'headers' => [],
                'contentLength' => $file->size,
            ];
        }
        $parseBody = [];
        if ($fid !== '') {
            $parseBody['identity'] = $fid;
        }
        $remotePath = $file->path !== '' && str_starts_with($file->path, '/') && $this->rootFolder === '/' ? $file->path : $this->apiPath($path);
        $parseBody['path'] = $remotePath;
        $result = $this->request('POST', '/v6/userfile/parse_file_slice', null, $parseBody);
        $rawNodes = array_values(array_map('strval', (array) ($result['raw_nodes'] ?? [])));
        $size = self::toInt($result['file_size'] ?? 0);
        if ($size <= 0) {
            $size = $file->size;
        }
        $chunkSizes = [];
        foreach ((array) ($result['sizes'] ?? []) as $s) {
            if (!is_array($s)) {
                continue;
            }
            $startIdx = self::toInt($s['start_index'] ?? 0);
            $endIdx = self::toInt($s['end_index'] ?? 0);
            if ($endIdx === 0) {
                $endIdx = $startIdx;
            }
            $cs = self::toInt($s['size'] ?? 0);
            for ($j = $startIdx; $j <= $endIdx; $j++) {
                $chunkSizes[] = $cs;
            }
        }
        $sha1 = (string) ($result['sha1'] ?? '');
        $addresses = [];
        $expireAt = 0;
        $count = count($rawNodes);
        for ($start = 0; $start < $count; $start += 200) {
            $slice = array_slice($rawNodes, $start, 200);
            $addrRes = $this->request('POST', '/v6/userfile/get_slice_download_address', null, [
                'identity' => array_values($slice),
                'version' => 1,
            ]);
            $expireAt = self::toInt($addrRes['expire_at'] ?? 0);
            foreach ((array) ($addrRes['addresses'] ?? []) as $a) {
                if (!is_array($a)) {
                    continue;
                }
                $addresses[] = [
                    'identity' => (string) ($a['identity'] ?? ''),
                    'download_address' => (string) ($a['download_address'] ?? ''),
                    'download_token' => (string) ($a['download_token'] ?? ''),
                    'encrypt' => self::toInt($a['encrypt'] ?? 0),
                    'store_type' => self::toInt($a['store_type'] ?? 0),
                ];
            }
        }
        if ($chunkSizes === [] && $size > 0) {
            $chunkSizes[] = $size;
        }
        $streamFn = function (int $start, int $length, callable $emit) use ($addresses, $chunkSizes, $size, $sha1): void {
            $chunkOffsets = [];
            $acc = 0;
            foreach ($chunkSizes as $idx => $cs) {
                $chunkOffsets[$idx] = $acc;
                $acc += $cs;
            }
            $cache = [];
            $fetch = function (int $idx) use (&$cache, $addresses): string {
                if (isset($cache[$idx])) {
                    return $cache[$idx];
                }
                $addr = $addresses[$idx] ?? null;
                if ($addr === null || ($addr['download_address'] ?? '') === '') {
                    throw new \RuntimeException('missing slice download address for chunk ' . $idx);
                }
                $url = (string) $addr['download_address'];
                $body = null;
                $lastErr = '';
                for ($attempt = 0; $attempt < 3; $attempt++) {
                    try {
                        $res = Http::request('GET', $url, null, [], ['timeout' => 60]);
                        if ($res['status'] !== 200) {
                            throw new \RuntimeException('bad status: ' . $res['status'] . ', body: ' . substr($res['body'], 0, 200));
                        }
                        $body = $res['body'];
                        break;
                    } catch (\Throwable $e) {
                        $lastErr = $e->getMessage();
                        usleep(1000000);
                    }
                }
                if ($body === null) {
                    throw new \RuntimeException($lastErr !== '' ? $lastErr : 'failed to fetch slice');
                }
                $enc = ((int) ($addr['encrypt'] ?? 0)) & 0xff;
                if ($enc > 0 && $body !== '') {
                    $body = $body ^ str_repeat(chr($enc), strlen($body));
                }
                if ((int) ($addr['store_type'] ?? 0) !== 10) {
                    $cid = (string) ($addr['identity'] ?? '');
                    try {
                        $ok = HalalcloudCid::verify($cid, $body);
                    } catch (\Throwable $e) {
                        throw new \RuntimeException('bad cid: ' . $cid . ': ' . $e->getMessage());
                    }
                    if (!$ok) {
                        throw new \RuntimeException('bad cid: ' . $cid);
                    }
                }
                $cache[$idx] = $body;
                return $body;
            };
            $end = ($length < 0 || $start + $length >= $size) ? $size : min($size, $start + $length);
            $pos = max(0, $start);
            while ($pos < $end) {
                $chunkIdx = -1;
                foreach ($chunkOffsets as $idx => $off) {
                    if ($pos >= $off && $pos < $off + $chunkSizes[$idx]) {
                        $chunkIdx = $idx;
                        break;
                    }
                }
                if ($chunkIdx < 0) {
                    break;
                }
                $chunk = $fetch($chunkIdx);
                $off = $chunkOffsets[$chunkIdx];
                $localStart = $pos - $off;
                $take = min($end - $pos, $chunkSizes[$chunkIdx] - $localStart, strlen($chunk) - $localStart);
                if ($take <= 0) {
                    break;
                }
                $emit(substr($chunk, $localStart, $take));
                $pos += $take;
            }
        };
        return [
            'kind' => 'stream',
            'size' => $size,
            'contentType' => 'application/octet-stream',
            'stream' => $streamFn,
        ];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $this->request('POST', '/v6/userfile/create', null, [
            'path' => $this->apiPath($parentDir),
            'name' => $name,
        ]);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $dstDir = Path::fixAndClean('/' . ltrim($dstDir, '/'));
        $this->request('POST', '/v6/userfile/move', null, [
            'source' => [['path' => $this->apiPath($srcPath)]],
            'dest' => ['path' => $this->apiPath($dstDir)],
        ]);
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $this->request('POST', '/v6/userfile/rename', null, [
            'path' => $this->apiPath($path),
            'name' => $newName,
        ]);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $dstDir = Path::fixAndClean('/' . ltrim($dstDir, '/'));
        $srcRaw = $this->resolveFileRaw($srcPath);
        $dstRaw = $this->resolveFileRaw($dstDir);
        $id = (string) ($srcRaw['identity'] ?? '');
        $source = [];
        if ($id !== '') {
            $source['identity'] = $id;
        } else {
            $source['path'] = $this->apiPath($srcPath);
        }
        $dest = [];
        $destId = (string) ($dstRaw['identity'] ?? '');
        if ($destId !== '') {
            $dest['identity'] = $destId;
        } else {
            $dest['path'] = $this->apiPath($dstDir);
        }
        $this->request('POST', '/v6/userfile/copy', null, [
            'source' => [$source],
            'dest' => $dest,
        ]);
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $raw = $this->resolveFileRaw($path);
        $source = ['path' => $this->apiPath($path)];
        $id = (string) ($raw['identity'] ?? '');
        if ($id !== '') {
            $source['identity'] = $id;
        }
        $this->request('POST', '/v6/userfile/delete', null, [
            'source' => [$source],
        ]);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $dstDir = Path::fixAndClean('/' . ltrim($dstDir, '/'));
        $size = (int) filesize($sourceFile);
        $newPath = $this->apiPath(Path::join($dstDir, $name));
        $task = $this->request('POST', '/v6/userfile/create_upload_task', null, [
            'path' => $newPath,
            'size' => (string) $size,
        ]);
        if (!empty($task['created'])) {
            return;
        }
        $uploadAddress = rtrim((string) ($task['upload_address'] ?? ''), '/');
        $taskId = (string) ($task['task'] ?? '');
        if ($uploadAddress === '' || $taskId === '') {
            throw new \RuntimeException('invalid upload task response');
        }
        $blockSize = self::toInt($task['block_size'] ?? 0);
        if ($blockSize <= 0) {
            $blockSize = 4 * 1024 * 1024;
        }
        $codec = self::toInt($task['block_codec'] ?? 0);
        if ($codec <= 0) {
            $codec = 0x55;
        }
        $mhType = self::toInt($task['block_hash_type'] ?? 0);
        if ($mhType <= 0) {
            $mhType = 0x12;
        }
        $slices = [];
        $fh = fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        try {
            $remaining = $size;
            while ($remaining > 0) {
                $buf = '';
                $want = min($blockSize, $remaining);
                while (strlen($buf) < $want) {
                    $part = fread($fh, $want - strlen($buf));
                    if ($part === false || $part === '') {
                        throw new \RuntimeException('failed to read upload block');
                    }
                    $buf .= $part;
                }
                $remaining -= strlen($buf);
                $cid = HalalcloudCid::makeV1($codec, $mhType, $buf);
                $this->postFileSlice($buf, $taskId, $uploadAddress, $cid);
                $slices[] = $cid;
            }
        } finally {
            fclose($fh);
        }
        $this->makeFile($slices, $taskId, $uploadAddress);
    }

    private function postFileSlice(string $data, string $taskId, string $uploadAddress, string $cid): void
    {
        $url = $uploadAddress . '/' . rawurlencode($taskId) . '/' . rawurlencode($cid);
        $lastErr = new \RuntimeException('upload file slice failed');
        for ($attempt = 0; $attempt < 5; $attempt++) {
            try {
                $check = Http::request('GET', $url, null, ['Accept' => 'application/json'], ['timeout' => 30]);
                if ($check['status'] !== 200) {
                    throw new \RuntimeException('upload file slice failed, status code: ' . $check['status']);
                }
                $exists = json_decode($check['body'], true);
                if ($exists === true) {
                    return;
                }
                $post = Http::request('POST', $url, $data, [
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/octet-stream',
                ], ['timeout' => 60]);
                if ($post['status'] !== 200 && $post['status'] !== 201) {
                    throw new \RuntimeException('upload file slice failed, status code: ' . $post['status'] . ', message: ' . substr($post['body'], 0, 200));
                }
                return;
            } catch (\Throwable $e) {
                $lastErr = $e;
                usleep(1000000);
            }
        }
        throw new \RuntimeException('upload file slice failed after 5 times, error: ' . $lastErr->getMessage());
    }

    /** @param array<int,string> $slices */
    private function makeFile(array $slices, string $taskId, string $uploadAddress): void
    {
        $url = $uploadAddress . '/' . rawurlencode($taskId);
        $payload = json_encode(array_values($slices), JSON_UNESCAPED_SLASHES);
        $lastErr = new \RuntimeException('mk file slice failed');
        for ($attempt = 0; $attempt < 5; $attempt++) {
            try {
                $res = Http::request('POST', $url, $payload === false ? '[]' : $payload, [
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ], ['timeout' => 120]);
                if ($res['status'] !== 200 && $res['status'] !== 201) {
                    $msg = 'mk file slice failed, status code: ' . $res['status'] . ', message: ' . substr($res['body'], 0, 300);
                    if (str_contains($res['body'], 'not found')) {
                        throw new \RuntimeException($msg);
                    }
                    throw new \RuntimeException($msg);
                }
                $decoded = json_decode($res['body'], true);
                if (!is_array($decoded)) {
                    throw new \RuntimeException('mk file failed from response: invalid json');
                }
                return;
            } catch (\Throwable $e) {
                $lastErr = $e;
                if (str_contains($e->getMessage(), 'not found')) {
                    break;
                }
                usleep(1000000);
            }
        }
        throw new \RuntimeException('mk file slice failed after 5 times, error: ' . $lastErr->getMessage());
    }

    public function details(): ?array
    {
        try {
            $res = $this->request('POST', '/v6/user/get_statistics_and_quota', null, new \stdClass());
        } catch (\Throwable) {
            return null;
        }
        $dq = is_array($res['disk_statistics_quota'] ?? null) ? $res['disk_statistics_quota'] : [];
        $total = self::toInt($dq['bytes_quota'] ?? 0);
        $used = self::toInt($dq['bytes_used'] ?? 0);
        $free = isset($dq['bytes_free']) ? self::toInt($dq['bytes_free']) : max(0, $total - $used);
        return [
            'total_space' => $total,
            'used_space' => $used,
            'free_space' => $free,
        ];
    }
}
