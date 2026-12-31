<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\UploadCheckpoint;
use OpenList\Support\Util;

/**
 * Port of drivers/pikpak (PikPak drive API).
 *
 * Supports web/android/pc client profiles, username/password signin with
 * captcha-token refresh flow, refresh-token rotation, paginated listing,
 * path<->id resolution, download links, mkdir/move/rename/copy/trash and
 * resumable uploads through Aliyun OSS (single PUT <= 10 MiB, multipart for
 * larger files).
 */
final class PikpakDriver extends AbstractDriver
{
    private const ANDROID_CLIENT_ID = 'YNxT9w7GMdWvEOKa';
    private const ANDROID_CLIENT_SECRET = 'dbw2OtmVEeuUvIptb1Coyg';
    private const ANDROID_CLIENT_VERSION = '1.53.2';
    private const ANDROID_PACKAGE_NAME = 'com.pikcloud.pikpak';
    private const ANDROID_SDK_VERSION = '2.0.6.206003';
    private const WEB_CLIENT_ID = 'YUMx5nI8ZU8Ap8pm';
    private const WEB_CLIENT_SECRET = 'dbw2OtmVEeuUvIptb1Coyg';
    private const WEB_CLIENT_VERSION = '2.0.0';
    private const WEB_PACKAGE_NAME = 'mypikpak.com';
    private const WEB_SDK_VERSION = '8.0.3';
    private const PC_CLIENT_ID = 'YvtoWO6GNHiuCl7x';
    private const PC_CLIENT_SECRET = '1NIH5R1IEe2pAxZE3hv3uA';
    private const PC_CLIENT_VERSION = 'undefined';
    private const PC_PACKAGE_NAME = 'mypikpak.com';
    private const PC_SDK_VERSION = '8.0.3';

    private const OSS_USER_AGENT = 'aliyun-sdk-android/2.9.13(Linux/Android 14/M2004j7ac;UKQ1.231108.001)';
    private const OSS_SECURITY_TOKEN_HEADER = 'X-OSS-Security-Token';

    private const ANDROID_ALGORITHMS = [
        'SOP04dGzk0TNO7t7t9ekDbAmx+eq0OI1ovEx',
        'nVBjhYiND4hZ2NCGyV5beamIr7k6ifAsAbl',
        'Ddjpt5B/Cit6EDq2a6cXgxY9lkEIOw4yC1GDF28KrA',
        'VVCogcmSNIVvgV6U+AochorydiSymi68YVNGiz',
        'u5ujk5sM62gpJOsB/1Gu/zsfgfZO',
        'dXYIiBOAHZgzSruaQ2Nhrqc2im',
        'z5jUTBSIpBN9g4qSJGlidNAutX6',
        'KJE2oveZ34du/g1tiimm',
    ];

    private const WEB_ALGORITHMS = [
        'C9qPpZLN8ucRTaTiUMWYS9cQvWOE',
        '+r6CQVxjzJV6LCV',
        'F',
        'pFJRC',
        '9WXYIDGrwTCz2OiVlgZa90qpECPD6olt',
        '/750aCr4lm/Sly/c',
        'RB+DT/gZCrbV',
        '',
        'CyLsf7hdkIRxRm215hl',
        '7xHvLi2tOYP0Y92b',
        'ZGTXXxu8E/MIWaEDB+Sm/',
        '1UI3',
        'E7fP5Pfijd+7K+t6Tg/NhuLq0eEUVChpJSkrKxpO',
        'ihtqpG6FMt65+Xk+tWUH2',
        'NhXXU9rg4XXdzo7u5o',
    ];

    private const PC_ALGORITHMS = [
        'KHBJ07an7ROXDoK7Db',
        'G6n399rSWkl7WcQmw5rpQInurc1DkLmLJqE',
        'JZD1A3M4x+jBFN62hkr7VDhkkZxb9g3rWqRZqFAAb',
        'fQnw/AmSlbbI91Ik15gpddGgyU7U',
        '/Dv9JdPYSj3sHiWjouR95NTQff',
        'yGx2zuTjbWENZqecNI+edrQgqmZKP',
        'ljrbSzdHLwbqcRn',
        'lSHAsqCkGDGxQqqwrVu',
        'TsWXI81fD1',
        'vk7hBjawK/rOSrSWajtbMk95nfgf3',
    ];

    private string $platform = 'web';
    private string $clientId = '';
    private string $clientSecret = '';
    private string $clientVersion = '';
    private string $packageName = '';
    /** @var array<int,string> */
    private array $algorithms = [];
    private string $deviceId = '';
    private string $userAgent = '';
    private string $captchaToken = '';
    private string $userId = '';
    private string $refreshToken = '';
    private string $accessToken = '';
    private string $rootId = '0';
    private string $username = '';
    private string $password = '';
    private bool $disableMediaLink = true;
    private bool $skipVerification = false;

