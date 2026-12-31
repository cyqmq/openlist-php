<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/google_photo (Google Photos Library API v1).
 *
 * Read-only media/album browsing (virtual root with all/albums/share_albums),
 * OAuth refresh-token renewal, media download links (image =d / video =dv)
 * and resumable upload + batchCreate support.
 */
final class GooglePhotoDriver extends AbstractDriver
{
    private const API = 'https://photoslibrary.googleapis.com/v1';
    private const FETCH_ALL = 'all';
    private const FETCH_ALBUMS = 'albums';
    private const FETCH_ROOT = 'root';
    private const FETCH_SHARE_ALBUMS = 'share_albums';

    private string $rootId = 'root';
    private string $refreshToken = '';
    private string $clientId = '202264815644.apps.googleusercontent.com';
    private string $clientSecret = 'X4Z3ca8xfWDb1Voo-F9a7ZxJ';
    private string $accessToken = '';
    private bool $showArchive = false;
    /** @var array<string,Obj> */
    private array $pathCache = [];

    public static function info(): array
    {
        return self::metaInfo('GooglePhoto');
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
        $root = trim((string) ($this->addition['root_folder_id'] ?? ''));
        $this->rootId = ($root === '' || $root === '0') ? 'root' : $root;
        $this->refreshToken = trim((string) ($this->addition['refresh_token'] ?? ''));
        $cid = trim((string) ($this->addition['client_id'] ?? ''));
        $this->clientId = $cid !== '' ? $cid : '202264815644.apps.googleusercontent.com';
        $sec = trim((string) ($this->addition['client_secret'] ?? ''));
        $this->clientSecret = $sec !== '' ? $sec : 'X4Z3ca8xfWDb1Voo-F9a7ZxJ';
        $this->showArchive = self::toBool($this->addition['show_archive'] ?? null, false);
        if ($this->refreshToken === '') {
            throw new \RuntimeException('refresh_token is required');
        }
        $this->refreshToken();
    }

    private function refreshToken(): void
    {
        $form = http_build_query([
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'refresh_token' => $this->refreshToken,
            'grant_type' => 'refresh_token',
        ], '', '&', PHP_QUERY_RFC3986);
        $res = Http::request('POST', 'https://www.googleapis.com/oauth2/v4/token', $form, [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Accept' => 'application/json',
        ]);
        $json = is_array($res['json']) ? $res['json'] : [];
        if (!empty($json['error'])) {
            throw new \RuntimeException((string) $json['error']);
        }
        $access = trim((string) ($json['access_token'] ?? ''));
        if ($access === '') {
            throw new \RuntimeException('empty access token: ' . $res['body']);
        }
        $this->accessToken = $access;
        $rotated = trim((string) ($json['refresh_token'] ?? ''));
        if ($rotated !== '' && $rotated !== $this->refreshToken) {
            $this->refreshToken = $rotated;
            $this->persistAddition(['refresh_token' => $rotated]);
        }
    }

