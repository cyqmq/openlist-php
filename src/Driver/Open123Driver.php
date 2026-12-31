<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Path;
use OpenList\Support\UploadCheckpoint;
use OpenList\Support\Util;

/**
 * Port of drivers/123_open (123 Cloud Drive Open Platform API v1/v2).
 *
 * Features: online/developer token refresh + 401 force refresh retry, root folder
 * ID based path resolution, paginated file listing, download/direct-link URLs
 * (with optional MD5 auth_key signing), mkdir/move/rename/trash, SHA1/MD5 rapid
 * upload + multipart slice upload + upload_complete polling, quota details.
 *
 * Notes:
 *  - Token rotation is kept in memory only (upstream saves via driver storage).
 *  - Directory copy is not supported by the upstream driver (returns NotSupport
 *    unless the file can be rapidly reused); file copy uses create + rapid reuse.
 *  - Hidden addition key `api_base` overrides https://open-api.123pan.com (tests/proxy).
 */
final class Open123Driver extends AbstractDriver
{
    private string $apiBase = 'https://open-api.123pan.com';
    private string $rootId = '0';
    private string $clientId = '';
    private string $clientSecret = '';
    private string $accessToken = '';
    private string $refreshToken = '';
    private bool $useOnlineApi = true;
    private string $apiAddress = 'https://api.oplist.org/123cloud/renewapi';
    private int $uploadThread = 3;
    private bool $directLink = false;
    private string $directLinkPrivateKey = '';
    private int $directLinkValidDuration = 30;
    private int $expiredAt = 0;
    private int $uid = 0;
    /** @var array<string,array<string,mixed>> */
    private array $infoCache = [];

    public static function info(): array
    {
        return self::makeInfo('123 Open', [
            'default_root' => '0',
            'local_sort' => true,
            'prefer_proxy' => true,
        ], [
            ['name' => 'root_folder_id', 'type' => 'string', 'default' => '0', 'options' => '', 'required' => false, 'help' => 'Root directory ID, 0 is the drive root'],
            ['name' => 'ClientID', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => 'Open platform Client ID'],
            ['name' => 'ClientSecret', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => 'Open platform Client Secret'],
            ['name' => 'AccessToken', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => 'Direct access token (expires; refresh modes preferred)'],
            ['name' => 'RefreshToken', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => 'Refresh token (requires use_online_api)'],
            ['name' => 'use_online_api', 'type' => 'bool', 'default' => 'true', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'api_url_address', 'type' => 'string', 'default' => 'https://api.oplist.org/123cloud/renewapi', 'options' => '', 'required' => false, 'help' => ''],
            ['name' => 'UploadThread', 'type' => 'number', 'default' => '3', 'options' => '', 'required' => false, 'help' => 'the threads of upload'],
            ['name' => 'DirectLink', 'type' => 'bool', 'default' => 'false', 'options' => '', 'required' => false, 'help' => 'use direct link when download file'],
            ['name' => 'DirectLinkPrivateKey', 'type' => 'string', 'default' => '', 'options' => '', 'required' => false, 'help' => 'private key for direct link, if URL authentication is enabled'],
            ['name' => 'DirectLinkValidDuration', 'type' => 'number', 'default' => '30', 'options' => '', 'required' => false, 'help' => 'minutes, if URL authentication is enabled'],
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
            throw new \RuntimeException('The curl PHP extension is required for the 123 Open driver');
        }
        $apiBase = trim((string) ($this->addition['api_base'] ?? ''));
        $this->apiBase = rtrim($apiBase !== '' ? $apiBase : 'https://open-api.123pan.com', '/');
        $rootId = trim((string) ($this->addition['root_folder_id'] ?? '0'));
        $this->rootId = $rootId !== '' ? $rootId : '0';
        $this->clientId = trim((string) ($this->addition['ClientID'] ?? ($this->addition['client_id'] ?? '')));
        $this->clientSecret = trim((string) ($this->addition['ClientSecret'] ?? ($this->addition['client_secret'] ?? '')));
        $this->accessToken = trim((string) ($this->addition['AccessToken'] ?? ($this->addition['access_token'] ?? '')));
        $this->refreshToken = trim((string) ($this->addition['RefreshToken'] ?? ($this->addition['refresh_token'] ?? '')));
        $this->useOnlineApi = self::toBool($this->addition['use_online_api'] ?? null, true);
        $addr = trim((string) ($this->addition['api_url_address'] ?? 'https://api.oplist.org/123cloud/renewapi'));
        $this->apiAddress = $addr !== '' ? $addr : 'https://api.oplist.org/123cloud/renewapi';
        $thread = (int) ($this->addition['UploadThread'] ?? 3);
        $this->uploadThread = ($thread < 1 || $thread > 32) ? 3 : $thread;
        $this->directLink = self::toBool($this->addition['DirectLink'] ?? null, false);
        $this->directLinkPrivateKey = (string) ($this->addition['DirectLinkPrivateKey'] ?? '');
        $valid = (int) ($this->addition['DirectLinkValidDuration'] ?? 30);
        $this->directLinkValidDuration = $valid > 0 ? $valid : 30;

        if (($this->useOnlineApi && $this->refreshToken !== '' && $this->apiAddress !== '')
            || ($this->clientId !== '' && $this->clientSecret !== '')) {
            $this->accessToken = '';
            $this->expiredAt = 0;
        } else {
            $this->expiredAt = time() + 90 * 86400;
        }
        $this->getAccessToken(false);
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
            throw new \RuntimeException('123pan request failed: ' . $error);
        }
        $decoded = json_decode((string) $result, true);
        return ['status' => $status, 'headers' => $respHeaders, 'body' => (string) $result, 'json' => $decoded];
    }

