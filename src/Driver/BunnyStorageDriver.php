<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/bunny_storage (Bunny Storage zone HTTP API + CDN links).
 *
 * Supports directory listing with placeholder filtering, direct storage API
 * links (AccessKey header), CDN links with SHA256/HMAC-SHA256 URL token
 * signing, placeholder-based mkdir, streaming upload, delete and lookup.
 */
final class BunnyStorageDriver extends AbstractDriver
{
    private const DEFAULT_ENDPOINT = 'storage.bunnycdn.com';
    private const DEFAULT_PLACEHOLDER = '.openlist';

    private string $zone = '';
    private string $accessKey = '';
    /** @var array{scheme:string,host:string,port:?int,path:string} */
    private array $endpoint = ['scheme' => 'https', 'host' => '', 'port' => null, 'path' => ''];
    /** @var array{scheme:string,host:string,port:?int,path:string}|null */
    private ?array $cdnBase = null;
    private string $cdnTokenKey = '';
    private string $cdnTokenMethod = 'sha256';
    private bool $cdnTokenIncludeIp = false;
    private int $signUrlExpire = 4;
    private string $placeholder = '.openlist';
    private string $rootFolder = '/';
    private string $mountPath = '';

    public static function info(): array
    {
        return self::metaInfo('Bunny Storage');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $this->zone = trim((string) ($this->addition['storage_zone_name'] ?? ''));
        if ($this->zone === '') {
            throw new \RuntimeException('storage_zone_name is required');
        }
        $this->accessKey = (string) ($this->addition['access_key'] ?? '');
        if ($this->accessKey === '') {
            throw new \RuntimeException('access_key is required');
        }
        $endpoint = trim((string) ($this->addition['endpoint'] ?? ''));
        if ($endpoint === '') {
            $endpoint = self::DEFAULT_ENDPOINT;
        }
        $this->endpoint = $this->normalizeBaseUrl($endpoint, self::DEFAULT_ENDPOINT);
        $cdn = trim((string) ($this->addition['cdn_base_url'] ?? ''));
        if ($cdn !== '') {
            $this->cdnBase = $this->normalizeBaseUrl($cdn, '');
        } else {
            $this->cdnBase = null;
        }
        $this->cdnTokenKey = trim((string) ($this->addition['cdn_token_key'] ?? ''));
        $method = trim((string) ($this->addition['cdn_token_method'] ?? ''));
        $this->cdnTokenMethod = $method !== '' ? $method : 'sha256';
        $this->cdnTokenIncludeIp = self::toBool($this->addition['cdn_token_include_ip'] ?? null, false);
        $expire = (int) ($this->addition['sign_url_expire'] ?? 4);
        if ($expire <= 0) {
            $expire = 4;
        }
        $this->signUrlExpire = $expire;
        $placeholder = (string) ($this->addition['placeholder'] ?? '');
        $this->placeholder = $placeholder !== '' ? $placeholder : self::DEFAULT_PLACEHOLDER;
        $root = trim((string) ($this->addition['root_folder_path'] ?? ''));
        $this->rootFolder = $root === '' ? '/' : Path::fixAndClean($root);
        $this->mountPath = (string) ($storage['mount_path'] ?? '');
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

    /** @return array{scheme:string,host:string,port:?int,path:string} */
    private function normalizeBaseUrl(string $raw, string $fallback): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            $raw = $fallback;
        }
        if ($raw === '') {
            throw new \RuntimeException('empty url');
        }
        if (!str_contains($raw, '://')) {
            $raw = 'https://' . $raw;
        }
        $parts = parse_url($raw);
        if (!is_array($parts) || empty($parts['host'])) {
            throw new \RuntimeException('invalid url: ' . $raw);
        }
        $path = rtrim((string) ($parts['path'] ?? ''), '/');
        if ($path === '/') {
            $path = '';
        }
        return [
            'scheme' => strtolower((string) ($parts['scheme'] ?? 'https')),
            'host' => (string) $parts['host'],
            'port' => isset($parts['port']) ? (int) $parts['port'] : null,
            'path' => $path,
        ];
    }

    /** @param array{scheme:string,host:string,port:?int,path:string} $base */
    private static function buildUrl(array $base, string $path): string
    {
        $authority = $base['host'] . ($base['port'] !== null ? ':' . $base['port'] : '');
        $segments = explode('/', $path);
        $encoded = implode('/', array_map('rawurlencode', $segments));
        if ($encoded === '' || $encoded[0] !== '/') {
            $encoded = '/' . $encoded;
        }
        return $base['scheme'] . '://' . $authority . $encoded;
    }

    private static function cleanObjectPath(string $path): string
    {
        if ($path === '') {
            return '/';
        }
        return Path::fixAndClean('/' . ltrim($path, '/'));
    }

    private function remotePath(string $internal): string
    {
        $internal = self::cleanObjectPath($internal);
        if ($this->rootFolder === '/') {
            return $internal;
        }
        return $internal === '/' ? $this->rootFolder : Path::join($this->rootFolder, $internal);
    }

    private function storageUrl(string $remotePath, bool $dir): string
    {
        $clean = self::cleanObjectPath($remotePath);
        $zone = trim($this->zone, '/');
        $path = $this->endpoint['path'];
        if ($clean === '/') {
            $path .= '/' . $zone . '/';
        } else {
            $path .= '/' . $zone . '/' . ltrim($clean, '/');
            if ($dir && !str_ends_with($path, '/')) {
                $path .= '/';
            }
        }
        return self::buildUrl($this->endpoint, $path);
    }

    private function trimCdnBasePath(string $path): string
    {
        $path = self::cleanObjectPath($path);
        if ($path === '/') {
            return '';
        }
        $mount = self::cleanObjectPath($this->mountPath);
        if ($mount !== '/') {
            if ($path === $mount) {
                $path = '/';
            } elseif (str_starts_with($path, $mount . '/')) {
                $path = self::cleanObjectPath(substr($path, strlen($mount)));
            }
        }
        if ($path === '/') {
            return '';
        }
        return rtrim($path, '/');
    }

    private function cdnUrl(string $remotePath): string
    {
        if ($this->cdnBase === null) {
            throw new \RuntimeException('cdn base url is not configured');
        }
        $clean = self::cleanObjectPath($remotePath);
        $basePath = $this->trimCdnBasePath($this->cdnBase['path']);
        if ($clean === '/') {
            $path = $basePath === '' ? '/' : $basePath . '/';
        } else {
            $path = $basePath . '/' . ltrim($clean, '/');
        }
        return self::buildUrl($this->cdnBase, $path);
    }

    /** @return array{0:string,1:int} */
    private function signCdnUrl(string $rawUrl, string $clientIp): array
    {
        $expire = $this->signUrlExpire > 0 ? $this->signUrlExpire * 3600 : 4 * 3600;
        $expires = time() + $expire;
        $parts = parse_url($rawUrl);
        if (!is_array($parts)) {
            throw new \RuntimeException('invalid cdn url');
        }
        $query = [];
        $rawQuery = (string) ($parts['query'] ?? '');
        if ($rawQuery !== '') {
            foreach (explode('&', $rawQuery) as $pair) {
                if ($pair === '') {
                    continue;
                }
                $pos = strpos($pair, '=');
                $k = rawurldecode($pos === false ? $pair : substr($pair, 0, $pos));
                $v = rawurldecode($pos === false ? '' : substr($pair, $pos + 1));
                if (array_key_exists($k, $query)) {
                    throw new \RuntimeException('duplicate query parameter "' . $k . '" is not supported');
                }
                $query[$k] = $v;
            }
        }
        $keys = array_keys($query);
        sort($keys, SORT_STRING);
        $dataParts = [];
        foreach ($keys as $k) {
            if ($k === 'token' || $k === 'expires') {
                continue;
            }
            $dataParts[] = $k . '=' . $query[$k];
        }
        $parameterData = implode('&', $dataParts);
        $signaturePath = rawurldecode((string) ($parts['path'] ?? '/'));
        if (!$this->cdnTokenIncludeIp) {
            $clientIp = '';
        }
        $token = $this->signCdnToken($signaturePath, (string) $expires, $parameterData, $clientIp);
        $query['token'] = $token;
        $query['expires'] = (string) $expires;
        ksort($query, SORT_STRING);
        $scheme = (string) ($parts['scheme'] ?? 'https');
        $host = (string) ($parts['host'] ?? '');
        if (!empty($parts['port'])) {
            $host .= ':' . $parts['port'];
        }
        $url = $scheme . '://' . $host . (string) ($parts['path'] ?? '/');
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        return [$url, $expire];
    }

    private function signCdnToken(string $signaturePath, string $expires, string $parameterData, string $clientIp): string
    {
        $method = strtolower(trim($this->cdnTokenMethod));
        if ($method === 'hmac_sha256') {
            $message = $signaturePath . $expires . $parameterData . $clientIp;
            $raw = hash_hmac('sha256', $message, $this->cdnTokenKey, true);
            return 'HS256-' . rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        }
        $hashable = $this->cdnTokenKey . $signaturePath . $expires . $parameterData . $clientIp;
        $raw = hash('sha256', $hashable, true);
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /** @param array<string,string> $headers */
    private function request(string $method, string $url, mixed $body = null, array $headers = [], array $options = []): array
    {
        $hdrs = array_merge(['AccessKey' => $this->accessKey], $headers);
        $options = array_merge(['timeout' => 300], $options);
        $res = Http::request($method, $url, $body, $hdrs, $options);
        $this->handleResponseError($res);
        return $res;
    }

    /** @param array{status:int,body:string,headers:array<string,string>} $res */
    private function handleResponseError(array $res): void
    {
        $status = (int) $res['status'];
        if ($status >= 200 && $status < 300) {
            return;
        }
        $message = trim($res['body']);
        $decoded = json_decode($res['body'], true);
        if (is_array($decoded)) {
            $first = $decoded[0] ?? $decoded;
            if (is_array($first) && trim((string) ($first['Message'] ?? '')) !== '') {
                $message = trim((string) $first['Message']);
            }
        }
        if ($status === 401 || $status === 403) {
            throw new \RuntimeException('permission denied: bunny storage request failed: ' . $message);
        }
        if ($status === 404) {
            throw new \RuntimeException('object not found: bunny storage request failed: ' . $message);
        }
        throw new \RuntimeException('bunny storage request failed: ' . $status . ': ' . $message);
    }

    private function parseTime(string $value, int $fallback): int
    {
        $value = trim($value);
        if ($value === '' || str_starts_with($value, '0001-01-01')) {
            return $fallback;
        }
        $normalized = preg_replace('/(\.\d{6})\d+/', '$1', $value);
        $normalized = (string) $normalized;
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?$/', $normalized)) {
            $normalized .= ' UTC';
        }
        $ts = strtotime($normalized);
        if ($ts !== false) {
            return $ts;
        }
        $ts = Util::parseTime($value);
        return $ts > 0 ? $ts : $fallback;
    }

    public function list(string $dir): array
    {
        $dir = self::cleanObjectPath($dir);
        $remote = $this->remotePath($dir);
        $res = $this->request('GET', $this->storageUrl($remote, true), null, [
            'Accept' => 'application/json',
        ]);
        $items = json_decode($res['body'], true);
        if (!is_array($items)) {
            $items = [];
        }
        $defaultModified = (int) ($this->storage['modified_ts'] ?? 0);
        $out = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = (string) ($item['ObjectName'] ?? '');
            if ($name === '') {
                continue;
            }
            $isDir = !empty($item['IsDirectory']);
            if (!$isDir && $name === $this->placeholder) {
                continue;
            }
            $o = $isDir
                ? Obj::dir($name, $this->parseTime((string) ($item['LastChanged'] ?? ''), $defaultModified), $this->parseTime((string) ($item['DateCreated'] ?? ''), 0))
                : Obj::file($name, (int) ($item['Length'] ?? 0), $this->parseTime((string) ($item['LastChanged'] ?? ''), $defaultModified), $this->parseTime((string) ($item['DateCreated'] ?? ''), 0));
            $o->id = (string) ($item['Guid'] ?? '');
            $o->path = Path::join($dir, $name);
            $o->provider = 'Bunny Storage';
            $out[] = $o;
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = self::cleanObjectPath($path);
        if ($path === '/') {
            $o = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $o->path = '/';
            $o->provider = 'Bunny Storage';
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
        if ($file->isDir) {
            throw new \RuntimeException('not a file');
        }
        $remote = $this->remotePath($path);
        if ($this->cdnBase !== null) {
            $url = $this->cdnUrl($remote);
            if ($this->cdnTokenKey !== '') {
                [$url] = $this->signCdnUrl($url, (string) ($args['ip'] ?? ''));
            }
            return [
                'kind' => 'remote',
                'url' => $url,
                'headers' => [],
                'contentLength' => $file->size,
            ];
        }
        return [
            'kind' => 'remote',
            'url' => $this->storageUrl($remote, false),
            'headers' => ['AccessKey' => $this->accessKey],
            'contentLength' => $file->size,
        ];
    }

    private function putData(string $remotePath, string $contentType, int $size, ?string $sourceFile = null, string $data = ''): void
    {
        if ($contentType === '') {
            $contentType = 'application/octet-stream';
        }
        $url = $this->storageUrl($remotePath, false);
        $headers = [
            'Content-Type' => $contentType,
            'Content-Length' => (string) $size,
        ];
        if ($sourceFile !== null) {
            $res = $this->request('PUT', $url, null, $headers, [
                'upload_file' => $sourceFile,
                'in_filesize' => $size,
                'timeout' => 0,
            ]);
        } else {
            $res = $this->request('PUT', $url, $data, $headers, ['timeout' => 120]);
        }
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $dirPath = Path::join(self::cleanObjectPath($parentDir), $name);
        $placeholderPath = Path::join($dirPath, $this->placeholder);
        $this->putData($this->remotePath($placeholderPath), 'application/octet-stream', 0, null, '');
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $internal = Path::join(self::cleanObjectPath($dstDir), $name);
        $size = (int) filesize($sourceFile);
        $mime = 'application/octet-stream';
        if (class_exists(\finfo::class)) {
            $fi = new \finfo(FILEINFO_MIME_TYPE);
            $m = $fi->file($sourceFile);
            if (is_string($m) && $m !== '') {
                $mime = $m;
            }
        }
        $this->putData($this->remotePath($internal), $mime, $size, $sourceFile);
    }

    public function remove(string $path, bool $isDir): void
    {
        $internal = self::cleanObjectPath($path);
        $this->request('DELETE', $this->storageUrl($this->remotePath($internal), $isDir));
    }

    public function details(): ?array
    {
        return null;
    }
}
