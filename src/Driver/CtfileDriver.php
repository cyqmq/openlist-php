<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;

/**
 * Port of drivers/ctfile (城通网盘 / CtFile OpenAPI v1, session auth).
 *
 * Features: POST JSON session-authenticated transport with 429/5xx retries and
 * 401 session-expired mapping, dual id-form fallback (raw/stripped and
 * comma-string/JSON-array), folder + paginated file listing, fetch_url link,
 * mkdir (403 existing folder handled), rename/move/copy/delete, two-step
 * upload ticket + presigned multipart upload (instant upload on exists>0).
 *
 * Notes:
 *  - Upload body is sent as a standard curl multipart request (name, filesize,
 *    file fields) instead of the streaming pipe used in Go.
 */
final class CtfileDriver extends AbstractDriver
{
    private const DEFAULT_BASE_URL = 'https://rest.ctfile.com/v1';
    private const DEFAULT_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36';
    private const ROOT_FOLDER_ID = 'd0';
    private const MAX_LIST_PAGES = 500;
    private const SESSION_EXPIRED_MSG = '[CtFile] Session expired (401). Please regenerate your session token in the CtFile backend under 「开放接口登录密钥管理」';

    private string $session = '';
    private string $cloudType = 'public';
    private string $baseUrl = self::DEFAULT_BASE_URL;
    private string $orderBy = 'name';
    private string $orderDirection = 'asc';
    private string $userAgent = self::DEFAULT_UA;
    private string $rootFolderId = '0';
    /** @var array<string,array<string,mixed>> */
    private array $pathCache = [];

    public static function info(): array
    {
        return self::metaInfo('CtFile');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        $this->requireCurl();
        $this->session = trim($this->addStr('session'));
        if ($this->session === '') {
            throw new \RuntimeException('[CtFile] session is required; generate one in the CtFile backend under 「开放接口登录密钥管理」');
        }
        $ct = trim($this->addStr('cloud_type', 'public'));
        $this->cloudType = $ct === 'private' ? 'private' : 'public';
        $base = trim($this->addStr('base_url', self::DEFAULT_BASE_URL));
        $this->baseUrl = $base !== '' ? rtrim($base, '/') : self::DEFAULT_BASE_URL;
        $this->orderBy = trim($this->addStr('order_by', 'name'));
        $this->orderDirection = trim($this->addStr('order_direction', 'asc'));
        $ua = trim($this->addStr('user_agent', self::DEFAULT_UA));
        $this->userAgent = $ua !== '' ? $ua : self::DEFAULT_UA;
        $root = trim($this->addStr('root_folder_id', '0'));
        $this->rootFolderId = $root !== '' ? $root : '0';
        $this->profile();
    }