    private function getAccessToken(bool $forceRefresh): string
    {
        if (!$forceRefresh && $this->accessToken !== '' && time() < $this->expiredAt - 300) {
            return $this->accessToken;
        }
        $this->flushAccessToken();
        return $this->accessToken;
    }

    private function flushAccessToken(): void
    {
        if ($this->useOnlineApi && $this->refreshToken !== '' && $this->apiAddress !== '') {
            $url = $this->apiAddress . (str_contains($this->apiAddress, '?') ? '&' : '?')
                . http_build_query([
                    'refresh_ui' => $this->refreshToken,
                    'server_use' => 'true',
                    'driver_txt' => '123cloud_oa',
                ], '', '&', PHP_QUERY_RFC3986);
            $res = $this->http('GET', $url, ['Accept: application/json']);
            $json = is_array($res['json']) ? $res['json'] : [];
            $access = trim((string) ($json['access_token'] ?? ''));
            $refresh = trim((string) ($json['refresh_token'] ?? ''));
            if ($access === '' || $refresh === '') {
                $msg = trim((string) ($json['error_description'] ?? ($json['text'] ?? ($json['message'] ?? ($json['error'] ?? '')))));
                if ($msg !== '') {
                    throw new \RuntimeException('failed to refresh token: ' . $msg);
                }
                throw new \RuntimeException('empty access_token or refresh_token returned from official API');
            }
            $expiresIn = (int) ($json['expires_in'] ?? 0);
            if ($expiresIn <= 0) {
                throw new \RuntimeException('invalid expires_in from official API');
            }
            $this->accessToken = $access;
            $this->refreshToken = $refresh;
            $this->expiredAt = time() + $expiresIn;
            $this->persistAddition(['AccessToken' => $access, 'RefreshToken' => $refresh]);
            return;
        }
        if ($this->clientId !== '' && $this->clientSecret !== '') {
            $url = $this->apiBase . '/api/v1/access_token';
            $body = (string) json_encode(['clientID' => $this->clientId, 'clientSecret' => $this->clientSecret], JSON_UNESCAPED_SLASHES);
            $res = $this->http('POST', $url, ['platform: open_platform', 'Content-Type: application/json', 'Accept: application/json'], $body);
            $json = is_array($res['json']) ? $res['json'] : [];
            if ((int) ($json['code'] ?? -1) !== 0) {
                throw new \RuntimeException('get access token failed: ' . (string) ($json['message'] ?? 'unknown error'));
            }
            $data = is_array($json['data'] ?? null) ? $json['data'] : [];
            $access = trim((string) ($data['accessToken'] ?? ''));
            $expiredAt = trim((string) ($data['expiredAt'] ?? ''));
            if ($access === '' || $expiredAt === '') {
                throw new \RuntimeException('invalid token payload from developer API');
            }
            $ts = strtotime($expiredAt);
            if ($ts === false) {
                throw new \RuntimeException('parse expire time failed');
            }
            $this->accessToken = $access;
            $this->expiredAt = $ts;
            $this->persistAddition(['AccessToken' => $access]);
            return;
        }
        if ($this->accessToken !== '' && $this->expiredAt > time()) {
            return;
        }
        throw new \RuntimeException('no valid authentication method available');
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array<string,mixed> full response (code/message/data)
     */
    private function request(string $method, string $path, ?array $body = null, array $query = []): array
    {
        $url = $this->apiBase . $path;
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $raw = null;
        if ($body !== null) {
            $raw = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $token = $this->getAccessToken(false);
            $headers = [
                'authorization: Bearer ' . $token,
                'platform: open_platform',
                'Content-Type: application/json',
                'Accept: application/json',
            ];
            $res = $this->http($method, $url, $headers, $raw);
            $json = $res['json'];
            if (!is_array($json)) {
                throw new \RuntimeException('invalid 123pan response, status: ' . $res['status']);
            }
            $code = (int) ($json['code'] ?? -1);
            if ($code === 0) {
                return $json;
            }
            if ($code === 401) {
                $this->getAccessToken(true);
                continue;
            }
            if ($code === 429) {
                usleep(500000);
                continue;
            }
            throw new \RuntimeException((string) ($json['message'] ?? ('request failed, code: ' . $code)));
        }
        throw new \RuntimeException('123pan request failed after retries');
    }

    private static function parse123Time(mixed $value): int
    {
        $s = trim((string) $value);
        if ($s === '') {
            return 0;
        }
        $tz = new \DateTimeZone('+08:00');
        foreach (['Y-m-d H:i:s', 'Y-m-d\TH:i:sP', 'Y-m-d\TH:i:s\Z'] as $fmt) {
            $dt = \DateTimeImmutable::createFromFormat($fmt, $s, $tz);
            if ($dt !== false) {
                return $dt->getTimestamp();
            }
        }
        $ts = strtotime($s);
        return $ts !== false ? $ts : 0;
    }

    /** @param array<string,mixed> $f */
    private function fileToObj(array $f, string $internalPath = ''): Obj
    {
        $obj = new Obj();
        $id = (string) ($f['fileId'] ?? ($f['fileID'] ?? ''));
        $name = (string) ($f['filename'] ?? ($f['fileName'] ?? ''));
        $obj->id = $id;
        $obj->name = $name;
        $obj->size = (int) ($f['size'] ?? 0);
        $obj->isDir = ((int) ($f['type'] ?? 2)) === 1;
        $obj->modified = self::parse123Time($f['updateAt'] ?? null);
        $obj->created = self::parse123Time($f['createAt'] ?? null);
        $etag = strtolower((string) ($f['etag'] ?? ''));
        if (preg_match('/^[0-9a-f]{32}$/', $etag)) {
            $obj->hashInfo['md5'] = $etag;
        }
        $sha1 = strtolower((string) ($f['sha1'] ?? ($f['SHA1'] ?? '')));
        if (preg_match('/^[0-9a-f]{40}$/', $sha1)) {
            $obj->hashInfo['sha1'] = $sha1;
        }
        $obj->path = $internalPath;
        $obj->provider = '123 Open';
        return $obj;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    private function getAllFiles(string $parentId): array
    {
        $out = [];
        $lastFileId = 0;
        for ($guard = 0; $guard < 10000 && $lastFileId != -1; $guard++) {
            $resp = $this->request('GET', '/api/v2/file/list', null, [
                'parentFileId' => $parentId,
                'limit' => 100,
                'lastFileId' => $lastFileId,
                'trashed' => 'false',
                'searchMode' => '',
                'searchData' => '',
            ]);
            $data = is_array($resp['data'] ?? null) ? $resp['data'] : [];
            foreach ((array) ($data['fileList'] ?? []) as $f) {
                if (is_array($f) && (int) ($f['trashed'] ?? 0) === 0) {
                    $out[] = $f;
                }
            }
            $lastFileId = (int) ($data['lastFileId'] ?? -1);
        }
        return $out;
    }

    /**
     * @return array<string,mixed>
     */
    private function resolveInfo(string $internalPath): array
    {
        $internalPath = Path::fixAndClean('/' . ltrim($internalPath, '/'));
        if ($internalPath === '/') {
            return ['fileId' => $this->rootId, 'filename' => '', 'type' => 1, 'size' => 0];
        }
        if (isset($this->infoCache[$internalPath])) {
            return $this->infoCache[$internalPath];
        }
        $parentId = $this->rootId;
        $curPath = '';
        $info = null;
        foreach (explode('/', trim($internalPath, '/')) as $seg) {
            $curPath = $curPath . '/' . $seg;
            if (isset($this->infoCache[$curPath])) {
                $info = $this->infoCache[$curPath];
                $parentId = (string) $info['fileId'];
                continue;
            }
            $found = null;
            foreach ($this->getAllFiles($parentId) as $f) {
                if ((string) ($f['filename'] ?? '') === $seg) {
                    $found = $f;
                    break;
                }
            }
            if ($found === null) {
                throw new \RuntimeException('object not found');
            }
            $this->infoCache[$curPath] = $found;
            $info = $found;
            $parentId = (string) $found['fileId'];
        }
        return $info ?? ['fileId' => $this->rootId, 'filename' => '', 'type' => 1, 'size' => 0];
    }

    private function resolveId(string $internalPath): string
    {
        $info = $this->resolveInfo($internalPath);
        return (string) ($info['fileId'] ?? '');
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
            if (((int) ($info['type'] ?? 2)) !== 1) {
                throw new \RuntimeException('not a directory');
            }
            $parentId = (string) $info['fileId'];
        }
        $out = [];
        foreach ($this->getAllFiles($parentId) as $f) {
            $name = (string) ($f['filename'] ?? '');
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
            $obj->provider = '123 Open';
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
        if ($this->directLink) {
            $resp = $this->request('GET', '/api/v1/direct-link/url', null, ['fileID' => $id]);
            $url = trim((string) ($resp['data']['url'] ?? ''));
            if ($url === '') {
                throw new \RuntimeException('empty direct link');
            }
            if ($this->directLinkPrivateKey !== '') {
                $uid = $this->getUid();
                $url = $this->signDirectUrl($url, $uid);
            }
            return ['kind' => 'redirect', 'url' => $url];
        }
        $resp = $this->request('GET', '/api/v1/file/download_info', null, ['fileId' => $id]);
        $url = trim((string) ($resp['data']['downloadUrl'] ?? ''));
        if ($url === '') {
            throw new \RuntimeException('empty download url');
        }
        return ['kind' => 'redirect', 'url' => $url];
    }

    private function getUid(): int
    {
        if ($this->uid !== 0) {
            return $this->uid;
        }
        $resp = $this->request('GET', '/api/v1/user/info');
        $this->uid = (int) ($resp['data']['uid'] ?? 0);
        return $this->uid;
    }

    private function signDirectUrl(string $originUrl, int $uid): string
    {
        $ts = time() + $this->directLinkValidDuration * 60;
        $rand = bin2hex(random_bytes(16));
        $path = (string) parse_url($originUrl, PHP_URL_PATH);
        $unsigned = $path . '-' . $ts . '-' . $rand . '-' . $uid . '-' . $this->directLinkPrivateKey;
        $authKey = $ts . '-' . $rand . '-' . $uid . '-' . md5($unsigned);
        $frag = '';
        if (($hashPos = strpos($originUrl, '#')) !== false) {
            $frag = substr($originUrl, $hashPos);
            $originUrl = substr($originUrl, 0, $hashPos);
        }
        $sep = str_contains($originUrl, '?') ? '&' : '?';
        return $originUrl . $sep . 'auth_key=' . rawurlencode($authKey) . $frag;
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $parentId = $this->resolveId($parentDir);
        $this->request('POST', '/upload/v1/file/mkdir', [
            'parentID' => (string) $parentId,
            'name' => $name,
        ]);
        unset($this->infoCache[Path::fixAndClean('/' . ltrim($parentDir, '/') . '/' . $name)]);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $info = $this->resolveInfo($srcPath);
        $srcId = (int) ($info['fileId'] ?? 0);
        $dstId = (int) $this->resolveId($dstDir);
        $this->request('POST', '/api/v1/file/move', [
            'fileIDs' => [$srcId],
            'toParentFileID' => $dstId,
        ]);
        $this->infoCache = [];
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $info = $this->resolveInfo($path);
        $id = (int) ($info['fileId'] ?? 0);
        $this->request('PUT', '/api/v1/file/name', [
            'fileId' => $id,
            'fileName' => $newName,
        ]);
        $this->infoCache = [];
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $info = $this->resolveInfo($srcPath);
        if (((int) ($info['type'] ?? 2)) === 1) {
            throw new \RuntimeException('not support');
        }
        $dstId = (int) $this->resolveId($dstDir);
        $name = Path::base($srcPath);
        $resp = $this->request('POST', '/upload/v2/file/create', [
            'parentFileId' => $dstId,
            'filename' => $name,
            'etag' => strtolower((string) ($info['etag'] ?? '')),
            'size' => (int) ($info['size'] ?? 0),
            'duplicate' => 2,
            'containDir' => false,
        ]);
        $data = is_array($resp['data'] ?? null) ? $resp['data'] : [];
        if (empty($data['reuse'])) {
            throw new \RuntimeException('not support');
        }
        $this->infoCache = [];
        if ($newName !== '' && $newName !== $name) {
            $this->rename(Path::join($dstDir, $name), $newName);
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        $info = $this->resolveInfo($path);
        $id = (int) ($info['fileId'] ?? 0);
        $this->request('POST', '/api/v1/file/trash', ['fileIDs' => [$id]]);
        $this->infoCache = [];
    }

    private static function multipartBody(string $boundary, array $fields, string $fileField, string $fileName, string $fileData): string
    {
        $out = '';
        foreach ($fields as $k => $v) {
            $out .= '--' . $boundary . "\r\n";
            $out .= 'Content-Disposition: form-data; name="' . $k . "\"\r\n\r\n";
            $out .= $v . "\r\n";
        }
        $out .= '--' . $boundary . "\r\n";
        $out .= 'Content-Disposition: form-data; name="' . $fileField . '"; filename="' . str_replace('"', '', $fileName) . "\"\r\n";
        $out .= "Content-Type: application/octet-stream\r\n\r\n";
        $out .= $fileData . "\r\n";
        $out .= '--' . $boundary . "--\r\n";
        return $out;
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $parentId = (int) $this->resolveId($dstDir);
        $size = (int) filesize($sourceFile);
        $sha1 = (string) sha1_file($sourceFile);
        $md5 = (string) md5_file($sourceFile);
        // 1) SHA1 rapid upload
        try {
            $reuse = $this->request('POST', '/upload/v2/file/sha1_reuse', [
                'parentFileID' => $parentId,
                'filename' => $name,
                'sha1' => strtolower($sha1),
                'size' => $size,
                'duplicate' => 2,
            ]);
            if (!empty($reuse['data']['reuse'])) {
                $this->infoCache = [];
                return;
            }
        } catch (\Throwable) {
            // fall through to normal upload
        }
        $checkpoint = UploadCheckpoint::forUpload(
            '123open',
            $this->storage,
            Path::join($dstDir, $name),
            $size,
            $sha1 . ':' . $md5
        );
        $saved = $checkpoint->load();
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $resumed = false;
            $state = null;
            if ($attempt === 1 && is_array($saved)) {
                $preuploadId = (string) ($saved['preupload_id'] ?? '');
                $sliceSize = (int) ($saved['slice_size'] ?? 0);
                $uploadDomain = rtrim((string) ($saved['upload_domain'] ?? ''), '/');
                if ($preuploadId !== '' && $sliceSize > 0 && $uploadDomain !== ''
                    && (int) ($saved['file_size'] ?? -1) === $size) {
                    $resumed = true;
                    $state = $saved;
                } else {
                    $checkpoint->delete();
                }
            }
            if (!$resumed) {
                // 2) create upload session (may also rapid-reuse by MD5)
                $create = $this->request('POST', '/upload/v2/file/create', [
                    'parentFileId' => $parentId,
                    'filename' => $name,
                    'etag' => strtolower($md5),
                    'size' => $size,
                    'duplicate' => 2,
                    'containDir' => false,
                ]);
                $cdata = is_array($create['data'] ?? null) ? $create['data'] : [];
                if (!empty($cdata['reuse']) && (int) ($cdata['fileID'] ?? 0) !== 0) {
                    $checkpoint->delete();
                    $this->infoCache = [];
                    return;
                }
                $preuploadId = (string) ($cdata['preuploadID'] ?? '');
                $sliceSize = (int) ($cdata['sliceSize'] ?? 0);
                $servers = (array) ($cdata['servers'] ?? []);
                $uploadDomain = rtrim((string) ($servers[0] ?? ''), '/');
                if ($preuploadId === '' || $sliceSize <= 0 || $uploadDomain === '') {
                    throw new \RuntimeException('invalid upload create response');
                }
                $state = [
                    'preupload_id' => $preuploadId,
                    'slice_size' => $sliceSize,
                    'upload_domain' => $uploadDomain,
                    'file_size' => $size,
                    'done_parts' => [],
                ];
                $checkpoint->save($state);
            }
            try {
                // 3) upload slices (skipping parts already stored in the checkpoint)
                $fh = @fopen($sourceFile, 'rb');
                if ($fh === false) {
                    throw new \RuntimeException('failed to open upload file');
                }
                try {
                    $offset = 0;
                    $partNumber = 1;
                    while ($offset < $size) {
                        $len = min($sliceSize, $size - $offset);
                        if (!UploadCheckpoint::isPartDone($state, (int) $partNumber)) {
                            fseek($fh, $offset);
                            $chunk = fread($fh, $len);
                            if ($chunk === false || strlen($chunk) !== $len) {
                                throw new \RuntimeException('failed to read upload slice');
                            }
                            $sliceMd5 = md5($chunk);
                            $boundary = '----OpenList123' . bin2hex(random_bytes(8));
                            $body = self::multipartBody($boundary, [
                                'preuploadID' => $preuploadId,
                                'sliceNo' => (string) $partNumber,
                                'sliceMD5' => $sliceMd5,
                            ], 'slice', $name . '.part' . $partNumber, $chunk);
                            $ok = false;
                            $lastErr = '';
                            for ($attempt2 = 0; $attempt2 < 3; $attempt2++) {
                                $token = $this->getAccessToken(false);
                                $res = $this->http('POST', $uploadDomain . '/upload/v2/file/slice', [
                                    'Authorization: Bearer ' . $token,
                                    'Content-Type: multipart/form-data; boundary=' . $boundary,
                                    'Platform: open_platform',
                                    'Content-Length: ' . strlen($body),
                                    'Expect:',
                                ], $body);
                                $json = $res['json'];
                                if ($res['status'] === 200 && is_array($json) && (int) ($json['code'] ?? -1) === 0) {
                                    $ok = true;
                                    break;
                                }
                                $lastErr = is_array($json) ? (string) ($json['message'] ?? 'slice upload failed') : ('status ' . $res['status']);
                            }
                            if (!$ok) {
                                throw new \RuntimeException('slice ' . $partNumber . ' upload failed: ' . $lastErr);
                            }
                            $state = UploadCheckpoint::markPartDone($state, (int) $partNumber);
                            $checkpoint->save($state);
                        }
                        $offset += $len;
                        $partNumber++;
                    }
                } finally {
                    fclose($fh);
                }
                // 4) complete (poll)
                for ($i = 0; $i < 60; $i++) {
                    $complete = $this->request('POST', '/upload/v2/file/upload_complete', ['preuploadID' => $preuploadId]);
                    $data = is_array($complete['data'] ?? null) ? $complete['data'] : [];
                    if (!empty($data['completed']) && (int) ($data['fileID'] ?? 0) !== 0) {
                        $checkpoint->delete();
                        $this->infoCache = [];
                        return;
                    }
                    usleep(200000);
                }
                throw new \RuntimeException('upload complete timeout');
            } catch (\Throwable $e) {
                if ($resumed && $attempt < 2) {
                    // Saved session was rejected/expired; reset and start fresh.
                    $checkpoint->delete();
                    continue;
                }
                throw $e;
            }
        }
        throw new \RuntimeException('upload failed');
    }

    public function details(): ?array
    {
        try {
            $resp = $this->request('GET', '/api/v1/user/info');
        } catch (\Throwable) {
            return null;
        }
        $data = is_array($resp['data'] ?? null) ? $resp['data'] : [];
        $total = (int) ($data['spacePermanent'] ?? 0) + (int) ($data['spaceTemp'] ?? 0);
        $used = (int) ($data['spaceUsed'] ?? 0);
        if ($total <= 0) {
            return null;
        }
        return ['total_space' => $total, 'used_space' => $used, 'free_space' => max(0, $total - $used)];
    }

    // ------------------------------------------------------------------
    // Seed rapid upload (port of drivers/123_open/seed_rapid.go)
    // ------------------------------------------------------------------

    /** @return array<int,string> */
    public function rapidHashAlgos(): array
    {
        return ['sha1'];
    }

    public function rapidHashNeedsPieces(): bool
    {
        return false;
    }

    /**
     * @param array<string,mixed> $req
     */
    public function rapidUploadByHashes(string $dstDir, array $req, bool $overwrite = false): ?Obj
    {
        $whole = is_array($req['whole'] ?? null) ? $req['whole'] : [];
        $sha1Hash = strtolower(trim((string) ($whole['sha1'] ?? '')));
        if (strlen($sha1Hash) < 40) {
            throw new \RuntimeException('unavailable hash: sha1 is required');
        }
        $name = (string) ($req['name'] ?? '');
        $size = (int) ($req['size'] ?? 0);
        if ($size < 0) {
            $size = 0;
        }
        $dstIdStr = $this->resolveId($dstDir);
        if (!is_numeric($dstIdStr)) {
            throw new \RuntimeException('invalid destination dir id: ' . $dstIdStr);
        }
        $parentId = (int) $dstIdStr;
        $resp = $this->request('POST', '/upload/v2/file/sha1_reuse', [
            'parentFileID' => $parentId,
            'filename' => $name,
            'sha1' => $sha1Hash,
            'size' => $size,
            'duplicate' => 1,
        ]);
        $data = is_array($resp['data'] ?? null) ? $resp['data'] : [];
        if (empty($data['reuse'])) {
            throw new \RuntimeException('rapid upload failed: file hash mismatch');
        }
        $this->infoCache = [];
        $obj = Obj::file($name, $size, time(), time());
        $obj->id = (string) ($data['fileID'] ?? ($data['fileId'] ?? ''));
        $path = Path::join($dstDir, $name);
        $obj->path = $path;
        $obj->provider = '123 Open';
        $obj->hashInfo['sha1'] = $sha1Hash;
        return $obj;
    }

    // ------------------------------------------------------------------
    // Offline download (123 Open)
    // ------------------------------------------------------------------

    /** @return array<int,string> */
    public function offlineTools(): array
    {
        return ['123 Open'];
    }

    /**
     * @param array<string,mixed> $options
     * @return array{task_id:string,status:string,raw:mixed}
     */
    public function offlineDownload(string $dstDir, string $uri, array $options = []): array
    {
        $uri = trim($uri);
        if ($uri === '') {
            throw new \RuntimeException('offline url is empty');
        }
        $dstId = $this->resolveId($dstDir);
        $body = [
            'url' => $uri,
            'dirID' => $dstId,
        ];
        $callback = trim((string) ($options['callback_url'] ?? ''));
        if ($callback !== '') {
            $body['callBackUrl'] = $callback;
        }
        $resp = $this->request('POST', '/api/v1/offline/download', $body);
        $data = is_array($resp['data'] ?? null) ? $resp['data'] : [];
        $taskId = (int) ($data['taskID'] ?? ($data['taskId'] ?? 0));
        if ($taskId <= 0) {
            throw new \RuntimeException('failed to add offline download task: empty task id');
        }
        return ['task_id' => (string) $taskId, 'status' => 'queued', 'raw' => $data];
    }

    /**
     * @return array{percent:float,status:int|string,done:bool,failed:bool,message:string,raw:mixed}
     */
    public function offlineDownloadStatus(string $taskId): array
    {
        if (!is_numeric($taskId) || (int) $taskId <= 0) {
            throw new \RuntimeException('failed to parse task ID: ' . $taskId);
        }
        $resp = $this->request('GET', '/api/v1/offline/download/process', null, ['taskID' => (int) $taskId]);
        $data = is_array($resp['data'] ?? null) ? $resp['data'] : [];
        $status = (int) ($data['status'] ?? 0);
        $process = (float) ($data['process'] ?? 0);
        $done = $status === 2;
        $failed = $status === 1;
        $message = match ($status) {
            0 => 'downloading',
            1 => 'failed',
            2 => 'succeed',
            3 => 'retrying',
            default => 'status_' . $status,
        };
        return [
            'percent' => $process,
            'status' => $status,
            'done' => $done,
            'failed' => $failed,
            'message' => $message,
            'raw' => $data,
        ];
    }
}
