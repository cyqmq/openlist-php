<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\UploadCheckpoint;
use OpenList\Support\Util;

/**
 * Port of drivers/onedrive_app: app-only (client_credentials) Microsoft
 * Graph driver for a user's OneDrive or a SharePoint site's default library.
 *
 * Supports token acquisition/refresh retry, SharePoint site id normalization
 * and resolution, paginated listing, links with CustomHost rewrite, mkdir,
 * move/rename/copy/delete, small uploads and chunked upload sessions.
 */
final class OnedriveAppDriver extends AbstractDriver
{
    private const HOSTS = [
        'global' => ['https://login.microsoftonline.com', 'https://graph.microsoft.com'],
        'cn' => ['https://login.chinacloudapi.cn', 'https://microsoftgraph.chinacloudapi.cn'],
        'us' => ['https://login.microsoftonline.us', 'https://graph.microsoft.us'],
        'de' => ['https://login.microsoftonline.de', 'https://graph.microsoft.de'],
    ];

    private string $rootFolder = '/';
    private string $region = 'global';
    private string $oauthBase = 'https://login.microsoftonline.com';
    private string $apiBase = 'https://graph.microsoft.com';
    private string $clientId = '';
    private string $clientSecret = '';
    private string $tenantId = '';
    private string $email = '';
    private bool $isSharepoint = false;
    private string $siteId = '';
    private int $chunkSize = 5;
    private string $customHost = '';
    private bool $disableDiskUsage = false;
    private bool $enableDirectUpload = false;
    private string $accessToken = '';

