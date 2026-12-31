<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\UploadCheckpoint;
use OpenList\Support\Util;

/**
 * Port of drivers/mediafire (MediaFire API v1.5).
 *
 * Cookie -> session token acquisition/refresh, paginated folder listing
 * (folders + files per chunk), path<->folder-key resolution, direct download
 * links with no-redirect HEAD resolution, mkdir/move/rename/copy/delete,
 * resumable upload (SHA-256 check, hash-based instant save, chunked unit
 * upload with retry and poll) and storage usage details.
 */
final class MediafireDriver extends AbstractDriver
{
    private const USER_AGENT = 'Mozilla/5.0 (Macintosh; Apple macOS 26_1_0) AppleWebKit/537.36 (KHTML, like Gecko) Safari/537.36 Chrome/142.0.0.0 OpenList/425.6.30';

    private string $appBase = 'https://app.mediafire.com';
    private string $apiBase = 'https://www.mediafire.com/api/1.5';
    private string $hostBase = 'https://www.mediafire.com';
    private int $maxRetries = 3;
    private string $userAgent = self::USER_AGENT;
    private string $secChUa = '';
    private string $secChUaPlatform = '';

    private string $rootFolder = '/';
    private string $sessionToken = '';
    private string $cookie = '';
    private string $orderBy = 'name';
    private string $orderDirection = 'asc';
    private int $chunkSize = 100;
    private int $uploadThreads = 3;
    private float $limitRate = 2.0;
    private float $lastRequestAt = 0.0;
    private string $actionToken = '';
    /** @var array<string,string> */
    private array $keyCache = [];
    private ?string $cachedRootKey = null;