    /**
     * @param mixed $body array => JSON, string => raw, null => none
     * @param array<string,string> $headers
     * @param array<string,string> $query
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
     */
    private function requestRaw(string $url, string $method, mixed $body = null, array $headers = [], array $query = [], bool $retry = false, bool $noRedirect = false): array
    {
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $h = [
            'Authorization' => 'Bearer ' . $this->accessToken,
            'Accept-Encoding' => 'gzip',
        ];
        foreach ($headers as $k => $v) {
            $h[$k] = $v;
        }
        $payload = null;
        if (is_array($body)) {
            $payload = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!isset($h['Content-Type'])) {
                $h['Content-Type'] = 'application/json';
            }
        } elseif (is_string($body)) {
            $payload = $body;
        }
        $res = Http::request($method, $url, $payload, $h, ['timeout' => 120, 'follow' => !$noRedirect]);
        $json = is_array($res['json']) ? $res['json'] : null;
        if ($json === null && $res['body'] !== '') {
            $decoded = json_decode((string) $res['body'], true);
            if (is_array($decoded)) {
                $json = $decoded;
            }
        }
        $err = is_array($json['error'] ?? null) ? $json['error'] : null;
        $code = $err !== null ? (int) ($err['code'] ?? 0) : 0;
        if ($err !== null && $code !== 0) {
            if ($code === 401 && !$retry) {
                $this->refreshToken();
                return $this->requestRaw($url, $method, $body, $headers, [], true, $noRedirect);
            }
            $msg = (string) ($err['message'] ?? 'google photo error');
            $errors = $err['errors'] ?? [];
            throw new \RuntimeException($msg . ': ' . json_encode($errors, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        if ((int) $res['status'] >= 400) {
            throw new \RuntimeException('google photo request failed, status: ' . $res['status'] . ': ' . mb_substr((string) $res['body'], 0, 300));
        }
        return ['status' => (int) $res['status'], 'headers' => $res['headers'], 'body' => (string) $res['body'], 'json' => $json];
    }

    /** @param array<string,string> $headers */
    private function request(string $url, string $method, mixed $body = null, array $headers = [], array $query = [], bool $retry = false): array
    {
        return $this->requestRaw($url, $method, $body, $headers, $query, $retry, false);
    }

    /** @return array<string,mixed> */
    private function fetchItems(string $url, array $query, string $method): array
    {
        $items = [];
        $guard = 0;
        while (array_key_exists('pageToken', $query) && $query['pageToken'] !== '') {
            if ($guard++ > 10000) {
                break;
            }
            if ($query['pageToken'] === 'first') {
                $query['pageToken'] = '';
            }
            $res = $this->request($url, $method, null, [], $query);
            $resp = is_array($res['json']) ? $res['json'] : [];
            foreach (['mediaItems', 'albums', 'sharedAlbums'] as $key) {
                foreach ((array) ($resp[$key] ?? []) as $it) {
                    if (is_array($it)) {
                        $items[] = $it;
                    }
                }
            }
            $query['pageToken'] = (string) ($resp['nextPageToken'] ?? '');
        }
        return $items;
    }

    /** @return array<int,array<string,mixed>> */
    private function getFiles(string $id): array
    {
        switch ($id) {
            case self::FETCH_ALL:
                return $this->fetchItems(self::API . '/mediaItems', [
                    'fields' => 'mediaItems(id,baseUrl,mimeType,mediaMetadata,filename),nextPageToken',
                    'pageSize' => '100',
                    'pageToken' => 'first',
                ], 'GET');
            case self::FETCH_ALBUMS:
                return $this->fetchItems(self::API . '/albums', [
                    'fields' => 'albums(id,title,coverPhotoBaseUrl),nextPageToken',
                    'pageSize' => '50',
                    'pageToken' => 'first',
                ], 'GET');
            case self::FETCH_SHARE_ALBUMS:
                return $this->fetchItems(self::API . '/sharedAlbums', [
                    'fields' => 'sharedAlbums(id,title,coverPhotoBaseUrl),nextPageToken',
                    'pageSize' => '50',
                    'pageToken' => 'first',
                ], 'GET');
            case self::FETCH_ROOT:
                return [
                    ['id' => self::FETCH_ALL, 'title' => self::FETCH_ALL],
                    ['id' => self::FETCH_ALBUMS, 'title' => self::FETCH_ALBUMS],
                    ['id' => self::FETCH_SHARE_ALBUMS, 'title' => self::FETCH_SHARE_ALBUMS],
                ];
            default:
                return $this->fetchItems(self::API . '/mediaItems:search', [
                    'fields' => 'mediaItems(id,baseUrl,mimeType,mediaMetadata,filename),nextPageToken',
                    'pageSize' => '100',
                    'albumId' => $id,
                    'pageToken' => 'first',
                ], 'POST');
        }
    }

    /** @param array<string,mixed> $m */
    private function toObj(array $m, string $internalPath = ''): Obj
    {
        $meta = $m['mediaMetadata'] ?? null;
        $obj = new Obj();
        if (is_array($meta) && $meta !== []) {
            $obj->id = (string) ($m['id'] ?? '');
            $obj->name = (string) ($m['filename'] ?? ($internalPath !== '' ? Path::base($internalPath) : ''));
            $obj->size = 0;
            $obj->isDir = false;
            $obj->modified = Util::parseTime($meta['creationTime'] ?? null);
            $obj->created = $obj->modified;
            $base = (string) ($m['baseUrl'] ?? '');
            $obj->thumb = $base !== '' ? $base . '=w100-h100-c' : '';
        } else {
            $obj->id = (string) ($m['id'] ?? '');
            $obj->name = (string) ($m['title'] ?? ($internalPath !== '' ? Path::base($internalPath) : ''));
            $obj->size = 0;
            $obj->isDir = true;
        }
        $obj->path = $internalPath;
        $obj->provider = 'GooglePhoto';
        return $obj;
    }

    private function resolveId(string $path): string
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return $this->rootId;
        }
        $curId = $this->rootId;
        foreach (explode('/', trim($path, '/')) as $seg) {
            $found = null;
            foreach ($this->getFiles($curId) as $m) {
                $tmp = $this->toObj($m);
                if ($tmp->name === $seg) {
                    $found = $tmp;
                    break;
                }
            }
            if ($found === null) {
                throw new \RuntimeException('object not found');
            }
            $curId = $found->id;
        }
        return $curId;
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $id = $this->resolveId($dir);
        $out = [];
        foreach ($this->getFiles($id) as $m) {
            $obj = $this->toObj($m);
            $obj->path = Path::join($dir, $obj->name);
            $this->pathCache[$obj->path] = $obj;
            $out[] = $obj;
        }
        return $out;
    }

