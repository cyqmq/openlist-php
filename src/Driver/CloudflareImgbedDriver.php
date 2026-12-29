<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/cloudflare_imgbed (Cloudflare ImgBed backend API).
 *
 * Supports paginated listing, public/API download links, virtual directories,
 * deletion, standard multipart upload, chunked multipart uploads for
 * telegram/cfr2/s3/discord channels and HuggingFace direct/LFS uploads.
 *
 * Notes:
 *  - Chunk upload / HF part uploads are sequential (uploadThread is kept for
 *    configuration compatibility).
 *  - Virtual directories live in memory for the lifetime of the driver instance.
 */
final class CloudflareImgbedDriver extends AbstractDriver
{
    private const LIST_API = '/api/manage/list';
    private const DELETE_API = '/api/manage/delete';
    private const UPLOAD_API = '/upload';
    private const HF_GET_URL_API = '/upload/huggingface/getUploadUrl';
    private const HF_COMMIT_API = '/upload/huggingface/commitUpload';
    private const HF_DIRECT_THRESHOLD = 20971520; // 20 MiB
    private const FILE_SAMPLE_SIZE = 512;
    private const LIST_PAGE_SIZE = 1000;

    private string $address = '';
    private string $token = '';
    private string $smallChannelName = '';
    private string $largeChannelName = '';
    private string $largeChannelType = '';
    private int $uploadThread = 3;
    private string $rootFolder = '/';
    private string $publicUrlPrefix = '';
    /** @var array<string,array{path:string,name:string,modified:int}> */
    private array $virtualDir = [];

    public static function info(): array
    {
        return self::metaInfo('cloudflare_imgbed');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $address = trim((string) ($this->addition['address'] ?? ''));
        if ($address === '') {
            throw new \RuntimeException('address is required');
        }
        $this->address = rtrim($address, '/');
        $this->token = (string) ($this->addition['token'] ?? '');
        $this->smallChannelName = (string) ($this->addition['smallChannelName'] ?? '');
        $this->largeChannelName = (string) ($this->addition['largeChannelName'] ?? '');
        $this->largeChannelType = (string) ($this->addition['largeChannelType'] ?? '');
        $thread = (int) ($this->addition['uploadThread'] ?? 3);
        if ($thread > 32) {
            $thread = 32;
        }
        if ($thread < 1) {
            $thread = 3;
        }
        $this->uploadThread = $thread;
        $this->rootFolder = Path::fixAndClean((string) ($this->addition['root_folder_path'] ?? '/'));
        $this->virtualDir = [];
        $this->publicUrlPrefix = '';

        // Connectivity check: request a single item from "/".
        $this->doRequest('GET', self::LIST_API, ['start' => '0', 'count' => '1', 'dir' => '/']);
    }

    private function remotePath(string $internal): string
    {
        $internal = Path::fixAndClean('/' . ltrim($internal, '/'));
        if ($this->rootFolder === '/') {
            return $internal;
        }
        return $internal === '/' ? $this->rootFolder : Path::join($this->rootFolder, $internal);
    }

    private static function toInt64(mixed $v): int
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

    /** @param array<string,mixed> $m */
    private static function getInt64(array $m, string ...$keys): int
    {
        foreach ($keys as $k) {
            if (array_key_exists($k, $m)) {
                return self::toInt64($m[$k]);
            }
        }
        return 0;
    }

    private static function mimeType(string $file): string
    {
        if (class_exists(\finfo::class)) {
            $fi = new \finfo(FILEINFO_MIME_TYPE);
            $mime = $fi->file($file);
            if (is_string($mime) && $mime !== '') {
                return $mime;
            }
        }
        return 'application/octet-stream';
    }

