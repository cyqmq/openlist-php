<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/guangyapan.
 *
 * Features:
 *  - access_token / refresh_token auth with automatic refresh and retry
 *  - two-stage SMS login (send_code -> verification_id saved, then verify_code)
 *  - captcha init/refresh, root_path resolution
 *  - file list, download link, mkdir/rename/delete/move/copy with async task polling
 *  - MD5 instant upload and OSS multipart upload (STS credentials)
 *  - storage details (/nd.bizassets.s/v1/get_assets)
 */
final class GuangyapanDriver extends AbstractDriver
{
    private const ACCOUNT_BASE = 'https://account.guangyapan.com';
    private const API_BASE = 'https://api.guangyapan.com';

    private string $rootPath = '';
    private string $phoneNumber = '';
    private string $captchaToken = '';
    private bool $sendCode = false;
    private string $verifyCode = '';
    private string $verificationId = '';
    private string $accessToken = '';
    private string $refreshToken = '';
    private string $clientId = '';
    private string $deviceId = '';
    private string $deviceSign = '';
    private int $pageSize = 100;
    private int $orderBy = 3;
    private int $sortType = 1;
    private string $accountBase = self::ACCOUNT_BASE;
    private string $apiBase = self::API_BASE;
    private string $resolvedRootFolderId = '';
    private bool $rootFolderResolved = false;
    /** @var array<string,float> */
    private array $apiRateLast = [];

    public static function info(): array
    {
        return self::metaInfo('GuangYaPan');
    }

