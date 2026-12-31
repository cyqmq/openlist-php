<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Path;
use OpenList\Support\UploadCheckpoint;
use OpenList\Support\Util;

/**
 * Port of drivers/google_drive (Google Drive API v3).
 *
 * Features: online token renewal API or local OAuth v4 refresh, 401 refresh +
 * retry, path-to-ID resolution from root_folder_id, paginated files.list,
 * file shortcuts hash enrichment, download links with Authorization header,
 * mkdir/move/rename/delete, resumable upload sessions (single PUT for files
 * smaller than chunk_size MB, chunked Content-Range otherwise), quota details.
 *
 * Notes:
 *  - Copy is not supported (upstream returns NotSupport).
 *  - Service-account JSON key files are not supported; use refresh token modes.
 *  - Rotated tokens are persisted via persistAddition(). Hidden addition `api_base`
 *    overrides https://www.googleapis.com for tests/proxies.
 */
final class GoogleDriveDriver extends AbstractDriver
{
    private string $apiBase = 'https://www.googleapis.com';
    private string $rootId = 'root';
    private string $refreshToken = '';
    private string $accessToken = '';
    private string $orderBy = '';
    private string $orderDirection = 'asc';
    private bool $useOnlineApi = true;
    private string $apiAddress = 'https://api.oplist.org/googleui/renewapi';
    private string $clientId = '';
    private string $clientSecret = '';
    private int $chunkSize = 5;
    private bool $disableDiskUsage = false;
    /** @var array<string,array<string,mixed>> */
    private array $infoCache = [];

    private const FOLDER_MIME = 'application/vnd.google-apps.folder';
    private const LIST_FIELDS = 'files(id,name,mimeType,size,modifiedTime,createdTime,thumbnailLink,shortcutDetails,md5Checksum,sha1Checksum,sha256Checksum),nextPageToken';
    private const INFO_FIELDS = 'id,name,mimeType,size,md5Checksum,sha1Checksum,sha256Checksum';

    public static function info(): array
    {
        return self::makeInfo('GoogleDrive', [
            'only_proxy' => true,
            'default_root' => 'root',
        ], [
            ['name' => 'root_folder_id', 'type' => 'string', 'default' => 'root', 'options' => '', 'required' => false, 'help' => 'Root folder ID, "root" is My Drive root'],
            ['name' => 'refresh_token', 'type' => 'string', 'default' => '', 'options' => '', 'required' => true, 'help' => 'OAuth refresh token'],
            ['name' => 'order_by', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => 'such as: folder,name,modifiedTime'],
            ['name' => 'order_direction', 'type' => 'select', 'default' => 'asc', 'options' => 'asc,desc', 'required' => false, 'help' => ''],
            ['name' => 'use_online_api', 'type' => 'bool', 'default' => 'true', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'api_url_address', 'type' => 'string', 'default' => 'https://api.oplist.org/googleui/renewapi', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'client_id', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'client_secret', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'chunk_size', 'type' => 'number', 'default' => '5', 'options' => '', 'required' => false, 'help' => 'chunk size while uploading (unit: MB)'],
            ['name' => 'disable_disk_usage', 'type' => 'bool', 'default' => 'false', 'options' => '', 'required' => false, 'help' => ''],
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
            throw new \RuntimeException('The curl PHP extension is required for the GoogleDrive driver');
        }
        $apiBase = trim((string) ($this->addition['api_base'] ?? ''));
        $this->apiBase = rtrim($apiBase !== '' ? $apiBase : 'https://www.googleapis.com', '/');
        $root = trim((string) ($this->addition['root_folder_id'] ?? 'root'));
        $this->rootId = $root !== '' ? $root : 'root';
        $this->refreshToken = trim((string) ($this->addition['refresh_token'] ?? ''));
        if ($this->refreshToken === '') {
            throw new \RuntimeException('refresh_token is required');
        }
        $this->orderBy = trim((string) ($this->addition['order_by'] ?? ''));
        $dir = strtolower(trim((string) ($this->addition['order_direction'] ?? 'asc')));
        $this->orderDirection = $dir === 'desc' ? 'desc' : 'asc';
        $this->useOnlineApi = self::toBool($this->addition['use_online_api'] ?? null, true);
        $addr = trim((string) ($this->addition['api_url_address'] ?? 'https://api.oplist.org/googleui/renewapi'));
        $this->apiAddress = $addr !== '' ? $addr : 'https://api.oplist.org/googleui/renewapi';
        $this->clientId = trim((string) ($this->addition['client_id'] ?? ''));
        $this->clientSecret = trim((string) ($this->addition['client_secret'] ?? ''));
        $chunk = (int) ($this->addition['chunk_size'] ?? 5);
        $this->chunkSize = $chunk > 0 ? $chunk : 5;
        $this->disableDiskUsage = self::toBool($this->addition['disable_disk_usage'] ?? null, false);
        $this->refreshToken();
    }

    /**
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
     */
    private function http(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        $ch = curl_init($url);
        $respHeaders = [];
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $respHeaders[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                }
                return strlen($line);
            },
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $result = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($result === false) {
            throw new \RuntimeException('google drive request failed: ' . $error);
        }
        $decoded = json_decode((string) $result, true);
        return ['status' => $status, 'headers' => $respHeaders, 'body' => (string) $result, 'json' => $decoded];
    }

