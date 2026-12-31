<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Path;
use OpenList\Support\UploadCheckpoint;
use OpenList\Support\Util;

/**
 * Port of drivers/onedrive: Microsoft Graph / OneDrive (and SharePoint) driver.
 *
 * Supports online token renewal API or local OAuth v2 refresh, automatic token
 * refresh + retry on InvalidAuthenticationToken, paginated children listing,
 * download links, CustomHost rewriting, mkdir/move/rename/copy/delete,
 * small uploads (PUT content) and large uploads (createUploadSession chunks),
 * plus drive quota details.
 *
 * Notes:
 *  - Rotated refresh tokens are persisted via persistAddition() as upstream does.
 *  - Hidden addition keys `api_base` / `oauth_base` override the region hosts
 *    for tests or proxies.
 */
final class OneDriveDriver extends AbstractDriver
{
    private string $rootFolder = '/';
    private string $region = 'global';
    private bool $isSharepoint = false;
    private bool $useOnlineApi = true;
    private string $apiAddress = 'https://api.oplist.org/onedrive/renewapi';
    private string $clientId = '';
    private string $clientSecret = '';
    private string $redirectUri = 'https://api.oplist.org/onedrive/callback';
    private string $refreshToken = '';
    private string $accessToken = '';
    private string $siteId = '';
    private int $chunkSize = 5;
    private string $customHost = '';
    private bool $disableDiskUsage = false;
    private bool $enableDirectUpload = false;
    private string $oauthBase = '';
    private string $apiBase = '';
    private string $driveId = '';

