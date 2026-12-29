<?php

declare(strict_types=1);

namespace OpenList\Controller;

use OpenList\App;
use OpenList\Auth\Ldap;
use OpenList\Auth\Totp;
use OpenList\Auth\Users;
use OpenList\Fs\MediaExtraService;
use OpenList\Http\ApiException;
use OpenList\Http\Request;
use OpenList\Http\Response;
use OpenList\Support\QrCode;

final class AuthController
{
    private App $app;

    public function __construct(App $app)
    {
        $this->app = $app;
    }

    /** POST /api/auth/login (deprecated: password is sent in clear, hashed server side) */
    public function login(Request $request): Response
    {
        $username = $request->str('username');
        $password = $request->str('password');
        if ($username === '') {
            return Response::error('username is required', 400);
        }
        $hash = Users::staticHash($password);
        try {
            $data = $this->app->auth->loginHash($username, $hash, $request->str('otp_code'), $request->clientIp());
        } catch (ApiException $e) {
            return Response::error($e->getMessage(), $e->apiCode);
        }
        return Response::json($data);
    }

    /** POST /api/auth/login/hash: password is already StaticHash'ed by the client */
    public function loginHash(Request $request): Response
    {
        $username = $request->str('username');
        $password = $request->str('password');
        if ($username === '') {
            return Response::error('username is required', 400);
        }
        try {
            $data = $this->app->auth->loginHash($username, $password, $request->str('otp_code'), $request->clientIp());
        } catch (ApiException $e) {
            return Response::error($e->getMessage(), $e->apiCode);
        }
        return Response::json($data);
    }

    /** POST /api/auth/login/ldap */
    public function loginLdap(Request $request): Response
    {
        if (!$this->app->settings->getBool('ldap_login_enabled')) {
            return Response::error('ldap is not enabled', 403);
        }
        $ip = $request->clientIp();
        if ($this->app->auth->isLocked($ip)) {
            return Response::error(Users::TOO_MANY_ATTEMPTS, 429);
        }
        $username = $request->str('username');
        $password = $request->str('password');
        if ($username === '' || $password === '') {
            return Response::error('username and password are required', 400);
        }
        $user = $this->app->store->userByName($username);
        if ($user !== null && empty($user['allow_ldap'])) {
            return Response::error('login via ldap is not allowed', 403);
        }
        try {
            $ok = Ldap::authenticate(
                $this->app->settings->get('ldap_server'),
                $username,
                $password,
                $this->app->settings->get('ldap_manager_dn'),
                $this->app->settings->get('ldap_manager_password'),
                $this->app->settings->get('ldap_user_search_base'),
                $this->app->settings->get('ldap_user_search_filter', '(uid=%s)'),
                $this->app->settings->getBool('ldap_start_tls'),
                $this->app->settings->getBool('ldap_skip_tls_verify')
            );
        } catch (\Throwable $e) {
            return Response::error('ldap error: ' . $e->getMessage(), 500);
        }
        if (!$ok) {
            $this->app->auth->recordFailure($ip);
            return Response::error(Users::INVALID_USERNAME_OR_PASSWORD, 400);
        }
        if ($user === null) {
            $perm = (int) $this->app->settings->get('ldap_default_permission', '0');
            $dir = $this->app->settings->get('ldap_default_dir', '/');
            $newUser = [
                'username' => $username,
                'base_path' => $dir !== '' ? $dir : '/',
                'role' => Users::ROLE_GENERAL,
                'disabled' => false,
                'permission' => $perm,
                'otp_secret' => '',
                'sso_id' => '',
                'authn' => '[]',
                'allow_ldap' => true,
            ];
            Users::setPassword($newUser, bin2hex(random_bytes(16)));
            $this->app->store->createUser($newUser);
            $user = $this->app->store->userByName($username);
            if ($user === null) {
                return Response::error('failed to register ldap user', 400);
            }
        }
        $this->app->auth->clearFailures($ip);
        $token = $this->app->auth->generateToken($user);
        return Response::json(['token' => $token]);
    }

    private function ssoStateFile(): string
    {
        return $this->app->config->dataDir . DIRECTORY_SEPARATOR . 'sso_states.json';
    }

    /** @return array<string,array<string,mixed>> */
    private function ssoStates(): array
    {
        $f = $this->ssoStateFile();
        $d = is_file($f) ? json_decode((string) @file_get_contents($f), true) : [];
        if (!is_array($d)) {
            $d = [];
        }
        $now = time();
        foreach ($d as $k => $v) {
            if (!is_array($v) || (int) ($v['expires'] ?? 0) < $now) {
                unset($d[$k]);
            }
        }
        return $d;
    }

    private function ssoSaveStates(array $states): void
    {
        @file_put_contents($this->ssoStateFile(), json_encode($states, JSON_UNESCAPED_SLASHES));
    }