    public static function info(): array
    {
        return self::metaInfo('PikPak');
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
        parent::persistAddition($this->addition);
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();

        $this->username = (string) ($this->addition['username'] ?? '');
        $this->password = (string) ($this->addition['password'] ?? '');
        $this->platform = strtolower(trim((string) ($this->addition['platform'] ?? 'web')));
        if ($this->platform === '') {
            $this->platform = 'web';
        }
        $root = trim((string) ($this->addition['root_folder_id'] ?? ''));
        $this->rootId = $root !== '' ? $root : '0';
        $configuredCaptcha = (string) ($this->addition['captcha_token'] ?? '');
        $this->refreshToken = (string) ($this->addition['refresh_token'] ?? '');
        $this->captchaToken = '';
        $this->disableMediaLink = self::toBool($this->addition['disable_media_link'] ?? null, true);
        $this->skipVerification = self::toBool($this->addition['skip_verification'] ?? null, false);

        $configuredDevice = (string) ($this->addition['device_id'] ?? '');
        $this->deviceId = $configuredDevice;
        $credHash = md5($this->username . $this->password);

        if ($this->platform === 'android') {
            $this->clientId = self::ANDROID_CLIENT_ID;
            $this->clientSecret = self::ANDROID_CLIENT_SECRET;
            $this->clientVersion = self::ANDROID_CLIENT_VERSION;
            $this->packageName = self::ANDROID_PACKAGE_NAME;
            $this->algorithms = self::ANDROID_ALGORITHMS;
            $this->userAgent = $this->buildCustomUserAgent(
                $credHash,
                self::ANDROID_CLIENT_ID,
                self::ANDROID_PACKAGE_NAME,
                self::ANDROID_SDK_VERSION,
                self::ANDROID_CLIENT_VERSION,
                self::ANDROID_PACKAGE_NAME,
                ''
            );
        } elseif ($this->platform === 'pc') {
            $this->clientId = self::PC_CLIENT_ID;
            $this->clientSecret = self::PC_CLIENT_SECRET;
            $this->clientVersion = self::PC_CLIENT_VERSION;
            $this->packageName = self::PC_PACKAGE_NAME;
            $this->algorithms = self::PC_ALGORITHMS;
            $this->userAgent = 'MainWindow Mozilla/5.0 (Windows NT 10.0; WOW64) AppleWebKit/537.36 (KHTML, like Gecko) PikPak/2.6.11.4955 Chrome/100.0.4896.160 Electron/18.3.15 Safari/537.36';
        } else {
            $this->platform = 'web';
            $this->clientId = self::WEB_CLIENT_ID;
            $this->clientSecret = self::WEB_CLIENT_SECRET;
            $this->clientVersion = self::WEB_CLIENT_VERSION;
            $this->packageName = self::WEB_PACKAGE_NAME;
            $this->algorithms = self::WEB_ALGORITHMS;
            $this->userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/117.0.0.0 Safari/537.36';
        }

        if ($configuredCaptcha !== '' && $this->refreshToken === '') {
            $this->captchaToken = $configuredCaptcha;
        }
        if ($configuredDevice !== '') {
            $this->deviceId = $configuredDevice;
        } else {
            $this->deviceId = $credHash;
            $this->addition['device_id'] = $this->deviceId;
            $this->persistState();
        }

        if ($this->refreshToken !== '') {
            $this->refreshToken($this->refreshToken);
        } else {
            $this->login();
        }

        $this->refreshCaptchaTokenAtLogin($this->getAction('GET', 'https://api-drive.mypikpak.net/drive/v1/files'), $this->userId);

        if ($this->platform === 'android') {
            $this->userAgent = $this->buildCustomUserAgent(
                $credHash,
                self::ANDROID_CLIENT_ID,
                self::ANDROID_PACKAGE_NAME,
                self::ANDROID_SDK_VERSION,
                self::ANDROID_CLIENT_VERSION,
                self::ANDROID_PACKAGE_NAME,
                $this->userId
            );
        }

        $this->addition['refresh_token'] = $this->refreshToken;
        $this->addition['device_id'] = $this->deviceId;
        $this->addition['captcha_token'] = $this->captchaToken;
        $this->persistState();
    }

    private static function md5Hex(string $s): string
    {
        return md5($s);
    }

    private function generateDeviceSign(string $deviceId, string $packageName): string
    {
        $sha1 = sha1($deviceId . $packageName . '1' . 'appkey');
        $md5 = md5($sha1);
        return 'div101.' . $deviceId . $md5;
    }

    private function buildCustomUserAgent(
        string $deviceId,
        string $clientId,
        string $appName,
        string $sdkVersion,
        string $clientVersion,
        string $packageName,
        string $userId
    ): string {
        $deviceSign = $this->generateDeviceSign($deviceId, $packageName);
        $out = '';
        $out .= 'ANDROID-' . $appName . '/' . $clientVersion . ' ';
        $out .= 'protocolVersion/200 ';
        $out .= 'accesstype/ ';
        $out .= 'clientid/' . $clientId . ' ';
        $out .= 'clientversion/' . $clientVersion . ' ';
        $out .= 'action_type/ ';
        $out .= 'networktype/WIFI ';
        $out .= 'sessionid/ ';
        $out .= 'deviceid/' . $deviceId . ' ';
        $out .= 'providername/NONE ';
        $out .= 'devicesign/' . $deviceSign . ' ';
        $out .= 'refresh_token/ ';
        $out .= 'sdkversion/' . $sdkVersion . ' ';
        $out .= 'datetime/' . (string) (int) floor(microtime(true) * 1000) . ' ';
        $out .= 'usrno/' . $userId . ' ';
        $out .= 'appname/android-' . $appName . ' ';
        $out .= 'session_origin/ ';
        $out .= 'grant_type/ ';
        $out .= 'appid/ ';
        $out .= 'clientip/ ';
        $out .= 'devicename/Xiaomi_M2004j7ac ';
        $out .= 'osversion/13 ';
        $out .= 'platformversion/10 ';
        $out .= 'accessmode/ ';
        $out .= 'devicemodel/M2004J7AC ';
        return $out;
    }

    /** @return array{0:string,1:string} */
    private function getCaptchaSign(): array
    {
        $timestamp = (string) (int) floor(microtime(true) * 1000);
        $str = $this->clientId . $this->clientVersion . $this->packageName . $this->deviceId . $timestamp;
        foreach ($this->algorithms as $algorithm) {
            $str = self::md5Hex($str . $algorithm);
        }
        return [$timestamp, '1.' . $str];
    }

    private function getAction(string $method, string $url): string
    {
        $urlPath = '/';
        if (preg_match('~://[^/]+((/[^/\s?#]+)*)~', $url, $m) && isset($m[1])) {
            $urlPath = $m[1] === '' ? '/' : $m[1];
        }
        return strtoupper($method) . ':' . $urlPath;
    }

