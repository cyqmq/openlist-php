<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/139 ("139Yun"): China Mobile 139 Cloud.
 *
 * Storage types: personal_new (default new personal API), personal (legacy
 * personal), family, group and share (public share links, including merged
 * multi-share roots). Supports authorization token refresh, 139 Mail password
 * login + fast cookie login + SMS risk-control flow, two-layer encrypted
 * third-party login, route policy hosts, signed cloud API requests, encrypted
 * share/album requests, list/get/link/mkdir/move/rename/copy/remove, new and
 * legacy chunked uploads and quota details.
 *
 * Notes / simplifications:
 *  - Cookies/authorization/token updates are kept in memory only (no storage
 *    persistence, no background 12h refresh timer).
 *  - Upload chunk retries and sign_check (status 7) are implemented sequentially
 *    (no rate-limited reader / section cache), which is functionally equivalent
 *    for local temp files.
 */
final class Yun139Driver extends AbstractDriver
{
    private const META_PERSONAL = 'personal';
    private const META_FAMILY = 'family';
    private const META_GROUP = 'group';
    private const META_PERSONAL_NEW = 'personal_new';
    private const META_SHARE = 'share';

    private const KEY_HEX_1 = '73634235495062495331515373756c734e7253306c673d3d';
    private const KEY_HEX_2 = '7150714477323633586746674c337538';
    private const MAIL_PUBLIC_KEY = 'MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAnsOHTFtwW5rq/8gGhPlM5Z3RPdeN/d+FYIHb5JmcfBOCozXuT8c+0anvxtkjzghixwNlnmBuhN8OYfS789YuH/qReQbHC7OdlisLildNWPHRNUYcPa0W3lXSG3+81CXK7FDXPvXo5ubw2GqVbIsccMarI1dyfXdi4ITiCXvmM9wYBdUs9yXtoorhlpyYUI2GV8HNsQjWK9P5QZHT3ox5Qy+mjRmvv6RUFJLPOMkOS/pGZ0DwC1ypFZBxstW0/ftVupdOmGWvW7J2/e3dq3A/UvIkC4YUY/diL1wighJx1G9MiRROISjNMvNyUDSTqPJy516+l3sgHEbc067QIJx2NQIDAQAB';
    private const SHARE_AES_KEY = 'PVGDwmcvfs1uV3d1';

    private string $authorization = '';
    private string $account = '';
    private string $username = '';
    private string $password = '';
    private string $smsCode = '';
    private string $mailCookies = '';
    private string $rootFolderId = '';
    private string $type = self::META_PERSONAL_NEW;
    private string $linkId = '';
    private string $cloudId = '';
    private string $userDomainId = '';
    private int $customUploadPartSize = 0;
    private bool $reportRealSize = true;
    private bool $useLargeThumbnail = false;
    private bool $useOldStreamUpload = false;
    private string $clientType = 'web';

    private string $personalCloudHost = '';
    private string $familyCloudHost = '';
    private string $groupCloudHost = '';
    private string $providerRoot = '';

    /** @var array<string,array<string,mixed>> */
    private array $metaCache = [];
    /** @var array<string,array<int,array<string,mixed>>> */
    private array $dirCache = [];

    public static function info(): array
    {
        return self::metaInfo('139Yun');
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
        $a = $this->addition;
        $this->authorization = trim((string) ($a['authorization'] ?? ''));
        $this->username = trim((string) ($a['username'] ?? ''));
        $this->password = (string) ($a['password'] ?? '');
        $this->smsCode = (string) ($a['sms_code'] ?? '');
        $this->mailCookies = trim((string) ($a['mail_cookies'] ?? ''));
        $this->rootFolderId = trim((string) ($a['root_folder_id'] ?? ''));
        $t = trim((string) ($a['type'] ?? self::META_PERSONAL_NEW));
        $this->type = $t !== '' ? $t : self::META_PERSONAL_NEW;
        $this->linkId = (string) ($a['link_id'] ?? '');
        $this->cloudId = trim((string) ($a['cloud_id'] ?? ''));
        $this->userDomainId = trim((string) ($a['user_domain_id'] ?? ''));
        $this->customUploadPartSize = (int) ($a['custom_upload_part_size'] ?? 0);
        $this->reportRealSize = self::toBool($a['report_real_size'] ?? null, true);
        $this->useLargeThumbnail = self::toBool($a['use_large_thumbnail'] ?? null, false);
        $this->useOldStreamUpload = self::toBool($a['use_old_stream_upload'] ?? null, false);
        $ct = trim((string) ($a['client_type'] ?? 'web'));
        $this->clientType = $ct !== '' ? $ct : 'web';

        if (!$this->isShare()) {
            $this->validateAndInitCredentials();
        }
        if ($this->authorization !== '') {
            $this->refreshToken();
            $resp = $this->requestRoute([
                'userInfo' => [
                    'userType' => 1,
                    'accountType' => 1,
                    'accountName' => $this->account,
                ],
                'modAddrType' => 1,
            ]);
            $list = $resp['data']['routePolicyList'] ?? [];
            if (is_array($list)) {
                foreach ($list as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    switch ((string) ($item['modName'] ?? '')) {
                        case 'personal':
                            $this->personalCloudHost = (string) ($item['httpsUrl'] ?? '');
                            break;
                        case 'group':
                            $this->groupCloudHost = (string) ($item['httpsUrl'] ?? '');
                            break;
                        case 'family':
                            $this->familyCloudHost = (string) ($item['httpsUrl'] ?? '');
                            break;
                    }
                }
            }
            if ($this->personalCloudHost === '') {
                throw new \RuntimeException('PersonalCloudHost is empty');
            }
            if ($this->isGroup() || $this->isFamily()) {
                if ($this->groupCloudHost === '') {
                    throw new \RuntimeException('GroupCloudHost is empty');
                }
                if ($this->familyCloudHost === '') {
                    throw new \RuntimeException('FamilyCloudHost is empty');
                }
            }
        }

        switch ($this->type) {
            case self::META_PERSONAL_NEW:
                if ($this->rootFolderId === '') {
                    $this->rootFolderId = '/';
                }
                break;
            case self::META_PERSONAL:
                if ($this->rootFolderId === '') {
                    $this->rootFolderId = 'root';
                }
                break;
            case self::META_GROUP:
                if ($this->rootFolderId === '') {
                    $this->rootFolderId = $this->cloudId;
                }
                $this->groupGetFiles($this->rootFolderId);
                break;
            case self::META_SHARE:
                if ($this->rootFolderId === '') {
                    $this->rootFolderId = 'root';
                }
                if ($this->shareEntries() === []) {
                    throw new \RuntimeException('link_id is empty');
                }
                break;
            case self::META_FAMILY:
                try {
                    $root = $this->getFamilyRootPath($this->cloudId);
                } catch (\Throwable $e) {
                    throw new \RuntimeException('failed to get family root path: ' . $e->getMessage());
                }
                if ($root === '') {
                    throw new \RuntimeException('failed to get family root path: empty root path');
                }
                $this->providerRoot = $root;
                if ($this->rootFolderId === '') {
                    $this->rootFolderId = $root;
                }
                $this->familyGetFiles($this->rootFolderId);
                break;
            default:
                throw new \RuntimeException('not implement');
        }
    }

    private function isFamily(): bool
    {
        return $this->type === self::META_FAMILY;
    }

    private function isGroup(): bool
    {
        return $this->type === self::META_GROUP;
    }

    private function isShare(): bool
    {
        return $this->type === self::META_SHARE;
    }

    // ------------------------------------------------------------------
    // JSON / signing helpers
    // ------------------------------------------------------------------

    private static function goJsonString(string $s): string
    {
        $j = json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($j === false) {
            $j = '""';
        }
        return str_replace(['<', '>', '&'], ['\u003c', '\u003e', '\u0026'], $j);
    }

    private static function canonicalJson(mixed $v): string
    {
        if ($v === null) {
            return 'null';
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_int($v)) {
            return (string) $v;
        }
        if (is_float($v)) {
            if (floor($v) === $v && abs($v) < 9.0e15) {
                return (string) (int) $v;
            }
            return rtrim(rtrim(sprintf('%.12F', $v), '0'), '.');
        }
        if (is_string($v)) {
            return self::goJsonString($v);
        }
        if (is_object($v)) {
            $v = (array) $v;
        }
        if (is_array($v)) {
            if (array_is_list($v)) {
                $items = [];
                foreach ($v as $item) {
                    $items[] = self::canonicalJson($item);
                }
                return '[' . implode(',', $items) . ']';
            }
            ksort($v, SORT_STRING);
            $pairs = [];
            foreach ($v as $k => $val) {
                $pairs[] = self::goJsonString((string) $k) . ':' . self::canonicalJson($val);
            }
            return '{' . implode(',', $pairs) . '}';
        }
        return 'null';
    }

    private static function encodeURIComponent(string $str): string
    {
        $r = urlencode($str);
        return str_replace(['+', '%21', '%27', '%28', '%29', '%2A', '%7E'], ['%20', '!', "'", '(', ')', '*', '~'], $r);
    }

    private static function calSign(string $body, string $ts, string $randStr): string
    {
        $body = self::encodeURIComponent($body);
        $chars = str_split($body);
        sort($chars, SORT_STRING);
        $body = implode('', $chars);
        $b64 = base64_encode($body);
        $res = md5($b64) . md5($ts . ':' . $randStr);
        return strtoupper(md5($res));
    }

    private static function nowMs(): int
    {
        return (int) (microtime(true) * 1000);
    }

    // ------------------------------------------------------------------
    // Crypto helpers
    // ------------------------------------------------------------------

    private static function aesCbcCipher(string $key): string
    {
        return match (strlen($key)) {
            24 => 'aes-192-cbc',
            32 => 'aes-256-cbc',
            default => 'aes-128-cbc',
        };
    }

    private static function aesCbcEncrypt(string $plain, string $key, string $iv): string
    {
        $out = openssl_encrypt($plain, self::aesCbcCipher($key), $key, OPENSSL_RAW_DATA, $iv);
        if ($out === false) {
            throw new \RuntimeException('aes encrypt failed');
        }
        return $out;
    }

    private static function aesCbcDecrypt(string $cipherText, string $key, string $iv): string
    {
        $out = openssl_decrypt($cipherText, self::aesCbcCipher($key), $key, OPENSSL_RAW_DATA, $iv);
        if ($out === false) {
            throw new \RuntimeException('aes decrypt failed');
        }
        return $out;
    }

    private static function aesEcbDecrypt(string $cipherText, string $key): string
    {
        $len = strlen($cipherText);
        if ($len === 0 || $len % 16 !== 0) {
            throw new \RuntimeException('AES ECB decrypt: ciphertext is not a multiple of the block size');
        }
        $plain = openssl_decrypt($cipherText, 'aes-128-ecb', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING);
        if ($plain === false) {
            throw new \RuntimeException('AES ECB decrypt failed');
        }
        $pad = ord($plain[strlen($plain) - 1]);
        if ($pad > strlen($plain) || $pad === 0) {
            throw new \RuntimeException('pkcs7: invalid padding');
        }
        return substr($plain, 0, strlen($plain) - $pad);
    }

    /**
     * Port of yun139EncryptedRequest: canonical JSON -> AES/CBC/PKCS7 -> base64(iv+cipher).
     *
     * @param array<string,mixed> $body
     * @param array<string,string> $headers
     * @return array<string,mixed>
     */
    private function encryptedRequest(string $url, array $body, array $headers, string $aesKeyHex): array
    {
        $key = (string) hex2bin($aesKeyHex);
        $sortedJson = self::canonicalJson($body);
        $iv = random_bytes(16);
        $encrypted = self::aesCbcEncrypt($sortedJson, $key, $iv);
        $payload = base64_encode($iv . $encrypted);
        $res = Http::request('POST', $url, $payload, $headers, ['timeout' => 60]);
        if ($res['status'] !== 200) {
            throw new \RuntimeException('yun139EncryptedRequest: unexpected status code ' . $res['status'] . ': ' . mb_substr($res['body'], 0, 300));
        }
        $respBody = $res['body'];
        if ($respBody !== '' && $respBody[0] === '{') {
            $decrypted = $respBody;
        } else {
            $decoded = base64_decode($respBody, true);
            if ($decoded === false) {
                throw new \RuntimeException('yun139EncryptedRequest: response base64 decode failed');
            }
            if (strlen($decoded) < 16) {
                throw new \RuntimeException('yun139EncryptedRequest: decoded response is too short');
            }
            $respIv = substr($decoded, 0, 16);
            $respCipher = substr($decoded, 16);
            $decrypted = self::aesCbcDecrypt($respCipher, $key, $respIv);
        }
        $data = json_decode($decrypted, true);
        if (!is_array($data)) {
            throw new \RuntimeException('yun139EncryptedRequest: failed to unmarshal decrypted response');
        }
        return $data;
    }