    private function refreshToken(): void
    {
        if ($this->useOnlineApi && $this->apiAddress !== '') {
            $url = $this->apiAddress . (str_contains($this->apiAddress, '?') ? '&' : '?')
                . http_build_query([
                    'refresh_ui' => $this->refreshToken,
                    'server_use' => 'true',
                    'driver_txt' => 'googleui_go',
                ], '', '&', PHP_QUERY_RFC3986);
            $res = $this->http('GET', $url, ['Accept: application/json']);
            $json = is_array($res['json']) ? $res['json'] : [];
            $access = trim((string) ($json['access_token'] ?? ''));
            $refresh = trim((string) ($json['refresh_token'] ?? ''));
            if ($access === '' || $refresh === '') {
                $msg = trim((string) ($json['text'] ?? ($json['message'] ?? '')));
                if ($msg !== '') {
                    throw new \RuntimeException('failed to refresh token: ' . $msg);
                }
                throw new \RuntimeException('empty token returned from official API, a wrong refresh token may have been used');
            }
            $this->accessToken = $access;
            $this->refreshToken = $refresh;
            $this->persistAddition(['refresh_token' => $refresh]);
            return;
        }
        if ($this->clientId === '' || $this->clientSecret === '') {
            throw new \RuntimeException('empty ClientID or ClientSecret');
        }
        $url = $this->apiBase . '/oauth2/v4/token';
        $form = http_build_query([
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'refresh_token' => $this->refreshToken,
            'grant_type' => 'refresh_token',
        ], '', '&', PHP_QUERY_RFC3986);
        $res = $this->http('POST', $url, ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], $form);
        $json = is_array($res['json']) ? $res['json'] : [];
        if (!empty($json['error'])) {
            throw new \RuntimeException((string) $json['error'] . (!empty($json['error_description']) ? ': ' . $json['error_description'] : ''));
        }
        $access = trim((string) ($json['access_token'] ?? ''));
        if ($access === '') {
            throw new \RuntimeException('empty access token');
        }
        $this->accessToken = $access;
        if (!empty($json['refresh_token'])) {
            $this->refreshToken = (string) $json['refresh_token'];
        }
        $this->persistAddition(['refresh_token' => $this->refreshToken]);
    }

    private static function appendDriveParams(string $url): string
    {
        $add = [];
        if (!str_contains($url, 'includeItemsFromAllDrives=')) {
            $add[] = 'includeItemsFromAllDrives=true';
        }
        if (!str_contains($url, 'supportsAllDrives=')) {
            $add[] = 'supportsAllDrives=true';
        }
        if ($add === []) {
            return $url;
        }
        return $url . (str_contains($url, '?') ? '&' : '?') . implode('&', $add);
    }

    /**
     * @param array<string,mixed>|null $jsonBody
     * @return array<string,mixed>
     */
    private function request(string $url, string $method, ?array $jsonBody = null, array $extraHeaders = [], bool $retried = false): array
    {
        $url = self::appendDriveParams($url);
        $headers = array_merge(['Authorization: Bearer ' . $this->accessToken, 'Accept: application/json'], $extraHeaders);
        $body = null;
        if ($jsonBody !== null) {
            $body = (string) json_encode($jsonBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
        }
        $res = $this->http($method, $url, $headers, $body);
        $json = is_array($res['json']) ? $res['json'] : [];
        $err = is_array($json['error'] ?? null) ? $json['error'] : [];
        $code = (int) ($err['code'] ?? 0);
        if ($code !== 0) {
            if ($code === 401 && !$retried) {
                $this->refreshToken();
                return $this->request($url, $method, $jsonBody, $extraHeaders, true);
            }
            $msg = (string) ($err['message'] ?? 'google drive error');
            if ($res['status'] >= 400 || $code !== 0) {
                throw new \RuntimeException($msg);
            }
        }
        if ($res['status'] >= 400) {
            throw new \RuntimeException('google drive request failed, status: ' . $res['status'] . ($res['body'] !== '' ? ': ' . substr($res['body'], 0, 200) : ''));
        }
        return $json;
    }

    /** @return array<string,mixed> */
    private function getFileMeta(string $id, string $fields = self::INFO_FIELDS): array
    {
        $url = $this->apiBase . '/drive/v3/files/' . rawurlencode($id) . '?fields=' . rawurlencode($fields);
        return $this->request($url, 'GET');
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function getFiles(string $parentId): array
    {
        $pageToken = '';
        $result = [];
        for ($guard = 0; $guard < 10000; $guard++) {
            $orderBy = 'folder,name,modifiedTime desc';
            if ($this->orderBy !== '') {
                $orderBy = $this->orderBy . ' ' . ($this->orderDirection === 'desc' ? 'desc' : 'asc');
            }
            $query = [
                'orderBy' => $orderBy,
                'fields' => self::LIST_FIELDS,
                'pageSize' => '1000',
                'q' => "'" . $parentId . "' in parents and trashed = false",
                'pageToken' => $pageToken,
            ];
            $resp = $this->request($this->apiBase . '/drive/v3/files?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986), 'GET');
            $files = is_array($resp['files'] ?? null) ? $resp['files'] : [];
            $shortcutIds = [];
            $shortcutIdx = [];
            foreach ($files as $i => $f) {
                if (!is_array($f)) {
                    continue;
                }
                $sd = is_array($f['shortcutDetails'] ?? null) ? $f['shortcutDetails'] : [];
                if (($f['mimeType'] ?? '') === 'application/vnd.google-apps.shortcut'
                    && !empty($sd['targetId']) && ($sd['targetMimeType'] ?? '') !== self::FOLDER_MIME) {
                    $shortcutIds[] = (string) $sd['targetId'];
                    $shortcutIdx[] = $i;
                }
            }
            if ($shortcutIds !== []) {
                $targets = [];
                foreach ($shortcutIds as $tid) {
                    try {
                        $targets[$tid] = $this->getFileMeta($tid);
                    } catch (\Throwable) {
                    }
                }
                foreach ($shortcutIds as $j => $tid) {
                    if (!isset($targets[$tid])) {
                        continue;
                    }
                    $idx = $shortcutIdx[$j];
                    $t = $targets[$tid];
                    if (!empty($t['size'])) {
                        $files[$idx]['size'] = $t['size'];
                    }
                    foreach (['md5Checksum', 'sha1Checksum', 'sha256Checksum'] as $hk) {
                        if (!empty($t[$hk])) {
                            $files[$idx][$hk] = $t[$hk];
                        }
                    }
                }
            }
            foreach ($files as $f) {
                if (is_array($f)) {
                    $result[] = $f;
                }
            }
            $pageToken = (string) ($resp['nextPageToken'] ?? '');
            if ($pageToken === '') {
                break;
            }
        }
        return $result;
    }

    /** @param array<string,mixed> $f */
    private function fileToObj(array $f, string $internalPath = ''): Obj
    {
        $obj = new Obj();
        $id = (string) ($f['id'] ?? '');
        $name = (string) ($f['name'] ?? '');
        $mime = (string) ($f['mimeType'] ?? '');
        $isDir = $mime === self::FOLDER_MIME;
        $sd = is_array($f['shortcutDetails'] ?? null) ? $f['shortcutDetails'] : [];
        if ($mime === 'application/vnd.google-apps.shortcut') {
            if (!empty($sd['targetId'])) {
                $id = (string) $sd['targetId'];
            }
            $isDir = ($sd['targetMimeType'] ?? '') === self::FOLDER_MIME;
        }
        $obj->id = $id;
        $obj->name = $name !== '' ? $name : Path::base($internalPath);
        $obj->size = (int) ($f['size'] ?? 0);
        $obj->isDir = $isDir;
        $obj->modified = Util::parseTime($f['modifiedTime'] ?? null);
        $obj->created = Util::parseTime($f['createdTime'] ?? ($f['modifiedTime'] ?? null));
        $obj->thumb = (string) ($f['thumbnailLink'] ?? '');
        foreach (['md5Checksum' => 'md5', 'sha1Checksum' => 'sha1', 'sha256Checksum' => 'sha256'] as $src => $dst) {
            if (!empty($f[$src])) {
                $obj->hashInfo[$dst] = (string) $f[$src];
            }
        }
        $obj->path = $internalPath;
        $obj->provider = 'GoogleDrive';
        return $obj;
    }

    /** @return array<string,mixed> */
    private function resolveInfo(string $internalPath): array
    {
        $internalPath = Path::fixAndClean('/' . ltrim($internalPath, '/'));
        if ($internalPath === '/') {
            return ['id' => $this->rootId, 'name' => '', 'mimeType' => self::FOLDER_MIME, 'size' => '0'];
        }
        if (isset($this->infoCache[$internalPath])) {
            return $this->infoCache[$internalPath];
        }
        $parentId = $this->rootId;
        $curPath = '';
        $info = null;
        foreach (explode('/', trim($internalPath, '/')) as $seg) {
            $curPath .= '/' . $seg;
            if (isset($this->infoCache[$curPath])) {
                $info = $this->infoCache[$curPath];
                $parentId = (string) ($info['id'] ?? '');
                continue;
            }
            $found = null;
            foreach ($this->getFiles($parentId) as $f) {
                if ((string) ($f['name'] ?? '') === $seg) {
                    $found = $f;
                    break;
                }
            }
            if ($found === null) {
                throw new \RuntimeException('object not found');
            }
            $this->infoCache[$curPath] = $found;
            $info = $found;
            $parentId = (string) ($found['id'] ?? '');
        }
        return $info ?? ['id' => $this->rootId, 'name' => '', 'mimeType' => self::FOLDER_MIME, 'size' => '0'];
    }

    private function resolveId(string $internalPath): string
    {
        $info = $this->resolveInfo($internalPath);
        if (!empty($info['shortcutDetails']['targetId'])) {
            return (string) $info['shortcutDetails']['targetId'];
        }
        return (string) ($info['id'] ?? '');
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        if ($dir === '/') {
            $parentId = $this->rootId;
        } else {
            $info = $this->resolveInfo($dir);
            if (($info['mimeType'] ?? '') !== self::FOLDER_MIME) {
                throw new \RuntimeException('not a directory');
            }
            $parentId = (string) ($info['id'] ?? '');
        }
        $out = [];
        foreach ($this->getFiles($parentId) as $f) {
            $name = (string) ($f['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $childPath = Path::join($dir, $name);
            $this->infoCache[$childPath] = $f;
            $out[] = $this->fileToObj($f, $childPath);
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = $this->rootId;
            $obj->provider = 'GoogleDrive';
            return $obj;
        }
        $info = $this->resolveInfo($path);
        return $this->fileToObj($info, $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $id = $file->id !== '' ? $file->id : $this->resolveId($path);
        if ($id === '') {
            throw new \RuntimeException('missing file id');
        }
        // Validate file metadata first (mirrors upstream Link).
        $this->request($this->apiBase . '/drive/v3/files/' . rawurlencode($id), 'GET');
        $url = $this->apiBase . '/drive/v3/files/' . rawurlencode($id)
            . '?includeItemsFromAllDrives=true&supportsAllDrives=true&alt=media&acknowledgeAbuse=true';
        return [
            'kind' => 'remote',
            'url' => $url,
            'headers' => ['Authorization' => 'Bearer ' . $this->accessToken],
            'contentLength' => $file->size,
        ];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $parentId = $this->resolveId($parentDir);
        $this->request($this->apiBase . '/drive/v3/files', 'POST', [
            'name' => $name,
            'parents' => [$parentId],
            'mimeType' => self::FOLDER_MIME,
        ]);
        $this->infoCache = [];
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $info = $this->resolveInfo($srcPath);
        $id = (string) ($info['id'] ?? '');
        $dstId = $this->resolveId($dstDir);
        $parents = [];
        try {
            $meta = $this->getFileMeta($id, 'id,parents');
            $parents = is_array($meta['parents'] ?? null) ? $meta['parents'] : [];
        } catch (\Throwable) {
        }
        $remove = $parents !== [] ? implode(',', $parents) : 'root';
        $url = $this->apiBase . '/drive/v3/files/' . rawurlencode($id)
            . '?addParents=' . rawurlencode($dstId) . '&removeParents=' . rawurlencode($remove);
        $this->request($url, 'PATCH');
        $this->infoCache = [];
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $id = $this->resolveId($path);
        $this->request($this->apiBase . '/drive/v3/files/' . rawurlencode($id), 'PATCH', ['name' => $newName]);
        $this->infoCache = [];
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        throw new \RuntimeException('not support');
    }

    public function remove(string $path, bool $isDir): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $id = $this->resolveId($path);
        $this->request($this->apiBase . '/drive/v3/files/' . rawurlencode($id), 'DELETE');
        $this->infoCache = [];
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

    /**
     * @param array<string,string> $headers
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
     */
    private function uploadHttp(string $method, string $url, array $headers, ?string $body, bool $retried = false): array
    {
        $headers = array_merge(['Authorization: Bearer ' . $this->accessToken], $headers);
        $res = $this->http($method, $url, $headers, $body);
        $json = is_array($res['json']) ? $res['json'] : [];
        $err = is_array($json['error'] ?? null) ? $json['error'] : [];
        $code = (int) ($err['code'] ?? 0);
        if ($code === 401 && !$retried) {
            $this->refreshToken();
            return $this->uploadHttp($method, $url, $headers, $body, true);
        }
        if ($code !== 0) {
            throw new \RuntimeException((string) ($err['message'] ?? 'google drive upload error'));
        }
        return ['status' => $res['status'], 'headers' => $res['headers'], 'body' => $res['body'], 'json' => $res['json']];
    }

    /** @param array<int,string> $sessionHeaders */
    private function createResumableSession(string $existingId, array $sessionHeaders, string $name, string $dstId): string
    {
        if ($existingId !== '') {
            $url = $this->apiBase . '/upload/drive/v3/files/' . rawurlencode($existingId) . '?uploadType=resumable&supportsAllDrives=true';
            $res = $this->uploadHttp('PATCH', $url, $sessionHeaders, '{}');
        } else {
            $url = $this->apiBase . '/upload/drive/v3/files?uploadType=resumable&supportsAllDrives=true';
            $body = (string) json_encode(['name' => $name, 'parents' => [$dstId]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $res = $this->uploadHttp('POST', $url, $sessionHeaders, $body);
        }
        $putUrl = trim((string) ($res['headers']['location'] ?? ''));
        if ($putUrl === '') {
            throw new \RuntimeException('missing resumable upload Location header');
        }
        return $putUrl;
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $dstId = $this->resolveId($dstDir);
        $targetPath = Path::fixAndClean('/' . ltrim($dstDir, '/') . '/' . $name);
        $existingId = '';
        try {
            $existing = $this->resolveInfo($targetPath);
            if (($existing['mimeType'] ?? '') === self::FOLDER_MIME) {
                throw new \RuntimeException('destination is a directory');
            }
            $existingId = !empty($existing['shortcutDetails']['targetId']) ? (string) $existing['shortcutDetails']['targetId'] : (string) ($existing['id'] ?? '');
        } catch (\Throwable $e) {
            if (!str_contains(strtolower($e->getMessage()), 'not found')) {
                throw $e;
            }
        }
        $size = (int) filesize($sourceFile);
        $mime = $this->mimeOf($sourceFile);
        $sessionHeaders = [
            'X-Upload-Content-Type: ' . $mime,
            'X-Upload-Content-Length: ' . $size,
            'Content-Type: application/json',
        ];
        $chunkBytes = $this->chunkSize * 1024 * 1024;
        if ($size < $chunkBytes) {
            $putUrl = $this->createResumableSession($existingId, $sessionHeaders, $name, $dstId);
            $fh = @fopen($sourceFile, 'rb');
            if ($fh === false) {
                throw new \RuntimeException('failed to open upload file');
            }
            try {
                $data = $size > 0 ? (string) fread($fh, $size) : '';
                $r = $this->uploadHttp('PUT', $putUrl, [
                    'Content-Length: ' . $size,
                    'Content-Type: ' . $mime,
                    'Expect:',
                ], $data);
                if (!in_array($r['status'], [200, 201], true)) {
                    throw new \RuntimeException('google drive upload failed, status: ' . $r['status']);
                }
            } finally {
                fclose($fh);
            }
            $this->infoCache = [];
            return;
        }

        $contentHash = (string) md5_file($sourceFile);
        $checkpoint = UploadCheckpoint::forUpload(
            'google_drive',
            $this->storage,
            $targetPath,
            $size,
            $contentHash
        );
        $saved = $checkpoint->load();
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $resumed = false;
            $putUrl = '';
            $offset = 0;
            if ($attempt === 1 && is_array($saved)) {
                $candidateUrl = trim((string) ($saved['upload_url'] ?? ''));
                $savedOffset = UploadCheckpoint::offsetFromState($saved, $size);
                $valid = $candidateUrl !== ''
                    && (int) ($saved['file_size'] ?? -1) === $size
                    && $savedOffset < $size
                    && !UploadCheckpoint::isSessionExpired($saved);
                if ($valid) {
                    $resumed = true;
                    $putUrl = $candidateUrl;
                    $offset = $savedOffset;
                } else {
                    $checkpoint->delete();
                }
            }
            try {
                if (!$resumed) {
                    $putUrl = $this->createResumableSession($existingId, $sessionHeaders, $name, $dstId);
                    $offset = 0;
                    $checkpoint->save([
                        'upload_url' => $putUrl,
                        'offset' => 0,
                        'file_size' => $size,
                        'expires_at' => 0,
                        'done_parts' => [],
                    ]);
                }
                $uploadUrl = $putUrl . (str_contains($putUrl, '?') ? '&' : '?') . 'includeItemsFromAllDrives=true&supportsAllDrives=true';
                $fh = @fopen($sourceFile, 'rb');
                if ($fh === false) {
                    throw new \RuntimeException('failed to open upload file');
                }
                try {
                    while ($offset < $size) {
                        $len = min($chunkBytes, $size - $offset);
                        fseek($fh, $offset);
                        $data = fread($fh, $len);
                        if ($data === false || strlen($data) !== $len) {
                            throw new \RuntimeException('failed to read upload chunk');
                        }
                        $end = $offset + $len - 1;
                        $r = $this->uploadHttp('PUT', $uploadUrl, [
                            'Content-Length: ' . $len,
                            'Content-Range: bytes ' . $offset . '-' . $end . '/' . $size,
                            'Expect:',
                        ], $data);
                        $isLast = $end + 1 >= $size;
                        if ($isLast) {
                            if (!in_array($r['status'], [200, 201], true)) {
                                throw new \RuntimeException('google drive chunk upload failed, status: ' . $r['status']);
                            }
                        } elseif (!in_array($r['status'], [200, 201, 308], true)) {
                            throw new \RuntimeException('google drive chunk upload failed, status: ' . $r['status']);
                        }
                        $nextOffset = $offset + $len;
                        if (!$isLast && $r['status'] === 308) {
                            $rangeHeader = trim((string) ($r['headers']['range'] ?? ''));
                            if ($rangeHeader !== '' && preg_match('/bytes=\d+-(\d+)/i', $rangeHeader, $rm) === 1) {
                                $serverEnd = (int) $rm[1];
                                if ($serverEnd >= $offset && $serverEnd < $size) {
                                    $nextOffset = $serverEnd + 1;
                                }
                            }
                        }
                        $offset = $nextOffset;
                        if ($isLast) {
                            $checkpoint->delete();
                            break;
                        }
                        $checkpoint->save([
                            'upload_url' => $putUrl,
                            'offset' => $offset,
                            'file_size' => $size,
                            'expires_at' => 0,
                            'done_parts' => [],
                        ]);
                    }
                } finally {
                    fclose($fh);
                }
                $this->infoCache = [];
                return;
            } catch (\Throwable $e) {
                if ($resumed && $attempt === 1) {
                    $checkpoint->delete();
                    continue;
                }
                throw $e;
            }
        }
        throw new \RuntimeException('google drive upload failed');
    }

    public function details(): ?array
    {
        if ($this->disableDiskUsage) {
            return null;
        }
        try {
            $about = $this->request($this->apiBase . '/drive/v3/about?fields=' . rawurlencode('storageQuota'), 'GET');
        } catch (\Throwable) {
            return null;
        }
        $quota = is_array($about['storageQuota'] ?? null) ? $about['storageQuota'] : [];
        $total = (int) ($quota['limit'] ?? 0);
        $used = (int) ($quota['usage'] ?? 0);
        return ['total_space' => $total, 'used_space' => $used, 'free_space' => $total > 0 ? max(0, $total - $used) : 0];
    }
}
