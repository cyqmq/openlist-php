<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/thunder_browser (Xunlei Browser / Xunlei Pan API).
 *
 * Features: core login + captcha init/token, password/refresh_token login,
 * super-safe password space token, token/captcha refresh retry, algorithms or
 * captcha_sign signing, GCID hashing, path-to-ID resolution, paginated listing,
 * download/video links, mkdir/move/copy/rename/trash/delete, resumable upload
 * task + S3 SigV4 upload, quota details.
 */
final class ThunderBrowserDriver extends AbstractDriver
{
    private const API_URL = 'https://x-api-pan.xunlei.com/drive/v1';
    private const FILE_API_URL = self::API_URL . '/files';
    private const TASK_API_URL = self::API_URL . '/tasks';
    private const XLUSER_API_BASE_URL = 'https://xluser-ssl.xunlei.com';
    private const XLUSER_API_URL = self::XLUSER_API_BASE_URL . '/v1';

    private const FOLDER = 'drive#folder';
    private const FILE = 'drive#file';
    private const UPLOAD_TYPE_RESUMABLE = 'UPLOAD_TYPE_RESUMABLE';
    private const THUNDER_DRIVE_SPACE = '';
    private const THUNDER_DRIVE_SAFE_SPACE = 'SPACE_SAFE';
    private const THUNDER_BROWSER_DRIVE_SAFE_SPACE = 'SPACE_BROWSER_SAFE';
    private const THUNDER_DRIVE_FOLDER_TYPE = 'DEFAULT_ROOT';

    private const SIGN_PROVIDER = 'access_end_point_token';
    private const APPID = '22062';
    private const APPKEY = 'a5d7416858147a4ab99573872ffccef8';

    private const ALGORITHMS_DEFAULT = 'Cw4kArmKJ/aOiFTxnQ0ES+D4mbbrIUsFn,HIGg0Qfbpm5ThZ/RJfjoao4YwgT9/M,u/PUD,OlAm8tPkOF1qO5bXxRN2iFttuDldrg,FFIiM6sFhWhU7tIMVUKOF7CUv/KzgwwV8FE,yN,4m5mglrIHksI6wYdq,LXEfS7,T+p+C+F2yjgsUtiXWU/cMNYEtJI4pq7GofW,14BrGIEMXkbvFvZ49nDUfVCRcHYFOJ1BP1Y,kWIH3Row,RAmRTKNCjucPWC';
    private const CLIENT_ID = 'ZUBzD9J_XPXfn7f7';
    private const CLIENT_SECRET = 'yESVmHecEe6F0aou69vl-g';
    private const CLIENT_VERSION = '1.40.0.7208';
    private const PACKAGE_NAME = 'com.xunlei.browser';
    private const DOWNLOAD_UA = 'AndroidDownloadManager/13 (Linux; U; Android 13; M2004J7AC Build/SP1A.210812.016)';
    private const SDK_VERSION = '509300';

    private string $rootFolderId = '0';
    private string $loginType = 'user';
    private string $signType = 'algorithms';
    private string $username = '';
    private string $password = '';
    private string $refreshToken = '';
    private string $safePassword = '';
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
    private bool $useFluentPlay = false;
    private string $removeWay = '';
    /** @var array<string,mixed>|null */
    private ?array $tokenResp = null;
    /** @var array<string,mixed>|null */
    private ?array $coreLoginResp = null;
    private ?\Closure $refreshTokenFunc = null;
    /** @var array<string,array<string,mixed>> */
    private array $infoCache = [];