    public function exists(string $path): bool
    {
        return parent::exists($path);
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = $this->rootId;
            $obj->path = '/';
            $obj->provider = 'GooglePhoto';
            return $obj;
        }
        if (isset($this->pathCache[$path])) {
            return $this->pathCache[$path];
        }
        $parent = Path::dir($path);
        $name = Path::base($path);
        $parentId = $this->resolveId($parent);
        foreach ($this->getFiles($parentId) as $m) {
            $obj = $this->toObj($m, $path);
            if ($obj->name === $name) {
                $this->pathCache[$path] = $obj;
                return $obj;
            }
        }
        throw new \RuntimeException('object not found');
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $id = $file->id !== '' ? $file->id : $this->resolveId($path);
        if ($id === '') {
            throw new \RuntimeException('missing file id');
        }
        $res = $this->request(self::API . '/mediaItems/' . rawurlencode($id), 'GET', null, [], [
            'fields' => 'mediaMetadata,baseUrl,mimeType',
        ]);
        $m = is_array($res['json']) ? $res['json'] : [];
        $mime = (string) ($m['mimeType'] ?? '');
        $base = (string) ($m['baseUrl'] ?? '');
        if ($base === '') {
            throw new \RuntimeException('missing baseUrl');
        }
        if (str_contains($mime, 'image/')) {
            return ['kind' => 'redirect', 'url' => $base . '=d'];
        }
        if (str_contains($mime, 'video/')) {
            return ['kind' => 'redirect', 'url' => $base . '=dv'];
        }
        throw new \RuntimeException('unsupported media type');
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        throw new \RuntimeException('not support');
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        throw new \RuntimeException('not support');
    }

    public function rename(string $path, string $newName): void
    {
        throw new \RuntimeException('not support');
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        throw new \RuntimeException('not support');
    }

    public function remove(string $path, bool $isDir): void
    {
        throw new \RuntimeException('not support');
    }

    private function mimeOf(string $file): string
    {
        if (function_exists('finfo_open')) {
            $fi = @finfo_open(FILEINFO_MIME_TYPE);
            if ($fi !== false) {
                $detected = @finfo_file($fi, $file);
                finfo_close($fi);
                if (is_string($detected) && $detected !== '') {
                    return $detected;
                }
            }
        }
        return 'application/octet-stream';
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $size = (int) filesize($sourceFile);
        $mime = $this->mimeOf($sourceFile);

        $startHeaders = [
            'Authorization' => 'Bearer ' . $this->accessToken,
            'Content-type' => 'application/octet-stream',
            'X-Goog-Upload-Command' => 'start',
            'X-Goog-Upload-Content-Type' => $mime,
            'X-Goog-Upload-Protocol' => 'resumable',
            'X-Goog-Upload-Raw-Size' => (string) $size,
        ];
        $res = Http::request('POST', self::API . '/uploads', null, $startHeaders, ['timeout' => 120, 'follow' => false]);
        $json = is_array($res['json']) ? $res['json'] : [];
        $err = is_array($json['error'] ?? null) ? $json['error'] : [];
        $code = (int) ($err['code'] ?? 0);
        if ($code === 401) {
            $this->refreshToken();
            $this->put($dstDir, $name, $sourceFile, $mtime);
            return;
        }
        if ($code !== 0) {
            throw new \RuntimeException((string) ($err['message'] ?? 'upload error') . ': ' . json_encode($err['errors'] ?? []));
        }
        if ((int) $res['status'] >= 400) {
            throw new \RuntimeException('google photo upload start failed, status: ' . $res['status'] . ': ' . mb_substr((string) $res['body'], 0, 300));
        }
        $postUrl = (string) ($res['headers']['x-goog-upload-url'] ?? '');
        if ($postUrl === '') {
            throw new \RuntimeException('missing X-Goog-Upload-URL header');
        }
        $data = (string) @file_get_contents($sourceFile);
        $resp = $this->request($postUrl, 'POST', $data, [
            'Content-Type' => 'application/octet-stream',
            'X-Goog-Upload-Command' => 'upload, finalize',
            'X-Goog-Upload-Offset' => '0',
        ]);
        $uploadToken = $resp['body'];

        $createHeaders = [
            'X-Goog-Upload-Command' => 'upload, finalize',
            'X-Goog-Upload-Offset' => '0',
        ];
        $body = [
            'newMediaItems' => [[
                'description' => 'item-description',
                'simpleMediaItem' => [
                    'fileName' => $name,
                    'uploadToken' => $uploadToken,
                ],
            ]],
        ];
        $this->request(self::API . '/mediaItems:batchCreate', 'POST', $body, $createHeaders);
    }

    public function details(): ?array
    {
        return null;
    }
}
