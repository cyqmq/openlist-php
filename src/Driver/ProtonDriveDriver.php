<?php

declare(strict_types=1);

namespace OpenList\Driver;

use OpenList\Fs\Obj;
use OpenList\Support\Http;
use OpenList\Support\Path;
use OpenList\Support\Util;

/**
 * Port of drivers/proton_drive (Proton Drive API v2 with SRP login and
 * OpenPGP key/message crypto).
 *
 * Implemented: SRP v3/v4 login with bcrypt/SHA-512 proof generation (modulus
 * cleartext signature check omitted), reusable credential login, token
 * refresh, user/address/share key unlocking, recursive link key resolution,
 * folder listing/name decryption, encrypted block download streaming with
 * range support, mkdir, rename, move, trash delete, file copy and encrypted
 * chunked upload (4 MiB PGP blocks + revision commit), quota details.
 *
 * Simplifications:
 *  - OpenPGP detached signature verification and modulus signature
 *    verification are skipped.
 *  - New node keys are generated as RSA OpenPGP keys (gopenpgp upstream uses
 *    x25519); existing RSA keys work, ECC-only accounts are unsupported.
 *  - Upload name conflicts are rejected instead of replacing a draft revision.
 *  - Rotated reusable credentials stay in memory.
 */
final class ProtonDriveDriver extends AbstractDriver
{
    private string $apiBase = 'https://drive.proton.me/api';
    private string $appVersion = 'windows-drive@1.11.3+rclone+proton';
    private string $protonJson = 'application/vnd.protonmail.v1+json';
    private string $sdkVersion = 'js@0.3.0';
    private string $userAgent = 'ProtonDrive/v1.70.0 (Windows NT 10.0.22000; Win64; x64)';
    private string $webDriveAV = 'web-drive@5.2.0+0f69f7a8';

    private string $email = '';
    private string $password = '';
    private string $twoFa = '';
    private int $chunkSize = 100;
    private string $rootFolderId = '';
    private bool $useReusableLogin = true;

    private string $uid = '';
    private string $accessToken = '';
    private string $refreshToken = '';
    private string $saltedKeyPass = '';
    private string $mailboxPass = '';

    /** @var array<int,array<string,mixed>> */
    private array $userKR = [];
    /** @var array<string,array<int,array<string,mixed>>> */
    private array $addrKRs = [];
    /** @var array<string,array<string,mixed>> */
    private array $addrData = [];
    /** @var array<string,mixed> */
    private array $mainShare = [];
    /** @var array<int,array<string,mixed>> */
    private array $mainShareKR = [];
    /** @var array<int,array<string,mixed>> */
    private array $defaultAddrKR = [];
    /** @var array<string,array<string,mixed>> */
    private array $linkCache = [];
    /** @var array<string,array<int,array<string,mixed>>> */
    private array $linkKRCache = [];
    /** @var array<string,string> */
    private array $pathIdCache = [];

    public static function info(): array
    {
        return self::metaInfo('ProtonDrive');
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
        $api = trim((string) ($this->addition['api_base'] ?? ''));
        if ($api !== '') {
            $this->apiBase = rtrim($api, '/');
        }
        $this->email = trim((string) ($this->addition['email'] ?? ''));
        $this->password = (string) ($this->addition['password'] ?? '');
        $this->twoFa = trim((string) ($this->addition['two_fa_code'] ?? ''));
        $chunk = (int) ($this->addition['chunk_size'] ?? 100);
        $this->chunkSize = $chunk > 0 ? $chunk : 100;
        $rid = trim((string) ($this->addition['root_folder_id'] ?? ''));
        $this->rootFolderId = ($rid === '' || $rid === '0') ? 'root' : $rid;
        $this->useReusableLogin = self::toBool($this->addition['use_reusable_login'] ?? null, true);

        $cred = $this->extractReusableCredential();
        $hasReusable = $this->useReusableLogin
            && ($cred['uid'] ?? '') !== ''
            && ($cred['access_token'] ?? '') !== ''
            && ($cred['salted_key_pass'] ?? '') !== '';

        if ($hasReusable) {
            $this->uid = (string) $cred['uid'];
            $this->accessToken = (string) $cred['access_token'];
            $this->refreshToken = (string) ($cred['refresh_token'] ?? '');
            $decoded = base64_decode((string) $cred['salted_key_pass'], true);
            $this->saltedKeyPass = $decoded !== false ? $decoded : (string) $cred['salted_key_pass'];
        } else {
            if ($this->email === '') {
                throw new \RuntimeException('email is required');
            }
            if ($this->password === '') {
                throw new \RuntimeException('password is required');
            }
            $this->srpLogin();
        }

        $userJson = $this->apiRequest('GET', '/core/v4/users');
        $user = $this->unwrap($userJson, 'User');
        $addrJson = $this->apiRequest('GET', '/core/v4/addresses');
        $addresses = is_array($addrJson['Addresses'] ?? null) ? $addrJson['Addresses'] : [];

        if (!$hasReusable) {
            $saltsJson = $this->apiRequest('GET', '/core/v4/keys/salts');
            $salts = is_array($saltsJson['KeySalts'] ?? null) ? $saltsJson['KeySalts'] : [];
            $primaryId = '';
            foreach ((array) ($user['Keys'] ?? []) as $k) {
                if (is_array($k) && !empty($k['Primary'])) {
                    $primaryId = (string) ($k['ID'] ?? '');
                    break;
                }
            }
            if ($primaryId === '') {
                $first = $user['Keys'][0] ?? null;
                $primaryId = is_array($first) ? (string) ($first['ID'] ?? '') : '';
            }
            $keySaltB64 = '';
            foreach ($salts as $s) {
                if (is_array($s) && (string) ($s['ID'] ?? '') === $primaryId) {
                    $keySaltB64 = (string) ($s['KeySalt'] ?? '');
                    break;
                }
            }
            if ($keySaltB64 === '') {
                throw new \RuntimeException('no salt found for user key ' . $primaryId);
            }
            $rawSalt = base64_decode($keySaltB64, true);
            if ($rawSalt === false) {
                throw new \RuntimeException('invalid key salt');
            }
            $encoded = ProtonDriveCrypto::based64DotSlash($rawSalt);
            $bcrypt = ProtonDriveCrypto::bcryptHash($this->mailboxPass !== '' ? $this->mailboxPass : $this->password, $encoded);
            $this->saltedKeyPass = substr($bcrypt, -31);
        }

        $this->userKR = $this->unlockKeyList((array) ($user['Keys'] ?? []), $this->saltedKeyPass, null);
        if ($this->userKR === []) {
            throw new \RuntimeException('failed to unlock any user keys');
        }
        foreach ($addresses as $addr) {
            if (!is_array($addr)) {
                continue;
            }
            $id = (string) ($addr['ID'] ?? '');
            $email = (string) ($addr['Email'] ?? '');
            if ($id !== '') {
                $this->addrData[$email] = $addr;
            }
            $keys = $this->unlockKeyList((array) ($addr['Keys'] ?? []), $this->saltedKeyPass, $this->userKR);
            if ($keys !== [] && $id !== '') {
                $this->addrKRs[$id] = $keys;
            }
        }
        if ($this->addrKRs === []) {
            throw new \RuntimeException('failed to unlock any address keys');
        }

        $volJson = $this->apiRequest('GET', '/drive/volumes');
        $volumes = is_array($volJson['Volumes'] ?? null) ? $volJson['Volumes'] : [];
        $mainShareId = '';
        foreach ($volumes as $vol) {
            if (is_array($vol) && (int) ($vol['State'] ?? 0) === 1) {
                $share = is_array($vol['Share'] ?? null) ? $vol['Share'] : [];
                $mainShareId = (string) ($share['ShareID'] ?? '');
            }
        }
        if ($mainShareId === '') {
            throw new \RuntimeException('no active Proton Drive volume found');
        }
        $shareJson = $this->apiRequest('GET', '/drive/shares/' . rawurlencode($mainShareId));
        $share = $this->unwrap($shareJson, 'Share');
        if ($share === []) {
            throw new \RuntimeException('failed to load main share');
        }
        $this->mainShare = $share;
        $shareAddressId = (string) ($share['AddressID'] ?? '');
        $addrKR = $this->addrKRs[$shareAddressId] ?? reset($this->addrKRs);
        if (!is_array($addrKR)) {
            throw new \RuntimeException('missing address keyring for main share');
        }
        $this->defaultAddrKR = $addrKR;
        $passphrase = ProtonDriveCrypto::decryptMessage((string) ($share['Passphrase'] ?? ''), $addrKR);
        $this->mainShareKR = self::filterSecret(ProtonDriveCrypto::parseKeyArmored((string) ($share['Key'] ?? ''), $passphrase));
        if ($this->mainShareKR === []) {
            throw new \RuntimeException('failed to unlock main share key');
        }
        $rootLink = $this->getLink((string) ($share['LinkID'] ?? ''));
        if ($this->rootFolderId === 'root' || $this->rootFolderId === '') {
            $this->rootFolderId = (string) ($rootLink['LinkID'] ?? '');
        }
        if ($this->rootFolderId === '') {
            throw new \RuntimeException('failed to determine root folder id');
        }
        $this->persistReusableCredential();
    }