    public static function info(): array
    {
        return self::metaInfo('MediaFire');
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

    private function persistState(): void
    {
        $this->addition['session_token'] = $this->sessionToken;
        $this->addition['cookie'] = $this->cookie;
        parent::persistAddition($this->addition);
    }

    private function clearCache(): void
    {
        $this->keyCache = [];
        $this->cachedRootKey = null;
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();

        $this->rootFolder = Path::fixAndClean((string) ($this->addition['root_folder_path'] ?? '/'));
        $this->sessionToken = trim((string) ($this->addition['session_token'] ?? ''));
        $this->cookie = (string) ($this->addition['cookie'] ?? '');
        $orderBy = strtolower(trim((string) ($this->addition['order_by'] ?? 'name')));
        $this->orderBy = in_array($orderBy, ['name', 'time', 'size'], true) ? $orderBy : 'name';
        $orderDir = strtolower(trim((string) ($this->addition['order_direction'] ?? 'asc')));
        $this->orderDirection = $orderDir === 'desc' ? 'desc' : 'asc';
        $chunk = (int) ($this->addition['chunk_size'] ?? 100);
        $this->chunkSize = $chunk > 0 ? $chunk : 100;
        $threads = (int) ($this->addition['upload_threads'] ?? 3);
        $this->uploadThreads = $threads > 0 ? $threads : 3;
        $this->limitRate = (float) ($this->addition['limit_rate'] ?? 2.0);

        if ($this->cookie === '') {
            throw new \RuntimeException('Init :: [MediaFire] {critical} missing Cookie');
        }

        if ($this->sessionToken === '') {
            try {
                $this->getSessionToken();
            } catch (\Throwable $e) {
                throw new \RuntimeException('Init :: [MediaFire] {critical} failed to get session token from cookie: ' . $e->getMessage());
            }
        }

        try {
            $this->getSessionToken();
        } catch (\Throwable) {
            try {
                $this->renewToken();
            } catch (\Throwable) {
            }
        }
    }

    private function rateWait(): void
    {
        if ($this->limitRate <= 0.0) {
            return;
        }
        $interval = 1.0 / $this->limitRate;
        $now = microtime(true);
        $wait = ($this->lastRequestAt + $interval) - $now;
        if ($this->lastRequestAt > 0.0 && $wait > 0.0) {
            usleep((int) ceil($wait * 1_000_000));
        }
        $this->lastRequestAt = microtime(true);
    }

    /** @return array<int,array<string,mixed>> */
    private function getFiles(string $folderKey): array
    {
        $files = [];
        $hasMore = true;
        $chunkNumber = 1;
        while ($hasMore) {
            $foldersResp = $this->getFolderContentByType($folderKey, 'folders', $chunkNumber);
            $filesResp = $this->getFolderContentByType($folderKey, 'files', $chunkNumber);
            $folders = $foldersResp['response']['folder_content']['folders'] ?? [];
            if (is_array($folders)) {
                foreach ($folders as $folder) {
                    if (!is_array($folder)) {
                        continue;
                    }
                    $files[] = [
                        'ID' => (string) ($folder['folderkey'] ?? ''),
                        'Name' => (string) ($folder['name'] ?? ''),
                        'Size' => 0,
                        'CreatedUTC' => (string) ($folder['created_utc'] ?? ''),
                        'IsFolder' => true,
                    ];
                }
            }
            $items = $filesResp['response']['folder_content']['files'] ?? [];
            if (is_array($items)) {
                foreach ($items as $file) {
                    if (!is_array($file)) {
                        continue;
                    }
                    $files[] = [
                        'ID' => (string) ($file['quickkey'] ?? ''),
                        'Name' => (string) ($file['filename'] ?? ''),
                        'Size' => (int) (string) ($file['size'] ?? '0'),
                        'CreatedUTC' => (string) ($file['created_utc'] ?? ''),
                        'IsFolder' => false,
                    ];
                }
            }
            $moreFolders = (string) ($foldersResp['response']['folder_content']['more_chunks'] ?? '');
            $moreFiles = (string) ($filesResp['response']['folder_content']['more_chunks'] ?? '');
            $hasMore = $moreFolders === 'yes' || $moreFiles === 'yes';
            $chunkNumber++;
            if ($chunkNumber > 10000) {
                break;
            }
        }
        return $files;
    }

    /** @return array<string,mixed> */
    private function getFolderContentByType(string $folderKey, string $contentType, int $chunkNumber): array
    {
        $data = [
            'session_token' => $this->sessionToken,
            'response_format' => 'json',
            'folder_key' => $folderKey,
            'content_type' => $contentType,
            'chunk' => (string) $chunkNumber,
            'chunk_size' => (string) $this->chunkSize,
            'details' => 'yes',
            'order_direction' => $this->orderDirection,
            'order_by' => $this->orderBy,
            'filter' => '',
        ];
        $resp = $this->postForm('/folder/get_content.php', $data);
        $this->checkResult($resp);
        return $resp;
    }

    /** @param array<string,mixed> $resp */
    private function checkResult(array $resp): void
    {
        $result = (string) ($resp['response']['result'] ?? '');
        if ($result !== 'Success') {
            throw new \RuntimeException('MediaFire API error: ' . $result);
        }
    }

    /** @param array<string,mixed> $f */
    private function fileToObj(array $f, string $internalPath = ''): Obj
    {
        $o = new Obj();
        $id = (string) ($f['ID'] ?? '');
        $o->id = $id;
        $o->name = (string) ($f['Name'] ?? '');
        $o->size = (int) ($f['Size'] ?? 0);
        $o->isDir = (bool) ($f['IsFolder'] ?? false);
        $created = Util::parseTime($f['CreatedUTC'] ?? '');
        $o->modified = $created;
        $o->created = $created;
        if (!$o->isDir && $id !== '') {
            $o->thumb = $this->hostBase . '/convkey/acaa/' . $id . '3g.jpg';
        }
        $o->path = $internalPath;
        $o->provider = 'MediaFire';
        return $o;
    }

    /** @param array<string,mixed> $raw */
    private function rawFileToObj(array $raw, string $internalPath = ''): Obj
    {
        $id = (string) ($raw['quickkey'] ?? ($raw['ID'] ?? ($raw['quick_key'] ?? '')));
        $name = (string) ($raw['filename'] ?? ($raw['Name'] ?? ($raw['name'] ?? '')));
        $size = (int) (string) ($raw['size'] ?? ($raw['Size'] ?? '0'));
        $created = (string) ($raw['created_utc'] ?? ($raw['CreatedUTC'] ?? ($raw['created'] ?? '')));
        $isDir = false;
        if (array_key_exists('is_folder', $raw)) {
            $isDir = self::toBool($raw['is_folder'], false);
        } elseif (array_key_exists('IsFolder', $raw)) {
            $isDir = (bool) $raw['IsFolder'];
        } elseif (array_key_exists('kind', $raw)) {
            $isDir = str_starts_with((string) $raw['kind'], 'folder');
        }
        return $this->fileToObj([
            'ID' => $id,
            'Name' => $name,
            'Size' => $size,
            'CreatedUTC' => $created,
            'IsFolder' => $isDir,
        ], $internalPath);
    }

    // ------------------------------------------------------------------
    // Authentication
    // ------------------------------------------------------------------

    private function getSessionToken(): string
    {
        $this->rateWait();
        $url = $this->hostBase . '/application/get_session_token.php';
        $headers = [
            'Accept' => '*/*',
            'Accept-Encoding' => 'gzip',
            'Accept-Language' => 'en-US,en;q=0.9',
            'Content-Length' => '0',
            'Cookie' => $this->cookie,
            'DNT' => '1',
            'Origin' => $this->hostBase,
            'Priority' => 'u=1, i',
            'Referer' => $this->hostBase . '/',
            'Sec-Ch-Ua' => $this->secChUa,
            'Sec-Ch-Ua-Mobile' => '?0',
            'Sec-Ch-Ua-Platform' => $this->secChUaPlatform,
            'Sec-Fetch-Dest' => 'empty',
            'Sec-Fetch-Mode' => 'cors',
            'Sec-Fetch-Site' => 'same-site',
            'User-Agent' => $this->userAgent,
        ];
        $res = Http::request('POST', $url, null, $headers, ['timeout' => 60, 'follow' => true]);
        if ($res['status'] !== 200) {
            throw new \RuntimeException('getSessionToken :: failed to get session token, status code: ' . $res['status']);
        }
        if (!is_array($res['json'])) {
            throw new \RuntimeException('invalid session token response');
        }
        $token = (string) ($res['json']['response']['session_token'] ?? '');
        if ($token === '') {
            throw new \RuntimeException('empty session token received');
        }
        $cookieHeader = (string) ($res['headers']['set-cookie'] ?? '');
        if ($cookieHeader !== '') {
            $cookieMap = [];
            foreach (preg_split('/\r?\n/', $cookieHeader) ?: [] as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $first = explode(';', $line, 2)[0];
                $pos = strpos($first, '=');
                if ($pos === false) {
                    continue;
                }
                $name = trim(substr($first, 0, $pos));
                $val = trim(substr($first, $pos + 1));
                if ($name !== '') {
                    $cookieMap[$name] = $val;
                }
            }
            if ($cookieMap !== []) {
                $cookies = [];
                foreach ($cookieMap as $name => $value) {
                    $cookies[] = $name . '=' . $value;
                }
                $this->cookie = implode('; ', $cookies);
            }
        }
        $this->sessionToken = $token;
        $this->persistState();
        return $this->sessionToken;
    }

    private function renewToken(): void
    {
        $data = [
            'session_token' => $this->sessionToken,
            'response_format' => 'json',
        ];
        try {
            $resp = $this->postForm('/user/renew_session_token.php', $data);
        } catch (\Throwable $e) {
            throw new \RuntimeException('failed to renew token: ' . $e->getMessage());
        }
        $result = (string) ($resp['response']['result'] ?? '');
        if ($result !== 'Success') {
            throw new \RuntimeException('MediaFire token renewal failed: ' . $result);
        }
        $this->sessionToken = (string) ($resp['response']['session_token'] ?? '');
        $this->persistState();
    }

    // ------------------------------------------------------------------
    // API plumbing
    // ------------------------------------------------------------------

    /**
     * @param array<string,string> $params
     * @return array<string,mixed>
     */
    private function apiRequest(string $method, string $endpoint, array $params): array
    {
        $this->rateWait();
        $headers = [
            'Cookie' => $this->cookie,
            'User-Agent' => $this->userAgent,
            'Origin' => $this->appBase,
            'Referer' => $this->appBase . '/',
        ];
        $url = $this->apiBase . $endpoint;
        $opts = ['timeout' => 300, 'follow' => true];
        if ($method === 'GET') {
            $url .= '?' . http_build_query($params);
            $res = Http::request('GET', $url, null, $headers, $opts);
        } elseif ($method === 'POST') {
            $headers['Content-Type'] = 'application/x-www-form-urlencoded';
            $opts['form_urlencoded'] = true;
            $res = Http::request('POST', $url, $params, $headers, $opts);
        } else {
            throw new \RuntimeException('unsupported HTTP method: ' . $method);
        }
        if (!is_array($res['json'])) {
            throw new \RuntimeException('MediaFire API error: invalid response (status ' . $res['status'] . ')');
        }
        return $res['json'];
    }

    /**
     * @param array<string,string> $data
     * @return array<string,mixed>
     */
    private function postForm(string $endpoint, array $data): array
    {
        return $this->apiRequest('POST', $endpoint, $data);
    }

    /**
     * @param array<string,string> $query
     * @return array<string,mixed>
     */
    private function getForm(string $endpoint, array $query): array
    {
        return $this->apiRequest('GET', $endpoint, $query);
    }

    private function rootKey(): string
    {
        if ($this->rootFolder === '/') {
            return '';
        }
        if ($this->cachedRootKey !== null) {
            return $this->cachedRootKey;
        }
        $key = '';
        foreach (explode('/', trim($this->rootFolder, '/')) as $seg) {
            if ($seg === '') {
                continue;
            }
            $found = null;
            foreach ($this->getFiles($key) as $item) {
                if (!empty($item['IsFolder']) && $item['Name'] === $seg) {
                    $found = (string) $item['ID'];
                    break;
                }
            }
            if ($found === null) {
                throw new \RuntimeException('object not found');
            }
            $key = $found;
        }
        $this->cachedRootKey = $key;
        return $key;
    }

    private function resolveFolderKey(string $internalPath): string
    {
        $internalPath = Path::fixAndClean('/' . ltrim($internalPath, '/'));
        if ($internalPath === '/') {
            return $this->rootKey();
        }
        if (isset($this->keyCache[$internalPath])) {
            return $this->keyCache[$internalPath];
        }
        $parentKey = $this->resolveFolderKey(Path::dir($internalPath));
        $name = Path::base($internalPath);
        foreach ($this->getFiles($parentKey) as $item) {
            if (!empty($item['IsFolder']) && $item['Name'] === $name) {
                $this->keyCache[$internalPath] = (string) $item['ID'];
                return $this->keyCache[$internalPath];
            }
        }
        throw new \RuntimeException('object not found');
    }

    /** @param array<string,mixed> $rawFile */
    private function getExistingFileInfo(string $fileHash, string $filename, string $folderKey): Obj
    {
        try {
            return $this->getFileByHash($fileHash);
        } catch (\Throwable) {
        }
        foreach ($this->getFiles($folderKey) as $file) {
            if (!$file['IsFolder'] && $file['Name'] === $filename) {
                return $this->fileToObj($file);
            }
        }
        throw new \RuntimeException('existing file not found');
    }

    private function getFileByHash(string $hash): Obj
    {
        $data = [
            'session_token' => $this->sessionToken,
            'response_format' => 'json',
            'hash' => $hash,
        ];
        $resp = $this->postForm('/file/get_info.php', $data);
        $result = (string) ($resp['response']['result'] ?? '');
        if ($result !== 'Success') {
            throw new \RuntimeException('MediaFire file search failed: ' . $result);
        }
        $infos = $resp['response']['file_info'] ?? [];
        if (!is_array($infos) || $infos === []) {
            throw new \RuntimeException('file not found by hash');
        }
        $first = null;
        foreach ($infos as $info) {
            if (is_array($info)) {
                $first = $info;
                break;
            }
        }
        if ($first === null) {
            throw new \RuntimeException('file not found by hash');
        }
        return $this->rawFileToObj($first);
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    /** @return array<int,Obj> */
    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $key = $this->resolveFolderKey($dir);
        $out = [];
        foreach ($this->getFiles($key) as $f) {
            $name = (string) ($f['Name'] ?? '');
            if ($name === '') {
                continue;
            }
            $out[] = $this->fileToObj($f, Path::join($dir, $name));
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $o = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $o->id = $this->rootKey();
            $o->provider = 'MediaFire';
            return $o;
        }
        $parentKey = $this->resolveFolderKey(Path::dir($path));
        $name = Path::base($path);
        foreach ($this->getFiles($parentKey) as $f) {
            if ((string) ($f['Name'] ?? '') === $name) {
                return $this->fileToObj($f, $path);
            }
        }
        throw new \RuntimeException('object not found');
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $id = $file->id;
        if ($id === '') {
            $resolved = $this->get($path);
            $id = $resolved->id;
        }
        if ($id === '') {
            throw new \RuntimeException('missing file id');
        }
        $downloadUrl = $this->getDirectDownloadLink($id);
        if ($downloadUrl === '') {
            throw new \RuntimeException('empty download link');
        }
        $res = Http::request('HEAD', $downloadUrl, null, [], [
            'follow' => false,
            'timeout' => 60,
            'user_agent' => $this->userAgent,
        ]);
        if ($res['status'] === 302) {
            $location = (string) ($res['headers']['location'] ?? '');
            if ($location !== '') {
                $downloadUrl = $location;
            }
        }
        return [
            'kind' => 'remote',
            'url' => $downloadUrl,
            'headers' => [
                'Origin' => $this->appBase,
                'Referer' => $this->appBase . '/',
                'sec-ch-ua' => $this->secChUa,
                'sec-ch-ua-platform' => $this->secChUaPlatform,
                'User-Agent' => $this->userAgent,
            ],
            'contentLength' => $file->size,
        ];
    }

    private function getDirectDownloadLink(string $fileId): string
    {
        $data = [
            'session_token' => $this->sessionToken,
            'quick_key' => $fileId,
            'link_type' => 'direct_download',
            'response_format' => 'json',
        ];
        $resp = $this->getForm('/file/get_links.php', $data);
        $this->checkResult($resp);
        $links = $resp['response']['links'] ?? [];
        if (!is_array($links) || $links === []) {
            throw new \RuntimeException('no download links found');
        }
        $first = null;
        foreach ($links as $link) {
            if (is_array($link)) {
                $first = $link;
                break;
            }
        }
        if ($first === null) {
            throw new \RuntimeException('no download links found');
        }
        return (string) ($first['direct_download'] ?? '');
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $parentKey = $this->resolveFolderKey($parentDir);
        $data = [
            'session_token' => $this->sessionToken,
            'response_format' => 'json',
            'parent_key' => $parentKey,
            'foldername' => $name,
        ];
        $resp = $this->postForm('/folder/create.php', $data);
        $this->checkResult($resp);
        $this->clearCache();
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $srcObj = $this->get($srcPath);
        $dstKey = $this->resolveFolderKey($dstDir);
        if ($srcObj->isDir) {
            $endpoint = '/folder/move.php';
            $data = [
                'session_token' => $this->sessionToken,
                'response_format' => 'json',
                'folder_key_src' => $srcObj->id,
                'folder_key_dst' => $dstKey,
            ];
        } else {
            $endpoint = '/file/move.php';
            $data = [
                'session_token' => $this->sessionToken,
                'response_format' => 'json',
                'quick_key' => $srcObj->id,
                'folder_key' => $dstKey,
            ];
        }
        $resp = $this->postForm($endpoint, $data);
        $this->checkResult($resp);
        $base = Path::base($srcPath);
        $this->clearCache();
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $srcObj = $this->get($path);
        if ($srcObj->isDir) {
            $endpoint = '/folder/update.php';
            $data = [
                'session_token' => $this->sessionToken,
                'response_format' => 'json',
                'folder_key' => $srcObj->id,
                'foldername' => $newName,
            ];
        } else {
            $endpoint = '/file/update.php';
            $data = [
                'session_token' => $this->sessionToken,
                'response_format' => 'json',
                'quick_key' => $srcObj->id,
                'filename' => $newName,
            ];
        }
        $resp = $this->postForm($endpoint, $data);
        $this->checkResult($resp);
        $this->clearCache();
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $srcObj = $this->get($srcPath);
        $dstKey = $this->resolveFolderKey($dstDir);
        if ($srcObj->isDir) {
            $endpoint = '/folder/copy.php';
            $data = [
                'session_token' => $this->sessionToken,
                'response_format' => 'json',
                'folder_key_src' => $srcObj->id,
                'folder_key_dst' => $dstKey,
            ];
        } else {
            $endpoint = '/file/copy.php';
            $data = [
                'session_token' => $this->sessionToken,
                'response_format' => 'json',
                'quick_key' => $srcObj->id,
                'folder_key' => $dstKey,
            ];
        }
        $resp = $this->postForm($endpoint, $data);
        $this->checkResult($resp);
        $base = Path::base($srcPath);
        $this->clearCache();
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $obj = $this->get($path);
        $dir = $isDir || $obj->isDir;
        if ($dir) {
            $endpoint = '/folder/delete.php';
            $data = [
                'session_token' => $this->sessionToken,
                'response_format' => 'json',
                'folder_key' => $obj->id,
            ];
        } else {
            $endpoint = '/file/delete.php';
            $data = [
                'session_token' => $this->sessionToken,
                'response_format' => 'json',
                'quick_key' => $obj->id,
            ];
        }
        $resp = $this->postForm($endpoint, $data);
        $this->checkResult($resp);
        $this->clearCache();
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        clearstatcache(true, $sourceFile);
        $size = (int) filesize($sourceFile);
        $hash = hash_file('sha256', $sourceFile);
        if ($hash === false) {
            throw new \RuntimeException('failed to hash upload file');
        }
        $dstKey = $this->resolveFolderKey($dstDir);
        $targetPath = Path::fixAndClean(Path::join($dstDir, $name));
        $checkpoint = UploadCheckpoint::forUpload('mediafire', $this->storage, $targetPath, $size, $hash);
        $saved = $checkpoint->load();
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $resumed = false;
            $checkResp = $this->uploadCheck($name, $size, $hash, $dstKey);
            $cr = is_array($checkResp['response'] ?? null) ? $checkResp['response'] : [];
            if (($cr['hash_exists'] ?? '') === 'yes' && ($cr['in_account'] ?? '') === 'yes') {
                try {
                    $existing = $this->getExistingFileInfo($hash, $name, $dstKey);
                    if ($existing instanceof Obj) {
                        $checkpoint->delete();
                        return;
                    }
                } catch (\Throwable) {
                }
            }
            $resumable = is_array($cr['resumable_upload'] ?? null) ? $cr['resumable_upload'] : [];
            if (($resumable['all_units_ready'] ?? '') === 'yes') {
                $this->pollUpload((string) ($resumable['upload_key'] ?? ''));
                $checkpoint->delete();
                $this->clearCache();
                return;
            }
            $serverKey = (string) ($resumable['upload_key'] ?? '');
            $serverUnitSize = (int) (string) ($resumable['unit_size'] ?? '0');
            $serverNumUnits = (int) (string) ($resumable['number_of_units'] ?? '0');
            $words = [];
            foreach ((array) ($resumable['bitmap']['words'] ?? []) as $w) {
                $words[] = (int) (string) $w;
            }
            $state = [
                'upload_key' => $serverKey,
                'unit_size' => $serverUnitSize,
                'total_units' => $serverNumUnits,
                'file_size' => $size,
                'hash' => $hash,
                'done_parts' => [],
            ];
            if ($attempt === 1 && is_array($saved)) {
                $savedKey = trim((string) ($saved['upload_key'] ?? ''));
                $savedUnitSize = (int) ($saved['unit_size'] ?? 0);
                $savedNumUnits = (int) ($saved['total_units'] ?? 0);
                $savedValid = $savedKey !== ''
                    && (int) ($saved['file_size'] ?? -1) === $size
                    && strtolower((string) ($saved['hash'] ?? '')) === strtolower($hash)
                    && $savedUnitSize > 0
                    && $savedNumUnits > 0
                    && ($serverUnitSize === 0 || $serverUnitSize === $savedUnitSize)
                    && ($serverNumUnits === 0 || $serverNumUnits === $savedNumUnits)
                    && !UploadCheckpoint::isSessionExpired($saved);
                if ($savedValid) {
                    $resumed = true;
                    $state['upload_key'] = $savedKey;
                    $state['unit_size'] = $savedUnitSize;
                    $state['total_units'] = $savedNumUnits;
                    foreach (UploadCheckpoint::partsFromState($saved) as $n) {
                        $state = UploadCheckpoint::markPartDone($state, $n);
                    }
                    if ($savedKey === $serverKey) {
                        for ($u = 0; $u < $savedNumUnits; $u++) {
                            if ($this->isUnitUploaded($words, $u)) {
                                $state = UploadCheckpoint::markPartDone($state, $u + 1);
                            }
                        }
                    }
                } else {
                    $checkpoint->delete();
                }
            }
            if (!$resumed) {
                for ($u = 0; $u < $serverNumUnits; $u++) {
                    if ($this->isUnitUploaded($words, $u)) {
                        $state = UploadCheckpoint::markPartDone($state, $u + 1);
                    }
                }
            }
            $uploadKey = (string) $state['upload_key'];
            $unitSize = (int) $state['unit_size'];
            $numUnits = (int) $state['total_units'];
            if ($uploadKey === '' || $unitSize <= 0 || $numUnits <= 0) {
                if ($resumed) {
                    $checkpoint->delete();
                    $saved = null;
                    continue;
                }
                $this->pollUpload($uploadKey);
                $checkpoint->delete();
                $this->clearCache();
                return;
            }
            $checkpoint->save($state);
            try {
                $pollKey = $this->uploadUnits(
                    $sourceFile,
                    $uploadKey,
                    $unitSize,
                    $numUnits,
                    $name,
                    $hash,
                    $dstKey,
                    $checkpoint,
                    $state
                );
                $this->pollUpload($pollKey);
                $checkpoint->delete();
                $this->clearCache();
                return;
            } catch (\Throwable $e) {
                if ($resumed && $attempt === 1) {
                    $checkpoint->delete();
                    $saved = null;
                    continue;
                }
                throw $e;
            }
        }
        throw new \RuntimeException('MediaFire upload failed');
    }

