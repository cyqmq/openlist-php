<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/thunderx (ThunderX / Xunlei Pan API v1 variant).
 *
 * Features: captcha init/token, password or refresh_token login, token refresh
 * and captcha retry, algorithms/captcha_sign signing, GCID hashing, path-to-ID
 * resolution, paginated listing, download/video links, mkdir/move/copy/rename/
 * trash, resumable upload task + S3 SigV4 upload, quota details.
 */
final class ThunderXDriver extends AbstractDriver
{
    private const API_URL = 'https://api-pan.xunleix.com/drive/v1';
    private const FILE_API_URL = self::API_URL . '/files';
    private const TASKS_API_URL = self::API_URL . '/tasks';
    private const XLUSER_API_URL = 'https://xluser-ssl.xunleix.com/v1';

    private const ALGORITHMS_DEFAULT = 'kVy0WbPhiE4v6oxXZ88DvoA3Q,lON/AUoZKj8/nBtcE85mVbkOaVdVa,rLGffQrfBKH0BgwQ33yZofvO3Or,FO6HWqw,GbgvyA2,L1NU9QvIQIH7DTRt,y7llk4Y8WfYflt6,iuDp1WPbV3HRZudZtoXChxH4HNVBX5ZALe,8C28RTXmVcco0,X5Xh,7xe25YUgfGgD0xW3ezFS,,CKCR,8EmDjBo6h3eLaK7U6vU2Qys0NsMx,t2TeZBXKqbdP09Arh9C3';
    private const CLIENT_ID = 'ZQL_zwA4qhHcoe_2';
    private const CLIENT_SECRET = 'Og9Vr1L8Ee6bh0olFxFDRg';
    private const CLIENT_VERSION = '1.06.0.2132';
    private const PACKAGE_NAME = 'com.thunder.downloader';
    private const DOWNLOAD_UA = 'Dalvik/2.1.0 (Linux; U; Android 13; M2004J7AC Build/SP1A.210812.016)';
    private const SDK_VERSION = '2.0.3.203100 ';

    private string $rootFolderId = '0';
    private string $loginType = 'user';
    private string $signType = 'algorithms';
    private string $username = '';
    private string $password = '';
    private string $refreshToken = '';
    /** @var array<int,string> */
    private array $algorithms = [];
    private string $timestamp = '';
    private string $captchaSign = '';
    private string $captchaToken = '';
    private string $deviceId = '';
    private string $clientId = '';
    private string $clientSecret = '';
    private string $clientVersion = '';
    private string $packageName = '';
    private string $userAgent = '';
    private string $downloadUserAgent = '';
    private bool $useVideoUrl = false;
    private string $userId = '';
    /** @var array<string,mixed>|null */
    private ?array $tokenResp = null;
    private ?\Closure $refreshTokenFunc = null;
    /** @var array<string,array<string,mixed>> */
    private array $infoCache = [];