    private static function toInt64(mixed $v): int
    {
        if ($v === null) {
            return 0;
        }
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v)) {
            return (int) $v;
        }
        if (is_string($v)) {
            return (int) $v;
        }
        return 0;
    }

    private static function toString(mixed $v): string
    {
        if ($v === null) {
            return '';
        }
        if (is_string($v)) {
            return $v;
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_scalar($v)) {
            return (string) $v;
        }
        return (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<int,mixed> */
    private static function toSlice(mixed $v): array
    {
        return is_array($v) && array_is_list($v) ? $v : [];
    }

    private function ns(): string
    {
        return $this->cloudType === 'private' ? 'private' : 'public';
    }

    private function baseURL(): string
    {
        $u = rtrim($this->baseUrl, '/');
        return $u !== '' ? $u : self::DEFAULT_BASE_URL;
    }

    private function ua(): string
    {
        return $this->userAgent !== '' ? $this->userAgent : self::DEFAULT_UA;
    }

    private function orderby(): string
    {
        $keys = ['name' => 'az', 'size' => 'big', 'time' => 'new'];
        $rev = ['az' => 'za', 'big' => 'small', 'new' => 'old'];
        $base = $keys[$this->orderBy] ?? 'az';
        if ($this->orderDirection === 'desc') {
            return $rev[$base];
        }
        return $base;
    }

    private static function stripIDPrefix(string $id): string
    {
        if (preg_match('/^([df])(\d)/', $id) === 1) {
            return substr($id, 1);
        }
        return $id;
    }

    /**
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    private function post(string $path, array $body): array
    {
        $session = trim($this->session);
        if ($session === '') {
            throw new \RuntimeException('[CtFile] session is not configured; please fill in the session token from 开放接口登录密钥管理');
        }
        $payload = $body;
        $payload['session'] = $session;
        $data = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $url = $this->baseURL() . $path;
        $lastErr = null;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            if ($attempt > 0) {
                usleep(300000 * $attempt);
            }
            try {
                $res = Http::request('POST', $url, $data, [
                    'Content-Type: application/json',
                    'Accept: application/json',
                    'User-Agent: ' . $this->ua(),
                ], ['timeout' => 120]);
            } catch (\Throwable $e) {
                $lastErr = $e;
                continue;
            }
            if ($res['status'] === 429 || $res['status'] >= 500) {
                $lastErr = new \RuntimeException('HTTP ' . $res['status']);
                continue;
            }
            if (!is_array($res['json'])) {
                throw new \RuntimeException(sprintf('[CtFile] %s: non-JSON response (HTTP %d): %s', $path, $res['status'], substr($res['body'], 0, 200)));
            }
            $result = $res['json'];
            $code = self::toInt64($result['code'] ?? null);
            if ($code === 401) {
                throw new \RuntimeException(self::SESSION_EXPIRED_MSG);
            }
            if ($code === 429) {
                $lastErr = new \RuntimeException('[CtFile] rate limited (code 429)');
                continue;
            }
            return $result;
        }
        if ($lastErr !== null) {
            throw new \RuntimeException('[CtFile] ' . $path . ' failed after retries: ' . $lastErr->getMessage());
        }
        throw new \RuntimeException('[CtFile] ' . $path . ' failed after retries');
    }

    /**
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    private function call(string $path, array $body): array
    {
        $result = $this->post($path, $body);
        if (array_key_exists('code', $result)) {
            $code = self::toInt64($result['code']);
            if ($code !== 200) {
                throw new CtfileApiException($code, self::toString($result['message'] ?? ''), $result);
            }
        }
        return $result;
    }

    /**
     * @param array<string,mixed> $extra
     * @return array<string,mixed>
     */
    private function callWithId(string $path, string $idKey, string $id, array $extra, string $prefer): array
    {
        $stripped = self::stripIDPrefix($id);
        if ($prefer === 'stripped') {
            $primary = $stripped;
            $secondary = $id;
        } else {
            $primary = $id;
            $secondary = $stripped;
        }
        $body = $extra;
        $body[$idKey] = $primary;
        try {
            return $this->call($path, $body);
        } catch (CtfileApiException $e) {
            if (($e->apiCode === 400 || $e->apiCode === 404) && $primary !== $secondary) {
                $body[$idKey] = $secondary;
                return $this->call($path, $body);
            }
            throw $e;
        }
    }

    /**
     * @param array<int,string> $ids
     * @param array<string,mixed> $extra
     * @return array<string,mixed>
     */
    private function callWithIds(string $path, array $ids, array $extra): array
    {
        $body = $extra;
        $body['ids'] = implode(',', $ids);
        try {
            return $this->call($path, $body);
        } catch (CtfileApiException $e) {
            if (in_array($e->apiCode, [400, 404, 405], true)) {
                $body['ids'] = array_values($ids);
                return $this->call($path, $body);
            }
            throw $e;
        }
    }

    private function profile(): void
    {
        $this->call('/user/info/profile', []);
    }

    /** @return array<int,array<string,mixed>> */
    private function listFolders(string $folderID): array
    {
        $folderID = $this->normalizeFolderId($folderID);
        $result = $this->call('/' . $this->ns() . '/folder/list', [
            'folder_id' => $folderID,
            'orderby' => $this->orderby(),
        ]);
        $out = [];
        foreach (self::toSlice($result['results'] ?? null) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $out[] = [
                'key' => self::toString($raw['key'] ?? ''),
                'name' => self::toString($raw['name'] ?? ''),
                'icon' => self::toString($raw['icon'] ?? ''),
                'date' => $raw['date'] ?? null,
            ];
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    private function listFiles(string $folderID): array
    {
        $folderID = $this->normalizeFolderId($folderID);
        $all = [];
        $start = 0;
        $prevFirstKey = '';
        for ($page = 0; $page < self::MAX_LIST_PAGES; $page++) {
            $result = $this->call('/' . $this->ns() . '/file/list', [
                'folder_id' => $folderID,
                'start' => $start,
                'orderby' => $this->orderby(),
            ]);
            $items = self::toSlice($result['results'] ?? null);
            if ($items === []) {
                break;
            }
            $firstKey = '';
            if (is_array($items[0] ?? null)) {
                $firstKey = self::toString($items[0]['key'] ?? '');
            }
            if ($page > 0 && $firstKey === $prevFirstKey) {
                break;
            }
            $prevFirstKey = $firstKey;
            foreach ($items as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $all[] = [
                    'key' => self::toString($raw['key'] ?? ''),
                    'name' => self::toString($raw['name'] ?? ''),
                    'icon' => self::toString($raw['icon'] ?? ''),
                    'imgsrc' => self::toString($raw['imgsrc'] ?? ''),
                    'size' => self::toInt64($raw['size'] ?? null),
                    'date' => $raw['date'] ?? null,
                    'status' => (int) self::toInt64($raw['status'] ?? null),
                ];
            }
            $start += count($items);
        }
        return $all;
    }

    private function normalizeFolderId(string $id): string
    {
        if ($id === '' || $id === '0') {
            return self::ROOT_FOLDER_ID;
        }
        return $id;
    }

    private function mkdir(string $parentID, string $name): string
    {
        $parentID = $this->normalizeFolderId($parentID);
        try {
            $result = $this->call('/' . $this->ns() . '/folder/create', [
                'folder_id' => $parentID,
                'name' => $name,
                'description' => '',
                'is_hidden' => false,
            ]);
        } catch (CtfileApiException $e) {
            if ($e->apiCode === 403) {
                $id = self::toString($e->raw['folder_id'] ?? '');
                if ($id !== '') {
                    return $id;
                }
            }
            throw $e;
        }
        $id = self::toString($result['folder_id'] ?? '');
        if ($id === '') {
            $id = self::toString($result['path'] ?? '');
        }
        return $id;
    }

    private function fetchURL(string $fileID): string
    {
        $result = $this->callWithId('/' . $this->ns() . '/file/fetch_url', 'file_id', $fileID, [], 'stripped');
        $url = self::toString($result['download_url'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('[CtFile] fetch_url returned empty download_url');
        }
        return $url;
    }

    private function renameFile(string $fileID, string $newName): void
    {
        $this->callWithId('/' . $this->ns() . '/file/modify_meta', 'file_id', $fileID, ['name' => $newName], 'stripped');
    }

    private function renameFolder(string $folderID, string $newName): void
    {
        $this->callWithId('/' . $this->ns() . '/folder/modify_meta', 'folder_id', $folderID, [
            'name' => $newName,
            'is_rename' => true,
        ], 'raw');
    }

    /** @param array<int,string> $ids */
    private function removeMany(array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $this->callWithIds('/' . $this->ns() . '/file/delete', $ids, []);
    }

    /** @param array<int,string> $ids */
    private function moveMany(array $ids, string $targetFolderID): void
    {
        if ($ids === []) {
            return;
        }
        $targetFolderID = $this->normalizeFolderId($targetFolderID);
        $this->callWithIds('/' . $this->ns() . '/file/move', $ids, ['folder_id' => $targetFolderID]);
    }

    /** @param array<int,string> $ids */
    private function copyMany(array $ids, string $targetFolderID): void
    {
        if ($ids === []) {
            return;
        }
        $targetFolderID = $this->normalizeFolderId($targetFolderID);
        $this->callWithIds('/' . $this->ns() . '/file/copy', $ids, ['folder_id' => $targetFolderID]);
    }

    private static function parseDate(mixed $v): int
    {
        if ($v === null || $v === '') {
            return time();
        }
        if (is_int($v) || is_float($v)) {
            $n = (int) $v;
            return $n > 0 ? $n : time();
        }
        if (is_string($v)) {
            $s = trim($v);
            if ($s === '') {
                return time();
            }
            if (ctype_digit($s)) {
                $n = (int) $s;
                return $n > 0 ? $n : time();
            }
            $utc = new \DateTimeZone('UTC');
            foreach (['Y-m-d H:i:s', 'Y-m-d\TH:i:s\Z', 'Y-m-d\TH:i:sP'] as $fmt) {
                $dt = \DateTimeImmutable::createFromFormat($fmt, $s, $utc);
                if ($dt !== false) {
                    return $dt->getTimestamp();
                }
            }
        }
        return time();
    }

    private static function normalize(string $path): string
    {
        return Path::fixAndClean('/' . ltrim($path, '/'));
    }

    /** @param array<string,mixed> $meta */
    private function metaToObj(array $meta, string $internalPath): Obj
    {
        if (($meta['kind'] ?? '') === 'folder') {
            $obj = Obj::dir((string) ($meta['name'] ?? ''), self::parseDate($meta['date'] ?? null));
            $obj->id = (string) ($meta['key'] ?? '');
            $obj->path = $internalPath;
            $obj->provider = 'CtFile';
            return $obj;
        }
        $obj = Obj::file((string) ($meta['name'] ?? ''), (int) ($meta['size'] ?? 0), self::parseDate($meta['date'] ?? null));
        $obj->id = (string) ($meta['key'] ?? '');
        $obj->path = $internalPath;
        $obj->provider = 'CtFile';
        return $obj;
    }

    /** @return array<string,mixed> */
    private function resolveMeta(string $path): array
    {
        $path = self::normalize($path);
        if ($path === '/') {
            return ['kind' => 'folder', 'key' => $this->rootFolderId, 'name' => 'root', 'date' => null];
        }
        if (isset($this->pathCache[$path])) {
            return $this->pathCache[$path];
        }
        $parentId = $this->rootFolderId;
        $cur = '';
        $meta = null;
        foreach (explode('/', trim($path, '/')) as $seg) {
            if ($seg === '') {
                continue;
            }
            $cur .= '/' . $seg;
            if (isset($this->pathCache[$cur])) {
                $meta = $this->pathCache[$cur];
                $parentId = (string) ($meta['key'] ?? '');
                continue;
            }
            $found = null;
            foreach ($this->listFolders($parentId) as $f) {
                if ($f['name'] === $seg) {
                    $found = ['kind' => 'folder', 'key' => $f['key'], 'name' => $f['name'], 'date' => $f['date']];
                    break;
                }
            }
            if ($found === null) {
                foreach ($this->listFiles($parentId) as $f) {
                    if ($f['name'] === $seg) {
                        $found = [
                            'kind' => 'file',
                            'key' => $f['key'],
                            'name' => $f['name'],
                            'size' => $f['size'],
                            'date' => $f['date'],
                            'status' => $f['status'],
                        ];
                        break;
                    }
                }
            }
            if ($found === null) {
                throw new \RuntimeException('object not found');
            }
            $this->pathCache[$cur] = $found;
            $meta = $found;
            $parentId = (string) ($found['key'] ?? '');
        }
        if ($meta === null) {
            throw new \RuntimeException('object not found');
        }
        return $meta;
    }

    private function resolveFolderId(string $path): string
    {
        $meta = $this->resolveMeta($path);
        if (($meta['kind'] ?? '') !== 'folder') {
            throw new \RuntimeException('not a directory');
        }
        return $this->normalizeFolderId((string) ($meta['key'] ?? ''));
    }

    public function list(string $dir): array
    {
        $dir = self::normalize($dir);
        $folderID = $this->resolveFolderId($dir);
        $out = [];
        foreach ($this->listFolders($folderID) as $f) {
            if ($f['name'] === '') {
                continue;
            }
            $child = Path::join($dir, $f['name']);
            $meta = ['kind' => 'folder', 'key' => $f['key'], 'name' => $f['name'], 'date' => $f['date']];
            $this->pathCache[$child] = $meta;
            $out[] = $this->metaToObj($meta, $child);
        }
        foreach ($this->listFiles($folderID) as $f) {
            if ($f['name'] === '') {
                continue;
            }
            $child = Path::join($dir, $f['name']);
            $meta = [
                'kind' => 'file',
                'key' => $f['key'],
                'name' => $f['name'],
                'size' => $f['size'],
                'date' => $f['date'],
                'status' => $f['status'],
            ];
            $this->pathCache[$child] = $meta;
            $out[] = $this->metaToObj($meta, $child);
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = self::normalize($path);
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = $this->rootFolderId;
            $obj->provider = 'CtFile';
            return $obj;
        }
        return $this->metaToObj($this->resolveMeta($path), $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $id = $file->id !== '' ? $file->id : (string) ($this->resolveMeta($path)['key'] ?? '');
        $url = $this->fetchURL($id);
        return [
            'kind' => 'remote',
            'url' => $url,
            'headers' => ['User-Agent' => $this->ua()],
            'contentLength' => $file->size,
        ];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $parentID = $this->resolveFolderId($parentDir);
        $this->mkdir($parentID, $name);
        $this->pathCache = [];
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = self::normalize($srcPath);
        $meta = $this->resolveMeta($srcPath);
        $srcID = (string) ($meta['key'] ?? '');
        $dstID = $this->resolveFolderId($dstDir);
        $this->moveMany([$srcID], $dstID);
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            if (($meta['kind'] ?? '') === 'folder') {
                $this->renameFolder($srcID, $newName);
            } else {
                $this->renameFile($srcID, $newName);
            }
        }
        $this->pathCache = [];
    }

    public function rename(string $path, string $newName): void
    {
        $meta = $this->resolveMeta($path);
        $id = (string) ($meta['key'] ?? '');
        if (($meta['kind'] ?? '') === 'folder') {
            $this->renameFolder($id, $newName);
        } else {
            $this->renameFile($id, $newName);
        }
        $this->pathCache = [];
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = self::normalize($srcPath);
        $meta = $this->resolveMeta($srcPath);
        $srcID = (string) ($meta['key'] ?? '');
        $dstID = $this->resolveFolderId($dstDir);
        $this->copyMany([$srcID], $dstID);
        $base = Path::base($srcPath);
        $this->pathCache = [];
        if ($newName !== '' && $newName !== $base) {
            $copiedPath = Path::join($dstDir, $base);
            $copied = $this->resolveMeta($copiedPath);
            $newId = (string) ($copied['key'] ?? '');
            if (($copied['kind'] ?? '') === 'folder') {
                $this->renameFolder($newId, $newName);
            } else {
                $this->renameFile($newId, $newName);
            }
            $this->pathCache = [];
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $meta = $this->resolveMeta($path);
        $this->removeMany([(string) ($meta['key'] ?? '')]);
        $this->pathCache = [];
    }

    private function uploadFile(string $folderID, string $fileName, string $sourceFile, int $size, string $md5hex): void
    {
        $folderID = $this->normalizeFolderId($folderID);
        $checksum = $md5hex . '-' . $size;
        $result = $this->call('/' . $this->ns() . '/file/upload', [
            'folder_id' => $folderID,
            'checksum' => $checksum,
            'size' => $size,
            'name' => $fileName,
        ]);
        $exists = self::toInt64($result['exists'] ?? null);
        if ($exists > 0) {
            return;
        }
        $uploadURL = self::toString($result['upload_url'] ?? '');
        if ($uploadURL === '') {
            throw new \RuntimeException('[CtFile] upload ticket returned no upload_url');
        }
        $this->multipartUpload($uploadURL, $fileName, $sourceFile, $size);
    }

    private function multipartUpload(string $uploadURL, string $fileName, string $sourceFile, int $size): void
    {
        $res = Http::request('POST', $uploadURL, [
            'name' => $fileName,
            'filesize' => (string) $size,
            'file' => new \CURLFile($sourceFile, 'application/octet-stream', $fileName),
        ], [
            'Accept: application/json',
            'User-Agent: ' . $this->ua(),
        ], ['form' => true, 'timeout' => 0, 'connect_timeout' => 30]);
        if ($res['status'] !== 200) {
            throw new \RuntimeException(sprintf('[CtFile] multipart upload HTTP %d: %s', $res['status'], substr($res['body'], 0, 200)));
        }
        if (!is_array($res['json'])) {
            throw new \RuntimeException('[CtFile] multipart upload non-JSON: ' . substr($res['body'], 0, 200));
        }
        $code = self::toInt64($res['json']['code'] ?? null);
        if ($code !== 200) {
            throw new \RuntimeException(sprintf('[CtFile] multipart upload failed (code=%d): %s', $code, self::toString($res['json']['message'] ?? '')));
        }
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $parentID = $this->resolveFolderId($dstDir);
        $size = (int) @filesize($sourceFile);
        $md5hex = (string) md5_file($sourceFile);
        $this->uploadFile($parentID, $name, $sourceFile, $size, $md5hex);
        $this->pathCache = [];
    }
}
