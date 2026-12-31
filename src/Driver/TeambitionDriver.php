<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\UploadCheckpoint;
use OpenList\Support\Util;

/**
 * Port of drivers/teambition (China / international Teambition).
 *
 * Cookie based API with collections (folders) and works (files), paginated
 * listing, download redirect resolution, mkdir/move/rename/fork/archive,
 * legacy multipart/chunk upload and default S3 (awos upload-token + SigV4)
 * upload flow.
 */
final class TeambitionDriver extends AbstractDriver
{
    private string $region = 'china';
    private string $cookie = '';
    private string $projectId = '';
    private string $rootId = '0';
    private string $orderBy = 'fileName';
    private string $orderDirection = 'Asc';
    private bool $useS3UploadMethod = true;
    /** @var array<string,Obj> */
    private array $pathCache = [];

    public static function info(): array
    {
        return self::metaInfo('Teambition');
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
        self::requireCurl();
        $region = trim((string) ($this->addition['region'] ?? 'china'));
        $this->region = $region === 'international' ? 'international' : 'china';
        $this->cookie = (string) ($this->addition['cookie'] ?? '');
        if ($this->cookie === '') {
            throw new \RuntimeException('cookie is required');
        }
        $this->projectId = trim((string) ($this->addition['project_id'] ?? ''));
        if ($this->projectId === '') {
            throw new \RuntimeException('project_id is required');
        }
        $rid = trim((string) ($this->addition['root_folder_id'] ?? ''));
        $this->rootId = $rid !== '' ? $rid : '0';
        $ob = trim((string) ($this->addition['order_by'] ?? ''));
        $this->orderBy = $ob !== '' ? $ob : 'fileName';
        $od = trim((string) ($this->addition['order_direction'] ?? ''));
        $this->orderDirection = $od !== '' ? $od : 'Asc';
        $this->useS3UploadMethod = self::toBool($this->addition['use_s3_upload_method'] ?? null, true);
        $this->request('/api/v2/roles', 'GET');
    }

    private function isInternational(): bool
    {
        return $this->region === 'international';
    }

    private function baseUrl(): string
    {
        return $this->isInternational() ? 'https://us.teambition.com' : 'https://www.teambition.com';
    }

    /**
     * @param array<string,string|int> $query
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
     */
    private function requestRaw(string $pathname, string $method, array $query = [], mixed $body = null): array
    {
        $url = $this->baseUrl() . $pathname;
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $headers = ['Cookie' => $this->cookie];
        $payload = null;
        if ($body !== null) {
            $payload = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers['Content-Type'] = 'application/json';
        }
        $res = Http::request($method, $url, $payload, $headers, ['timeout' => 120]);
        $json = $res['json'];
        if ($json === null && $res['body'] !== '') {
            $d = json_decode((string) $res['body'], true);
            if (is_array($d)) {
                $json = $d;
            }
        }
        if (is_array($json) && !empty($json['name']) && isset($json['message'])) {
            throw new \RuntimeException((string) $json['message']);
        }
        if ((int) $res['status'] >= 400) {
            $msg = is_array($json) ? (string) ($json['message'] ?? '') : '';
            if ($msg === '') {
                $msg = 'request failed, status: ' . $res['status'];
            }
            throw new \RuntimeException($msg);
        }
        return ['status' => (int) $res['status'], 'headers' => $res['headers'], 'body' => (string) $res['body'], 'json' => $json];
    }

    /**
     * @param array<string,string|int> $query
     * @return mixed decoded JSON array or raw body string
     */
    private function request(string $pathname, string $method, array $query = [], mixed $body = null): mixed
    {
        $res = $this->requestRaw($pathname, $method, $query, $body);
        return $res['json'] ?? $res['body'];
    }

