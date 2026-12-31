<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/doubao_new (Feishu/Doubao drive API).
 *
 * Features: cookie parsing (LARK_SUITE_ACCESS_TOKEN / LARK_SUITE_DPOP /
 * encrypted feishu_dpop_keypair), ES256 DPoP JWT generation (OpenSSL EC),
 * AES-256-GCM keypair decryption (PBKDF2-SHA256), automatic biz-auth token
 * refresh, public share link + preview link generation, listing, mkdir,
 * rename, move, remove (with async task polling), block based upload with
 * checksum merge and v3 fallback, and storage details.
 *
 * Notes:
 *  - Rotated authorization tokens are written back into the cookie addition
 *    via persistAddition() so refreshed credentials survive across requests.
 *  - Copy is not implemented upstream.
 *  - Upload merge uses sequential groups of up to 20 blocks.
 */
final class DoubaoNewDriver extends AbstractDriver
{
    private const BASE_URL = 'https://my.feishu.cn';
    private const DOWNLOAD_BASE_URL = 'https://internal-api-drive-stream.feishu.cn';
    private const DOUBAO_URL = 'https://www.doubao.com';
    private const UA = 'Mozilla/5.0 (Macintosh; Apple macOS 26_1_0) AppleWebKit/537.36 (KHTML, like Gecko) Safari/537.36 Chrome/142.0.0.0 OpenList/425.6.30';
    private const DEFAULT_OBJ_TYPES = ['124', '0', '12', '30', '123', '22'];

    private string $cookie = '';
    private string $appId = '497858';
    private string $dpopKeySecret = '';
    private string $authClientId = '';
    private string $authClientType = '';
    private string $authScope = '';
    private string $authSdkSource = '';
    private string $authSdkVersion = '';
    private bool $shareLink = false;
    private bool $ignoreJwtCheck = false;
    private string $rootFolderId = '0';

    private string $authorization = '';
    private string $authorizationPublic = '';
    private string $dpop = '';
    private string $dpopPublic = '';
    private string $dpopKeyPairStr = '';
    /** @var resource|\OpenSSLAsymmetricKey|null */
    private $dpopKeyRes = null;
    private string $dpopPubX = '';
    private string $dpopPubY = '';
    private string $ttLogid = '';

    public static function info(): array
    {
        return self::metaInfo('DoubaoNew');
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
        if (!extension_loaded('openssl')) {
            throw new \RuntimeException('openssl PHP extension is required for the DoubaoNew driver');
        }
        $this->rootFolderId = trim((string) ($this->addition['root_folder_id'] ?? '0'));
        if ($this->rootFolderId === '') {
            $this->rootFolderId = '0';
        }
        $this->cookie = trim((string) ($this->addition['cookie'] ?? ''));
        $this->appId = (string) ($this->addition['app_id'] ?? '497858');
        $this->dpopKeySecret = (string) ($this->addition['dpop_key_secret'] ?? '');
        $this->authClientId = (string) ($this->addition['auth_client_id'] ?? '');
        $this->authClientType = (string) ($this->addition['auth_client_type'] ?? '');
        $this->authScope = (string) ($this->addition['auth_scope'] ?? '');
        $this->authSdkSource = (string) ($this->addition['auth_sdk_source'] ?? '');
        $this->authSdkVersion = (string) ($this->addition['auth_sdk_version'] ?? '');
        $this->shareLink = self::toBool($this->addition['share_link'] ?? null, false);
        $this->ignoreJwtCheck = self::toBool($this->addition['ignore_jwt_check'] ?? null, false);
        if ($this->cookie !== '') {
            $auth = trim(self::trimTokenScheme(self::cookieGet($this->cookie, 'LARK_SUITE_ACCESS_TOKEN')));
            if ($auth !== '') {
                $this->authorization = $auth;
            }
            $dpop = trim(self::cookieGet($this->cookie, 'LARK_SUITE_DPOP'));
            if ($dpop !== '') {
                $this->dpop = $dpop;
            }
            $keypair = trim(self::cookieGet($this->cookie, 'feishu_dpop_keypair'));
            if ($keypair !== '' && $this->dpopKeySecret !== '') {
                $this->dpopKeyPairStr = $keypair;
                try {
                    $this->parseEncryptedDPoPKeyPair($keypair, $this->dpopKeySecret);
                } catch (\Throwable) {
                    $this->dpopKeyRes = null;
                }
            }
        }
    }

    // ------------------------------------------------------------------
    // Cookie helpers
    // ------------------------------------------------------------------

    private static function cookieGet(string $cookie, string $name): string
    {
        foreach (explode(';', $cookie) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $pos = strpos($part, '=');
            if ($pos === false) {
                continue;
            }
            if (trim(substr($part, 0, $pos)) === $name) {
                return trim(substr($part, $pos + 1));
            }
        }
        return '';
    }

    private static function cookieSet(string $cookie, string $name, string $value): string
    {
        $parts = [];
        $found = false;
        foreach (explode(';', $cookie) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $pos = strpos($part, '=');
            if ($pos !== false && trim(substr($part, 0, $pos)) === $name) {
                $found = true;
                $parts[] = $name . '=' . $value;
            } else {
                $parts[] = $part;
            }
        }
        if (!$found) {
            $parts[] = $name . '=' . $value;
        }
        return implode('; ', $parts);
    }

    // ------------------------------------------------------------------
    // Token / JWT helpers
    // ------------------------------------------------------------------

    private static function trimTokenScheme(string $token): string
    {
        $token = trim($token);
        $pos = strpos($token, ' ');
        if ($pos !== false && $pos > 0) {
            $scheme = strtolower(trim(substr($token, 0, $pos)));
            if ($scheme === 'bearer' || $scheme === 'dpop') {
                return trim(substr($token, $pos + 1));
            }
        }
        return $token;
    }

    private static function b64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function b64urlDecode(string $data): string
    {
        $s = strtr($data, '-_', '+/');
        $rem = strlen($s) % 4;
        if ($rem > 0) {
            $s .= str_repeat('=', 4 - $rem);
        }
        $out = base64_decode($s, true);
        if ($out === false) {
            throw new \RuntimeException('invalid base64url data');
        }
        return $out;
    }

    private static function decodeBase64Loose(string $raw): string
    {
        $raw = preg_replace('/\s+/', '', $raw) ?? '';
        $candidates = [$raw, rtrim($raw, '='), strtr($raw, '-_', '+/'), rtrim(strtr($raw, '-_', '+/'), '=')];
        foreach ($candidates as $cand) {
            $rem = strlen($cand) % 4;
            $variants = [$cand];
            if ($rem > 0) {
                $variants[] = $cand . str_repeat('=', 4 - $rem);
            }
            foreach ($variants as $v) {
                $out = base64_decode($v, true);
                if ($out !== false) {
                    return $out;
                }
            }
        }
        throw new \RuntimeException('invalid base64');
    }

    private static function pad32(string $b): string
    {
        if (strlen($b) >= 32) {
            return substr($b, -32);
        }
        return str_repeat("\0", 32 - strlen($b)) . $b;
    }