    /**
     * @param array<string,string> $query
     * @param mixed $body
     * @param string $bodyMode '' (JSON/raw), 'form' (multipart/form), 'urlencoded'
     * @return array{body:string,json:mixed}
     */
    private function doRequest(string $method, string $urlPath, array $query = [], mixed $body = null, string $bodyMode = '', array $headers = []): array
    {
        if (!preg_match('#^https?://#i', $urlPath)) {
            $url = $this->address . $urlPath;
        } else {
            $url = $urlPath;
        }
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $hdrs = $headers;
        if (!isset($hdrs['Authorization']) && $this->token !== '') {
            $hdrs['Authorization'] = 'Bearer ' . $this->token;
        }
        $options = ['timeout' => 300];
        if ($bodyMode === 'form') {
            $options['form'] = true;
        } elseif ($bodyMode === 'urlencoded') {
            $options['form_urlencoded'] = true;
        }
        $maxRetries = 3;
        for ($i = 0; $i < $maxRetries; $i++) {
            try {
                $res = Http::request($method, $url, $body, $hdrs, $options);
            } catch (\Throwable $e) {
                if ($i < $maxRetries - 1) {
                    sleep($i + 1);
                    continue;
                }
                throw $e;
            }
            if ($res['status'] === 429) {
                if ($i < $maxRetries - 1) {
                    sleep(($i + 1) * 2);
                    continue;
                }
                continue;
            }
            $text = $res['body'];
            $decoded = $res['json'];
            if ($decoded === null) {
                $tmp = json_decode($text, true);
                if (is_array($tmp)) {
                    $decoded = $tmp;
                }
            }
            if (is_array($decoded) && !array_is_list($decoded)) {
                $err = isset($decoded['error']) ? (string) $decoded['error'] : '';
                $msgField = isset($decoded['message']) ? (string) $decoded['message'] : '';
                if ($err !== '' || $msgField !== '') {
                    throw new \RuntimeException('API error: ' . ($err !== '' ? $err : $msgField));
                }
            }
            if ($res['status'] >= 400) {
                throw new \RuntimeException('HTTP ' . $res['status']);
            }
            return ['body' => $text, 'json' => $decoded];
        }
        throw new \RuntimeException('max retries exceeded');
    }

