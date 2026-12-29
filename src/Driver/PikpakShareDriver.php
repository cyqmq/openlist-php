<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/pikpak_share (PikPak public share API).
 *
 * Supports web/android/pc client profiles, device-id generation, captcha
 * token init/refresh, share pass-code unlock, paginated share detail listing,
 * path<->id resolution and download link resolution (with optional transcoded
 * media address). Read-only (NoUpload).
 */
final class PikpakShareDriver extends AbstractDriver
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
    private const PC_CLIENT_ID = 'YvtoWO6GNHiuCl7x';
    private const PC_CLIENT_SECRET = '1NIH5R1IEe2pAxZE3hv3uA';
    private const PC_CLIENT_VERSION = 'undefined';
    private const PC_PACKAGE_NAME = 'mypikpak.com';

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
    private string $rootId = '0';
    private string $shareId = '';
    private string $sharePwd = '';
    private string $passCodeToken = '';
    private bool $useTranscodingAddress = false;

    public static function info(): array
    {
        return self::metaInfo('PikPakShare');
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

    private function persistAddition(): void
    {
        $this->storage['addition'] = (string) json_encode($this->addition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();

        $this->shareId = (string) ($this->addition['share_id'] ?? '');
        $this->sharePwd = (string) ($this->addition['share_pwd'] ?? '');
        $root = trim((string) ($this->addition['root_folder_id'] ?? ''));
        $this->rootId = $root !== '' ? $root : '0';
        $this->platform = strtolower(trim((string) ($this->addition['platform'] ?? 'web')));
        if ($this->platform === '') {
            $this->platform = 'web';
        }
        $this->useTranscodingAddress = self::toBool($this->addition['use_transcoding_address'] ?? null, false);

        $configuredDevice = trim((string) ($this->addition['device_id'] ?? ''));
        if ($configuredDevice !== '') {
            $this->deviceId = $configuredDevice;
        } else {
            $this->deviceId = md5($this->shareId . $this->sharePwd . (string) microtime(true));
            $this->addition['device_id'] = $this->deviceId;
            $this->persistAddition();
        }

        if ($this->platform === 'android') {
            $this->clientId = self::ANDROID_CLIENT_ID;
            $this->clientSecret = self::ANDROID_CLIENT_SECRET;
            $this->clientVersion = self::ANDROID_CLIENT_VERSION;
            $this->packageName = self::ANDROID_PACKAGE_NAME;
            $this->algorithms = self::ANDROID_ALGORITHMS;
            $this->userAgent = $this->buildCustomUserAgent(
                $this->deviceId,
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

        $this->refreshCaptchaToken($this->getAction('GET', 'https://api-drive.mypikpak.net/drive/v1/share:batch_file_info'), '');

        if ($this->sharePwd !== '') {
            $this->getSharePassToken();
        }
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
            $str = md5($str . $algorithm);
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
            'X-Client-ID' => $this->clientId,
            'X-Device-ID' => $this->deviceId,
            'X-Captcha-Token' => $this->captchaToken,
        ];
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        $opts = [];
        if ($query !== null) {
            $opts['query'] = $query;
        }
        $res = Http::request($method, $url, $body, $headers, $opts);
        $json = is_array($res['json']) ? $res['json'] : [];
        $code = (int) ($json['error_code'] ?? 0);
        $msg = (string) ($json['error'] ?? '');
        $desc = (string) ($json['error_description'] ?? '');
        if ($code === 0) {
            if ($res['status'] >= 400 && !is_array($res['json'])) {
                throw new \RuntimeException('request failed, status: ' . $res['status'] . ': ' . mb_substr($res['body'], 0, 300));
            }
            return $res;
        }
        if ($code === 9) {
            if (str_contains($url, '/v1/shield/captcha/')) {
                throw new \RuntimeException($msg);
            }
            $this->refreshCaptchaToken($this->getAction($method, $url), '');
            return $this->request($method, $url, $query, $body, $depth + 1);
        }
        if ($code === 10) {
            throw new \RuntimeException($desc);
        }
        throw new \RuntimeException($msg !== '' ? $msg : self::errString($code, $msg, $desc));
    }

    /** @param array<string,string> $metas */
    private function refreshCaptchaToken(string $action, string $userId): void
    {
        [$ts, $sign] = $this->getCaptchaSign();
        $metas = [
            'client_version' => $this->clientVersion,
            'package_name' => $this->packageName,
            'user_id' => $userId,
            'timestamp' => $ts,
            'captcha_sign' => $sign,
        ];
        $param = [
            'action' => $action,
            'captcha_token' => $this->captchaToken,
            'client_id' => $this->clientId,
            'device_id' => $this->deviceId,
            'meta' => $metas,
            'redirect_uri' => '',
        ];
        $res = $this->request('POST', 'https://user.mypikpak.net/v1/shield/captcha/init', null, $param);
        $json = is_array($res['json']) ? $res['json'] : [];
        if ((int) ($json['error_code'] ?? 0) !== 0 || (string) ($json['error'] ?? '') !== '' || (string) ($json['error_description'] ?? '') !== '') {
            throw new \RuntimeException(self::errString((int) ($json['error_code'] ?? 0), (string) ($json['error'] ?? ''), (string) ($json['error_description'] ?? '')));
        }
        $this->captchaToken = (string) ($json['captcha_token'] ?? '');
    }

    private function getSharePassToken(): void
    {
        $query = [
            'share_id' => $this->shareId,
            'pass_code' => $this->sharePwd,
            'thumbnail_size' => 'SIZE_LARGE',
            'limit' => '100',
        ];
        $resp = $this->request('GET', 'https://api-drive.mypikpak.net/drive/v1/share', $query);
        $json = is_array($resp['json']) ? $resp['json'] : [];
        $this->passCodeToken = (string) ($json['pass_code_token'] ?? '');
    }

    /** @return array<int,array<string,mixed>> */
    private function getFiles(string $parentId, int $depth = 0): array
    {
        $res = [];
        $pageToken = 'first';
        while ($pageToken !== '') {
            if ($pageToken === 'first') {
                $pageToken = '';
            }
            $query = [
                'parent_id' => $parentId,
                'share_id' => $this->shareId,
                'thumbnail_size' => 'SIZE_LARGE',
                'with_audit' => 'true',
                'limit' => '100',
                'filters' => '{"phase":{"eq":"PHASE_TYPE_COMPLETE"},"trashed":{"eq":false}}',
                'page_token' => $pageToken,
                'pass_code_token' => $this->passCodeToken,
            ];
            $resp = $this->request('GET', 'https://api-drive.mypikpak.net/drive/v1/share/detail', $query);
            $json = is_array($resp['json']) ? $resp['json'] : [];
            $status = (string) ($json['share_status'] ?? '');
            if ($status !== 'OK') {
                if ($status === 'PASS_CODE_EMPTY' || $status === 'PASS_CODE_ERROR') {
                    if ($depth >= 1) {
                        throw new \RuntimeException('share pass code verification failed');
                    }
                    $this->getSharePassToken();
                    return $this->getFiles($parentId, $depth + 1);
                }
                throw new \RuntimeException((string) ($json['share_status_text'] ?? $status));
            }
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
        $o->modified = Util::parseTime($f['modified_time'] ?? null);
        $o->thumb = (string) ($f['thumbnail_link'] ?? '');
        $o->path = $internalPath;
        $o->provider = 'PikPakShare';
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
            $obj->provider = 'PikPakShare';
            return $obj;
        }
        return $this->fileToObj($this->resolveFile($path), $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $id = $file->id !== '' ? $file->id : $this->resolveId($path);
        if ($id === '') {
            throw new \RuntimeException('missing file id');
        }
        $query = [
            'share_id' => $this->shareId,
            'file_id' => $id,
            'pass_code_token' => $this->passCodeToken,
        ];
        $resp = $this->request('GET', 'https://api-drive.mypikpak.net/drive/v1/share/file_info', $query);
        $json = is_array($resp['json']) ? $resp['json'] : [];
        $fileInfo = is_array($json['file_info'] ?? null) ? $json['file_info'] : [];
        $url = (string) ($fileInfo['web_content_link'] ?? '');
        if ($url === '') {
            $medias = is_array($fileInfo['medias'] ?? null) ? $fileInfo['medias'] : [];
            if ($medias !== []) {
                if ($this->useTranscodingAddress && count($medias) > 1) {
                    $url = (string) ($medias[1]['link']['url'] ?? '');
                } else {
                    $url = (string) ($medias[0]['link']['url'] ?? '');
                }
            }
        }
        return ['kind' => 'redirect', 'url' => $url];
    }
}