    private static function derLen(int $len): string
    {
        if ($len < 128) {
            return chr($len);
        }
        $bytes = ltrim(pack('N', $len), "\0");
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    private static function derTag(int $tag, string $content): string
    {
        return chr($tag) . self::derLen(strlen($content)) . $content;
    }

    private function setDpopKeyFromXyz(string $x, string $y, string $d): void
    {
        $x = self::pad32($x);
        $y = self::pad32($y);
        $d = self::pad32($d);
        $dInt = self::derTag(0x02, (ord($d[0]) & 0x80) ? ("\0" . $d) : $d);
        $oid = "\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07";
        $pubBit = self::derTag(0x03, "\x00\x04" . $x . $y);
        $der = self::derTag(0x30,
            "\x02\x01\x01"
            . self::derTag(0x04, $d)
            . self::derTag(0xA0, $oid)
            . self::derTag(0xA1, $pubBit)
        );
        $pem = "-----BEGIN EC PRIVATE KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END EC PRIVATE KEY-----\n";
        $key = openssl_pkey_get_private($pem);
        if ($key === false) {
            throw new \RuntimeException('failed to import EC private key');
        }
        $details = openssl_pkey_get_details($key);
        if (!is_array($details) || !isset($details['ec']['x'], $details['ec']['y'])) {
            throw new \RuntimeException('invalid EC private key');
        }
        $this->dpopKeyRes = $key;
        $this->dpopPubX = self::pad32((string) $details['ec']['x']);
        $this->dpopPubY = self::pad32((string) $details['ec']['y']);
    }

    private function parseEncryptedDPoPKeyPair(string $raw, string $secret): void
    {
        $raw = trim($raw);
        if ($raw === '') {
            throw new \RuntimeException('empty encrypted key pair');
        }
        $ciphertext = $raw;
        if (str_starts_with($raw, '{')) {
            $payload = json_decode($raw, true);
            if (!is_array($payload)) {
                throw new \RuntimeException('invalid encrypted dpop payload');
            }
            if (trim((string) ($payload['data'] ?? '')) !== '') {
                $ciphertext = trim((string) $payload['data']);
            } elseif (trim((string) ($payload['ciphertext'] ?? '')) !== '') {
                $ciphertext = trim((string) $payload['ciphertext']);
            } elseif (trim((string) ($payload['encrypted'] ?? '')) !== '') {
                $ciphertext = trim((string) $payload['encrypted']);
            } else {
                throw new \RuntimeException('missing encrypted dpop payload');
            }
        }
        $decoded = self::decodeBase64Loose($ciphertext);
        if (strlen($decoded) <= 12) {
            throw new \RuntimeException('encrypted dpop payload too short');
        }
        $key = hash_pbkdf2('sha256', $secret, 'fixed-salt', 100000, 32, true);
        $nonce = substr($decoded, 0, 12);
        $tag = substr($decoded, -16);
        $enc = substr($decoded, 12, strlen($decoded) - 28);
        $plain = openssl_decrypt($enc, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($plain === false) {
            throw new \RuntimeException('failed to decrypt with secret');
        }
        $jwk = json_decode($plain, true);
        if (!is_array($jwk)) {
            throw new \RuntimeException('invalid dpop jwk');
        }
        if (($jwk['d'] ?? '') === '' || ($jwk['x'] ?? '') === '' || ($jwk['y'] ?? '') === '') {
            $inner = null;
            foreach (['privateKey', 'keyPair', 'jwk'] as $k) {
                if (is_array($jwk[$k] ?? null)) {
                    $inner = $jwk[$k];
                    break;
                }
            }
            if ($inner === null) {
                throw new \RuntimeException('missing private key JWK');
            }
            $jwk = $inner;
        }
        if (($jwk['kty'] ?? '') !== '' && $jwk['kty'] !== 'EC') {
            throw new \RuntimeException('unsupported JWK kty');
        }
        if (($jwk['crv'] ?? '') !== '' && $jwk['crv'] !== 'P-256') {
            throw new \RuntimeException('unsupported JWK curve');
        }
        if (($jwk['d'] ?? '') === '' || ($jwk['x'] ?? '') === '' || ($jwk['y'] ?? '') === '') {
            throw new \RuntimeException('incomplete JWK');
        }
        $x = self::b64urlDecode((string) $jwk['x']);
        $y = self::b64urlDecode((string) $jwk['y']);
        $d = self::b64urlDecode((string) $jwk['d']);
        $this->setDpopKeyFromXyz($x, $y, $d);
    }

    private static function findOpensslConfig(): ?string
    {
        $candidates = [];
        $env = getenv('OPENSSL_CONF');
        if (is_string($env) && $env !== '') {
            $candidates[] = $env;
        }
        $binDir = dirname(PHP_BINARY);
        $candidates[] = $binDir . DIRECTORY_SEPARATOR . 'extras' . DIRECTORY_SEPARATOR . 'ssl' . DIRECTORY_SEPARATOR . 'openssl.cnf';
        $candidates[] = $binDir . DIRECTORY_SEPARATOR . 'openssl.cnf';
        $candidates[] = 'C:\\Program Files\\Common Files\\SSL\\openssl.cnf';
        foreach ($candidates as $c) {
            if (is_file($c)) {
                return $c;
            }
        }
        return null;
    }

    /** @return array{0:mixed,1:string,2:string} [keyRes, x, y] */
    private function generateEphemeralKeyPair(): array
    {
        $opts = [
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ];
        $cfg = self::findOpensslConfig();
        $tmpCfg = null;
        if ($cfg === null) {
            // OpenSSL 3 can generate P-256 keys with a minimal config file.
            $tmpCfg = tempnam(sys_get_temp_dir(), 'olphp_ossl_');
            if ($tmpCfg !== false) {
                @file_put_contents($tmpCfg, "openssl_conf = openssl_init\n[openssl_init]\n");
                $cfg = $tmpCfg;
            }
        }
        if ($cfg !== null) {
            $opts['config'] = $cfg;
        }
        $key = @openssl_pkey_new($opts);
        if ($tmpCfg !== null) {
            @unlink($tmpCfg);
        }
        if ($key === false) {
            throw new \RuntimeException('failed to generate EC key pair');
        }
        $details = openssl_pkey_get_details($key);
        if (!is_array($details) || !isset($details['ec']['x'], $details['ec']['y'], $details['ec']['d'])) {
            throw new \RuntimeException('failed to read generated EC key pair');
        }
        return [$key, self::pad32((string) $details['ec']['x']), self::pad32((string) $details['ec']['y'])];
    }

    private function generateDpopKeyPair(): void
    {
        [$key, $x, $y] = $this->generateEphemeralKeyPair();
        $this->dpopKeyRes = $key;
        $this->dpopPubX = $x;
        $this->dpopPubY = $y;
    }

    private static function derSigToRaw(string $der): string
    {
        $pos = 0;
        $len = strlen($der);
        if ($len < 8 || ord($der[$pos++]) !== 0x30) {
            throw new \RuntimeException('invalid ECDSA signature');
        }
        $l = ord($der[$pos++]);
        if ($l & 0x80) {
            $n = $l & 0x7F;
            $l = 0;
            for ($i = 0; $i < $n; $i++) {
                $l = ($l << 8) | ord($der[$pos++]);
            }
        }
        $out = '';
        for ($k = 0; $k < 2; $k++) {
            if ($pos >= $len || ord($der[$pos++]) !== 0x02) {
                throw new \RuntimeException('invalid ECDSA signature');
            }
            $il = ord($der[$pos++]);
            if ($il & 0x80) {
                $n = $il & 0x7F;
                $il = 0;
                for ($i = 0; $i < $n; $i++) {
                    $il = ($il << 8) | ord($der[$pos++]);
                }
            }
            $int = ltrim(substr($der, $pos, $il), "\0");
            $pos += $il;
            $out .= self::pad32($int);
        }
        return $out;
    }

    private function generateDPoPTokenWithKey($keyRes, string $pubX, string $pubY, string $method, string $url, int $expiresIn = 15): string
    {
        if ($keyRes === null) {
            throw new \RuntimeException('keyPair required');
        }
        if ($expiresIn <= 0) {
            $expiresIn = 15;
        }
        $now = time();
        $jti = self::uuidV4();
        $nonce = self::uuidV4();
        $payload = [
            'jti' => $jti,
            'htm' => $method,
            'htu' => $url,
            'iat' => $now,
            'nonce' => $nonce,
            'exp' => $now + $expiresIn,
        ];
        $header = [
            'typ' => 'dpop+jwt',
            'alg' => 'ES256',
            'jwk' => [
                'kty' => 'EC',
                'crv' => 'P-256',
                'x' => self::b64url($pubX),
                'y' => self::b64url($pubY),
            ],
        ];
        $hEnc = self::b64url((string) json_encode($header, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $pEnc = self::b64url((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $signingInput = $hEnc . '.' . $pEnc;
        $der = '';
        if (!openssl_sign($signingInput, $der, $keyRes, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('dpop sign failed');
        }
        $sig = self::derSigToRaw($der);
        return $signingInput . '.' . self::b64url($sig);
    }

    private function generateDPoPToken(string $method, string $url, int $expiresIn = 15): string
    {
        if ($this->dpopKeyRes === null) {
            throw new \RuntimeException('keyPair required');
        }
        return $this->generateDPoPTokenWithKey($this->dpopKeyRes, $this->dpopPubX, $this->dpopPubY, $method, $url, $expiresIn);
    }

    private function resolveAuthorization(): string
    {
        $auth = self::trimTokenScheme($this->authorization);
        if ($auth === '') {
            return '';
        }
        return 'DPoP ' . $auth;
    }

    /** @return array<string,mixed> */
    private static function parseJWTPayload(string $token): array
    {
        $token = trim(self::trimTokenScheme($token));
        $parts = explode('.', $token);
        if (count($parts) < 2) {
            throw new \RuntimeException('invalid JWT format');
        }
        $payload = self::b64urlDecode($parts[1]);
        $json = json_decode($payload, true);
        if (!is_array($json)) {
            throw new \RuntimeException('failed to parse JWT payload');
        }
        return $json;
    }

    private static function shouldRefreshJWT(string $token): bool
    {
        if ($token === '') {
            return true;
        }
        try {
            $payload = self::parseJWTPayload($token);
        } catch (\Throwable) {
            return true;
        }
        $exp = (int) ($payload['exp'] ?? 0);
        if ($exp <= 0) {
            return false;
        }
        return $exp <= time() + 120;
    }

    private static function normalizeDPoPURL(string $rawUrl): string
    {
        $pos = strpos($rawUrl, '#');
        return $pos === false ? $rawUrl : substr($rawUrl, 0, $pos);
    }

    private function resolveDpopForRequest(string $method, string $rawUrl): string
    {
        if ($this->dpopKeyRes !== null) {
            return $this->generateDPoPToken(strtoupper(trim($method)), self::normalizeDPoPURL($rawUrl));
        }
        $static = $this->dpop;
        if ($static === '') {
            return '';
        }
        if (!$this->ignoreJwtCheck) {
            try {
                $payload = self::parseJWTPayload($static);
                $exp = (int) ($payload['exp'] ?? 0);
                if ($exp > 0 && $exp <= time() + 5) {
                    throw new \RuntimeException('static dpop token expired or near expiry; configure dpop_key_pair for automatic refresh');
                }
            } catch (\RuntimeException $e) {
                if (str_contains($e->getMessage(), 'expired or near expiry')) {
                    throw $e;
                }
            }
        }
        return $static;
    }

    private function ensureAuthAdditions(): bool
    {
        return $this->dpopKeySecret !== '' && $this->authClientId !== '' && $this->authClientType !== ''
            && $this->authScope !== '' && $this->authSdkSource !== '' && $this->authSdkVersion !== '';
    }

    /** @return array<int,array{0:string,1:string}> */
    private static function queryPairsToSorted(array $pairs): string
    {
        $map = [];
        foreach ($pairs as [$k, $v]) {
            $map[$k][] = (string) $v;
        }
        ksort($map);
        $parts = [];
        foreach ($map as $k => $vals) {
            foreach ($vals as $v) {
                $parts[] = urlencode((string) $k) . '=' . urlencode($v);
            }
        }
        return implode('&', $parts);
    }

    /**
     * @param array<string,mixed>|null $body JSON body or raw string
     * @param array<int,array{0:string,1:string}> $queryPairs
     * @param array<string,mixed> $options
     */
    private function signedRequest(string $method, string $url, array $headers, mixed $body, array $options, string $authUrl): array
    {
        $auth = $this->resolveAuthorizationForRequest($method, $authUrl);
        if ($auth !== '') {
            $headers['authorization'] = $auth;
        }
        $dpop = $this->resolveDpopForRequest($method, $authUrl);
        if ($dpop !== '') {
            $headers['dpop'] = $dpop;
        }
        $res = Http::request($method, $url, $body, $headers, $options);
        $logid = (string) ($res['headers']['x-tt-logid'] ?? '');
        if ($logid !== '') {
            $this->ttLogid = $logid;
        }
        return $res;
    }

    /**
     * Standard doubao_new request helper (BASE_URL + path, auth URL without query).
     * @param array<string,mixed>|string|null $body
     * @param array<int,array{0:string,1:string}> $queryPairs
     * @param array<string,mixed> $extraHeaders
     * @return array<string,mixed> decoded full JSON response
     */
    private function apiRequest(string $method, string $path, mixed $body = null, array $queryPairs = [], array $extraHeaders = [], array $options = []): array
    {
        $url = self::BASE_URL . $path;
        if ($queryPairs !== []) {
            $url .= '?' . self::queryPairsToSorted($queryPairs);
        }
        $headers = [
            'accept' => '*/*',
            'origin' => self::DOUBAO_URL,
            'referer' => self::DOUBAO_URL . '/',
        ];
        foreach ($extraHeaders as $k => $v) {
            $headers[strtolower($k)] = $v;
        }
        $res = $this->signedRequest($method, $url, $headers, $body, $options, self::BASE_URL . $path);
        return self::decodeBaseResp($res);
    }

    /** @return array<string,mixed> */
    private static function decodeBaseResp(array $res): array
    {
        $json = is_array($res['json'] ?? null) ? $res['json'] : null;
        if ($json === null) {
            $json = json_decode((string) ($res['body'] ?? ''), true);
        }
        if (!is_array($json)) {
            $ct = (string) ($res['headers']['content-type'] ?? '');
            throw new \RuntimeException('[doubao_new] decode response failed (status: ' . ($res['status'] ?? 0) . ', content-type: ' . $ct . ', body: ' . substr((string) ($res['body'] ?? ''), 0, 300) . ')');
        }
        $code = (int) ($json['code'] ?? 0);
        if ($code !== 0) {
            $msg = (string) ($json['msg'] ?? '');
            if ($msg === '') {
                $msg = (string) ($json['message'] ?? '');
            }
            throw new \RuntimeException("[doubao_new] API error (code: {$code}): {$msg}");
        }
        return $json;
    }

    /** @return string */
    private static function uuidV4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    // ------------------------------------------------------------------
    // Biz auth
    // ------------------------------------------------------------------

    private function fetchBizAuth(string $dpop, bool $public): string
    {
        if ($public) {
            $url = self::DOUBAO_URL . '/passport/anonymity_user/biz_auth/';
        } else {
            $url = self::DOUBAO_URL . '/passport/user/biz_auth/';
        }
        $headers = [
            'accept' => 'application/json, text/javascript',
            'origin' => self::DOUBAO_URL,
            'referer' => self::DOUBAO_URL . '/',
            'content-type' => 'application/x-www-form-urlencoded',
        ];
        if (!$public) {
            if ($this->cookie !== '') {
                $headers['cookie'] = $this->cookie;
                $csrf = trim(self::cookieGet($this->cookie, 'passport_csrf_token'));
                if ($csrf !== '') {
                    $headers['x-tt-passport-csrf-token'] = $csrf;
                }
            }
            $oldAuth = $this->resolveAuthorization();
            if ($oldAuth !== '') {
                $headers['authorization'] = $oldAuth;
            }
        }
        if ($dpop !== '') {
            $headers['dpop'] = $dpop;
        }
        $form = self::queryPairsToSorted([
            ['client_id', $this->authClientId],
            ['client_type', $this->authClientType],
            ['scope', $this->authScope],
            ['d_pop', $dpop],
        ]);
        $url .= '?' . self::queryPairsToSorted([
            ['aid', $this->appId],
            ['account_sdk_source', $this->authSdkSource],
            ['sdk_version', $this->authSdkVersion],
        ]);
        $res = Http::request('POST', $url, $form, $headers, ['timeout' => 60]);
        $json = is_array($res['json']) ? $res['json'] : null;
        if ($json === null) {
            throw new \RuntimeException('[doubao_new] biz auth invalid response: ' . substr($res['body'], 0, 300));
        }
        $message = (string) ($json['message'] ?? '');
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $token = (string) ($data['access_token'] ?? '');
        if ($message !== 'success' || $token === '') {
            throw new \RuntimeException('[doubao_new] ' . $message . ': ' . (string) ($data['description'] ?? ''));
        }
        return $token;
    }

    private function refreshAuthorizationWithDPoP(string $dpop): string
    {
        $token = $this->fetchBizAuth($dpop, false);
        if ($token === '') {
            throw new \RuntimeException('biz auth refresh failed');
        }
        return $token;
    }

    private function resolveAuthorizationForRequest(string $method, string $rawUrl): string
    {
        if (!self::shouldRefreshJWT($this->authorization)) {
            return $this->resolveAuthorization();
        }
        if ($this->dpopKeyRes === null || trim($this->cookie) === '' || !$this->ensureAuthAdditions()) {
            return $this->resolveAuthorization();
        }
        if (!self::shouldRefreshJWT($this->authorization)) {
            return $this->resolveAuthorization();
        }
        $refreshDpop = $this->resolveDpopForRequest($method, $rawUrl);
        if ($refreshDpop === '') {
            return '';
        }
        try {
            $newToken = $this->refreshAuthorizationWithDPoP($refreshDpop);
        } catch (\Throwable $e) {
            if ($this->resolveAuthorization() !== '') {
                return $this->resolveAuthorization();
            }
            throw $e;
        }
        $this->authorization = self::trimTokenScheme($newToken);
        if ($this->cookie !== '') {
            $this->cookie = self::cookieSet($this->cookie, 'LARK_SUITE_ACCESS_TOKEN', $this->authorization);
            $this->persistAddition(['cookie' => $this->cookie]);
        }
        return $this->resolveAuthorization();
    }

    /** @return array{0:string,1:string} [dpop, auth] */
    private function resolveAuthorizationForPublic(): array
    {
        if ($this->dpopPublic !== '' && !self::shouldRefreshJWT($this->authorizationPublic)) {
            return [$this->dpopPublic, 'DPoP ' . $this->authorizationPublic];
        }
        if (!$this->ensureAuthAdditions()) {
            throw new \RuntimeException('[doubao_new] missing auth additions, please fill them all');
        }
        if ($this->dpopPublic !== '' && !self::shouldRefreshJWT($this->authorizationPublic)) {
            return [$this->dpopPublic, 'DPoP ' . $this->authorizationPublic];
        }
        [$ephKey, $ephX, $ephY] = $this->generateEphemeralKeyPair();
        $proof = $this->generateDPoPTokenWithKey($ephKey, $ephX, $ephY, '', '', 15);
        $this->dpopPublic = $proof;
        $this->authorizationPublic = $this->fetchBizAuth($proof, true);
        return [$this->dpopPublic, 'DPoP ' . $this->authorizationPublic];
    }

    // ------------------------------------------------------------------
    // Nodes / path resolution
    // ------------------------------------------------------------------

    /** @param array<string,mixed> $node @return array<string,mixed> */
    private static function normalizeNode(array $node): array
    {
        $token = (string) ($node['token'] ?? '');
        $nodeToken = (string) ($node['node_token'] ?? '');
        $objToken = (string) ($node['obj_token'] ?? '');
        if ($nodeToken === '') {
            $nodeToken = $token !== '' ? $token : $objToken;
        }
        if ($objToken === '') {
            $objToken = $token !== '' ? $token : $nodeToken;
        }
        $node['node_token'] = $nodeToken;
        $node['obj_token'] = $objToken;
        return $node;
    }

    /** @return array<string,mixed> */
    private function listChildren(string $parentToken, string $lastLabel, int $length): array
    {
        $pairs = [];
        foreach (self::DEFAULT_OBJ_TYPES as $t) {
            $pairs[] = ['obj_type', $t];
        }
        $pairs[] = ['length', (string) $length];
        $pairs[] = ['rank', '0'];
        $pairs[] = ['asc', '0'];
        $pairs[] = ['min_length', '40'];
        $pairs[] = ['thumbnail_width', '1028'];
        $pairs[] = ['thumbnail_height', '1028'];
        $pairs[] = ['thumbnail_policy', '4'];
        if ($parentToken !== '') {
            $pairs[] = ['token', $parentToken];
        }
        if ($lastLabel !== '') {
            $pairs[] = ['last_label', $lastLabel];
        }
        $json = $this->apiRequest('GET', '/space/api/explorer/doubao/children/list/', null, $pairs);
        return is_array($json['data'] ?? null) ? $json['data'] : [];
    }

    /** @return array<int,array<string,mixed>> */
    private function listAllChildren(string $parentToken): array
    {
        $nodes = [];
        $lastLabel = '';
        for ($i = 0; $i < 100; $i++) {
            $data = $this->listChildren($parentToken, $lastLabel, 50);
            $nodeList = is_array($data['node_list'] ?? null) ? $data['node_list'] : [];
            $entities = is_array($data['entities'] ?? null) ? $data['entities'] : [];
            $nodeMap = is_array($entities['nodes'] ?? null) ? $entities['nodes'] : [];
            if ($nodeList !== []) {
                foreach ($nodeList as $token) {
                    $tok = (string) $token;
                    if (isset($nodeMap[$tok]) && is_array($nodeMap[$tok])) {
                        $nodes[] = $nodeMap[$tok];
                    }
                }
            } else {
                foreach ($nodeMap as $n) {
                    if (is_array($n)) {
                        $nodes[] = $n;
                    }
                }
            }
            $hasMore = !empty($data['has_more']);
            $nextLabel = (string) ($data['last_label'] ?? '');
            if (!$hasMore || $nextLabel === '' || $nextLabel === $lastLabel) {
                break;
            }
            $lastLabel = $nextLabel;
        }
        return $nodes;
    }

    /** @return array<string,mixed> */
    private function rootNode(): array
    {
        return ['node_token' => $this->rootFolderId, 'obj_token' => $this->rootFolderId, 'token' => $this->rootFolderId, 'name' => 'root', 'type' => 0, 'node_type' => 0, 'edit_time' => 0, 'create_time' => 0, 'extra' => []];
    }

    /** @return array<string,mixed> */
    private function resolveNode(string $path): array
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return $this->rootNode();
        }
        $segments = explode('/', trim($path, '/'));
        $parentId = $this->rootFolderId;
        $current = null;
        $count = count($segments);
        foreach ($segments as $i => $seg) {
            if ($seg === '') {
                continue;
            }
            $found = null;
            foreach ($this->listAllChildren($parentId) as $raw) {
                if ((string) ($raw['node_token'] ?? '') === '' || (string) ($raw['obj_token'] ?? '') === '') {
                    continue;
                }
                $n = self::normalizeNode($raw);
                if ((string) ($n['name'] ?? '') === $seg) {
                    $found = $n;
                    break;
                }
            }
            if ($found === null) {
                throw new \RuntimeException('object not found');
            }
            $current = $found;
            if ($i < $count - 1) {
                if ((int) ($found['type'] ?? 0) !== 0) {
                    throw new \RuntimeException('object not found');
                }
                $parentId = (string) $found['node_token'];
            }
        }
        if ($current === null) {
            throw new \RuntimeException('object not found');
        }
        return $current;
    }

    private function resolveDirId(string $path): string
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return $this->rootFolderId;
        }
        $node = $this->resolveNode($path);
        if ((int) ($node['type'] ?? 0) !== 0) {
            throw new \RuntimeException('not a directory');
        }
        return (string) $node['node_token'];
    }

    private static function parseSize(mixed $size): int
    {
        if ($size === null || $size === '') {
            return 0;
        }
        if (is_int($size)) {
            return $size;
        }
        if (is_string($size) && is_numeric($size)) {
            return (int) $size;
        }
        return 0;
    }

    /** @param array<string,mixed> $node */
    private function nodeToObj(array $node, string $internalPath): Obj
    {
        $n = self::normalizeNode($node);
        $name = (string) ($n['name'] ?? Path::base($internalPath));
        $isDir = (int) ($n['type'] ?? 0) === 0;
        $extra = is_array($n['extra'] ?? null) ? $n['extra'] : [];
        $size = self::parseSize($extra['size'] ?? '');
        $modified = (int) ($n['edit_time'] ?? 0);
        $created = (int) ($n['create_time'] ?? 0);
        $obj = $isDir ? Obj::dir($name, $modified, $created) : Obj::file($name, $size, $modified, $created);
        $obj->id = (string) $n['node_token'];
        $obj->path = $internalPath;
        $obj->provider = 'DoubaoNew';
        return $obj;
    }

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $parentId = $this->resolveDirId($dir);
        $out = [];
        foreach ($this->listAllChildren($parentId) as $raw) {
            if ((string) ($raw['node_token'] ?? '') === '' || (string) ($raw['obj_token'] ?? '') === '') {
                continue;
            }
            $node = self::normalizeNode($raw);
            if ($node['node_token'] === '' || $node['obj_token'] === '') {
                continue;
            }
            $name = (string) ($node['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $isFolder = (int) ($node['type'] ?? 0) === 0;
            if ($isFolder && $node['node_token'] === $parentId) {
                continue;
            }
            $out[] = $this->nodeToObj($node, Path::join($dir, $name));
        }
        return $out;
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = $this->rootFolderId;
            $obj->path = '/';
            $obj->provider = 'DoubaoNew';
            return $obj;
        }
        $node = $this->resolveNode($path);
        return $this->nodeToObj($node, $path);
    }

    // ------------------------------------------------------------------
    // Links
    // ------------------------------------------------------------------

    /** @return array<string,mixed>|null */
    private function previewLink(array $node): ?array
    {
        $objToken = (string) $node['obj_token'];
        $auth = $this->resolveAuthorization();
        $dpop = $this->resolveDpopForRequest('GET', self::BASE_URL . '/space/api/box/stream/download/preview_sub/' . $objToken);
        if ($auth === '' || $dpop === '') {
            throw new \RuntimeException('missing authorization or dpop');
        }
        if ($objToken === '') {
            throw new \RuntimeException('missing obj_token');
        }
        $json = $this->apiRequest('POST', '/space/api/box/file/info/', [
            'caller' => 'explorer',
            'file_token' => $objToken,
            'mount_point' => 'explorer',
            'option_params' => ['preview_meta', 'check_cipher'],
        ], [], ['content-type' => 'application/json']);
        $info = is_array($json['data'] ?? null) ? $json['data'] : [];
        $entry = $info['preview_meta']['data']['22'] ?? null;
        if (!is_array($entry) || (int) ($entry['status'] ?? 0) !== 0) {
            throw new \RuntimeException('preview not available');
        }
        $imgExt = '.webp';
        $pageNums = 0;
        if (($entry['extra'] ?? '') !== '') {
            $extra = json_decode((string) $entry['extra'], true);
            if (is_array($extra)) {
                if (($extra['img_ext'] ?? '') !== '') {
                    $imgExt = (string) $extra['img_ext'];
                }
                $pageNums = (int) ($extra['page_nums'] ?? 0);
            }
        }
        $pageIndex = 0;
        if ($pageNums > 0 && $pageIndex >= $pageNums) {
            $pageIndex = $pageNums - 1;
        }
        $subId = 'img_' . $pageIndex . $imgExt;
        $pairs = [['preview_type', '22'], ['sub_id', $subId]];
        $version = (string) ($info['version'] ?? '');
        if ($version !== '') {
            $pairs[] = ['version', $version];
        }
        $previewUrl = self::BASE_URL . '/space/api/box/stream/download/preview_sub/' . $objToken . '?' . self::queryPairsToSorted($pairs);
        $extra = is_array($node['extra'] ?? null) ? $node['extra'] : [];
        return [
            'kind' => 'remote',
            'url' => $previewUrl,
            'headers' => [
                'Referer' => self::DOUBAO_URL . '/',
                'User-Agent' => self::UA,
                'Authorization' => $auth,
                'Dpop' => $dpop,
            ],
            'contentLength' => self::parseSize($extra['size'] ?? ''),
        ];
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $node = $this->resolveNode($path);
        if ((int) ($node['type'] ?? 0) === 0) {
            throw new \RuntimeException('link is directory');
        }
        $objToken = (string) ($node['obj_token'] ?? '');
        $objType = (int) ($node['type'] ?? 0);
        $auth = '';
        $dpop = '';
        if ($this->shareLink) {
            $this->createShare($objToken, $objType);
            [$dpop, $auth] = $this->resolveAuthorizationForPublic();
        } else {
            $type = (string) ($args['type'] ?? '');
            if ($type === 'preview' || $type === 'thumb') {
                try {
                    $preview = $this->previewLink($node);
                    if ($preview !== null) {
                        return $preview;
                    }
                } catch (\Throwable) {
                }
            }
            $auth = $this->resolveAuthorization();
            $dpop = $this->resolveDpopForRequest('GET', self::DOWNLOAD_BASE_URL . '/space/api/box/stream/download/all/' . $objToken . '/');
        }
        if ($auth === '' || $dpop === '') {
            throw new \RuntimeException('missing authorization or dpop');
        }
        if ($objToken === '') {
            throw new \RuntimeException('missing obj_token');
        }
        $query = self::queryPairsToSorted([['authorization', $auth], ['dpop', $dpop]]);
        $downloadUrl = self::DOWNLOAD_BASE_URL . '/space/api/box/stream/download/all/' . $objToken . '/?' . $query;
        return [
            'kind' => 'remote',
            'url' => $downloadUrl,
            'headers' => [
                'Referer' => self::DOUBAO_URL . '/',
                'User-Agent' => self::UA,
            ],
            'contentLength' => $file->size,
        ];
    }

    // ------------------------------------------------------------------
    // CSRF helper + writes
    // ------------------------------------------------------------------

    private static function isCsrfTokenError(string $body, int $status): bool
    {
        if ($body === '') {
            return false;
        }
        if (str_contains(strtolower($body), 'csrf token error')) {
            return true;
        }
        if ($status === 403) {
            return true;
        }
        return false;
    }

    private function extractCsrfFromResponse(array $resHeaders): string
    {
        $csrf = trim(self::cookieGet($this->cookie, '_csrf_token'));
        if ($csrf !== '') {
            return $csrf;
        }
        $sc = (string) ($resHeaders['set-cookie'] ?? '');
        if ($sc !== '') {
            foreach (preg_split('/\r?\n/', $sc) ?: [] as $line) {
                if (preg_match('/(?:^|;\s*)_csrf_token=([^;]+)/', $line, $m)) {
                    return trim($m[1]);
                }
            }
        }
        return '';
    }

    /**
     * @param callable(string):array $doRequest
     * @return array{status:int,headers:array<string,string>,body:string,json:mixed}
     */
    private function doRequestWithCsrf(callable $doRequest): array
    {
        $res = $doRequest('');
        if (self::isCsrfTokenError((string) $res['body'], (int) $res['status'])) {
            $csrf = $this->extractCsrfFromResponse(is_array($res['headers'] ?? null) ? $res['headers'] : []);
            if ($csrf !== '') {
                return $doRequest($csrf);
            }
        }
        return $res;
    }

    private function createShare(string $objToken, int $objType): void
    {
        $url = self::BASE_URL . '/space/api/suite/permission/public/update.v5/';
        $res = $this->doRequestWithCsrf(function (string $csrf) use ($objToken, $objType, $url): array {
            $headers = [
                'accept' => 'application/json, text/plain, */*',
                'origin' => self::DOUBAO_URL,
                'referer' => self::DOUBAO_URL . '/',
                'content-type' => 'application/json',
            ];
            if ($csrf !== '') {
                $headers['x-csrftoken'] = $csrf;
            }
            $body = json_encode([
                'external_access_entity' => 1,
                'link_share_entity' => 4,
                'token' => $objToken,
                'type' => $objType,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return $this->signedRequest('POST', $url, $headers, (string) $body, ['timeout' => 60], self::BASE_URL . '/space/api/suite/permission/public/update.v5/');
        });
        self::decodeBaseResp($res);
    }

    /** @return array<string,mixed> */
    private function createFolder(string $parentToken, string $name): array
    {
        $pairs = [['name', $name], ['source', '0']];
        if ($parentToken !== '') {
            $pairs[] = ['parent_token', $parentToken];
        }
        $form = self::queryPairsToSorted($pairs);
        $url = self::BASE_URL . '/space/api/explorer/v2/create/folder/';
        $res = $this->doRequestWithCsrf(function (string $csrf) use ($url, $form): array {
            $headers = [
                'accept' => '*/*',
                'origin' => self::DOUBAO_URL,
                'referer' => self::DOUBAO_URL . '/',
                'content-type' => 'application/x-www-form-urlencoded',
            ];
            if ($csrf !== '') {
                $headers['x-csrftoken'] = $csrf;
            }
            return $this->signedRequest('POST', $url, $headers, $form, ['timeout' => 60], self::BASE_URL . '/space/api/explorer/v2/create/folder/');
        });
        $json = self::decodeBaseResp($res);
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $nodes = is_array($data['entities']['nodes'] ?? null) ? $data['entities']['nodes'] : [];
        $nodeList = is_array($data['node_list'] ?? null) ? $data['node_list'] : [];
        $node = null;
        if ($nodeList !== []) {
            $first = (string) $nodeList[0];
            if (isset($nodes[$first]) && is_array($nodes[$first])) {
                $node = $nodes[$first];
            }
        }
        if ($node === null || (string) ($node['token'] ?? '') === '') {
            if ($node === null) {
                foreach ($nodes as $n) {
                    if (is_array($n)) {
                        $node = $n;
                        break;
                    }
                }
            }
        }
        if ($node === null) {
            throw new \RuntimeException('[doubao_new] create folder failed: empty response');
        }
        if ((string) ($node['token'] ?? '') === '' && (string) ($node['obj_token'] ?? '') === '' && (string) ($node['node_token'] ?? '') === '') {
            throw new \RuntimeException('[doubao_new] create folder failed: empty response');
        }
        return self::normalizeNode($node);
    }

    private function renameFolder(string $token, string $name): void
    {
        if ($token === '') {
            throw new \RuntimeException('[doubao_new] rename folder missing token');
        }
        $form = self::queryPairsToSorted([['token', $token], ['name', $name]]);
        $url = self::BASE_URL . '/space/api/explorer/v2/rename/';
        $res = $this->doRequestWithCsrf(function (string $csrf) use ($url, $form): array {
            $headers = [
                'accept' => '*/*',
                'origin' => self::DOUBAO_URL,
                'referer' => self::DOUBAO_URL . '/',
                'content-type' => 'application/x-www-form-urlencoded',
            ];
            if ($csrf !== '') {
                $headers['x-csrftoken'] = $csrf;
            }
            return $this->signedRequest('POST', $url, $headers, $form, ['timeout' => 60], self::BASE_URL . '/space/api/explorer/v2/rename/');
        });
        self::decodeBaseResp($res);
    }

    private function renameFile(string $fileToken, string $name): void
    {
        if ($fileToken === '') {
            throw new \RuntimeException('[doubao_new] rename file missing file token');
        }
        $this->apiRequest('POST', '/space/api/box/file/update_info/', [
            'file_token' => $fileToken,
            'name' => $name,
        ], [], ['content-type' => 'application/json']);
    }

    private function moveObj(string $srcToken, string $destToken): void
    {
        if ($srcToken === '') {
            throw new \RuntimeException('[doubao_new] move missing src token');
        }
        $pairs = [['src_token', $srcToken]];
        if ($destToken !== '') {
            $pairs[] = ['dest_token', $destToken];
        }
        $form = self::queryPairsToSorted($pairs);
        $url = self::BASE_URL . '/space/api/explorer/v2/move/';
        $res = $this->doRequestWithCsrf(function (string $csrf) use ($url, $form): array {
            $headers = [
                'accept' => '*/*',
                'origin' => self::DOUBAO_URL,
                'referer' => self::DOUBAO_URL . '/',
                'content-type' => 'application/x-www-form-urlencoded',
            ];
            if ($csrf !== '') {
                $headers['x-csrftoken'] = $csrf;
            }
            return $this->signedRequest('POST', $url, $headers, $form, ['timeout' => 60], self::BASE_URL . '/space/api/explorer/v2/move/');
        });
        self::decodeBaseResp($res);
    }

    /** @param string[] $tokens */
    private function removeObj(array $tokens): void
    {
        if ($tokens === []) {
            throw new \RuntimeException('[doubao_new] remove missing tokens');
        }
        $url = self::BASE_URL . '/space/api/explorer/v3/remove/';
        $res = $this->doRequestWithCsrf(function (string $csrf) use ($url, $tokens): array {
            $headers = [
                'accept' => 'application/json, text/plain, */*',
                'origin' => self::DOUBAO_URL,
                'referer' => self::DOUBAO_URL . '/',
                'content-type' => 'application/json',
            ];
            if ($csrf !== '') {
                $headers['x-csrftoken'] = $csrf;
            }
            $body = json_encode(['tokens' => $tokens, 'apply' => 1], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            return $this->signedRequest('POST', $url, $headers, (string) $body, ['timeout' => 60], self::BASE_URL . '/space/api/explorer/v3/remove/');
        });
        $json = self::decodeBaseResp($res);
        $taskId = (string) ($json['data']['task_id'] ?? '');
        if ($taskId !== '') {
            $this->waitTask($taskId);
        }
    }

    private function waitTask(string $taskID): void
    {
        $lastErr = null;
        for ($attempt = 0; $attempt < 120; $attempt++) {
            if ($attempt > 0) {
                usleep(1000000);
            }
            try {
                $status = $this->getTaskStatus($taskID);
            } catch (\Throwable $e) {
                $lastErr = $e;
                continue;
            }
            if (!empty($status['is_fail'])) {
                throw new \RuntimeException('[doubao_new] remove task failed: ' . $taskID);
            }
            if (!empty($status['is_finish'])) {
                return;
            }
        }
        if ($lastErr !== null) {
            throw $lastErr;
        }
        throw new \RuntimeException('[doubao_new] remove task timed out: ' . $taskID);
    }

    /** @return array<string,mixed> */
    private function getTaskStatus(string $taskID): array
    {
        if ($taskID === '') {
            throw new \RuntimeException('[doubao_new] task status missing task_id');
        }
        $url = self::BASE_URL . '/space/api/explorer/v2/task/?' . self::queryPairsToSorted([['task_id', $taskID]]);
        $headers = [
            'accept' => 'application/json, text/plain, */*',
            'origin' => self::DOUBAO_URL,
            'referer' => self::DOUBAO_URL . '/',
        ];
        $res = $this->signedRequest('GET', $url, $headers, null, ['timeout' => 60], self::BASE_URL . '/space/api/explorer/v2/task/');
        $json = self::decodeBaseResp($res);
        return is_array($json['data'] ?? null) ? $json['data'] : [];
    }

    public function makeDir(string $parentDir, string $name): void
    {
        $parentId = $this->resolveDirId($parentDir);
        $this->createFolder($parentId, $name);
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $node = $this->resolveNode($srcPath);
        $srcToken = (string) $node['node_token'];
        if ($srcToken === '') {
            $srcToken = (string) ($node['obj_token'] ?? '');
        }
        if ($srcToken === '') {
            throw new \RuntimeException('missing source token');
        }
        $dstToken = $this->resolveDirId($dstDir);
        $this->moveObj($srcToken, $dstToken);
        $base = Path::base($srcPath);
        if ($newName !== '' && $newName !== $base) {
            if ((int) ($node['type'] ?? 0) === 0) {
                $this->renameFolder($srcToken, $newName);
            } else {
                $this->renameFile((string) ($node['obj_token'] ?? $srcToken), $newName);
            }
        }
    }

    public function rename(string $path, string $newName): void
    {
        $node = $this->resolveNode($path);
        if ((int) ($node['type'] ?? 0) === 0) {
            $this->renameFolder((string) $node['node_token'], $newName);
        } else {
            $fileToken = (string) ($node['obj_token'] ?? '');
            if ($fileToken === '') {
                $fileToken = (string) $node['node_token'];
            }
            $this->renameFile($fileToken, $newName);
        }
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        throw new \RuntimeException('not implement');
    }

    public function remove(string $path, bool $isDir): void
    {
        $node = $this->resolveNode($path);
        $token = (string) ($node['node_token'] ?? '');
        if ($token === '') {
            $token = (string) ($node['obj_token'] ?? '');
        }
        if ($token === '') {
            throw new \RuntimeException('missing object token');
        }
        $this->removeObj([$token]);
    }

    // ------------------------------------------------------------------
    // Upload
    // ------------------------------------------------------------------

    private static function adler32String(string $data): string
    {
        return sprintf('%.0f', hexdec(hash('adler32', $data)));
    }

    /** @return string */
    private static function readExact($fh, int $len): string
    {
        if ($len <= 0) {
            return '';
        }
        $data = '';
        while (strlen($data) < $len && !feof($fh)) {
            $chunk = fread($fh, $len - strlen($data));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $data .= $chunk;
        }
        return $data;
    }

    /** @return array<string,mixed> */
    private function prepareUpload(string $name, int $size, string $mountNodeToken): array
    {
        $pairs = [
            ['shouldBypassScsDialog', 'true'],
            ['doubao_storage', 'imagex_other'],
            ['doubao_app_id', $this->appId],
        ];
        $body = [
            'mount_point' => 'explorer',
            'mount_node_token' => $mountNodeToken,
            'name' => $name,
            'size' => $size,
            'size_checker' => true,
        ];
        $json = $this->apiRequest('POST', '/space/api/box/upload/prepare/', $body, $pairs, [
            'content-type' => 'application/json',
            'x-command' => 'space.api.box.upload.prepare',
            'rpc-persist-doubao-pan' => 'true',
            'cache-control' => 'no-cache',
            'pragma' => 'no-cache',
        ]);
        return is_array($json['data'] ?? null) ? $json['data'] : [];
    }

    /**
     * @param array<int,array<string,mixed>> $blocks
     * @return array<string,mixed>
     */
    private function uploadBlocks(string $uploadId, array $blocks, string $mountPoint = 'explorer'): array
    {
        if ($uploadId === '') {
            throw new \RuntimeException('[doubao_new] upload blocks missing upload_id');
        }
        if ($mountPoint === '') {
            $mountPoint = 'explorer';
        }
        $pairs = [
            ['shouldBypassScsDialog', 'true'],
            ['doubao_storage', 'imagex_other'],
            ['doubao_app_id', $this->appId],
        ];
        $body = [
            'blocks' => $blocks,
            'upload_id' => $uploadId,
            'mount_point' => $mountPoint,
        ];
        $json = $this->apiRequest('POST', '/space/api/box/upload/blocks/', $body, $pairs, [
            'content-type' => 'application/json',
            'x-command' => 'space.api.box.upload.blocks',
            'rpc-persist-doubao-pan' => 'true',
            'cache-control' => 'no-cache',
            'pragma' => 'no-cache',
        ]);
        return is_array($json['data'] ?? null) ? $json['data'] : [];
    }

    /**
     * @param int[] $seqList
     * @param string[] $checksumList
     * @param int[] $sizeList
     * @return int[]
     */
    private function mergeUploadBlocks(string $uploadId, array $seqList, array $checksumList, array $sizeList, int $blockOriginSize, string $data): array
    {
        if ($uploadId === '') {
            throw new \RuntimeException('[doubao_new] merge blocks missing upload_id');
        }
        if ($seqList === []) {
            throw new \RuntimeException('[doubao_new] merge blocks empty seq list');
        }
        if ($checksumList === []) {
            throw new \RuntimeException('[doubao_new] merge blocks empty checksum list');
        }
        if (count($sizeList) !== count($seqList)) {
            throw new \RuntimeException('[doubao_new] merge blocks size list mismatch');
        }
        if ($blockOriginSize <= 0) {
            throw new \RuntimeException('[doubao_new] merge blocks invalid block origin size');
        }
        if ($data === '') {
            throw new \RuntimeException('[doubao_new] merge blocks empty data');
        }
        $pairs = [
            ['shouldBypassScsDialog', 'true'],
            ['upload_id', $uploadId],
            ['mount_point', 'explorer'],
            ['doubao_storage', 'imagex_other'],
            ['doubao_app_id', $this->appId],
        ];
        $url = self::DOWNLOAD_BASE_URL . '/space/api/box/stream/upload/merge_block/?' . self::queryPairsToSorted($pairs);
        $headers = [
            'accept' => 'application/json, text/plain, */*',
            'origin' => self::DOUBAO_URL,
            'referer' => self::DOUBAO_URL . '/',
            'rpc-persist-doubao-pan' => 'true',
            'content-type' => 'application/octet-stream',
            'x-block-list-checksum' => implode(',', $checksumList),
            'x-seq-list' => implode(',', array_map('strval', $seqList)),
            'x-block-origin-size' => (string) $blockOriginSize,
            'x-command' => 'space.api.box.stream.upload.merge_block',
            'x-csrftoken' => '',
            'x-request-id' => bin2hex(random_bytes(16)),
        ];
        unset($headers['cookie']);
        $res = $this->signedRequest('POST', $url, $headers, $data, ['timeout' => 0], $url);
        $body = (string) $res['body'];
        $json = json_decode($body, true);
        if (!is_array($json)) {
            $ct = (string) ($res['headers']['content-type'] ?? '');
            throw new \RuntimeException('[doubao_new] decode response failed (status: ' . $res['status'] . ', content-type: ' . $ct . ', body: ' . substr($body, 0, 300) . ')');
        }
        $code = (int) ($json['code'] ?? 0);
        if ($code !== 0) {
            if ($res['status'] === 400 && $code === 2) {
                $success = [];
                $offset = 0;
                $totalLen = strlen($data);
                foreach ($seqList as $i => $seq) {
                    $size = (int) $sizeList[$i];
                    if ($size <= 0) {
                        throw new \RuntimeException('[doubao_new] v3 fallback invalid size: seq=' . $seq . ' size=' . $size);
                    }
                    if ($offset + $size > $totalLen) {
                        throw new \RuntimeException('[doubao_new] v3 fallback payload out of range: seq=' . $seq . ' offset=' . $offset . ' size=' . $size . ' total=' . $totalLen);
                    }
                    $payload = substr($data, $offset, $size);
                    $this->uploadBlockV3($uploadId, (int) $seq, $size, (string) $checksumList[$i], $payload);
                    $success[] = (int) $seq;
                    $offset += $size;
                }
                return $success;
            }
            $errMsg = (string) ($json['msg'] ?? '');
            if ($errMsg === '') {
                $errMsg = (string) ($json['message'] ?? '');
            }
            throw new \RuntimeException("[doubao_new] API error (code: {$code}): {$errMsg}");
        }
        $d = is_array($json['data'] ?? null) ? $json['data'] : [];
        $sl = is_array($d['success_seq_list'] ?? null) ? $d['success_seq_list'] : [];
        return array_map('intval', $sl);
    }

    private function uploadBlockV3(string $uploadId, int $seq, int $size, string $checksum, string $data): void
    {
        if ($uploadId === '') {
            throw new \RuntimeException('[doubao_new] upload v3 block missing upload_id');
        }
        if ($seq < 0) {
            throw new \RuntimeException('[doubao_new] upload v3 block invalid seq');
        }
        if ($data === '') {
            throw new \RuntimeException('[doubao_new] upload v3 block empty data');
        }
        $pairs = [
            ['shouldBypassScsDialog', 'true'],
            ['upload_id', $uploadId],
            ['seq', (string) $seq],
            ['size', (string) strlen($data)],
            ['checksum', $checksum],
            ['mount_point', 'explorer'],
            ['doubao_storage', 'imagex_other'],
            ['doubao_app_id', $this->appId],
        ];
        $url = self::DOWNLOAD_BASE_URL . '/space/api/box/stream/upload/v3/block/?' . self::queryPairsToSorted($pairs);
        $headers = [
            'accept' => '*/*',
            'origin' => self::DOUBAO_URL,
            'referer' => self::DOUBAO_URL . '/',
            'rpc-persist-doubao-pan' => 'true',
            'x-block-seq' => (string) $seq,
            'x-block-checksum' => $checksum,
        ];
        $tmp = tempnam(sys_get_temp_dir(), 'doubao_v3_');
        if ($tmp === false) {
            throw new \RuntimeException('failed to create temp file');
        }
        try {
            file_put_contents($tmp, $data);
            $form = [
                'upload_id' => $uploadId,
                'size' => (string) strlen($data),
                'file' => new \CURLFile($tmp, 'application/octet-stream', 'blob'),
            ];
            $res = $this->signedRequest('POST', $url, $headers, $form, ['form' => true, 'timeout' => 0], $url);
            self::decodeBaseResp($res);
        } finally {
            @unlink($tmp);
        }
    }

    /** @return array<string,mixed> */
    private function finishUpload(string $uploadId, int $numBlocks, string $mountPoint = 'explorer'): array
    {
        if ($uploadId === '') {
            throw new \RuntimeException('[doubao_new] finish upload missing upload_id');
        }
        if ($numBlocks <= 0) {
            throw new \RuntimeException('[doubao_new] finish upload invalid num_blocks');
        }
        if ($mountPoint === '') {
            $mountPoint = 'explorer';
        }
        $pairs = [
            ['shouldBypassScsDialog', 'true'],
            ['doubao_storage', 'imagex_other'],
            ['doubao_app_id', $this->appId],
        ];
        $body = [
            'upload_id' => $uploadId,
            'num_blocks' => $numBlocks,
            'mount_point' => $mountPoint,
            'push_open_history_record' => 1,
        ];
        $json = $this->apiRequest('POST', '/space/api/box/upload/finish/', $body, $pairs, [
            'content-type' => 'application/json',
            'x-command' => 'space.api.box.upload.finish',
            'rpc-persist-doubao-pan' => 'true',
            'cache-control' => 'no-cache',
            'pragma' => 'no-cache',
            'biz-scene' => 'file_upload',
            'biz-ua-type' => 'Web',
        ]);
        return is_array($json['data'] ?? null) ? $json['data'] : [];
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $size = (int) @filesize($sourceFile);
        if ($size <= 0) {
            throw new \RuntimeException('invalid file size');
        }
        $parentToken = $this->resolveDirId($dstDir);
        $prep = $this->prepareUpload($name, $size, $parentToken);
        $blockSize = (int) ($prep['block_size'] ?? 0);
        if ($blockSize <= 0) {
            throw new \RuntimeException('invalid block size from prepare');
        }
        $uploadId = (string) ($prep['upload_id'] ?? '');
        $numBlocks = intdiv($size + $blockSize - 1, $blockSize);
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        try {
            $blocks = [];
            $blockMeta = [];
            for ($seq = 0; $seq < $numBlocks; $seq++) {
                $offset = $seq * $blockSize;
                $length = min($blockSize, $size - $offset);
                fseek($fh, $offset);
                $buf = self::readExact($fh, $length);
                $hash = base64_encode(hash('sha256', $buf, true));
                $checksum = self::adler32String($buf);
                $block = [
                    'hash' => $hash,
                    'seq' => $seq,
                    'size' => strlen($buf),
                    'checksum' => $checksum,
                    'isUploaded' => true,
                ];
                $blocks[] = $block;
                $blockMeta[$seq] = $block;
            }
            $needed = $this->uploadBlocks($uploadId, $blocks, 'explorer');
            $neededBlocks = is_array($needed['needed_upload_blocks'] ?? null) ? $needed['needed_upload_blocks'] : [];
            if ($neededBlocks !== []) {
                usort($neededBlocks, static fn ($a, $b) => ((int) ($a['seq'] ?? 0)) <=> ((int) ($b['seq'] ?? 0)));
                $groupSeqs = [];
                $groupChecksums = [];
                $groupSizes = [];
                $groupRealSize = 0;
                $groupExpectSum = 0;
                $groupBuf = '';
                $flushGroup = function () use (&$groupSeqs, &$groupChecksums, &$groupSizes, &$groupRealSize, &$groupExpectSum, &$groupBuf, $uploadId, $blockSize): void {
                    if ($groupSeqs === []) {
                        return;
                    }
                    if (strlen($groupBuf) !== $groupExpectSum) {
                        throw new \RuntimeException('[doubao_new] merge blocks invalid body len: got=' . strlen($groupBuf) . ' expect=' . $groupExpectSum);
                    }
                    $mergeResp = $this->mergeUploadBlocks($uploadId, $groupSeqs, $groupChecksums, $groupSizes, $blockSize, $groupBuf);
                    if (count($mergeResp) !== count($groupSeqs)) {
                        throw new \RuntimeException('[doubao_new] merge blocks incomplete: ' . implode(',', $mergeResp));
                    }
                    $success = array_fill_keys($mergeResp, true);
                    foreach ($groupSeqs as $seq) {
                        if (!isset($success[$seq])) {
                            throw new \RuntimeException('[doubao_new] merge blocks missing seq ' . $seq);
                        }
                    }
                    $groupSeqs = [];
                    $groupChecksums = [];
                    $groupSizes = [];
                    $groupRealSize = 0;
                    $groupExpectSum = 0;
                    $groupBuf = '';
                };
                foreach ($neededBlocks as $item) {
                    $seq = (int) ($item['seq'] ?? -1);
                    if (!isset($blockMeta[$seq])) {
                        throw new \RuntimeException('[doubao_new] missing block meta for seq ' . $seq);
                    }
                    $itemSize = (int) ($item['size'] ?? 0);
                    if ($itemSize <= 0) {
                        throw new \RuntimeException('[doubao_new] invalid block size from needed list: seq=' . $seq . ' size=' . $itemSize);
                    }
                    $offset = $seq * $blockSize;
                    fseek($fh, $offset);
                    $buf = self::readExact($fh, $itemSize);
                    if (strlen($buf) !== $itemSize) {
                        throw new \RuntimeException('[doubao_new] short read: seq=' . $seq . ' want=' . $itemSize . ' got=' . strlen($buf));
                    }
                    $realAdler = self::adler32String($buf);
                    $expectChecksum = (string) ($item['checksum'] ?? '');
                    if ($realAdler !== $expectChecksum) {
                        throw new \RuntimeException('[doubao_new] block checksum mismatch: seq=' . $seq . ' adler32=' . $realAdler . ' step2=' . $expectChecksum);
                    }
                    $groupBuf .= $buf;
                    $groupSeqs[] = $seq;
                    $groupChecksums[] = $expectChecksum;
                    $groupSizes[] = $itemSize;
                    $groupRealSize += strlen($buf);
                    $groupExpectSum += $itemSize;
                    if (count($groupSeqs) >= 20) {
                        $flushGroup();
                    }
                }
                $flushGroup();
            }
            $numBlocksFinish = (int) ($prep['num_blocks'] ?? 0);
            if ($numBlocksFinish <= 0) {
                $numBlocksFinish = $numBlocks;
            }
            $this->finishUpload($uploadId, $numBlocksFinish, 'explorer');
        } finally {
            fclose($fh);
        }
    }

    // ------------------------------------------------------------------
    // Details
    // ------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function getUserStorage(): array
    {
        $url = self::DOUBAO_URL . '/alice/aispace/facade/get_user_storage';
        $headers = [
            'accept' => '*/*',
            'origin' => self::DOUBAO_URL,
            'referer' => self::DOUBAO_URL . '/',
            'agw-js-conv' => 'str',
            'content-type' => 'application/json',
        ];
        if ($this->cookie !== '') {
            $headers['cookie'] = $this->cookie;
        }
        $res = $this->signedRequest('POST', $url, $headers, '{}', ['timeout' => 60], $url);
        $json = self::decodeBaseResp($res);
        return is_array($json['data'] ?? null) ? $json['data'] : [];
    }

    public function details(): ?array
    {
        try {
            $data = $this->getUserStorage();
            $total = (int) ($data['total_size_limit_bytes'] ?? 0);
            $used = (int) ($data['used_size_bytes'] ?? 0);
            return ['total_space' => $total, 'used_space' => $used, 'free_space' => max(0, $total - $used)];
        } catch (\Throwable) {
            return null;
        }
    }
}