    private static function errString(int $code, string $msg, string $desc): string
    {
        return 'ErrorCode: ' . $code . ' ,Error: ' . $msg . ' ,ErrorDescription: ' . $desc . ' ';
    }

    /**
     * @param array<string,mixed>|null $query
     * @param array<string,mixed> $headers
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed,error:string}
     */
    private function rawHttp(string $method, string $url, ?array $query = null, mixed $body = null, array $headers = []): array
    {
        $opts = [];
        if ($query !== null) {
            $opts['query'] = $query;
        }
        return Http::request($method, $url, $body, $headers, $opts);
    }

    /**
     * @param array<string,mixed> $res
     * @return array{code:int,msg:string,desc:string}
     */
    private static function extractError(array $res): array
    {
        $json = is_array($res['json'] ?? null) ? $res['json'] : [];
        $code = (int) ($json['error_code'] ?? 0);
        $msg = (string) ($json['error'] ?? '');
        $desc = (string) ($json['error_description'] ?? '');
        return ['code' => $code, 'msg' => $msg, 'desc' => $desc];
    }

    private function login(): void
    {
        if ($this->username === '' || $this->password === '') {
            throw new \RuntimeException('username or password is empty');
        }
        $this->accessToken = '';
        $url = 'https://user.mypikpak.net/v1/auth/signin';
        $this->refreshCaptchaTokenInLogin($this->getAction('POST', $url), $this->username);

        $res = $this->rawHttp('POST', $url, ['client_id' => $this->clientId], [
            'captcha_token' => $this->captchaToken,
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'username' => $this->username,
            'password' => $this->password,
        ]);
        $err = self::extractError($res);
        if ($err['code'] !== 0) {
            throw new \RuntimeException(self::errString($err['code'], $err['msg'], $err['desc']));
        }
        if ($res['status'] >= 400) {
            throw new \RuntimeException('login failed, status: ' . $res['status'] . ': ' . mb_substr($res['body'], 0, 300));
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        $refresh = (string) ($json['refresh_token'] ?? '');
        $access = (string) ($json['access_token'] ?? '');
        if ($access === '' || $refresh === '') {
            throw new \RuntimeException('login failed: server returned empty tokens');
        }
        $this->refreshToken = $refresh;
        $this->accessToken = $access;
        $this->userId = (string) ($json['sub'] ?? '');
        $this->addition['refresh_token'] = $this->refreshToken;
        $this->persistState();
    }

    private function refreshToken(string $refreshToken): void
    {
        $url = 'https://user.mypikpak.net/v1/auth/token';
        $res = $this->rawHttp('POST', $url, ['client_id' => $this->clientId], [
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
        ], ['User-Agent' => '']);
        $err = self::extractError($res);
        if ($err['code'] !== 0) {
            if ($err['code'] === 4126) {
                if ($this->username === '' || $this->password === '') {
                    throw new \RuntimeException('refresh_token invalid, please re-provide refresh_token');
                }
                $this->login();
                return;
            }
            $msg = self::errString($err['code'], $err['msg'], $err['desc']);
            $this->storage['status'] = $msg;
            throw new \RuntimeException($msg);
        }
        if ($res['status'] >= 400) {
            $msg = 'request failed, status: ' . $res['status'] . ': ' . mb_substr($res['body'], 0, 300);
            $this->storage['status'] = $msg;
            throw new \RuntimeException($msg);
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        $newAccess = (string) ($json['access_token'] ?? '');
        $newRefresh = (string) ($json['refresh_token'] ?? '');
        if ($newAccess === '' || $newRefresh === '') {
            throw new \RuntimeException('refresh failed: server returned empty tokens');
        }
        $this->storage['status'] = 'work';
        $this->refreshToken = $newRefresh;
        $this->accessToken = $newAccess;
        $this->userId = (string) ($json['sub'] ?? '');
        $this->addition['refresh_token'] = $this->refreshToken;
        $this->persistState();
    }

    /**
     * Go Common.request equivalent.
     *
     * @param array<string,mixed>|null $query
     * @param mixed $body
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed,error:string}
     */
    private function request(string $method, string $url, ?array $query = null, mixed $body = null, int $depth = 0): array
    {
        if ($depth > 4) {
            throw new \RuntimeException('too many retries');
        }
        $headers = [
            'User-Agent' => $this->userAgent,
            'X-Device-ID' => $this->deviceId,
            'X-Captcha-Token' => $this->captchaToken,
        ];
        if ($this->accessToken !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->accessToken;
        }
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        $res = $this->rawHttp($method, $url, $query, $body, $headers);
        $err = self::extractError($res);
        $code = $err['code'];
        if ($code === 0) {
            if ($res['status'] >= 400 && !is_array($res['json'])) {
                throw new \RuntimeException('request failed, status: ' . $res['status'] . ': ' . mb_substr($res['body'], 0, 300));
            }
            return $res;
        }
        if (in_array($code, [4122, 4121, 16], true)) {
            if (str_contains($url, '/v1/auth/') || str_contains($url, '/v1/shield/captcha/')) {
                throw new \RuntimeException($err['msg']);
            }
            $this->refreshToken($this->refreshToken);
            return $this->request($method, $url, $query, $body, $depth + 1);
        }
        if ($code === 9) {
            if (str_contains($url, '/v1/shield/captcha/')) {
                throw new \RuntimeException($err['msg']);
            }
            $this->refreshCaptchaTokenAtLogin($this->getAction($method, $url), $this->userId);
            return $this->request($method, $url, $query, $body, $depth + 1);
        }
        if ($code === 10) {
            throw new \RuntimeException($err['desc']);
        }
        throw new \RuntimeException($err['msg'] !== '' ? $err['msg'] : self::errString($err['code'], $err['msg'], $err['desc']));
    }

    private function refreshCaptchaTokenAtLogin(string $action, string $userId): void
    {
        [$ts, $sign] = $this->getCaptchaSign();
        $metas = [
            'client_version' => $this->clientVersion,
            'package_name' => $this->packageName,
            'user_id' => $userId,
            'timestamp' => $ts,
            'captcha_sign' => $sign,
        ];
        $this->refreshCaptchaToken($action, $metas);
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
        [$ts, $sign] = $this->getCaptchaSign();
        $metas['client_version'] = $this->clientVersion;
        $metas['package_name'] = $this->packageName;
        $metas['timestamp'] = $ts;
        $metas['captcha_sign'] = $sign;
        $this->refreshCaptchaToken($action, $metas);
    }

    /** @param array<string,string> $metas */
    private function refreshCaptchaToken(string $action, array $metas): void
    {
        $param = [
            'action' => $action,
            'captcha_token' => $this->captchaToken,
            'client_id' => $this->clientId,
            'device_id' => $this->deviceId,
            'meta' => $metas === [] ? new \stdClass() : $metas,
            'redirect_uri' => 'xlaccsdk01://xbase.cloud/callback?state=harbor',
        ];
        $res = $this->request('POST', 'https://user.mypikpak.net/v1/shield/captcha/init', ['client_id' => $this->clientId], $param);
        $err = self::extractError($res);
        if ($err['code'] !== 0 || $err['msg'] !== '' || $err['desc'] !== '') {
            throw new \RuntimeException(self::errString($err['code'], $err['msg'], $err['desc']));
        }
        $json = is_array($res['json']) ? $res['json'] : [];
        $url = (string) ($json['url'] ?? '');
        if ($url !== '' && !$this->skipVerification) {
            throw new \RuntimeException('need verify: <a target="_blank" href="' . $url . '">Click Here</a>');
        }
        $this->captchaToken = (string) ($json['captcha_token'] ?? '');
        $this->addition['captcha_token'] = $this->captchaToken;
        $this->persistState();
    }

    /** @return array<int,array<string,mixed>> */
    private function getFiles(string $parentId): array
    {
        $res = [];
        $pageToken = 'first';
        while ($pageToken !== '') {
            if ($pageToken === 'first') {
                $pageToken = '';
            }
            $query = [
                'parent_id' => $parentId,
                'thumbnail_size' => 'SIZE_LARGE',
                'with_audit' => 'true',
                'limit' => '100',
                'filters' => '{"phase":{"eq":"PHASE_TYPE_COMPLETE"},"trashed":{"eq":false}}',
                'page_token' => $pageToken,
            ];
            $resp = $this->request('GET', 'https://api-drive.mypikpak.net/drive/v1/files', $query);
            $json = is_array($resp['json']) ? $resp['json'] : [];
            foreach ((array) ($json['files'] ?? []) as $f) {
                if (is_array($f)) {
                    $res[] = $f;
                }
            }
            $pageToken = (string) ($json['next_page_token'] ?? '');
        }
        return $res;
    }

    /** @param array<string,mixed> $f */
    private function fileToObj(array $f, string $internalPath = ''): Obj
    {
        $o = new Obj();
        $o->id = (string) ($f['id'] ?? '');
        $o->name = (string) ($f['name'] ?? '');
        $o->size = (int) (string) ($f['size'] ?? '0');
        $o->isDir = (string) ($f['kind'] ?? '') === 'drive#folder';
        $o->created = Util::parseTime($f['created_time'] ?? null);
        $o->modified = Util::parseTime($f['modified_time'] ?? ($f['created_time'] ?? null));
        $o->thumb = (string) ($f['thumbnail_link'] ?? '');
        $hash = (string) ($f['hash'] ?? '');
        if ($hash !== '') {
            $o->hashInfo['gcid'] = $hash;
        }
        $o->path = $internalPath;
        $o->provider = 'PikPak';
        return $o;
    }

    /** @return array<string,mixed> */
    private function rootFile(): array
    {
        return ['id' => $this->rootId, 'kind' => 'drive#folder', 'name' => '', 'size' => '0'];
    }

    /** @return array<string,mixed> */
    private function resolveFile(string $internalPath): array
    {
        $internalPath = Path::fixAndClean('/' . ltrim($internalPath, '/'));
        if ($internalPath === '/') {
            return $this->rootFile();
        }
        $current = $this->rootFile();
        foreach (explode('/', trim($internalPath, '/')) as $seg) {
            if ($seg === '') {
                continue;
            }
            $found = null;
            foreach ($this->getFiles((string) $current['id']) as $f) {
                if ((string) ($f['name'] ?? '') === $seg) {
                    $found = $f;
                    break;
                }
            }
            if ($found === null) {
                throw new \RuntimeException('object not found');
            }
            $current = $found;
        }
        return $current;
    }

    private function resolveId(string $internalPath): string
    {
        return (string) ($this->resolveFile($internalPath)['id'] ?? '');
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    /** @return array<int,Obj> */
    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $id = $this->resolveId($dir);
        $out = [];
        foreach ($this->getFiles($id) as $f) {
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
            $obj->id = $this->rootId;
            $obj->provider = 'PikPak';
            return $obj;
        }
        $file = $this->resolveFile($path);
        return $this->fileToObj($file, $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $id = $file->id !== '' ? $file->id : $this->resolveId($path);
        if ($id === '') {
            throw new \RuntimeException('missing file id');
        }
        $query = [
            '_magic' => '2021',
            'usage' => 'FETCH',
            'thumbnail_size' => 'SIZE_LARGE',
        ];
        if (!$this->disableMediaLink) {
            $query['usage'] = 'CACHE';
        }
        $resp = $this->request('GET', 'https://api-drive.mypikpak.net/drive/v1/files/' . rawurlencode($id), $query);
        $json = is_array($resp['json']) ? $resp['json'] : [];
        $url = (string) ($json['web_content_link'] ?? '');
        if (!$this->disableMediaLink) {
            $medias = $json['medias'] ?? [];
            if (is_array($medias) && isset($medias[0]) && is_array($medias[0])) {
                $mediaUrl = (string) ($medias[0]['link']['url'] ?? '');
                if ($mediaUrl !== '') {
                    $url = $mediaUrl;
                }
            }
        }
        if ($url === '') {
            throw new \RuntimeException('empty download link');
        }
        return ['kind' => 'redirect', 'url' => $url];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $parentId = $this->resolveId($parentDir);
        $this->request('POST', 'https://api-drive.mypikpak.net/drive/v1/files', null, [
            'kind' => 'drive#folder',
            'parent_id' => $parentId,
            'name' => $name,
        ]);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $src = $this->resolveFile($srcPath);
        $srcId = (string) ($src['id'] ?? '');
        $dstId = $this->resolveId($dstDir);
        $this->request('POST', 'https://api-drive.mypikpak.net/drive/v1/files:batchMove', null, [
            'ids' => [$srcId],
            'to' => ['parent_id' => $dstId],
        ]);
        $base = (string) ($src['name'] ?? Path::base($srcPath));
        if ($newName !== '' && $newName !== $base) {
            $this->renameById($srcId, $newName);
        }
    }

    public function rename(string $path, string $newName): void
    {
        $id = $this->resolveId($path);
        $this->renameById($id, $newName);
    }

    private function renameById(string $id, string $newName): void
    {
        $this->request('PATCH', 'https://api-drive.mypikpak.net/drive/v1/files/' . rawurlencode($id), null, [
            'name' => $newName,
        ]);
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $src = $this->resolveFile($srcPath);
        $srcId = (string) ($src['id'] ?? '');
        $dstId = $this->resolveId($dstDir);
        $base = (string) ($src['name'] ?? Path::base($srcPath));
        $this->request('POST', 'https://api-drive.mypikpak.net/drive/v1/files:batchCopy', null, [
            'ids' => [$srcId],
            'to' => ['parent_id' => $dstId],
        ]);
        if ($newName !== '' && $newName !== $base) {
            $newId = '';
            foreach ($this->getFiles($dstId) as $f) {
                if ((string) ($f['name'] ?? '') === $base) {
                    $newId = (string) ($f['id'] ?? '');
                    break;
                }
            }
            if ($newId === '') {
                throw new \RuntimeException('object not found after copy');
            }
            $this->renameById($newId, $newName);
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $id = $this->resolveId($path);
        $this->request('POST', 'https://api-drive.mypikpak.net/drive/v1/files:batchTrash', null, [
            'ids' => [$id],
        ]);
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $dstId = $this->resolveId($dstDir);
        $size = (int) filesize($sourceFile);
        $gcid = $this->gcidFile($sourceFile, $size);
        if ($size <= 10 * 1024 * 1024) {
            $resp = $this->request('POST', 'https://api-drive.mypikpak.net/drive/v1/files', null, [
                'kind' => 'drive#file',
                'name' => $name,
                'size' => $size,
                'hash' => strtoupper($gcid),
                'upload_type' => 'UPLOAD_TYPE_RESUMABLE',
                'objProvider' => ['provider' => 'UPLOAD_TYPE_UNKNOWN'],
                'parent_id' => $dstId,
                'folder_type' => 'NORMAL',
            ]);
            $json = is_array($resp['json']) ? $resp['json'] : [];
            $resumable = $json['resumable'] ?? null;
            if (!is_array($resumable)) {
                // instant (rapid) upload succeeded
                return;
            }
            $params = is_array($resumable['params'] ?? null) ? $resumable['params'] : [];
            $params['endpoint'] = $this->normalizeUploadEndpoint((string) ($params['endpoint'] ?? ''), (string) ($params['bucket'] ?? ''));
            $this->uploadByOSS($params, $sourceFile, $size);
            return;
        }

        $checkpoint = UploadCheckpoint::forUpload(
            'pikpak',
            $this->storage,
            Path::join($dstDir, $name),
            $size,
            $gcid
        );
        $saved = $checkpoint->load();
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $resumed = false;
            $state = [];
            if ($attempt === 1 && is_array($saved)) {
                $savedParams = $saved['params'] ?? null;
                $savedUploadId = (string) ($saved['upload_id'] ?? '');
                if ($savedUploadId !== '' && is_array($savedParams)
                    && (string) ($savedParams['bucket'] ?? '') !== ''
                    && (string) ($savedParams['key'] ?? '') !== ''
                    && (int) ($saved['file_size'] ?? -1) === $size) {
                    $resumed = true;
                    $state = $saved;
                } else {
                    $checkpoint->delete();
                }
            }
            if ($resumed) {
                $params = $state['params'];
            } else {
                $resp = $this->request('POST', 'https://api-drive.mypikpak.net/drive/v1/files', null, [
                    'kind' => 'drive#file',
                    'name' => $name,
                    'size' => $size,
                    'hash' => strtoupper($gcid),
                    'upload_type' => 'UPLOAD_TYPE_RESUMABLE',
                    'objProvider' => ['provider' => 'UPLOAD_TYPE_UNKNOWN'],
                    'parent_id' => $dstId,
                    'folder_type' => 'NORMAL',
                ]);
                $json = is_array($resp['json']) ? $resp['json'] : [];
                $resumable = $json['resumable'] ?? null;
                if (!is_array($resumable)) {
                    // instant (rapid) upload succeeded
                    $checkpoint->delete();
                    return;
                }
                $params = is_array($resumable['params'] ?? null) ? $resumable['params'] : [];
                $params['endpoint'] = $this->normalizeUploadEndpoint((string) ($params['endpoint'] ?? ''), (string) ($params['bucket'] ?? ''));
                $state = [
                    'file_size' => $size,
                    'params' => $params,
                    'upload_id' => '',
                    'parts' => [],
                    'done_parts' => [],
                ];
            }
            try {
                $this->uploadByMultipart($params, $sourceFile, $size, $checkpoint, $state);
                $checkpoint->delete();
                return;
            } catch (\Throwable $e) {
                if ($resumed && $attempt < 2) {
                    // Saved OSS session/params are stale; reset and start fresh.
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
            $resp = $this->request('GET', 'https://api-drive.mypikpak.com/drive/v1/about');
        } catch (\Throwable) {
            return null;
        }
        $json = is_array($resp['json']) ? $resp['json'] : [];
        $quota = is_array($json['quota'] ?? null) ? $json['quota'] : [];
        $limit = (string) ($quota['limit'] ?? '');
        $usage = (string) ($quota['usage'] ?? '');
        if (!is_numeric($limit) || !is_numeric($usage)) {
            return null;
        }
        $total = (int) $limit;
        $used = (int) $usage;
        return ['total_space' => $total, 'used_space' => $used, 'free_space' => max(0, $total - $used)];
    }

    // ------------------------------------------------------------------
    // GCID hash (port of pkg/utils/hash/gcid.go)
    // ------------------------------------------------------------------

    private function gcidFile(string $file, int $size): string
    {
        $blockSize = 0x40000;
        while ($size / $blockSize > 0x200 && $blockSize < 0x200000) {
            $blockSize <<= 1;
        }
        $fh = @fopen($file, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        $outer = hash_init('sha1');
        try {
            while (!feof($fh)) {
                $data = fread($fh, $blockSize);
                if ($data === false) {
                    throw new \RuntimeException('failed to read upload file');
                }
                if ($data === '') {
                    break;
                }
                hash_update($outer, sha1($data, true));
            }
        } finally {
            fclose($fh);
        }
        return hash_final($outer);
    }

    // ------------------------------------------------------------------
    // OSS upload (Aliyun OSS REST API signed with HMAC-SHA1)
    // ------------------------------------------------------------------

    private function normalizeUploadEndpoint(string $endpoint, string $bucket): string
    {
        $address = $endpoint;
        if (!str_contains($address, '://')) {
            $address = 'https://' . $address;
        }
        $u = @parse_url($address);
        if ($u === false || !isset($u['scheme'], $u['host'])) {
            return $endpoint;
        }
        $scheme = strtolower((string) $u['scheme']);
        if (($scheme !== 'http' && $scheme !== 'https') || isset($u['user']) || isset($u['pass'])
            || isset($u['port']) || isset($u['query']) || isset($u['fragment'])
            || (isset($u['path']) && $u['path'] !== '' && $u['path'] !== '/')) {
            return $endpoint;
        }
        $host = strtolower(rtrim((string) $u['host'], '.'));
        if ($bucket !== '') {
            $prefix = strtolower($bucket) . '.';
            if (str_starts_with($host, $prefix)) {
                $host = substr($host, strlen($prefix));
            }
        }
        if ($host !== 'mypikpak.com' && $host !== 'mypikpak.net') {
            $parts = explode('.', $host, 2);
            $gateway = $parts[0] ?? '';
            $domain = $parts[1] ?? '';
            if (!str_starts_with($gateway, 'upload-') || $gateway === 'upload-'
                || ($domain !== 'mypikpak.com' && $domain !== 'mypikpak.net')) {
                return $endpoint;
            }
        }
        return 'https://mypikpak.com';
    }

    /**
     * @param array<string,mixed> $params
     * @return array{scheme:string,host:string,port:int}
     */
    private function ossEndpoint(array $params): array
    {
        $endpoint = (string) ($params['endpoint'] ?? '');
        if (!str_contains($endpoint, '://')) {
            $endpoint = 'https://' . $endpoint;
        }
        $u = @parse_url($endpoint);
        if ($u === false || !isset($u['scheme'], $u['host'])) {
            throw new \RuntimeException('invalid upload endpoint: ' . $endpoint);
        }
        return [
            'scheme' => (string) $u['scheme'],
            'host' => (string) $u['host'],
            'port' => (int) ($u['port'] ?? 0),
        ];
    }

    /**
     * @param array<string,mixed> $params
     * @param array<string,string> $extraHeaders
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed,error:string}
     */
    private function ossRequest(
        string $method,
        array $params,
        string $queryString,
        ?string $body,
        string $contentType,
        ?string $canonicalSubResource = null,
        int $timeout = 120
    ): array {
        $bucket = (string) ($params['bucket'] ?? '');
        $key = ltrim((string) ($params['key'] ?? ''), '/');
        $ep = $this->ossEndpoint($params);
        $host = $bucket !== '' ? $bucket . '.' . $ep['host'] : $ep['host'];
        if ($ep['port'] > 0) {
            $host .= ':' . $ep['port'];
        }
        $encodedKey = implode('/', array_map('rawurlencode', explode('/', $key)));
        $url = $ep['scheme'] . '://' . $host . '/' . $encodedKey;
        if ($queryString !== '') {
            $url .= '?' . $queryString;
        }
        $date = gmdate('D, d M Y H:i:s \G\M\T');
        $contentMd5 = ($body !== null && $body !== '') ? base64_encode(md5($body, true)) : '';
        $ossHeaders = [];
        $token = (string) ($params['security_token'] ?? '');
        if ($token !== '') {
            $ossHeaders[self::OSS_SECURITY_TOKEN_HEADER] = $token;
        }
        $canonicalHeaders = '';
        $sorted = $ossHeaders;
        uksort($sorted, static fn (string $a, string $b): int => strcmp(strtolower($a), strtolower($b)));
        foreach ($sorted as $k => $v) {
            $canonicalHeaders .= strtolower($k) . ':' . trim((string) $v) . "\n";
        }
        $resource = '/' . $bucket . '/' . $key;
        if ($canonicalSubResource !== null && $canonicalSubResource !== '') {
            $resource .= $canonicalSubResource;
        }
        $stringToSign = strtoupper($method) . "\n" . $contentMd5 . "\n" . $contentType . "\n" . $date . "\n"
            . $canonicalHeaders . $resource;
        $signature = base64_encode(hash_hmac('sha1', $stringToSign, (string) ($params['access_key_secret'] ?? ''), true));
        $headers = [
            'Date' => $date,
            'User-Agent' => self::OSS_USER_AGENT,
            'Authorization' => 'OSS ' . (string) ($params['access_key_id'] ?? '') . ':' . $signature,
        ];
        if ($contentType !== '') {
            $headers['Content-Type'] = $contentType;
        }
        if ($contentMd5 !== '') {
            $headers['Content-MD5'] = $contentMd5;
        }
        foreach ($ossHeaders as $k => $v) {
            $headers[$k] = $v;
        }
        $opts = ['timeout' => $timeout, 'follow' => false];
        return Http::request($method, $url, $body, $headers, $opts);
    }

    /** @param array<string,mixed> $params */
    private function uploadByOSS(array $params, string $sourceFile, int $size): void
    {
        $data = $size > 0 ? file_get_contents($sourceFile) : '';
        if ($data === false) {
            throw new \RuntimeException('failed to read upload file');
        }
        $res = $this->ossRequest('PUT', $params, '', $data, 'application/octet-stream', null, 300);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new \RuntimeException('oss upload failed, status: ' . $res['status'] . ': ' . mb_substr($res['body'], 0, 300));
        }
    }

    /** @param array<string,mixed> $params */
    private function uploadByMultipart(array $params, string $sourceFile, int $size, ?UploadCheckpoint $checkpoint = null, ?array &$state = null): void
    {
        $chunks = $this->splitFile($size);
        $uploadId = is_array($state) ? (string) ($state['upload_id'] ?? '') : '';
        /** @var array<int,array{number:int,etag:string}> $parts */
        $parts = [];
        if (is_array($state)) {
            $savedParts = $state['parts'] ?? [];
            if (is_array($savedParts)) {
                foreach ($savedParts as $p) {
                    if (is_array($p) && (int) ($p['number'] ?? 0) > 0 && (string) ($p['etag'] ?? '') !== '') {
                        $parts[(int) $p['number']] = ['number' => (int) $p['number'], 'etag' => (string) $p['etag']];
                    }
                }
            }
        }
        if ($uploadId === '') {
            $init = $this->ossRequest('POST', $params, 'uploads', '', '', '?uploads', 60);
            if ($init['status'] !== 200) {
                throw new \RuntimeException('oss initiate multipart upload failed, status: ' . $init['status'] . ': ' . mb_substr($init['body'], 0, 300));
            }
            $uploadId = '';
            if (preg_match('#<UploadId>([^<]+)</UploadId>#', $init['body'], $m)) {
                $uploadId = html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
            }
            if ($uploadId === '') {
                throw new \RuntimeException('oss initiate multipart upload returned no UploadId');
            }
            $parts = [];
            if ($checkpoint !== null && is_array($state)) {
                $state['upload_id'] = $uploadId;
                $state['params'] = $params;
                $state['parts'] = [];
                $state['done_parts'] = [];
                $checkpoint->save($state);
            }
        }

        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        try {
            foreach ($chunks as $chunk) {
                $number = $chunk['number'];
                if (isset($parts[$number])) {
                    continue;
                }
                $offset = $chunk['offset'];
                $len = $chunk['size'];
                if (fseek($fh, $offset) !== 0) {
                    throw new \RuntimeException('failed to seek upload file');
                }
                $data = $len > 0 ? fread($fh, $len) : '';
                if ($data === false || strlen($data) !== $len) {
                    throw new \RuntimeException('failed to read upload chunk');
                }
                $query = 'partNumber=' . $number . '&uploadId=' . rawurlencode($uploadId);
                $canonical = '?partNumber=' . $number . '&uploadId=' . $uploadId;
                $partRes = null;
                $lastErr = '';
                for ($attempt = 0; $attempt < 3; $attempt++) {
                    try {
                        $partRes = $this->ossRequest('PUT', $params, $query, $data, 'application/octet-stream', $canonical, 600);
                    } catch (\Throwable $e) {
                        $lastErr = $e->getMessage();
                        continue;
                    }
                    if ($partRes['status'] === 200) {
                        break;
                    }
                    $lastErr = 'status ' . $partRes['status'] . ': ' . mb_substr($partRes['body'], 0, 200);
                }
                if ($partRes === null || $partRes['status'] !== 200) {
                    throw new \RuntimeException('oss upload part ' . $number . ' failed: ' . $lastErr);
                }
                $etag = (string) ($partRes['headers']['etag'] ?? '');
                if ($etag === '') {
                    throw new \RuntimeException('oss upload part ' . $number . ' returned no ETag');
                }
                $parts[$number] = ['number' => $number, 'etag' => $etag];
                if ($checkpoint !== null && is_array($state)) {
                    ksort($parts);
                    $state['upload_id'] = $uploadId;
                    $state['params'] = $params;
                    $state['parts'] = array_values($parts);
                    $state = UploadCheckpoint::markPartDone($state, (int) $number);
                    $checkpoint->save($state);
                }
            }
        } finally {
            fclose($fh);
        }

        ksort($parts);
        $xml = '<CompleteMultipartUpload>';
        foreach ($parts as $p) {
            $xml .= '<Part><PartNumber>' . $p['number'] . '</PartNumber><ETag>' . htmlspecialchars($p['etag'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</ETag></Part>';
        }
        $xml .= '</CompleteMultipartUpload>';
        $complete = $this->ossRequest('POST', $params, 'uploadId=' . rawurlencode($uploadId), $xml, 'application/xml', '?uploadId=' . $uploadId, 600);
        if ($complete['status'] !== 200) {
            throw new \RuntimeException('oss complete multipart upload failed, status: ' . $complete['status'] . ': ' . mb_substr($complete['body'], 0, 300));
        }
        if (str_contains($complete['body'], '<Error>')) {
            throw new \RuntimeException('oss complete multipart upload failed: ' . mb_substr($complete['body'], 0, 300));
        }
    }

    /**
     * @return array<int,array{number:int,offset:int,size:int}>
     */
    private function splitFile(int $fileSize): array
    {
        $gb = 1024 * 1024 * 1024;
        $chunks = [];
        $chosen = false;
        for ($i = 1; $i < 10; $i++) {
            if ($fileSize < $i * $gb) {
                $chunks = $this->splitFileByPartNum($fileSize, $i * 100);
                $chosen = true;
                break;
            }
        }
        if ($fileSize > 9 * $gb) {
            $chunks = $this->splitFileByPartNum($fileSize, 1000);
            $chosen = true;
        }
        if (!$chosen) {
            $chunks = $this->splitFileByPartNum($fileSize, 1000);
        }
        if ($chunks !== [] && $chunks[0]['size'] < 1024 * 1024) {
            $chunks = $this->splitFileByPartSize($fileSize, 1024 * 1024);
        }
        return $chunks;
    }

    /** @return array<int,array{number:int,offset:int,size:int}> */
    private function splitFileByPartNum(int $fileSize, int $chunkNum): array
    {
        if ($chunkNum <= 0 || $chunkNum > 10000) {
            throw new \RuntimeException('chunkNum invalid');
        }
        if ($chunkNum > $fileSize) {
            throw new \RuntimeException('oss: chunkNum invalid');
        }
        $chunks = [];
        $base = intdiv($fileSize, $chunkNum);
        $rem = $fileSize % $chunkNum;
        for ($i = 0; $i < $chunkNum; $i++) {
            $size = $i === $chunkNum - 1 ? $base + $rem : $base;
            $chunks[] = ['number' => $i + 1, 'offset' => $i * $base, 'size' => $size];
        }
        return $chunks;
    }

    /** @return array<int,array{number:int,offset:int,size:int}> */
    private function splitFileByPartSize(int $fileSize, int $chunkSize): array
    {
        if ($chunkSize <= 0) {
            throw new \RuntimeException('chunkSize invalid');
        }
        $chunkN = intdiv($fileSize, $chunkSize);
        if ($chunkN >= 10000) {
            throw new \RuntimeException('Too many parts, please increase part size');
        }
        $chunks = [];
        for ($i = 0; $i < $chunkN; $i++) {
            $chunks[] = ['number' => $i + 1, 'offset' => $i * $chunkSize, 'size' => $chunkSize];
        }
        $rem = $fileSize % $chunkSize;
        if ($rem > 0) {
            $chunks[] = ['number' => count($chunks) + 1, 'offset' => count($chunks) * $chunkSize, 'size' => $rem];
        }
        return $chunks;
    }

    // ------------------------------------------------------------------
    // Seed rapid upload (port of drivers/pikpak/seed_rapid.go)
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
        $dstId = $this->resolveId($dstDir);
        $resp = $this->request('POST', 'https://api-drive.mypikpak.net/drive/v1/files', null, [
            'kind' => 'drive#file',
            'name' => $name,
            'size' => $size,
            'hash' => strtoupper($gcid),
            'upload_type' => 'UPLOAD_TYPE_RESUMABLE',
            'objProvider' => ['provider' => 'UPLOAD_TYPE_UNKNOWN'],
            'parent_id' => $dstId,
            'folder_type' => 'NORMAL',
        ]);
        $json = is_array($resp['json']) ? $resp['json'] : [];
        $resumable = $json['resumable'] ?? null;
        if (is_array($resumable)) {
            throw new \RuntimeException('rapid upload failed: file hash mismatch');
        }
        $file = is_array($json['file'] ?? null) ? $json['file'] : [];
        $path = Path::join($dstDir, $name);
        if ($file !== []) {
            $obj = $this->fileToObj($file, $path);
        } else {
            $obj = Obj::file($name, $size, time(), time());
            $obj->path = $path;
            $obj->provider = 'PikPak';
        }
        if (($obj->hashInfo['gcid'] ?? '') === '') {
            $obj->hashInfo['gcid'] = $gcid;
        }
        return $obj;
    }

    // ------------------------------------------------------------------
    // Offline download (PikPak)
    // ------------------------------------------------------------------

    /** @return array<int,string> */
    public function offlineTools(): array
    {
        return ['PikPak'];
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
        $fileName = (string) ($options['file_name'] ?? '');
        $resp = $this->request('POST', 'https://api-drive.mypikpak.net/drive/v1/files', null, [
            'kind' => 'drive#file',
            'name' => $fileName,
            'upload_type' => 'UPLOAD_TYPE_URL',
            'url' => ['url' => $uri],
            'parent_id' => $dstId,
            'folder_type' => '',
        ]);
        $json = is_array($resp['json']) ? $resp['json'] : [];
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
        $query = [
            'type' => 'offline',
            'thumbnail_size' => 'SIZE_SMALL',
            'limit' => '10000',
            'page_token' => '',
            'with' => 'reference_resource',
            'filters' => (string) json_encode(['phase' => ['in' => implode(',', $phases)]], JSON_UNESCAPED_SLASHES),
        ];
        $resp = $this->request('GET', 'https://api-drive.mypikpak.net/drive/v1/tasks', $query);
        $json = is_array($resp['json']) ? $resp['json'] : [];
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
        $this->request('DELETE', 'https://api-drive.mypikpak.net/drive/v1/tasks', [
            'task_ids' => $taskId,
            'delete_files' => 'false',
        ]);
    }
}