    public static function info(): array
    {
        return self::makeInfo('Onedrive', [
            'local_sort' => true,
            'default_root' => '/',
        ], [
            ['name' => 'root_folder_path', 'type' => 'string', 'default' => '/', 'options' => '', 'required' => true, 'help' => ''],
            ['name' => 'region', 'type' => 'select', 'default' => 'global', 'options' => 'global,cn,us,de', 'required' => true, 'help' => ''],
            ['name' => 'is_sharepoint', 'type' => 'bool', 'default' => 'false', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'use_online_api', 'type' => 'bool', 'default' => 'true', 'options' => '', 'required' => false, 'help' => 'Refresh token through the online API (no client id/secret needed)'],
            ['name' => 'api_url_address', 'type' => 'string', 'default' => 'https://api.oplist.org/onedrive/renewapi', 'options' => '', 'required' => false, 'help' => 'Token renewal API address'],
            ['name' => 'client_id', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'client_secret', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'redirect_uri', 'type' => 'string', 'default' => 'https://api.oplist.org/onedrive/callback', 'options' => '', 'required' => true, 'help' => ''],
            ['name' => 'refresh_token', 'type' => 'string', 'default' => '', 'options' => '', 'required' => true, 'help' => ''],
            ['name' => 'site_id', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => 'SharePoint site id'],
            ['name' => 'chunk_size', 'type' => 'number', 'default' => '5', 'options' => '', 'required' => false, 'help' => 'Upload session chunk size in MB'],
            ['name' => 'custom_host', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => 'Custom host for onedrive download link'],
            ['name' => 'disable_disk_usage', 'type' => 'bool', 'default' => 'false', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'enable_direct_upload', 'type' => 'bool', 'default' => 'false', 'options' => '', 'required' => false, 'help' => 'Enable direct upload from client to OneDrive'],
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
            throw new \RuntimeException('The curl PHP extension is required for the Onedrive driver');
        }
        $this->rootFolder = Path::fixAndClean((string) ($this->addition['root_folder_path'] ?? '/'));
        $region = trim((string) ($this->addition['region'] ?? 'global'));
        $this->region = in_array($region, ['global', 'cn', 'us', 'de'], true) ? $region : 'global';
        $this->isSharepoint = self::toBool($this->addition['is_sharepoint'] ?? null, false);
        $this->useOnlineApi = self::toBool($this->addition['use_online_api'] ?? null, true);
        $addr = trim((string) ($this->addition['api_url_address'] ?? 'https://api.oplist.org/onedrive/renewapi'));
        $this->apiAddress = $addr !== '' ? $addr : 'https://api.oplist.org/onedrive/renewapi';
        $this->clientId = trim((string) ($this->addition['client_id'] ?? ''));
        $this->clientSecret = trim((string) ($this->addition['client_secret'] ?? ''));
        $redirect = trim((string) ($this->addition['redirect_uri'] ?? ''));
        $this->redirectUri = $redirect !== '' ? $redirect : 'https://api.oplist.org/onedrive/callback';
        $this->refreshToken = trim((string) ($this->addition['refresh_token'] ?? ''));
        if ($this->refreshToken === '') {
            throw new \RuntimeException('refresh_token is required');
        }
        $this->siteId = trim((string) ($this->addition['site_id'] ?? ''));
        $this->chunkSize = (int) ($this->addition['chunk_size'] ?? 5);
        if ($this->chunkSize < 1) {
            $this->chunkSize = 5;
        }
        $this->customHost = trim((string) ($this->addition['custom_host'] ?? ''));
        $this->disableDiskUsage = self::toBool($this->addition['disable_disk_usage'] ?? null, false);
        $this->enableDirectUpload = self::toBool($this->addition['enable_direct_upload'] ?? null, false);
        $hosts = [
            'global' => ['https://login.microsoftonline.com', 'https://graph.microsoft.com'],
            'cn' => ['https://login.chinacloudapi.cn', 'https://microsoftgraph.chinacloudapi.cn'],
            'us' => ['https://login.microsoftonline.us', 'https://graph.microsoft.us'],
            'de' => ['https://login.microsoftonline.de', 'https://graph.microsoft.de'],
        ];
        [$this->oauthBase, $this->apiBase] = $hosts[$this->region];
        $apiOverride = trim((string) ($this->addition['api_base'] ?? ''));
        if ($apiOverride !== '') {
            $this->apiBase = rtrim($apiOverride, '/');
        }
        $oauthOverride = trim((string) ($this->addition['oauth_base'] ?? ''));
        if ($oauthOverride !== '') {
            $this->oauthBase = rtrim($oauthOverride, '/');
        }
        $this->refreshToken();
    }

    private function remotePath(string $actual): string
    {
        $actual = Path::fixAndClean('/' . ltrim($actual, '/'));
        if ($this->rootFolder === '/') {
            return $actual;
        }
        return $actual === '/' ? $this->rootFolder : Path::join($this->rootFolder, $actual);
    }

    private function getMetaUrl(bool $auth, string $path): string
    {
        if ($auth) {
            return $this->oauthBase;
        }
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $encoded = Path::encodePath($path);
        if ($this->isSharepoint) {
            $base = $this->apiBase . '/v1.0/sites/' . rawurlencode($this->siteId) . '/drive/root';
        } else {
            $base = $this->apiBase . '/v1.0/me/drive/root';
        }
        if ($path === '/') {
            return $base;
        }
        return $base . ':' . $encoded . ':';
    }

    /**
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
     */
    private function http(string $method, string $url, array $headers = [], ?string $body = null, ?string $uploadFile = null): array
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
        if ($uploadFile !== null) {
            $fh = @fopen($uploadFile, 'rb');
            if ($fh === false) {
                curl_close($ch);
                throw new \RuntimeException('failed to open upload file');
            }
            $opts[CURLOPT_UPLOAD] = true;
            $opts[CURLOPT_INFILE] = $fh;
            $opts[CURLOPT_INFILESIZE] = (int) filesize($uploadFile);
            $opts[CURLOPT_TIMEOUT] = 0;
        } elseif ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $result = curl_exec($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($uploadFile !== null && isset($fh)) {
            fclose($fh);
        }
        curl_close($ch);
        if ($result === false) {
            throw new \RuntimeException('onedrive request failed: ' . $error);
        }
        $decoded = json_decode((string) $result, true);
        return ['status' => $status, 'headers' => $respHeaders, 'body' => (string) $result, 'json' => $decoded];
    }

    private function refreshToken(): void
    {
        $lastErr = null;
        for ($i = 0; $i < 3; $i++) {
            try {
                $this->refreshTokenOnce();
                return;
            } catch (\Throwable $e) {
                $lastErr = $e;
            }
        }
        throw $lastErr ?? new \RuntimeException('failed to refresh token');
    }

    private function refreshTokenOnce(): void
    {
        if ($this->useOnlineApi && $this->apiAddress !== '') {
            $url = $this->apiAddress . (str_contains($this->apiAddress, '?') ? '&' : '?')
                . http_build_query([
                    'refresh_ui' => $this->refreshToken,
                    'server_use' => 'true',
                    'driver_txt' => 'onedrive_pr',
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
        $url = $this->oauthBase . '/common/oauth2/v2.0/token';
        $form = http_build_query([
            'grant_type' => 'refresh_token',
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'redirect_uri' => $this->redirectUri,
            'refresh_token' => $this->refreshToken,
        ], '', '&', PHP_QUERY_RFC3986);
        $res = $this->http('POST', $url, ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], $form);
        $json = is_array($res['json']) ? $res['json'] : [];
        if (!empty($json['error'])) {
            throw new \RuntimeException((string) $json['error'] . ': ' . (string) ($json['error_description'] ?? ''));
        }
        $access = trim((string) ($json['access_token'] ?? ''));
        $refresh = trim((string) ($json['refresh_token'] ?? ''));
        if ($refresh === '' || $access === '') {
            throw new \RuntimeException('empty token');
        }
        $this->refreshToken = $refresh;
        $this->accessToken = $access;
        $this->persistAddition(['refresh_token' => $refresh]);
    }

    /**
     * Authenticated Graph request. Returns decoded JSON (or [] for empty body).
     *
     * @param array<string,mixed>|null $jsonBody
     * @return array<string,mixed>
     */
    private function request(string $url, string $method, ?array $jsonBody = null, ?string $uploadFile = null, bool $retried = false): array
    {
        $headers = ['Authorization: Bearer ' . $this->accessToken, 'Accept: application/json'];
        $body = null;
        if ($jsonBody !== null) {
            $body = (string) json_encode($jsonBody, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
        } elseif ($uploadFile !== null) {
            $headers[] = 'Content-Type: application/octet-stream';
            $headers[] = 'Expect:';
        }
        $res = $this->http($method, $url, $headers, $body, $uploadFile);
        $json = is_array($res['json']) ? $res['json'] : [];
        $err = is_array($json['error'] ?? null) ? $json['error'] : [];
        $code = (string) ($err['code'] ?? '');
        $message = (string) ($err['message'] ?? '');
        if ($code !== '') {
            if ($code === 'InvalidAuthenticationToken' && !$retried) {
                $this->refreshToken();
                return $this->request($url, $method, $jsonBody, $uploadFile, true);
            }
            throw new \RuntimeException($message !== '' ? $message : $code);
        }
        if ($res['status'] >= 400) {
            throw new \RuntimeException('onedrive request failed, status: ' . $res['status'] . ($res['body'] !== '' ? ': ' . substr($res['body'], 0, 300) : ''));
        }
        return $json;
    }

    /** @return array<string,mixed> */
    private function getRawItem(string $remote): array
    {
        $data = $this->request($this->getMetaUrl(false, $remote), 'GET');
        if ($data === [] || !isset($data['name'])) {
            throw new \RuntimeException('object not found');
        }
        return $data;
    }

    /** @param array<string,mixed> $f */
    private function fileToObj(array $f, string $internalPath): Obj
    {
        $obj = new Obj();
        $obj->name = (string) ($f['name'] ?? Path::base($internalPath));
        $obj->id = (string) ($f['id'] ?? '');
        $obj->size = (int) ($f['size'] ?? 0);
        $fsi = is_array($f['fileSystemInfo'] ?? null) ? $f['fileSystemInfo'] : [];
        $obj->modified = Util::parseTime($fsi['lastModifiedDateTime'] ?? null);
        $obj->created = Util::parseTime($fsi['createdDateTime'] ?? ($fsi['lastModifiedDateTime'] ?? null));
        $obj->isDir = !array_key_exists('file', $f);
        $thumbs = $f['thumbnails'] ?? [];
        if (is_array($thumbs) && isset($thumbs[0]['medium']['url'])) {
            $obj->thumb = (string) $thumbs[0]['medium']['url'];
        }
        $obj->path = $internalPath;
        $obj->provider = 'Onedrive';
        return $obj;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function getFiles(string $remote): array
    {
        $url = $this->getMetaUrl(false, $remote)
            . '/children?$top=1000&$expand=thumbnails($select=medium)&$select=id,name,size,fileSystemInfo,content.downloadUrl,file,parentReference';
        $out = [];
        for ($guard = 0; $guard < 10000; $guard++) {
            $data = $this->request($url, 'GET');
            $value = is_array($data['value'] ?? null) ? $data['value'] : [];
            foreach ($value as $f) {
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

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = 'root';
            $obj->provider = 'Onedrive';
            return $obj;
        }
        $remote = $this->remotePath($path);
        try {
            $f = $this->getRawItem($remote);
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
        $f = $this->getRawItem($remote);
        if (array_key_exists('file', $f) === false) {
            throw new \RuntimeException('not file');
        }
        $url = (string) ($f['@microsoft.graph.downloadUrl'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('empty download url');
        }
        if ($this->customHost !== '') {
            $url = (string) preg_replace('#^(https?://)[^/]+#i', '$1' . $this->customHost, $url);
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
        $this->request($url, 'POST', [
            'name' => $name,
            'folder' => new \stdClass(),
            '@microsoft.graph.conflictBehavior' => 'rename',
        ]);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcRemote = $this->remotePath($srcPath);
        $dstRemote = $this->remotePath($dstDir);
        $dst = $this->getRawItem($dstRemote);
        $name = $newName !== '' ? $newName : Path::base($srcRemote);
        $body = [
            'parentReference' => ['id' => (string) ($dst['id'] ?? '')],
            'name' => $name,
        ];
        $this->request($this->getMetaUrl(false, $srcRemote), 'PATCH', $body);
    }

    public function rename(string $path, string $newName): void
    {
        $remote = $this->remotePath($path);
        $this->request($this->getMetaUrl(false, $remote), 'PATCH', ['name' => $newName]);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcRemote = $this->remotePath($srcPath);
        $dstRemote = $this->remotePath($dstDir);
        $dst = $this->getRawItem($dstRemote);
        $parent = is_array($dst['parentReference'] ?? null) ? $dst['parentReference'] : [];
        $driveId = (string) ($parent['driveId'] ?? '');
        $body = [
            'parentReference' => ['driveId' => $driveId, 'id' => (string) ($dst['id'] ?? '')],
            'name' => $newName !== '' ? $newName : Path::base($srcRemote),
        ];
        $this->request($this->getMetaUrl(false, $srcRemote) . '/copy', 'POST', $body);
    }

    public function remove(string $path, bool $isDir): void
    {
        $remote = $this->remotePath($path);
        $this->request($this->getMetaUrl(false, $remote), 'DELETE');
    }

    private function metadataBody(int $mtime): array
    {
        $fsi = [];
        if ($mtime > 0) {
            $iso = gmdate('Y-m-d\TH:i:s\Z', $mtime);
            $fsi['lastModifiedDateTime'] = $iso;
            $fsi['createdDateTime'] = $iso;
        }
        return ['fileSystemInfo' => $fsi === [] ? new \stdClass() : $fsi];
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $targetPath = Path::join($dstDir, $name);
        $remote = $this->remotePath($targetPath);
        $size = (int) filesize($sourceFile);
        if ($size <= 4 * 1024 * 1024) {
            $this->upSmall($remote, $sourceFile, $mtime);
        } else {
            $this->upBig($remote, $sourceFile, $size, $mtime, $targetPath);
        }
    }

    private function upSmall(string $remote, string $sourceFile, int $mtime): void
    {
        $url = $this->getMetaUrl(false, $remote) . '/content';
        $this->request($url, 'PUT', null, $sourceFile);
        $this->request($this->getMetaUrl(false, $remote), 'PATCH', $this->metadataBody($mtime));
    }

    private function upBig(string $remote, string $sourceFile, int $size, int $mtime, string $targetPath): void
    {
        $contentHash = (string) md5_file($sourceFile);
        $checkpoint = UploadCheckpoint::forUpload(
            'onedrive',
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
                    $res = $this->request($url, 'POST', ['item' => $this->metadataBody($mtime)]);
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
                        for ($chunkAttempt = 0; $chunkAttempt < 3; $chunkAttempt++) {
                            $r = $this->http('PUT', $uploadUrl, [
                                'Content-Length: ' . $len,
                                'Content-Range: bytes ' . $offset . '-' . $end . '/' . $size,
                                'Expect:',
                            ], $data);
                            $lastStatus = $r['status'];
                            if (in_array($lastStatus, [200, 201, 202], true)) {
                                $ok = true;
                                break;
                            }
                            if ($lastStatus < 500 || $lastStatus > 504) {
                                break;
                            }
                        }
                        if (!$ok) {
                            throw new \RuntimeException('onedrive upload chunk failed, status: ' . $lastStatus);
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

    public function details(): ?array
    {
        if ($this->disableDiskUsage) {
            return null;
        }
        $url = $this->isSharepoint
            ? $this->apiBase . '/v1.0/sites/' . rawurlencode($this->siteId) . '/drive'
            : $this->apiBase . '/v1.0/me/drive';
        try {
            $data = $this->request($url, 'GET');
        } catch (\Throwable) {
            return null;
        }
        $quota = is_array($data['quota'] ?? null) ? $data['quota'] : [];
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
        $data = $this->request($url, 'POST', [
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