    public static function info(): array
    {
        return self::metaInfo('OnedriveAPP');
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

    public static function normalizeSiteID(string $siteId): string
    {
        $siteId = trim($siteId);
        if ($siteId === '') {
            return '';
        }
        $host = '';
        $path = '';
        if (str_starts_with($siteId, 'https://') || str_starts_with($siteId, 'http://')) {
            $u = @parse_url($siteId);
            if (!is_array($u) || empty($u['host'])) {
                return $siteId;
            }
            $host = (string) $u['host'] . (isset($u['port']) ? ':' . $u['port'] : '');
            $path = (string) ($u['path'] ?? '');
        } elseif (str_contains($siteId, ':/')) {
            [$host, $path] = explode(':/', $siteId, 2);
        } else {
            return rtrim($siteId, '/');
        }
        $path = trim($path, '/:');
        if ($path !== '') {
            return $host . ':/' . $path . ':';
        }
        return $host;
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();
        $this->rootFolder = Path::fixAndClean((string) ($this->addition['root_folder_path'] ?? '/'));
        $region = trim((string) ($this->addition['region'] ?? 'global'));
        $this->region = in_array($region, ['global', 'cn', 'us', 'de'], true) ? $region : 'global';
        [$this->oauthBase, $this->apiBase] = self::HOSTS[$this->region];
        $apiOverride = trim((string) ($this->addition['api_base'] ?? ''));
        if ($apiOverride !== '') {
            $this->apiBase = rtrim($apiOverride, '/');
        }
        $oauthOverride = trim((string) ($this->addition['oauth_base'] ?? ''));
        if ($oauthOverride !== '') {
            $this->oauthBase = rtrim($oauthOverride, '/');
        }
        $this->clientId = trim((string) ($this->addition['client_id'] ?? ''));
        $this->clientSecret = trim((string) ($this->addition['client_secret'] ?? ''));
        $this->tenantId = trim((string) ($this->addition['tenant_id'] ?? ''));
        $this->email = trim((string) ($this->addition['email'] ?? ''));
        $this->isSharepoint = self::toBool($this->addition['is_sharepoint'] ?? null, false);
        $this->siteId = trim((string) ($this->addition['site_id'] ?? ''));
        $chunk = (int) ($this->addition['chunk_size'] ?? 5);
        $this->chunkSize = $chunk > 0 ? $chunk : 5;
        $this->customHost = trim((string) ($this->addition['custom_host'] ?? ''));
        $this->disableDiskUsage = self::toBool($this->addition['disable_disk_usage'] ?? null, false);
        $this->enableDirectUpload = self::toBool($this->addition['enable_direct_upload'] ?? null, false);

        if ($this->isSharepoint && $this->siteId === '') {
            throw new \RuntimeException('site_id is required when is_sharepoint is enabled');
        }
        if (!$this->isSharepoint && $this->email === '') {
            throw new \RuntimeException('email is required when is_sharepoint is disabled');
        }
        if ($this->isSharepoint) {
            $this->siteId = self::normalizeSiteID($this->siteId);
        }
        $this->fetchAccessToken();
        if ($this->isSharepoint) {
            $this->resolveSiteID();
        }
    }

    /** @return array{status:int,headers:array<string,string>,body:string,json:mixed,error:string} */
    private function rawHttp(string $method, string $url, ?string $body = null, array $headers = [], ?string $uploadFile = null, bool $follow = true): array
    {
        $opts = ['timeout' => 300, 'follow' => $follow];
        if ($uploadFile !== null) {
            $opts['upload_file'] = $uploadFile;
            $opts['in_filesize'] = (int) filesize($uploadFile);
            $opts['timeout'] = 0;
        }
        $res = Http::request($method, $url, $uploadFile !== null ? null : $body, $headers, $opts);
        $json = $res['json'];
        if ($json === null && $res['body'] !== '') {
            $d = json_decode((string) $res['body'], true);
            if (is_array($d)) {
                $json = $d;
            }
        }
        $res['json'] = $json;
        return $res;
    }

    private function fetchAccessToken(): void
    {
        $last = null;
        for ($i = 0; $i < 3; $i++) {
            try {
                $this->fetchAccessTokenOnce();
                return;
            } catch (\Throwable $e) {
                $last = $e;
            }
        }
        throw $last ?? new \RuntimeException('failed to get access token');
    }

    private function fetchAccessTokenOnce(): void
    {
        $url = $this->oauthBase . '/' . $this->tenantId . '/oauth2/token';
        $form = http_build_query([
            'grant_type' => 'client_credentials',
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'resource' => $this->apiBase . '/',
            'scope' => $this->apiBase . '/.default',
        ], '', '&', PHP_QUERY_RFC3986);
        $res = $this->rawHttp('POST', $url, $form, [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Accept' => 'application/json',
        ]);
        $json = is_array($res['json']) ? $res['json'] : [];
        if (!empty($json['error'])) {
            throw new \RuntimeException((string) ($json['error_description'] ?? $json['error']));
        }
        $token = trim((string) ($json['access_token'] ?? ''));
        if ($token === '') {
            throw new \RuntimeException('empty token');
        }
        $this->accessToken = $token;
    }

    private function resolveSiteID(): void
    {
        $site = self::normalizeSiteID($this->siteId);
        if (str_contains($site, ',')) {
            $this->siteId = $site;
            return;
        }
        $url = $this->apiBase . '/v1.0/sites/' . $site . '?$select=id';
        $res = $this->apiRequest($url, 'GET');
        $id = (string) ($res['id'] ?? '');
        if ($id === '') {
            throw new \RuntimeException('failed to resolve sharepoint site "' . $this->siteId . '"');
        }
        $this->siteId = $id;
    }

    private function getMetaUrl(bool $auth, string $path): string
    {
        if ($auth) {
            return $this->oauthBase;
        }
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $encoded = Path::encodePath($path);
        if ($this->isSharepoint) {
            $base = $this->apiBase . '/v1.0/sites/' . self::normalizeSiteID($this->siteId) . '/drive/root';
        } else {
            $base = $this->apiBase . '/v1.0/users/' . $this->email . '/drive/root';
        }
        if ($path === '/' || $path === '\\') {
            return $base;
        }
        return $base . ':' . $encoded . ':';
    }

    /**
     * @param array<string,mixed>|null $jsonBody
     * @param array<int,string> $extraHeaders
     * @return array<string,mixed>
     */
    private function apiRequest(string $url, string $method, ?array $jsonBody = null, ?string $uploadFile = null, ?string $rawBody = null, array $extraHeaders = [], bool $retried = false): array
    {
        $headers = array_merge([
            'Authorization: Bearer ' . $this->accessToken,
            'Accept: application/json',
        ], $extraHeaders);
        $body = null;
        $upload = null;
        if ($jsonBody !== null) {
            $body = (string) json_encode($jsonBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
        } elseif ($uploadFile !== null) {
            $upload = $uploadFile;
            if (!self::hasHeader($headers, 'content-type')) {
                $headers[] = 'Content-Type: application/octet-stream';
            }
        } elseif ($rawBody !== null) {
            $body = $rawBody;
        }
        $res = $this->rawHttp($method, $url, $body, $headers, $upload);
        $json = is_array($res['json']) ? $res['json'] : [];
        $err = is_array($json['error'] ?? null) ? $json['error'] : [];
        $code = (string) ($err['code'] ?? '');
        if ($code !== '') {
            if ($code === 'InvalidAuthenticationToken' && !$retried) {
                $this->fetchAccessToken();
                return $this->apiRequest($url, $method, $jsonBody, $uploadFile, $rawBody, $extraHeaders, true);
            }
            $msg = (string) ($err['message'] ?? '');
            throw new \RuntimeException($msg !== '' ? $msg : $code);
        }
        if ((int) $res['status'] >= 400) {
            throw new \RuntimeException('onedrive request failed, status: ' . $res['status'] . ($res['body'] !== '' ? ': ' . mb_substr((string) $res['body'], 0, 300) : ''));
        }
        return $json;
    }

    /** @param array<int,string> $headers */
    private static function hasHeader(array $headers, string $lowerName): bool
    {
        foreach ($headers as $h) {
            if (str_starts_with(strtolower($h), $lowerName . ':')) {
                return true;
            }
        }
        return false;
    }

    private function remotePath(string $actual): string
    {
        $actual = Path::fixAndClean('/' . ltrim($actual, '/'));
        if ($this->rootFolder === '/') {
            return $actual;
        }
        return $actual === '/' ? $this->rootFolder : Path::join($this->rootFolder, $actual);
    }

    /** @return array<string,mixed> */
    private function getFile(string $remote): array
    {
        $d = $this->apiRequest($this->getMetaUrl(false, $remote), 'GET');
        if (!isset($d['name'])) {
            throw new \RuntimeException('object not found');
        }
        return $d;
    }

    /** @param array<string,mixed> $f */
    private function fileToObj(array $f, string $internalPath): Obj
    {
        $obj = new Obj();
        $obj->id = (string) ($f['id'] ?? '');
        $obj->name = (string) ($f['name'] ?? Path::base($internalPath));
        $obj->size = (int) ($f['size'] ?? 0);
        $obj->isDir = !isset($f['file']) || $f['file'] === null;
        $obj->modified = Util::parseTime($f['lastModifiedDateTime'] ?? null);
        $obj->created = $obj->modified;
        $thumbs = $f['thumbnails'] ?? [];
        if (is_array($thumbs) && isset($thumbs[0]['medium']['url'])) {
            $obj->thumb = (string) $thumbs[0]['medium']['url'];
        }
        if (!empty($f['@microsoft.graph.downloadUrl'])) {
            $obj->url = (string) $f['@microsoft.graph.downloadUrl'];
        }
        $obj->path = $internalPath;
        $obj->provider = 'OnedriveAPP';
        return $obj;
    }

    /** @return array<int,array<string,mixed>> */
    private function getFiles(string $remote): array
    {
        $url = $this->getMetaUrl(false, $remote)
            . '/children?$top=1000&$expand=thumbnails($select=medium)&$select=id,name,size,lastModifiedDateTime,content.downloadUrl,file,parentReference';
        $out = [];
        for ($guard = 0; $guard < 10000; $guard++) {
            $data = $this->apiRequest($url, 'GET');
            foreach ((array) ($data['value'] ?? []) as $f) {
                if (is_array($f)) {
                    $out[] = $f;
                }
            }
            $next = trim((string) ($data['@odata.nextLink'] ?? ''));
            if ($next === '') {
                break;
            }
            $url = $next;
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $remote = $this->remotePath($dir);
        $out = [];
        foreach ($this->getFiles($remote) as $f) {
            $name = (string) ($f['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $out[] = $this->fileToObj($f, Path::join($dir, $name));
        }
        return $out;
    }

    public function exists(string $path): bool
    {
        try {
            $this->get($path);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = $this->rootFolder === '/' ? 'root' : (string) ($this->getFile($this->rootFolder)['id'] ?? 'root');
            $obj->path = '/';
            $obj->provider = 'OnedriveAPP';
            return $obj;
        }
        $remote = $this->remotePath($path);
        try {
            $f = $this->getFile($remote);
        } catch (\Throwable $e) {
            $m = strtolower($e->getMessage());
            if (str_contains($m, 'not found') || str_contains($m, 'itemnotfound')) {
                throw new \RuntimeException('object not found');
            }
            throw $e;
        }
        return $this->fileToObj($f, $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $remote = $this->remotePath($path);
        $f = $this->getFile($remote);
        if (!isset($f['file']) || $f['file'] === null) {
            throw new \RuntimeException('not file');
        }
        $url = (string) ($f['@microsoft.graph.downloadUrl'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('empty download url');
        }
        if ($this->customHost !== '') {
            $u = @parse_url($url);
            if (is_array($u) && isset($u['scheme'], $u['host'])) {
                $rebuilt = $u['scheme'] . '://' . $this->customHost;
                $rebuilt .= (isset($u['path']) ? $u['path'] : '');
                if (isset($u['query'])) {
                    $rebuilt .= '?' . $u['query'];
                }
                $url = $rebuilt;
            }
        }
        return ['kind' => 'redirect', 'url' => $url];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $parentRemote = $this->remotePath($parentDir);
        $url = $this->getMetaUrl(false, $parentRemote) . '/children';
        $this->apiRequest($url, 'POST', [
            'name' => $name,
            'folder' => new \stdClass(),
            '@microsoft.graph.conflictBehavior' => 'rename',
        ]);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $srcRemote = $this->remotePath($srcPath);
        $dstRemote = $this->remotePath($dstDir);
        $dst = $this->getFile($dstRemote);
        $name = $newName !== '' ? $newName : Path::base($srcPath);
        $this->apiRequest($this->getMetaUrl(false, $srcRemote), 'PATCH', [
            'parentReference' => ['id' => (string) ($dst['id'] ?? '')],
            'name' => $name,
        ]);
    }

    public function rename(string $path, string $newName): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $remote = $this->remotePath($path);
        $parentRemote = Path::dir($remote);
        $parent = $this->getFile($parentRemote);
        $this->apiRequest($this->getMetaUrl(false, $remote), 'PATCH', [
            'parentReference' => ['id' => (string) ($parent['id'] ?? 'root')],
            'name' => $newName,
        ]);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $srcRemote = $this->remotePath($srcPath);
        $dstRemote = $this->remotePath($dstDir);
        $dst = $this->getFile($dstRemote);
        $parentRef = is_array($dst['parentReference'] ?? null) ? $dst['parentReference'] : [];
        $driveId = (string) ($parentRef['driveId'] ?? '');
        $name = $newName !== '' ? $newName : Path::base($srcPath);
        $this->apiRequest($this->getMetaUrl(false, $srcRemote) . '/copy', 'POST', [
            'parentReference' => [
                'driveId' => $driveId,
                'id' => (string) ($dst['id'] ?? ''),
            ],
            'name' => $name,
        ]);
    }

    public function remove(string $path, bool $isDir): void
    {
        $remote = $this->remotePath(Path::fixAndClean('/' . ltrim($path, '/')));
        $this->apiRequest($this->getMetaUrl(false, $remote), 'DELETE');
    }

    private function upSmall(string $remote, string $sourceFile): void
    {
        $url = $this->getMetaUrl(false, $remote) . '/content';
        $this->apiRequest($url, 'PUT', null, $sourceFile);
    }

    private function upBig(string $remote, string $sourceFile, int $size, string $targetPath): void
    {
        $contentHash = (string) md5_file($sourceFile);
        $checkpoint = UploadCheckpoint::forUpload(
            'onedrive_app',
            $this->storage,
            $targetPath,
            $size,
            $contentHash
        );
        $saved = $checkpoint->load();
        $chunk = max(1, $this->chunkSize) * 1024 * 1024;
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $resumed = false;
            $uploadUrl = '';
            $expiresAt = 0;
            $offset = 0;
            if ($attempt === 1 && is_array($saved)) {
                $candidateUrl = trim((string) ($saved['upload_url'] ?? ''));
                $savedOffset = UploadCheckpoint::offsetFromState($saved, $size);
                $valid = $candidateUrl !== ''
                    && (int) ($saved['file_size'] ?? -1) === $size
                    && $savedOffset < $size
                    && !UploadCheckpoint::isSessionExpired($saved, 30);
                if ($valid) {
                    $resumed = true;
                    $uploadUrl = $candidateUrl;
                    $offset = $savedOffset;
                    $expiresAt = (int) ($saved['expires_at'] ?? 0);
                } else {
                    $checkpoint->delete();
                }
            }
            try {
                if (!$resumed) {
                    $url = $this->getMetaUrl(false, $remote) . '/createUploadSession';
                    $res = $this->apiRequest($url, 'POST');
                    $uploadUrl = trim((string) ($res['uploadUrl'] ?? ''));
                    if ($uploadUrl === '') {
                        throw new \RuntimeException('failed to get upload URL from response');
                    }
                    $expiresAt = UploadCheckpoint::parseExpiresAt($res['expirationDateTime'] ?? 0);
                    $offset = 0;
                    $checkpoint->save([
                        'upload_url' => $uploadUrl,
                        'expires_at' => $expiresAt,
                        'offset' => 0,
                        'file_size' => $size,
                        'done_parts' => [],
                    ]);
                }
                $fh = @fopen($sourceFile, 'rb');
                if ($fh === false) {
                    throw new \RuntimeException('failed to open upload file');
                }
                try {
                    while ($offset < $size) {
                        $len = min($chunk, $size - $offset);
                        fseek($fh, $offset);
                        $data = fread($fh, $len);
                        if ($data === false || strlen($data) !== $len) {
                            throw new \RuntimeException('failed to read upload chunk');
                        }
                        $end = $offset + $len - 1;
                        $ok = false;
                        $lastStatus = 0;
                        $lastErr = '';
                        for ($chunkAttempt = 0; $chunkAttempt < 3; $chunkAttempt++) {
                            if ($chunkAttempt > 0) {
                                usleep(1000000);
                            }
                            try {
                                $r = $this->rawHttp('PUT', $uploadUrl, $data, [
                                    'Content-Length: ' . $len,
                                    'Content-Range: bytes ' . $offset . '-' . $end . '/' . $size,
                                    'Expect:',
                                ], null, false);
                            } catch (\Throwable $e) {
                                $lastErr = $e->getMessage();
                                continue;
                            }
                            $lastStatus = (int) $r['status'];
                            if (in_array($lastStatus, [200, 201, 202], true)) {
                                $ok = true;
                                break;
                            }
                            if ($lastStatus < 500 || $lastStatus > 504) {
                                throw new \RuntimeException((string) $r['body']);
                            }
                            $lastErr = 'server error: ' . $lastStatus;
                        }
                        if (!$ok) {
                            throw new \RuntimeException($lastErr !== '' ? $lastErr : 'onedrive upload chunk failed, status: ' . $lastStatus);
                        }
                        $offset += $len;
                        if ($offset >= $size) {
                            $checkpoint->delete();
                            break;
                        }
                        $checkpoint->save([
                            'upload_url' => $uploadUrl,
                            'expires_at' => $expiresAt,
                            'offset' => $offset,
                            'file_size' => $size,
                            'done_parts' => [],
                        ]);
                    }
                } finally {
                    fclose($fh);
                }
                return;
            } catch (\Throwable $e) {
                if ($resumed && $attempt === 1) {
                    $checkpoint->delete();
                    continue;
                }
                throw $e;
            }
        }
        throw new \RuntimeException('onedrive upload failed');
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $targetPath = Path::join($dstDir, $name);
        $remote = $this->remotePath($targetPath);
        $size = (int) filesize($sourceFile);
        if ($size <= 4 * 1024 * 1024) {
            $this->upSmall($remote, $sourceFile);
        } else {
            $this->upBig($remote, $sourceFile, $size, $targetPath);
        }
    }

    public function details(): ?array
    {
        if ($this->disableDiskUsage) {
            return null;
        }
        try {
            if ($this->isSharepoint) {
                $url = $this->apiBase . '/v1.0/sites/' . self::normalizeSiteID($this->siteId) . '/drive';
            } else {
                $url = $this->apiBase . '/v1.0/users/' . $this->email . '/drive';
            }
            $res = $this->apiRequest($url, 'GET');
        } catch (\Throwable) {
            return null;
        }
        $quota = is_array($res['quota'] ?? null) ? $res['quota'] : [];
        $total = (int) ($quota['total'] ?? 0);
        $used = (int) ($quota['used'] ?? 0);
        if ($total <= 0) {
            return null;
        }
        return ['total_space' => $total, 'used_space' => $used, 'free_space' => max(0, $total - $used)];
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

    public function directUploadInfo(string $dstDir, string $fileName, int $fileSize, string $tool = '', string $contentType = ''): mixed
    {
        if (!$this->enableDirectUpload) {
            throw new \RuntimeException('not implement');
        }
        return $this->getDirectUploadInfo(Path::join($dstDir, $fileName));
    }

    /** @return array{upload_url:string,chunk_size:int,method:string} */
    private function getDirectUploadInfo(string $path): array
    {
        $remote = $this->remotePath($path);
        $url = $this->getMetaUrl(false, $remote) . '/createUploadSession';
        $data = $this->apiRequest($url, 'POST', [
            'item' => [
                '@microsoft.graph.conflictBehavior' => 'rename',
            ],
        ]);
        $uploadUrl = trim((string) ($data['uploadUrl'] ?? ''));
        if ($uploadUrl === '') {
            throw new \RuntimeException('failed to get upload URL from response');
        }
        return [
            'upload_url' => $uploadUrl,
            'chunk_size' => max(1, $this->chunkSize) * 1024 * 1024,
            'method' => 'PUT',
        ];
    }
}