    /** @return array<int,Obj> */
    private function getFiles(string $parentId): array
    {
        $files = [];
        $order = $this->orderBy . $this->orderDirection;
        $page = 1;
        $guard = 0;
        while ($guard++ < 10000) {
            $res = $this->requestRaw('/api/collections', 'GET', [
                '_parentId' => $parentId,
                '_projectId' => $this->projectId,
                'order' => $order,
                'count' => '50',
                'page' => (string) $page,
            ]);
            $collections = is_array($res['json']) ? $res['json'] : [];
            if (count($collections) === 0) {
                break;
            }
            $page++;
            foreach ($collections as $c) {
                if (!is_array($c)) {
                    continue;
                }
                $title = (string) ($c['title'] ?? '');
                if ($title === '') {
                    continue;
                }
                $obj = Obj::dir($title, Util::parseTime($c['updated'] ?? null));
                $obj->id = (string) ($c['_id'] ?? '');
                $obj->created = $obj->modified;
                $obj->provider = 'Teambition';
                $files[] = $obj;
            }
        }
        $page = 1;
        $guard = 0;
        while ($guard++ < 10000) {
            $res = $this->requestRaw('/api/works', 'GET', [
                '_parentId' => $parentId,
                '_projectId' => $this->projectId,
                'order' => $order,
                'count' => '50',
                'page' => (string) $page,
            ]);
            $works = is_array($res['json']) ? $res['json'] : [];
            if (count($works) === 0) {
                break;
            }
            $page++;
            foreach ($works as $w) {
                if (!is_array($w)) {
                    continue;
                }
                $obj = Obj::file((string) ($w['fileName'] ?? ''), (int) ($w['fileSize'] ?? 0), Util::parseTime($w['updated'] ?? null));
                $obj->id = (string) ($w['_id'] ?? '');
                $obj->created = $obj->modified;
                $obj->thumb = (string) ($w['thumbnail'] ?? '');
                $obj->url = (string) ($w['downloadUrl'] ?? '');
                $obj->provider = 'Teambition';
                $files[] = $obj;
            }
        }
        return $files;
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $id = $this->resolveId($dir);
        $out = [];
        foreach ($this->getFiles($id) as $obj) {
            $obj->path = Path::join($dir, $obj->name);
            $this->pathCache[$obj->path] = $obj;
            $out[] = $obj;
        }
        return $out;
    }