    public function init(array $storage): void
    {
        parent::init($storage);
        self::requireCurl();

        $this->clientId = trim((string) ($this->addition['client_id'] ?? ''));
        if ($this->clientId === '') {
            throw new \RuntimeException('client_id is required, please provide a valid client_id');
        }
        $dev = self::normalizeDeviceID((string) ($this->addition['device_id'] ?? ''));
        if ($dev === '') {
            $dev = self::randomDeviceID();
        }
        $this->deviceId = $dev;
        $sign = trim((string) ($this->addition['device_sign'] ?? ''));
        $this->deviceSign = $sign !== '' ? $sign : 'wdi10.' . $this->deviceId;

        $this->pageSize = (int) ($this->addition['page_size'] ?? 100);
        if ($this->pageSize <= 0) {
            $this->pageSize = 100;
        }
        $this->orderBy = (int) ($this->addition['order_by'] ?? 3);
        if ($this->orderBy < 0) {
            $this->orderBy = 3;
        }
        $this->sortType = (int) ($this->addition['sort_type'] ?? 1);
        if ($this->sortType !== 0 && $this->sortType !== 1) {
            $this->sortType = 1;
        }
        $this->rootPath = trim((string) ($this->addition['root_path'] ?? ''));
        $this->accessToken = trim((string) ($this->addition['access_token'] ?? ''));
        $this->refreshToken = trim((string) ($this->addition['refresh_token'] ?? ''));
        $this->phoneNumber = trim((string) ($this->addition['phone_number'] ?? ''));
        $this->verifyCode = trim((string) ($this->addition['verify_code'] ?? ''));
        $this->captchaToken = trim((string) ($this->addition['captcha_token'] ?? ''));
        $this->verificationId = trim((string) ($this->addition['verification_id'] ?? ''));
        $this->sendCode = self::toBool($this->addition['send_code'] ?? false, false);
        $ab = trim((string) ($this->addition['account_base'] ?? ''));
        if ($ab !== '') {
            $this->accountBase = rtrim($ab, '/');
        }
        $api = trim((string) ($this->addition['api_base'] ?? ''));
        if ($api !== '') {
            $this->apiBase = rtrim($api, '/');
        }
        $this->resolvedRootFolderId = '';
        $this->rootFolderResolved = false;
        $this->apiRateLast = [];
        // Keep normalized values in the addition payload.
        $this->addition['device_id'] = $this->deviceId;
        $this->addition['device_sign'] = $this->deviceSign;

        // Priority: access_token -> refresh_token -> sms login.
        if ($this->accessToken !== '') {
            $ok = false;
            try {
                $this->validateToken();
                $ok = true;
            } catch (\Throwable) {
                $this->accessToken = '';
            }
            if ($ok) {
                $this->prepareRootFolder();
                return;
            }
        }
        if ($this->refreshToken !== '') {
            $ok = false;
            try {
                $this->refreshToken();
                $this->validateToken();
                $ok = true;
            } catch (\Throwable) {
            }
            if ($ok) {
                $this->prepareRootFolder();
                return;
            }
        }
        // Two-stage SMS flow.
        if ($this->phoneNumber !== '') {
            if ($this->canSMSLogin()) {
                $this->loginBySMSCode();
                $this->validateToken();
                $this->prepareRootFolder();
                return;
            }
            if ($this->sendCode) {
                $this->setTempStatus('SMS sending in progress...');
                try {
                    $this->prepareSMSCode();
                    $this->setTempStatus('SMS sent successfully. Please fill verify_code and save to complete login.');
                } catch (\Throwable $e) {
                    $this->setTempStatus('SMS send failed: ' . $e->getMessage() . '. Please check captcha/meta and set send_code=true to retry.');
                }
            }
            return;
        }
        throw new \RuntimeException('login failed: provide a valid access_token, or refresh_token, or phone_number + verify_code + captcha_token');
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

    private function persist(): void
    {
        $this->addition['root_path'] = $this->rootPath;
        $this->addition['phone_number'] = $this->phoneNumber;
        $this->addition['captcha_token'] = $this->captchaToken;
        $this->addition['send_code'] = $this->sendCode;
        $this->addition['verify_code'] = $this->verifyCode;
        $this->addition['verification_id'] = $this->verificationId;
        $this->addition['access_token'] = $this->accessToken;
        $this->addition['refresh_token'] = $this->refreshToken;
        $this->addition['client_id'] = $this->clientId;
        $this->addition['device_id'] = $this->deviceId;
        $this->addition['device_sign'] = $this->deviceSign;
        $this->addition['page_size'] = $this->pageSize;
        $this->addition['order_by'] = $this->orderBy;
        $this->addition['sort_type'] = $this->sortType;
        $this->storage['addition'] = json_encode($this->addition, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $id = (int) ($this->storage['id'] ?? 0);
        if ($id <= 0) {
            return;
        }
        try {
            $cfg = \OpenList\Support\Config::load();
            $store = new \OpenList\Support\Store($cfg);
            $row = $store->storageById($id);
            if ($row === null) {
                return;
            }
            $row['addition'] = $this->storage['addition'];
            if (array_key_exists('status', $this->storage)) {
                $row['status'] = (string) $this->storage['status'];
            }
            $store->updateStorage($row);
        } catch (\Throwable) {
        }
    }

    private function setTempStatus(string $status): void
    {
        $this->storage['status'] = $status;
        $this->persist();
    }

    /** @return array<string,string> */
    private function accountHeaders(): array
    {
        return [
            'Accept' => 'application/json, text/plain, */*',
            'Content-Type' => 'application/json',
            'X-Device-Model' => 'chrome%2F147.0.0.0',
            'X-Device-Name' => 'PC-Chrome',
            'X-Device-Sign' => $this->deviceSign,
            'X-Net-Work-Type' => 'NONE',
            'X-OS-Version' => 'MacIntel',
            'X-Platform-Version' => '1',
            'X-Protocol-Version' => '301',
            'X-Provider-Name' => 'NONE',
            'X-SDK-Version' => '9.0.2',
            'X-Client-Id' => $this->clientId,
            'X-Client-Version' => '0.0.1',
            'X-Device-Id' => $this->deviceId,
        ];
    }

    /** @return array<string,string> */
    private function apiHeaders(): array
    {
        return [
            'Accept' => 'application/json, text/plain, */*',
            'Content-Type' => 'application/json',
            'Did' => $this->deviceId,
            'Dt' => '4',
        ];
    }

    /**
     * @param array<string,mixed>|null $body
     * @param array<string,string> $extraHeaders
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed,error:string}
     */
    private function accountRequest(string $method, string $path, ?array $body = null, array $extraHeaders = []): array
    {
        $headers = array_merge($this->accountHeaders(), $extraHeaders);
        return Http::request($method, $this->accountBase . $path, $body, $headers, ['timeout' => 30]);
    }

    private static function accountErr(array $json, array $res): string
    {
        $desc = trim((string) ($json['error_description'] ?? ''));
        if ($desc !== '') {
            return $desc;
        }
        $short = trim((string) ($json['error'] ?? ''));
        if ($short !== '') {
            return $short;
        }
        $body = trim((string) ($res['body'] ?? ''));
        if ($body !== '') {
            return $body;
        }
        return 'status=' . (int) ($res['status'] ?? 0);
    }

    private static function jsonOf(array $res, string $what = 'response'): array
    {
        if (is_array($res['json'] ?? null)) {
            return $res['json'];
        }
        $decoded = json_decode((string) ($res['body'] ?? ''), true);
        if (is_array($decoded)) {
            return $decoded;
        }
        return [];
    }

    private function apiRateLimitWait(string $path): void
    {
        $now = microtime(true);
        if (isset($this->apiRateLast[$path])) {
            $elapsed = $now - $this->apiRateLast[$path];
            if ($elapsed < 0.5) {
                usleep((int) ((0.5 - $elapsed) * 1000000));
            }
        }
        $this->apiRateLast[$path] = microtime(true);
    }

    /**
     * @param array<string,mixed>|null $body
     * @return array<string,mixed>
     */
    private function postAPI(string $path, ?array $body = null, bool $retried = false): array
    {
        $this->ensureAccessToken();
        if (!$retried) {
            $this->apiRateLimitWait($path);
        }
        $headers = array_merge($this->apiHeaders(), ['Authorization' => 'Bearer ' . $this->accessToken]);
        $res = Http::request('POST', $this->apiBase . $path, $body, $headers, ['timeout' => 120]);
        $status = (int) $res['status'];
        if (($status === 401 || $status === 403) && !$retried) {
            if (trim($this->refreshToken) === '') {
                throw new \RuntimeException('request failed: status=' . $status . ' body=' . $res['body']);
            }
            $this->refreshToken();
            return $this->postAPI($path, $body, true);
        }
        if ($status >= 400) {
            throw new \RuntimeException('request failed: status=' . $status . ' body=' . $res['body']);
        }
        if (is_array($res['json'] ?? null)) {
            return $res['json'];
        }
        if (trim((string) $res['body']) === '') {
            return [];
        }
        $decoded = json_decode((string) $res['body'], true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('request failed: invalid json response');
        }
        return $decoded;
    }

    private static function normalizeDeviceID(string $v): string
    {
        $v = strtolower(trim($v));
        $v = str_replace('-', '', $v);
        if (strlen($v) !== 32 || !preg_match('/^[0-9a-f]{32}$/', $v)) {
            return '';
        }
        return $v;
    }

    private static function randomDeviceID(): string
    {
        try {
            return bin2hex(random_bytes(16));
        } catch (\Throwable) {
            return '0123456789abcdef0123456789abcdef';
        }
    }

    private static function normalizeCaptchaUsername(string $phone): string
    {
        $p = str_replace(' ', '', trim($phone));
        if (str_starts_with($p, '+')) {
            $p = substr($p, 1);
        }
        $digits = preg_replace('/\D+/', '', $p) ?? '';
        if (str_starts_with($digits, '86') && strlen($digits) > 11) {
            $digits = substr($digits, 2);
        }
        return $digits;
    }

    private static function normalizePhoneE164(string $phone): string
    {
        $p = trim($phone);
        if ($p === '') {
            return '';
        }
        $p = str_replace(' ', '', $p);
        if (str_starts_with($p, '+')) {
            if (str_starts_with($p, '+86') && strlen($p) > 3) {
                return '+86 ' . substr($p, 3);
            }
            return $p;
        }
        $digits = self::normalizeCaptchaUsername($p);
        if (strlen($digits) === 11) {
            return '+86 ' . $digits;
        }
        return $p;
    }

    private function validateToken(): void
    {
        $res = $this->accountRequest('GET', '/v1/user/me', null, [
            'Authorization' => 'Bearer ' . $this->accessToken,
        ]);
        if ((int) $res['status'] >= 400) {
            throw new \RuntimeException('validate token failed: status=' . $res['status'] . ' body=' . $res['body']);
        }
        $json = self::jsonOf($res);
        if (trim((string) ($json['sub'] ?? '')) === '') {
            throw new \RuntimeException('validate token failed: empty user sub');
        }
    }

    private function refreshToken(): void
    {
        if (trim($this->refreshToken) === '') {
            throw new \RuntimeException('refresh_token is empty');
        }
        if (trim($this->accessToken) !== '') {
            try {
                $this->validateToken();
                return;
            } catch (\Throwable) {
            }
        }
        $res = $this->accountRequest('POST', '/v1/auth/token', [
            'client_id' => $this->clientId,
            'grant_type' => 'refresh_token',
            'refresh_token' => $this->refreshToken,
        ]);
        $out = self::jsonOf($res);
        $access = trim((string) ($out['access_token'] ?? ''));
        if ((int) $res['status'] >= 400 || (string) ($out['error'] ?? '') !== '' || $access === '') {
            throw new \RuntimeException('refresh token failed: ' . self::accountErr($out, $res));
        }
        $this->accessToken = $access;
        $newRefresh = trim((string) ($out['refresh_token'] ?? ''));
        if ($newRefresh !== '') {
            $this->refreshToken = $newRefresh;
        }
        $this->persist();
    }

    private function ensureAccessToken(): void
    {
        if (trim($this->accessToken) !== '') {
            return;
        }
        if (trim($this->refreshToken) === '') {
            throw new \RuntimeException('not logged in, please re-init storage');
        }
        $this->refreshToken();
    }

    private function canSMSLogin(): bool
    {
        return $this->phoneNumber !== '' && $this->verifyCode !== '';
    }

    private function prepareSMSCode(): void
    {
        $this->verificationId = '';
        $this->ensureCaptchaToken(false);
        $this->verificationId = $this->requestVerificationID();
        $this->sendCode = false;
        $this->persist();
    }

    private function ensureCaptchaToken(bool $force): void
    {
        if (!$force && $this->captchaToken !== '') {
            return;
        }
        $headers = [];
        if ($this->captchaToken !== '') {
            $headers['X-Captcha-Token'] = $this->captchaToken;
        }
        $phone = self::normalizePhoneE164($this->phoneNumber);
        $res = $this->accountRequest('POST', '/v1/shield/captcha/init', [
            'client_id' => $this->clientId,
            'action' => 'POST:/v1/auth/verification',
            'device_id' => $this->deviceId,
            'meta' => [
                'username' => $phone,
                'phone_number' => $phone,
                'VERIFICATION_PHONE' => $phone,
            ],
        ], $headers);
        $out = self::jsonOf($res);
        $token = trim((string) ($out['captcha_token'] ?? ''));
        if ((int) $res['status'] >= 400 || (string) ($out['error'] ?? '') !== '' || $token === '') {
            throw new \RuntimeException('init captcha token failed: ' . self::accountErr($out, $res));
        }
        $this->captchaToken = $token;
        $this->persist();
    }

    private function requestVerificationID(): string
    {
        $headers = [];
        if ($this->captchaToken !== '') {
            $headers['X-Captcha-Token'] = $this->captchaToken;
        }
        $res = $this->accountRequest('POST', '/v1/auth/verification', [
            'phone_number' => self::normalizePhoneE164($this->phoneNumber),
            'target' => 'ANY',
            'client_id' => $this->clientId,
        ], $headers);
        $out = self::jsonOf($res);
        $vid = trim((string) ($out['verification_id'] ?? ''));
        $err = (string) ($out['error'] ?? '');
        $errDesc = (string) ($out['error_description'] ?? '');
        if ((int) $res['status'] >= 400 || $err !== '' || $vid === '') {
            if (str_contains($err, 'captcha_invalid') || str_contains($errDesc, 'captcha_token expired')) {
                try {
                    $this->ensureCaptchaToken(true);
                    return $this->requestVerificationID();
                } catch (\Throwable) {
                }
            }
            throw new \RuntimeException('request verification failed: ' . self::accountErr($out, $res));
        }
        return $vid;
    }

    private function loginBySMSCode(): void
    {
        $vid = trim($this->verificationId);
        if ($vid === '') {
            $vid = $this->requestVerificationID();
        }
        $res = $this->accountRequest('POST', '/v1/auth/verification/verify', [
            'verification_id' => $vid,
            'verification_code' => $this->verifyCode,
            'client_id' => $this->clientId,
        ]);
        $step2 = self::jsonOf($res);
        $vtoken = trim((string) ($step2['verification_token'] ?? ''));
        if ((int) $res['status'] >= 400 || (string) ($step2['error'] ?? '') !== '' || $vtoken === '') {
            throw new \RuntimeException('verify code failed: ' . self::accountErr($step2, $res));
        }
        $res2 = $this->accountRequest('POST', '/v1/auth/signin', [
            'verification_code' => $this->verifyCode,
            'verification_token' => $vtoken,
            'username' => self::normalizePhoneE164($this->phoneNumber),
            'client_id' => $this->clientId,
        ]);
        $out = self::jsonOf($res2);
        $access = trim((string) ($out['access_token'] ?? ''));
        if ((int) $res2['status'] >= 400 || (string) ($out['error'] ?? '') !== '' || $access === '') {
            throw new \RuntimeException('signin failed: ' . self::accountErr($out, $res2));
        }
        $this->accessToken = $access;
        $this->refreshToken = trim((string) ($out['refresh_token'] ?? ''));
        $this->verificationId = '';
        $this->verifyCode = '';
        $this->persist();
    }

    // ------------------------------------------------------------------
    // Root folder / path helpers
    // ------------------------------------------------------------------

    private function prepareRootFolder(): void
    {
        $rootId = $this->resolveConfiguredRootFolderId();
        $this->resolvedRootFolderId = $rootId;
        $this->rootFolderResolved = true;
    }

    private function resolveConfiguredRootFolderId(): string
    {
        $root = trim($this->rootPath);
        if ($root === '') {
            return '';
        }
        return $this->resolveFolderPath($root);
    }

    private function resolveFolderPath(string $rootPath): string
    {
        $cleanPath = trim(str_replace('\\', '/', trim($rootPath)), '/');
        if ($cleanPath === '') {
            return '';
        }
        $parentId = '';
        foreach (explode('/', $cleanPath) as $name) {
            if ($name === '') {
                continue;
            }
            $parentId = $this->findChildFolderID($parentId, $name);
        }
        return $parentId;
    }

    private function findChildFolderID(string $parentID, string $name): string
    {
        $pageSize = $this->pageSize > 0 ? $this->pageSize : 100;
        $seen = 0;
        for ($page = 0; $page < 10000; $page++) {
            $resp = $this->postAPI('/nd.bizuserres.s/v1/file/get_file_list', [
                'parentId' => $parentID,
                'page' => $page,
                'pageSize' => $pageSize,
                'orderBy' => $this->orderBy,
                'sortType' => $this->sortType,
            ]);
            $msg = (string) ($resp['msg'] ?? '');
            if (!self::isSuccessMsg($msg)) {
                throw new \RuntimeException('list files failed: code=' . (int) ($resp['code'] ?? 0) . ' msg=' . trim($msg));
            }
            $list = is_array($resp['data']['list'] ?? null) ? $resp['data']['list'] : [];
            foreach ($list as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $seen++;
                if ((int) ($item['resType'] ?? 0) === 2 && (string) ($item['fileName'] ?? '') === $name) {
                    return (string) ($item['fileId'] ?? '');
                }
            }
            if (count($list) < $pageSize) {
                break;
            }
            $total = (int) ($resp['data']['total'] ?? 0);
            if ($total > 0 && $seen >= $total) {
                break;
            }
        }
        $quoted = json_encode($name, JSON_UNESCAPED_UNICODE);
        if ($parentID === '') {
            throw new \RuntimeException('resolve root folder path failed: folder ' . $quoted . ' not found under /');
        }
        throw new \RuntimeException('resolve root folder path failed: folder ' . $quoted . ' not found under parent ' . $parentID);
    }

    private function getRootFolderID(): string
    {
        if ($this->rootFolderResolved) {
            return $this->resolvedRootFolderId;
        }
        $this->ensureAccessToken();
        $this->prepareRootFolder();
        return $this->resolvedRootFolderId;
    }

    /** @return array<int,array<string,mixed>> */
    private function fetchItems(string $parentID): array
    {
        $pageSize = $this->pageSize;
        $out = [];
        for ($page = 0; $page < 10000; $page++) {
            $resp = $this->postAPI('/nd.bizuserres.s/v1/file/get_file_list', [
                'parentId' => $parentID,
                'page' => $page,
                'pageSize' => $pageSize,
                'orderBy' => $this->orderBy,
                'sortType' => $this->sortType,
            ]);
            $msg = (string) ($resp['msg'] ?? '');
            if (!self::isSuccessMsg($msg)) {
                throw new \RuntimeException('list files failed: code=' . (int) ($resp['code'] ?? 0) . ' msg=' . trim($msg));
            }
            $list = is_array($resp['data']['list'] ?? null) ? $resp['data']['list'] : [];
            foreach ($list as $item) {
                if (is_array($item)) {
                    $out[] = $item;
                }
            }
            if (count($list) < $pageSize) {
                break;
            }
            $total = (int) ($resp['data']['total'] ?? 0);
            if ($total > 0 && count($out) >= $total) {
                break;
            }
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    private function resolveEntry(string $path): ?array
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return null;
        }
        $parent = $this->getRootFolderID();
        $segments = explode('/', trim($path, '/'));
        $last = count($segments) - 1;
        $entry = null;
        foreach ($segments as $i => $seg) {
            $found = null;
            foreach ($this->fetchItems($parent) as $item) {
                if ((string) ($item['fileName'] ?? '') === $seg) {
                    $found = $item;
                    break;
                }
            }
            if ($found === null) {
                return null;
            }
            $entry = $found;
            if ($i !== $last) {
                $parent = (string) ($found['fileId'] ?? '');
            }
        }
        return $entry;
    }

    private function resolveId(string $path): string
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return $this->getRootFolderID();
        }
        $entry = $this->resolveEntry($path);
        if ($entry === null) {
            throw new \RuntimeException('object not found');
        }
        return (string) ($entry['fileId'] ?? '');
    }