    /** @return array{status:int,json:mixed,headers:array<string,string>} */
    private function ssoHttp(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        $ch = curl_init($url);
        $rh = [];
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$rh): int {
                $p = strpos($line, ':');
                if ($p !== false) {
                    $rh[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $out = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($out === false) {
            throw new \RuntimeException('SSO request failed: ' . $err);
        }
        return ['status' => $status, 'json' => json_decode((string) $out, true), 'headers' => $rh, 'body' => (string) $out];
    }

    /** @return array<string,mixed> */
    private function ssoDiscovery(?string $endpoint = null): array
    {
        $endpoint = rtrim($endpoint ?? $this->app->settings->get('sso_endpoint_name'), '/');
        if ($endpoint === '') {
            throw new \RuntimeException('sso_endpoint_name is empty');
        }
        $res = $this->ssoHttp('GET', $endpoint . '/.well-known/openid-configuration', ['Accept: application/json']);
        $json = is_array($res['json']) ? $res['json'] : [];
        foreach (['authorization_endpoint', 'token_endpoint', 'userinfo_endpoint'] as $k) {
            if (empty($json[$k])) {
                throw new \RuntimeException('invalid OIDC discovery document: missing ' . $k);
            }
        }
        return $json;
    }

    private function ssoPlatform(): string
    {
        return strtolower(trim($this->app->settings->get('sso_login_platform')));
    }

    private function ssoCookieHeader(string $value, int $maxAge): string
    {
        $secure = str_starts_with($this->app->config->siteUrl(), 'https://') ? '; Secure' : '';
        return 'openlist_sso_binding=' . rawurlencode($value) . '; Path=/api; Max-Age=' . $maxAge . '; HttpOnly; SameSite=Lax' . $secure;
    }

    private function ssoSessionDigest(string $session): string
    {
        return \OpenList\Auth\Jwt::b64UrlEncode(hash('sha256', $session, true));
    }

    /** @return array<string,mixed> */
    private function ssoBindingToken(Request $request, string $purpose, string $session, string $ssoId = ''): array
    {
        $now = time();
        $claims = [
            'purpose' => $purpose,
            'method' => 'get_sso_id',
            'session_digest' => $this->ssoSessionDigest($session),
            'exp' => $now + 300,
            'iat' => $now,
            'nbf' => $now,
        ];
        if ($ssoId !== '') {
            $claims['sso_id'] = $ssoId;
        }
        return ['token' => \OpenList\Auth\Jwt::encode($claims, $this->app->config->jwtSecret()), 'claims' => $claims];
    }

    /** @return array<string,mixed> */
    private function ssoParseBindingToken(Request $request, string $token, string $purpose): array
    {
        $claims = \OpenList\Auth\Jwt::decode($token, $this->app->config->jwtSecret());
        $session = $request->cookie('openlist_sso_binding');
        if (($claims['method'] ?? '') !== 'get_sso_id'
            || ($claims['purpose'] ?? '') !== $purpose
            || !isset($claims['session_digest'])
            || strlen((string) $claims['session_digest']) !== 43
            || $session === ''
            || !hash_equals($this->ssoSessionDigest($session), (string) $claims['session_digest'])) {
            throw new \RuntimeException('invalid SSO binding token');
        }
        $sid = (string) ($claims['sso_id'] ?? '');
        if ($purpose === 'sso_binding_state' && $sid !== '') {
            throw new \RuntimeException('invalid SSO binding token payload');
        }
        if ($purpose === 'sso_binding_proof' && $sid === '') {
            throw new \RuntimeException('invalid SSO binding token payload');
        }
        return $claims;
    }

    private function ssoTargetOrigin(Request $request): string
    {
        $configured = trim($this->app->settings->get('sso_postmessage_origin'));
        $src = $configured !== '' ? $configured : $this->app->apiUrl($request);
        $p = parse_url($src);
        if (!is_array($p) || empty($p['scheme']) || empty($p['host'])) {
            return '/';
        }
        return strtolower((string) $p['scheme']) . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    }

    /** @param array<string,mixed> $payload */
    private function ssoPostMessage(Request $request, array $payload): Response
    {
        $origin = $this->ssoTargetOrigin($request);
        $html = '<!DOCTYPE html><html><head></head><body><script>if (window.opener) { window.opener.postMessage('
            . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ', '
            . json_encode($origin, JSON_UNESCAPED_SLASHES) . ') } window.close()</script></body></html>';
        return Response::raw($html, 'text/html; charset=utf-8');
    }

    private function ssoUserBySsoId(string $ssoId): ?array
    {
        if ($ssoId === '') {
            return null;
        }
        [$rows] = $this->app->store->users(1, 100000);
        foreach ($rows as $row) {
            if ((string) ($row['sso_id'] ?? '') === $ssoId) {
                return $row;
            }
        }
        return null;
    }

    private function ssoFindOrCreateUser(string $ssoId, string $username): array
    {
        $user = $this->ssoUserBySsoId($ssoId);
        if ($user !== null) {
            if (!empty($user['disabled'])) {
                throw new \RuntimeException('user is disabled');
            }
            return $user;
        }
        if ($username === '') {
            throw new \RuntimeException('cannot get username from SSO provider');
        }
        $existing = $this->app->store->userByName($username);
        if ($existing !== null) {
            if ((string) ($existing['sso_id'] ?? '') !== '' && (string) $existing['sso_id'] !== $ssoId) {
                throw new \RuntimeException('username already bound to another SSO account');
            }
            $existing['sso_id'] = $ssoId;
            $this->app->store->updateUser($existing);
            return $existing;
        }
        if (!$this->app->settings->getBool('sso_auto_register')) {
            throw new \RuntimeException('SSO user not registered (enable sso_auto_register)');
        }
        $dir = $this->app->settings->get('sso_default_dir', '/');
        $perm = $this->app->settings->getInt('sso_default_permission', 0);
        $newUser = [
            'username' => $username,
            'base_path' => $dir !== '' ? $dir : '/',
            'role' => Users::ROLE_GENERAL,
            'disabled' => false,
            'permission' => $perm,
            'otp_secret' => '',
            'sso_id' => $ssoId,
            'authn' => '[]',
            'allow_ldap' => true,
        ];
        Users::setPassword($newUser, bin2hex(random_bytes(16)));
        $this->app->store->createUser($newUser);
        $created = $this->app->store->userByName($username);
        if ($created === null) {
            throw new \RuntimeException('failed to create SSO user');
        }
        return $created;
    }

    /**
     * Exchange the callback code and return [ssoId, username].
     *
     * @param array<string,mixed> $entry
     * @return array{0:string,1:string}
     */
    private function ssoExchange(Request $request, array $entry, string $code, string $redirect): array
    {
        $platform = (string) ($entry['platform'] ?? 'oidc');
        $clientId = $this->app->settings->get('sso_client_id');
        $clientSecret = $this->app->settings->get('sso_client_secret');
        if ($platform === 'github') {
            $base = rtrim((string) ($entry['discovery_base'] ?? ''), '/');
            $form = http_build_query([
                'client_id' => $clientId, 'client_secret' => $clientSecret,
                'code' => $code, 'redirect_uri' => $redirect,
            ], '', '&', PHP_QUERY_RFC3986);
            $tok = $this->ssoHttp('POST', $base . '/login/oauth/access_token', ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], $form);
            $access = (string) ($tok['json']['access_token'] ?? '');
            if ($access === '') {
                throw new \RuntimeException('token exchange failed');
            }
            $override = trim($this->app->settings->get('sso_endpoint_name'));
            $userUrl = $override !== '' ? $base . '/api/user' : 'https://api.github.com/user';
            $info = $this->ssoHttp('GET', $userUrl, ['Authorization: Bearer ' . $access, 'Accept: application/json', 'User-Agent: OpenList-PHP']);
            $u = is_array($info['json']) ? $info['json'] : [];
            $sub = trim((string) ($u['id'] ?? ''));
            if ($sub === '') {
                throw new \RuntimeException('userinfo missing id');
            }
            return [$sub, (string) ($u['login'] ?? ($u['name'] ?? 'github_' . $sub))];
        }
        if ($platform === 'dingtalk') {
            $base = rtrim((string) ($entry['discovery_base'] ?? ''), '/');
            $payload = json_encode(['clientId' => $clientId, 'clientSecret' => $clientSecret, 'code' => $code, 'grantType' => 'authorization_code']);
            $tok = $this->ssoHttp('POST', $base . '/v1.0/oauth2/userAccessToken', ['Content-Type: application/json', 'Accept: application/json'], (string) $payload);
            $access = (string) ($tok['json']['accessToken'] ?? '');
            if ($access === '') {
                throw new \RuntimeException('token exchange failed');
            }
            $info = $this->ssoHttp('GET', $base . '/v1.0/contact/users/me', ['x-acs-dingtalk-access-token: ' . $access, 'Accept: application/json']);
            $u = is_array($info['json']) ? $info['json'] : [];
            $sub = trim((string) ($u['unionId'] ?? ''));
            if ($sub === '') {
                throw new \RuntimeException('userinfo missing unionId');
            }
            return [$sub, (string) ($u['nick'] ?? '')];
        }
        if ($platform === 'feishu') {
            $base = rtrim((string) ($entry['discovery_base'] ?? ''), '/');
            $form = http_build_query([
                'grant_type' => 'authorization_code', 'client_id' => $clientId, 'client_secret' => $clientSecret,
                'code' => $code, 'redirect_uri' => $redirect,
            ], '', '&', PHP_QUERY_RFC3986);
            $tok = $this->ssoHttp('POST', $base . '/oauth/v3/token', ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], $form);
            $access = (string) ($tok['json']['access_token'] ?? '');
            if ($access === '') {
                throw new \RuntimeException('token exchange failed');
            }
            $info = $this->ssoHttp('GET', $base . '/open-apis/authen/v1/user_info', ['Authorization: Bearer ' . $access, 'Accept: application/json']);
            $u = is_array($info['json']) ? $info['json'] : [];
            $d = is_array($u['data'] ?? null) ? $u['data'] : $u;
            $sub = trim((string) ($d['open_id'] ?? ''));
            if ($sub === '') {
                throw new \RuntimeException('userinfo missing open_id');
            }
            return [$sub, (string) ($d['name'] ?? '')];
        }
        if ($platform === 'casdoor') {
            $base = rtrim((string) ($entry['discovery_base'] ?? ''), '/');
            $form = http_build_query([
                'grant_type' => 'authorization_code', 'client_id' => $clientId, 'client_secret' => $clientSecret,
                'code' => $code, 'redirect_uri' => $redirect, 'scope' => 'profile',
            ], '', '&', PHP_QUERY_RFC3986);
            $tok = $this->ssoHttp('POST', $base . '/api/login/oauth/access_token', ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], $form);
            $access = (string) ($tok['json']['access_token'] ?? '');
            if ($access === '') {
                throw new \RuntimeException('token exchange failed');
            }
            $info = $this->ssoHttp('GET', $base . '/api/userinfo', ['Authorization: Bearer ' . $access, 'Accept: application/json']);
            $u = is_array($info['json']) ? $info['json'] : [];
            $sub = trim((string) ($u['sub'] ?? ''));
            if ($sub === '') {
                throw new \RuntimeException('userinfo missing sub');
            }
            return [$sub, (string) ($u['preferred_username'] ?? ($u['name'] ?? ''))];
        }
        // OIDC / Google / Microsoft discovery flow.
        $disc = $this->ssoDiscovery((string) ($entry['discovery_base'] ?? ''));
        $scopes = ['openid', 'profile'];
        $extra = trim($this->app->settings->get('sso_extra_scopes'));
        if ($extra !== '') {
            foreach (preg_split('/\s+/', $extra) ?: [] as $s) {
                if ($s !== '') {
                    $scopes[] = $s;
                }
            }
        }
        $form = http_build_query([
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirect,
            'client_id' => $clientId, 'client_secret' => $clientSecret,
        ], '', '&', PHP_QUERY_RFC3986);
        $tok = $this->ssoHttp('POST', $disc['token_endpoint'], ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], $form);
        $access = (string) ($tok['json']['access_token'] ?? '');
        if ($access === '') {
            throw new \RuntimeException('token exchange failed');
        }
        $idToken = trim((string) ($tok['json']['id_token'] ?? ''));
        if ($idToken !== '') {
            $this->ssoVerifyIdToken($idToken, $clientId, $clientSecret, $disc);
        }
        $info = $this->ssoHttp('GET', $disc['userinfo_endpoint'], ['Authorization: Bearer ' . $access, 'Accept: application/json']);
        $u = is_array($info['json']) ? $info['json'] : [];
        $sub = trim((string) ($u['sub'] ?? ($u['id'] ?? '')));
        if ($sub === '') {
            throw new \RuntimeException('userinfo missing sub');
        }
        $usernameKey = trim($this->app->settings->get('sso_oidc_username_key', 'name'));
        if ($usernameKey === '') {
            $usernameKey = 'name';
        }
        $uname = trim((string) ($u[$usernameKey] ?? ''));
        if ($uname === '') {
            // Existing deployments/tests rely on these fallbacks.
            $uname = trim((string) ($u['preferred_username'] ?? ($u['username'] ?? ($u['name'] ?? ($u['email'] ?? $sub)))));
        }
        if (str_contains($uname, '@')) {
            $uname = explode('@', $uname, 2)[0];
        }
        return [$sub, $uname];
    }

    /**
     * Verify an OIDC id_token when the provider returns one. Supports HS256/384/512
     * with the client secret and RS/ES algorithms via sso_jwt_public_key (PEM or
     * JWKS JSON) or the provider's jwks_uri. Validates exp/nbf/aud/iss.
     *
     * @param array<string,mixed> $disc
     * @return array<string,mixed> claims
     */
    private function ssoVerifyIdToken(string $idToken, string $clientId, string $clientSecret, array $disc): array
    {
        $parts = explode('.', $idToken);
        if (count($parts) !== 3) {
            throw new \RuntimeException('malformed id_token');
        }
        $decode = static function (string $b64): string {
            $pad = strlen($b64) % 4;
            $raw = base64_decode(strtr($b64 . ($pad > 0 ? str_repeat('=', 4 - $pad) : ''), '-_', '+/'), true);
            if ($raw === false) {
                throw new \RuntimeException('malformed id_token encoding');
            }
            return $raw;
        };
        $header = json_decode($decode($parts[0]), true);
        $claims = json_decode($decode($parts[1]), true);
        if (!is_array($header) || !is_array($claims)) {
            throw new \RuntimeException('malformed id_token JSON');
        }
        $alg = strtoupper((string) ($header['alg'] ?? ''));
        $sig = $decode($parts[2]);
        $signingInput = $parts[0] . '.' . $parts[1];
        if ($alg === '') {
            throw new \RuntimeException('id_token alg missing');
        }
        $hmac = ['HS256' => 'sha256', 'HS384' => 'sha384', 'HS512' => 'sha512'];
        if (isset($hmac[$alg])) {
            $expected = hash_hmac($hmac[$alg], $signingInput, $clientSecret, true);
            if (!hash_equals($expected, $sig)) {
                throw new \RuntimeException('id_token signature invalid');
            }
        } else {
            $publicKey = $this->ssoResolveIdTokenKey($header, $disc);
            if ($publicKey === null) {
                throw new \RuntimeException('id_token verification key not found');
            }
            $opensslAlg = match ($alg) {
                'RS256', 'ES256' => OPENSSL_ALGO_SHA256,
                'RS384', 'ES384' => OPENSSL_ALGO_SHA384,
                'RS512', 'ES512' => OPENSSL_ALGO_SHA512,
                default => throw new \RuntimeException('unsupported id_token alg: ' . $alg),
            };
            $ok = @openssl_verify($signingInput, $sig, $publicKey, $opensslAlg);
            if ($ok !== 1) {
                throw new \RuntimeException('id_token signature invalid');
            }
        }
        $now = time();
        if (isset($claims['exp']) && $now > (int) $claims['exp'] + 60) {
            throw new \RuntimeException('id_token expired');
        }
        if (isset($claims['nbf']) && $now + 60 < (int) $claims['nbf']) {
            throw new \RuntimeException('id_token not active yet');
        }
        if (isset($claims['aud'])) {
            $aud = $claims['aud'];
            $okAud = is_array($aud) ? in_array($clientId, array_map('strval', $aud), true) : (string) $aud === $clientId;
            if (!$okAud) {
                throw new \RuntimeException('id_token audience mismatch');
            }
        }
        if (!empty($disc['issuer']) && !empty($claims['iss'])) {
            if (rtrim((string) $claims['iss'], '/') !== rtrim((string) $disc['issuer'], '/')) {
                throw new \RuntimeException('id_token issuer mismatch');
            }
        }
        return $claims;
    }

    /** @param array<string,mixed> $header @param array<string,mixed> $disc */
    private function ssoResolveIdTokenKey(array $header, array $disc): ?string
    {
        $configured = trim($this->app->settings->get('sso_jwt_public_key', ''));
        $keys = null;
        if ($configured !== '') {
            $j = str_starts_with(ltrim($configured), '{') ? json_decode($configured, true) : null;
            if (is_array($j)) {
                $keys = is_array($j['keys'] ?? null) ? $j['keys'] : [];
            } elseif (str_contains($configured, 'BEGIN PUBLIC KEY')) {
                return $configured;
            }
        }
        if ($keys === null) {
            $jwksUri = (string) ($disc['jwks_uri'] ?? '');
            if ($jwksUri === '') {
                return null;
            }
            try {
                $res = $this->ssoHttp('GET', $jwksUri, ['Accept: application/json']);
            } catch (\Throwable) {
                return null;
            }
            $j = is_array($res['json']) ? $res['json'] : [];
            $keys = is_array($j['keys'] ?? null) ? $j['keys'] : [];
        }
        $kid = (string) ($header['kid'] ?? '');
        foreach ($keys as $k) {
            if (!is_array($k)) {
                continue;
            }
            if ($kid !== '' && isset($k['kid']) && (string) $k['kid'] !== $kid) {
                continue;
            }
            try {
                return $this->ssoJwkToPem($k);
            } catch (\Throwable) {
                continue;
            }
        }
        return null;
    }

    /** @param array<string,mixed> $jwk */
    private function ssoJwkToPem(array $jwk): string
    {
        $kty = (string) ($jwk['kty'] ?? '');
        $b64u = static function (string $s): string {
            $pad = strlen($s) % 4;
            $r = base64_decode(strtr($s . ($pad > 0 ? str_repeat('=', 4 - $pad) : ''), '-_', '+/'), true);
            if ($r === false) {
                throw new \RuntimeException('invalid base64url');
            }
            return $r;
        };
        if ($kty === 'RSA') {
            $n = $b64u((string) ($jwk['n'] ?? ''));
            $e = $b64u((string) ($jwk['e'] ?? ''));
            $derInt = static function (string $v): string {
                $v = ltrim($v, "\0");
                if ($v === '' || (ord($v[0]) & 0x80)) {
                    $v = "\0" . $v;
                }
                return "\x02" . self::ssoDerLen(strlen($v)) . $v;
            };
            $rsaKey = $derInt($n) . $derInt($e);
            $rsaPub = "\x30" . self::ssoDerLen(strlen($rsaKey)) . $rsaKey;
            $algId = "\x30\x0d\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00";
            $bit = "\x03" . self::ssoDerLen(strlen($rsaPub) + 1) . "\x00" . $rsaPub;
            $spki = "\x30" . self::ssoDerLen(strlen($algId . $bit)) . $algId . $bit;
            return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
        }
        if ($kty === 'EC') {
            $crv = (string) ($jwk['crv'] ?? '');
            $prefixes = [
                'P-256' => ['3059301306072a8648ce3d020106082a8648ce3d030107034200', 32],
                'P-384' => ['3076301006072a8648ce3d020106052b81040022036200', 48],
                'P-521' => ['30819b301006072a8648ce3d020106052b8104002303818600', 66],
            ];
            if (!isset($prefixes[$crv])) {
                throw new \RuntimeException('unsupported EC curve');
            }
            $x = $b64u((string) ($jwk['x'] ?? ''));
            $y = $b64u((string) ($jwk['y'] ?? ''));
            if (strlen($x) !== $prefixes[$crv][1] || strlen($y) !== $prefixes[$crv][1]) {
                throw new \RuntimeException('invalid EC coordinates');
            }
            $der = hex2bin($prefixes[$crv][0]) . "\x04" . $x . $y;
            return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        }
        throw new \RuntimeException('unsupported JWK type');
    }

    private static function ssoDerLen(int $len): string
    {
        if ($len < 128) {
            return chr($len);
        }
        $b = '';
        while ($len > 0) {
            $b = chr($len & 0xFF) . $b;
            $len >>= 8;
        }
        return chr(0x80 | strlen($b)) . $b;
    }

    /** Normalize a username the same way the original handler does. */
    private function ssoNormalizeUsername(string $name): string
    {
        $name = trim($name);
        if (str_contains($name, '@')) {
            $name = explode('@', $name, 2)[0];
        }
        $name = preg_replace('/[^A-Za-z0-9_.-]/', '_', $name) ?? 'sso_user';
        return $name !== '' ? $name : 'sso_user';
    }

    /** GET /api/auth/sso?method=login */
    public function ssoRedirect(Request $request): Response
    {
        if (!$this->app->settings->getBool('sso_login_enabled')) {
            return Response::error('Single sign-on is not enabled', 403);
        }
        $method = $request->str('method');
        if ($method === '') {
            return Response::error('no method provided', 400);
        }
        $platform = $this->ssoPlatform();
        $compat = $this->app->settings->getBool('sso_compatibility_mode');
        $baseUrl = $this->app->apiUrl($request);
        $redirect = $baseUrl . ($compat ? '/api/auth/' . rawurlencode($method) : '/api/auth/sso_callback?method=' . rawurlencode($method));
        $isBinding = $method === 'get_sso_id';
        $bindingCookie = '';
        if ($isBinding) {
            $session = bin2hex(random_bytes(16));
            $bindingCookie = $this->ssoCookieHeader($session, 3300);
            $state = $this->ssoBindingToken($request, 'sso_binding_state', $session)['token'];
        } else {
            $state = bin2hex(random_bytes(8));
        }
        $endpoint = rtrim($this->app->settings->get('sso_endpoint_name'), '/');
        $entry = [
            'expires' => time() + 300, 'client_id' => $this->app->settings->get('sso_client_id'),
            'method' => $method, 'ip' => $request->clientIp(), 'platform' => $platform,
            'compat' => $compat, 'discovery_base' => $endpoint,
        ];
        $authUrl = '';
        $params = [
            'response_type' => 'code', 'redirect_uri' => $redirect,
            'client_id' => $this->app->settings->get('sso_client_id'), 'state' => $state,
        ];
        if ($platform === 'github') {
            $base = $endpoint !== '' ? $endpoint : 'https://github.com';
            $entry['discovery_base'] = $base;
            $params['scope'] = 'read:user';
            $authUrl = $base . '/login/oauth/authorize?';
        } elseif ($platform === 'dingtalk') {
            $base = $endpoint !== '' ? $endpoint : 'https://login.dingtalk.com';
            $entry['discovery_base'] = $base;
            $params['scope'] = 'openid';
            $params['prompt'] = 'consent';
            $authUrl = $base . '/oauth2/auth?';
        } elseif ($platform === 'feishu') {
            $base = $endpoint !== '' ? $endpoint : 'https://accounts.feishu.cn';
            $entry['discovery_base'] = $base;
            $authUrl = $base . '/open-apis/authen/v1/authorize?';
        } elseif ($platform === 'casdoor') {
            if ($endpoint === '') {
                return Response::error('sso_endpoint_name is required for Casdoor', 400);
            }
            $entry['discovery_base'] = $endpoint;
            $params['scope'] = 'profile';
            $authUrl = $endpoint . '/login/oauth/authorize?';
        } elseif (in_array($platform, ['oidc', 'google', 'microsoft'], true)) {
            $discoveryBase = $endpoint;
            if ($platform === 'google' && $discoveryBase === '') {
                $discoveryBase = 'https://accounts.google.com';
            } elseif ($platform === 'microsoft' && $discoveryBase === '') {
                $discoveryBase = 'https://login.microsoftonline.com/common/v2.0';
            }
            $entry['discovery_base'] = $discoveryBase;
            $entry['platform'] = 'oidc';
            $scopes = 'openid profile';
            $extra = trim($this->app->settings->get('sso_extra_scopes'));
            if ($extra !== '') {
                $scopes .= ' ' . $extra;
            }
            $params['scope'] = $scopes;
            try {
                $disc = $this->ssoDiscovery($discoveryBase);
            } catch (\Throwable $e) {
                return Response::error($e->getMessage(), 500);
            }
            $states = $this->ssoStates();
            $states[$state] = $entry;
            $this->ssoSaveStates($states);
            $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
            $resp = Response::redirect($disc['authorization_endpoint'] . (str_contains($disc['authorization_endpoint'], '?') ? '&' : '?') . $query, 302);
            if ($bindingCookie !== '') {
                $resp->withHeader('Set-Cookie', $bindingCookie);
            }
            return $resp;
        } else {
            return Response::error('invalid platform', 400);
        }
        $states = $this->ssoStates();
        $states[$state] = $entry;
        $this->ssoSaveStates($states);
        $resp = Response::redirect($authUrl . http_build_query($params, '', '&', PHP_QUERY_RFC3986), 302);
        if ($bindingCookie !== '') {
            $resp->withHeader('Set-Cookie', $bindingCookie);
        }
        return $resp;
    }

    /** GET /api/auth/sso_callback?method=login&code=...&state=... */
    public function ssoCallback(Request $request): Response
    {
        if (!$this->app->settings->getBool('sso_login_enabled')) {
            return Response::error('Single sign-on is not enabled', 403);
        }
        $method = $request->str('method');
        if ($method === '') {
            $method = basename($request->path);
        }
        $state = $request->str('state');
        $code = $request->str('code', $request->str('authCode'));
        if ($state === '' || $code === '') {
            return Response::error('missing state or code', 400);
        }
        $states = $this->ssoStates();
        $entry = $states[$state] ?? null;
        unset($states[$state]);
        $this->ssoSaveStates($states);
        if ($method === 'get_sso_id') {
            try {
                $this->ssoParseBindingToken($request, $state, 'sso_binding_state');
            } catch (\Throwable) {
                return Response::error('incorrect or expired state parameter', 400);
            }
            if (!is_array($entry)) {
                return Response::error('invalid or expired state', 400);
            }
        } else {
            if (!is_array($entry)) {
                return Response::error('invalid or expired state', 400);
            }
            if ((string) ($entry['ip'] ?? '') !== '' && (string) $entry['ip'] !== $request->clientIp()) {
                return Response::error('incorrect or expired state parameter', 400);
            }
        }
        $entry['method'] = $method;
        if (strtolower((string) ($entry['platform'] ?? '')) === 'dingtalk') {
            $code = $request->str('authCode');
        }
        if ($code === '') {
            return Response::error('No code provided', 400);
        }
        $compat = !empty($entry['compat']);
        $baseUrl = $this->app->apiUrl($request);
        $redirect = $baseUrl . ($compat ? '/api/auth/' . rawurlencode($method) : '/api/auth/sso_callback?method=' . rawurlencode($method));
        try {
            [$sub, $rawUsername] = $this->ssoExchange($request, $entry, $code, $redirect);
        } catch (\Throwable $e) {
            return Response::error($e->getMessage(), 400);
        }
        $username = $this->ssoNormalizeUsername($rawUsername !== '' ? $rawUsername : $sub);
        if ($method === 'get_sso_id') {
            try {
                $proof = $this->ssoBindingToken($request, 'sso_binding_proof', $request->cookie('openlist_sso_binding'), $sub)['token'];
            } catch (\Throwable $e) {
                return Response::error($e->getMessage(), 500);
            }
            if ($compat) {
                return Response::redirect($baseUrl . '/@manage?sso_id=' . rawurlencode($proof), 302);
            }
            return $this->ssoPostMessage($request, ['sso_id' => $proof]);
        }
        try {
            $user = $this->ssoFindOrCreateUser($sub, $username);
        } catch (\Throwable $e) {
            return Response::error($e->getMessage(), 400);
        }
        $token = $this->app->auth->generateToken($user);
        if ($method === 'sso_get_token') {
            if ($compat) {
                return Response::redirect($baseUrl . '/@login?token=' . rawurlencode($token), 302);
            }
            return $this->ssoPostMessage($request, ['token' => $token]);
        }
        if ($compat) {
            return Response::redirect($baseUrl . '/@login?token=' . rawurlencode($token), 302);
        }
        return $this->ssoPostMessage($request, [
            'token' => $token, 'username' => (string) $user['username'], 'sso_id' => $sub, 'method' => $method,
        ]);
    }

    public function logout(Request $request): Response
    {
        $this->app->auth->invalidateToken($request->bearerToken());
        return Response::json(null);
    }

    public function me(Request $request): Response
    {
        $user = $this->app->user;
        return Response::json(Users::toApi($user, true));
    }

    /** GET /api/auth/2fa/generate: returns a fresh TOTP secret + QR code (not saved yet). */
    public function generate2fa(Request $request): Response
    {
        $user = $this->app->user;
        if (Users::isGuest($user)) {
            return Response::error('Guest user can not generate 2FA code', 403);
        }
        $secret = Totp::generateSecret();
        $url = Totp::otpauthUrl($secret, (string) $user['username']);
        return Response::json(['qr' => QrCode::svgDataUrl($url), 'secret' => $secret]);
    }

    /** POST /api/auth/2fa/verify: validates a code and persists the secret on the user. */
    public function verify2fa(Request $request): Response
    {
        $user = $this->app->user;
        if (Users::isGuest($user)) {
            return Response::error('Guest user can not generate 2FA code', 403);
        }
        $code = $request->str('code');
        $secret = $request->str('secret');
        if ($code === '' || $secret === '') {
            return Response::error('code and secret are required', 400);
        }
        if (!Totp::validate($secret, $code)) {
            return Response::error(Users::INVALID_2FA_CODE, 400);
        }
        $user['otp_secret'] = $secret;
        $this->app->store->updateUser($user);
        return Response::json(null);
    }

    /** GET /api/me/sshkey/list */
    public function sshkeyList(Request $request): Response
    {
        $user = $this->app->user;
        if ($user === null || Users::isGuest($user)) {
            return Response::error('user invalid', 401);
        }
        $extra = new MediaExtraService($this->app);
        return Response::json($extra->sshKeys((int) $user['id'], $request->int('page', 1), $request->int('per_page', 0)));
    }

    /** POST /api/me/sshkey/add */
    public function sshkeyAdd(Request $request): Response
    {
        $user = $this->app->user;
        if ($user === null || Users::isGuest($user)) {
            return Response::error('user invalid', 401);
        }
        $title = $request->str('title');
        $key = $request->str('key', $request->str('key_str'));
        if ($title === '' || $key === '') {
            return Response::error('request invalid', 400);
        }
        try {
            (new MediaExtraService($this->app))->addSshKey((int) $user['id'], $title, $key);
        } catch (\Throwable $e) {
            return Response::error($e->getMessage(), 400);
        }
        return Response::json(null);
    }

    /** POST /api/me/sshkey/delete?id= */
    public function sshkeyDelete(Request $request): Response
    {
        $user = $this->app->user;
        if ($user === null || Users::isGuest($user)) {
            return Response::error('user invalid', 401);
        }
        $id = $request->int('id', 0);
        if ($id <= 0) {
            return Response::error('id format invalid', 400);
        }
        if (!(new MediaExtraService($this->app))->deleteSshKey($id, (int) $user['id'])) {
            return Response::error('failed to get public key', 404);
        }
        return Response::json(null);
    }

    /** GET /api/me/appkey/list */
    public function appkeyList(Request $request): Response
    {
        $user = $this->app->user;
        if ($user === null) {
            return Response::error('未登录', 401);
        }
        return Response::json((new MediaExtraService($this->app))->appKeys((int) $user['id']));
    }

    /** POST /api/me/appkey/create */
    public function appkeyCreate(Request $request): Response
    {
        $user = $this->app->user;
        if ($user === null) {
            return Response::error('未登录', 401);
        }
        return Response::json((new MediaExtraService($this->app))->createAppKey((int) $user['id'], $request->str('name')));
    }

    /** POST /api/me/appkey/delete?id= */
    public function appkeyDelete(Request $request): Response
    {
        $user = $this->app->user;
        if ($user === null) {
            return Response::error('未登录', 401);
        }
        $id = $request->int('id', 0);
        if ($id <= 0) {
            return Response::error('无效的ID', 400);
        }
        (new MediaExtraService($this->app))->deleteAppKey((int) $user['id'], $id);
        return Response::json(null);
    }

    public function updateMe(Request $request): Response
    {
        $user = $this->app->user;
        if (Users::isGuest($user)) {
            return Response::error('Guest user can not update profile', 403);
        }
        $username = $request->str('username', (string) $user['username']);
        if ($username === '') {
            $username = (string) $user['username'];
        }
        $existing = $this->app->store->userByName($username);
        if ($existing !== null && (int) $existing['id'] !== (int) $user['id']) {
            return Response::error('username already exists', 400);
        }
        $user['username'] = $username;
        $password = $request->str('password');
        if ($password !== '') {
            Users::setPassword($user, $password);
        }
        if ($request->param('sso_id') !== null) {
            $newSsoId = $request->str('sso_id');
            if ($newSsoId !== '' && $newSsoId !== (string) ($user['sso_id'] ?? '')) {
                try {
                    $claims = $this->ssoParseBindingToken($request, $newSsoId, 'sso_binding_proof');
                } catch (\Throwable) {
                    return Response::error('invalid or expired SSO binding proof', 400);
                }
                $bound = $this->ssoUserBySsoId((string) ($claims['sso_id'] ?? ''));
                if ($bound !== null && (int) $bound['id'] !== (int) $user['id']) {
                    return Response::error('SSO account is already bound to another user', 409);
                }
                $newSsoId = (string) ($claims['sso_id'] ?? '');
            }
            $user['sso_id'] = $newSsoId;
        }
        $this->app->store->updateUser($user);
        return Response::json(null);
    }
}
