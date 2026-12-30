<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/thunder (Xunlei Pan API v1, expert login/sign options).
 *
 * Features: v3 core login + captcha init/token, token refresh and retry,
 * captcha algorithm chain signing (MD5 loop) or fixed captcha_sign, GCID
 * hashing, path-to-ID resolution, paginated listing, video download links,
 * mkdir/move/copy/rename/trash, resumable upload task + S3 SigV4 upload and
 * quota details.
 *
 * Notes:
 *  - Rotated captcha/access/refresh tokens are kept in memory only.
 *  - S3 uploads use a self-contained SigV4 client (single PUT/multipart).
 */
final class ThunderDriver extends AbstractDriver
{
    private const API_URL = 'https://api-pan.xunlei.com/drive/v1';
    private const FILE_API_URL = self::API_URL . '/files';
    private const TASK_API_URL = self::API_URL . '/tasks';
    private const XLUSER_API_BASE_URL = 'https://xluser-ssl.xunlei.com';
    private const XLUSER_API_URL = self::XLUSER_API_BASE_URL . '/v1';

    private const SIGN_PROVIDER = 'access_end_point_token';
    private const APPID = '40';
    private const APPKEY = '34a062aaa22f906fca4fefe9fb3a3021';

    private const DEFAULT_ALGORITHMS = '9uJNVj/wLmdwKrJaVj/omlQ,Oz64Lp0GigmChHMf/6TNfxx7O9PyopcczMsnf,Eb+L7Ce+Ej48u,jKY0,ASr0zCl6v8W4aidjPK5KHd1Lq3t+vBFf41dqv5+fnOd,wQlozdg6r1qxh0eRmt3QgNXOvSZO6q/GXK,gmirk+ciAvIgA/cxUUCema47jr/YToixTT+Q6O,5IiCoM9B1/788ntB,P07JH0h6qoM6TSUAK2aL9T5s2QBVeY9JWvalf,+oK0AN';
    private const DEFAULT_UA = 'ANDROID-com.xunlei.downloadprovider/8.31.0.9726 netWorkType/5G appid/40 deviceName/Xiaomi_M2004j7ac deviceModel/M2004J7AC OSVersion/12 protocolVersion/301 platformVersion/10 sdkVersion/512000 Oauth2Client/0.9 (Linux 4_14_186-perf-gddfs8vbb238b) (JAVA 0)';
    private const DEFAULT_DOWNLOAD_UA = 'Dalvik/2.1.0 (Linux; U; Android 12; M2004J7AC Build/SP1A.210812.016)';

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
    private string $creditKey = '';
    private string $deviceId = '';
    private string $clientId = '';
    private string $clientSecret = '';
    private string $clientVersion = '';
    private string $packageName = '';
    private string $userAgent = '';
    private string $downloadUserAgent = '';
    private bool $useVideoUrl = false;
    private string $space = '';
    /** @var array<string,mixed>|null */
    private ?array $tokenResp = null;
    /** @var array<string,mixed>|null */
    private ?array $coreLoginResp = null;
    private ?\Closure $refreshTokenFunc = null;
    /** @var array<string,array<string,mixed>> */
    private array $infoCache = [];