    // ------------------------------------------------------------------
    // Credentials / login
    // ------------------------------------------------------------------

    /** @return array<int,array{linkID:string,password:string}> */
    private function shareEntries(): array
    {
        $raw = trim($this->linkId);
        if ($raw === '') {
            return [];
        }
        $parts = preg_split('/[\n\r,;]+/', $raw) ?: [];
        $entries = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $entry = ['linkID' => $part, 'password' => ''];
            $pos = strpos($part, '#');
            if ($pos !== false) {
                $entry['linkID'] = trim(substr($part, 0, $pos));
                $entry['password'] = trim(substr($part, $pos + 1));
            }
            if ($entry['linkID'] !== '') {
                $entries[] = $entry;
            }
        }
        return $entries;
    }

    private function validateAndInitCredentials(): void
    {
        $this->authorization = trim($this->authorization);
        $this->username = trim($this->username);
        $this->mailCookies = trim($this->mailCookies);
        if ($this->authorization !== '') {
            if (str_starts_with(strtolower($this->authorization), 'basic ')) {
                throw new \RuntimeException('authorization should not include Basic prefix');
            }
            return;
        }
        if ($this->mailCookies !== '' && !self::hasCookiePair($this->mailCookies)) {
            throw new \RuntimeException('MailCookies format is invalid, please check your configuration');
        }
        $hasUsername = $this->username !== '';
        $hasPassword = trim($this->password) !== '';
        if ($hasUsername !== $hasPassword) {
            throw new \RuntimeException('username and password must be provided together');
        }
        if ($hasUsername) {
            if ($this->mailCookies !== '' && $this->tryFastLoginWithCookies()) {
                return;
            }
            try {
                $this->loginWithPassword();
            } catch (\Throwable $e) {
                throw new \RuntimeException('login with password failed: ' . $e->getMessage());
            }
            return;
        }
        if ($this->mailCookies !== '') {
            if ($this->tryFastLoginWithCookies()) {
                return;
            }
            throw new \RuntimeException('fast login with cookies failed, and cannot fallback to password login (missing username/password)');
        }
        throw new \RuntimeException('authorization is empty and credentials are not provided');
    }

    private static function hasCookiePair(string $raw): bool
    {
        foreach (explode(';', $raw) as $part) {
            $part = trim($part);
            $pos = strpos($part, '=');
            if ($pos !== false) {
                $name = trim(substr($part, 0, $pos));
                $value = trim(substr($part, $pos + 1));
                if ($name !== '' && $value !== '') {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return array<string,string> */
    private static function parseCookieMap(string $raw): array
    {
        $map = [];
        foreach (explode(';', $raw) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $pos = strpos($part, '=');
            if ($pos === false) {
                continue;
            }
            $name = trim(substr($part, 0, $pos));
            $value = trim(substr($part, $pos + 1));
            if ($name !== '') {
                $map[$name] = $value;
            }
        }
        return $map;
    }

    /** @return array{0:string,1:string} */
    private static function extractFastLoginCookies(string $mailCookies): array
    {
        $sid = '';
        $rmkey = '';
        foreach (self::parseCookieMap($mailCookies) as $name => $value) {
            if ($name === 'Os_SSo_Sid') {
                $sid = $value;
            } elseif ($name === 'RMKEY') {
                $rmkey = $value;
            }
        }
        return [$sid, $rmkey];
    }

    /** @return array<string,string> */
    private function mergeMailCookies(array $respCookies): array
    {
        $map = self::parseCookieMap($this->mailCookies);
        foreach ($respCookies as $sc) {
            $first = explode(';', $sc, 2)[0];
            $pos = strpos($first, '=');
            if ($pos === false) {
                continue;
            }
            $name = trim(substr($first, 0, $pos));
            $value = trim(substr($first, $pos + 1));
            if ($name !== '') {
                $map[$name] = $value;
            }
        }
        $parts = [];
        foreach ($map as $k => $v) {
            $parts[] = $k . '=' . $v;
        }
        $this->mailCookies = implode(';', $parts);
        $this->persistAddition(['mail_cookies' => $this->mailCookies]);
        return $map;
    }

    private function refreshToken(): void
    {
        try {
            $decode = base64_decode($this->authorization, true);
            if ($decode === false) {
                throw new \RuntimeException('authorization decode failed');
            }
            $splits = explode(':', $decode);
            if (count($splits) < 3) {
                throw new \RuntimeException('authorization is invalid, splits < 3');
            }
            $this->account = $splits[1];
            $strs = explode('|', $splits[2]);
            if (count($strs) < 4) {
                throw new \RuntimeException('authorization is invalid, strs < 4');
            }
            if (!preg_match('/^-?\d+$/', $strs[3])) {
                throw new \RuntimeException('authorization expiration is invalid');
            }
            $expiration = (int) $strs[3];
            $expiration -= self::nowMs();
            if ($expiration > 1000 * 60 * 60 * 24 * 15) {
                return;
            }
            if ($expiration < 0) {
                throw new \RuntimeException('authorization has expired');
            }
            $url = 'https://aas.caiyun.feixin.10086.cn:443/tellin/authTokenRefresh.do';
            $reqBody = '<root><token>' . $splits[2] . '</token><account>' . $splits[1] . '</account><clienttype>656</clienttype></root>';
            $res = Http::request('POST', $url, $reqBody, [
                'Content-Type' => 'application/xml',
            ], ['timeout' => 30]);
            $xml = @simplexml_load_string($res['body']);
            $return = $xml !== false ? (string) $xml->return : '';
            $token = $xml !== false ? (string) $xml->token : '';
            $desc = $xml !== false ? (string) $xml->desc : '';
            if ($xml === false || $return !== '0' || $token === '') {
                throw new \RuntimeException('token refresh failed, desc: ' . $desc);
            }
            $this->authorization = base64_encode($splits[0] . ':' . $splits[1] . ':' . $token);
            $this->persistAddition(['authorization' => $this->authorization]);
        } catch (\Throwable $e) {
            $this->loginAfterAuthorizationFailure($e);
        }
    }

    private function loginAfterAuthorizationFailure(\Throwable $cause): void
    {
        try {
            $this->loginWithPassword();
        } catch (\Throwable $e) {
            throw new \RuntimeException($cause->getMessage() . '; password login failed: ' . $e->getMessage());
        }
    }

    private function loginWithPassword(): string
    {
        if ($this->username === '' || $this->password === '') {
            throw new \RuntimeException('username or password is empty');
        }
        $passId = $this->step1PasswordLogin();
        $token = $this->step2GetSingleToken($passId);
        $newAuth = $this->step3ThirdPartyLogin($token);
        $this->authorization = $newAuth;
        $this->persistAddition(['authorization' => $newAuth]);
        return $newAuth;
    }

    private function tryFastLoginWithCookies(): bool
    {
        [$sid, $rmkey] = self::extractFastLoginCookies($this->mailCookies);
        if ($sid === '' || $rmkey === '') {
            return false;
        }
        try {
            $token = $this->step2GetSingleToken($sid);
            $auth = $this->step3ThirdPartyLogin($token);
            $this->authorization = $auth;
            $this->persistAddition(['authorization' => $auth]);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return string sid */
    private function step1PasswordLogin(): string
    {
        $hashedPassword = sha1('fetion.com.cn:' . $this->password);
        $cguid = (string) self::nowMs();
        $referer = 'https://mail.10086.cn/default.html?&s=1&v=0&u=' . base64_encode($this->username)
            . '&m=1&ec=S001&resource=indexLogin&clientid=1003&auto=on&cguid=' . $cguid . '&mtime=45';
        $headers = [
            'accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7',
            'accept-language' => 'zh-CN,zh;q=0.9,zh-TW;q=0.8,en-US;q=0.7,en;q=0.6,en-GB;q=0.5',
            'cache-control' => 'max-age=0',
            'content-type' => 'application/x-www-form-urlencoded',
            'dnt' => '1',
            'origin' => 'https://mail.10086.cn',
            'priority' => 'u=0, i',
            'referer' => $referer,
            'sec-ch-ua' => '"Microsoft Edge";v="141", "Not?A_Brand";v="8", "Chromium";v="141"',
            'sec-ch-ua-mobile' => '?0',
            'sec-ch-ua-platform' => '"Windows"',
            'sec-fetch-dest' => 'document',
            'sec-fetch-mode' => 'navigate',
            'sec-fetch-site' => 'same-origin',
            'sec-fetch-user' => '?1',
            'upgrade-insecure-requests' => '1',
            'user-agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36 Edg/141.0.0.0',
            'Cookie' => $this->mailCookies,
        ];
        $form = http_build_query([
            'UserName' => $this->username,
            'passOld' => '',
            'auto' => 'on',
            'Password' => $hashedPassword,
            'webIndexPagePwdLogin' => '1',
            'pwdType' => '1',
            'clientId' => '1003',
            'authType' => '2',
        ]);
        $res = Http::request('POST', 'https://mail.10086.cn/Login/Login.ashx', $form, $headers, ['follow' => false, 'timeout' => 30]);
        $this->mergeMailCookies(self::responseSetCookies($res['headers']));

        $sid = '';
        $location = (string) ($res['headers']['location'] ?? '');
        if ($location !== '') {
            $q = parse_url($location, PHP_URL_QUERY);
            $params = [];
            if (is_string($q)) {
                parse_str($q, $params);
            }
            $riskCode = (string) ($params['ec'] ?? '');
            if ($riskCode !== '') {
                if (self::smsSceneForRisk($riskCode) === null) {
                    throw new \RuntimeException('139 Mail risk control triggered: ' . $riskCode);
                }
                if (trim($this->smsCode) === '') {
                    $this->sendSmsVerificationCode($riskCode);
                    throw new \RuntimeException('139 Mail SMS verification code sent; fill sms_code and save the storage again');
                }
                return $this->verifySmsCode($riskCode);
            }
            $sid = (string) ($params['sid'] ?? '');
        }
        if ($sid === '') {
            foreach ($this->lastResponseCookies as $c) {
                $first = explode(';', $c, 2)[0];
                $pos = strpos($first, '=');
                if ($pos === false) {
                    continue;
                }
                $name = trim(substr($first, 0, $pos));
                $value = trim(substr($first, $pos + 1));
                if ($name === 'Os_SSo_Sid' || $name === 'sid') {
                    $sid = $value;
                    break;
                }
            }
        }
        if ($sid === '') {
            throw new \RuntimeException('failed to extract sid from login response');
        }
        return $sid;
    }

    /** @var array<int,string> */
    private array $lastResponseCookies = [];

    /**
     * @param array<string,mixed> $headers
     * @return array<int,string>
     */
    private function responseSetCookies(array $headers): array
    {
        $raw = (string) ($headers['set-cookie'] ?? '');
        $list = [];
        if ($raw !== '') {
            foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
                $line = trim($line);
                if ($line !== '') {
                    $list[] = $line;
                }
            }
        }
        $this->lastResponseCookies = $list;
        return $list;
    }

    private static function smsSceneForRisk(string $riskCode): ?int
    {
        return match ($riskCode) {
            'PML401010062' => 2,
            'MW0016' => 4,
            'S025', 'S035' => 1,
            default => null,
        };
    }

    private function encryptMailLoginName(string $account): string
    {
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(self::MAIL_PUBLIC_KEY, 64, "\n") . "-----END PUBLIC KEY-----\n";
        $key = openssl_pkey_get_public($pem);
        if ($key === false) {
            throw new \RuntimeException('parse mail public key failed');
        }
        $enc = '';
        if (!openssl_public_encrypt($account, $enc, $key, OPENSSL_PKCS1_PADDING)) {
            throw new \RuntimeException('encrypt mail login name failed');
        }
        return base64_encode($enc);
    }

    private static function mailXmlField(string $name, string $value): string
    {
        $escape = static fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<string name="' . $escape($name) . '">' . $escape($value) . '</string>';
    }

    /** @return array{code:string,summary:string,loginSuccessUrl:string} */
    private static function parseMailLoginResponse(string $body): array
    {
        $json = json_decode($body, true);
        if (is_array($json)) {
            $code = (string) ($json['code'] ?? '');
            $summary = (string) ($json['summary'] ?? '');
            $url = (string) ($json['var']['loginSuccessUrl'] ?? '');
            if ($code !== '' || $summary !== '' || $url !== '') {
                return ['code' => $code, 'summary' => $summary, 'loginSuccessUrl' => $url];
            }
        }
        $code = '';
        $summary = '';
        $url = '';
        if (preg_match('/[\'"]?code[\'"]?\s*:\s*[\'"]([^\'"]+)/', $body, $m)) {
            $code = $m[1];
        }
        if (preg_match('/[\'"]?summary[\'"]?\s*:\s*[\'"]([^\'"]+)/', $body, $m)) {
            $summary = $m[1];
        }
        if (preg_match('/[\'"]?loginSuccessUrl[\'"]?\s*:\s*[\'"]([^\'"]+)/', $body, $m)) {
            $url = $m[1];
        }
        return ['code' => $code, 'summary' => $summary, 'loginSuccessUrl' => $url];
    }

    private function sendSmsVerificationCode(string $riskCode): void
    {
        $scene = self::smsSceneForRisk($riskCode);
        if ($scene === null) {
            throw new \RuntimeException('139 Mail risk control does not support SMS verification: ' . $riskCode);
        }
        $loginName = $this->encryptMailLoginName($this->username);
        $body = '<object>'
            . self::mailXmlField('loginName', $loginName)
            . self::mailXmlField('fv', '4')
            . self::mailXmlField('clientId', '1003')
            . self::mailXmlField('eMode', '1')
            . self::mailXmlField('loginFailureUrl', '')
            . self::mailXmlField('loginSuccessUrl', '')
            . self::mailXmlField('verifyCode', '')
            . self::mailXmlField('version', '1.0')
            . self::mailXmlField('scene', (string) $scene)
            . '</object>';
        $url = 'https://mail.10086.cn/s?func=' . rawurlencode('login:sendSmsCodeByScene') . '&cguid=' . self::nowMs();
        $res = Http::request('POST', $url, $body, [
            'Cookie' => $this->mailCookies,
            'Content-Type' => 'application/xml; charset=utf-8',
            'Accept-Encoding' => 'gzip',
            'User-Agent' => 'okhttp/4.12.0',
        ], ['timeout' => 30]);
        $this->mergeMailCookies(self::responseSetCookies($res['headers']));
        $response = self::parseMailLoginResponse($res['body']);
        if ($response['code'] === 'S_OK') {
            return;
        }
        switch ($response['code']) {
            case 'PML401010021':
            case 'PML401010022':
                throw new \RuntimeException('139 Mail requires picture verification before SMS can be sent: ' . $response['code']);
            case 'PML404010001':
                throw new \RuntimeException('139 Mail SMS verification code was requested too frequently');
            case 'PML401010002':
                throw new \RuntimeException('139 Mail rejected the SMS verification parameters');
            default:
                throw new \RuntimeException('send 139 Mail SMS verification code failed: code=' . $response['code'] . ' summary=' . $response['summary']);
        }
    }

    private function verifySmsCode(string $riskCode): string
    {
        if (self::smsSceneForRisk($riskCode) === null) {
            throw new \RuntimeException('139 Mail risk control does not support SMS verification: ' . $riskCode);
        }
        $loginName = $this->encryptMailLoginName($this->username);
        $pwdType = $riskCode === 'MW0016' ? self::mailXmlField('pwdType', '1') : '';
        $body = '<object>'
            . self::mailXmlField('clientId', '1003')
            . self::mailXmlField('version', '4')
            . self::mailXmlField('loginType', '0')
            . self::mailXmlField('authType', '2')
            . self::mailXmlField('loginName', $loginName)
            . self::mailXmlField('eMode', '1')
            . self::mailXmlField('loginPassword', sha1('fetion.com.cn:' . $this->smsCode))
            . self::mailXmlField('createAutoLoginSecretKey', '1')
            . self::mailXmlField('verifyCode', '')
            . self::mailXmlField('verifyAgentId', '')
            . self::mailXmlField('reqFrom', '3')
            . self::mailXmlField('needWCookie', '1')
            . $pwdType
            . '</object>';
        $url = 'https://mail.10086.cn/s?func=' . rawurlencode('/login/inlogin.action') . '&cguid=' . self::nowMs();
        $res = Http::request('POST', $url, $body, [
            'Cookie' => $this->mailCookies,
            'Content-Type' => 'application/xml; charset=utf-8',
            'Accept-Encoding' => 'gzip',
            'User-Agent' => 'okhttp/4.12.0',
        ], ['timeout' => 30]);
        $cookies = self::responseSetCookies($res['headers']);
        $this->mergeMailCookies($cookies);
        $response = self::parseMailLoginResponse($res['body']);
        if ($response['code'] !== 'S_OK') {
            throw new \RuntimeException('verify 139 Mail SMS code failed: code=' . $response['code'] . ' summary=' . $response['summary']);
        }
        $sid = '';
        if ($response['loginSuccessUrl'] !== '') {
            $q = parse_url($response['loginSuccessUrl'], PHP_URL_QUERY);
            $params = [];
            if (is_string($q)) {
                parse_str($q, $params);
            }
            $sid = (string) ($params['sid'] ?? '');
        }
        if ($sid === '') {
            foreach (self::parseCookieMap($this->mailCookies) as $name => $value) {
                if ($name === 'Os_SSo_Sid' || $name === 'sid') {
                    $sid = $value;
                    break;
                }
            }
        }
        if ($sid === '') {
            throw new \RuntimeException('139 Mail SMS verification succeeded but did not return sid');
        }
        $this->smsCode = '';
        return $sid;
    }

    private function step2GetSingleToken(string $sid): string
    {
        $cguid = (string) self::nowMs();
        $url = 'https://smsrebuild1.mail.10086.cn/setting/s?func=' . rawurlencode('umc:getArtifact')
            . '&sid=' . rawurlencode($sid) . '&cguid=' . $cguid;
        $rmkey = '';
        foreach (explode(';', $this->mailCookies) as $part) {
            $part = trim($part);
            if (str_starts_with($part, 'RMKEY=')) {
                $rmkey = $part;
                break;
            }
        }
        if ($rmkey === '') {
            throw new \RuntimeException('RMKEY not found in MailCookies');
        }
        $res = Http::request('POST', $url, null, [
            'Cookie' => $rmkey,
            'Content-Type' => 'text/xml; charset=utf-8',
            'Accept-Encoding' => 'gzip',
            'User-Agent' => 'okhttp/4.12.0',
        ], ['timeout' => 30]);
        $json = $res['json'];
        $artifact = '';
        if (is_array($json)) {
            $artifact = (string) ($json['var']['artifact'] ?? '');
        } elseif (is_string($json)) {
            $artifact = $json;
        }
        if ($artifact === '') {
            // Tolerant fallback for non-standard JSON content types.
            $decoded = json_decode($res['body'], true);
            if (is_array($decoded)) {
                $artifact = (string) ($decoded['var']['artifact'] ?? '');
            }
        }
        if ($artifact === '') {
            throw new \RuntimeException('failed to extract dycpwd from artifact exchange response');
        }
        return $artifact;
    }

    private function step3ThirdPartyLogin(string $dycpwd): string
    {
        $ssoBody = [
            'clientkey_decrypt' => 'l3TryM&Q+X7@dzwk)qP',
            'clienttype' => '886',
            'cpid' => '507',
            'dycpwd' => $dycpwd,
            'extInfo' => ['ifOpenAccount' => '0'],
            'loginMode' => '0',
            'msisdn' => $this->username,
            'pintype' => '13',
            'secinfo' => strtoupper(sha1('fetion.com.cn:' . $dycpwd)),
            'version' => '20250901',
        ];
        $headers = [
            'hcy-cool-flag' => '1',
            'x-huawei-channelSrc' => '10246600',
            'x-sdk-channelSrc' => '',
            'x-MM-Source' => '0',
            'x-UserAgent' => 'android|23116PN5BC|android15|1.2.6|||1440x3200|10246600',
            'x-DeviceInfo' => '4|127.0.0.1|5|1.2.6|Xiaomi|23116PN5BC||02-00-00-00-00-00|android 15|1440x3200|android|||',
            'Content-Type' => 'text/plain;charset=UTF-8',
            'Accept-Encoding' => 'gzip',
            'User-Agent' => 'okhttp/3.12.2',
        ];
        $layer1 = $this->encryptedRequest('https://user-njs.yun.139.com/user/thirdlogin', $ssoBody, $headers, self::KEY_HEX_1);
        $hexInner = (string) ($layer1['data'] ?? '');
        if ($hexInner === '') {
            throw new \RuntimeException('missing data field in first layer decryption result');
        }
        $key2 = (string) hex2bin(self::KEY_HEX_2);
        $hexBytes = hex2bin($hexInner);
        if ($hexBytes === false) {
            throw new \RuntimeException('failed to decode hex_inner');
        }
        $finalJson = self::aesEcbDecrypt($hexBytes, $key2);
        $final = json_decode($finalJson, true);
        if (!is_array($final)) {
            throw new \RuntimeException('failed to parse final decryption result');
        }
        $authToken = (string) ($final['authToken'] ?? '');
        if ($authToken === '') {
            throw new \RuntimeException('failed to extract authToken from final decryption result');
        }
        $account = (string) ($final['account'] ?? '');
        $userDomainId = (string) ($final['userDomainId'] ?? '');
        if ($account === '' || $userDomainId === '') {
            throw new \RuntimeException('failed to extract account or userDomainId from final decryption result');
        }
        $this->userDomainId = $userDomainId;
        return base64_encode('pc:' . $account . ':' . $authToken);
    }

    // ------------------------------------------------------------------
    // Signed cloud API requests
    // ------------------------------------------------------------------

    /**
     * @return array<string,string>
     */
    private function signHeaders(string $body, string $url): array
    {
        $randStr = Util::randomString(16);
        $ts = date('Y-m-d H:i:s');
        $sign = self::calSign($body, $ts, $randStr);
        $svcType = $this->isFamily() ? '2' : '1';
        $headers = [
            'Accept' => 'application/json, text/plain, */*',
            'CMS-DEVICE' => 'default',
            'Authorization' => 'Basic ' . $this->authorization,
            'mcloud-channel' => '1000101',
            'mcloud-client' => '10701',
            'mcloud-sign' => $ts . ',' . $randStr . ',' . $sign,
            'mcloud-version' => '7.14.0',
            'Origin' => 'https://yun.139.com',
            'Referer' => 'https://yun.139.com/w/',
            'x-DeviceInfo' => '||9|7.14.0|chrome|120.0.0.0|||windows 10||zh-CN|||',
            'x-huawei-channelSrc' => '10000034',
            'x-inner-ntwk' => '2',
            'x-m4c-caller' => 'PC',
            'x-m4c-src' => '10002',
            'x-SvcType' => $svcType,
            'Inner-Hcy-Router-Https' => '1',
            'Content-Type' => 'application/json',
        ];
        return $headers;
    }

    /**
     * Port of request(): checks BaseResp.success, with the CreateBatchOprTaskResp
     * exception where result.resultCode == "0" counts as success.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function requestApi(string $url, array $data): array
    {
        $body = self::canonicalJson($data);
        $headers = $this->signHeaders($body, $url);
        $res = Http::request('POST', $url, $body, $headers, ['timeout' => 60]);
        $json = $res['json'];
        if (!is_array($json)) {
            $json = json_decode($res['body'], true);
        }
        if (!is_array($json)) {
            throw new \RuntimeException('request failed: invalid response, status: ' . $res['status']);
        }
        $success = !empty($json['success']);
        if (!$success) {
            if (isset($json['result']['resultCode']) && (string) $json['result']['resultCode'] === '0') {
                return $json;
            }
            throw new \RuntimeException((string) ($json['message'] ?? 'request failed'));
        }
        return $json;
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    private function requestRoute(array $data): array
    {
        return $this->requestApi('https://user-njs.yun.139.com/user/route/qryRoutePolicy', $data);
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    private function postApi(string $pathname, array $data): array
    {
        return $this->requestApi('https://yun.139.com' . $pathname, $data);
    }

    private function yunClientInfo(): string
    {
        $clientType = $this->clientType === 'pc' ? '13' : '9';
        return '||' . $clientType . '|7.14.0|chrome|120.0.0.0|||windows 10||zh-CN|||dW5kZWZpbmVk||';
    }

    /**
     * Port of newRequest(): request via personal/group cloud host with newer headers.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    private function personalRequest(string $url, array $data): array
    {
        $body = self::canonicalJson($data);
        $randStr = Util::randomString(16);
        $ts = date('Y-m-d H:i:s');
        $sign = self::calSign($body, $ts, $randStr);
        $svcType = $this->isFamily() ? '2' : '1';
        $headers = [
            'Accept' => 'application/json, text/plain, */*',
            'Authorization' => 'Basic ' . $this->authorization,
            'Caller' => 'web',
            'Cms-Device' => 'default',
            'Mcloud-Channel' => '1000101',
            'Mcloud-Client' => '10701',
            'Mcloud-Route' => '001',
            'Mcloud-Sign' => $ts . ',' . $randStr . ',' . $sign,
            'Mcloud-Sign-Type' => '',
            'Mcloud-Version' => '7.14.0',
            'x-DeviceInfo' => '||9|7.14.0|chrome|120.0.0.0|||windows 10||zh-CN|||',
            'x-huawei-channelSrc' => '10000034',
            'x-inner-ntwk' => '2',
            'x-m4c-caller' => 'PC',
            'x-m4c-src' => '10002',
            'x-SvcType' => $svcType,
            'X-Yun-Api-Version' => 'v1',
            'X-Yun-App-Channel' => '10000034',
            'X-Yun-Channel-Source' => '10000034',
            'X-Yun-Client-Info' => $this->yunClientInfo(),
            'X-Yun-Module-Type' => '100',
            'X-Yun-Svc-Type' => '1',
            'Content-Type' => 'application/json',
        ];
        unset($headers['Mcloud-Sign-Type']);
        $res = Http::request('POST', $url, $body, $headers, ['timeout' => 120]);
        $json = $res['json'];
        if (!is_array($json)) {
            $json = json_decode($res['body'], true);
        }
        if (!is_array($json)) {
            throw new \RuntimeException('personal request failed: invalid response');
        }
        if (empty($json['success'])) {
            throw new \RuntimeException((string) ($json['message'] ?? 'personal request failed'));
        }
        return $json;
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    private function personalPost(string $pathname, array $data): array
    {
        return $this->personalRequest($this->personalCloudHost . $pathname, $data);
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    private function newPost(string $pathname, array $data): array
    {
        if ($this->isFamily() || $this->isGroup()) {
            $url = $this->groupCloudHost . $pathname;
        } else {
            $url = $this->personalCloudHost . $pathname;
        }
        return $this->personalRequest($url, $data);
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    private function isboPost(string $pathname, array $data): array
    {
        return $this->requestApi('https://group.yun.139.com/hcy/mutual/adapter' . $pathname, $data);
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    private function andAlbumRequest(string $pathname, array $data): array
    {
        $url = $this->familyCloudHost . '/andAlbum/openApi' . $pathname;
        $headers = [
            'authorization' => 'Basic ' . $this->authorization,
            'x-svctype' => '2',
            'hcy-cool-flag' => '1',
            'api-version' => 'v2',
            'x-huawei-channelsrc' => '10246600',
            'x-sdk-channelsrc' => '',
            'x-mm-source' => '0',
            'x-deviceinfo' => '1|127.0.0.1|1|12.3.2|Xiaomi|23116PN5BC||02-00-00-00-00-00|android 15|1440x3200|android|zh||||032|0|',
            'content-type' => 'application/json; charset=utf-8',
            'user-agent' => 'okhttp/4.11.0',
            'accept-encoding' => 'gzip',
        ];
        return $this->encryptedRequest($url, $data, $headers, self::KEY_HEX_1);
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    private function shareRequest(string $pathname, array $data): array
    {
        $url = 'https://share-kd-njs.yun.139.com/yun-share' . $pathname;
        $auth = $this->authorization;
        if ($auth !== '' && !str_starts_with(strtolower($auth), 'basic ')) {
            $auth = 'Basic ' . $auth;
        }
        $headers = [
            'User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0',
            'Accept' => 'application/json, text/plain, */*',
            'Content-Type' => 'application/json;charset=UTF-8',
            'X-Deviceinfo' => '||9|12.27.0|firefox|140.0|||linux unknown|1920X526|zh-CN|||',
            'hcy-cool-flag' => '1',
            'CMS-DEVICE' => 'default',
            'x-m4c-caller' => 'PC',
            'X-Yun-Api-Version' => 'v1',
            'Origin' => 'https://yun.139.com',
            'Referer' => 'https://yun.139.com/',
        ];
        if ($auth !== '') {
            $headers['Authorization'] = $auth;
        }
        $keyHex = bin2hex(self::SHARE_AES_KEY);
        return $this->encryptedRequest($url, $data, $headers, $keyHex);
    }

    /** @param array<string,mixed> $data */
    private function newJson(array $data): array
    {
        $common = [
            'catalogType' => 3,
            'cloudID' => $this->cloudId,
            'cloudType' => 1,
            'commonAccountInfo' => [
                'account' => $this->account,
                'accountType' => 1,
            ],
        ];
        return array_merge($data, $common);
    }

    private static function parseCnTime(string $t): int
    {
        $t = trim($t);
        if ($t === '') {
            return 0;
        }
        $dt = \DateTimeImmutable::createFromFormat('YmdHis', $t, new \DateTimeZone('Asia/Shanghai'));
        if ($dt === false) {
            return 0;
        }
        return $dt->getTimestamp();
    }

    private static function parseIsoTime(string $t): int
    {
        $t = trim($t);
        if ($t === '') {
            return 0;
        }
        try {
            $dt = new \DateTimeImmutable($t, new \DateTimeZone('Asia/Shanghai'));
            return $dt->getTimestamp();
        } catch (\Throwable) {
            return 0;
        }
    }

    // ------------------------------------------------------------------
    // Data fetching per storage type
    // ------------------------------------------------------------------

    /** @return array<int,array<string,mixed>> */
    private function personalGetFiles(string $fileId): array
    {
        $files = [];
        $nextCursor = '';
        for ($guard = 0; $guard < 100000; $guard++) {
            $data = [
                'imageThumbnailStyleList' => ['Small', 'Large'],
                'orderBy' => 'updated_at',
                'orderDirection' => 'DESC',
                'pageInfo' => [
                    'pageCursor' => $nextCursor,
                    'pageSize' => 100,
                ],
                'parentFileId' => $fileId,
            ];
            $resp = $this->personalPost('/file/list', $data);
            $rd = is_array($resp['data'] ?? null) ? $resp['data'] : [];
            $nextCursor = (string) ($rd['nextPageCursor'] ?? '');
            $items = is_array($rd['items'] ?? null) ? $rd['items'] : [];
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $isFolder = ((string) ($item['type'] ?? '')) === 'folder';
                $id = (string) ($item['fileId'] ?? '');
                $name = (string) ($item['name'] ?? '');
                $modified = self::parseIsoTime((string) ($item['updatedAt'] ?? ''));
                $created = self::parseIsoTime((string) ($item['createdAt'] ?? ''));
                $thumb = '';
                $size = 0;
                if ($isFolder) {
                    $size = 0;
                } else {
                    $size = (int) ($item['size'] ?? 0);
                    $thumbs = is_array($item['thumbnailUrls'] ?? null) ? $item['thumbnailUrls'] : [];
                    $thumb = '';
                    if ($this->useLargeThumbnail) {
                        foreach ($thumbs as $th) {
                            if (is_array($th) && str_contains((string) ($th['style'] ?? ''), 'Large')) {
                                $thumb = (string) ($th['url'] ?? '');
                                break;
                            }
                        }
                    }
                    if ($thumb === '' && $thumbs !== []) {
                        $last = $thumbs[count($thumbs) - 1];
                        if (is_array($last)) {
                            $thumb = (string) ($last['url'] ?? '');
                        }
                    }
                }
                $files[] = [
                    'id' => $id,
                    'name' => $name,
                    'isDir' => $isFolder,
                    'size' => $size,
                    'modified' => $modified,
                    'created' => $created,
                    'thumb' => $thumb,
                    'hash' => [],
                    'apiPath' => '',
                ];
            }
            if ($nextCursor === '') {
                break;
            }
        }
        return $files;
    }

    /** @return array<int,array<string,mixed>> */
    private function getFilesOld(string $catalogId): array
    {
        $start = 0;
        $limit = 100;
        $files = [];
        for ($guard = 0; $guard < 100000; $guard++) {
            $data = [
                'catalogID' => $catalogId,
                'sortDirection' => 1,
                'startNumber' => $start + 1,
                'endNumber' => $start + $limit,
                'filterType' => 0,
                'catalogSortType' => 0,
                'contentSortType' => 0,
                'commonAccountInfo' => [
                    'account' => $this->account,
                    'accountType' => 1,
                ],
            ];
            $resp = $this->postApi('/orchestration/personalCloud/catalog/v1.0/getDisk', $data);
            $gdr = $resp['data']['getDiskResult'] ?? [];
            if (!is_array($gdr)) {
                $gdr = [];
            }
            foreach ((array) ($gdr['catalogList'] ?? []) as $cat) {
                if (!is_array($cat)) {
                    continue;
                }
                $files[] = [
                    'id' => (string) ($cat['catalogID'] ?? ''),
                    'name' => (string) ($cat['catalogName'] ?? ''),
                    'isDir' => true,
                    'size' => 0,
                    'modified' => self::parseCnTime((string) ($cat['updateTime'] ?? '')),
                    'created' => self::parseCnTime((string) ($cat['createTime'] ?? '')),
                    'thumb' => '',
                    'hash' => [],
                    'apiPath' => '',
                ];
            }
            foreach ((array) ($gdr['contentList'] ?? []) as $content) {
                if (!is_array($content)) {
                    continue;
                }
                $hash = [];
                $digest = (string) ($content['digest'] ?? '');
                if ($digest !== '') {
                    $hash['md5'] = $digest;
                }
                $files[] = [
                    'id' => (string) ($content['contentID'] ?? ''),
                    'name' => (string) ($content['contentName'] ?? ''),
                    'isDir' => false,
                    'size' => (int) ($content['contentSize'] ?? 0),
                    'modified' => self::parseCnTime((string) ($content['updateTime'] ?? '')),
                    'created' => 0,
                    'thumb' => (string) ($content['thumbnailURL'] ?? ''),
                    'hash' => $hash,
                    'apiPath' => '',
                ];
            }
            $nodeCount = (int) ($gdr['nodeCount'] ?? 0);
            if ($start + $limit >= $nodeCount) {
                break;
            }
            $start += $limit;
        }
        return $files;
    }

    /** @return array<int,array<string,mixed>> */
    private function familyGetFiles(string $catalogId): array
    {
        $pageNum = 1;
        $files = [];
        for ($guard = 0; $guard < 100000; $guard++) {
            $data = $this->newJson([
                'catalogID' => $catalogId,
                'contentSortType' => 0,
                'pageInfo' => [
                    'pageNum' => $pageNum,
                    'pageSize' => 100,
                ],
                'sortDirection' => 1,
            ]);
            if ($catalogId === $this->providerRoot) {
                $data['catalogID'] = '';
            }
            $resp = $this->postApi('/orchestration/familyCloud-rebuild/content/v1.2/queryContentList', $data);
            $rd = is_array($resp['data'] ?? null) ? $resp['data'] : [];
            $path = (string) ($rd['path'] ?? '');
            $catalogs = is_array($rd['cloudCatalogList'] ?? null) ? $rd['cloudCatalogList'] : [];
            $contents = is_array($rd['cloudContentList'] ?? null) ? $rd['cloudContentList'] : [];
            foreach ($catalogs as $cat) {
                if (!is_array($cat)) {
                    continue;
                }
                $files[] = [
                    'id' => (string) ($cat['catalogID'] ?? ''),
                    'name' => (string) ($cat['catalogName'] ?? ''),
                    'isDir' => true,
                    'size' => 0,
                    'modified' => self::parseCnTime((string) ($cat['lastUpdateTime'] ?? '')),
                    'created' => self::parseCnTime((string) ($cat['createTime'] ?? '')),
                    'thumb' => '',
                    'hash' => [],
                    'apiPath' => $path,
                ];
            }
            foreach ($contents as $content) {
                if (!is_array($content)) {
                    continue;
                }
                $files[] = [
                    'id' => (string) ($content['contentID'] ?? ''),
                    'name' => (string) ($content['contentName'] ?? ''),
                    'isDir' => false,
                    'size' => (int) ($content['contentSize'] ?? 0),
                    'modified' => self::parseCnTime((string) ($content['lastUpdateTime'] ?? '')),
                    'created' => self::parseCnTime((string) ($content['createTime'] ?? '')),
                    'thumb' => (string) ($content['thumbnailURL'] ?? ''),
                    'hash' => [],
                    'apiPath' => $path,
                ];
            }
            $total = (int) ($rd['totalCount'] ?? 0);
            if ($total === 0) {
                break;
            }
            if ($catalogs === [] && $contents === []) {
                break;
            }
            $pageNum++;
        }
        return $files;
    }

    /** @return array<int,array<string,mixed>> */
    private function groupGetFiles(string $catalogId): array
    {
        $pageNum = 1;
        $files = [];
        for ($guard = 0; $guard < 100000; $guard++) {
            $data = $this->newJson([
                'groupID' => $this->cloudId,
                'catalogID' => Path::base($catalogId),
                'contentSortType' => 0,
                'sortDirection' => 1,
                'startNumber' => $pageNum,
                'endNumber' => $pageNum + 99,
                'path' => Path::join($this->rootFolderId, $catalogId),
            ]);
            $resp = $this->postApi('/orchestration/group-rebuild/content/v1.0/queryGroupContentList', $data);
            $rd = is_array($resp['data'] ?? null) ? $resp['data'] : [];
            $gcr = is_array($rd['getGroupContentResult'] ?? null) ? $rd['getGroupContentResult'] : [];
            $parentCatalogId = (string) ($gcr['parentCatalogID'] ?? '');
            foreach ((array) ($gcr['catalogList'] ?? []) as $cat) {
                if (!is_array($cat)) {
                    continue;
                }
                $files[] = [
                    'id' => (string) ($cat['catalogID'] ?? ''),
                    'name' => (string) ($cat['catalogName'] ?? ''),
                    'isDir' => true,
                    'size' => 0,
                    'modified' => self::parseCnTime((string) ($cat['updateTime'] ?? '')),
                    'created' => self::parseCnTime((string) ($cat['createTime'] ?? '')),
                    'thumb' => '',
                    'hash' => [],
                    'apiPath' => (string) ($cat['path'] ?? ''),
                ];
            }
            foreach ((array) ($gcr['contentList'] ?? []) as $content) {
                if (!is_array($content)) {
                    continue;
                }
                $files[] = [
                    'id' => (string) ($content['contentID'] ?? ''),
                    'name' => (string) ($content['contentName'] ?? ''),
                    'isDir' => false,
                    'size' => (int) ($content['contentSize'] ?? 0),
                    'modified' => self::parseCnTime((string) ($content['updateTime'] ?? '')),
                    'created' => self::parseCnTime((string) ($content['createTime'] ?? '')),
                    'thumb' => (string) ($content['thumbnailURL'] ?? ''),
                    'hash' => [],
                    'apiPath' => $parentCatalogId,
                ];
            }
            $nodeCount = (int) ($gcr['nodeCount'] ?? 0);
            if (($pageNum + 99) > $nodeCount) {
                break;
            }
            $pageNum += 100;
            if (((array) ($gcr['catalogList'] ?? [])) === [] && ((array) ($gcr['contentList'] ?? [])) === []) {
                break;
            }
        }
        return $files;
    }

    /** @return array<string,mixed> */
    private function rootMeta(): array
    {
        return [
            'id' => $this->rootFolderId,
            'name' => 'root',
            'isDir' => true,
            'size' => 0,
            'modified' => (int) ($this->storage['modified_ts'] ?? 0),
            'created' => 0,
            'thumb' => '',
            'hash' => [],
            'apiPath' => '',
        ];
    }

    /** @return array<int,array<string,mixed>> */
    private function rawListForMeta(array $meta): array
    {
        $cacheKey = $this->type . '|' . $meta['id'] . '|' . $meta['apiPath'];
        if (isset($this->dirCache[$cacheKey])) {
            return $this->dirCache[$cacheKey];
        }
        $children = match ($this->type) {
            self::META_PERSONAL_NEW => $this->personalGetFiles((string) $meta['id']),
            self::META_PERSONAL => $this->getFilesOld((string) $meta['id']),
            self::META_FAMILY => $this->familyGetFiles((string) $meta['id']),
            self::META_GROUP => $this->groupGetFiles((string) $meta['id']),
            default => [],
        };
        $this->dirCache[$cacheKey] = $children;
        return $children;
    }

    /** @return array<string,mixed> */
    private function resolveMeta(string $path): array
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return $this->rootMeta();
        }
        if (isset($this->metaCache[$path])) {
            return $this->metaCache[$path];
        }
        $segments = explode('/', trim($path, '/'));
        $parent = $this->rootMeta();
        $cur = '';
        foreach ($segments as $seg) {
            $cur .= '/' . $seg;
            if (isset($this->metaCache[$cur])) {
                $parent = $this->metaCache[$cur];
                continue;
            }
            $matched = null;
            foreach ($this->rawListForMeta($parent) as $child) {
                if ((string) $child['name'] === $seg) {
                    $matched = $child;
                    break;
                }
            }
            if ($matched === null) {
                throw new \RuntimeException('object not found');
            }
            $this->metaCache[$cur] = $matched;
            $parent = $matched;
        }
        return $parent;
    }

    /** @param array<string,mixed> $meta */
    private function metaToObj(array $meta, string $path): Obj
    {
        if (!empty($meta['isDir'])) {
            $obj = Obj::dir((string) $meta['name'], (int) $meta['modified'], (int) $meta['created']);
        } else {
            $obj = Obj::file((string) $meta['name'], (int) $meta['size'], (int) $meta['modified'], (int) $meta['created']);
        }
        $obj->id = (string) $meta['id'];
        $obj->thumb = (string) ($meta['thumb'] ?? '');
        $obj->hashInfo = is_array($meta['hash'] ?? null) ? $meta['hash'] : [];
        $obj->path = $path;
        $obj->provider = '139Yun';
        return $obj;
    }

    private function clearCaches(): void
    {
        $this->metaCache = [];
        $this->dirCache = [];
    }

    // ------------------------------------------------------------------
    // Read API
    // ------------------------------------------------------------------

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        if ($this->isShare()) {
            $meta = $this->shareGetObjMeta($dir);
            $items = $this->shareListMeta($meta);
            $out = [];
            foreach ($items as $item) {
                $childPath = Path::join($dir, (string) $item['name']);
                $this->metaCache[$childPath] = $item;
                $out[] = $this->metaToObj($item, $childPath);
            }
            return $out;
        }
        $meta = $this->resolveMeta($dir);
        $children = $this->rawListForMeta($meta);
        $out = [];
        foreach ($children as $child) {
            $name = (string) $child['name'];
            if ($name === '') {
                continue;
            }
            $childPath = Path::join($dir, $name);
            $this->metaCache[$childPath] = $child;
            $out[] = $this->metaToObj($child, $childPath);
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($this->isShare()) {
            $meta = $this->shareGetObjMeta($path);
            return $this->metaToObj($meta, $path);
        }
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = $this->rootFolderId;
            $obj->provider = '139Yun';
            return $obj;
        }
        $meta = $this->resolveMeta($path);
        return $this->metaToObj($meta, $path);
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        if ($file->isDir) {
            throw new \RuntimeException('not file');
        }
        $url = '';
        $type = (string) ($args['type'] ?? '');
        if ($this->isShare()) {
            $meta = $this->shareGetObjMeta($path);
            $fileId = (string) $meta['id'];
            $refs = self::decodeShareRefs($fileId);
            if ($refs !== null && $refs !== []) {
                $url = $this->shareGetLinkWithRef($refs[0], (string) ($refs[0]['NodeID'] ?? ''), $type);
            } else {
                $fallback = ['LinkID' => $this->linkId, 'Password' => '', 'NodeID' => 'root'];
                $entries = $this->shareEntries();
                if ($entries !== []) {
                    $fallback['LinkID'] = $entries[0]['linkID'];
                    $fallback['Password'] = $entries[0]['password'];
                }
                $url = $this->shareGetLinkWithRef($fallback, $fileId, $type);
            }
            return ['kind' => 'redirect', 'url' => $url];
        }
        $meta = $this->resolveMeta($path);
        $id = (string) $meta['id'];
        switch ($this->type) {
            case self::META_PERSONAL_NEW:
                $url = $this->personalGetLink($id);
                break;
            case self::META_PERSONAL:
                $url = $this->personalOldGetLink($id);
                break;
            case self::META_FAMILY:
                $url = $this->familyGetLink($id, (string) $meta['apiPath']);
                break;
            case self::META_GROUP:
                $url = $this->groupGetLink($id, (string) $meta['apiPath']);
                break;
            default:
                throw new \RuntimeException('not implement');
        }
        return ['kind' => 'redirect', 'url' => $url];
    }

    private function personalGetLink(string $fileId): string
    {
        $resp = $this->personalPost('/file/getDownloadUrl', ['fileId' => $fileId]);
        $data = is_array($resp['data'] ?? null) ? $resp['data'] : [];
        $cdnUrl = (string) ($data['cdnUrl'] ?? '');
        if ($cdnUrl !== '') {
            $switch = $data['cdnSwitch'] ?? false;
            if ($switch === true || $switch === 1 || $switch === '1' || $switch === 'true') {
                return $cdnUrl;
            }
        }
        return (string) ($data['url'] ?? '');
    }

    private function personalOldGetLink(string $contentId): string
    {
        $resp = $this->postApi('/orchestration/personalCloud/uploadAndDownload/v1.0/downloadRequest', [
            'appName' => '',
            'contentID' => $contentId,
            'commonAccountInfo' => [
                'account' => $this->account,
                'accountType' => 1,
            ],
        ]);
        return (string) ($resp['data']['downloadURL'] ?? '');
    }

    private function familyGetLink(string $contentId, string $path): string
    {
        $resp = $this->postApi('/orchestration/familyCloud-rebuild/content/v1.0/getFileDownLoadURL', $this->newJson([
            'contentID' => $contentId,
            'path' => $path,
        ]));
        return (string) ($resp['data']['downloadURL'] ?? '');
    }

    private function groupGetLink(string $contentId, string $path): string
    {
        $resp = $this->postApi('/orchestration/group-rebuild/groupManage/v1.0/getGroupFileDownLoadURL', $this->newJson([
            'contentID' => $contentId,
            'groupID' => $this->cloudId,
            'path' => $path,
        ]));
        return (string) ($resp['data']['downloadURL'] ?? '');
    }

    // ------------------------------------------------------------------
    // Share API
    // ------------------------------------------------------------------

    private static function encodeShareRef(string $linkId, string $password, string $nodeId): string
    {
        return rawurlencode($linkId) . '|' . rawurlencode($password) . '|' . rawurlencode($nodeId);
    }

    /** @return array{LinkID:string,Password:string,NodeID:string}|null */
    private static function decodeShareRef(string $id): ?array
    {
        $parts = explode('|', $id, 3);
        if (count($parts) !== 3) {
            return null;
        }
        $linkId = rawurldecode($parts[0]);
        $password = rawurldecode($parts[1]);
        $nodeId = rawurldecode($parts[2]);
        if ($linkId === '') {
            return null;
        }
        return ['LinkID' => $linkId, 'Password' => $password, 'NodeID' => $nodeId];
    }

    /** @param array<int,array<string,string>> $refs */
    private static function encodeShareRefs(array $refs): string
    {
        if (count($refs) === 1) {
            $ref = $refs[0];
            return self::encodeShareRef((string) $ref['LinkID'], (string) $ref['Password'], (string) $ref['NodeID']);
        }
        $payload = [];
        foreach ($refs as $ref) {
            $payload[] = [
                'LinkID' => (string) $ref['LinkID'],
                'Password' => (string) $ref['Password'],
                'NodeID' => (string) $ref['NodeID'],
            ];
        }
        $json = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return 'shares:' . rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /** @return array<int,array<string,string>>|null */
    private static function decodeShareRefs(string $id): ?array
    {
        if (!str_starts_with($id, 'shares:')) {
            $ref = self::decodeShareRef($id);
            return $ref === null ? null : [$ref];
        }
        $b64 = substr($id, 7);
        $b64 = strtr($b64, '-_', '+/');
        $pad = strlen($b64) % 4;
        if ($pad > 0) {
            $b64 .= str_repeat('=', 4 - $pad);
        }
        $raw = base64_decode($b64, true);
        if ($raw === false) {
            return null;
        }
        $list = json_decode($raw, true);
        if (!is_array($list) || $list === []) {
            return null;
        }
        $refs = [];
        foreach ($list as $item) {
            if (!is_array($item)) {
                continue;
            }
            $refs[] = [
                'LinkID' => (string) ($item['LinkID'] ?? ''),
                'Password' => (string) ($item['Password'] ?? ''),
                'NodeID' => (string) ($item['NodeID'] ?? ''),
            ];
        }
        return $refs === [] ? null : $refs;
    }

    /** @return array<int,array<string,string>> */
    private function shareRootEntries(): array
    {
        $refs = [];
        foreach ($this->shareEntries() as $entry) {
            $refs[] = ['LinkID' => $entry['linkID'], 'Password' => $entry['password'], 'NodeID' => 'root'];
        }
        return $refs;
    }

    /** @return array<int,array<string,mixed>> */
    private function shareGetFilesWithRef(array $ref, string $pCaId): array
    {
        $nodeId = (string) ($ref['NodeID'] ?? '');
        if ($nodeId === '') {
            $nodeId = 'root';
        }
        if ($pCaId === '') {
            $pCaId = $nodeId;
        }
        $data = [
            'getOutLinkInfoReq' => [
                'account' => $this->account,
                'linkID' => (string) ($ref['LinkID'] ?? ''),
                'passwd' => (string) ($ref['Password'] ?? ''),
                'pCaID' => $pCaId,
            ],
        ];
        $resp = $this->shareRequest('/richlifeApp/devapp/IOutLink/getOutLinkInfoV6', $data);
        $rd = is_array($resp['data'] ?? null) ? $resp['data'] : [];
        $files = [];
        foreach ((array) ($rd['caLst'] ?? []) as $catalog) {
            if (!is_array($catalog)) {
                continue;
            }
            $files[] = [
                'id' => self::encodeShareRef(
                    (string) ($ref['LinkID'] ?? ''),
                    (string) ($ref['Password'] ?? ''),
                    (string) ($catalog['caId'] ?? '')
                ),
                'name' => (string) ($catalog['caName'] ?? ''),
                'isDir' => true,
                'size' => 0,
                'modified' => self::parseCnTime((string) ($catalog['udTime'] ?? '')),
                'created' => 0,
                'thumb' => '',
                'hash' => [],
                'apiPath' => '',
            ];
        }
        foreach ((array) ($rd['coLst'] ?? []) as $content) {
            if (!is_array($content)) {
                continue;
            }
            $files[] = [
                'id' => self::encodeShareRef(
                    (string) ($ref['LinkID'] ?? ''),
                    (string) ($ref['Password'] ?? ''),
                    (string) ($content['coId'] ?? '')
                ),
                'name' => (string) ($content['coName'] ?? ''),
                'isDir' => false,
                'size' => (int) ($content['coSize'] ?? 0),
                'modified' => self::parseCnTime((string) ($content['udTime'] ?? '')),
                'created' => 0,
                'thumb' => '',
                'hash' => [],
                'apiPath' => '',
            ];
        }
        return $files;
    }

    /**
     * @param array<int,array<string,string>> $refs
     * @return array<int,array<string,mixed>>
     */
    private function shareGetMergedFiles(array $refs): array
    {
        $files = [];
        $indices = [];
        $firstErr = null;
        foreach ($refs as $ref) {
            try {
                $items = $this->shareGetFilesWithRef($ref, (string) ($ref['NodeID'] ?? ''));
            } catch (\Throwable $e) {
                if ($firstErr === null) {
                    $firstErr = $e;
                }
                continue;
            }
            foreach ($items as $item) {
                $name = (string) $item['name'];
                if (!isset($indices[$name])) {
                    $indices[$name] = count($files);
                    $files[] = $item;
                    continue;
                }
                $idx = $indices[$name];
                if (empty($files[$idx]['isDir']) || empty($item['isDir'])) {
                    continue;
                }
                $existingRefs = self::decodeShareRefs((string) $files[$idx]['id']);
                $itemRefs = self::decodeShareRefs((string) $item['id']);
                if ($existingRefs === null || $itemRefs === null) {
                    continue;
                }
                $mergedRefs = array_merge($existingRefs, $itemRefs);
                $files[$idx] = [
                    'id' => self::encodeShareRefs($mergedRefs),
                    'name' => (string) $item['name'],
                    'isDir' => true,
                    'size' => 0,
                    'modified' => (int) $item['modified'],
                    'created' => 0,
                    'thumb' => '',
                    'hash' => [],
                    'apiPath' => '',
                ];
            }
        }
        if ($files === [] && $firstErr !== null) {
            throw $firstErr;
        }
        return $files;
    }

    /** @return array<string,mixed> */
    private function shareGetObjMeta(string $reqPath): array
    {
        $reqPath = Path::fixAndClean('/' . ltrim($reqPath, '/'));
        if ($reqPath === '/') {
            return [
                'id' => 'root',
                'name' => 'root',
                'isDir' => true,
                'size' => 0,
                'modified' => 0,
                'created' => 0,
                'thumb' => '',
                'hash' => [],
                'apiPath' => '/',
            ];
        }
        $parts = explode('/', trim($reqPath, '/'));
        $currentRefs = $this->shareRootEntries();
        $currentPath = '';
        $currentObj = null;
        $lastIdx = count($parts) - 1;
        foreach ($parts as $idx => $part) {
            $items = $this->shareGetMergedFiles($currentRefs);
            $matched = false;
            foreach ($items as $item) {
                if ((string) $item['name'] !== $part) {
                    continue;
                }
                $matched = true;
                $currentObj = $item;
                $currentPath = ($currentPath === '' ? '' : $currentPath . '/') . (string) $item['name'];
                if (!empty($item['isDir'])) {
                    $itemRefs = self::decodeShareRefs((string) $item['id']);
                    if ($itemRefs === null) {
                        throw new \RuntimeException('object not found');
                    }
                    $currentRefs = $itemRefs;
                    break;
                }
                if ($idx !== $lastIdx) {
                    throw new \RuntimeException('object not found');
                }
            }
            if (!$matched) {
                throw new \RuntimeException('object not found');
            }
        }
        if ($currentObj === null) {
            throw new \RuntimeException('object not found');
        }
        return $currentObj;
    }

    /** @return array<int,array<string,mixed>> */
    private function shareListMeta(array $dirMeta): array
    {
        $dirId = (string) $dirMeta['id'];
        if ($dirId === 'root') {
            return $this->shareGetMergedFiles($this->shareRootEntries());
        }
        $refs = self::decodeShareRefs($dirId);
        if ($refs !== null) {
            return $this->shareGetMergedFiles($refs);
        }
        return $this->shareGetFilesWithRef(['LinkID' => $this->linkId, 'Password' => '', 'NodeID' => $dirId], $dirId);
    }

    private function shareGetLinkWithRef(array $ref, string $coId, string $linkType): string
    {
        $data = [
            'getContentInfoFromOutLinkReq' => [
                'contentId' => $coId,
                'linkID' => (string) ($ref['LinkID'] ?? ''),
                'passwd' => (string) ($ref['Password'] ?? ''),
                'account' => $this->account,
            ],
        ];
        $resp = $this->shareRequest('/richlifeApp/devapp/IOutLink/getContentInfoFromOutLink', $data);
        $info = is_array($resp['data']['contentInfo'] ?? null) ? $resp['data']['contentInfo'] : [];
        $presentUrl = (string) ($info['presentURL'] ?? '');
        if (in_array($linkType, ['video_preview', 'preview', 'thumb'], true)) {
            if ($presentUrl === '') {
                throw new \RuntimeException('failed to get preview link');
            }
            return $presentUrl;
        }
        if ($this->account === '') {
            if ($presentUrl !== '') {
                return $presentUrl;
            }
            throw new \RuntimeException('139 share download requires account authentication');
        }
        $downloadReq = [
            'dlFromOutLinkReqV3' => [
                'account' => $this->account,
                'linkID' => (string) ($ref['LinkID'] ?? ''),
                'passwd' => (string) ($ref['Password'] ?? ''),
                'coIDLst' => [
                    'item' => [$coId],
                ],
            ],
        ];
        $downloadResp = $this->shareRequest('/richlifeApp/devapp/IOutLink/dlFromOutLinkV3', $downloadReq);
        $dd = is_array($downloadResp['data'] ?? null) ? $downloadResp['data'] : [];
        $cdn = (string) ($dd['extInfo']['cdnDownloadUrl'] ?? '');
        if ($cdn !== '') {
            return $cdn;
        }
        $redr = (string) ($dd['redrUrl'] ?? '');
        if ($redr !== '') {
            return $redr;
        }
        $url = (string) ($dd['downloadURL'] ?? '');
        if ($url !== '') {
            return $url;
        }
        throw new \RuntimeException('failed to get link');
    }

    // ------------------------------------------------------------------
    // Path helpers for write operations
    // ------------------------------------------------------------------

    /** @param array<string,mixed> $meta */
    private function dirPath(array $meta): string
    {
        $p = (string) ($meta['apiPath'] ?? '');
        $id = (string) ($meta['id'] ?? '');
        if ($p === '') {
            if ($this->isFamily()) {
                return 'root:/' . $id;
            }
            return $id;
        }
        return Path::join($p, $id);
    }

    // ------------------------------------------------------------------
    // Write operations
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        if ($this->isShare()) {
            throw new \RuntimeException('not implement');
        }
        $parent = $this->resolveMeta($parentDir);
        $parentId = (string) $parent['id'];
        $common = [
            'account' => $this->account,
            'accountType' => 1,
        ];
        switch ($this->type) {
            case self::META_PERSONAL_NEW:
                $this->personalPost('/file/create', [
                    'parentFileId' => $parentId,
                    'name' => $name,
                    'description' => '',
                    'type' => 'folder',
                    'fileRenameMode' => 'force_rename',
                ]);
                break;
            case self::META_PERSONAL:
                $this->postApi('/orchestration/personalCloud/catalog/v1.0/createCatalogExt', [
                    'createCatalogExtReq' => [
                        'parentCatalogID' => $parentId,
                        'newCatalogName' => $name,
                        'commonAccountInfo' => $common,
                    ],
                ]);
                break;
            case self::META_FAMILY:
                $this->postApi('/orchestration/familyCloud-rebuild/cloudCatalog/v1.0/createCloudDoc', [
                    'cloudID' => $this->cloudId,
                    'commonAccountInfo' => $common,
                    'docLibName' => $name,
                    'path' => $this->dirPath($parent),
                ]);
                break;
            case self::META_GROUP:
                $this->postApi('/orchestration/group-rebuild/catalog/v1.0/createGroupCatalog', [
                    'catalogName' => $name,
                    'commonAccountInfo' => $common,
                    'groupID' => $this->cloudId,
                    'parentFileId' => $parentId,
                    'path' => $this->dirPath($parent),
                ]);
                break;
            default:
                throw new \RuntimeException('not implement');
        }
        $this->clearCaches();
    }

    private function renameMeta(array $meta, string $newName): void
    {
        if ($this->isShare()) {
            throw new \RuntimeException('not implement');
        }
        $id = (string) $meta['id'];
        $isDir = !empty($meta['isDir']);
        $apiPath = (string) ($meta['apiPath'] ?? '');
        $common = ['account' => $this->account, 'accountType' => 1];
        switch ($this->type) {
            case self::META_PERSONAL_NEW:
                $this->personalPost('/file/update', [
                    'fileId' => $id,
                    'name' => $newName,
                    'description' => '',
                ]);
                break;
            case self::META_PERSONAL:
                if ($isDir) {
                    $this->postApi('/orchestration/personalCloud/catalog/v1.0/updateCatalogInfo', [
                        'catalogID' => $id,
                        'catalogName' => $newName,
                        'commonAccountInfo' => $common,
                    ]);
                } else {
                    $this->postApi('/orchestration/personalCloud/content/v1.0/updateContentInfo', [
                        'contentID' => $id,
                        'contentName' => $newName,
                        'commonAccountInfo' => $common,
                    ]);
                }
                break;
            case self::META_GROUP:
                if ($isDir) {
                    $this->postApi('/orchestration/group-rebuild/catalog/v1.0/modifyGroupCatalog', [
                        'groupID' => $this->cloudId,
                        'modifyCatalogID' => $id,
                        'modifyCatalogName' => $newName,
                        'path' => $apiPath,
                        'commonAccountInfo' => $common,
                    ]);
                } else {
                    $this->postApi('/orchestration/group-rebuild/content/v1.0/modifyGroupContent', [
                        'groupID' => $this->cloudId,
                        'contentID' => $id,
                        'contentName' => $newName,
                        'path' => $apiPath,
                        'commonAccountInfo' => $common,
                    ]);
                }
                break;
            case self::META_FAMILY:
                if ($isDir) {
                    $resp = $this->andAlbumRequest('/modifyCloudDocV2', [
                        'catalogType' => 3,
                        'cloudID' => $this->cloudId,
                        'commonAccountInfo' => ['account' => $this->account, 'accountType' => '1'],
                        'docLibName' => $newName,
                        'docLibraryID' => $id,
                        'path' => $this->dirPath($meta),
                    ]);
                    if ((string) ($resp['result']['resultCode'] ?? '') !== '0') {
                        throw new \RuntimeException('failed to rename family folder: ' . (string) ($resp['result']['resultDesc'] ?? ''));
                    }
                } else {
                    $this->postApi('/orchestration/familyCloud-rebuild/photoContent/v1.0/modifyContentInfo', [
                        'contentID' => $id,
                        'contentName' => $newName,
                        'commonAccountInfo' => $common,
                        'path' => $apiPath,
                    ]);
                }
                break;
            default:
                throw new \RuntimeException('not implement');
        }
    }

    public function rename(string $path, string $newName): void
    {
        $meta = $this->resolveMeta($path);
        $this->renameMeta($meta, $newName);
        $this->clearCaches();
    }

    private function moveMeta(array $src, array $dst): void
    {
        if ($this->isShare()) {
            throw new \RuntimeException('not implement');
        }
        $srcId = (string) $src['id'];
        $srcIsDir = !empty($src['isDir']);
        $srcApiPath = (string) ($src['apiPath'] ?? '');
        $dstId = (string) $dst['id'];
        $dstApiPath = (string) ($dst['apiPath'] ?? '');
        switch ($this->type) {
            case self::META_PERSONAL_NEW:
                $this->personalPost('/file/batchMove', [
                    'fileIds' => [$srcId],
                    'toParentFileId' => $dstId,
                ]);
                break;
            case self::META_GROUP:
                $contentList = $srcIsDir ? null : [$srcId];
                $catalogList = $srcIsDir ? [$srcId] : null;
                $this->postApi('/orchestration/group-rebuild/task/v1.0/createBatchOprTask', [
                    'taskType' => 3,
                    'srcType' => 2,
                    'srcGroupID' => $this->cloudId,
                    'destType' => 2,
                    'destGroupID' => $this->cloudId,
                    'destPath' => $dstApiPath,
                    'contentList' => $contentList,
                    'catalogList' => $catalogList,
                    'commonAccountInfo' => ['account' => $this->account, 'accountType' => 1],
                ]);
                break;
            case self::META_PERSONAL:
                $contentInfoList = $srcIsDir ? null : [$srcId];
                $catalogInfoList = $srcIsDir ? [$srcId] : null;
                $this->postApi('/orchestration/personalCloud/batchOprTask/v1.0/createBatchOprTask', [
                    'createBatchOprTaskReq' => [
                        'taskType' => 3,
                        'actionType' => '304',
                        'taskInfo' => [
                            'contentInfoList' => $contentInfoList,
                            'catalogInfoList' => $catalogInfoList,
                            'newCatalogID' => $dstId,
                        ],
                        'commonAccountInfo' => ['account' => $this->account, 'accountType' => 1],
                    ],
                ]);
                break;
            case self::META_FAMILY:
                $srcDirPath = $this->dirPath($src);
                $contentList = $srcIsDir ? null : [$srcDirPath];
                $catalogList = $srcIsDir ? [$srcDirPath] : null;
                $body = [
                    'catalogList' => $catalogList,
                    'accountInfo' => ['accountName' => $this->account, 'accountType' => '1'],
                    'contentList' => $contentList,
                    'destCatalogID' => $dstId,
                    'destGroupID' => $this->cloudId,
                    'destPath' => $this->dirPath($dst),
                    'destType' => 0,
                    'srcGroupID' => $this->cloudId,
                    'srcType' => 0,
                    'taskType' => 3,
                ];
                $resp = $this->isboPost('/isbo/openApi/createBatchOprTask', $body);
                $code = (string) ($resp['result']['resultCode'] ?? '');
                if ($code !== '0') {
                    throw new \RuntimeException('failed to move in family cloud: ' . (string) ($resp['result']['resultDesc'] ?? ''));
                }
                break;
            default:
                throw new \RuntimeException('not implement');
        }
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $dstDir = Path::fixAndClean('/' . ltrim($dstDir, '/'));
        $src = $this->resolveMeta($srcPath);
        $dst = $this->resolveMeta($dstDir);
        $this->moveMeta($src, $dst);
        $this->clearCaches();
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $destPath = Path::join($dstDir, $base);
            try {
                $dest = $this->resolveMeta($destPath);
            } catch (\Throwable) {
                $dest = $src;
                $dest['name'] = $base;
                if ($this->isPersonalNew() || $this->type === self::META_PERSONAL) {
                    $dest['apiPath'] = '';
                } else {
                    $dest['apiPath'] = $this->isFamily() ? (string) ($dst['apiPath'] ?? '') : (string) ($dst['apiPath'] ?? '');
                }
            }
            $this->renameMeta($dest, $newName);
            $this->clearCaches();
        }
    }

    private function isPersonalNew(): bool
    {
        return $this->type === self::META_PERSONAL_NEW;
    }

    private function copyMeta(array $src, array $dst): void
    {
        if ($this->isShare()) {
            throw new \RuntimeException('not implement');
        }
        $srcId = (string) $src['id'];
        $srcIsDir = !empty($src['isDir']);
        $srcApiPath = (string) ($src['apiPath'] ?? '');
        $dstId = (string) $dst['id'];
        $dstApiPath = (string) ($dst['apiPath'] ?? '');
        $common = ['account' => $this->account, 'accountType' => 1];
        switch ($this->type) {
            case self::META_PERSONAL_NEW:
                $this->personalPost('/file/batchCopy', [
                    'fileIds' => [$srcId],
                    'toParentFileId' => $dstId,
                ]);
                break;
            case self::META_PERSONAL:
                $contentInfoList = $srcIsDir ? null : [$srcId];
                $catalogInfoList = $srcIsDir ? [$srcId] : null;
                $this->postApi('/orchestration/personalCloud/batchOprTask/v1.0/createBatchOprTask', [
                    'createBatchOprTaskReq' => [
                        'taskType' => 3,
                        'actionType' => 309,
                        'taskInfo' => [
                            'contentInfoList' => $contentInfoList,
                            'catalogInfoList' => $catalogInfoList,
                            'newCatalogID' => $dstId,
                        ],
                        'commonAccountInfo' => $common,
                    ],
                ]);
                break;
            case self::META_GROUP:
                $sourceContentIDs = $srcIsDir ? null : [Path::join('root:/', $srcApiPath, $srcId)];
                $sourceCatalogIDs = $srcIsDir ? [Path::join('root:/', $srcApiPath, $srcId)] : null;
                $destCatalogID = Path::join('root:/', $dstApiPath, $dstId);
                $this->andAlbumRequest('/copyContentCatalog', [
                    'commonAccountInfo' => [
                        'accountType' => '1',
                        'accountUserId' => $this->userDomainId,
                    ],
                    'destCatalogID' => $destCatalogID,
                    'destCloudID' => $this->cloudId,
                    'sourceCatalogIDs' => $sourceCatalogIDs,
                    'sourceCloudID' => $this->cloudId,
                    'sourceContentIDs' => $sourceContentIDs,
                ]);
                break;
            case self::META_FAMILY:
                $sourceContentIDs = $srcIsDir ? null : [$srcId];
                $sourceCatalogIDs = $srcIsDir ? [$srcId] : null;
                $this->andAlbumRequest('/copyContentCatalog', [
                    'commonAccountInfo' => [
                        'accountType' => '1',
                        'accountUserId' => $this->userDomainId,
                    ],
                    'destCatalogID' => $dstId,
                    'destCloudID' => $this->cloudId,
                    'sourceCatalogIDs' => $sourceCatalogIDs,
                    'sourceCloudID' => $this->cloudId,
                    'sourceContentIDs' => $sourceContentIDs,
                ]);
                break;
            default:
                throw new \RuntimeException('not implement');
        }
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $dstDir = Path::fixAndClean('/' . ltrim($dstDir, '/'));
        $src = $this->resolveMeta($srcPath);
        $dst = $this->resolveMeta($dstDir);
        $this->copyMeta($src, $dst);
        $this->clearCaches();
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            $destPath = Path::join($dstDir, $base);
            try {
                $dest = $this->resolveMeta($destPath);
            } catch (\Throwable) {
                usleep(300000);
                $this->clearCaches();
                $dest = $this->resolveMeta($destPath);
            }
            $this->renameMeta($dest, $newName);
            $this->clearCaches();
        }
    }

    private function removeMeta(array $meta): void
    {
        if ($this->isShare()) {
            throw new \RuntimeException('not implement');
        }
        $id = (string) $meta['id'];
        $isDir = !empty($meta['isDir']);
        $apiPath = (string) ($meta['apiPath'] ?? '');
        $name = (string) ($meta['name'] ?? '');
        switch ($this->type) {
            case self::META_PERSONAL_NEW:
                $this->personalPost('/recyclebin/batchTrash', ['fileIds' => [$id]]);
                break;
            case self::META_GROUP:
                $contentList = $isDir ? null : [Path::join($apiPath, $id)];
                $catalogList = $isDir ? [$apiPath] : null;
                $this->postApi('/orchestration/group-rebuild/task/v1.0/createBatchOprTask', [
                    'taskType' => 2,
                    'srcGroupID' => $this->cloudId,
                    'contentList' => $contentList,
                    'catalogList' => $catalogList,
                    'commonAccountInfo' => ['account' => $this->account, 'accountType' => 1],
                ]);
                break;
            case self::META_PERSONAL:
                $contentInfoList = $isDir ? null : [$id];
                $catalogInfoList = $isDir ? [$id] : null;
                $this->postApi('/orchestration/personalCloud/batchOprTask/v1.0/createBatchOprTask', [
                    'createBatchOprTaskReq' => [
                        'taskType' => 2,
                        'actionType' => 201,
                        'taskInfo' => [
                            'newCatalogID' => '',
                            'contentInfoList' => $contentInfoList,
                            'catalogInfoList' => $catalogInfoList,
                        ],
                        'commonAccountInfo' => ['account' => $this->account, 'accountType' => 1],
                    ],
                ]);
                break;
            case self::META_FAMILY:
                $contentInfoList = $isDir ? null : [$id];
                $catalogInfoList = $isDir ? [$id] : null;
                $this->postApi('/orchestration/familyCloud-rebuild/batchOprTask/v1.0/createBatchOprTask', [
                    'catalogList' => $catalogInfoList,
                    'contentList' => $contentInfoList,
                    'commonAccountInfo' => ['account' => $this->account, 'accountType' => 1],
                    'sourceCloudID' => $this->cloudId,
                    'sourceCatalogType' => 1002,
                    'taskType' => 2,
                    'path' => $apiPath,
                ]);
                break;
            default:
                throw new \RuntimeException('not implement');
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $meta = $this->resolveMeta($path);
        $this->removeMeta($meta);
        $this->clearCaches();
    }

    // ------------------------------------------------------------------
    // Upload
    // ------------------------------------------------------------------

    private function getPartSize(int $size): int
    {
        if ($this->customUploadPartSize !== 0) {
            return $this->customUploadPartSize;
        }
        if ($size / 1073741824 > 30) {
            return 512 * 1048576;
        }
        return 100 * 1048576;
    }

    private static function unicodeName(string $str): string
    {
        $q = json_encode($str, JSON_UNESCAPED_SLASHES);
        if ($q === false) {
            return $str;
        }
        if (str_starts_with($q, '"') && str_ends_with($q, '"')) {
            $q = substr($q, 1, -1);
        }
        return str_replace('\\/', '/', $q);
    }

    /** @return resource */
    private function openSource(string $sourceFile)
    {
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        return $fh;
    }

    /**
     * PUT one chunk to the legacy redirection URL with retry (3 attempts, 1s backoff).
     */
    private function putLegacyChunk(string $fh, string $url, int $start, int $size, int $contentSize, string $name, string $uploadTaskId): void
    {
        $byteSize = $size;
        $lastErr = null;
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            if ($size === 0) {
                $data = '';
            } else {
                fseek($fh, $start);
                $data = '';
                $remain = $size;
                while ($remain > 0 && !feof($fh)) {
                    $part = fread($fh, min(1048576, $remain));
                    if ($part === false) {
                        break;
                    }
                    $data .= $part;
                    $remain -= strlen($part);
                }
            }
            $headers = [
                'Content-Type' => 'text/plain;name=' . self::unicodeName($name),
                'contentSize' => (string) $contentSize,
                'range' => 'bytes=' . $start . '-' . ($start + $byteSize - 1),
                'uploadtaskID' => $uploadTaskId,
                'rangeType' => '0',
                'Content-Length' => (string) $byteSize,
            ];
            try {
                $res = Http::request('POST', $url, $data, $headers, ['timeout' => 300]);
                if ($res['status'] !== 200) {
                    throw new \RuntimeException('unexpected status code: ' . $res['status'] . ', body: ' . mb_substr($res['body'], 0, 300));
                }
                $xml = @simplexml_load_string($res['body']);
                if ($xml === false) {
                    throw new \RuntimeException('error parsing XML');
                }
                $resultCode = (int) ($xml->resultCode ?? -1);
                if ($resultCode !== 0) {
                    throw new \RuntimeException('upload failed with result code: ' . $resultCode . ', message: ' . (string) ($xml->msg ?? ''));
                }
                return;
            } catch (\Throwable $e) {
                $lastErr = $e;
                if ($attempt < 3) {
                    usleep(1000000 * $attempt);
                }
            }
        }
        throw $lastErr ?? new \RuntimeException('upload failed');
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        if ($this->isShare()) {
            throw new \RuntimeException('not implement');
        }
        $dst = $this->resolveMeta($dstDir);
        $dstId = (string) $dst['id'];
        $size = (int) filesize($sourceFile);

        if ($this->type === self::META_PERSONAL_NEW || (($this->isGroup() || $this->isFamily()) && !$this->useOldStreamUpload)) {
            $this->putNew($dst, $dstId, $name, $sourceFile, $size);
            $this->clearCaches();
            return;
        }
        if (in_array($this->type, [self::META_PERSONAL, self::META_GROUP, self::META_FAMILY], true)) {
            $this->putOld($dst, $dstId, $name, $sourceFile, $size);
            $this->clearCaches();
            return;
        }
        throw new \RuntimeException('not implement');
    }

    private function putNew(array $dst, string $dstId, string $name, string $sourceFile, int $size): void
    {
        if ($this->isGroup() || $this->isFamily()) {
            $createPath = '/dynamic/file/create';
            $getUploadUrlPath = '/dynamic/file/getUploadUrl';
            $completePath = '/dynamic/file/complete';
        } else {
            $createPath = '/file/create';
            $getUploadUrlPath = '/file/getUploadUrl';
            $completePath = '/file/complete';
        }
        $fullHash = strtolower((string) hash_file('sha256', $sourceFile));
        $partSize = $this->getPartSize($size);
        $partCount = 1;
        if ($size > $partSize) {
            $partCount = (int) ceil($size / $partSize);
        }
        $partInfos = [];
        for ($i = 0; $i < $partCount; $i++) {
            $start = $i * $partSize;
            $byteSize = min($size - $start, $partSize);
            $partInfos[] = [
                'partNumber' => $i + 1,
                'partSize' => $byteSize,
                'parallelHashCtx' => ['partOffset' => $start],
            ];
        }
        $firstPartInfos = array_slice($partInfos, 0, 100);
        $data = [
            'contentHash' => $fullHash,
            'contentHashAlgorithm' => 'SHA256',
            'contentType' => 'application/octet-stream',
            'parallelUpload' => false,
            'partInfos' => $firstPartInfos,
            'size' => $size,
            'parentFileId' => $dstId,
            'name' => $name,
            'type' => 'file',
            'fileRenameMode' => 'auto_rename',
        ];
        if ($this->isGroup() || $this->isFamily()) {
            if ($this->cloudId === '') {
                throw new \RuntimeException('cloud_id is required for group/family upload');
            }
            $data['groupId'] = $this->cloudId;
            if ($this->isGroup()) {
                $data['groupType'] = 2;
            } elseif ($this->isFamily()) {
                $data['groupType'] = 1;
            }
            $data['catalogType'] = 3;
            $data['seqNo'] = Util::randomString(32);
        }
        $resp = $this->newPost($createPath, $data);
        $rd = is_array($resp['data'] ?? null) ? $resp['data'] : [];
        if (!empty($rd['exist'])) {
            return;
        }
        $fileName = (string) ($rd['fileName'] ?? $name);
        $fileId = (string) ($rd['fileId'] ?? '');
        $uploadId = (string) ($rd['uploadId'] ?? '');
        $returnedParts = is_array($rd['partInfos'] ?? null) ? $rd['partInfos'] : null;

        if ($returnedParts !== null) {
            $fetchUrls = function (array $parts) use ($fileId, $uploadId, $getUploadUrlPath): array {
                $payload = [
                    'fileId' => $fileId,
                    'uploadId' => $uploadId,
                    'partInfos' => array_values($parts),
                    'commonAccountInfo' => [
                        'account' => $this->account,
                        'accountType' => 1,
                    ],
                ];
                $urlsResp = $this->newPost($getUploadUrlPath, $payload);
                return is_array($urlsResp['data']['partInfos'] ?? null) ? $urlsResp['data']['partInfos'] : [];
            };
            $this->uploadPersonalParts($sourceFile, $firstPartInfos, $returnedParts, $fetchUrls);
            for ($i = count($firstPartInfos); $i < count($partInfos); $i += 100) {
                $batch = array_slice($partInfos, $i, 100);
                $urls = $fetchUrls($batch);
                $this->uploadPersonalParts($sourceFile, $batch, $urls, $fetchUrls);
            }
            $complete = [
                'contentHash' => $fullHash,
                'contentHashAlgorithm' => 'SHA256',
                'fileId' => $fileId,
                'uploadId' => $uploadId,
            ];
            if ($this->isGroup() || $this->isFamily()) {
                $complete['groupId'] = $this->cloudId;
            }
            $this->newPost($completePath, $complete);
        }

        if ($fileName !== $name) {
            usleep(500000);
            $this->dirCache = [];
            $files = $this->rawListForMeta($dst);
            $oldFound = null;
            foreach ($files as $file) {
                if ((string) $file['name'] === $name) {
                    $oldFound = $file;
                    break;
                }
            }
            if ($oldFound !== null) {
                $this->renameMeta($oldFound, $name . Util::randomString(4));
                $this->removeMeta($oldFound);
            }
            $newFound = null;
            foreach ($files as $file) {
                if ((string) $file['name'] === $fileName) {
                    $newFound = $file;
                    break;
                }
            }
            if ($newFound !== null) {
                $this->renameMeta($newFound, $name);
            }
        }
    }

    /**
     * @param array<int,array<string,mixed>> $parts
     * @param array<int,array<string,mixed>> $urls
     */
    private function uploadPersonalParts(string $sourceFile, array $parts, array $urls, callable $fetchUrls): void
    {
        $this->matchUploadUrls($parts, $urls);
        $orderedUrls = $urls;
        usort($orderedUrls, static fn ($a, $b) => (int) $a['partNumber'] <=> (int) $b['partNumber']);
        $count = count($parts);
        for ($i = 0; $i < $count; $i++) {
            $part = $parts[$i];
            $uploadUrl = (string) $orderedUrls[$i]['uploadUrl'];
            $offset = (int) $part['parallelHashCtx']['partOffset'];
            $partSize = (int) $part['partSize'];
            $err = $this->sendPersonalPartWithRetry($sourceFile, $uploadUrl, $offset, $partSize);
            if ($err !== null && $err->getMessage() === '139 upload URL expired') {
                $rest = array_slice($parts, $i);
                $refreshed = $fetchUrls($rest);
                $this->matchUploadUrls($rest, $refreshed);
                usort($refreshed, static fn ($a, $b) => (int) $a['partNumber'] <=> (int) $b['partNumber']);
                for ($j = $i; $j < $count; $j++) {
                    $orderedUrls[$j] = $refreshed[$j - $i];
                }
                $uploadUrl = (string) $orderedUrls[$i]['uploadUrl'];
                $err = $this->sendPersonalPartWithRetry($sourceFile, $uploadUrl, $offset, $partSize);
            }
            if ($err !== null) {
                throw new \RuntimeException('upload 139 part ' . (int) $part['partNumber'] . ': ' . $err->getMessage());
            }
        }
    }

    /** @param array<int,array<string,mixed>> $parts @param array<int,array<string,mixed>> $urls */
    private function matchUploadUrls(array $parts, array $urls): void
    {
        if (count($parts) !== count($urls)) {
            throw new \RuntimeException('139 returned ' . count($urls) . ' upload URLs for ' . count($parts) . ' parts');
        }
        usort($urls, static fn ($a, $b) => (int) $a['partNumber'] <=> (int) $b['partNumber']);
        foreach (array_values($parts) as $i => $part) {
            $u = $urls[$i] ?? [];
            if ((int) ($u['partNumber'] ?? -1) !== (int) $part['partNumber'] || (string) ($u['uploadUrl'] ?? '') === '') {
                throw new \RuntimeException('139 did not return a valid upload URL for part ' . (int) $part['partNumber']);
            }
        }
    }

    private function sendPersonalPartWithRetry(string $sourceFile, string $uploadUrl, int $offset, int $size): ?\Throwable
    {
        $last = null;
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $err = $this->sendPersonalPart($sourceFile, $uploadUrl, $offset, $size);
            if ($err === null) {
                return null;
            }
            if ($err->getMessage() === '139 upload URL expired') {
                return $err;
            }
            $last = $err;
            if ($attempt < 3) {
                usleep(1000000 * $attempt);
            }
        }
        return $last;
    }

    private function sendPersonalPart(string $sourceFile, string $uploadUrl, int $offset, int $size): ?\Throwable
    {
        $data = '';
        if ($size > 0) {
            $fh = @fopen($sourceFile, 'rb');
            if ($fh === false) {
                return new \RuntimeException('failed to open upload file');
            }
            try {
                fseek($fh, $offset);
                $remain = $size;
                while ($remain > 0 && !feof($fh)) {
                    $chunk = fread($fh, min(1048576, $remain));
                    if ($chunk === false) {
                        return new \RuntimeException('failed to read upload file');
                    }
                    $data .= $chunk;
                    $remain -= strlen($chunk);
                }
            } finally {
                fclose($fh);
            }
        }
        try {
            $res = Http::request('PUT', $uploadUrl, $data, [
                'Content-Type' => 'application/octet-stream',
                'Origin' => 'https://yun.139.com',
                'Referer' => 'https://yun.139.com/',
                'Content-Length' => (string) $size,
            ], ['timeout' => 300]);
            if ($res['status'] === 200) {
                return null;
            }
            if ($res['status'] === 403) {
                $xml = @simplexml_load_string($res['body']);
                if ($xml !== false) {
                    $code = (string) ($xml->Code ?? '');
                    $message = (string) ($xml->Message ?? '');
                    if ($code === 'RequestExpired' || ($code === 'AccessDenied' && $message === 'Request has expired')) {
                        return new \RuntimeException('139 upload URL expired');
                    }
                }
            }
            return new \RuntimeException('unexpected status code: ' . $res['status'] . ', body: ' . mb_substr($res['body'], 0, 300));
        } catch (\Throwable $e) {
            return $e;
        }
    }

    private function putOld(array $dst, string $dstId, string $name, string $sourceFile, int $size): void
    {
        // Conflict handling: rename+remove old files with the same name.
        $files = $this->rawListForMeta($dst);
        foreach ($files as $file) {
            if ((string) $file['name'] === $name) {
                $this->renameMeta($file, $name . Util::randomString(4));
                $this->removeMeta($file);
                break;
            }
        }
        $reportSize = $this->reportRealSize ? $size : 0;
        $common = ['account' => $this->account, 'accountType' => 1];
        $data = [
            'manualRename' => 2,
            'operation' => 0,
            'fileCount' => 1,
            'totalSize' => $reportSize,
            'uploadContentList' => [[
                'contentName' => $name,
                'contentSize' => $reportSize,
            ]],
            'parentCatalogID' => $dstId,
            'newCatalogName' => '',
            'commonAccountInfo' => $common,
        ];
        $pathname = '/orchestration/personalCloud/uploadAndDownload/v1.0/pcUploadFileRequest';
        if ($this->isFamily() || $this->isGroup()) {
            $uploadPath = $this->dirPath($dst);
            if ($this->isGroup() && $dstId === $this->rootFolderId) {
                $uploadPath = '0';
            }
            $data = $this->newJson([
                'fileCount' => 1,
                'manualRename' => 2,
                'operation' => 0,
                'path' => $uploadPath,
                'seqNo' => Util::randomString(32),
                'totalSize' => $reportSize,
                'uploadContentList' => [[
                    'contentName' => $name,
                    'contentSize' => $reportSize,
                ]],
            ]);
            $pathname = '/orchestration/familyCloud-rebuild/content/v1.0/getFileUploadURL';
        }
        $resp = $this->postApi($pathname, $data);
        $rd = is_array($resp['data'] ?? null) ? $resp['data'] : [];
        $resultCode = (string) ($rd['result']['resultCode'] ?? '');
        if ($resultCode !== '0') {
            throw new \RuntimeException('get file upload url failed with result code: ' . $resultCode . ', message: ' . (string) ($rd['result']['resultDesc'] ?? ''));
        }
        $uploadResult = is_array($rd['uploadResult'] ?? null) ? $rd['uploadResult'] : [];
        $redirectionUrl = (string) ($uploadResult['redirectionUrl'] ?? '');
        $uploadTaskId = (string) ($uploadResult['uploadTaskID'] ?? '');
        if ($redirectionUrl === '') {
            throw new \RuntimeException('empty upload redirection url');
        }
        $partSize = $this->getPartSize($size);
        $partCount = 1;
        if ($size > $partSize) {
            $partCount = (int) ceil($size / $partSize);
        }
        $fh = $this->openSource($sourceFile);
        try {
            for ($i = 0; $i < $partCount; $i++) {
                $start = $i * $partSize;
                $byteSize = min($size - $start, $partSize);
                $this->putLegacyChunk($fh, $redirectionUrl, $start, $byteSize, $size, $name, $uploadTaskId);
            }
        } finally {
            fclose($fh);
        }
    }

    // ------------------------------------------------------------------
    // Details
    // ------------------------------------------------------------------

    public function details(): ?array
    {
        if ($this->userDomainId === '') {
            return null;
        }
        try {
            $resp = $this->requestApi('https://user-njs.yun.139.com/user/disk/quota/detail', [
                'userDomainId' => $this->userDomainId,
            ]);
            $data = is_array($resp['data'] ?? null) ? $resp['data'] : [];
            $diskSize = (int) ($data['diskSize'] ?? 0);
            $freeDiskSize = (int) ($data['freeDiskSize'] ?? 0);
            $total = $diskSize * 1048576;
            $used = ($diskSize - $freeDiskSize) * 1048576;
            return [
                'total_space' => $total,
                'used_space' => $used,
                'free_space' => max(0, $total - $used),
            ];
        } catch (\Throwable) {
            return null;
        }
    }
}