    private function persistReusableCredential(): void
    {
        if ($this->uid === '' || $this->accessToken === '' || $this->refreshToken === '' || $this->saltedKeyPass === '') {
            return;
        }
        $json = (string) json_encode([
            'uid' => $this->uid,
            'access_token' => $this->accessToken,
            'refresh_token' => $this->refreshToken,
            'salted_key_pass' => base64_encode($this->saltedKeyPass),
        ], JSON_UNESCAPED_SLASHES);
        $cur = $this->addition['ReusableCredential'] ?? '';
        if (is_array($cur)) {
            $cur = (string) json_encode($cur, JSON_UNESCAPED_SLASHES);
        }
        if ((string) $cur !== $json) {
            $this->persistAddition(['ReusableCredential' => $json]);
        }
    }

    /** @return array<string,string> */
    private function extractReusableCredential(): array
    {
        $out = ['uid' => '', 'access_token' => '', 'refresh_token' => '', 'salted_key_pass' => ''];
        $candidates = [];
        foreach (['ReusableCredential', 'reusable_credential', 'reusableCredential'] as $k) {
            if (isset($this->addition[$k])) {
                $v = $this->addition[$k];
                if (is_string($v)) {
                    $v = json_decode($v, true);
                }
                if (is_array($v)) {
                    $candidates[] = $v;
                }
            }
        }
        $candidates[] = $this->addition;
        $maps = [
            'uid' => ['uid', 'UID'],
            'access_token' => ['access_token', 'AccessToken', 'accessToken'],
            'refresh_token' => ['refresh_token', 'RefreshToken', 'refreshToken'],
            'salted_key_pass' => ['salted_key_pass', 'SaltedKeyPass', 'saltedKeyPass', 'salted_key_pass_b64'],
        ];
        foreach ($candidates as $arr) {
            foreach ($maps as $dst => $keys) {
                if ($out[$dst] !== '') {
                    continue;
                }
                foreach ($keys as $k) {
                    if (isset($arr[$k]) && is_scalar($arr[$k]) && (string) $arr[$k] !== '') {
                        $out[$dst] = (string) $arr[$k];
                        break;
                    }
                }
            }
        }
        return $out;
    }