    /** @param array<string,mixed> $item */
    private function parseFile(array $item, string $internalDir): ?Obj
    {
        $full = (string) ($item['name'] ?? '');
        if ($full === '') {
            return null;
        }
        $name = Path::base($full);
        $size = 0;
        $modified = 0;
        $meta = $item['metadata'] ?? null;
        if (is_array($meta)) {
            $size = self::getInt64($meta, 'FileSizeBytes', 'File-Size');
            $ts = self::getInt64($meta, 'TimeStamp');
            if ($ts > 0) {
                $modified = $ts > 100000000000 ? intdiv($ts, 1000) : $ts;
            }
        }
        $internal = Path::join($internalDir, $name);
        $obj = Obj::file($name, $size, $modified, $modified);
        $obj->path = $internal;
        $obj->provider = 'cloudflare_imgbed';
        return $obj;
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $remote = $this->remotePath($dir);
        $dirSeen = [];
        $fileSeen = [];
        $objs = [];
        $start = 0;
        $modified = (int) ($this->storage['modified_ts'] ?? 0);
        while (true) {
            $resp = $this->doRequest('GET', self::LIST_API, [
                'dir' => $remote,
                'start' => (string) $start,
                'count' => (string) self::LIST_PAGE_SIZE,
            ]);
            $j = $resp['json'];
            if (!is_array($j)) {
                throw new \RuntimeException('invalid list response');
            }
            $files = is_array($j['files'] ?? null) ? $j['files'] : [];
            $dirs = is_array($j['directories'] ?? null) ? $j['directories'] : [];
            if (count($files) === 0 && count($dirs) === 0) {
                break;
            }
            if ($start === 0) {
                $dirSeen = [];
                $fileSeen = [];
                $objs = [];
            }
            foreach ($dirs as $rawDir) {
                if (!is_string($rawDir)) {
                    continue;
                }
                $rawDir = '/' . rtrim($rawDir, '/');
                if (isset($dirSeen[$rawDir])) {
                    continue;
                }
                $dirSeen[$rawDir] = true;
                $name = Path::base($rawDir);
                if ($name === '') {
                    continue;
                }
                $o = Obj::dir($name, $modified, $modified);
                $o->path = Path::join($dir, $name);
                $o->provider = 'cloudflare_imgbed';
                $objs[] = $o;
            }
            foreach ($files as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $fullName = (string) ($item['name'] ?? '');
                if ($fullName === '' || isset($fileSeen[$fullName])) {
                    continue;
                }
                $fileSeen[$fullName] = true;
                $o = $this->parseFile($item, $dir);
                if ($o !== null) {
                    $objs[] = $o;
                }
            }
            if (count($files) + count($dirs) < self::LIST_PAGE_SIZE) {
                break;
            }
            $start += self::LIST_PAGE_SIZE;
        }
        return $objs;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $o = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $o->path = '/';
            $o->provider = 'cloudflare_imgbed';
            return $o;
        }
        if (isset($this->virtualDir[$path])) {
            $v = $this->virtualDir[$path];
            $o = Obj::dir($v['name'], $v['modified'], $v['modified']);
            $o->path = $v['path'];
            $o->provider = 'cloudflare_imgbed';
            return $o;
        }
        $parent = Path::dir($path);
        $name = Path::base($path);
        foreach ($this->list($parent) as $o) {
            if ($o->name === $name) {
                return $o;
            }
        }
        throw new \RuntimeException('object not found');
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $encoded = Path::encodePath($this->remotePath($path));
        if ($this->publicUrlPrefix !== '') {
            $url = $this->publicUrlPrefix . $encoded;
        } else {
            $url = $this->address . '/file' . $encoded;
        }
        return ['kind' => 'redirect', 'url' => $url];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $internal = Path::join(Path::fixAndClean('/' . ltrim($parentDir, '/')), $name);
        $this->virtualDir[$internal] = [
            'path' => $internal,
            'name' => $name,
            'modified' => (int) ($this->storage['modified_ts'] ?? time()),
        ];
    }

    public function remove(string $path, bool $isDir): void
    {
        $internal = Path::fixAndClean('/' . ltrim($path, '/'));
        if (isset($this->virtualDir[$internal])) {
            unset($this->virtualDir[$internal]);
            return;
        }
        $remote = $this->remotePath($internal);
        $this->doRequest('POST', self::DELETE_API . Path::encodePath($remote), [
            'folder' => $isDir ? 'true' : 'false',
        ]);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $dstDir = Path::fixAndClean('/' . ltrim($dstDir, '/'));
        $size = (int) filesize($sourceFile);
        if ($size < self::HF_DIRECT_THRESHOLD) {
            $this->standardUpload($dstDir, $name, $sourceFile);
            return;
        }
        switch ($this->largeChannelType) {
            case 'huggingface':
                $this->hfDirectUpload($dstDir, $name, $sourceFile);
                break;
            case 'telegram':
            case 'cfr2':
            case 's3':
            case 'discord':
                $this->chunkedUpload($dstDir, $name, $sourceFile, $this->largeChannelType, $this->largeChannelName);
                break;
            default:
                $this->standardUpload($dstDir, $name, $sourceFile);
        }
        // Clear cached virtual directories up the path chain (upstream behaviour).
        $key = $dstDir;
        while (isset($this->virtualDir[$key])) {
            unset($this->virtualDir[$key]);
            if ($key === '/') {
                break;
            }
            $key = Path::dir($key);
        }
    }

    private function setPublicUrlPrefix(string $publicUrl): void
    {
        if ($publicUrl === '') {
            return;
        }
        $u = parse_url($publicUrl);
        if (is_array($u) && !empty($u['scheme']) && !empty($u['host'])) {
            $this->publicUrlPrefix = $u['scheme'] . '://' . $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
        }
    }

    private function standardUpload(string $dstDir, string $name, string $sourceFile): void
    {
        $size = (int) filesize($sourceFile);
        $channelName = $this->smallChannelName;
        if ($size >= self::HF_DIRECT_THRESHOLD) {
            $channelName = $this->largeChannelName;
        }
        if ($channelName === '') {
            throw new \RuntimeException('channel name not configured');
        }
        $url = $this->address . self::UPLOAD_API . '?' . http_build_query([
            'returnFormat' => 'default',
            'channelName' => $channelName,
            'uploadFolder' => $this->remotePath($dstDir),
            'autoRetry' => 'true',
        ], '', '&', PHP_QUERY_RFC3986);
        $mime = self::mimeType($sourceFile);
        $res = Http::request('POST', $url, [
            'file' => new \CURLFile($sourceFile, $mime, $name),
        ], [
            'Authorization' => 'Bearer ' . $this->token,
            'Accept' => 'application/json',
        ], ['form' => true, 'timeout' => 600]);
        if ($res['status'] !== 200) {
            throw new \RuntimeException('upload failed ' . $res['status'] . ': ' . $res['body']);
        }
        $decoded = $res['json'];
        if (!is_array($decoded)) {
            $decoded = json_decode($res['body'], true);
        }
        if (!is_array($decoded) || count($decoded) === 0 || !is_array($decoded[0] ?? null) || (string) ($decoded[0]['src'] ?? '') === '') {
            throw new \RuntimeException('no src returned');
        }
        $publicUrl = (string) ($decoded[0]['publicUrl'] ?? '');
        if ($publicUrl !== '') {
            $this->setPublicUrlPrefix($publicUrl);
        }
    }

    private function chunkedUpload(string $dstDir, string $name, string $sourceFile, string $channelType, string $channelName): void
    {
        if ($channelName === '') {
            throw new \RuntimeException('channel name not configured for chunked upload');
        }
        $size = (int) filesize($sourceFile);
        $mime = self::mimeType($sourceFile);
        $chunkSize = 5 * 1024 * 1024;
        $totalChunks = (int) ceil($size / $chunkSize);
        try {
            $initResp = $this->doRequest('POST', self::UPLOAD_API, [
                'initChunked' => 'true',
                'uploadChannel' => $channelType,
                'channelName' => $channelName,
            ], [
                'originalFileName' => $name,
                'originalFileType' => $mime,
                'totalChunks' => (string) $totalChunks,
            ], 'urlencoded');
            $initJson = $initResp['json'];
            $success = is_array($initJson) && !empty($initJson['success']);
            $uploadId = is_array($initJson) ? (string) ($initJson['uploadId'] ?? '') : '';
            if (!$success || $uploadId === '') {
                throw new \RuntimeException('initChunked returned no uploadId');
            }
        } catch (\Throwable $e) {
            throw new \RuntimeException('initChunked failed: ' . $e->getMessage());
        }
        $fh = fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        try {
            $chunkUrl = $this->address . self::UPLOAD_API . '?' . http_build_query([
                'chunked' => 'true',
                'uploadChannel' => $channelType,
                'channelName' => $channelName,
            ], '', '&', PHP_QUERY_RFC3986);
            for ($i = 0; $i < $totalChunks; $i++) {
                $offset = $i * $chunkSize;
                $sizeToRead = min($chunkSize, $size - $offset);
                fseek($fh, $offset);
                $data = '';
                while (strlen($data) < $sizeToRead) {
                    $part = fread($fh, $sizeToRead - strlen($data));
                    if ($part === false || $part === '') {
                        throw new \RuntimeException('failed to read upload chunk');
                    }
                    $data .= $part;
                }
                $tmp = tempnam(sys_get_temp_dir(), 'cfimg_');
                if ($tmp === false) {
                    throw new \RuntimeException('failed to create temp file');
                }
                file_put_contents($tmp, $data);
                $lastErr = null;
                $ok = false;
                for ($attempt = 0; $attempt < 3; $attempt++) {
                    try {
                        $res = Http::request('POST', $chunkUrl, [
                            'uploadId' => $uploadId,
                            'chunkIndex' => (string) $i,
                            'totalChunks' => (string) $totalChunks,
                            'originalFileName' => $name,
                            'originalFileType' => $mime,
                            'file' => new \CURLFile($tmp, $mime, $name),
                        ], [
                            'Authorization' => 'Bearer ' . $this->token,
                            'Accept' => 'application/json',
                        ], ['form' => true, 'timeout' => 300]);
                        if ($res['status'] !== 200) {
                            throw new \RuntimeException('chunk ' . $i . ' upload failed: ' . $res['status']);
                        }
                        $ok = true;
                        break;
                    } catch (\Throwable $e) {
                        $lastErr = $e;
                        sleep(1);
                    }
                }
                @unlink($tmp);
                if (!$ok) {
                    throw $lastErr ?? new \RuntimeException('chunk upload failed');
                }
            }
        } finally {
            fclose($fh);
        }
        try {
            $mergeResp = $this->doRequest('POST', self::UPLOAD_API, [
                'chunked' => 'true',
                'merge' => 'true',
                'uploadChannel' => $channelType,
                'channelName' => $channelName,
                'returnFormat' => 'default',
                'uploadFolder' => $this->remotePath($dstDir),
            ], [
                'uploadId' => $uploadId,
                'totalChunks' => (string) $totalChunks,
                'originalFileName' => $name,
                'originalFileType' => $mime,
            ], 'urlencoded');
            $mergeJson = $mergeResp['json'];
            if (!is_array($mergeJson) || count($mergeJson) === 0 || !is_array($mergeJson[0] ?? null) || (string) ($mergeJson[0]['src'] ?? '') === '') {
                throw new \RuntimeException('merge returned no src');
            }
            $publicUrl = (string) ($mergeJson[0]['publicUrl'] ?? '');
            if ($publicUrl !== '') {
                $this->setPublicUrlPrefix($publicUrl);
            }
        } catch (\Throwable $e) {
            throw new \RuntimeException('merge failed: ' . $e->getMessage());
        }
    }

    private function hfDirectUpload(string $dstDir, string $name, string $sourceFile): void
    {
        $channelName = $this->largeChannelName;
        if ($channelName === '') {
            throw new \RuntimeException('LargeChannelName not configured');
        }
        $size = (int) filesize($sourceFile);
        $mime = self::mimeType($sourceFile);
        $sha256 = (string) hash_file('sha256', $sourceFile);
        $sampleSize = min($size, self::FILE_SAMPLE_SIZE);
        $sample = '';
        if ($sampleSize > 0) {
            $fh = fopen($sourceFile, 'rb');
            if ($fh !== false) {
                $sample = (string) fread($fh, $sampleSize);
                fclose($fh);
            }
        }
        $reqBody = [
            'fileName' => $name,
            'fileType' => $mime,
            'fileSize' => $size,
            'sha256' => $sha256,
            'fileSample' => base64_encode($sample),
            'channelName' => $channelName,
            'uploadFolder' => $this->remotePath($dstDir),
        ];
        $resp = $this->doRequest('POST', self::HF_GET_URL_API, [], $reqBody, '', ['Content-Type' => 'application/json']);
        $getUrl = is_array($resp['json']) ? $resp['json'] : [];
        $fullId = (string) ($getUrl['fullId'] ?? '');
        $filePath = (string) ($getUrl['filePath'] ?? '');
        $respChannel = (string) ($getUrl['channelName'] ?? '');
        $needsLfs = !empty($getUrl['needsLfs']);
        $alreadyExists = !empty($getUrl['alreadyExists']);
        $oid = (string) ($getUrl['oid'] ?? '');
        if ($alreadyExists || !$needsLfs) {
            $this->hfCommit($fullId, $filePath, $oid, $size, $name, $mime, $respChannel);
            return;
        }
        $action = $getUrl['uploadAction'] ?? null;
        if (!is_array($action) || (string) ($action['href'] ?? '') === '') {
            throw new \RuntimeException('HF upload action is nil');
        }
        $href = (string) $action['href'];
        $uploadHeaders = [];
        if (isset($action['header']) && is_array($action['header'])) {
            foreach ($action['header'] as $k => $v) {
                $uploadHeaders[(string) $k] = (string) $v;
            }
        }
        if (array_key_exists('chunk_size', $uploadHeaders)) {
            $chunkSize = (int) $uploadHeaders['chunk_size'];
            if ($chunkSize <= 0) {
                $chunkSize = 20 * 1024 * 1024;
            }
            $partUrls = [];
            foreach ($uploadHeaders as $k => $v) {
                if ($k === 'chunk_size') {
                    continue;
                }
                if (preg_match('/^\d+$/', $k)) {
                    $partUrls[(int) $k] = $v;
                }
            }
            ksort($partUrls);
            $parts = [];
            $fh = fopen($sourceFile, 'rb');
            if ($fh === false) {
                throw new \RuntimeException('failed to open upload file');
            }
            try {
                foreach ($partUrls as $partNumber => $partUrl) {
                    $offset = ($partNumber - 1) * $chunkSize;
                    $sizeToRead = min($chunkSize, $size - $offset);
                    fseek($fh, $offset);
                    $data = '';
                    while (strlen($data) < $sizeToRead) {
                        $part = fread($fh, $sizeToRead - strlen($data));
                        if ($part === false || $part === '') {
                            throw new \RuntimeException('failed to read upload chunk');
                        }
                        $data .= $part;
                    }
                    $lastErr = null;
                    $ok = false;
                    $etag = '';
                    for ($attempt = 0; $attempt < 3; $attempt++) {
                        try {
                            $res = Http::request('PUT', $partUrl, $data, [
                                'Content-Length' => (string) strlen($data),
                            ], ['timeout' => 300]);
                            if ($res['status'] !== 200) {
                                throw new \RuntimeException('chunk ' . $partNumber . ' failed: ' . $res['status']);
                            }
                            $etag = (string) ($res['headers']['etag'] ?? '');
                            $ok = true;
                            break;
                        } catch (\Throwable $e) {
                            $lastErr = $e;
                            sleep(1);
                        }
                    }
                    if (!$ok) {
                        throw $lastErr ?? new \RuntimeException('part upload failed');
                    }
                    $parts[$partNumber - 1] = ['partNumber' => $partNumber, 'etag' => $etag];
                }
            } finally {
                fclose($fh);
            }
            ksort($parts);
            $mergeBody = json_encode(['oid' => $oid, 'parts' => array_values($parts)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $mergeHeaders = ['Content-Type' => 'application/vnd.git-lfs+json'];
            if ($this->token !== '') {
                $mergeHeaders['Authorization'] = 'Bearer ' . $this->token;
            }
            $res = Http::request('POST', $href, $mergeBody === false ? '{}' : $mergeBody, $mergeHeaders, ['timeout' => 120]);
            if ($res['status'] !== 200) {
                throw new \RuntimeException('merge chunks failed: ' . $res['body']);
            }
        } else {
            $res = Http::request('PUT', $href, null, $uploadHeaders, [
                'upload_file' => $sourceFile,
                'in_filesize' => $size,
                'timeout' => 0,
            ]);
            if ($res['status'] !== 200) {
                throw new \RuntimeException('direct upload failed');
            }
        }
        $this->hfCommit($fullId, $filePath, $oid, $size, $name, $mime, $respChannel);
    }

    private function hfCommit(string $fullId, string $filePath, string $oid, int $size, string $name, string $mime, string $channelName): void
    {
        $body = [
            'fullId' => $fullId,
            'filePath' => $filePath,
            'sha256' => $oid,
            'fileSize' => $size,
            'fileName' => $name,
            'fileType' => $mime,
            'channelName' => $channelName,
        ];
        try {
            $resp = $this->doRequest('POST', self::HF_COMMIT_API, [], $body, '', ['Content-Type' => 'application/json']);
        } catch (\Throwable $e) {
            throw new \RuntimeException('HF commit request failed: ' . $e->getMessage());
        }
        $j = is_array($resp['json']) ? $resp['json'] : [];
        if (empty($j['success'])) {
            throw new \RuntimeException('HF commit failed: success=false');
        }
        $publicUrl = (string) ($j['publicUrl'] ?? '');
        if ($publicUrl !== '') {
            $this->setPublicUrlPrefix($publicUrl);
        }
    }
}