    public static function info(): array
    {
        return self::metaInfo('ThunderBrowser');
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
        $this->safePassword = (string) ($this->addition['safe_password'] ?? '');
        $this->captchaSign = (string) ($this->addition['captcha_sign'] ?? '');
        $this->timestamp = (string) ($this->addition['timestamp'] ?? '');
        $this->captchaToken = trim((string) ($this->addition['captcha_token'] ?? ''));
        $this->creditKey = (string) ($this->addition['credit_key'] ?? '');
        $this->useVideoUrl = self::toBool($this->addition['use_video_url'] ?? null, false);
        $this->useFluentPlay = self::toBool($this->addition['use_fluent_play'] ?? null, false);
        $this->removeWay = (string) ($this->addition['remove_way'] ?? '');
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

        $addUa = (string) ($this->addition['user_agent'] ?? '');
        if ($addUa !== '') {
            $this->userAgent = $addUa;
        } else {
            $seed = $this->loginType === 'user'
                ? md5($this->username . $this->password)
                : md5($this->refreshToken);
            $this->userAgent = ThunderSupport::browserUserAgent(
                $this->packageName,
                self::SDK_VERSION,
                $this->clientVersion,
                self::APPID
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
            $this->creditKey = '';
            $this->tokenResp = $token;
            $this->refreshTokenFunc = function (): void {
                try {
                    $this->tokenResp = $this->refreshToken((string) ($this->tokenResp['refresh_token'] ?? ''));
                } catch (\Throwable) {
                    $this->tokenResp = $this->login($this->username, $this->password);
                    $this->creditKey = '';
                }
            };
        }

        if ($this->safePassword !== '') {
            $this->setSpaceToken($this->getSafeAccessToken($this->safePassword));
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
            'User-Agent' => 'android-ok-http-client/xl-acc-sdk/version-5.0.9.509300',
        ], [
            'protocolVersion' => '301',
            'sequenceNo' => '1000010',
            'platformVersion' => '10',
            'isCompressed' => '0',
            'appid' => self::APPID,
            'clientVersion' => $this->clientVersion,
            'peerID' => '00000000000000000000000000000000',
            'appName' => 'ANDROID-com.xunlei.browser',
            'sdkVersion' => self::SDK_VERSION,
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

    private function spaceToken(): string
    {
        return (string) ($this->tokenResp['token'] ?? '');
    }

    private function setSpaceToken(string $token): void
    {
        if ($this->tokenResp === null) {
            $this->tokenResp = [];
        }
        $this->tokenResp['token'] = $token;
    }

    /** Port of EncryptPassword (MD5 hex of password). */
    private static function encryptPassword(string $password): string
    {
        return $password === '' ? '' : md5($password);
    }

    private function getSafeAccessToken(string $safePassword): string
    {
        $json = $this->xunleiRequest('POST', self::XLUSER_API_URL . '/password/check', [
            'scene' => 'box',
            'password' => self::encryptPassword($safePassword),
        ]);
        $token = (string) ($json['token'] ?? '');
        if ($token === '') {
            throw new \RuntimeException('SafePassword is incorrect ');
        }
        return $token;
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
                'X-Space-Authorization' => $this->spaceToken(),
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
                    if ($e->errorMsg === 'space_token_invalid') {
                        $token = $this->getSafeAccessToken($this->spaceToken());
                        $this->setSpaceToken($token);
                    }
                    if ($e->errorMsg === 'captcha_invalid') {
                        $userId = (string) ($this->tokenResp['user_id'] ?? '');
                        $this->refreshCaptchaTokenAtLogin(self::getAction($method, $url), $userId);
                    }
                    throw new \RuntimeException($e->errorMsg);
                }
                if ($e->errorMsg === 'captcha_invalid') {
                    $userId = (string) ($this->tokenResp['user_id'] ?? '');
                    $this->refreshCaptchaTokenAtLogin(self::getAction($method, $url), $userId);
                }
                throw $e;
            }
        }
        throw new \RuntimeException('request failed after retries');
    }