    /** @return array<string,mixed> */
    private function uploadCheck(string $filename, int $filesize, string $fileHash, string $folderKey): array
    {
        try {
            $actionToken = $this->getActionToken();
        } catch (\Throwable $e) {
            throw new \RuntimeException('failed to get action token: ' . $e->getMessage());
        }
        $data = [
            'session_token' => $actionToken,
            'filename' => $filename,
            'size' => (string) $filesize,
            'hash' => $fileHash,
            'folder_key' => $folderKey,
            'resumable' => 'yes',
            'response_format' => 'json',
        ];
        $resp = $this->postForm('/upload/check.php', $data);
        $this->checkResult($resp);
        return $resp;
    }

    /**
     * @param array<string,mixed> $state
     */
    private function uploadUnits(
        string $sourceFile,
        string $uploadKey,
        int $unitSize,
        int $numUnits,
        string $filename,
        string $fileHash,
        string $folderKey,
        UploadCheckpoint $checkpoint,
        array &$state
    ): string {
        if ($unitSize <= 0 || $numUnits <= 0) {
            return $uploadKey;
        }
        clearstatcache(true, $sourceFile);
        $fileSize = (int) filesize($sourceFile);
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        $finalUploadKey = $uploadKey;
        try {
            for ($unitId = 0; $unitId < $numUnits; $unitId++) {
                $start = $unitId * $unitSize;
                $size = min($unitSize, max(0, $fileSize - $start));
                if (UploadCheckpoint::isPartDone($state, $unitId + 1)) {
                    continue;
                }
                if (fseek($fh, $start) !== 0) {
                    throw new \RuntimeException('failed to seek upload file');
                }
                $data = $size > 0 ? fread($fh, $size) : '';
                if ($data === false || strlen($data) !== $size) {
                    throw new \RuntimeException('failed to read upload unit');
                }
                $unitHash = hash('sha256', $data);
                $lastErr = 'unknown error';
                $ok = false;
                for ($attempt = 0; $attempt < 3; $attempt++) {
                    try {
                        $actionToken = $this->getActionToken();
                        $this->rateWait();
                        $query = http_build_query([
                            'folder_key' => $folderKey,
                            'response_format' => 'json',
                            'session_token' => $actionToken,
                            'key' => $uploadKey,
                        ]);
                        $url = $this->apiBase . '/upload/resumable.php?' . $query;
                        $headers = [
                            'x-filehash' => $fileHash,
                            'x-filesize' => (string) $fileSize,
                            'x-unit-id' => (string) $unitId,
                            'x-unit-size' => (string) $size,
                            'x-unit-hash' => $unitHash,
                            'x-filename' => $filename,
                            'Content-Type' => 'application/octet-stream',
                        ];
                        $res = Http::request('POST', $url, $data, $headers, ['timeout' => 600, 'follow' => true]);
                        if (!is_array($res['json'])) {
                            throw new \RuntimeException('failed to parse response');
                        }
                        if ($res['status'] !== 200) {
                            throw new \RuntimeException('resumable upload failed with status ' . $res['status']);
                        }
                        $key = (string) ($res['json']['response']['doupload']['key'] ?? '');
                        $finalUploadKey = $key !== '' ? $key : $finalUploadKey;
                        $ok = true;
                        break;
                    } catch (\Throwable $e) {
                        $lastErr = $e->getMessage();
                        if ($attempt < 2) {
                            usleep(1_000_000);
                        }
                    }
                }
                if (!$ok) {
                    throw new \RuntimeException('resumable upload unit ' . $unitId . ' failed: ' . $lastErr);
                }
                $state = UploadCheckpoint::markPartDone($state, $unitId + 1);
                $checkpoint->save($state);
            }
        } finally {
            fclose($fh);
        }
        return $finalUploadKey;
    }