    private static function itemToObj(array $item, string $path = ''): Obj
    {
        $obj = new Obj();
        $obj->id = (string) ($item['fileId'] ?? '');
        $obj->name = (string) ($item['fileName'] ?? '');
        $obj->size = (int) ($item['fileSize'] ?? 0);
        $ut = (int) ($item['utime'] ?? 0);
        $ct = (int) ($item['ctime'] ?? 0);
        $obj->modified = $ut > 0 ? $ut : 0;
        $obj->created = $ct > 0 ? $ct : 0;
        $obj->isDir = (int) ($item['resType'] ?? 0) === 2;
        $obj->path = $path;
        $obj->provider = 'GuangYaPan';
        return $obj;
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    public function list(string $dir): array
    {
        $this->ensureAccessToken();
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        if ($dir === '/') {
            $parentId = $this->getRootFolderID();
        } else {
            $entry = $this->resolveEntry($dir);
            if ($entry === null) {
                throw new \RuntimeException('object not found');
            }
            $parentId = (string) ($entry['fileId'] ?? '');
        }
        $out = [];
        foreach ($this->fetchItems($parentId) as $item) {
            $name = (string) ($item['fileName'] ?? '');
            if ($name === '') {
                continue;
            }
            $out[] = self::itemToObj($item, Path::join($dir, $name));
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $rootId = $this->getRootFolderID();
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = $rootId;
            $obj->path = '/';
            $obj->provider = 'GuangYaPan';
            return $obj;
        }
        $entry = $this->resolveEntry($path);
        if ($entry === null) {
            throw new \RuntimeException('object not found');
        }
        return self::itemToObj($entry, $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        if ($file->isDir) {
            throw new \RuntimeException('not file');
        }
        $this->ensureAccessToken();
        $fileId = $file->id !== '' ? $file->id : $this->resolveId($path);
        $resp = $this->postAPI('/nd.bizuserres.s/v1/get_res_download_url', ['fileId' => $fileId]);
        $url = trim((string) ($resp['data']['signedURL'] ?? ''));
        if ($url === '') {
            $url = trim((string) ($resp['data']['downloadUrl'] ?? ''));
        }
        if ($url === '') {
            throw new \RuntimeException('empty download url');
        }
        return [
            'kind' => 'remote',
            'url' => $url,
            'headers' => [],
            'contentLength' => $file->size,
        ];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $this->ensureAccessToken();
        $name = trim($name);
        if ($name === '') {
            throw new \RuntimeException('dir name is empty');
        }
        $parentId = $this->resolveId($parentDir);
        $out = $this->postAPI('/nd.bizuserres.s/v1/file/create_dir', [
            'parentId' => $parentId,
            'dirName' => $name,
        ]);
        if (!self::isSuccessMsg((string) ($out['msg'] ?? ''))) {
            throw new \RuntimeException('make dir failed: ' . trim((string) ($out['msg'] ?? '')));
        }
    }

    public function rename(string $path, string $newName): void
    {
        $this->ensureAccessToken();
        $fileId = trim($this->resolveId($path));
        if ($fileId === '') {
            throw new \RuntimeException('file id is empty');
        }
        $name = trim($newName);
        if ($name === '') {
            throw new \RuntimeException('new name is empty');
        }
        $out = $this->postAPI('/nd.bizuserres.s/v1/file/rename', [
            'fileId' => $fileId,
            'newName' => $name,
        ]);
        if (!self::isSuccessMsg((string) ($out['msg'] ?? ''))) {
            throw new \RuntimeException('rename failed: ' . trim((string) ($out['msg'] ?? '')));
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $this->ensureAccessToken();
        $fileId = trim($this->resolveId($path));
        if ($fileId === '') {
            throw new \RuntimeException('file id is empty');
        }
        $out = $this->postAPI('/nd.bizuserres.s/v1/file/delete_file', [
            'fileIds' => [$fileId],
        ]);
        if (!self::isSuccessMsg((string) ($out['msg'] ?? ''))) {
            throw new \RuntimeException('delete failed: ' . trim((string) ($out['msg'] ?? '')));
        }
        $taskId = trim((string) ($out['data']['taskId'] ?? ''));
        if ($taskId === '') {
            return;
        }
        $this->waitTaskDone($taskId);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $this->ensureAccessToken();
        $fileId = trim($this->resolveId($srcPath));
        if ($fileId === '') {
            throw new \RuntimeException('file id is empty');
        }
        $parentId = $this->resolveId($dstDir);
        $out = $this->postAPI('/nd.bizuserres.s/v1/file/move_file', [
            'fileIds' => [$fileId],
            'parentId' => $parentId,
        ]);
        if (!self::isSuccessMsg((string) ($out['msg'] ?? ''))) {
            throw new \RuntimeException('move failed: ' . trim((string) ($out['msg'] ?? '')));
        }
        $taskId = trim((string) ($out['data']['taskId'] ?? ''));
        if ($taskId !== '') {
            $this->waitTaskDone($taskId);
        }
        $base = Path::base(Path::fixAndClean('/' . ltrim($srcPath, '/')));
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $this->ensureAccessToken();
        $fileId = trim($this->resolveId($srcPath));
        if ($fileId === '') {
            throw new \RuntimeException('file id is empty');
        }
        $parentId = $this->resolveId($dstDir);
        $out = $this->postAPI('/nd.bizuserres.s/v1/file/copy_file', [
            'fileIds' => [$fileId],
            'parentId' => $parentId,
        ]);
        if (!self::isSuccessMsg((string) ($out['msg'] ?? ''))) {
            throw new \RuntimeException('copy failed: ' . trim((string) ($out['msg'] ?? '')));
        }
        $taskId = trim((string) ($out['data']['taskId'] ?? ''));
        if ($taskId !== '') {
            $this->waitTaskDone($taskId);
        }
        $base = Path::base(Path::fixAndClean('/' . ltrim($srcPath, '/')));
        if ($newName !== '' && $newName !== $base) {
            $this->rename(Path::join($dstDir, $base), $newName);
        }
    }

    private function waitTaskDone(string $taskId): void
    {
        $maxTry = 30;
        for ($i = 0; $i < $maxTry; $i++) {
            $out = $this->postAPI('/nd.bizuserres.s/v1/get_task_status', ['taskId' => $taskId]);
            if (!self::isSuccessMsg((string) ($out['msg'] ?? ''))) {
                throw new \RuntimeException('get task status failed: ' . trim((string) ($out['msg'] ?? '')));
            }
            $status = (int) ($out['data']['status'] ?? 0);
            if ($status === 2) {
                return;
            }
            if ($status === -1 || $status === 3) {
                throw new \RuntimeException('task ' . $taskId . ' failed with status=' . $status);
            }
            if ($i === $maxTry - 1) {
                break;
            }
            usleep(300000);
        }
        throw new \RuntimeException('task ' . $taskId . ' timeout');
    }

    private function waitUploadTaskInfo(string $taskId): void
    {
        $maxTry = 300;
        for ($i = 0; $i < $maxTry; $i++) {
            $out = $this->postAPI('/nd.bizuserres.s/v1/file/get_info_by_task_id', ['taskId' => $taskId]);
            if ((string) ($out['data']['fileId'] ?? '') !== '') {
                return;
            }
            $code = (int) ($out['code'] ?? 0);
            if (!in_array($code, [145, 146, 147, 155, 163, 0], true)) {
                $msg = trim((string) ($out['msg'] ?? ''));
                if ($msg !== '') {
                    throw new \RuntimeException('upload task failed: code=' . $code . ' msg=' . $msg);
                }
            }
            if ($i === $maxTry - 1) {
                break;
            }
            usleep(1000000);
        }
        throw new \RuntimeException('upload task ' . $taskId . ' timeout');
    }

    // ------------------------------------------------------------------
    // Upload
    // ------------------------------------------------------------------

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $this->ensureAccessToken();
        $name = trim($name);
        if ($name === '') {
            throw new \RuntimeException('file name is empty');
        }
        if (!is_file($sourceFile)) {
            throw new \RuntimeException('file is nil');
        }
        $size = (int) filesize($sourceFile);
        if ($size < 0) {
            throw new \RuntimeException('invalid file size');
        }
        $parentId = $this->resolveId($dstDir);
        $md5sum = md5_file($sourceFile);
        if ($md5sum === false) {
            $md5sum = '';
        }
        [$token, $code] = $this->getUploadToken($parentId, $name, $size, $md5sum);
        $taskId = trim((string) ($token['taskId'] ?? ''));
        $alreadyDone = (bool) ($token['alreadyDone'] ?? false);
        if ($code === 156 || $alreadyDone) {
            if ($taskId === '') {
                throw new \RuntimeException('instant upload returns empty task id');
            }
            $this->waitUploadTaskInfo($taskId);
            return;
        }
        $objectPath = (string) ($token['objectPath'] ?? '');
        $bucketName = (string) ($token['bucketName'] ?? '');
        $endPoint = (string) ($token['endPoint'] ?? '');
        $accessKey = (string) ($token['accessKeyID'] ?? '');
        $secretKey = (string) ($token['secretAccessKey'] ?? '');
        $sessionToken = (string) ($token['sessionToken'] ?? '');
        if ($objectPath === '' || $bucketName === '' || $endPoint === '' || $accessKey === '' || $secretKey === '') {
            throw new \RuntimeException('upload token is incomplete');
        }
        $ossEndpoint = self::normalizeOSSEndpoint($endPoint, $bucketName);
        $scheme = str_starts_with($ossEndpoint, 'http://') ? 'http://' : 'https://';
        $endpointHost = preg_replace('#^https?://#', '', $ossEndpoint) ?? $ossEndpoint;
        $bucketBase = $scheme . $bucketName . '.' . $endpointHost;
        $oss = [
            'bucket' => $bucketName,
            'base' => $bucketBase,
            'object' => ltrim($objectPath, '/'),
            'ak' => $accessKey,
            'sk' => $secretKey,
            'token' => $sessionToken,
        ];
        if ($size === 0) {
            $this->ossPutObject($oss, '');
        } else {
            $this->ossMultipartUpload($oss, $sourceFile, $size);
        }
        if ($taskId === '') {
            return;
        }
        $this->waitUploadTaskInfo($taskId);
    }

    /**
     * @return array{0:array<string,mixed>,1:int} [tokenData, code]
     */
    private function getUploadToken(string $parentId, string $name, int $size, string $md5sum): array
    {
        $res = ['fileSize' => $size];
        if ($md5sum !== '') {
            $res['md5'] = $md5sum;
        }
        $out = $this->postAPI('/nd.bizuserres.s/v1/get_res_center_token', [
            'capacity' => 2,
            'name' => $name,
            'parentId' => $parentId,
            'res' => $res,
        ]);
        $code = (int) ($out['code'] ?? 0);
        $msg = trim((string) ($out['msg'] ?? ''));
        if (!self::isSuccessMsg($msg) && !self::isUploadAlreadyDone($msg)) {
            throw new \RuntimeException('get upload token failed: ' . $msg);
        }
        $data = is_array($out['data'] ?? null) ? $out['data'] : [];
        if ((string) ($data['taskId'] ?? '') === '') {
            throw new \RuntimeException('get upload token failed: empty task id');
        }
        $data['alreadyDone'] = ($code === 156 || self::isUploadAlreadyDone($msg));
        $creds = is_array($data['creds'] ?? null) ? $data['creds'] : [];
        if ((string) ($data['accessKeyID'] ?? '') === '') {
            $data['accessKeyID'] = (string) ($creds['accessKeyID'] ?? '');
        }
        if ((string) ($data['secretAccessKey'] ?? '') === '') {
            $data['secretAccessKey'] = (string) ($creds['secretAccessKey'] ?? '');
        }
        if ((string) ($data['sessionToken'] ?? '') === '') {
            $data['sessionToken'] = (string) ($creds['sessionToken'] ?? '');
        }
        $ep = (string) ($data['endPoint'] ?? '');
        $fullEp = trim((string) ($data['fullEndPoint'] ?? ''));
        if (trim($ep) === '') {
            $ep = $fullEp;
        }
        $epTrim = trim($ep);
        if ($epTrim !== '' && !str_starts_with($epTrim, 'http://') && !str_starts_with($epTrim, 'https://')) {
            if ($fullEp !== '') {
                $ep = $fullEp;
            } elseif (trim((string) ($data['bucketName'] ?? '')) !== '') {
                $host = $epTrim;
                $bucket = trim((string) $data['bucketName']);
                $prefix = $bucket . '.';
                if (str_starts_with($host, $prefix)) {
                    $ep = 'https://' . $host;
                } else {
                    $ep = 'https://' . $bucket . '.' . $host;
                }
            } else {
                $ep = 'https://' . $epTrim;
            }
        }
        $data['endPoint'] = $ep;
        return [$data, $code];
    }

    private static function normalizeOSSEndpoint(string $endpoint, string $bucket): string
    {
        $ep = trim($endpoint);
        if ($ep === '') {
            return $ep;
        }
        if (!str_starts_with($ep, 'http://') && !str_starts_with($ep, 'https://')) {
            $ep = 'https://' . $ep;
        }
        $u = parse_url($ep);
        if ($u === false || empty($u['host'])) {
            return $ep;
        }
        $scheme = $u['scheme'] ?? 'https';
        $host = (string) $u['host'];
        $prefix = trim($bucket);
        if ($prefix !== '' && str_starts_with($host, $prefix . '.')) {
            $host = substr($host, strlen($prefix) + 1);
        }
        $port = isset($u['port']) ? ':' . $u['port'] : '';
        return $scheme . '://' . $host . $port;
    }

    private static function calcUploadPartSize(int $size): int
    {
        $mb = 1024 * 1024;
        $gb = 1024 * 1024 * 1024;
        if ($size <= 100 * $mb) {
            return 1 * $mb;
        }
        if ($size <= 16 * $gb) {
            return 2 * $mb;
        }
        if ($size <= 160 * $gb) {
            return 4 * $mb;
        }
        return 8 * $mb;
    }

    /**
     * @param array{bucket:string,base:string,object:string,ak:string,sk:string,token:string} $oss
     * @param array<string,string> $subresources
     * @param array<string,string> $headers
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed,error:string}
     */
    private function ossRequest(array $oss, string $method, array $subresources, ?string $body, array $headers): array
    {
        $date = gmdate('D, d M Y H:i:s \G\M\T');
        $headers['Date'] = $date;
        if ($oss['token'] !== '') {
            $headers['x-oss-security-token'] = $oss['token'];
        }
        $resource = '/' . $oss['bucket'] . '/' . $oss['object'];
        if ($subresources !== []) {
            ksort($subresources);
            $parts = [];
            foreach ($subresources as $k => $v) {
                $parts[] = $v === '' ? (string) $k : $k . '=' . $v;
            }
            $resource .= '?' . implode('&', $parts);
        }
        $canonOss = '';
        $ossHeaders = [];
        foreach ($headers as $k => $v) {
            $lower = strtolower((string) $k);
            if (str_starts_with($lower, 'x-oss-')) {
                $ossHeaders[$lower] = trim((string) $v);
            }
        }
        ksort($ossHeaders);
        foreach ($ossHeaders as $k => $v) {
            $canonOss .= $k . ':' . $v . "\n";
        }
        $contentMd5 = (string) ($headers['Content-MD5'] ?? '');
        $contentType = (string) ($headers['Content-Type'] ?? '');
        $stringToSign = $method . "\n" . $contentMd5 . "\n" . $contentType . "\n" . $date . "\n" . $canonOss . $resource;
        $signature = base64_encode(hash_hmac('sha1', $stringToSign, $oss['sk'], true));
        $headers['Authorization'] = 'OSS ' . $oss['ak'] . ':' . $signature;
        $encodedPath = implode('/', array_map('rawurlencode', explode('/', $oss['object'])));
        $url = $oss['base'] . '/' . $encodedPath;
        if ($subresources !== []) {
            ksort($subresources);
            $qparts = [];
            foreach ($subresources as $k => $v) {
                $qparts[] = $v === '' ? rawurlencode((string) $k) : rawurlencode((string) $k) . '=' . rawurlencode($v);
            }
            $url .= '?' . implode('&', $qparts);
        }
        return Http::request($method, $url, $body, $headers, ['timeout' => 300]);
    }

    /** @param array{bucket:string,base:string,object:string,ak:string,sk:string,token:string} $oss */
    private function ossPutObject(array $oss, string $content): void
    {
        $res = $this->ossRequest($oss, 'PUT', [], $content, [
            'Content-Type' => 'application/octet-stream',
        ]);
        if ($res['status'] < 200 || $res['status'] >= 300) {
            throw new \RuntimeException('oss put object failed, status: ' . $res['status'] . ', body: ' . substr($res['body'], 0, 300));
        }
    }

    /** @param array{bucket:string,base:string,object:string,ak:string,sk:string,token:string} $oss */
    private function ossMultipartUpload(array $oss, string $sourceFile, int $size): void
    {
        $partSize = self::calcUploadPartSize($size);
        $init = $this->ossRequest($oss, 'POST', ['uploads' => ''], '', ['Content-Type' => 'application/octet-stream']);
        if ($init['status'] < 200 || $init['status'] >= 300) {
            throw new \RuntimeException('oss initiate multipart failed, status: ' . $init['status'] . ', body: ' . substr($init['body'], 0, 300));
        }
        if (!preg_match('#<UploadId>([^<]+)</UploadId>#', $init['body'], $m)) {
            throw new \RuntimeException('oss initiate multipart failed: missing UploadId');
        }
        $uploadId = html_entity_decode($m[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
        $partCount = intdiv($size + $partSize - 1, $partSize);
        $parts = [];
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        try {
            for ($i = 1; $i <= $partCount; $i++) {
                $offset = ($i - 1) * $partSize;
                $len = min($partSize, $size - $offset);
                $etag = '';
                $lastErr = null;
                for ($attempt = 0; $attempt < 3; $attempt++) {
                    fseek($fh, $offset);
                    $data = $len > 0 ? (string) fread($fh, $len) : '';
                    if ($len > 0 && strlen($data) !== $len) {
                        $lastErr = new \RuntimeException('failed to read upload chunk');
                        usleep(1000000);
                        continue;
                    }
                    try {
                        $res = $this->ossRequest($oss, 'PUT', [
                            'partNumber' => (string) $i,
                            'uploadId' => $uploadId,
                        ], $data, [
                            'Content-Type' => 'application/octet-stream',
                        ]);
                        if ($res['status'] < 200 || $res['status'] >= 300) {
                            throw new \RuntimeException('oss upload part failed, status: ' . $res['status'] . ', body: ' . substr($res['body'], 0, 300));
                        }
                        $etag = (string) ($res['headers']['etag'] ?? '');
                        $lastErr = null;
                        break;
                    } catch (\Throwable $e) {
                        $lastErr = $e;
                        usleep(1000000);
                    }
                }
                if ($lastErr !== null) {
                    throw new \RuntimeException('failed to upload part ' . $i . ': ' . $lastErr->getMessage());
                }
                $parts[] = ['partNumber' => $i, 'etag' => $etag];
            }
        } finally {
            fclose($fh);
        }
        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<CompleteMultipartUpload>\n";
        foreach ($parts as $p) {
            $etag = str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $p['etag']);
            $xml .= '<Part><PartNumber>' . $p['partNumber'] . '</PartNumber><ETag>' . $etag . '</ETag></Part>' . "\n";
        }
        $xml .= '</CompleteMultipartUpload>';
        $complete = $this->ossRequest($oss, 'POST', ['uploadId' => $uploadId], $xml, [
            'Content-Type' => 'application/xml',
        ]);
        if ($complete['status'] < 200 || $complete['status'] >= 300) {
            throw new \RuntimeException('oss complete multipart failed, status: ' . $complete['status'] . ', body: ' . substr($complete['body'], 0, 300));
        }
    }

    private static function isSuccessMsg(string $msg): bool
    {
        $msg = trim($msg);
        return $msg === '' || strcasecmp($msg, 'success') === 0;
    }

    private static function isUploadAlreadyDone(string $msg): bool
    {
        $msg = trim($msg);
        if ($msg === '') {
            return false;
        }
        $lower = strtolower($msg);
        return $msg === '上传已完成'
            || $msg === '秒传成功'
            || $lower === 'upload completed'
            || $lower === 'already uploaded';
    }

    public function details(): ?array
    {
        try {
            $this->ensureAccessToken();
            $resp = $this->postAPI('/nd.bizassets.s/v1/get_assets', null);
        } catch (\Throwable) {
            return null;
        }
        if (!self::isSuccessMsg((string) ($resp['msg'] ?? ''))) {
            return null;
        }
        $total = (int) ($resp['data']['totalSpaceSize'] ?? 0);
        $used = (int) ($resp['data']['usedSpaceSize'] ?? 0);
        if ($total <= 0) {
            return null;
        }
        return [
            'total_space' => $total,
            'used_space' => $used,
            'free_space' => max(0, $total - $used),
        ];
    }

    // ------------------------------------------------------------------
    // Offline download (port of drivers/guangyapan/offline.go)
    // ------------------------------------------------------------------

    /** @return array<int,string> */
    public function offlineTools(): array
    {
        return ['GuangYaPan'];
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
        $resolveResp = $this->postAPI('/cloudcollection/v1/resolve_res', ['url' => $uri]);
        if (!self::isSuccessMsg((string) ($resolveResp['msg'] ?? ''))) {
            throw new \RuntimeException('resolve offline resource failed: ' . trim((string) ($resolveResp['msg'] ?? '')));
        }
        $resolved = is_array($resolveResp['data'] ?? null) ? $resolveResp['data'] : [];
        $dstId = $this->resolveId($dstDir);
        $rootId = $this->getRootFolderID();
        $parentId = $dstId === $rootId ? '' : $dstId;
        $taskUrl = trim((string) ($resolved['url'] ?? ''));
        if ($taskUrl === '') {
            $taskUrl = $uri;
        }
        $name = trim((string) ($options['file_name'] ?? ''));
        $bt = is_array($resolved['btResInfo'] ?? null) ? $resolved['btResInfo'] : [];
        if ($name === '') {
            $name = trim((string) ($bt['fileName'] ?? ''));
        }
        if ($name === '') {
            $p = (string) (parse_url($taskUrl, PHP_URL_PATH) ?? '');
            $base = trim((string) pathinfo($p, PATHINFO_BASENAME));
            $base = rawurldecode($base);
            if ($base !== '' && $base !== '.' && $base !== '/') {
                $name = $base;
            } else {
                $name = 'offline_download';
            }
        }
        $body = [
            'url' => $taskUrl,
            'parentId' => $parentId,
            'newName' => $name,
        ];
        $subfiles = is_array($bt['subfiles'] ?? null) ? $bt['subfiles'] : [];
        if ($subfiles !== []) {
            $indexes = [];
            foreach ($subfiles as $i => $sf) {
                if (is_array($sf) && array_key_exists('fileIndex', $sf) && $sf['fileIndex'] !== null) {
                    $indexes[] = (int) $sf['fileIndex'];
                } else {
                    $indexes[] = (int) $i;
                }
            }
            if ($indexes !== []) {
                $body['fileIndexes'] = $indexes;
            }
        }
        $createResp = $this->postAPI('/cloudcollection/v1/create_task', $body);
        if (!self::isSuccessMsg((string) ($createResp['msg'] ?? ''))) {
            throw new \RuntimeException('create offline task failed: ' . trim((string) ($createResp['msg'] ?? '')));
        }
        $taskId = trim((string) ($createResp['data']['taskId'] ?? ''));
        if ($taskId === '') {
            throw new \RuntimeException('create offline task failed: empty task id');
        }
        return [
            'task_id' => $taskId,
            'status' => 'queued',
            'raw' => [
                'taskId' => $taskId,
                'fileName' => $name,
                'res' => $taskUrl,
                'url' => (string) ($createResp['data']['url'] ?? ''),
            ],
        ];
    }

    /**
     * @return array{percent:float,status:int|string,done:bool,failed:bool,message:string,raw:mixed}
     */
    public function offlineDownloadStatus(string $taskId): array
    {
        $resp = $this->postAPI('/cloudcollection/v1/list_task', ['taskIds' => [$taskId]]);
        if (!self::isSuccessMsg((string) ($resp['msg'] ?? ''))) {
            throw new \RuntimeException('list offline tasks failed: ' . trim((string) ($resp['msg'] ?? '')));
        }
        $list = is_array($resp['data']['list'] ?? null) ? $resp['data']['list'] : [];
        foreach ($list as $t) {
            if (!is_array($t) || (string) ($t['taskId'] ?? '') !== $taskId) {
                continue;
            }
            $status = (int) ($t['status'] ?? 0);
            $progress = (float) ($t['progress'] ?? 0);
            $done = $status === 2 || $status === 5;
            $failed = $status === 3 || $status === 4;
            $text = match ($status) {
                0 => 'queued',
                1 => $progress > 0 ? 'running (' . (int) $progress . '%)' : 'running',
                2 => 'completed',
                3 => 'failed',
                4 => 'canceled',
                5 => 'partially completed',
                default => 'unknown status ' . $status,
            };
            return [
                'percent' => $progress,
                'status' => $status,
                'done' => $done,
                'failed' => $failed,
                'message' => $text,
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
        $resp = $this->postAPI('/cloudcollection/v2/delete_task', ['taskIds' => [$taskId]]);
        if (!self::isSuccessMsg((string) ($resp['msg'] ?? ''))) {
            throw new \RuntimeException('delete offline tasks failed: ' . trim((string) ($resp['msg'] ?? '')));
        }
    }
}