    public static function info(): array
    {
        return self::metaInfo('ThunderX');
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

        $this->loginType = (string) ($this->addition['login_type'] ?? 'user');
        $this->signType = (string) ($this->addition['sign_type'] ?? 'algorithms');
        $this->username = (string) ($this->addition['username'] ?? '');
        $this->password = (string) ($this->addition['password'] ?? '');
        $this->refreshToken = (string) ($this->addition['refresh_token'] ?? '');
        $this->captchaSign = (string) ($this->addition['captcha_sign'] ?? '');
        $this->timestamp = (string) ($this->addition['timestamp'] ?? '');
        $this->captchaToken = trim((string) ($this->addition['captcha_token'] ?? ''));
        $this->useVideoUrl = self::toBool($this->addition['use_video_url'] ?? null, true);
        $this->clientId = (string) ($this->addition['client_id'] ?? self::CLIENT_ID);
        if ($this->clientId === '') {
            $this->clientId = self::CLIENT_ID;
        }
        $this->clientSecret = (string) ($this->addition['client_secret'] ?? self::CLIENT_SECRET);
        if ($this->clientSecret === '') {
            $this->clientSecret = self::CLIENT_SECRET;
        }
        $this->clientVersion = (string) ($this->addition['client_version'] ?? self::CLIENT_VERSION);
        if ($this->clientVersion === '') {
            $this->clientVersion = self::CLIENT_VERSION;
        }
        $this->packageName = (string) ($this->addition['package_name'] ?? self::PACKAGE_NAME);
        if ($this->packageName === '') {
            $this->packageName = self::PACKAGE_NAME;
        }
        $root = trim((string) ($this->addition['root_folder_id'] ?? '0'));
        $this->rootFolderId = $root !== '' ? $root : '0';

        $rawDevice = trim((string) ($this->addition['device_id'] ?? ''));
        if (strlen($rawDevice) === 32) {
            $this->deviceId = $rawDevice;
        } elseif ($this->loginType === 'user') {
            $this->deviceId = md5($this->username . $this->password);
        } else {
            $this->deviceId = md5($this->refreshToken);
        }
        $uaSeed = $this->loginType === 'user' ? md5($this->username . $this->password) : md5($this->refreshToken);
        $addUa = (string) ($this->addition['user_agent'] ?? '');
        if ($addUa !== '') {
            $this->userAgent = $addUa;
        } else {
            $this->userAgent = ThunderSupport::thunderXUserAgent(
                $uaSeed,
                self::CLIENT_ID,
                self::PACKAGE_NAME,
                self::SDK_VERSION,
                self::CLIENT_VERSION,
                ''
            );
        }
        $addDownloadUa = (string) ($this->addition['download_user_agent'] ?? '');
        $this->downloadUserAgent = $addDownloadUa !== '' ? $addDownloadUa : self::DOWNLOAD_UA;

        if ($this->signType === 'captcha_sign') {
            $this->algorithms = [];
        } else {
            $alg = (string) ($this->addition['algorithms'] ?? '');
            if ($alg === '') {
                $alg = self::ALGORITHMS_DEFAULT;
            }
            $this->algorithms = explode(',', $alg);
        }

        if ($this->loginType === 'refresh_token') {
            $token = $this->refreshToken($this->refreshToken);
            $this->tokenResp = $token;
            $this->refreshTokenFunc = function (): void {
                $this->tokenResp = $this->refreshToken((string) ($this->tokenResp['refresh_token'] ?? ''));
            };
        } else {
            $token = $this->login($this->username, $this->password);
            $this->tokenResp = $token;
            $this->refreshTokenFunc = function (): void {
                try {
                    $this->tokenResp = $this->refreshToken((string) ($this->tokenResp['refresh_token'] ?? ''));
                } catch (\Throwable) {
                    $this->tokenResp = $this->login($this->username, $this->password);
                }
            };
        }

        $uid = (string) ($this->tokenResp['user_id'] ?? '');
        if ($uid !== '') {
            $this->userId = $uid;
            $this->userAgent = ThunderSupport::thunderXUserAgent(
                $this->deviceId,
                self::CLIENT_ID,
                self::PACKAGE_NAME,
                self::SDK_VERSION,
                self::CLIENT_VERSION,
                $uid
            );
        }
    }

    private static function buildQuery(array $query): string
    {
        $parts = [];
        foreach ($query as $k => $v) {
            if (is_array($v)) {
                foreach ($v as $item) {
                    $parts[] = rawurlencode((string) $k) . '=' . rawurlencode((string) $item);
                }
            } else {
                if (is_bool($v)) {
                    $v = $v ? 'true' : 'false';
                }
                $parts[] = rawurlencode((string) $k) . '=' . rawurlencode((string) $v);
            }
        }
        return implode('&', $parts);
    }