    /** @return array<int,array<string,mixed>> */
    private function getFiles(array $dirRaw): array
    {
        $dirId = (string) ($dirRaw['id'] ?? $this->rootFolderId);
        $folderSpace = (string) ($dirRaw['space'] ?? self::THUNDER_DRIVE_SPACE);
        $files = [];
        $pageToken = '';
        for ($guard = 0; $guard < 10000; $guard++) {
            $json = $this->xunleiRequest('GET', self::FILE_API_URL, null, [
                'parent_id' => $dirId,
                'page_token' => $pageToken,
                'space' => $folderSpace,
                'filters' => '{"trashed":{"eq":false}}',
                'with' => 'url',
                'with_audit' => 'true',
                'thumbnail_size' => 'SIZE_LARGE',
            ]);
            $rows = is_array($json['files'] ?? null) ? $json['files'] : [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                if ((string) ($row['folder_type'] ?? '') === self::THUNDER_DRIVE_FOLDER_TYPE
                    && (string) ($row['id'] ?? '') === ''
                    && (string) ($row['space'] ?? '') === ''
                    && $dirId !== '') {
                    continue;
                }
                $files[] = $row;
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
        $obj->isDir = (string) ($f['kind'] ?? '') === self::FOLDER;
        $obj->thumb = (string) ($f['thumbnail_link'] ?? '');
        $hash = (string) ($f['hash'] ?? '');
        if ($hash !== '') {
            $obj->hashInfo['gcid'] = $hash;
        }
        $obj->path = $internalPath;
        $obj->provider = 'ThunderBrowser';
        return $obj;
    }

    /** @return array<string,mixed> */
    private function rootInfo(): array
    {
        return [
            'id' => $this->rootFolderId,
            'name' => '',
            'kind' => self::FOLDER,
            'parent_id' => '',
            'size' => '0',
            'space' => self::THUNDER_DRIVE_SPACE,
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
        $parentInfo = $this->rootInfo();
        $curPath = '/';
        $info = $parentInfo;
        foreach (explode('/', trim($internalPath, '/')) as $seg) {
            if ($seg === '') {
                continue;
            }
            $curPath = $curPath === '/' ? '/' . $seg : $curPath . '/' . $seg;
            if (isset($this->infoCache[$curPath])) {
                $info = $this->infoCache[$curPath];
                $parentInfo = $info;
                continue;
            }
            $found = null;
            foreach ($this->getFiles($parentInfo) as $row) {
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
            $parentInfo = $found;
        }
        return $info;
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $parent = $this->resolveInfo($dir);
        $out = [];
        foreach ($this->getFiles($parent) as $row) {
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
            $obj->provider = 'ThunderBrowser';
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
        $json = $this->xunleiRequest('GET', self::FILE_API_URL . '/' . rawurlencode($id), null, [
            '_magic' => '2021',
            'space' => (string) ($raw['space'] ?? ''),
            'thumbnail_size' => 'SIZE_LARGE',
            'with' => 'url',
        ]);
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
            'kind' => self::FOLDER,
            'name' => $name,
            'parent_id' => (string) ($parent['id'] ?? ''),
            'space' => (string) ($parent['space'] ?? ''),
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
            'kind' => self::FILE,
            'parent_id' => (string) ($dst['id'] ?? ''),
            'name' => $name,
            'size' => $size,
            'hash' => $gcid,
            'upload_type' => self::UPLOAD_TYPE_RESUMABLE,
            'space' => (string) ($dst['space'] ?? ''),
        ]);
        if ((string) ($json['upload_type'] ?? '') === self::UPLOAD_TYPE_RESUMABLE) {
            $param = is_array($json['resumable']['params'] ?? null) ? $json['resumable']['params'] : [];
            ThunderSupport::s3Upload($param, $sourceFile, $size);
        }
        $this->infoCache = [];
    }

    public function remove(string $path, bool $isDir): void
    {
        $raw = $this->resolveInfo($path);
        $id = (string) ($raw['id'] ?? '');
        $space = (string) ($raw['space'] ?? '');
        $body = [
            'ids' => [$id],
            'space' => $space,
        ];
        if ($space === self::THUNDER_DRIVE_SPACE) {
            $this->xunleiRequest('PATCH', self::FILE_API_URL . '/' . rawurlencode($id) . '/trash', '{}');
        } elseif ($space === self::THUNDER_BROWSER_DRIVE_SAFE_SPACE || $space === self::THUNDER_DRIVE_SAFE_SPACE) {
            $this->xunleiRequest('POST', self::FILE_API_URL . ':batchDelete', $body);
        } elseif ($this->removeWay === 'delete') {
            $this->xunleiRequest('POST', self::FILE_API_URL . ':batchDelete', $body);
        } else {
            $this->xunleiRequest('POST', self::FILE_API_URL . ':batchTrash', $body);
        }
        $this->infoCache = [];
    }

    public function rename(string $path, string $newName): void
    {
        $raw = $this->resolveInfo($path);
        $id = (string) ($raw['id'] ?? '');
        $this->xunleiRequest('PATCH', self::FILE_API_URL . '/' . rawurlencode($id), [
            'name' => $newName,
        ], ['space' => (string) ($raw['space'] ?? '')]);
        $this->infoCache = [];
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $src = $this->resolveInfo($srcPath);
        $dst = $this->resolveInfo($dstDir);
        $srcSpace = (string) ($src['space'] ?? '');
        $this->xunleiRequest('POST', self::FILE_API_URL . ':batchMove', [
            'to' => [
                'parent_id' => (string) ($dst['id'] ?? ''),
                'space' => (string) ($dst['space'] ?? ''),
            ],
            'space' => $srcSpace,
            'ids' => [(string) ($src['id'] ?? '')],
        ], ['_from' => $srcSpace]);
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
        $srcSpace = (string) ($src['space'] ?? '');
        $this->xunleiRequest('POST', self::FILE_API_URL . ':batchCopy', [
            'to' => [
                'parent_id' => (string) ($dst['id'] ?? ''),
                'space' => (string) ($dst['space'] ?? ''),
            ],
            'space' => $srcSpace,
            'ids' => [(string) ($src['id'] ?? '')],
        ], ['_from' => $srcSpace]);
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
    // Seed rapid upload (port of drivers/thunder_browser/seed_rapid.go)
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
            'kind' => self::FILE,
            'parent_id' => (string) ($dst['id'] ?? ''),
            'name' => $name,
            'size' => $size,
            'hash' => $gcid,
            'upload_type' => self::UPLOAD_TYPE_RESUMABLE,
        ]);
        if ((string) ($json['upload_type'] ?? '') === self::UPLOAD_TYPE_RESUMABLE) {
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
            $obj->provider = 'ThunderBrowser';
        }
        if (($obj->hashInfo['gcid'] ?? '') === '') {
            $obj->hashInfo['gcid'] = $gcid;
        }
        return $obj;
    }

    // ------------------------------------------------------------------
    // Offline download (ThunderBrowser)
    // ------------------------------------------------------------------

    /** @return array<int,string> */
    public function offlineTools(): array
    {
        return ['ThunderBrowser'];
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
        if ($this->useFluentPlay) {
            $body = [
                'kind' => self::FILE,
                'name' => $fileName,
                'upload_type' => self::UPLOAD_TYPE_URL,
                'url' => ['url' => $uri],
                'params' => [
                    'cookie' => 'null',
                    'web_title' => '',
                    'lastSession' => '',
                    'flags' => '9',
                    'scene' => 'smart_spot_panel',
                    'referer' => 'https://x.xunlei.com',
                    'dedup_index' => '0',
                ],
                'need_dedup' => true,
                'folder_type' => 'FAVORITE',
                'space' => 'SPACE_FAVORITE',
            ];
            $query = ['_from' => 'FLUENT_PLAY/sniff_ball/fluent_play/SPACE_FAVORITE'];
        } else {
            $body = [
                'kind' => self::FILE,
                'name' => $fileName,
                'parent_id' => (string) ($dst['id'] ?? ''),
                'upload_type' => self::UPLOAD_TYPE_URL,
                'url' => ['url' => $uri],
                'space' => (string) ($dst['space'] ?? self::THUNDER_DRIVE_SPACE),
            ];
            $query = ['_from' => 'cloudadd/'];
        }
        $json = $this->xunleiRequest('POST', self::FILE_API_URL, $body, $query);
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
            'space' => 'default/*',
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
        $query = [
            'task_ids' => $taskId,
            '_t' => (string) (int) floor(microtime(true) * 1000),
        ];
        if ($this->useFluentPlay) {
            $query['space'] = 'SPACE_FAVORITE';
        }
        $this->xunleiRequest('DELETE', self::TASK_API_URL, null, $query);
    }
}