    public static function info(): array
    {
        return self::metaInfo('Thunder');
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
        $this->creditKey = (string) ($this->addition['credit_key'] ?? '');
        $this->space = (string) ($this->addition['space'] ?? '');
        $this->useVideoUrl = self::toBool($this->addition['use_video_url'] ?? null, false);
        $this->clientId = (string) ($this->addition['client_id'] ?? 'Xp6vsxz_7IYVw2BB');
        if ($this->clientId === '') {
            $this->clientId = 'Xp6vsxz_7IYVw2BB';
        }
        $this->clientSecret = (string) ($this->addition['client_secret'] ?? 'Xp6vsy4tN9toTVdMSpomVdXpRmES');
        if ($this->clientSecret === '') {
            $this->clientSecret = 'Xp6vsy4tN9toTVdMSpomVdXpRmES';
        }
        $this->clientVersion = (string) ($this->addition['client_version'] ?? '8.31.0.9726');
        if ($this->clientVersion === '') {
            $this->clientVersion = '8.31.0.9726';
        }
        $this->packageName = (string) ($this->addition['package_name'] ?? 'com.xunlei.downloadprovider');
        if ($this->packageName === '') {
            $this->packageName = 'com.xunlei.downloadprovider';
        }
        $this->userAgent = (string) ($this->addition['user_agent'] ?? '');
        if ($this->userAgent === '') {
            $this->userAgent = self::DEFAULT_UA;
        }
        $this->downloadUserAgent = (string) ($this->addition['download_user_agent'] ?? '');
        if ($this->downloadUserAgent === '') {
            $this->downloadUserAgent = self::DEFAULT_DOWNLOAD_UA;
        }
        $root = trim((string) ($this->addition['root_folder_id'] ?? '0'));
        $this->rootFolderId = $root !== '' ? $root : '0';

        $addDevice = trim((string) ($this->addition['device_id'] ?? ''));
        if (strlen($addDevice) === 32) {
            $this->deviceId = $addDevice;
        } elseif ($this->loginType === 'user') {
            $this->deviceId = md5($this->username . $this->password);
        } else {
            $this->deviceId = md5($this->refreshToken);
        }

        if ($this->signType === 'captcha_sign') {
            $this->algorithms = [];
        } else {
            $alg = (string) ($this->addition['algorithms'] ?? '');
            if ($alg === '') {
                $alg = self::DEFAULT_ALGORITHMS;
            }
            $this->algorithms = explode(',', $alg);
        }

        if ($this->loginType === 'refresh_token') {
            $token = $this->refreshToken($this->refreshToken);
            $this->tokenResp = $token;
            $this->refreshTokenFunc = function (): void {
                $token = $this->refreshToken((string) ($this->tokenResp['refresh_token'] ?? ''));
                $this->tokenResp = $token;
            };
        } else {
            $token = $this->login($this->username, $this->password);
            $this->creditKey = '';
            $this->tokenResp = $token;
            $this->refreshTokenFunc = function (): void {
                try {
                    $token = $this->refreshToken((string) ($this->tokenResp['refresh_token'] ?? ''));
                    $this->tokenResp = $token;
                } catch (\Throwable) {
                    $token = $this->login($this->username, $this->password);
                    $this->creditKey = '';
                    $this->tokenResp = $token;
                }
            };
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
     * @param mixed $body array|string|null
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
     * Base request with common headers and ErrResp check.
     *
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
        $isError = true;
        if ($errorMsg === 'success') {
            $isError = false;
        } else {
            $isError = $errorCode !== 0 || $errorMsg !== '' || $errorDesc !== '';
        }
        if ($isError) {
            if ($errorMsg === 'review_panel') {
                $this->throwReviewError($json);
            }
            throw new ThunderApiException($errorCode, $errorMsg, $errorDesc);
        }
        return [
            'json' => $json,
            'raw' => $res['body'],
            'status' => $res['status'],
            'headers' => $res['headers'],
        ];
    }

    /** @param array<string,mixed> $json */
    private function throwReviewError(array $json): never
    {
        $deviceSign = ThunderSupport::generateDeviceSign($this->deviceId, $this->packageName, self::APPID, self::APPKEY);
        $reviewData = [
            'creditkey' => (string) ($json['creditkey'] ?? ''),
            'reviewurl' => (string) ($json['reviewurl'] ?? '') . '&deviceid=' . $deviceSign,
            'deviceid' => $deviceSign,
            'devicesign' => $deviceSign,
        ];
        $reviewJson = (string) json_encode($reviewData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        throw new \RuntimeException(<<<HTML

<div style="font-family: Arial, sans-serif; padding: 15px; border-radius: 5px; border: 1px solid #e0e0e0;">
    <h3 style="color: #d9534f; margin-top: 0;">
        <span style="font-size: 16px;">馃敀 鏈鐧诲綍闇€瑕侀獙璇?/span><br>
        <span style="font-size: 14px; font-weight: normal; color: #666;">This login requires verification</span>
    </h3>
    <p style="font-size: 14px; margin-bottom: 15px;">涓嬮潰鏄獙璇佹墍闇€瑕佺殑鏁版嵁锛屽叿浣撲娇鐢ㄦ柟娉曡鍙傜収瀵瑰簲鐨勯┍鍔ㄦ枃妗?br>
    <span style="color: #666; font-size: 13px;">Below are the relevant verification data. For specific usage methods, please refer to the corresponding driver documentation.</span></p>
    <div style="border: 1px solid #ddd; border-radius: 4px; padding: 10px; overflow-x: auto; font-family: 'Courier New', monospace; font-size: 13px;">
        <pre style="margin: 0; white-space: pre-wrap;"><code>{$reviewJson}</code></pre>
    </div>
</div>
HTML);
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
            'redirect_uri' => 'xlaccsdk01://xunlei.com/callback?state=harbor',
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
            throw new \RuntimeException('refresh token is empty');
        }
        $this->refreshToken = (string) $resp['refresh_token'];
        $this->persistAddition(['refresh_token' => $this->refreshToken]);
        return $resp;
    }

    /** @return array<string,mixed> */
    private function login(string $username, string $password): array
    {
        $sessionId = $this->coreLogin($username, $password);
        $url = self::XLUSER_API_URL . '/auth/signin/token';
        $this->refreshCaptchaTokenInLogin(self::getAction('POST', $url), $username);
        $res = $this->commonRequest('POST', $url, [], [
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'provider' => self::SIGN_PROVIDER,
            'signin_token' => $sessionId,
        ]);
        $token = is_array($res['json']) ? $res['json'] : [];
        if ((string) ($token['refresh_token'] ?? '') !== '') {
            $this->refreshToken = (string) $token['refresh_token'];
            $this->persistAddition(['refresh_token' => $this->refreshToken]);
        }
        return $token;
    }

    private function coreLogin(string $username, string $password): string
    {
        $url = self::XLUSER_API_BASE_URL . '/xluser.core.login/v3/login';
        $res = $this->commonRequest('POST', $url, [
            'User-Agent' => 'android-ok-http-client/xl-acc-sdk/version-5.0.12.512000',
        ], [
            'protocolVersion' => '301',
            'sequenceNo' => '1000012',
            'platformVersion' => '10',
            'isCompressed' => '0',
            'appid' => self::APPID,
            'clientVersion' => '8.31.0.9726',
            'peerID' => '00000000000000000000000000000000',
            'appName' => 'ANDROID-com.xunlei.downloadprovider',
            'sdkVersion' => '512000',
            'devicesign' => ThunderSupport::generateDeviceSign($this->deviceId, $this->packageName, self::APPID, self::APPKEY),
            'netWorkType' => 'WIFI',
            'providerName' => 'NONE',
            'deviceModel' => 'M2004J7AC',
            'deviceName' => 'Xiaomi_M2004j7ac',
            'OSVersion' => '12',
            'creditkey' => $this->creditKey,
            'hl' => 'zh-CN',
            'userName' => $username,
            'passWord' => $password,
            'verifyKey' => '',
            'verifyCode' => '',
            'isMd5Pwd' => '0',
        ]);
        $this->coreLoginResp = $res['json'];
        return (string) ($this->coreLoginResp['sessionID'] ?? '');
    }

    private function token(): string
    {
        if ($this->tokenResp === null) {
            throw new \RuntimeException('empty token');
        }
        return (string) ($this->tokenResp['token_type'] ?? '') . ' ' . (string) ($this->tokenResp['access_token'] ?? '');
    }

    /**
     * Authenticated request with token-refresh / captcha retry.
     *
     * @param array<string,string> $headers
     * @param array<string,mixed>|null $query
     * @return array<string,mixed> decoded JSON body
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
                    $userId = (string) ($this->tokenResp['user_id'] ?? '');
                    $this->refreshCaptchaTokenAtLogin(self::getAction($method, $url), $userId);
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
            $query = [
                'space' => $this->space,
                '__type' => 'drive',
                'refresh' => 'true',
                '__sync' => 'true',
                'parent_id' => $folderId,
                'page_token' => $pageToken,
                'with_audit' => 'true',
                'limit' => '100',
                'filters' => '{"phase":{"eq":"PHASE_TYPE_COMPLETE"},"trashed":{"eq":false}}',
            ];
            if ($this->space !== '') {
                $query['with'] = [
                    'withCategoryDiskMountPath',
                    'withCategoryDriveCachePath',
                    'withCategoryHistoryDownloadPath',
                    'withReadOnlyFS',
                ];
            }
            $json = $this->xunleiRequest('GET', self::FILE_API_URL, null, $query);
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
        $obj->provider = 'Thunder';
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
            'space' => $this->space,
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

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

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
            $obj->provider = 'Thunder';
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
        $json = $this->xunleiRequest('GET', self::FILE_API_URL . '/' . rawurlencode($id), null, ['space' => $this->space]);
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

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $parent = $this->resolveInfo($parentDir);
        $this->xunleiRequest('POST', self::FILE_API_URL, [
            'kind' => 'drive#folder',
            'name' => $name,
            'parent_id' => (string) ($parent['id'] ?? ''),
            'space' => $this->space,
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
            'space' => $this->space,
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
        $this->xunleiRequest('PATCH', self::FILE_API_URL . '/' . rawurlencode($id) . '/trash', '{}', ['space' => $this->space]);
        $this->infoCache = [];
    }

    public function rename(string $path, string $newName): void
    {
        $raw = $this->resolveInfo($path);
        $id = (string) ($raw['id'] ?? '');
        $this->xunleiRequest('PATCH', self::FILE_API_URL . '/' . rawurlencode($id), [
            'name' => $newName,
            'space' => $this->space,
        ]);
        $this->infoCache = [];
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $src = $this->resolveInfo($srcPath);
        $dst = $this->resolveInfo($dstDir);
        $this->xunleiRequest('POST', self::FILE_API_URL . ':batchMove', [
            'to' => ['parent_id' => (string) ($dst['id'] ?? '')],
            'ids' => [(string) ($src['id'] ?? '')],
            'space' => $this->space,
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
            'space' => $this->space,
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
    // Seed rapid upload (port of drivers/thunder/seed_rapid.go)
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
            'space' => $this->space,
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
            $obj->provider = 'Thunder';
        }
        if (($obj->hashInfo['gcid'] ?? '') === '') {
            $obj->hashInfo['gcid'] = $gcid;
        }
        return $obj;
    }

    // ------------------------------------------------------------------
    // Offline download (Thunder)
    // ------------------------------------------------------------------

    /** @return array<int,string> */
    public function offlineTools(): array
    {
        return ['Thunder'];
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
            'parent_id' => (string) ($dst['id'] ?? ''),
            'upload_type' => 'UPLOAD_TYPE_URL',
            'space' => $this->space,
            'url' => ['url' => $uri],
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
        $json = $this->xunleiRequest('GET', self::TASK_API_URL, null, [
            'type' => 'offline',
            'limit' => '10000',
            'page_token' => '',
            'space' => $this->space,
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
        $this->xunleiRequest('DELETE', self::TASK_API_URL, null, [
            'task_ids' => $taskId,
            'delete_files' => 'false',
            'space' => $this->space,
        ]);
    }
}