    /**
     * @param array<string,string> $headers
     * @param array<string,mixed>|null $query
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed,error:string}
     */
    private function httpRequest(string $method, string $url, array $headers = [], mixed $body = null, ?array $query = null): array
    {
        if ($query !== null && $query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . self::buildQuery($query);
        }
        if (is_array($body)) {
            $body = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!isset($headers['Content-Type'])) {
                $headers['Content-Type'] = 'application/json';
            }
        } elseif (is_string($body) && $body !== '' && !isset($headers['Content-Type'])) {
            $headers['Content-Type'] = 'application/json';
        }
        return Http::request($method, $url, $body, $headers, ['timeout' => 30, 'follow' => false]);
    }

    /**
     * @param array<string,string> $headers
     * @param array<string,mixed>|null $query
     * @return array{json:array<string,mixed>,raw:string,status:int,headers:array<string,string>}
     */
    private function commonRequest(string $method, string $url, array $headers = [], mixed $body = null, ?array $query = null): array
    {
        $reqHeaders = array_merge([
            'User-Agent' => $this->userAgent,
            'Accept' => 'application/json;charset=UTF-8',
            'X-Device-Id' => $this->deviceId,
            'X-Client-Id' => $this->clientId,
            'X-Client-Version' => $this->clientVersion,
        ], $headers);
        $res = $this->httpRequest($method, $url, $reqHeaders, $body, $query);
        $json = is_array($res['json']) ? $res['json'] : [];
        $errorCode = (int) ($json['error_code'] ?? 0);
        $errorMsg = (string) ($json['error'] ?? '');
        $errorDesc = (string) ($json['error_description'] ?? '');
        if ($errorCode !== 0 || $errorMsg !== '' || $errorDesc !== '') {
            throw new ThunderApiException($errorCode, $errorMsg, $errorDesc);
        }
        return [
            'json' => $json,
            'raw' => $res['body'],
            'status' => $res['status'],
            'headers' => $res['headers'],
        ];
    }

    private static function getAction(string $method, string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path)) {
            $path = '';
        }
        return $method . ':' . $path;
    }

    /** @return array{0:string,1:string} */
    private function getCaptchaSign(): array
    {
        if (count($this->algorithms) === 0) {
            return [$this->timestamp, $this->captchaSign];
        }
        $timestamp = (string) ((int) floor(microtime(true) * 1000));
        $str = $this->clientId . $this->clientVersion . $this->packageName . $this->deviceId . $timestamp;
        foreach ($this->algorithms as $algorithm) {
            $str = md5($str . $algorithm);
        }
        return [$timestamp, '1.' . $str];
    }

    /** @param array<string,string> $metas */
    private function refreshCaptchaToken(string $action, array $metas): void
    {
        $param = [
            'action' => $action,
            'captcha_token' => $this->captchaToken,
            'client_id' => $this->clientId,
            'device_id' => $this->deviceId,
            'meta' => $metas,
            'redirect_uri' => 'xlaccsdk01://xbase.cloud/callback?state=harbor',
        ];
        $res = $this->commonRequest('POST', self::XLUSER_API_URL . '/shield/captcha/init', [], $param);
        $resp = $res['json'];
        $url = (string) ($resp['url'] ?? '');
        if ($url !== '') {
            throw new \RuntimeException('need verify: <a target="_blank" href="' . $url . '">Click Here</a>');
        }
        $token = (string) ($resp['captcha_token'] ?? '');
        if ($token === '') {
            throw new \RuntimeException('empty captchaToken');
        }
        $this->captchaToken = $token;
        $this->addition['captcha_token'] = $token;
    }

    private function refreshCaptchaTokenAtLogin(string $action, string $userId): void
    {
        [$timestamp, $sign] = $this->getCaptchaSign();
        $this->refreshCaptchaToken($action, [
            'client_version' => $this->clientVersion,
            'package_name' => $this->packageName,
            'user_id' => $userId,
            'timestamp' => $timestamp,
            'captcha_sign' => $sign,
        ]);
    }

    private function refreshCaptchaTokenInLogin(string $action, string $username): void
    {
        $metas = [];
        if (preg_match('/\w+([-+.]\w+)*@\w+([-.]\w+)*\.\w+([-.]\w+)*/', $username)) {
            $metas['email'] = $username;
        } elseif (strlen($username) >= 11 && strlen($username) <= 18) {
            $metas['phone_number'] = $username;
        } else {
            $metas['username'] = $username;
        }
        $this->refreshCaptchaToken($action, $metas);
    }

    /** @return array<string,mixed> */
    private function refreshToken(string $refreshToken): array
    {
        $res = $this->commonRequest('POST', self::XLUSER_API_URL . '/auth/token', [], [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
        ]);
        $resp = $res['json'];
        if ((string) ($resp['refresh_token'] ?? '') === '') {
            throw new \RuntimeException('empty token');
        }
        $this->refreshToken = (string) $resp['refresh_token'];
        $this->persistAddition(['refresh_token' => $this->refreshToken]);
        $resp['user_id'] = (string) ($resp['sub'] ?? '');
        return $resp;
    }

    /** @return array<string,mixed> */
    private function login(string $username, string $password): array
    {
        $url = self::XLUSER_API_URL . '/auth/signin';
        $this->refreshCaptchaTokenInLogin(self::getAction('POST', $url), $username);
        $res = $this->commonRequest('POST', $url, [], [
            'captcha_token' => $this->captchaToken,
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'username' => $username,
            'password' => $password,
        ]);
        $resp = $res['json'];
        if ((string) ($resp['refresh_token'] ?? '') !== '') {
            $this->refreshToken = (string) $resp['refresh_token'];
            $this->persistAddition(['refresh_token' => $this->refreshToken]);
        }
        $resp['user_id'] = (string) ($resp['sub'] ?? '');
        return $resp;
    }

    private function token(): string
    {
        if ($this->tokenResp === null) {
            throw new \RuntimeException('empty token');
        }
        return (string) ($this->tokenResp['token_type'] ?? '') . ' ' . (string) ($this->tokenResp['access_token'] ?? '');
    }

    /**
     * @param array<string,string> $headers
     * @param array<string,mixed>|null $query
     * @return array<string,mixed>
     */
    private function xunleiRequest(string $method, string $url, mixed $body = null, ?array $query = null, array $headers = []): array
    {
        if ($this->tokenResp === null) {
            throw new \RuntimeException('empty token');
        }
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $reqHeaders = array_merge($headers, [
                'Authorization' => $this->token(),
                'X-Captcha-Token' => $this->captchaToken,
            ]);
            try {
                $res = $this->commonRequest($method, $url, $reqHeaders, $body, $query);
                return $res['json'];
            } catch (ThunderApiException $e) {
                $code = $e->errorCode;
                if ($code === 0) {
                    return [];
                }
                if (in_array($code, [4122, 4121, 10, 16], true)) {
                    if ($this->refreshTokenFunc === null) {
                        throw $e;
                    }
                    ($this->refreshTokenFunc)();
                    continue;
                }
                if ($code === 9) {
                    $this->refreshCaptchaTokenAtLogin(self::getAction($method, $url), $this->userId);
                    continue;
                }
                throw $e;
            }
        }
        throw new \RuntimeException('request failed after retries');
    }

    /** @return array<int,array<string,mixed>> */
    private function getFiles(string $folderId): array
    {
        $files = [];
        $pageToken = '';
        for ($guard = 0; $guard < 10000; $guard++) {
            $json = $this->xunleiRequest('GET', self::FILE_API_URL, null, [
                'space' => '',
                '__type' => 'drive',
                'refresh' => 'true',
                '__sync' => 'true',
                'parent_id' => $folderId,
                'page_token' => $pageToken,
                'with_audit' => 'true',
                'limit' => '100',
                'filters' => '{"phase":{"eq":"PHASE_TYPE_COMPLETE"},"trashed":{"eq":false}}',
            ]);
            $rows = is_array($json['files'] ?? null) ? $json['files'] : [];
            foreach ($rows as $row) {
                if (is_array($row)) {
                    $files[] = $row;
                }
            }
            $next = (string) ($json['next_page_token'] ?? '');
            if ($next === '') {
                break;
            }
            $pageToken = $next;
        }
        return $files;
    }

    /** @param array<string,mixed> $f */
    private function fileToObj(array $f, string $internalPath): Obj
    {
        $obj = Obj::file(
            (string) ($f['name'] ?? ''),
            (int) ($f['size'] ?? 0),
            Util::parseTime($f['modified_time'] ?? null),
            Util::parseTime($f['created_time'] ?? null)
        );
        $obj->id = (string) ($f['id'] ?? '');
        $obj->isDir = (string) ($f['kind'] ?? '') === 'drive#folder';
        $obj->thumb = (string) ($f['thumbnail_link'] ?? '');
        $hash = (string) ($f['hash'] ?? '');
        if ($hash !== '') {
            $obj->hashInfo['gcid'] = $hash;
        }
        $obj->path = $internalPath;
        $obj->provider = 'ThunderX';
        return $obj;
    }

    /** @return array<string,mixed> */
    private function rootInfo(): array
    {
        return [
            'id' => $this->rootFolderId,
            'name' => '',
            'kind' => 'drive#folder',
            'parent_id' => '',
            'size' => '0',
        ];
    }

    /** @return array<string,mixed> */
    private function resolveInfo(string $internalPath): array
    {
        $internalPath = Path::fixAndClean('/' . ltrim($internalPath, '/'));
        if ($internalPath === '/') {
            return $this->rootInfo();
        }
        if (isset($this->infoCache[$internalPath])) {
            return $this->infoCache[$internalPath];
        }
        $parentId = $this->rootFolderId;
        $curPath = '/';
        $info = $this->rootInfo();
        foreach (explode('/', trim($internalPath, '/')) as $seg) {
            if ($seg === '') {
                continue;
            }
            $curPath = $curPath === '/' ? '/' . $seg : $curPath . '/' . $seg;
            if (isset($this->infoCache[$curPath])) {
                $info = $this->infoCache[$curPath];
                $parentId = (string) ($info['id'] ?? '');
                continue;
            }
            $found = null;
            foreach ($this->getFiles($parentId) as $row) {
                if ((string) ($row['name'] ?? '') === $seg) {
                    $found = $row;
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
        return $info;
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $parent = $this->resolveInfo($dir);
        $parentId = (string) ($parent['id'] ?? $this->rootFolderId);
        $out = [];
        foreach ($this->getFiles($parentId) as $row) {
            $name = (string) ($row['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $childPath = Path::join($dir, $name);
            $this->infoCache[$childPath] = $row;
            $out[] = $this->fileToObj($row, $childPath);
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = $this->rootFolderId;
            $obj->provider = 'ThunderX';
            return $obj;
        }
        return $this->fileToObj($this->resolveInfo($path), $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $raw = $this->resolveInfo($path);
        $id = $file->id !== '' ? $file->id : (string) ($raw['id'] ?? '');
        if ($id === '') {
            throw new \RuntimeException('missing file id');
        }
        $json = $this->xunleiRequest('GET', self::FILE_API_URL . '/' . rawurlencode($id));
        $url = (string) ($json['web_content_link'] ?? '');
        if ($this->useVideoUrl) {
            foreach ((array) ($json['medias'] ?? []) as $media) {
                $link = is_array($media) ? ($media['link']['url'] ?? '') : '';
                if ($link !== '') {
                    $url = (string) $link;
                    break;
                }
            }
        }
        if ($url === '') {
            throw new \RuntimeException('empty download url');
        }
        $size = $file->size > 0 ? $file->size : (int) ($raw['size'] ?? 0);
        return [
            'kind' => 'remote',
            'url' => $url,
            'headers' => ['User-Agent' => $this->downloadUserAgent],
            'contentLength' => $size,
        ];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $parent = $this->resolveInfo($parentDir);
        $this->xunleiRequest('POST', self::FILE_API_URL, [
            'kind' => 'drive#folder',
            'name' => $name,
            'parent_id' => (string) ($parent['id'] ?? ''),
        ]);
        $this->infoCache = [];
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $dst = $this->resolveInfo($dstDir);
        $size = (int) @filesize($sourceFile);
        if ($size < 0) {
            $size = 0;
        }
        $gcid = ThunderSupport::gcidFile($sourceFile);
        $json = $this->xunleiRequest('POST', self::FILE_API_URL, [
            'kind' => 'drive#file',
            'parent_id' => (string) ($dst['id'] ?? ''),
            'name' => $name,
            'size' => $size,
            'hash' => $gcid,
            'upload_type' => 'UPLOAD_TYPE_RESUMABLE',
        ]);
        if ((string) ($json['upload_type'] ?? '') === 'UPLOAD_TYPE_RESUMABLE') {
            $param = is_array($json['resumable']['params'] ?? null) ? $json['resumable']['params'] : [];
            ThunderSupport::s3Upload($param, $sourceFile, $size);
        }
        $this->infoCache = [];
    }

    public function remove(string $path, bool $isDir): void
    {
        $raw = $this->resolveInfo($path);
        $id = (string) ($raw['id'] ?? '');
        $this->xunleiRequest('PATCH', self::FILE_API_URL . '/' . rawurlencode($id) . '/trash', '{}');
        $this->infoCache = [];
    }

    public function rename(string $path, string $newName): void
    {
        $raw = $this->resolveInfo($path);
        $id = (string) ($raw['id'] ?? '');
        $this->xunleiRequest('PATCH', self::FILE_API_URL . '/' . rawurlencode($id), ['name' => $newName]);
        $this->infoCache = [];
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $src = $this->resolveInfo($srcPath);
        $dst = $this->resolveInfo($dstDir);
        $this->xunleiRequest('POST', self::FILE_API_URL . ':batchMove', [
            'to' => ['parent_id' => (string) ($dst['id'] ?? '')],
            'ids' => [(string) ($src['id'] ?? '')],
        ]);
        $this->infoCache = [];
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $src = $this->resolveInfo($srcPath);
        $dst = $this->resolveInfo($dstDir);
        $this->xunleiRequest('POST', self::FILE_API_URL . ':batchCopy', [
            'to' => ['parent_id' => (string) ($dst['id'] ?? '')],
            'ids' => [(string) ($src['id'] ?? '')],
        ]);
        $this->infoCache = [];
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function details(): ?array
    {
        $json = $this->xunleiRequest('GET', self::API_URL . '/about');
        $limit = (string) ($json['quota']['limit'] ?? '');
        $usage = (string) ($json['quota']['usage'] ?? '');
        if (!is_numeric($limit) || !is_numeric($usage)) {
            throw new \RuntimeException('invalid quota response');
        }
        $total = (int) $limit;
        $used = (int) $usage;
        return [
            'total_space' => $total,
            'used_space' => $used,
            'free_space' => max(0, $total - $used),
        ];
    }

    // ------------------------------------------------------------------
    // Seed rapid upload (port of drivers/thunderx/seed_rapid.go)
    // ------------------------------------------------------------------

    /** @return array<int,string> */
    public function rapidHashAlgos(): array
    {
        return ['gcid'];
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
        $gcid = trim((string) ($whole['gcid'] ?? ''));
        if (strlen($gcid) < 40) {
            throw new \RuntimeException('unavailable hash: gcid is required');
        }
        $name = (string) ($req['name'] ?? '');
        $size = (int) ($req['size'] ?? 0);
        if ($size < 0) {
            $size = 0;
        }
        $dst = $this->resolveInfo($dstDir);
        $json = $this->xunleiRequest('POST', self::FILE_API_URL, [
            'kind' => 'drive#file',
            'parent_id' => (string) ($dst['id'] ?? ''),
            'name' => $name,
            'size' => $size,
            'hash' => $gcid,
            'upload_type' => 'UPLOAD_TYPE_RESUMABLE',
        ]);
        if ((string) ($json['upload_type'] ?? '') === 'UPLOAD_TYPE_RESUMABLE') {
            throw new \RuntimeException('rapid upload failed: file hash mismatch');
        }
        $this->infoCache = [];
        $path = Path::join($dstDir, $name);
        $file = is_array($json['file'] ?? null) ? $json['file'] : [];
        if ($file !== []) {
            $obj = $this->fileToObj($file, $path);
        } else {
            $obj = Obj::file($name, $size, time(), time());
            $obj->path = $path;
            $obj->provider = 'ThunderX';
        }
        if (($obj->hashInfo['gcid'] ?? '') === '') {
            $obj->hashInfo['gcid'] = $gcid;
        }
        return $obj;
    }

    // ------------------------------------------------------------------
    // Offline download (ThunderX)
    // ------------------------------------------------------------------

    /** @return array<int,string> */
    public function offlineTools(): array
    {
        return ['ThunderX'];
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
        $dst = $this->resolveInfo($dstDir);
        $fileName = (string) ($options['file_name'] ?? '');
        $json = $this->xunleiRequest('POST', self::FILE_API_URL, [
            'kind' => 'drive#file',
            'name' => $fileName,
            'upload_type' => 'UPLOAD_TYPE_URL',
            'url' => ['url' => $uri],
            'params' => new \stdClass(),
            'parent_id' => (string) ($dst['id'] ?? ''),
        ]);
        $task = is_array($json['task'] ?? null) ? $json['task'] : [];
        $taskId = (string) ($task['id'] ?? '');
        if ($taskId === '') {
            throw new \RuntimeException('failed to add offline download task: empty task id');
        }
        return [
            'task_id' => $taskId,
            'status' => (string) ($task['phase'] ?? 'PHASE_TYPE_PENDING'),
            'raw' => $task,
        ];
    }

    /**
     * @return array{percent:float,status:int|string,done:bool,failed:bool,message:string,raw:mixed}
     */
    public function offlineDownloadStatus(string $taskId): array
    {
        $phases = ['PHASE_TYPE_RUNNING', 'PHASE_TYPE_ERROR', 'PHASE_TYPE_PENDING', 'PHASE_TYPE_COMPLETE'];
        $json = $this->xunleiRequest('GET', self::TASKS_API_URL, null, [
            'type' => 'offline',
            'thumbnail_size' => 'SIZE_SMALL',
            'limit' => '10000',
            'page_token' => '',
            'with' => 'reference_resource',
            'filters' => (string) json_encode(['phase' => ['in' => implode(',', $phases)]], JSON_UNESCAPED_SLASHES),
        ]);
        $tasks = is_array($json['tasks'] ?? null) ? $json['tasks'] : [];
        foreach ($tasks as $t) {
            if (!is_array($t) || (string) ($t['id'] ?? '') !== $taskId) {
                continue;
            }
            $phase = (string) ($t['phase'] ?? '');
            $done = $phase === 'PHASE_TYPE_COMPLETE';
            $failed = $phase === 'PHASE_TYPE_ERROR';
            $message = (string) ($t['message'] ?? $phase);
            return [
                'percent' => (float) ($t['progress'] ?? 0),
                'status' => $phase,
                'done' => $done,
                'failed' => $failed,
                'message' => $message,
                'raw' => $t,
            ];
        }
        return [
            'percent' => 0.0,
            'status' => 'deleted',
            'done' => false,
            'failed' => true,
            'message' => 'the task has been deleted',
            'raw' => null,
        ];
    }

    public function offlineDownloadRemove(string $taskId): void
    {
        $this->xunleiRequest('DELETE', self::TASKS_API_URL, null, [
            'task_ids' => $taskId,
            'delete_files' => 'false',
        ]);
    }
}