    private function resolveId(string $path): string
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return $this->rootId;
        }
        $curId = $this->rootId;
        $curPath = '';
        foreach (explode('/', trim($path, '/')) as $seg) {
            $curPath .= '/' . $seg;
            if (isset($this->pathCache[$curPath])) {
                $curId = $this->pathCache[$curPath]->id;
                continue;
            }
            $found = null;
            foreach ($this->getFiles($curId) as $obj) {
                if ($obj->name === $seg) {
                    $found = $obj;
                    break;
                }
            }
            if ($found === null) {
                throw new \RuntimeException('object not found');
            }
            $found->path = $curPath;
            $this->pathCache[$curPath] = $found;
            $curId = $found->id;
        }
        return $curId;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = $this->rootId;
            $obj->path = '/';
            $obj->provider = 'Teambition';
            return $obj;
        }
        if (isset($this->pathCache[$path])) {
            return $this->pathCache[$path];
        }
        $parent = Path::dir($path);
        $name = Path::base($path);
        $parentId = $this->resolveId($parent);
        foreach ($this->getFiles($parentId) as $obj) {
            if ($obj->name === $name) {
                $obj->path = $path;
                $this->pathCache[$path] = $obj;
                return $obj;
            }
        }
        throw new \RuntimeException('object not found');
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $url = $file->url;
        if ($url === '') {
            try {
                $url = $this->get($path)->url;
            } catch (\Throwable) {
            }
        }
        if ($url === '') {
            throw new \RuntimeException("can't convert obj to URL");
        }
        $res = Http::request('GET', $url, null, [], ['follow' => false, 'timeout' => 60]);
        $status = (int) $res['status'];
        $loc = (string) ($res['headers']['location'] ?? '');
        if ($status === 302 && $loc !== '') {
            $url = $loc;
        }
        return ['kind' => 'redirect', 'url' => $url];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $parentId = $this->resolveId($parentDir);
        $data = [
            'objectType' => 'collection',
            '_projectId' => $this->projectId,
            '_creatorId' => '',
            'created' => '',
            'updated' => '',
            'title' => $name,
            'color' => 'blue',
            'description' => '',
            'workCount' => 0,
            'collectionType' => '',
            'recentWorks' => [],
            '_parentId' => $parentId,
            'subCount' => null,
        ];
        $this->request('/api/collections', 'POST', [], $data);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $srcObj = $this->get($srcPath);
        $dstId = $this->resolveId($dstDir);
        $pre = $srcObj->isDir ? '/api/collections/' : '/api/works/';
        $this->request($pre . $srcObj->id . '/move', 'PUT', [], ['_parentId' => $dstId]);
        if ($newName !== '' && $newName !== $srcObj->name) {
            $this->renameInternal($srcObj, $newName);
        }
    }

    private function renameInternal(Obj $srcObj, string $newName): void
    {
        if ($srcObj->isDir) {
            $this->request('/api/collections/' . $srcObj->id, 'PUT', [], ['title' => $newName]);
        } else {
            $this->request('/api/works/' . $srcObj->id, 'PUT', [], ['fileName' => $newName]);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $this->renameInternal($this->get($path), $newName);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $srcObj = $this->get($srcPath);
        $dstId = $this->resolveId($dstDir);
        $pre = $srcObj->isDir ? '/api/collections/' : '/api/works/';
        $this->request($pre . $srcObj->id . '/fork', 'PUT', [], ['_parentId' => $dstId]);
        if ($newName !== '' && $newName !== $srcObj->name) {
            foreach ($this->getFiles($dstId) as $child) {
                if ($child->name === $srcObj->name) {
                    $this->renameInternal($child, $newName);
                    break;
                }
            }
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $obj = $this->get($path);
        $pre = $obj->isDir ? '/api/collections/' : '/api/works/';
        $this->request($pre . $obj->id . '/archive', 'POST');
    }

    private function mimeOf(string $file, string $name): string
    {
        if (function_exists('finfo_open')) {
            $fi = @finfo_open(FILEINFO_MIME_TYPE);
            if ($fi !== false) {
                $det = @finfo_file($fi, $file);
                finfo_close($fi);
                if (is_string($det) && $det !== '') {
                    return $det;
                }
            }
        }
        return 'application/octet-stream';
    }

    private static function getBetweenStr(string $str, string $start, string $end): string
    {
        $n = strpos($str, $start);
        if ($n === false) {
            return '';
        }
        $n += strlen($start);
        $str = substr($str, $n);
        $m = strpos($str, $end);
        if ($m === false) {
            return '';
        }
        return substr($str, 0, $m);
    }

    private function uploadToken(): string
    {
        if ($this->isInternational()) {
            $res = $this->requestRaw('/projects', 'GET');
            return self::getBetweenStr($res['body'], 'strikerAuth&quot;:&quot;', '&quot;,&quot;phoneForLogin');
        }
        $res = $this->requestRaw('/api/v2/users/me', 'GET');
        return (string) ($res['json']['strikerAuth'] ?? '');
    }

    private function normalizeFileUpload(mixed $raw): array
    {
        $r = is_array($raw) ? $raw : [];
        return [
            'fileKey' => (string) ($r['fileKey'] ?? ''),
            'fileName' => (string) ($r['fileName'] ?? ''),
            'fileType' => (string) ($r['fileType'] ?? ''),
            'fileSize' => (int) ($r['fileSize'] ?? 0),
            'fileCategory' => (string) ($r['fileCategory'] ?? ''),
            'imageWidth' => (int) ($r['imageWidth'] ?? 0),
            'imageHeight' => (int) ($r['imageHeight'] ?? 0),
            'involveMembers' => is_array($r['involveMembers'] ?? null) ? $r['involveMembers'] : [],
            'source' => (string) ($r['source'] ?? ''),
            'visible' => (string) ($r['visible'] ?? ''),
            '_parentId' => (string) ($r['_parentId'] ?? ''),
        ];
    }

    private function finishUpload(array $fileUpload, string $parentId): void
    {
        $fileUpload = $this->normalizeFileUpload($fileUpload);
        $fileUpload['involveMembers'] = [];
        $fileUpload['visible'] = 'members';
        $fileUpload['_parentId'] = $parentId;
        $this->request('/api/works', 'POST', [], [
            'works' => [$fileUpload],
            '_parentId' => $parentId,
        ]);
    }

    private function uploadLegacy(string $name, string $sourceFile, int $size, string $token): array
    {
        $prefix = $this->isInternational() ? 'us-tcs' : 'tcs';
        $mime = $this->mimeOf($sourceFile, $name);
        $lastModified = date('D M d Y H:i:s') . ' GMT+0800 (中国标准时间)';
        $body = [
            'name' => $name,
            'type' => $mime,
            'size' => (string) $size,
            'lastModifiedDate' => $lastModified,
            'file' => new \CURLFile($sourceFile, $mime, $name),
        ];
        $res = Http::request('POST', 'https://' . $prefix . '.teambition.net/upload', $body, [
            'Authorization' => $token,
        ], ['form' => true, 'timeout' => 0]);
        if ((int) $res['status'] >= 400) {
            throw new \RuntimeException('teambition upload failed, status: ' . $res['status'] . ': ' . mb_substr((string) $res['body'], 0, 300));
        }
        $json = is_array($res['json']) ? $res['json'] : json_decode((string) $res['body'], true);
        return $this->normalizeFileUpload($json);
    }

    private function chunkUpload(string $name, string $sourceFile, int $size, string $token, string $targetPath): array
    {
        $prefix = $this->isInternational() ? 'us-tcs' : 'tcs';
        $referer = $this->isInternational() ? 'https://us.teambition.com/' : 'https://www.teambition.com/';
        $contentHash = (string) md5_file($sourceFile);
        $checkpoint = UploadCheckpoint::forUpload('teambition', $this->storage, $targetPath, $size, $contentHash);
        $saved = $checkpoint->load();
        for ($outer = 1; $outer <= 2; $outer++) {
            $resumed = false;
            $chunk = [];
            $fileKey = '';
            $chunks = 0;
            $chunkSize = 0;
            $state = null;
            if ($outer === 1 && is_array($saved)) {
                $savedKey = trim((string) ($saved['file_key'] ?? ''));
                $savedChunks = (int) ($saved['chunks'] ?? 0);
                $savedChunkSize = (int) ($saved['chunk_size'] ?? 0);
                $init = is_array($saved['init'] ?? null) ? $saved['init'] : [];
                $valid = $savedKey !== ''
                    && $savedChunks > 0
                    && $savedChunkSize > 0
                    && (int) ($saved['file_size'] ?? -1) === $size
                    && !UploadCheckpoint::isSessionExpired($saved);
                if ($valid) {
                    $resumed = true;
                    $fileKey = $savedKey;
                    $chunks = $savedChunks;
                    $chunkSize = $savedChunkSize;
                    $chunk = $init;
                    $chunk['fileKey'] = $fileKey;
                    if (($chunk['fileName'] ?? '') === '') {
                        $chunk['fileName'] = $name;
                    }
                    if ((int) ($chunk['fileSize'] ?? 0) <= 0) {
                        $chunk['fileSize'] = $size;
                    }
                    $state = [
                        'file_key' => $fileKey,
                        'chunks' => $chunks,
                        'chunk_size' => $chunkSize,
                        'file_size' => $size,
                        'init' => $init,
                        'done_parts' => UploadCheckpoint::partsFromState($saved),
                    ];
                } else {
                    $checkpoint->delete();
                }
            }
            try {
                if (!$resumed) {
                    $res = $this->teambitionNet('POST', 'https://' . $prefix . '.teambition.net/upload/chunk', [
                        'Authorization' => $token,
                        'Content-Type' => 'application/json',
                    ], json_encode([
                        'fileName' => $name,
                        'fileSize' => $size,
                        'lastUpdated' => gmdate('Y-m-d\TH:i:s.000\Z'),
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                    $chunk = is_array($res['json']) ? $res['json'] : [];
                    $chunks = (int) ($chunk['chunks'] ?? 0);
                    $chunkSize = (int) ($chunk['chunkSize'] ?? 0);
                    $fileKey = (string) ($chunk['fileKey'] ?? '');
                    if ($chunks <= 0 || $fileKey === '') {
                        throw new \RuntimeException('failed to initialize chunk upload');
                    }
                    $state = [
                        'file_key' => $fileKey,
                        'chunks' => $chunks,
                        'chunk_size' => $chunkSize,
                        'file_size' => $size,
                        'init' => $this->normalizeFileUpload($chunk),
                        'done_parts' => [],
                    ];
                    $checkpoint->save($state);
                }
                $fh = @fopen($sourceFile, 'rb');
                if ($fh === false) {
                    throw new \RuntimeException('failed to open upload file');
                }
                try {
                    for ($i = 0; $i < $chunks; $i++) {
                        $cs = $chunkSize;
                        if ($i === $chunks - 1) {
                            $cs = $size - $i * $chunkSize;
                        }
                        if ($cs < 0) {
                            throw new \RuntimeException('invalid chunk size');
                        }
                        $offset = $i * $chunkSize;
                        if (fseek($fh, $offset) !== 0) {
                            throw new \RuntimeException('failed to seek upload file');
                        }
                        $data = $cs > 0 ? (string) fread($fh, $cs) : '';
                        if (strlen($data) !== max(0, $cs)) {
                            throw new \RuntimeException('failed to read upload chunk');
                        }
                        if (is_array($state) && UploadCheckpoint::isPartDone($state, $i + 1)) {
                            continue;
                        }
                        $u = 'https://' . $prefix . '.teambition.net/upload/chunk/' . rawurlencode($fileKey)
                            . '?chunk=' . ($i + 1) . '&chunks=' . $chunks;
                        $r = $this->teambitionNet('POST', $u, [
                            'Authorization' => $token,
                            'Content-Type' => 'application/octet-stream',
                            'Referer' => $referer,
                        ], $data);
                        if ((int) $r['status'] >= 400) {
                            throw new \RuntimeException('teambition chunk upload failed, status: ' . $r['status']);
                        }
                        if (is_array($state)) {
                            $state = UploadCheckpoint::markPartDone($state, $i + 1);
                            $checkpoint->save($state);
                        }
                    }
                } finally {
                    fclose($fh);
                }
                $merge = $this->teambitionNet('POST', 'https://' . $prefix . '.teambition.net/upload/chunk/' . rawurlencode($fileKey), [
                    'Authorization' => $token,
                ], '');
                if ((int) $merge['status'] >= 400) {
                    throw new \RuntimeException('teambition chunk merge failed, status: ' . $merge['status']);
                }
                $merged = is_array($merge['json']) ? $merge['json'] : [];
                $upload = array_merge($chunk, $merged);
                $checkpoint->delete();
                return $this->normalizeFileUpload($upload);
            } catch (\Throwable $e) {
                if ($resumed && $outer === 1) {
                    $checkpoint->delete();
                    $saved = null;
                    continue;
                }
                throw $e;
            }
        }
        throw new \RuntimeException('teambition chunk upload failed');
    }

    /** @return array{status:int,headers:array<string,string>,body:string,json:mixed} */
    private function teambitionNet(string $method, string $url, array $headers, ?string $body, bool $rawStream = false): array
    {
        $res = Http::request($method, $url, $body, $headers, ['timeout' => 0]);
        $json = $res['json'];
        if ($json === null && $res['body'] !== '') {
            $d = json_decode((string) $res['body'], true);
            if (is_array($d)) {
                $json = $d;
            }
        }
        return ['status' => (int) $res['status'], 'headers' => $res['headers'], 'body' => (string) $res['body'], 'json' => $json];
    }

    private function newUpload(string $dstDirId, string $name, string $sourceFile, int $size, int $mtime): void
    {
        $mime = $this->mimeOf($sourceFile, $name);
        $res = $this->requestRaw('/api/awos/upload-token', 'POST', [], [
            'category' => 'work',
            'fileName' => $name,
            'fileSize' => $size,
            'fileType' => $mime,
            'payload' => [
                'involveMembers' => [],
                'visible' => 'members',
            ],
            'scope' => 'project:' . $this->projectId,
        ]);
        $token = is_array($res['json']) ? $res['json'] : [];
        $sdk = is_array($token['sdk'] ?? null) ? $token['sdk'] : [];
        $cred = is_array($sdk['credentials'] ?? null) ? $sdk['credentials'] : [];
        $upload = is_array($token['upload'] ?? null) ? $token['upload'] : [];
        $endpoint = rtrim((string) ($sdk['endpoint'] ?? ''), '/');
        $bucket = (string) ($upload['Bucket'] ?? ($upload['bucket'] ?? ''));
        $key = (string) ($upload['Key'] ?? ($upload['key'] ?? ''));
        $region = (string) ($sdk['region'] ?? '');
        if ($region === '') {
            $region = 'us-east-1';
        }
        $pathStyle = (bool) ($sdk['s3ForcePathStyle'] ?? false);
        if ($endpoint === '' || $bucket === '' || $key === '') {
            throw new \RuntimeException('invalid upload token response');
        }
        $this->s3PutObject($endpoint, $bucket, $key, $pathStyle, $region, (string) ($cred['accessKeyId'] ?? ''), (string) ($cred['secretAccessKey'] ?? ''), (string) ($cred['sessionToken'] ?? ''), $sourceFile, $mime, (string) ($upload['ContentDisposition'] ?? ''), (string) ($upload['ContentType'] ?? $mime));
        $this->request('/api/works', 'POST', [], [
            'fileTokens' => [(string) ($token['token'] ?? '')],
            'involveMembers' => [],
            'visible' => 'members',
            'works' => [],
            '_parentId' => $dstDirId,
        ]);
    }

    private static function uriEncodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    private function s3PutObject(string $endpoint, string $bucket, string $key, bool $pathStyle, string $region, string $accessKey, string $secretKey, string $sessionToken, string $sourceFile, string $mime, string $contentDisposition, string $contentType): void
    {
        $u = parse_url($endpoint);
        if (!is_array($u) || empty($u['host'])) {
            throw new \RuntimeException('invalid s3 endpoint');
        }
        $scheme = (string) ($u['scheme'] ?? 'https');
        $host = (string) $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
        $basePath = rtrim((string) ($u['path'] ?? ''), '/');
        $encodedKey = self::uriEncodePath($key);
        if ($pathStyle) {
            $urlHost = $host;
            $uriPath = $basePath . '/' . rawurlencode($bucket) . '/' . $encodedKey;
        } else {
            $urlHost = $bucket . '.' . $host;
            $uriPath = $basePath . '/' . $encodedKey;
        }
        if ($uriPath === '' || $uriPath[0] !== '/') {
            $uriPath = '/' . $uriPath;
        }
        $url = $scheme . '://' . $urlHost . $uriPath;

        $payloadHash = (string) hash_file('sha256', $sourceFile);
        $amzDate = gmdate('Ymd\THis\Z');
        $date = substr($amzDate, 0, 8);
        $headersForSign = [
            'host' => $urlHost,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
        ];
        if ($contentType !== '') {
            $headersForSign['content-type'] = $contentType;
        }
        if ($contentDisposition !== '') {
            $headersForSign['content-disposition'] = $contentDisposition;
        }
        if ($sessionToken !== '') {
            $headersForSign['x-amz-security-token'] = $sessionToken;
        }
        ksort($headersForSign);
        $canonicalHeaders = '';
        foreach ($headersForSign as $k => $v) {
            $canonicalHeaders .= $k . ':' . trim((string) preg_replace('/\s+/', ' ', $v)) . "\n";
        }
        $signedHeaders = implode(';', array_keys($headersForSign));
        $canonicalRequest = "PUT\n" . $uriPath . "\n\n" . $canonicalHeaders . "\n" . $signedHeaders . "\n" . $payloadHash;
        $scope = $date . '/' . $region . '/s3/aws4_request';
        $stringToSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonicalRequest);
        $kDate = hash_hmac('sha256', $date, 'AWS4' . $secretKey, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);
        $authorization = 'AWS4-HMAC-SHA256 Credential=' . $accessKey . '/' . $scope
            . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature;

        $headers = [
            'Authorization' => $authorization,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $amzDate,
            'Expect' => '100-continue',
        ];
        if ($contentType !== '') {
            $headers['Content-Type'] = $contentType;
        }
        if ($contentDisposition !== '') {
            $headers['Content-Disposition'] = $contentDisposition;
        }
        if ($sessionToken !== '') {
            $headers['x-amz-security-token'] = $sessionToken;
        }
        $res = Http::request('PUT', $url, null, $headers, [
            'upload_file' => $sourceFile,
            'in_filesize' => (int) filesize($sourceFile),
            'timeout' => 0,
        ]);
        if ((int) $res['status'] < 200 || (int) $res['status'] >= 300) {
            throw new \RuntimeException('s3 upload failed, status: ' . $res['status'] . ': ' . mb_substr((string) $res['body'], 0, 300));
        }
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $dstId = $this->resolveId($dstDir);
        $size = (int) filesize($sourceFile);
        if ($this->useS3UploadMethod) {
            $this->newUpload($dstId, $name, $sourceFile, $size, $mtime);
            return;
        }
        $token = $this->uploadToken();
        if ($token === '') {
            throw new \RuntimeException('failed to get upload token');
        }
        if ($size <= 20971520) {
            $newFile = $this->uploadLegacy($name, $sourceFile, $size, $token);
        } else {
            $newFile = $this->chunkUpload(
                $name,
                $sourceFile,
                $size,
                $token,
                Path::fixAndClean(Path::join($dstDir, $name))
            );
        }
        $newFile['fileName'] = $newFile['fileName'] !== '' ? $newFile['fileName'] : $name;
        $newFile['fileSize'] = $newFile['fileSize'] ?: $size;
        $newFile['fileType'] = $newFile['fileType'] !== '' ? $newFile['fileType'] : $this->mimeOf($sourceFile, $name);
        $this->finishUpload($newFile, $dstId);
    }

    public function details(): ?array
    {
        return null;
    }
}