    /** @param array<int,int> $words */
    private function isUnitUploaded(array $words, int $unitId): bool
    {
        $wordIndex = intdiv($unitId, 16);
        $bitIndex = $unitId % 16;
        if ($wordIndex >= count($words)) {
            return false;
        }
        return (($words[$wordIndex] >> $bitIndex) & 1) === 1;
    }

    private function getActionToken(): string
    {
        if ($this->actionToken !== '') {
            return $this->actionToken;
        }
        $data = [
            'type' => 'upload',
            'lifespan' => '1440',
            'response_format' => 'json',
            'session_token' => $this->sessionToken,
        ];
        $resp = $this->postForm('/user/get_action_token.php', $data);
        $result = (string) ($resp['response']['result'] ?? '');
        if ($result !== 'Success') {
            throw new \RuntimeException('MediaFire action token failed: ' . $result);
        }
        return (string) ($resp['response']['action_token'] ?? '');
    }

    /** @return array<string,mixed> */
    private function pollUpload(string $key): array
    {
        try {
            $actionToken = $this->getActionToken();
        } catch (\Throwable $e) {
            throw new \RuntimeException('failed to get action token: ' . $e->getMessage());
        }
        $data = [
            'key' => $key,
            'response_format' => 'json',
            'session_token' => $actionToken,
        ];
        $resp = $this->postForm('/upload/poll_upload.php', $data);
        $this->checkResult($resp);
        $doupload = $resp['response']['doupload'] ?? [];
        return is_array($doupload) ? $doupload : [];
    }

    public function details(): ?array
    {
        try {
            $data = [
                'session_token' => $this->sessionToken,
                'response_format' => 'json',
            ];
            $resp = $this->postForm('/user/get_info.php', $data);
            $ui = is_array($resp['response']['user_info'] ?? null) ? $resp['response']['user_info'] : [];
            $usedStr = (string) ($ui['used_storage_size'] ?? '');
            $totalStr = (string) ($ui['storage_limit'] ?? '');
            if (!is_numeric($usedStr) || !is_numeric($totalStr)) {
                return null;
            }
            $used = (int) $usedStr;
            $total = (int) $totalStr;
            return ['total_space' => $total, 'used_space' => $used, 'free_space' => max(0, $total - $used)];
        } catch (\Throwable) {
            return null;
        }
    }
}