    /** @param array<int,mixed> $keyList @param array<int,array<string,mixed>>|null $helper */
    private function unlockKeyList(array $keyList, string $passphrase, ?array $helper): array
    {
        $out = [];
        foreach ($keyList as $k) {
            if (!is_array($k)) {
                continue;
            }
            if (array_key_exists('Active', $k) && !$k['Active']) {
                continue;
            }
            $private = (string) ($k['PrivateKey'] ?? '');
            if ($private === '') {
                continue;
            }
            $pass = $passphrase;
            $token = (string) ($k['Token'] ?? '');
            $sig = (string) ($k['Signature'] ?? '');
            if ($token !== '' && $sig !== '' && $helper !== null) {
                try {
                    $pass = ProtonDriveCrypto::decryptMessage($token, $helper);
                } catch (\Throwable) {
                    continue;
                }
            }
            try {
                $keys = ProtonDriveCrypto::filterSecret(ProtonDriveCrypto::parseKeyArmored($private, $pass));
            } catch (\Throwable) {
                $keys = [];
            }
            foreach ($keys as $key) {
                $out[] = $key;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // SRP login
    // ------------------------------------------------------------------

    private static function bytesToDec(string $b): string
    {
        $n = '0';
        $len = strlen($b);
        for ($i = 0; $i < $len; $i++) {
            $n = bcadd(bcmul($n, '256', 0), (string) ord($b[$i]), 0);
        }
        return $n;
    }

    private static function decToBytes(string $dec): string
    {
        if ($dec === '0' || $dec === '') {
            return '';
        }
        $out = '';
        while (bccomp($dec, '0', 0) > 0) {
            $out = chr((int) bcmod($dec, '256', 0)) . $out;
            $dec = bcdiv($dec, '256', 0);
        }
        return $out;
    }

    private static function bytesToLe(string $b): string
    {
        $n = '0';
        for ($i = strlen($b) - 1; $i >= 0; $i--) {
            $n = bcadd(bcmul($n, '256', 0), (string) ord($b[$i]), 0);
        }
        return $n;
    }

    private static function lePad(string $dec, int $len): string
    {
        $be = self::decToBytes($dec);
        $le = strrev($be);
        if (strlen($le) > $len) {
            return substr($le, 0, $len);
        }
        return str_pad($le, $len, "\0");
    }

    private static function expandHash(string $data): string
    {
        $out = '';
        for ($i = 0; $i < 4; $i++) {
            $out .= hash('sha512', $data . chr($i), true);
        }
        return $out;
    }

    private static function parseCleartextSigned(string $signed): string
    {
        $lines = preg_split('/\r?\n/', $signed) ?: [];
        $in = false;
        $started = false;
        $body = [];
        foreach ($lines as $line) {
            if (str_starts_with($line, '-----BEGIN PGP SIGNED MESSAGE-----')) {
                $in = true;
                continue;
            }
            if (str_starts_with($line, '-----BEGIN PGP SIGNATURE-----')) {
                break;
            }
            if (!$in) {
                continue;
            }
            if (!$started) {
                if (trim($line) === '') {
                    $started = true;
                }
                continue;
            }
            if (str_starts_with($line, '- ')) {
                $line = substr($line, 2);
            }
            $body[] = $line;
        }
        return trim(implode('', $body));
    }

    private static function hashPassword(int $version, string $password, string $username, string $saltRaw, string $modulus): string
    {
        if ($version >= 3) {
            $encodedSalt = ProtonDriveCrypto::based64DotSlash($saltRaw . 'proton');
        } else {
            $clean = strtolower(str_replace(['-', '.', '_'], '', $username));
            $prehash = $version === 2 ? md5($clean) : md5(strtolower($username));
            $encodedSalt = $prehash;
        }
        $crypted = ProtonDriveCrypto::bcryptHash($password, $encodedSalt);
        return self::expandHash($crypted . $modulus);
    }

    private static function srpProofs(string $hashedPassword, string $modulusBytes, string $serverEphBytes): array
    {
        $bits = 2048;
        $bytes = 256;
        $modulus = self::bytesToLe($modulusBytes);
        $serverEph = self::bytesToLe($serverEphBytes);
        $gen = self::lePad('2', $bytes);
        $mult = bcmod(self::bytesToLe(self::expandHash($gen . $modulusBytes)), $modulus);
        $nMinus1 = bcsub($modulus, '1', 0);
        for ($tries = 0; $tries < 1000; $tries++) {
            $aDec = bcmod(self::bytesToDec(random_bytes(64)), $nMinus1);
            if (bccomp($aDec, '4096', 0) > 0) {
                break;
            }
        }
        $clientEph = bcpowmod('2', $aDec, $modulus, 0);
        $clientEphBytes = self::lePad($clientEph, $bytes);
        $scramble = self::bytesToLe(self::expandHash($clientEphBytes . $serverEphBytes));
        $hashedInt = self::bytesToLe($hashedPassword);
        $gPow = bcpowmod('2', $hashedInt, $modulus, 0);
        $base = bcmod(bcsub($serverEph, bcmod(bcmul($gPow, $mult, 0), $modulus, 0), 0), $modulus, 0);
        if (str_starts_with($base, '-')) {
            $base = bcadd($base, $modulus, 0);
        }
        $exp = bcadd(bcmod(bcmul($scramble, $hashedInt, 0), $nMinus1, 0), $aDec, 0);
        $exp = bcmod($exp, $nMinus1, 0);
        $shared = bcpowmod($base, $exp, $modulus, 0);
        $sharedBytes = self::lePad($shared, $bytes);
        $clientProof = self::expandHash($clientEphBytes . $serverEphBytes . $sharedBytes);
        $serverProof = self::expandHash($clientEphBytes . $clientProof . $sharedBytes);
        return [$clientEphBytes, $clientProof, $serverProof];
    }

    /** @return array<string,mixed> */
    private function authRequest(string $method, string $path, ?array $body = null, array $extraHeaders = []): array
    {
        $headers = [
            'Accept' => $this->protonJson,
            'x-pm-appversion' => $this->appVersion,
            'User-Agent' => $this->userAgent,
        ];
        foreach ($extraHeaders as $k => $v) {
            $headers[$k] = $v;
        }
        $payload = null;
        if ($body !== null) {
            $payload = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers['Content-Type'] = 'application/json';
        }
        $res = Http::request($method, $this->apiBase . $path, $payload, $headers, ['timeout' => 120]);
        $json = is_array($res['json']) ? $res['json'] : [];
        if ((int) $res['status'] >= 400) {
            $msg = (string) ($json['Error'] ?? $json['error'] ?? ('HTTP ' . $res['status']));
            throw new \RuntimeException($msg);
        }
        $code = isset($json['Code']) ? (int) $json['Code'] : 1000;
        if ($code !== 1000 && $code !== 1001) {
            throw new \RuntimeException((string) ($json['Error'] ?? ('Proton error code ' . $code)));
        }
        return $json;
    }

    private function srpLogin(): void
    {
        $info = $this->authRequest('POST', '/auth/v4/info', ['Username' => $this->email]);
        $version = (int) ($info['Version'] ?? 0);
        if ($version <= 0) {
            throw new \RuntimeException('unsupported Proton auth version');
        }
        $modulusB64 = self::parseCleartextSigned((string) ($info['Modulus'] ?? ''));
        $modulus = base64_decode($modulusB64, true);
        if ($modulus === false) {
            throw new \RuntimeException('invalid SRP modulus');
        }
        $saltRaw = '';
        if ($version >= 3) {
            $saltRaw = base64_decode((string) ($info['Salt'] ?? ''), true) ?: '';
        }
        $hashed = self::hashPassword($version, $this->password, $this->email, $saltRaw, $modulus);
        $serverEph = base64_decode((string) ($info['ServerEphemeral'] ?? ''), true);
        if ($serverEph === false) {
            throw new \RuntimeException('invalid server ephemeral');
        }
        [$clientEph, $clientProof, $serverProof] = self::srpProofs($hashed, $modulus, $serverEph);
        $auth = $this->authRequest('POST', '/auth/v4', [
            'Username' => $this->email,
            'ClientEphemeral' => base64_encode($clientEph),
            'ClientProof' => base64_encode($clientProof),
            'SRPSession' => (string) ($info['SRPSession'] ?? ''),
        ]);
        if (!empty($auth['ServerProof'])) {
            $sp = base64_decode((string) $auth['ServerProof'], true);
            if ($sp !== false && $sp !== $serverProof) {
                throw new \RuntimeException('unexpected server proof');
            }
        }
        $this->uid = (string) ($auth['UID'] ?? '');
        $this->accessToken = (string) ($auth['AccessToken'] ?? '');
        $this->refreshToken = (string) ($auth['RefreshToken'] ?? '');
        $twoFA = is_array($auth['2FA'] ?? null) ? $auth['2FA'] : [];
        $enabled = (int) ($twoFA['Enabled'] ?? 0);
        if (($enabled & 1) !== 0) {
            if ($this->twoFa === '') {
                throw new \RuntimeException('2FA code required');
            }
            $this->authRequest('POST', '/auth/v4/2fa', ['TwoFactorCode' => $this->twoFa], [
                'Authorization' => 'Bearer ' . $this->accessToken,
                'x-pm-uid' => $this->uid,
            ]);
        }
        $passwordMode = (int) ($auth['PasswordMode'] ?? 1);
        if ($passwordMode === 2) {
            throw new \RuntimeException('mailbox password required (two-password mode is not supported)');
        }
        if ($this->uid === '' || $this->accessToken === '') {
            throw new \RuntimeException('login did not return credentials');
        }
    }

    private function refreshAuth(): void
    {
        if ($this->uid === '' || $this->refreshToken === '') {
            throw new \RuntimeException('no refresh token available');
        }
        $json = $this->authRequest('POST', '/auth/v4/refresh', [
            'UID' => $this->uid,
            'RefreshToken' => $this->refreshToken,
            'ResponseType' => 'token',
            'GrantType' => 'refresh_token',
            'RedirectURI' => 'https://protonmail.ch',
            'State' => bin2hex(random_bytes(16)),
        ]);
        if (!empty($json['AccessToken'])) {
            $this->accessToken = (string) $json['AccessToken'];
        }
        if (!empty($json['RefreshToken'])) {
            $this->refreshToken = (string) $json['RefreshToken'];
        }
        if (!empty($json['UID'])) {
            $this->uid = (string) $json['UID'];
        }
        $this->persistReusableCredential();
    }

    /** @return array<string,mixed> */
    private function unwrap(array $json, string $key): array
    {
        if (isset($json[$key]) && is_array($json[$key])) {
            return $json[$key];
        }
        return $json;
    }

    /** @param array<string,string|int> $query */
    private function apiRequest(string $method, string $path, ?array $body = null, array $query = [], bool $retried = false): array
    {
        $url = $this->apiBase . $path;
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $headers = [
            'Accept' => $this->protonJson,
            'x-pm-appversion' => $this->appVersion,
            'x-pm-uid' => $this->uid,
            'x-pm-drive-sdk-version' => $this->sdkVersion,
            'Authorization' => 'Bearer ' . $this->accessToken,
            'User-Agent' => $this->userAgent,
        ];
        $payload = null;
        if ($body !== null) {
            $payload = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers['Content-Type'] = 'application/json';
        }
        $res = Http::request($method, $url, $payload, $headers, ['timeout' => 120]);
        $json = is_array($res['json']) ? $res['json'] : [];
        $status = (int) $res['status'];
        $code = isset($json['Code']) ? (int) $json['Code'] : 0;
        if (($status === 401 || $code === 10013) && !$retried && $this->refreshToken !== '') {
            $this->refreshAuth();
            return $this->apiRequest($method, $path, $body, $query, true);
        }
        if ($status >= 400 || ($code !== 0 && $code !== 1000 && $code !== 1001)) {
            $msg = (string) ($json['Error'] ?? $json['error'] ?? ('Proton API failed, status ' . $status));
            throw new \RuntimeException($msg . ($code !== 0 ? ' (Code=' . $code . ')' : ''));
        }
        return $json;
    }

    // ------------------------------------------------------------------
    // Key / link helpers
    // ------------------------------------------------------------------

    /** @param array<int,array<string,mixed>> $keys */
    private static function filterSecret(array $keys): array
    {
        return array_values(array_filter($keys, static fn (array $k): bool => !empty($k['secret']) && !empty($k['d'])));
    }

    /** @return array<string,mixed> */
    private function getLink(string $linkID): array
    {
        if ($linkID === '') {
            throw new \RuntimeException('linkID cannot be empty');
        }
        if (isset($this->linkCache[$linkID])) {
            return $this->linkCache[$linkID];
        }
        $shareId = (string) ($this->mainShare['ShareID'] ?? '');
        $json = $this->apiRequest('GET', '/drive/shares/' . rawurlencode($shareId) . '/links/' . rawurlencode($linkID));
        $link = $this->unwrap($json, 'Link');
        if ($link === []) {
            throw new \RuntimeException('link not found');
        }
        $this->linkCache[$linkID] = $link;
        return $link;
    }

    /** @return array<int,array<string,mixed>> */
    private function linkKR(string $linkID): array
    {
        if (isset($this->linkKRCache[$linkID])) {
            return $this->linkKRCache[$linkID];
        }
        $link = $this->getLink($linkID);
        $parentId = (string) ($link['ParentLinkID'] ?? '');
        $parentKR = ($parentId === '' || $parentId === '0') ? $this->mainShareKR : $this->linkKR($parentId);
        $passphrase = ProtonDriveCrypto::decryptMessage((string) ($link['NodePassphrase'] ?? ''), $parentKR);
        $keys = self::filterSecret(ProtonDriveCrypto::parseKeyArmored((string) ($link['NodeKey'] ?? ''), $passphrase));
        if ($keys === []) {
            throw new \RuntimeException('failed to unlock node key for link ' . $linkID);
        }
        $this->linkKRCache[$linkID] = $keys;
        return $keys;
    }

    /** @param array<string,mixed> $folderLink @param array<int,array<string,mixed>> $folderKR */
    private function folderHashKey(array $folderLink, array $folderKR): string
    {
        $props = is_array($folderLink['FolderProperties'] ?? null) ? $folderLink['FolderProperties'] : [];
        $enc = (string) ($props['NodeHashKey'] ?? '');
        if ($enc === '') {
            throw new \RuntimeException('folder has no NodeHashKey');
        }
        return ProtonDriveCrypto::decryptMessage($enc, $folderKR);
    }

    /** @return array<int,array<string,mixed>> */
    private function listChildrenRaw(string $folderID): array
    {
        $shareId = (string) ($this->mainShare['ShareID'] ?? '');
        $links = [];
        for ($page = 0; $page < 10000; $page++) {
            $json = $this->apiRequest('GET', '/drive/shares/' . rawurlencode($shareId) . '/folders/' . rawurlencode($folderID) . '/children', null, [
                'Page' => (string) $page,
                'PageSize' => '500',
                'ShowAll' => '1',
            ]);
            $batch = is_array($json['Links'] ?? null) ? $json['Links'] : [];
            if ($batch === []) {
                break;
            }
            foreach ($batch as $l) {
                if (is_array($l)) {
                    $links[] = $l;
                    $lid = (string) ($l['LinkID'] ?? '');
                    if ($lid !== '' && !isset($this->linkCache[$lid])) {
                        $this->linkCache[$lid] = $l;
                    }
                }
            }
        }
        return $links;
    }

    /** @return array<int,array{name:string,link:array<string,mixed>}> */
    private function decodedChildren(string $folderID): array
    {
        $folderKR = $this->linkKR($folderID);
        $out = [];
        foreach ($this->listChildrenRaw($folderID) as $child) {
            if ((int) ($child['State'] ?? 1) !== 1) {
                continue;
            }
            $name = ProtonDriveCrypto::decryptMessage((string) ($child['Name'] ?? ''), $folderKR);
            $out[] = ['name' => $name, 'link' => $child];
        }
        return $out;
    }

    private function resolveId(string $path): string
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            return $this->rootFolderId;
        }
        if (isset($this->pathIdCache[$path])) {
            return $this->pathIdCache[$path];
        }
        $curId = $this->rootFolderId;
        $curPath = '';
        foreach (explode('/', trim($path, '/')) as $seg) {
            $curPath .= '/' . $seg;
            if (isset($this->pathIdCache[$curPath])) {
                $curId = $this->pathIdCache[$curPath];
                continue;
            }
            $found = null;
            foreach ($this->decodedChildren($curId) as $entry) {
                if ($entry['name'] === $seg) {
                    $found = (string) ($entry['link']['LinkID'] ?? '');
                    break;
                }
            }
            if ($found === null || $found === '') {
                throw new \RuntimeException('object not found');
            }
            $this->pathIdCache[$curPath] = $found;
            $curId = $found;
        }
        return $curId;
    }

    private function clearCaches(): void
    {
        $this->pathIdCache = [];
        $this->linkKRCache = [];
        $this->linkCache = [];
    }

    // ------------------------------------------------------------------
    // Read
    // ------------------------------------------------------------------

    public function list(string $dir): array
    {
        $dir = Path::fixAndClean('/' . ltrim($dir, '/'));
        $folderId = $this->resolveId($dir);
        $out = [];
        foreach ($this->decodedChildren($folderId) as $entry) {
            $link = $entry['link'];
            $name = $entry['name'];
            $isFolder = (int) ($link['Type'] ?? 0) === 1;
            $modified = (int) ($link['ModifyTime'] ?? 0);
            $obj = new Obj();
            $obj->id = (string) ($link['LinkID'] ?? '');
            $obj->name = $name;
            $obj->isDir = $isFolder;
            $obj->size = $isFolder ? 0 : (int) ($link['Size'] ?? 0);
            $obj->modified = $modified;
            $obj->created = (int) ($link['CreateTime'] ?? $modified);
            $obj->path = Path::join($dir, $name);
            $obj->provider = 'ProtonDrive';
            $this->pathIdCache[$obj->path] = $obj->id;
            $out[] = $obj;
        }
        return $out;
    }

    public function exists(string $path): bool
    {
        try {
            $this->resolveId($path);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function get(string $path): Obj
    {
        $path = Path::fixAndClean('/' . ltrim($path, '/'));
        if ($path === '/') {
            $obj = Obj::dir('root', (int) ($this->storage['modified_ts'] ?? 0));
            $obj->id = $this->rootFolderId;
            $obj->path = '/';
            $obj->provider = 'ProtonDrive';
            return $obj;
        }
        $parent = Path::dir($path);
        $name = Path::base($path);
        $parentId = $this->resolveId($parent);
        foreach ($this->decodedChildren($parentId) as $entry) {
            if ($entry['name'] !== $name) {
                continue;
            }
            $link = $entry['link'];
            $isFolder = (int) ($link['Type'] ?? 0) === 1;
            $modified = (int) ($link['ModifyTime'] ?? 0);
            $obj = new Obj();
            $obj->id = (string) ($link['LinkID'] ?? '');
            $obj->name = $name;
            $obj->isDir = $isFolder;
            $obj->size = $isFolder ? 0 : (int) ($link['Size'] ?? 0);
            $obj->modified = $modified;
            $obj->created = (int) ($link['CreateTime'] ?? $modified);
            $obj->path = $path;
            $obj->provider = 'ProtonDrive';
            return $obj;
        }
        throw new \RuntimeException('object not found');
    }

    /** @return array<string,mixed> */
    private function getActiveRevision(string $linkID): array
    {
        $shareId = (string) ($this->mainShare['ShareID'] ?? '');
        $json = $this->apiRequest('GET', '/drive/shares/' . rawurlencode($shareId) . '/files/' . rawurlencode($linkID) . '/revisions');
        $revs = is_array($json['Revisions'] ?? null) ? $json['Revisions'] : [];
        foreach ($revs as $rev) {
            if (is_array($rev) && (int) ($rev['State'] ?? -1) === 1) {
                $rid = (string) ($rev['ID'] ?? '');
                $full = $this->apiRequest('GET', '/drive/shares/' . rawurlencode($shareId) . '/files/' . rawurlencode($linkID) . '/revisions/' . rawurlencode($rid));
                $revision = $this->unwrap($full, 'Revision');
                if (($revision['Blocks'] ?? []) === [] && isset($rev['Blocks'])) {
                    $revision['Blocks'] = $rev['Blocks'];
                }
                return $revision;
            }
        }
        throw new \RuntimeException('no active revision found');
    }

    public function link(string $path, Obj $file, array $args = []): array
    {
        $id = $file->id !== '' ? $file->id : $this->resolveId($path);
        $link = $this->getLink($id);
        if ((int) ($link['Type'] ?? 0) !== 2) {
            throw new \RuntimeException('not a file');
        }
        $nodeKR = $this->linkKR($id);
        $props = is_array($link['FileProperties'] ?? null) ? $link['FileProperties'] : [];
        $packet = base64_decode((string) ($props['ContentKeyPacket'] ?? ''), true);
        if ($packet === false) {
            throw new \RuntimeException('invalid ContentKeyPacket');
        }
        $session = ProtonDriveCrypto::decryptSessionKey($packet, $nodeKR);
        $sessionKey = $session['key'];
        $rev = $this->getActiveRevision($id);
        $size = (int) ($rev['Size'] ?? $link['Size'] ?? 0);
        $modified = (int) ($link['ModifyTime'] ?? 0);
        $xattr = (string) ($rev['XAttr'] ?? '');
        if ($xattr !== '') {
            try {
                $dec = ProtonDriveCrypto::decryptMessage($xattr, $nodeKR);
                $jx = json_decode($dec, true);
                if (is_array($jx)) {
                    $common = is_array($jx['Common'] ?? null) ? $jx['Common'] : $jx;
                    if (isset($common['Size'])) {
                        $size = (int) $common['Size'];
                    }
                    if (!empty($common['ModificationTime'])) {
                        $mt = Util::parseTime($common['ModificationTime']);
                        if ($mt > 0) {
                            $modified = $mt;
                        }
                    }
                }
            } catch (\Throwable) {
            }
        }
        $blocks = is_array($rev['Blocks'] ?? null) ? $rev['Blocks'] : [];
        usort($blocks, static fn ($a, $b): int => ((int) ($a['Index'] ?? 0)) <=> ((int) ($b['Index'] ?? 0)));
        $self = $this;
        return [
            'kind' => 'stream',
            'size' => $size,
            'stream' => static function (int $start, int $length, callable $emit) use ($self, $blocks, $sessionKey, $size): void {
                $start = max(0, $start);
                if ($length < 0 || $start + $length > $size) {
                    $length = $size - $start;
                }
                if ($length <= 0) {
                    return;
                }
                $end = $start + $length;
                $pos = 0;
                foreach ($blocks as $block) {
                    if (!is_array($block)) {
                        continue;
                    }
                    $bare = (string) ($block['BareURL'] ?? '');
                    $token = (string) ($block['Token'] ?? '');
                    if ($bare === '') {
                        continue;
                    }
                    $res = Http::request('GET', $bare, null, ['pm-storage-token' => $token], ['timeout' => 0]);
                    if ((int) $res['status'] >= 400) {
                        throw new \RuntimeException('failed to download block, status: ' . $res['status']);
                    }
                    $enc = (string) $res['body'];
                    $hash = (string) ($block['Hash'] ?? '');
                    if ($hash !== '' && base64_encode(hash('sha256', $enc, true)) !== $hash) {
                        throw new \RuntimeException('downloaded block hash mismatch');
                    }
                    $plain = ProtonDriveCrypto::decryptSymmetricMessage($enc, $sessionKey);
                    $blen = strlen($plain);
                    $bStart = $pos;
                    $pos += $blen;
                    if ($pos <= $start || $bStart >= $end) {
                        if ($pos >= $end) {
                            break;
                        }
                        continue;
                    }
                    $ovStart = max($bStart, $start);
                    $ovEnd = min($pos, $end);
                    if ($ovEnd > $ovStart) {
                        $emit(substr($plain, $ovStart - $bStart, $ovEnd - $ovStart));
                    }
                    if ($pos >= $end) {
                        break;
                    }
                }
            },
        ];
    }

    // ------------------------------------------------------------------
    // Write
    // ------------------------------------------------------------------

    public function makeDir(string $parentDir, string $name): void
    {
        $parentId = $this->resolveId($parentDir);
        $parentLink = $this->getLink($parentId);
        $parentKR = $this->linkKR($parentId);
        $passphrase = base64_encode(random_bytes(32));
        $kp = ProtonDriveCrypto::generateKeyPair($passphrase);
        $newKR = $kp['unlocked'];
        $nodePassEnc = ProtonDriveCrypto::encryptMessageToKeys($passphrase, ProtonDriveCrypto::publicKeys($parentKR));
        $nodePassSig = ProtonDriveCrypto::signDetached($passphrase, $this->defaultAddrKR);
        $hashKey = random_bytes(32);
        $nodeHashKeyEnc = ProtonDriveCrypto::encryptMessageToKeys($hashKey, ProtonDriveCrypto::publicKeys($newKR));
        $nameEnc = ProtonDriveCrypto::encryptMessageToKeys($name, ProtonDriveCrypto::publicKeys($parentKR));
        $parentHashKey = $this->folderHashKey($parentLink, $parentKR);
        $nameHash = hash_hmac('sha256', $name, $parentHashKey);
        $shareId = (string) $this->mainShare['ShareID'];
        $this->apiRequest('POST', '/drive/shares/' . rawurlencode($shareId) . '/folders', [
            'ParentLinkID' => $parentId,
            'Name' => $nameEnc,
            'Hash' => $nameHash,
            'NodeKey' => $kp['private'],
            'NodeHashKey' => $nodeHashKeyEnc,
            'NodePassphrase' => $nodePassEnc,
            'NodePassphraseSignature' => $nodePassSig,
            'SignatureAddress' => (string) ($this->mainShare['Creator'] ?? ''),
        ]);
        $this->clearCaches();
    }

    /** @param array<string,mixed> $srcLink */
    private function renameLink(array $srcLink, string $newName, string $parentId, array $parentKR): void
    {
        $parentLink = $this->getLink($parentId);
        $parentHashKey = $this->folderHashKey($parentLink, $parentKR);
        $nameEnc = ProtonDriveCrypto::encryptMessageToKeys($newName, ProtonDriveCrypto::publicKeys($parentKR));
        $hash = hash_hmac('sha256', $newName, $parentHashKey);
        $volumeId = (string) ($this->mainShare['VolumeID'] ?? '');
        $linkId = (string) ($srcLink['LinkID'] ?? '');
        $this->apiRequest('PUT', '/drive/v2/volumes/' . rawurlencode($volumeId) . '/links/' . rawurlencode($linkId) . '/rename', [
            'Name' => $nameEnc,
            'NameSignatureEmail' => (string) ($this->mainShare['Creator'] ?? ''),
            'Hash' => $hash,
            'OriginalHash' => (string) ($srcLink['Hash'] ?? ''),
        ]);
    }

    public function rename(string $path, string $newName): void
    {
        $srcId = $this->resolveId($path);
        $srcLink = $this->getLink($srcId);
        $parentId = (string) ($srcLink['ParentLinkID'] ?? '');
        if ($parentId === '' || $parentId === '0') {
            throw new \RuntimeException('cannot rename root folder');
        }
        $parentKR = $this->linkKR($parentId);
        $this->renameLink($srcLink, $newName, $parentId, $parentKR);
        $this->clearCaches();
    }

    public function move(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $srcId = $this->resolveId($srcPath);
        $dstId = $this->resolveId($dstDir);
        $srcLink = $this->getLink($srcId);
        $srcParentId = (string) ($srcLink['ParentLinkID'] ?? '');
        $name = $newName !== '' ? $newName : Path::base($srcPath);
        if ($srcParentId === $dstId) {
            $parentKR = $this->linkKR($dstId);
            $this->renameLink($srcLink, $name, $dstId, $parentKR);
            $this->clearCaches();
            return;
        }
        if ((int) ($srcLink['Type'] ?? 0) === 1) {
            $cur = $dstId;
            while ($cur !== '' && $cur !== $this->rootFolderId && $cur !== '0') {
                if ($cur === $srcId) {
                    throw new \RuntimeException('cannot move folder into itself or its subfolder');
                }
                $cur = (string) ($this->getLink($cur)['ParentLinkID'] ?? '');
            }
        }
        $srcParentKR = $this->linkKR($srcParentId);
        $dstParentKR = $this->linkKR($dstId);
        $passphrase = ProtonDriveCrypto::decryptMessage((string) ($srcLink['NodePassphrase'] ?? ''), $srcParentKR);
        $newPassEnc = ProtonDriveCrypto::encryptMessageToKeys($passphrase, ProtonDriveCrypto::publicKeys($dstParentKR));
        $dstParentLink = $this->getLink($dstId);
        $dstHashKey = $this->folderHashKey($dstParentLink, $dstParentKR);
        $nameEnc = ProtonDriveCrypto::encryptMessageToKeys($name, ProtonDriveCrypto::publicKeys($dstParentKR));
        $hash = hash_hmac('sha256', $name, $dstHashKey);
        $volumeId = (string) ($this->mainShare['VolumeID'] ?? '');
        $this->apiRequest('PUT', '/drive/v2/volumes/' . rawurlencode($volumeId) . '/links/' . rawurlencode($srcId) . '/move', [
            'ParentLinkID' => $dstId,
            'NodePassphrase' => $newPassEnc,
            'NodePassphraseSignature' => null,
            'Name' => $nameEnc,
            'NameSignatureEmail' => (string) ($this->mainShare['Creator'] ?? ''),
            'Hash' => $hash,
            'OriginalHash' => (string) ($srcLink['Hash'] ?? ''),
            'ContentHash' => null,
        ]);
        $this->clearCaches();
    }

    public function copy(string $srcPath, string $dstDir, string $newName): void
    {
        $srcPath = Path::fixAndClean('/' . ltrim($srcPath, '/'));
        $obj = $this->get($srcPath);
        if ($obj->isDir) {
            throw new \RuntimeException('directory copy not supported');
        }
        $link = $this->link($srcPath, $obj);
        $tmp = tempnam(sys_get_temp_dir(), 'olproton_');
        if ($tmp === false) {
            throw new \RuntimeException('failed to create temp file');
        }
        $fh = fopen($tmp, 'wb');
        if ($fh === false) {
            @unlink($tmp);
            throw new \RuntimeException('failed to create temp file');
        }
        try {
            $stream = $link['stream'];
            $stream(0, (int) $link['size'], static function (string $chunk) use ($fh): void {
                fwrite($fh, $chunk);
            });
        } finally {
            fclose($fh);
        }
        $name = $newName !== '' ? $newName : $obj->name;
        try {
            $this->put($dstDir, $name, $tmp, $obj->modified);
        } finally {
            @unlink($tmp);
        }
    }

    public function remove(string $path, bool $isDir): void
    {
        $id = $this->resolveId($path);
        $link = $this->getLink($id);
        $parentId = (string) ($link['ParentLinkID'] ?? '');
        if ($parentId === '' || $parentId === '0') {
            throw new \RuntimeException('cannot remove root folder');
        }
        $shareId = (string) ($this->mainShare['ShareID'] ?? '');
        $this->apiRequest('POST', '/drive/shares/' . rawurlencode($shareId) . '/folders/' . rawurlencode($parentId) . '/trash_multiple', [
            'LinkIDs' => [$id],
        ]);
        $this->clearCaches();
    }

    private function mimeOf(string $sourceFile, string $name): string
    {
        $ext = strtolower(Path::ext($name));
        $map = [
            'txt' => 'text/plain', 'html' => 'text/html', 'htm' => 'text/html', 'css' => 'text/css',
            'js' => 'application/javascript', 'json' => 'application/json', 'xml' => 'application/xml',
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
            'webp' => 'image/webp', 'svg' => 'image/svg+xml', 'pdf' => 'application/pdf',
            'zip' => 'application/zip', 'mp3' => 'audio/mpeg', 'mp4' => 'video/mp4',
        ];
        if (function_exists('finfo_open')) {
            $fi = @finfo_open(FILEINFO_MIME_TYPE);
            if ($fi !== false) {
                $det = @finfo_file($fi, $sourceFile);
                finfo_close($fi);
                if (is_string($det) && $det !== '') {
                    return $det;
                }
            }
        }
        return $map[$ext] ?? 'application/octet-stream';
    }

    public function put(string $dstDir, string $name, string $sourceFile, int $mtime): void
    {
        $parentId = $this->resolveId($dstDir);
        $parentLink = $this->getLink($parentId);
        $parentKR = $this->linkKR($parentId);
        $passphrase = base64_encode(random_bytes(32));
        $kp = ProtonDriveCrypto::generateKeyPair($passphrase);
        $newKR = $kp['unlocked'];
        $fileProps = is_array($parentLink['FolderProperties'] ?? null) ? $parentLink['FolderProperties'] : [];
        $nodePassEnc = ProtonDriveCrypto::encryptMessageToKeys($passphrase, ProtonDriveCrypto::publicKeys($parentKR));
        $nodePassSig = ProtonDriveCrypto::signDetached($passphrase, $this->defaultAddrKR);
        $nameEnc = ProtonDriveCrypto::encryptMessageToKeys($name, ProtonDriveCrypto::publicKeys($parentKR));
        $parentHashKey = $this->folderHashKey($parentLink, $parentKR);
        $nameHash = hash_hmac('sha256', $name, $parentHashKey);
        $sessionKey = random_bytes(32);
        $contentKeyPacket = ProtonDriveCrypto::encryptSessionKeyPacket($sessionKey, ProtonDriveCrypto::publicKeys($newKR));
        $contentKeySig = ProtonDriveCrypto::signDetached($sessionKey, $newKR);
        $mime = $this->mimeOf($sourceFile, $name);
        $shareId = (string) ($this->mainShare['ShareID'] ?? '');
        $res = $this->apiRequest('POST', '/drive/shares/' . rawurlencode($shareId) . '/files', [
            'ParentLinkID' => $parentId,
            'Name' => $nameEnc,
            'Hash' => $nameHash,
            'MIMEType' => $mime,
            'ContentKeyPacket' => base64_encode($contentKeyPacket),
            'ContentKeyPacketSignature' => $contentKeySig,
            'NodeKey' => $kp['private'],
            'NodePassphrase' => $nodePassEnc,
            'NodePassphraseSignature' => $nodePassSig,
            'SignatureAddress' => (string) ($this->mainShare['Creator'] ?? ''),
        ]);
        $created = $this->unwrap($res, 'File');
        $linkID = (string) ($created['ID'] ?? '');
        $revisionID = (string) ($created['RevisionID'] ?? '');
        if ($linkID === '' || $revisionID === '') {
            throw new \RuntimeException('failed to create file draft');
        }
        $fh = @fopen($sourceFile, 'rb');
        if ($fh === false) {
            throw new \RuntimeException('failed to open upload file');
        }
        $blockSize = 4 * 1024 * 1024;
        $blockSizes = [];
        $manifestData = '';
        $sha1 = hash_init('sha1');
        $totalSize = 0;
        $index = 1;
        try {
            while (!feof($fh)) {
                $plain = '';
                while (strlen($plain) < $blockSize && !feof($fh)) {
                    $chunk = fread($fh, $blockSize - strlen($plain));
                    if ($chunk === false) {
                        break;
                    }
                    if ($chunk === '') {
                        break;
                    }
                    $plain .= $chunk;
                }
                if ($plain === '') {
                    break;
                }
                $totalSize += strlen($plain);
                hash_update($sha1, $plain);
                $blockSizes[] = strlen($plain);
                $enc = ProtonDriveCrypto::encryptSymmetricMessage($plain, $sessionKey);
                $hashRaw = hash('sha256', $enc, true);
                $manifestData .= $hashRaw;
                $sigRaw = ProtonDriveCrypto::signDetachedRaw($plain, $this->defaultAddrKR);
                $encSig = ProtonDriveCrypto::encryptMessageToKeys($sigRaw, ProtonDriveCrypto::publicKeys($newKR));
                $blockInfo = [
                    'Index' => $index,
                    'Size' => strlen($enc),
                    'EncSignature' => $encSig,
                    'Hash' => base64_encode($hashRaw),
                ];
                $blockRes = $this->apiRequest('POST', '/drive/blocks', [
                    'AddressID' => (string) ($this->mainShare['AddressID'] ?? ''),
                    'ShareID' => $shareId,
                    'LinkID' => $linkID,
                    'RevisionID' => $revisionID,
                    'BlockList' => [$blockInfo],
                ]);
                $links = is_array($blockRes['UploadLinks'] ?? null) ? $blockRes['UploadLinks'] : [];
                if ($links === []) {
                    throw new \RuntimeException('failed to request block upload link');
                }
                $up = $links[0];
                $bare = (string) ($up['BareURL'] ?? '');
                $token = (string) ($up['Token'] ?? '');
                if (!class_exists('CURLStringFile')) {
                    throw new \RuntimeException('CURLStringFile is required for block upload');
                }
                $body = ['Block' => new \CURLStringFile($enc, 'blob', 'application/octet-stream')];
                $uRes = Http::request('POST', $bare, $body, [
                    'pm-storage-token' => $token,
                ], ['form' => true, 'timeout' => 0]);
                if ((int) $uRes['status'] >= 400) {
                    throw new \RuntimeException('block upload failed, status: ' . $uRes['status']);
                }
                $index++;
            }
        } finally {
            fclose($fh);
        }
        $xattrCommon = [
            'ModificationTime' => gmdate('Y-m-d\TH:i:sO', $mtime > 0 ? $mtime : time()),
            'Size' => $totalSize,
            'BlockSizes' => $blockSizes,
            'Digests' => ['SHA1' => hash_final($sha1)],
        ];
        $xattrJson = (string) json_encode(['Common' => $xattrCommon], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $xattrEnc = ProtonDriveCrypto::encryptMessageToKeys($xattrJson, ProtonDriveCrypto::publicKeys($newKR));
        $manifestSig = ProtonDriveCrypto::signDetached($manifestData, $this->defaultAddrKR);
        $this->apiRequest('PUT', '/drive/shares/' . rawurlencode($shareId) . '/files/' . rawurlencode($linkID) . '/revisions/' . rawurlencode($revisionID), [
            'ManifestSignature' => $manifestSig,
            'SignatureAddress' => (string) ($this->mainShare['Creator'] ?? ''),
            'XAttr' => $xattrEnc,
        ]);
        $this->clearCaches();
    }

    public function details(): ?array
    {
        try {
            $json = $this->apiRequest('GET', '/core/v4/users');
            $user = $this->unwrap($json, 'User');
        } catch (\Throwable) {
            return null;
        }
        $total = (int) ($user['MaxSpace'] ?? 0);
        $used = (int) ($user['UsedSpace'] ?? 0);
        return [
            'total_space' => $total,
            'used_space' => $used,
            'free_space' => $total > 0 ? max(0, $total - $used) : 0,
        ];
    }
}
